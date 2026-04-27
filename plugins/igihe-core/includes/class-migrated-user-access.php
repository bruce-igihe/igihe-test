<?php
/**
 * Migrated user access controls (always-on)
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Migrated_User_Access {

	const META_MIGRATED = 'spip_migrated';
	const META_RESET_REQUIRED = 'password_reset_required';
	const META_MIGRATION_DATE = 'spip_migration_date';
	const DEFAULT_FALLBACK_PASSWORD = '1GH3e@2026!';

	public static function init() {
		add_action( 'wp_login', array( __CLASS__, 'maybe_force_password_reset' ), 10, 2 );
		add_action( 'password_reset', array( __CLASS__, 'handle_password_reset' ), 10, 2 );
		add_action( 'profile_update', array( __CLASS__, 'handle_profile_update' ), 10, 2 );
		add_action( 'admin_post_igihe_apply_migrated_password', array( __CLASS__, 'handle_apply_migrated_password' ) );
	}

	public static function get_settings() {
		return Igihe_Core_Settings::get_user_access_settings();
	}

	public static function is_reset_required() {
		$settings = self::get_settings();
		return ! empty( $settings['require_password_reset'] );
	}

	public static function get_default_password_for_roles( $roles ) {
		$settings = self::get_settings();

		$role_passwords = isset( $settings['role_passwords'] ) && is_array( $settings['role_passwords'] )
			? $settings['role_passwords']
			: array();

		foreach ( (array) $roles as $role ) {
			if ( isset( $role_passwords[ $role ] ) && $role_passwords[ $role ] !== '' ) {
				return $role_passwords[ $role ];
			}
		}

		$global_default = isset( $settings['default_migrated_password'] ) ? trim( (string) $settings['default_migrated_password'] ) : '';
		if ( $global_default !== '' ) {
			return $global_default;
		}

		$fallback = apply_filters( 'igihe_core_migrated_password_fallback', self::DEFAULT_FALLBACK_PASSWORD );
		$fallback = is_string( $fallback ) ? trim( $fallback ) : '';

		return $fallback;
	}

	public static function maybe_force_password_reset( $user_login, $user ) {
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		if ( ! self::is_reset_required() ) {
			return;
		}

		$requires_reset = get_user_meta( $user->ID, self::META_RESET_REQUIRED, true );
		if ( ! $requires_reset ) {
			return;
		}

		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return;
		}

		wp_logout();
		$reset_url = add_query_arg(
			array(
				'action' => 'rp',
				'key'    => $key,
				'login'  => rawurlencode( $user->user_login ),
			),
			wp_login_url()
		);

		wp_safe_redirect( $reset_url );
		exit;
	}

	public static function handle_password_reset( $user, $new_pass ) {
		if ( $user instanceof \WP_User ) {
			self::clear_migration_flags( $user->ID );
		}
	}

	public static function handle_profile_update( $user_id, $old_user_data ) {
		if ( ! $old_user_data instanceof \WP_User ) {
			return;
		}

		$updated_user = get_user_by( 'id', $user_id );
		if ( ! $updated_user ) {
			return;
		}

		if ( $old_user_data->user_pass !== $updated_user->user_pass ) {
			self::clear_migration_flags( $user_id );
		}
	}

	public static function clear_migration_flags( $user_id ) {
		delete_user_meta( $user_id, self::META_RESET_REQUIRED );
		delete_user_meta( $user_id, self::META_MIGRATED );
		delete_user_meta( $user_id, self::META_MIGRATION_DATE );
	}

	public static function handle_apply_migrated_password() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_apply_migrated_password' );

		$clear_reset = ! empty( $_POST['clear_reset'] );
		$require_reset = self::is_reset_required();

		$query = new \WP_User_Query( array(
			'fields' => 'ID',
			'number' => -1,
			'meta_query' => array(
				array(
					'key' => self::META_MIGRATED,
					'value' => array( '1', 'true' ),
					'compare' => 'IN',
				),
			),
		) );

		$user_ids = $query->get_results();
		$updated = 0;
		$skipped = 0;
		if ( ! empty( $user_ids ) ) {
			foreach ( $user_ids as $user_id ) {
				$user = get_user_by( 'id', (int) $user_id );
				if ( ! $user ) {
					continue;
				}
				$password = self::get_default_password_for_roles( $user->roles );
				if ( $password === '' ) {
					$skipped++;
					continue;
				}
				wp_set_password( $password, (int) $user_id );
				if ( $clear_reset ) {
					delete_user_meta( (int) $user_id, self::META_RESET_REQUIRED );
				} elseif ( $require_reset ) {
					update_user_meta( (int) $user_id, self::META_RESET_REQUIRED, true );
				}
				$updated++;
			}
		}

		$redirect = add_query_arg(
			array(
				'igihe_migrated_password_updated' => $updated,
				'igihe_migrated_password_skipped' => $skipped,
			),
			admin_url( 'admin.php?page=' . \Igihe_Core_V3\Modules\Post_Migration::MENU_SLUG )
		);
		wp_safe_redirect( $redirect );
		exit;
	}
}
