<?php
/**
 * Plugin Name:     Igihe Core
 * Plugin URI:      igihe.com
 * Description:     Provides core functionality and migration modules for IGIHE.
 * Author:          Bruce Mugwaneza
 * Author URI:      https://bruneza.com
 * Text Domain:     igihe-core
 * Domain Path:     /languages
 * Version:         0.1.9
 *
 * @package         Igihe_Core
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants
if ( ! defined( 'IGIHE_CORE_VERSION' ) ) {
	define( 'IGIHE_CORE_VERSION', '0.1.9' );
}
if ( ! defined( 'IGIHE_CORE_PATH' ) ) {
	define( 'IGIHE_CORE_PATH', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'IGIHE_CORE_URL' ) ) {
	define( 'IGIHE_CORE_URL', plugin_dir_url( __FILE__ ) );
}

// Backwards-compatibility constants (legacy v3 names)
if ( ! defined( 'IGIHE_CORE_V3_VERSION' ) ) {
	define( 'IGIHE_CORE_V3_VERSION', IGIHE_CORE_VERSION );
}
if ( ! defined( 'IGIHE_CORE_V3_PATH' ) ) {
	define( 'IGIHE_CORE_V3_PATH', IGIHE_CORE_PATH );
}
if ( ! defined( 'IGIHE_CORE_V3_URL' ) ) {
	define( 'IGIHE_CORE_V3_URL', IGIHE_CORE_URL );
}

// Autoloader
require_once IGIHE_CORE_V3_PATH . 'includes/class-feature-manager.php';
require_once IGIHE_CORE_V3_PATH . 'includes/class-core-settings.php';
require_once IGIHE_CORE_V3_PATH . 'includes/class-media-hotlink.php';
require_once IGIHE_CORE_V3_PATH . 'includes/class-migrated-user-access.php';
require_once IGIHE_CORE_V3_PATH . 'modules/post-migration/class-post-migration.php';
require_once IGIHE_CORE_V3_PATH . 'modules/content-model/class-content-model.php';
require_once IGIHE_CORE_V3_PATH . 'modules/media-management/class-media-management.php';
require_once IGIHE_CORE_V3_PATH . 'modules/spip-migrator/class-spip-migrator.php';
require_once IGIHE_CORE_V3_PATH . 'modules/igihe-videos/class-igihe-videos.php';
require_once IGIHE_CORE_V3_PATH . 'modules/role-manager/class-role-manager.php';
require_once IGIHE_CORE_V3_PATH . 'modules/nextjs-connect/class-nextjs-connect.php';
require_once IGIHE_CORE_V3_PATH . 'modules/igihe-comments/class-igihe-comments.php';

// Initialize the plugin
add_action( 'plugins_loaded', 'igihe_core_v3_init' );

/**
 * Initialize IGIHE Core plugin
 */
function igihe_core_v3_init() {
	// Load text domain
	load_plugin_textdomain( 'igihe-core', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	// Initialize feature manager
	\Igihe_Core_V3\Includes\Feature_Manager::init();
	\Igihe_Core_V3\Includes\Igihe_Core_Settings::init();
	\Igihe_Core_V3\Includes\Igihe_Core_Media_Hotlink::init();
	\Igihe_Core_V3\Includes\Migrated_User_Access::init();
	\Igihe_Core_V3\Modules\Post_Migration::init();
	\Igihe_Core_V3\Modules\Content_Model::init();

	// Load and initialize all enabled features
	\Igihe_Core_V3\Includes\Feature_Manager::load_enabled_features();

	// Handle feature enable/disable via settings API callback
	add_action( 'update_option_igihe_enabled_features', 'igihe_core_v3_features_updated', 10, 2 );
}

/**
 * Handle feature enable/disable
 */
function igihe_core_v3_features_updated( $old_value, $new_value ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$old_value = is_array( $old_value ) ? $old_value : array();
	$new_value = is_array( $new_value ) ? $new_value : array();

	$all_features = \Igihe_Core_V3\Includes\Feature_Manager::get_features();

	// Check for newly enabled features
	$newly_enabled = array_diff( $new_value, $old_value );
	foreach ( $newly_enabled as $feature_slug ) {
		if ( isset( $all_features[ $feature_slug ] ) && method_exists( $all_features[ $feature_slug ]['class'], 'init' ) ) {
			call_user_func( array( $all_features[ $feature_slug ]['class'], 'init' ) );
		}
	}
}
