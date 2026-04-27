<?php
/**
 * Role Manager module
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager {

	const MODULE_NAME = 'role-manager';
	const CAPABILITY = 'manage_options';
	const MENU_ROLES = 'igihe-role-manager';
	const MENU_CAPS = 'igihe-role-manager-caps';
	const MENU_DASH = 'igihe-role-manager-dashboard';

	public static function init() {
		require_once __DIR__ . '/class-role-manager-audit.php';
		require_once __DIR__ . '/class-role-manager-roles.php';
		require_once __DIR__ . '/class-role-manager-capabilities.php';
		require_once __DIR__ . '/class-role-manager-dashboard.php';
		require_once __DIR__ . '/class-role-manager-rules.php';

		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );

		Role_Manager_Audit::init();
		Role_Manager_Roles::init();
		Role_Manager_Capabilities::init();
		Role_Manager_Dashboard::init();
		Role_Manager_Rules::init();
	}

	public static function add_admin_menu() {
		add_submenu_page(
			'igihe-features',
			'Role Manager - Roles',
			'Role Manager',
			self::CAPABILITY,
			self::MENU_ROLES,
			array( 'Igihe_Core_V3\Modules\Role_Manager_Roles', 'render_page' )
		);

		add_submenu_page(
			'igihe-features',
			'Role Manager - Capabilities',
			'Role Capabilities',
			self::CAPABILITY,
			self::MENU_CAPS,
			array( 'Igihe_Core_V3\Modules\Role_Manager_Capabilities', 'render_page' )
		);

		add_submenu_page(
			'igihe-features',
			'Role Manager - Dashboards',
			'Role Dashboards',
			self::CAPABILITY,
			self::MENU_DASH,
			array( 'Igihe_Core_V3\Modules\Role_Manager_Dashboard', 'render_page' )
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( ! isset( $_GET['page'] ) ) {
			return;
		}

		$page = sanitize_key( wp_unslash( $_GET['page'] ) );
		if ( ! in_array( $page, array( self::MENU_ROLES, self::MENU_CAPS, self::MENU_DASH ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'igihe-role-manager-admin',
			IGIHE_CORE_V3_URL . 'modules/role-manager/admin/css/role-manager.css',
			array(),
			IGIHE_CORE_V3_VERSION
		);

		wp_enqueue_script(
			'igihe-role-manager-admin',
			IGIHE_CORE_V3_URL . 'modules/role-manager/admin/js/role-manager.js',
			array( 'jquery' ),
			IGIHE_CORE_V3_VERSION,
			true
		);
	}

	public static function current_user_can_manage() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return false;
		}

		if ( is_multisite() && ! is_super_admin() ) {
			return false;
		}

		return true;
	}

	public static function admin_notices() {
		if ( ! isset( $_GET['rm_notice'] ) && ! isset( $_GET['rm_error'] ) ) {
			return;
		}

		if ( ! self::current_user_can_manage() ) {
			return;
		}

		$notice = isset( $_GET['rm_notice'] ) ? sanitize_key( wp_unslash( $_GET['rm_notice'] ) ) : '';
		$error  = isset( $_GET['rm_error'] ) ? sanitize_key( wp_unslash( $_GET['rm_error'] ) ) : '';

		$messages = array(
			'role_created' => array( 'success', 'Role created successfully.' ),
			'role_updated' => array( 'success', 'Role updated successfully.' ),
			'role_deleted' => array( 'success', 'Role deleted successfully.' ),
			'caps_saved' => array( 'success', 'Capabilities updated successfully.' ),
			'dash_saved' => array( 'success', 'Dashboard settings saved successfully.' ),
			'backup_created' => array( 'success', 'Restore point created.' ),
			'backup_restored' => array( 'success', 'Restore point applied.' ),
			'rules_saved' => array( 'success', 'Additional user rules updated.' ),
		);

		$errors = array(
			'role_exists' => 'Role already exists.',
			'invalid_role' => 'Invalid role selected.',
			'core_role_readonly' => 'Core roles are read-only. Clone the role to customize it.',
			'role_has_users' => 'Role still has assigned users. Reassign users before deleting.',
			'role_not_managed' => 'Only roles created by Role Manager can be deleted.',
			'missing_role' => 'Role is required.',
			'unauthorized' => 'You do not have permission to perform this action.',
			'backup_missing' => 'Restore point not found.',
			'backup_failed' => 'Restore failed. Please try again.',
			'high_risk_confirm' => 'High-risk capabilities require confirmation.',
			'lockout_blocked' => 'Action blocked to prevent lockout of admin access.',
		);

		if ( $notice && isset( $messages[ $notice ] ) ) {
			$class   = $messages[ $notice ][0];
			$message = $messages[ $notice ][1];
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $class ), esc_html( $message ) );
		}

		if ( $error && isset( $errors[ $error ] ) ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $errors[ $error ] ) );
		}
	}
}
