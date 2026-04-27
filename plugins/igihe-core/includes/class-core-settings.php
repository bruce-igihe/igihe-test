<?php
/**
 * IGIHE Core Settings
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Core_Settings {

	const OPTION_KEY = 'igihe_core_settings';
	const OPTION_USER_ACCESS = 'igihe_core_user_access';
	const OPTION_SPIP_SETTINGS = 'igihe_spip_migrator_settings';
	const SETTINGS_PAGE = 'igihe-core-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_submenu_page' ), 12 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_spip_settings' ), 5 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_user_access_settings' ), 6 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	public static function enqueue_assets( $hook ) {
		if ( strpos( $hook, self::SETTINGS_PAGE ) === false ) {
			return;
		}

		$style_path = IGIHE_CORE_V3_PATH . 'admin/css/core-settings.css';
		$version    = file_exists( $style_path ) ? filemtime( $style_path ) : IGIHE_CORE_V3_VERSION;

		wp_enqueue_style(
			'igihe-core-settings',
			IGIHE_CORE_V3_URL . 'admin/css/core-settings.css',
			array(),
			$version
		);

		$script_path = IGIHE_CORE_V3_PATH . 'admin/js/core-settings.js';
		$script_ver  = file_exists( $script_path ) ? filemtime( $script_path ) : IGIHE_CORE_V3_VERSION;

		wp_enqueue_script(
			'igihe-core-settings',
			IGIHE_CORE_V3_URL . 'admin/js/core-settings.js',
			array( 'jquery' ),
			$script_ver,
			true
		);

		wp_localize_script(
			'igihe-core-settings',
			'igihe_core_settings',
			array(
				'spip_nonce' => wp_create_nonce( 'igihe_spip_migrator_nonce' ),
			)
		);
	}

	public static function add_submenu_page() {
		add_submenu_page(
			'igihe-features',
			'IGIHE Settings',
			'Settings',
			'manage_options',
			self::SETTINGS_PAGE,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			'igihe_core_settings',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);

		add_settings_section(
			'igihe_core_media',
			'Media Location',
			array( __CLASS__, 'render_media_section' ),
			'igihe_core_settings'
		);

		add_settings_field(
			'media_base_url',
			'Media Base URL',
			array( __CLASS__, 'render_field' ),
			'igihe_core_settings',
			'igihe_core_media',
			array(
				'name'        => 'media_base_url',
				'placeholder' => 'https://old.igihe.com/',
				'description' => 'Public URL used to hotlink legacy media.',
			)
		);

		add_settings_field(
			'image_base_directory',
			'Image Base Directory',
			array( __CLASS__, 'render_field' ),
			'igihe_core_settings',
			'igihe_core_media',
			array(
				'name'        => 'image_base_directory',
				'placeholder' => 'IMG/',
				'description' => 'Relative directory where legacy images live (e.g. IMG/).',
			)
		);

	}

	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}
		ob_start();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<div class="igihe-core-settings">
				<div class="igihe-core-card">
					<h2>Media Location</h2>
					<form method="post" action="options.php">
						<?php
						settings_fields( 'igihe_core_settings' );
						do_settings_sections( 'igihe_core_settings' );
						submit_button( 'Save Media Settings' );
						?>
					</form>
				</div>
			</div>
		</div>
		<?php
		echo ob_get_clean();
	}

	public static function render_media_section() {
		echo '<p>Configure the base URL used to resolve hotlinked legacy media.</p>';
	}

	public static function render_field( $args ) {
		$option_key = isset( $args['option_key'] ) ? $args['option_key'] : self::OPTION_KEY;
		$settings = $option_key === self::OPTION_USER_ACCESS ? self::get_user_access_settings() : self::get_settings();
		$name     = isset( $args['name'] ) ? $args['name'] : '';
		$value    = isset( $settings[ $name ] ) ? $settings[ $name ] : '';
		$placeholder = isset( $args['placeholder'] ) ? $args['placeholder'] : '';
		$description = isset( $args['description'] ) ? $args['description'] : '';
		$type = isset( $args['type'] ) ? $args['type'] : 'text';
		$field_name = $option_key . '[' . esc_attr( $name ) . ']';
		?>
		<div>
			<input
				type="<?php echo esc_attr( $type ); ?>"
				name="<?php echo esc_attr( $field_name ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				class="regular-text"
			/>
			<?php if ( $description ) : ?>
				<p class="description">
					<?php echo esc_html( $description ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function sanitize_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();

		return array(
			'media_base_url'       => isset( $settings['media_base_url'] ) ? esc_url_raw( $settings['media_base_url'] ) : '',
			'image_base_directory' => isset( $settings['image_base_directory'] ) ? sanitize_text_field( $settings['image_base_directory'] ) : '',
		);
	}

	public static function get_settings() {
		$defaults = array(
			'media_base_url'       => '',
			'image_base_directory' => '',
		);

		$settings = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( $settings, $defaults );
	}

	public static function get_user_access_settings() {
		$defaults = array(
			'default_migrated_password' => '',
			'role_passwords'            => array(),
			'require_password_reset'    => 1,
		);

		$settings = get_option( self::OPTION_USER_ACCESS, array() );
		return wp_parse_args( $settings, $defaults );
	}

	public static function get_media_settings() {
		$settings = self::get_settings();
		return array(
			'media_base_url'       => isset( $settings['media_base_url'] ) ? (string) $settings['media_base_url'] : '',
			'image_base_directory' => isset( $settings['image_base_directory'] ) ? (string) $settings['image_base_directory'] : '',
		);
	}

	public static function get_spip_db_settings() {
		$defaults = array(
			'spip_db_host'          => 'localhost',
			'spip_db_name'          => '',
			'spip_db_user'          => '',
			'spip_db_password'      => '',
			'spip_db_prefix'        => 'spip_',
			'opinion_byline_source' => 'ps_author_nom_site',
		);

		$settings = get_option( self::OPTION_SPIP_SETTINGS, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
	}

	public static function maybe_migrate_spip_settings() {
		$core = get_option( self::OPTION_KEY, array() );
		$core = is_array( $core ) ? $core : array();

		$core_has_values = ! empty( $core['media_base_url'] ) || ! empty( $core['image_base_directory'] );
		if ( $core_has_values ) {
			return;
		}

		$spip = get_option( 'igihe_spip_migrator_settings', array() );
		$spip = is_array( $spip ) ? $spip : array();

		if ( empty( $spip['media_base_url'] ) && empty( $spip['image_base_directory'] ) ) {
			return;
		}

		$core['media_base_url'] = isset( $spip['media_base_url'] ) ? esc_url_raw( $spip['media_base_url'] ) : '';
		$core['image_base_directory'] = isset( $spip['image_base_directory'] ) ? sanitize_text_field( $spip['image_base_directory'] ) : '';

		update_option( self::OPTION_KEY, $core );
	}

	public static function maybe_migrate_user_access_settings() {
		$current = get_option( self::OPTION_USER_ACCESS, null );
		if ( is_array( $current ) && ! empty( $current ) ) {
			return;
		}

		$legacy = get_option( 'igihe_spip_migrator_user_access', array() );
		if ( ! is_array( $legacy ) || empty( $legacy ) ) {
			$legacy = get_option( 'igihe_spip_migrator_settings', array() );
		}

		if ( ! is_array( $legacy ) ) {
			return;
		}

		$has_values = isset( $legacy['default_migrated_password'] ) || isset( $legacy['require_password_reset'] ) || isset( $legacy['role_passwords'] );
		if ( ! $has_values ) {
			return;
		}

		$new_settings = array(
			'default_migrated_password' => isset( $legacy['default_migrated_password'] ) ? sanitize_text_field( $legacy['default_migrated_password'] ) : '',
			'role_passwords'            => isset( $legacy['role_passwords'] ) && is_array( $legacy['role_passwords'] ) ? $legacy['role_passwords'] : array(),
			'require_password_reset'    => ! empty( $legacy['require_password_reset'] ) ? 1 : 0,
		);

		update_option( self::OPTION_USER_ACCESS, $new_settings );
	}

}
