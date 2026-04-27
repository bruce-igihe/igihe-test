<?php
/**
 * Media Management settings and admin page.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

use Igihe_Core_V3\Includes\Igihe_Core_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Media_Management_Settings {

	const OPTION_KEY      = 'igihe_media_management_settings';
	const SETTINGS_GROUP  = 'igihe_media_management_settings';
	const SETTINGS_PAGE   = 'igihe-media-management';
	const NOTICE_TRANSIENT_PREFIX = 'igihe_media_notice_';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ), 13 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
			add_action( 'admin_post_igihe_media_test_connection', array( __CLASS__, 'handle_test_connection' ) );
			add_action( 'admin_post_igihe_media_delete_r2_object', array( __CLASS__, 'handle_delete_r2_object' ) );
	}

	public static function add_settings_page() {
		add_submenu_page(
			'igihe-features',
			'Media Management',
			'Media Management',
			'manage_options',
			self::SETTINGS_PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( strpos( (string) $hook, self::SETTINGS_PAGE ) === false ) {
			return;
		}

		$style_path = IGIHE_CORE_V3_PATH . 'modules/media-management/admin/css/media-management.css';
		$style_ver  = file_exists( $style_path ) ? (string) filemtime( $style_path ) : IGIHE_CORE_V3_VERSION;
		wp_enqueue_style(
			'igihe-media-management',
			IGIHE_CORE_V3_URL . 'modules/media-management/admin/css/media-management.css',
			array(),
			$style_ver
		);

		$script_path = IGIHE_CORE_V3_PATH . 'modules/media-management/admin/js/media-management.js';
		$script_ver  = file_exists( $script_path ) ? (string) filemtime( $script_path ) : IGIHE_CORE_V3_VERSION;
		wp_enqueue_script(
			'igihe-media-management',
			IGIHE_CORE_V3_URL . 'modules/media-management/admin/js/media-management.js',
			array( 'jquery' ),
			$script_ver,
			true
		);

		wp_localize_script(
			'igihe-media-management',
			'igiheMediaManagement',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Media_Management_Migration::ACTION_NONCE ),
				'lastMigrationRunId' => Media_Management_Migration::get_latest_migration_run_id(),
				'activeRunId' => Media_Management_Migration::get_latest_running_run_id(),
				'i18n' => array(
					'working'          => 'Working...',
					'runFailed'        => 'Run failed. Check server logs and try again.',
					'runCompleted'     => 'Run completed.',
					'rollbackStarted'  => 'Rollback started.',
					'confirmReroll'    => 'Rollback the last migration run and immediately start a fresh execute run?',
				),
			)
		);
	}

	public static function sanitize_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$existing = self::get_settings();
		$clear_saved_credentials = ! empty( $settings['clear_saved_credentials'] );
		$env_credentials_active  = Media_Management_R2::has_env_credentials();

		$serve_mode = isset( $settings['serve_mode'] ) ? sanitize_key( $settings['serve_mode'] ) : 'local';
		if ( ! in_array( $serve_mode, array( 'local', 'r2' ), true ) ) {
			$serve_mode = 'local';
		}

		$max_mb = isset( $settings['max_file_size_mb'] ) ? (int) $settings['max_file_size_mb'] : $existing['max_file_size_mb'];
		$max_mb = min( 512, max( 1, $max_mb ) );

		$batch_size = isset( $settings['batch_size'] ) ? (int) $settings['batch_size'] : $existing['batch_size'];
		$batch_size = min( 200, max( 5, $batch_size ) );

		$max_batch_mb = isset( $settings['max_batch_bytes_mb'] ) ? (int) $settings['max_batch_bytes_mb'] : $existing['max_batch_bytes_mb'];
		$max_batch_mb = min( 512, max( 1, $max_batch_mb ) );

		$max_seconds = isset( $settings['max_request_seconds'] ) ? (int) $settings['max_request_seconds'] : $existing['max_request_seconds'];
		$max_seconds = min( 30, max( 5, $max_seconds ) );

		$sanitized = array(
			'r2_account_id'            => isset( $settings['r2_account_id'] ) ? sanitize_text_field( $settings['r2_account_id'] ) : '',
			'r2_endpoint'              => isset( $settings['r2_endpoint'] ) ? esc_url_raw( $settings['r2_endpoint'] ) : '',
			'r2_bucket'                => isset( $settings['r2_bucket'] ) ? sanitize_text_field( $settings['r2_bucket'] ) : '',
			'r2_region'                => isset( $settings['r2_region'] ) ? sanitize_text_field( $settings['r2_region'] ) : 'auto',
			'r2_access_key'            => isset( $settings['r2_access_key'] ) && '' !== trim( (string) $settings['r2_access_key'] ) ? sanitize_text_field( $settings['r2_access_key'] ) : $existing['r2_access_key'],
			'r2_secret_key'            => isset( $settings['r2_secret_key'] ) && '' !== trim( (string) $settings['r2_secret_key'] ) ? sanitize_text_field( $settings['r2_secret_key'] ) : $existing['r2_secret_key'],
			'cdn_base_url'             => isset( $settings['cdn_base_url'] ) ? esc_url_raw( $settings['cdn_base_url'] ) : '',
			'object_prefix'            => isset( $settings['object_prefix'] ) ? trim( sanitize_text_field( $settings['object_prefix'] ), '/' ) : 'media',
			'enable_offload_uploads'   => ! empty( $settings['enable_offload_uploads'] ) ? 1 : 0,
			'testing_mode'             => ! empty( $settings['testing_mode'] ) ? 1 : 0,
			'serve_mode'               => $serve_mode,
			'batch_size'               => $batch_size,
			'max_batch_bytes_mb'       => $max_batch_mb,
			'max_request_seconds'      => $max_seconds,
			'max_file_size_mb'         => $max_mb,
			'delete_remote_on_rollback'=> ! empty( $settings['delete_remote_on_rollback'] ) ? 1 : 0,
		);

		if ( $clear_saved_credentials || $env_credentials_active ) {
			$had_saved_credentials = ! empty( $existing['r2_access_key'] ) || ! empty( $existing['r2_secret_key'] );
			$sanitized['r2_access_key'] = '';
			$sanitized['r2_secret_key'] = '';

				if ( $clear_saved_credentials && $had_saved_credentials ) {
					add_settings_error(
						self::OPTION_KEY,
						'igihe-media-r2-credentials-cleared',
						'Saved R2 credentials were cleared from WordPress options.',
						'success'
					);
				}
			}

		if ( $env_credentials_active ) {
			add_settings_error(
				self::OPTION_KEY,
				'igihe-media-r2-env-creds',
				'Environment credentials are active. WordPress will use IGIHE_MEDIA_R2_ACCESS_KEY_ID and IGIHE_MEDIA_R2_SECRET_ACCESS_KEY instead of saved option values.',
				'success'
			);
		} elseif ( ! empty( $sanitized['r2_access_key'] ) || ! empty( $sanitized['r2_secret_key'] ) ) {
			add_settings_error(
				self::OPTION_KEY,
				'igihe-media-r2-option-creds',
				'R2 credentials are currently stored in WordPress options. Move them to environment variables for stronger security, then clear the saved values.',
				'warning'
			);
		}

		$effective = Media_Management_R2::get_effective_settings( $sanitized );

		if ( ! empty( $sanitized['enable_offload_uploads'] ) && ! Media_Management_R2::has_required_config( $effective ) ) {
			add_settings_error(
				self::OPTION_KEY,
				'igihe-media-r2-upload-config',
				'Upload offload is enabled, but the authenticated R2 configuration is incomplete. New uploads will remain local until endpoint, bucket, access key, secret key, and region are configured.',
				'warning'
			);
		}

		if ( 'r2' === $sanitized['serve_mode'] && ! Media_Management_R2::can_serve_public_urls( $effective ) ) {
			$message = 'Serve Mode was kept on Local because Public Base URL is required for R2/CDN delivery.';
			if ( Media_Management_R2::public_base_uses_api_endpoint( $effective ) ) {
				$message = 'Serve Mode was kept on Local because Public Base URL cannot point to the authenticated R2 S3 API endpoint. Use your custom domain or public bucket URL.';
			}

			add_settings_error(
				self::OPTION_KEY,
				'igihe-media-r2-serve-mode',
				$message,
				'error'
			);
			$sanitized['serve_mode'] = 'local';
		}

		if ( Media_Management_R2::public_base_overlaps_object_prefix( $effective ) ) {
			add_settings_error(
				self::OPTION_KEY,
				'igihe-media-r2-prefix-overlap',
				'Public Base URL path and Object Prefix overlap. If your public URL already ends with a segment like /en, leave Object Prefix empty or change one side to avoid generated URLs such as /en/en/...',
				'warning'
			);
		}

		return $sanitized;
	}

	public static function get_settings() {
		$defaults = array(
			'r2_account_id'             => '',
			'r2_endpoint'               => '',
			'r2_bucket'                 => '',
			'r2_region'                 => 'auto',
			'r2_access_key'             => '',
			'r2_secret_key'             => '',
			'cdn_base_url'              => '',
			'object_prefix'             => 'media',
			'enable_offload_uploads'    => 0,
			'testing_mode'              => 1,
			'serve_mode'                => 'local',
			'batch_size'                => 5,
			'max_batch_bytes_mb'        => 30,
			'max_request_seconds'       => 12,
			'max_file_size_mb'          => 50,
			'delete_remote_on_rollback' => 0,
		);

		$settings = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
	}

		public static function handle_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_media_test_connection' );

		$settings = self::get_settings();
		$result   = Media_Management_R2::test_connection( $settings );

		self::set_notice(
			array(
				'type'    => ! empty( $result['success'] ) ? 'success' : 'error',
				'message' => isset( $result['message'] ) ? (string) $result['message'] : 'Unknown test result.',
			)
		);

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SETTINGS_PAGE ) );
			exit;
		}

		public static function handle_delete_r2_object() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
			}
			check_admin_referer( 'igihe_media_delete_r2_object' );

			$object_key = isset( $_POST['object_key'] ) ? sanitize_text_field( wp_unslash( $_POST['object_key'] ) ) : '';
			$result     = Media_Management_R2::delete_object( self::get_settings(), $object_key );

			self::set_notice(
				array(
					'type'    => ! empty( $result['success'] ) ? 'success' : 'error',
					'message' => isset( $result['message'] ) ? (string) $result['message'] : 'Unknown delete result.',
				)
			);

			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SETTINGS_PAGE ) );
			exit;
		}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$settings        = self::get_settings();
		$effective       = Media_Management_R2::get_effective_settings( $settings );
		$legacy_settings = Igihe_Core_Settings::get_media_settings();
		$runs            = Media_Management_Migration::get_recent_runs( 20 );
			$latest_run = ! empty( $runs[0] ) ? $runs[0] : array();
			$latest_run_breakdown = ! empty( $latest_run['id'] ) ? Media_Management_Migration::get_run_item_breakdown( (int) $latest_run['id'] ) : array();
			$latest_failed_samples = ! empty( $latest_run['id'] ) ? Media_Management_Migration::get_run_item_samples( (int) $latest_run['id'], 'failed', 10 ) : array();
			$latest_migration_run_id = Media_Management_Migration::get_latest_migration_run_id();
			$active_run_id = Media_Management_Migration::get_latest_running_run_id();
			$active_background = $active_run_id > 0 ? Media_Management_Migration::get_background_status( $active_run_id ) : array();
			$testing_mode_enabled = ! empty( $settings['testing_mode'] );
			$credential_source = Media_Management_R2::get_credential_source( $settings );
			$r2_objects = Media_Management_R2::list_objects( $settings, 50 );
			$notice = self::pull_notice();
		?>
		<div class="wrap igihe-media-wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<p class="description">Manage legacy hotlinks, Cloudflare R2 offload, migration runs, rollback, and testing-safe cutover controls.</p>

			<?php if ( ! empty( $notice ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<?php settings_errors( self::OPTION_KEY ); ?>

			<div class="igihe-media-grid">
				<div class="igihe-media-card">
					<h2>1. Legacy Media Location</h2>
					<p class="description">Used by SPIP migrated media hotlinking and URL rewrite tools.</p>
					<form method="post" action="options.php">
						<?php settings_fields( 'igihe_core_settings' ); ?>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="igihe_media_base_url">Media Base URL</label></th>
								<td>
									<input type="url" id="igihe_media_base_url" class="regular-text" name="<?php echo esc_attr( Igihe_Core_Settings::OPTION_KEY ); ?>[media_base_url]" value="<?php echo esc_attr( $legacy_settings['media_base_url'] ); ?>" placeholder="https://old.igihe.com/" />
									<p class="description">Public URL used to hotlink legacy SPIP media.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_image_base_directory">Image Base Directory</label></th>
								<td>
									<input type="text" id="igihe_image_base_directory" class="regular-text" name="<?php echo esc_attr( Igihe_Core_Settings::OPTION_KEY ); ?>[image_base_directory]" value="<?php echo esc_attr( $legacy_settings['image_base_directory'] ); ?>" placeholder="IMG/" />
									<p class="description">Relative directory where legacy images live (example: IMG/).</p>
								</td>
							</tr>
						</table>
						<?php submit_button( 'Save Legacy Media Settings', 'secondary', 'submit', false ); ?>
					</form>
				</div>

				<div class="igihe-media-card">
					<h2>2. Cloudflare R2 + Serving</h2>
					<p class="description">This section combines authenticated R2 API settings for upload/migration with the separate public URL used to serve media in the browser.</p>
						<div class="igihe-media-status-grid">
							<div class="igihe-media-status-item">
								<span class="igihe-status <?php echo esc_attr( Media_Management_R2::has_required_config( $settings ) ? 'igihe-status-completed' : 'igihe-status-failed' ); ?>"><?php echo esc_html( Media_Management_R2::has_required_config( $settings ) ? 'API Ready' : 'API Incomplete' ); ?></span>
								<p class="description">Endpoint, bucket, credentials, and region for authenticated R2 operations.</p>
							</div>
							<div class="igihe-media-status-item">
								<span class="igihe-status <?php echo esc_attr( Media_Management_R2::can_serve_public_urls( $settings ) ? 'igihe-status-completed' : 'igihe-status-pending' ); ?>"><?php echo esc_html( Media_Management_R2::can_serve_public_urls( $settings ) ? 'Public Serving Ready' : 'Public Serving Pending' ); ?></span>
								<p class="description">Current public base: <?php echo ! empty( $effective['cdn_base_url'] ) ? esc_html( $effective['cdn_base_url'] ) : 'Not configured'; ?></p>
							</div>
							<div class="igihe-media-status-item">
								<span class="igihe-status <?php echo esc_attr( 'env' === $credential_source ? 'igihe-status-completed' : ( 'option' === $credential_source ? 'igihe-status-pending' : 'igihe-status-failed' ) ); ?>"><?php echo esc_html( 'env' === $credential_source ? 'Credentials: Environment' : ( 'option' === $credential_source ? 'Credentials: WordPress Options' : 'Credentials Missing' ) ); ?></span>
								<p class="description">Preferred source is environment variables for production security.</p>
							</div>
						</div>
					<form method="post" action="options.php">
						<?php settings_fields( self::SETTINGS_GROUP ); ?>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="igihe_r2_account_id">R2 Account ID</label></th>
								<td><input type="text" id="igihe_r2_account_id" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_account_id]" value="<?php echo esc_attr( $settings['r2_account_id'] ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_r2_endpoint">R2 Endpoint</label></th>
								<td>
									<input type="url" id="igihe_r2_endpoint" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_endpoint]" value="<?php echo esc_attr( $settings['r2_endpoint'] ); ?>" placeholder="https://ACCOUNT_ID.r2.cloudflarestorage.com" />
									<p class="description">Authenticated S3 API endpoint used for PUT/GET/DELETE. Optional if Account ID is provided.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_r2_bucket">R2 Bucket</label></th>
								<td><input type="text" id="igihe_r2_bucket" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_bucket]" value="<?php echo esc_attr( $settings['r2_bucket'] ); ?>" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_r2_region">Region</label></th>
								<td><input type="text" id="igihe_r2_region" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_region]" value="<?php echo esc_attr( $settings['r2_region'] ); ?>" placeholder="auto" /></td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_r2_access_key">Access Key ID</label></th>
								<td>
										<input type="password" id="igihe_r2_access_key" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_access_key]" value="" placeholder="<?php echo esc_attr( 'env' === $credential_source ? 'Managed by environment variable' : 'Leave blank to keep saved key' ); ?>" autocomplete="off" />
									<p class="description">Preferred: set <code>IGIHE_MEDIA_R2_ACCESS_KEY_ID</code> in the server environment.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_r2_secret_key">Secret Access Key</label></th>
								<td>
										<input type="password" id="igihe_r2_secret_key" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[r2_secret_key]" value="" placeholder="<?php echo esc_attr( 'env' === $credential_source ? 'Managed by environment variable' : 'Leave blank to keep saved secret' ); ?>" autocomplete="off" />
									<p class="description">Preferred: set <code>IGIHE_MEDIA_R2_SECRET_ACCESS_KEY</code> in the server environment.</p>
									<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[clear_saved_credentials]" value="1" /> Clear any saved credentials from WordPress options</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_cdn_base_url">Public Base URL</label></th>
								<td>
									<input type="url" id="igihe_cdn_base_url" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[cdn_base_url]" value="<?php echo esc_attr( $settings['cdn_base_url'] ); ?>" placeholder="https://cdn.igihe.com" />
									<p class="description">Public browser-facing base URL for media delivery. Use your custom domain or public bucket URL, not the authenticated S3 API endpoint.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_object_prefix">Object Prefix</label></th>
								<td>
									<input type="text" id="igihe_object_prefix" class="regular-text" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[object_prefix]" value="<?php echo esc_attr( $settings['object_prefix'] ); ?>" placeholder="media" />
									<p class="description">Optional path prefix inside the bucket. Example: use <code>en</code> to store objects as <code>en/...</code>. If Public Base URL already ends with <code>/en</code>, leave this empty to avoid <code>/en/en/...</code> URLs.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">New Upload Behavior</th>
								<td>
									<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[enable_offload_uploads]" value="1" <?php checked( ! empty( $settings['enable_offload_uploads'] ) ); ?> /> Offload future uploads to R2</label><br />
									<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[testing_mode]" value="1" <?php checked( ! empty( $settings['testing_mode'] ) ); ?> /> Testing mode (recommended while validating)</label><br />
									<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[delete_remote_on_rollback]" value="1" <?php checked( ! empty( $settings['delete_remote_on_rollback'] ) ); ?> /> Delete remote files during rollback</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_serve_mode">Serve Mode</label></th>
								<td>
									<select id="igihe_serve_mode" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[serve_mode]">
										<option value="local" <?php selected( $settings['serve_mode'], 'local' ); ?>>Local URLs</option>
										<option value="r2" <?php selected( $settings['serve_mode'], 'r2' ); ?>>R2/CDN URLs</option>
									</select>
									<p class="description">Keep on Local during testing. R2/CDN serving is allowed only when Public Base URL is valid.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_batch_size">Batch Size</label></th>
								<td>
									<input type="number" id="igihe_batch_size" min="5" max="200" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[batch_size]" value="<?php echo esc_attr( (string) $settings['batch_size'] ); ?>" />
									<p class="description">Maximum attachments considered per AJAX request. Byte and time budgets may stop a request earlier.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_max_batch_bytes_mb">Max Batch Bytes (MB)</label></th>
								<td>
									<input type="number" id="igihe_max_batch_bytes_mb" min="1" max="512" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[max_batch_bytes_mb]" value="<?php echo esc_attr( (string) $settings['max_batch_bytes_mb'] ); ?>" />
									<p class="description">Approximate total file bytes processed per request. This protects PHP and web server resources.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_max_request_seconds">Max Request Seconds</label></th>
								<td>
									<input type="number" id="igihe_max_request_seconds" min="5" max="30" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[max_request_seconds]" value="<?php echo esc_attr( (string) $settings['max_request_seconds'] ); ?>" />
									<p class="description">Each AJAX request stops before this budget where possible, then resumes on the next request.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_max_file_size_mb">Max File Size (MB)</label></th>
								<td>
									<input type="number" id="igihe_max_file_size_mb" min="1" max="512" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[max_file_size_mb]" value="<?php echo esc_attr( (string) $settings['max_file_size_mb'] ); ?>" />
									<p class="description">Large files above this limit are skipped for safety. Streaming upload is used when cURL is available, but keeping a reasonable limit still protects request time and admin responsiveness.</p>
								</td>
							</tr>
						</table>
						<div class="igihe-media-actions-inline">
							<?php submit_button( 'Save R2 Settings', 'primary', 'submit', false ); ?>
						</div>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-inline-form">
						<?php wp_nonce_field( 'igihe_media_test_connection' ); ?>
						<input type="hidden" name="action" value="igihe_media_test_connection" />
						<button type="submit" class="button">Test R2 API Connection</button>
					</form>
				</div>

					<div class="igihe-media-card">
						<h2>3. R2 Objects</h2>
						<p class="description">Shows the latest objects under the configured bucket prefix. Delete is intentionally scoped to this prefix for safety.</p>
						<?php if ( empty( $r2_objects['success'] ) ) : ?>
							<p class="description"><?php echo esc_html( isset( $r2_objects['message'] ) ? $r2_objects['message'] : 'R2 objects could not be loaded.' ); ?></p>
						<?php else : ?>
							<table class="widefat striped igihe-media-objects-table">
								<thead>
									<tr>
										<th>Object Key</th>
										<th>Size</th>
										<th>Last Modified</th>
										<th>Public URL</th>
										<th>Action</th>
									</tr>
								</thead>
								<tbody>
									<?php if ( empty( $r2_objects['objects'] ) ) : ?>
										<tr><td colspan="5">No objects found under the configured prefix.</td></tr>
									<?php else : ?>
										<?php foreach ( $r2_objects['objects'] as $object ) : ?>
											<tr>
												<td>
													<code><?php echo esc_html( $object['key'] ); ?></code>
													<?php if ( ! empty( $object['is_test_file'] ) ) : ?>
														<span class="igihe-status igihe-status-pending">test file</span>
													<?php endif; ?>
												</td>
												<td><?php echo esc_html( size_format( (int) $object['size'], 2 ) ); ?></td>
												<td><?php echo esc_html( $object['last_modified'] ); ?></td>
												<td>
													<?php if ( ! empty( $object['public_url'] ) ) : ?>
														<a href="<?php echo esc_url( $object['public_url'] ); ?>" target="_blank" rel="noopener noreferrer">Open</a>
													<?php else : ?>
														-
													<?php endif; ?>
												</td>
												<td>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-inline-form igihe-inline-form--compact" onsubmit="return window.confirm('Delete this R2 object permanently?');">
														<?php wp_nonce_field( 'igihe_media_delete_r2_object' ); ?>
														<input type="hidden" name="action" value="igihe_media_delete_r2_object" />
														<input type="hidden" name="object_key" value="<?php echo esc_attr( $object['key'] ); ?>" />
														<button type="submit" class="button button-small">Delete</button>
													</form>
												</td>
											</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</div>

					<div class="igihe-media-card">
						<h2>4. Migration / Rollback Runs</h2>
					<p class="description">Run dry tests, execute batched migration, rollback a previous run, or reroll the last run during testing.</p>
					<?php if ( ! $testing_mode_enabled ) : ?>
						<p class="description"><strong>Testing Mode is disabled:</strong> rollback/reroll controls are locked for production safety.</p>
					<?php endif; ?>

					<div class="igihe-media-actions-row">
						<button type="button" class="button" id="igihe-media-start-dry-run">Dry Run Migration</button>
						<button type="button" class="button button-primary" id="igihe-media-start-execute">Start Execute Migration</button>
						<button type="button" class="button" id="igihe-media-rollback-last" <?php disabled( $latest_migration_run_id <= 0 || ! $testing_mode_enabled ); ?>>Rollback Last Migration</button>
						<button type="button" class="button" id="igihe-media-reroll-last" <?php disabled( $latest_migration_run_id <= 0 || ! $testing_mode_enabled ); ?>>Reroll Last Migration</button>
					</div>

					<div class="igihe-media-progress" id="igihe-media-progress" aria-live="polite">
						<div class="igihe-media-progress-bar"><span id="igihe-media-progress-fill" style="width:0%"></span></div>
						<p id="igihe-media-progress-text">
							<?php if ( $active_run_id > 0 ) : ?>
								Active background run #<?php echo esc_html( (string) $active_run_id ); ?>.
								<?php echo ! empty( $active_background['scheduled'] ) ? 'Next batch is scheduled.' : 'Next batch will be scheduled on status check or cron trigger.'; ?>
							<?php else : ?>
								No active run.
							<?php endif; ?>
						</p>
					</div>

					<table class="widefat striped igihe-media-runs-table">
						<thead>
							<tr>
								<th>ID</th>
								<th>Type</th>
								<th>Mode</th>
								<th>Status</th>
								<th>Progress</th>
								<th>Success</th>
								<th>Failed</th>
								<th>Created</th>
								<th>Action</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $runs ) ) : ?>
								<tr><td colspan="9">No runs yet.</td></tr>
							<?php else : ?>
								<?php foreach ( $runs as $run ) : ?>
									<tr>
										<td>#<?php echo esc_html( (string) $run['id'] ); ?></td>
										<td><?php echo esc_html( $run['run_type'] ); ?></td>
										<td><?php echo esc_html( $run['mode'] ); ?></td>
										<td><span class="igihe-status igihe-status-<?php echo esc_attr( $run['status'] ); ?>"><?php echo esc_html( $run['status'] ); ?></span></td>
										<td><?php echo esc_html( $run['processed_items'] . '/' . $run['total_items'] . ' (' . $run['progress_pct'] . '%)' ); ?></td>
										<td><?php echo esc_html( (string) $run['success_items'] ); ?></td>
										<td><?php echo esc_html( (string) $run['failed_items'] ); ?></td>
										<td><?php echo esc_html( (string) $run['created_at'] ); ?></td>
										<td>
											<?php if ( 'migration' === $run['run_type'] ) : ?>
												<button type="button" class="button button-small igihe-media-rollback-run" data-run-id="<?php echo esc_attr( (string) $run['id'] ); ?>" <?php disabled( ! $testing_mode_enabled || 'execute' !== $run['mode'] ); ?>>Rollback</button>
											<?php else : ?>
												-
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>

					<?php if ( ! empty( $latest_run ) ) : ?>
						<div class="igihe-media-run-details">
							<h3>Latest Run Details: #<?php echo esc_html( (string) $latest_run['id'] ); ?></h3>
							<?php $latest_context = isset( $latest_run['context'] ) && is_array( $latest_run['context'] ) ? $latest_run['context'] : array(); ?>
							<?php if ( ! empty( $latest_context['selection_strategy'] ) ) : ?>
								<div class="igihe-media-summary-grid">
									<div class="igihe-media-summary-item"><strong>Selection</strong><span><?php echo esc_html( (string) $latest_context['selection_strategy'] ); ?></span></div>
									<div class="igihe-media-summary-item"><strong>Local Files</strong><span><?php echo esc_html( isset( $latest_context['local_primary_file_count'] ) ? (string) $latest_context['local_primary_file_count'] : '0' ); ?></span></div>
									<div class="igihe-media-summary-item"><strong>Matched Files</strong><span><?php echo esc_html( isset( $latest_context['candidate_file_count'] ) ? (string) $latest_context['candidate_file_count'] : '0' ); ?></span></div>
									<div class="igihe-media-summary-item"><strong>Duplicate Attachment Refs</strong><span><?php echo esc_html( isset( $latest_context['duplicate_attachment_match_count'] ) ? (string) $latest_context['duplicate_attachment_match_count'] : '0' ); ?></span></div>
									<div class="igihe-media-summary-item"><strong>Stale DB Refs</strong><span><?php echo esc_html( isset( $latest_context['stale_attachment_count'] ) ? (string) $latest_context['stale_attachment_count'] : '0' ); ?></span></div>
									<div class="igihe-media-summary-item"><strong>Unmatched Local Files</strong><span><?php echo esc_html( isset( $latest_context['unmatched_local_file_count'] ) ? (string) $latest_context['unmatched_local_file_count'] : '0' ); ?></span></div>
								</div>
							<?php endif; ?>
							<?php if ( empty( $latest_run_breakdown ) ) : ?>
								<p class="description">No per-item records were stored for this run. Run dry-run again with the updated module to get item-level reporting.</p>
							<?php else : ?>
								<div class="igihe-media-summary-grid">
									<?php foreach ( $latest_run_breakdown as $row ) : ?>
										<div class="igihe-media-summary-item">
											<strong><?php echo esc_html( $row['action'] . ' / ' . $row['status'] ); ?></strong>
											<span><?php echo esc_html( (string) $row['count'] ); ?></span>
										</div>
									<?php endforeach; ?>
								</div>
							<?php endif; ?>

							<?php if ( ! empty( $latest_failed_samples ) ) : ?>
								<h4>Failed Sample</h4>
								<table class="widefat striped igihe-media-run-items-table">
									<thead>
										<tr>
											<th>Attachment</th>
											<th>Path</th>
											<th>R2 Key</th>
											<th>Reason</th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( $latest_failed_samples as $item ) : ?>
											<?php
											$payload = isset( $item['payload'] ) && is_array( $item['payload'] ) ? $item['payload'] : array();
											?>
											<tr>
												<td>#<?php echo esc_html( (string) $item['attachment_id'] ); ?></td>
												<td><code><?php echo esc_html( isset( $payload['primary_relative'] ) ? (string) $payload['primary_relative'] : '' ); ?></code></td>
												<td><code><?php echo esc_html( isset( $payload['primary_key'] ) ? (string) $payload['primary_key'] : '' ); ?></code></td>
												<td><?php echo esc_html( ! empty( $item['error_message'] ) ? (string) $item['error_message'] : ( isset( $payload['message'] ) ? (string) $payload['message'] : '' ) ); ?></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							<?php endif; ?>

							<?php if ( ! empty( $latest_context['stale_attachment_samples'] ) && is_array( $latest_context['stale_attachment_samples'] ) ) : ?>
								<h4>Stale Attachment Samples</h4>
								<table class="widefat striped igihe-media-run-items-table">
									<thead>
										<tr>
											<th>Attachment</th>
											<th>Missing File Reference</th>
										</tr>
									</thead>
									<tbody>
										<?php foreach ( array_slice( $latest_context['stale_attachment_samples'], 0, 10 ) as $sample ) : ?>
											<tr>
												<td>#<?php echo esc_html( isset( $sample['attachment_id'] ) ? (string) $sample['attachment_id'] : '0' ); ?></td>
												<td><code><?php echo esc_html( isset( $sample['attached_file'] ) ? (string) $sample['attached_file'] : '' ); ?></code></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	private static function set_notice( $notice ) {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		set_transient( self::NOTICE_TRANSIENT_PREFIX . $user_id, $notice, 300 );
	}

	private static function pull_notice() {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return array();
		}

		$key    = self::NOTICE_TRANSIENT_PREFIX . $user_id;
		$notice = get_transient( $key );
		delete_transient( $key );

		return is_array( $notice ) ? $notice : array();
	}
}
