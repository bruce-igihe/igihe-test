<?php
/**
 * Role Manager - Audit & Backups
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager_Audit {

	const LOG_OPTION = 'igihe_role_manager_audit_log';
	const BACKUP_OPTION = 'igihe_role_manager_backups';
	const MAX_LOG_ENTRIES = 200;
	const MAX_BACKUPS = 20;

	public static function init() {
		add_action( 'admin_post_igihe_role_manager_create_backup', array( __CLASS__, 'handle_create_backup' ) );
		add_action( 'admin_post_igihe_role_manager_restore_backup', array( __CLASS__, 'handle_restore_backup' ) );
	}

	public static function log( $action, $message, $context = array() ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();

		$user = wp_get_current_user();
		$log[] = array(
			'time' => current_time( 'mysql' ),
			'user_id' => get_current_user_id(),
			'user' => $user ? $user->user_login : '',
			'action' => sanitize_key( $action ),
			'message' => sanitize_text_field( $message ),
			'context' => is_array( $context ) ? $context : array(),
		);

		if ( count( $log ) > self::MAX_LOG_ENTRIES ) {
			$log = array_slice( $log, - self::MAX_LOG_ENTRIES );
		}

		update_option( self::LOG_OPTION, $log );
	}

	public static function get_log( $limit = 20 ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? array_reverse( $log ) : array();
		return array_slice( $log, 0, $limit );
	}

	public static function get_backups() {
		$backups = get_option( self::BACKUP_OPTION, array() );
		return is_array( $backups ) ? $backups : array();
	}

	public static function handle_create_backup() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_create_backup' );

		$label = isset( $_POST['backup_label'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_label'] ) ) : '';
		$backup = self::create_backup( $label );
		if ( ! $backup ) {
			self::redirect_with_error( 'backup_failed' );
		}

		self::log( 'backup_created', 'Created a restore point.' );
		self::redirect_with_notice( 'backup_created' );
	}

	public static function handle_restore_backup() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_restore_backup' );

		$backup_id = isset( $_POST['backup_id'] ) ? sanitize_text_field( wp_unslash( $_POST['backup_id'] ) ) : '';
		if ( ! $backup_id ) {
			self::redirect_with_error( 'backup_missing' );
		}

		$result = self::restore_backup( $backup_id );
		if ( ! $result ) {
			self::redirect_with_error( 'backup_failed' );
		}

		self::log( 'backup_restored', 'Restored a role manager snapshot.' );
		self::redirect_with_notice( 'backup_restored' );
	}

	public static function create_backup( $label = '' ) {
		$roles = wp_roles()->roles;
		$roles = is_array( $roles ) ? $roles : array();
		$core = Role_Manager_Roles::get_core_roles();

		$snapshot_roles = array();
		foreach ( $roles as $slug => $data ) {
			if ( in_array( $slug, $core, true ) ) {
				continue;
			}
			$snapshot_roles[ $slug ] = array(
				'name' => isset( $data['name'] ) ? $data['name'] : $slug,
				'caps' => isset( $data['capabilities'] ) ? array_keys( $data['capabilities'] ) : array(),
			);
		}

		$backup = array(
			'id' => uniqid( 'rm_', true ),
			'created' => current_time( 'mysql' ),
			'user_id' => get_current_user_id(),
			'label' => $label,
			'data' => array(
				'roles' => $snapshot_roles,
				'custom_roles' => get_option( Role_Manager_Roles::CUSTOM_ROLES_OPTION, array() ),
				'dashboard' => get_option( Role_Manager_Dashboard::OPTION_KEY, array() ),
			),
		);

		$backups = self::get_backups();
		$backups[] = $backup;
		if ( count( $backups ) > self::MAX_BACKUPS ) {
			$backups = array_slice( $backups, - self::MAX_BACKUPS );
		}

		update_option( self::BACKUP_OPTION, $backups );

		return $backup;
	}

	public static function restore_backup( $backup_id ) {
		$backups = self::get_backups();
		$backup = null;
		foreach ( $backups as $item ) {
			if ( isset( $item['id'] ) && $item['id'] === $backup_id ) {
				$backup = $item;
				break;
			}
		}

		if ( ! $backup || empty( $backup['data'] ) ) {
			return false;
		}

		$data = $backup['data'];
		$roles = isset( $data['roles'] ) && is_array( $data['roles'] ) ? $data['roles'] : array();

		foreach ( $roles as $slug => $info ) {
			$name = isset( $info['name'] ) ? $info['name'] : $slug;
			$caps = isset( $info['caps'] ) && is_array( $info['caps'] ) ? $info['caps'] : array();
			$cap_map = array_fill_keys( $caps, true );

			$role_obj = get_role( $slug );
			if ( ! $role_obj ) {
				add_role( $slug, $name, $cap_map );
			} else {
				foreach ( array_keys( $role_obj->capabilities ) as $cap ) {
					if ( ! in_array( $cap, $caps, true ) ) {
						$role_obj->remove_cap( $cap );
					}
				}
				foreach ( $caps as $cap ) {
					$role_obj->add_cap( $cap );
				}
				$wp_roles = wp_roles();
				$wp_roles->roles[ $slug ]['name'] = $name;
				$wp_roles->role_names[ $slug ] = $name;
				update_option( $wp_roles->role_key, $wp_roles->roles );
			}
		}

		if ( isset( $data['custom_roles'] ) && is_array( $data['custom_roles'] ) ) {
			$current = get_option( Role_Manager_Roles::CUSTOM_ROLES_OPTION, array() );
			$merged = array_values( array_unique( array_merge( (array) $current, (array) $data['custom_roles'] ) ) );
			update_option( Role_Manager_Roles::CUSTOM_ROLES_OPTION, $merged );
		}

		if ( isset( $data['dashboard'] ) && is_array( $data['dashboard'] ) ) {
			update_option( Role_Manager_Dashboard::OPTION_KEY, $data['dashboard'] );
		}

		return true;
	}

	private static function redirect_with_notice( $notice ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_ROLES );
		$url = add_query_arg( 'rm_notice', $notice, $url );
		wp_safe_redirect( $url );
		exit;
	}

	private static function redirect_with_error( $error ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_ROLES );
		$url = add_query_arg( 'rm_error', $error, $url );
		wp_safe_redirect( $url );
		exit;
	}
}
