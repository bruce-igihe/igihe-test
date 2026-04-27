<?php
/**
 * Feature Manager Class
 * Manages optional features/functionality within the IGIHE Core plugin
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Feature_Manager
 * Handles registration, activation, and management of plugin features
 */
class Feature_Manager {

	/**
	 * Registered features
	 */
	private static $features = array();

	/**
	 * Initialize feature manager
	 */
	public static function init() {
		self::register_features();
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Register available plugin features
	 */
	private static function register_features() {
		self::$features = array(
			'spip-migrator' => array(
				'name'        => 'SPIP Migration',
				'description' => 'Migrate content from SPIP databases to WordPress',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\SPIP_Migrator',
			),
			'igihe-videos' => array(
				'name'        => 'YouTube Videos',
				'description' => 'Import YouTube videos into the IGIHE Videos post type',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\Igihe_Videos',
			),
			'role-manager' => array(
				'name'        => 'Role Manager',
				'description' => 'Create roles, manage capabilities, and tailor admin dashboards',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\Role_Manager',
			),
			'media-management' => array(
				'name'        => 'Media Management',
				'description' => 'Manage legacy media URLs, Cloudflare R2 offload, and testing-safe media cutover controls',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\Media_Management',
			),
			'nextjs-connect' => array(
				'name'        => 'Next.js Connect',
				'description' => 'Secure WordPress preview bridge and route contract for Next.js',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\Nextjs_Connect',
			),
			'igihe-comments' => array(
				'name'        => 'Igihe Comments',
				'description' => 'Self-hosted comment system with REST API for Next.js and Commentics importer',
				'version'     => '0.1.0',
				'author'      => 'Bruce Mugwaneza',
				'class'       => 'Igihe_Core_V3\Modules\Igihe_Comments',
			),
		);

		/**
		 * Allow filtering of registered features
		 */
		self::$features = apply_filters( 'igihe_core_register_features', self::$features );
	}

	/**
	 * Get all registered features
	 */
	public static function get_features() {
		return self::$features;
	}

	/**
	 * Load and initialize all enabled features
	 */
	public static function load_enabled_features() {
		$enabled_features = get_option( 'igihe_enabled_features', array() );
		$enabled_features = is_array( $enabled_features ) ? $enabled_features : array();

		foreach ( $enabled_features as $feature_slug ) {
			if ( isset( self::$features[ $feature_slug ] ) && isset( self::$features[ $feature_slug ]['class'] ) ) {
				$class = self::$features[ $feature_slug ]['class'];
				if ( method_exists( $class, 'init' ) ) {
					call_user_func( array( $class, 'init' ) );
				}
			}
		}
	}

	/**
	 * Check if feature is enabled
	 */
	public static function is_feature_enabled( $feature_slug ) {
		$enabled_features = get_option( 'igihe_enabled_features', array() );
		return in_array( $feature_slug, (array) $enabled_features, true );
	}

	/**
	 * Enable a feature
	 */
	public static function enable_feature( $feature_slug ) {
		$enabled_features = get_option( 'igihe_enabled_features', array() );
		if ( ! in_array( $feature_slug, (array) $enabled_features, true ) ) {
			$enabled_features[] = $feature_slug;
			update_option( 'igihe_enabled_features', $enabled_features );

			// Initialize the feature if it has an init method
			if ( isset( self::$features[ $feature_slug ]['class'] ) ) {
				$class = self::$features[ $feature_slug ]['class'];
				if ( method_exists( $class, 'init' ) ) {
					call_user_func( array( $class, 'init' ) );
				}
			}

			do_action( 'igihe_feature_enabled', $feature_slug );
		}
	}

	/**
	 * Disable a feature
	 */
	public static function disable_feature( $feature_slug ) {
		$enabled_features = get_option( 'igihe_enabled_features', array() );
		$enabled_features = array_diff( (array) $enabled_features, array( $feature_slug ) );
		update_option( 'igihe_enabled_features', $enabled_features );

		do_action( 'igihe_feature_disabled', $feature_slug );
	}

	/**
	 * Add admin menu for feature settings
	 */
	public static function add_admin_menu() {
		add_menu_page(
			'IGIHE Core Features',
			'IGIHE Core',
			'manage_options',
			'igihe-features',
			array( __CLASS__, 'render_features_page' ),
			'dashicons-cogs',
			80
		);
	}

	/**
	 * Enqueue admin assets for feature page
	 */
	public static function enqueue_assets( $hook ) {
		if ( $hook !== 'toplevel_page_igihe-features' ) {
			return;
		}

		wp_enqueue_style(
			'igihe-core-features',
			IGIHE_CORE_URL . 'admin/css/feature-manager.css',
			array(),
			IGIHE_CORE_VERSION
		);
	}

	/**
	 * Register settings
	 */
	public static function register_settings() {
		register_setting(
			'igihe_features_settings',
			'igihe_enabled_features',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_features' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitize feature selection
	 */
	public static function sanitize_features( $features ) {
		// If POST data comes from igihe_feature_enable checkbox array
		if ( isset( $_POST['igihe_feature_enable'] ) ) {
			$features = array_keys( wp_unslash( (array) $_POST['igihe_feature_enable'] ) );
		}

		if ( ! is_array( $features ) ) {
			return array();
		}

		$all_features = self::get_features();
		$sanitized    = array();

		foreach ( $features as $feature_slug ) {
			if ( isset( $all_features[ $feature_slug ] ) ) {
				$sanitized[] = sanitize_key( $feature_slug );
			}
		}

		return $sanitized;
	}

	/**
	 * Render features management page
	 */
	public static function render_features_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$features         = self::get_features();
		$enabled_features = get_option( 'igihe_enabled_features', array() );
		?>
		<div class="wrap igihe-features-page">
			<div class="igihe-features-header">
				<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
				<p class="description"><?php esc_html_e( 'Enable or disable IGIHE features as needed. Changes take effect after you save.', 'igihe-core' ); ?></p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( 'igihe_features_settings' ); ?>

				<div class="igihe-features-grid">
					<?php foreach ( $features as $feature_slug => $feature_data ) : ?>
						<?php $is_enabled = in_array( $feature_slug, (array) $enabled_features, true ); ?>
						<?php
						$version = isset( $feature_data['version'] ) ? $feature_data['version'] : '—';
						$author  = isset( $feature_data['author'] ) ? $feature_data['author'] : '—';
						?>
						<div class="igihe-feature-card <?php echo $is_enabled ? 'is-enabled' : 'is-disabled'; ?>">
							<div class="igihe-feature-head">
								<div class="igihe-feature-title">
									<h3><?php echo esc_html( $feature_data['name'] ); ?></h3>
									<p class="description"><?php echo esc_html( $feature_data['description'] ); ?></p>
								</div>
								<label class="igihe-switch" for="igihe_feature_<?php echo esc_attr( $feature_slug ); ?>">
									<input
										type="checkbox"
										id="igihe_feature_<?php echo esc_attr( $feature_slug ); ?>"
										name="igihe_feature_enable[<?php echo esc_attr( $feature_slug ); ?>]"
										value="<?php echo esc_attr( $feature_slug ); ?>"
										<?php checked( $is_enabled ); ?>
									/>
									<span class="igihe-switch-slider" aria-hidden="true"></span>
									<span class="screen-reader-text">
										<?php echo esc_html( sprintf( __( 'Enable %s', 'igihe-core' ), $feature_data['name'] ) ); ?>
									</span>
								</label>
							</div>
							<div class="igihe-feature-meta">
								<span class="igihe-badge <?php echo $is_enabled ? 'is-enabled' : 'is-disabled'; ?>">
									<?php echo $is_enabled ? esc_html__( 'Enabled', 'igihe-core' ) : esc_html__( 'Disabled', 'igihe-core' ); ?>
								</span>
								<span class="igihe-meta">
									<?php esc_html_e( 'Version', 'igihe-core' ); ?>:
									<?php echo esc_html( $version ); ?>
								</span>
								<span class="igihe-meta">
									<?php esc_html_e( 'Author', 'igihe-core' ); ?>:
									<?php echo esc_html( $author ); ?>
								</span>
								<span class="igihe-meta">
									<?php esc_html_e( 'Slug', 'igihe-core' ); ?>:
									<code><?php echo esc_html( $feature_slug ); ?></code>
								</span>
							</div>
						</div>
					<?php endforeach; ?>
				</div>

				<div class="igihe-features-actions">
					<?php submit_button( __( 'Save Changes', 'igihe-core' ) ); ?>
				</div>
			</form>
		</div>
		<?php
	}
}
