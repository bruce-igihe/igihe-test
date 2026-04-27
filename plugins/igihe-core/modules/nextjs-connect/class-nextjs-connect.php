<?php
/**
 * Next.js Connect module
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nextjs_Connect {

	const MODULE_NAME = 'nextjs-connect';
	const MENU_SLUG = 'igihe-nextjs-connect';
	const OPTION_KEY = 'igihe_nextjs_connect_settings';
	const LOG_KEY = 'igihe_nextjs_connect_logs';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ), 12 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		add_action( 'admin_post_igihe_nextjs_save_connection', array( __CLASS__, 'handle_save_connection' ) );
		add_action( 'admin_post_igihe_nextjs_save_security', array( __CLASS__, 'handle_save_security' ) );
		add_action( 'admin_post_igihe_nextjs_save_routes', array( __CLASS__, 'handle_save_routes' ) );
		add_action( 'admin_post_igihe_nextjs_save_revalidation', array( __CLASS__, 'handle_save_revalidation' ) );
		add_action( 'admin_post_igihe_nextjs_revalidate_all', array( __CLASS__, 'handle_revalidate_all' ) );
		add_action( 'admin_post_igihe_nextjs_test_connection', array( __CLASS__, 'handle_test_connection' ) );
		add_action( 'admin_post_igihe_nextjs_clear_logs', array( __CLASS__, 'handle_clear_logs' ) );

		add_filter( 'preview_post_link', array( __CLASS__, 'filter_preview_post_link' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );

		// Auto-revalidation hooks.
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status_change' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_thumbnail_meta_change' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_thumbnail_meta_change' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_thumbnail_meta_change' ), 10, 4 );
	}

	public static function add_admin_menu() {
		add_submenu_page(
			'igihe-features',
			'Next.js Connect',
			'Next.js Connect',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function enqueue_assets() {
		if ( ! isset( $_GET['page'] ) ) {
			return;
		}

		$page = sanitize_key( wp_unslash( $_GET['page'] ) );
		if ( self::MENU_SLUG !== $page ) {
			return;
		}

		wp_enqueue_style(
			'igihe-nextjs-connect',
			IGIHE_CORE_URL . 'modules/nextjs-connect/admin/css/nextjs-connect.css',
			array(),
			file_exists( IGIHE_CORE_PATH . 'modules/nextjs-connect/admin/css/nextjs-connect.css' )
				? (string) filemtime( IGIHE_CORE_PATH . 'modules/nextjs-connect/admin/css/nextjs-connect.css' )
				: IGIHE_CORE_VERSION
		);

		wp_enqueue_script(
			'igihe-nextjs-connect',
			IGIHE_CORE_URL . 'modules/nextjs-connect/admin/js/nextjs-connect.js',
			array(),
			file_exists( IGIHE_CORE_PATH . 'modules/nextjs-connect/admin/js/nextjs-connect.js' )
				? (string) filemtime( IGIHE_CORE_PATH . 'modules/nextjs-connect/admin/js/nextjs-connect.js' )
				: IGIHE_CORE_VERSION,
			true
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$settings = self::get_settings();
		$notice = isset( $_GET['nc_notice'] ) ? sanitize_key( wp_unslash( $_GET['nc_notice'] ) ) : '';
		$error = isset( $_GET['nc_error'] ) ? sanitize_key( wp_unslash( $_GET['nc_error'] ) ) : '';
		$section = isset( $_GET['nc_section'] ) ? sanitize_key( wp_unslash( $_GET['nc_section'] ) ) : '';
		$logs = self::get_logs();
		$post_types = self::get_editable_post_types();
		$contract_url = rest_url( 'igihe-core/v1/nextjs-contract' );
		$health = self::build_health_summary( $settings );

		$messages = array(
			'saved' => 'Settings saved.',
			'test_ok' => 'Next.js connection is reachable.',
			'logs_cleared' => 'Diagnostic logs cleared.',
			'revalidate_all_ok' => 'Full cache revalidation triggered successfully.',
		);

		$errors = array(
			'invalid_url' => 'Next.js URL is invalid.',
			'missing_secret' => 'Preview secret is missing.',
			'test_failed' => 'Connection test failed. Check Diagnostics logs.',
			'unauthorized' => 'You are not allowed to perform this action.',
			'revalidate_all_failed' => 'Full revalidation failed. Check Diagnostics logs.',
			'revalidation_not_configured' => 'Revalidation is not configured. Save settings first.',
		);

		$card_notice = $notice && isset( $messages[ $notice ] ) ? $messages[ $notice ] : '';
		$card_error = $error && isset( $errors[ $error ] ) ? $errors[ $error ] : '';
		?>
		<div class="wrap nc-wrap">
			<h1>Next.js Connect</h1>
			<p class="description">Secure preview bridge and integration settings for the Next.js frontend.</p>

			<div class="nc-grid">
				<div class="nc-card">
					<h2>Connection</h2>
					<?php self::render_card_notice( 'connection', $section, $card_notice, $card_error ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_nextjs_save_connection' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_save_connection">
						<input type="hidden" name="nc_section" value="connection">

						<table class="form-table">
							<tr>
								<th scope="row"><label for="nc_next_base_url">Next.js Base URL</label></th>
								<td>
									<input type="url" id="nc_next_base_url" name="next_base_url" class="regular-text" value="<?php echo esc_attr( $settings['next_base_url'] ); ?>" placeholder="https://www.igihe.com">
									<p class="description">Host used for preview requests (no trailing slash).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_preview_path">Preview API Path</label></th>
								<td>
									<input type="text" id="nc_preview_path" name="preview_api_path" class="regular-text" value="<?php echo esc_attr( $settings['preview_api_path'] ); ?>" placeholder="/api/draft">
									<p class="description">Next.js route that validates signature and enables Draft Mode.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_frontend_base_url">Frontend Base URL</label></th>
								<td>
									<input type="url" id="nc_frontend_base_url" name="frontend_base_url" class="regular-text" value="<?php echo esc_attr( $settings['frontend_base_url'] ); ?>" placeholder="https://www.igihe.com">
									<p class="description">Used in route contract for frontend destination checks.</p>
								</td>
							</tr>
						</table>
						<p><button type="submit" class="button button-primary">Save Connection</button></p>
					</form>
				</div>

				<div class="nc-card">
					<h2>Security</h2>
					<?php self::render_card_notice( 'security', $section, $card_notice, $card_error ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_nextjs_save_security' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_save_security">
						<input type="hidden" name="nc_section" value="security">

						<table class="form-table">
							<tr>
								<th scope="row">Preview Secret Source</th>
								<td>
									<label><input type="radio" name="secret_source" value="env" <?php checked( $settings['secret_source'], 'env' ); ?>> ENV / Constant (recommended)</label><br>
									<label><input type="radio" name="secret_source" value="option" <?php checked( $settings['secret_source'], 'option' ); ?>> Stored Option (encrypted)</label>
									<p class="description">ENV key: <code>IGIHE_NEXTJS_PREVIEW_SECRET</code> (or define constant).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_option_secret">Option Secret</label></th>
								<td>
									<input type="password" id="nc_option_secret" name="option_secret" class="regular-text" placeholder="<?php echo $settings['option_secret_masked'] ? 'Secret saved' : 'Paste secret'; ?>">
									<p class="description">Leave blank to keep existing stored secret.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_token_ttl">Token TTL (seconds)</label></th>
								<td>
									<input type="number" id="nc_token_ttl" name="token_ttl" min="30" max="900" step="1" value="<?php echo esc_attr( (string) $settings['token_ttl'] ); ?>">
									<p class="description">Recommended: 60-180 seconds.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Enforce HTTPS</th>
								<td>
									<label>
										<input type="checkbox" name="enforce_https" value="1" <?php checked( $settings['enforce_https'] ); ?>>
										Reject non-HTTPS preview hosts.
									</label>
								</td>
							</tr>
						</table>
						<p><button type="submit" class="button button-primary">Save Security</button></p>
					</form>
				</div>
			</div>

			<div class="nc-grid">
				<div class="nc-card">
					<h2>Routing</h2>
					<?php self::render_card_notice( 'routes', $section, $card_notice, $card_error ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_nextjs_save_routes' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_save_routes">
						<input type="hidden" name="nc_section" value="routes">

						<p class="description">Route patterns support tokens: <code>{slug}</code>, <code>{id}</code>, <code>{post_type}</code>, <code>{year}</code>, <code>{month}</code>, <code>{day}</code>.</p>
						<table class="widefat striped nc-table">
							<thead>
								<tr>
									<th>Post Type</th>
									<th>Route Pattern</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $post_types as $post_type => $obj ) : ?>
									<tr>
										<td>
											<strong><?php echo esc_html( $obj->labels->singular_name ); ?></strong><br>
											<code><?php echo esc_html( $post_type ); ?></code>
										</td>
										<td>
											<input type="text" class="regular-text" name="route_map[<?php echo esc_attr( $post_type ); ?>]" value="<?php echo esc_attr( self::get_route_pattern( $post_type, $settings ) ); ?>" placeholder="/<?php echo esc_attr( $post_type ); ?>/{slug}">
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
						<p><button type="submit" class="button button-primary">Save Routes</button></p>
					</form>
				</div>

				<div class="nc-card">
					<h2>Diagnostics</h2>
					<?php self::render_card_notice( 'diagnostics', $section, $card_notice, $card_error ); ?>
					<ul class="nc-health-list">
						<li><strong>Next.js URL:</strong> <?php echo $health['next_url_ok'] ? 'Configured' : 'Missing'; ?></li>
						<li><strong>Preview Secret:</strong> <?php echo $health['secret_ok'] ? 'Available' : 'Missing'; ?></li>
						<li><strong>HTTPS Policy:</strong> <?php echo $settings['enforce_https'] ? 'Enabled' : 'Disabled'; ?></li>
						<li><strong>TTL:</strong> <?php echo esc_html( (string) $settings['token_ttl'] ); ?> seconds</li>
					</ul>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nc-inline-form">
						<?php wp_nonce_field( 'igihe_nextjs_test_connection' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_test_connection">
						<input type="hidden" name="nc_section" value="diagnostics">
						<button type="submit" class="button">Test Next.js Connection</button>
					</form>

					<?php if ( ! empty( $logs ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nc-inline-form">
							<?php wp_nonce_field( 'igihe_nextjs_clear_logs' ); ?>
							<input type="hidden" name="action" value="igihe_nextjs_clear_logs">
							<input type="hidden" name="nc_section" value="diagnostics">
							<button type="submit" class="button">Clear Logs</button>
						</form>
					<?php endif; ?>

					<?php if ( empty( $logs ) ) : ?>
						<p class="description">No diagnostics yet.</p>
					<?php else : ?>
						<table class="widefat striped nc-table">
							<thead>
								<tr>
									<th>Time</th>
									<th>Action</th>
									<th>Status</th>
									<th>Message</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $logs as $entry ) : ?>
									<tr>
										<td><?php echo esc_html( $entry['time'] ); ?></td>
										<td><?php echo esc_html( $entry['action'] ); ?></td>
										<td><?php echo esc_html( $entry['status'] ); ?></td>
										<td><?php echo esc_html( $entry['message'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</div>

			<div class="nc-grid">
				<div class="nc-card">
					<h2>Cache Revalidation</h2>
					<?php self::render_card_notice( 'revalidation', $section, $card_notice, $card_error ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_nextjs_save_revalidation' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_save_revalidation">
						<input type="hidden" name="nc_section" value="revalidation">

						<table class="form-table">
							<tr>
								<th scope="row">Enable</th>
								<td>
									<label>
										<input type="checkbox" name="revalidation_enabled" value="1" <?php checked( $settings['revalidation_enabled'] ); ?>>
										Automatically revalidate Next.js cache when content changes.
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_revalidation_path">Revalidation API Path</label></th>
								<td>
									<input type="text" id="nc_revalidation_path" name="revalidation_path" class="regular-text" value="<?php echo esc_attr( $settings['revalidation_path'] ); ?>" placeholder="/api/revalidate">
									<p class="description">Next.js API route that handles on-demand revalidation.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="nc_revalidation_secret">Revalidation Secret</label></th>
								<td>
									<input type="password" id="nc_revalidation_secret" name="revalidation_secret" class="regular-text" placeholder="<?php echo ! empty( $settings['revalidation_secret'] ) ? 'Secret saved' : 'Paste shared secret'; ?>">
									<p class="description">Shared secret between WordPress and Next.js. Leave blank to keep existing.</p>
								</td>
							</tr>
							<tr>
								<th scope="row">Post Types</th>
								<td>
									<?php foreach ( $post_types as $pt_slug => $pt_obj ) : ?>
										<label style="display: block; margin-bottom: 4px;">
											<input type="checkbox" name="revalidation_post_types[]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( in_array( $pt_slug, (array) $settings['revalidation_post_types'], true ) ); ?>>
											<?php echo esc_html( $pt_obj->labels->singular_name ); ?> <code><?php echo esc_html( $pt_slug ); ?></code>
										</label>
									<?php endforeach; ?>
									<p class="description">Which post types trigger automatic revalidation.</p>
								</td>
							</tr>
						</table>
						<p><button type="submit" class="button button-primary">Save Revalidation Settings</button></p>
					</form>
				</div>

				<div class="nc-card">
					<h2>Manual Revalidation</h2>
					<?php self::render_card_notice( 'revalidate_all', $section, $card_notice, $card_error ); ?>
					<p class="description">Force-clear the entire Next.js cache. This calls the revalidation API without a slug, which purges all pages.</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					      class="nc-inline-form"
					      data-confirm="<?php esc_attr_e( 'This will purge the entire Next.js cache. All pages will be regenerated on next visit. Proceed?', 'igihe-core' ); ?>">
						<?php wp_nonce_field( 'igihe_nextjs_revalidate_all' ); ?>
						<input type="hidden" name="action" value="igihe_nextjs_revalidate_all">
						<input type="hidden" name="nc_section" value="revalidate_all">
						<button type="submit" class="button button-secondary">Revalidate All Pages</button>
					</form>

					<?php
					$last_revalidation = get_option( 'igihe_nextjs_last_revalidation', array() );
					if ( ! empty( $last_revalidation ) ) :
					?>
						<h4 style="margin-top: 16px;">Recent Auto-Revalidations</h4>
						<table class="widefat striped nc-table">
							<thead>
								<tr>
									<th>Time</th>
									<th>Post</th>
									<th>Status</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( array_reverse( $last_revalidation ) as $entry ) : ?>
									<tr>
										<td><?php echo esc_html( $entry['time'] ); ?></td>
										<td><?php echo esc_html( $entry['post'] ); ?></td>
										<td><?php echo esc_html( $entry['status'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</div>

			<div class="nc-card nc-full">
				<h2>Next.js Integration</h2>
				<p class="description">Share this with the Next.js developer. This is the contract the preview bridge expects.</p>
				<ul class="nc-instructions">
					<li><strong>1.</strong> Add server-side secret env: <code>IGIHE_NEXTJS_PREVIEW_SECRET</code> (must match WordPress).</li>
					<li><strong>2.</strong> Implement preview API route at <code><?php echo esc_html( $settings['preview_api_path'] ); ?></code>.</li>
					<li><strong>3.</strong> Validate query params: <code>wp_id</code>, <code>type</code>, <code>slug</code>, <code>status</code>, <code>path</code>, <code>exp</code>, <code>sig</code>.</li>
					<li><strong>4.</strong> Verify signature: <code>sig = HMAC_SHA256("wp_id|type|slug|status|path|exp", secret)</code>.</li>
					<li><strong>5.</strong> Reject expired tokens and invalid signatures, then enable Draft Mode and redirect to <code>path</code>.</li>
					<li><strong>6.</strong> Fetch draft content server-side from WordPress REST (Application Password), never in the browser.</li>
				</ul>

				<p><strong>Contract endpoint:</strong> <code><?php echo esc_html( $contract_url ); ?></code></p>
				<pre class="nc-code"><code><?php echo esc_html( self::get_nextjs_sample_handler() ); ?></code></pre>
			</div>
		</div>
		<?php
	}

	public static function handle_save_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'connection', true );
		}
		check_admin_referer( 'igihe_nextjs_save_connection' );

		$settings = self::get_settings();
		$next_base_url = isset( $_POST['next_base_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['next_base_url'] ) ) ) : '';
		$frontend_base_url = isset( $_POST['frontend_base_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['frontend_base_url'] ) ) ) : '';
		$preview_api_path = isset( $_POST['preview_api_path'] ) ? sanitize_text_field( wp_unslash( $_POST['preview_api_path'] ) ) : '/api/draft';

		$next_base_url = rtrim( $next_base_url, '/' );
		$frontend_base_url = rtrim( $frontend_base_url, '/' );
		$preview_api_path = self::sanitize_preview_path( $preview_api_path );

		if ( ! self::is_valid_http_url( $next_base_url ) && '' !== $next_base_url ) {
			self::redirect( 'invalid_url', 'connection', true );
		}

		if ( ! self::is_valid_http_url( $frontend_base_url ) && '' !== $frontend_base_url ) {
			self::redirect( 'invalid_url', 'connection', true );
		}

		$settings['next_base_url'] = $next_base_url;
		$settings['frontend_base_url'] = $frontend_base_url;
		$settings['preview_api_path'] = $preview_api_path;

		update_option( self::OPTION_KEY, $settings );
		self::log_action( 'save_connection', 'success', 'Connection settings updated.' );
		self::redirect( 'saved', 'connection' );
	}

	public static function handle_save_security() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'security', true );
		}
		check_admin_referer( 'igihe_nextjs_save_security' );

		$settings = self::get_settings();
		$secret_source = isset( $_POST['secret_source'] ) ? sanitize_key( wp_unslash( $_POST['secret_source'] ) ) : 'env';
		if ( ! in_array( $secret_source, array( 'env', 'option' ), true ) ) {
			$secret_source = 'env';
		}

		$option_secret = isset( $_POST['option_secret'] ) ? trim( wp_unslash( $_POST['option_secret'] ) ) : '';
		$token_ttl = isset( $_POST['token_ttl'] ) ? (int) $_POST['token_ttl'] : 120;
		$token_ttl = min( 900, max( 30, $token_ttl ) );
		$enforce_https = ! empty( $_POST['enforce_https'] );

		if ( 'option' === $secret_source && '' !== $option_secret ) {
			$settings['option_secret'] = self::encrypt_value( $option_secret );
		}

		$settings['secret_source'] = $secret_source;
		$settings['token_ttl'] = $token_ttl;
		$settings['enforce_https'] = $enforce_https;

		update_option( self::OPTION_KEY, $settings );

		if ( ! self::get_preview_secret( $settings ) ) {
			self::log_action( 'save_security', 'error', 'Preview secret missing after save.' );
			self::redirect( 'missing_secret', 'security', true );
		}

		self::log_action( 'save_security', 'success', 'Security settings updated.' );
		self::redirect( 'saved', 'security' );
	}

	public static function handle_save_routes() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'routes', true );
		}
		check_admin_referer( 'igihe_nextjs_save_routes' );

		$settings = self::get_settings();
		$route_map = isset( $_POST['route_map'] ) ? (array) wp_unslash( $_POST['route_map'] ) : array();
		$post_types = self::get_editable_post_types();
		$sanitized = array();

		foreach ( $post_types as $post_type => $obj ) {
			$pattern = isset( $route_map[ $post_type ] ) ? sanitize_text_field( $route_map[ $post_type ] ) : '';
			$sanitized[ $post_type ] = self::sanitize_route_pattern( $pattern );
		}

		$settings['route_map'] = $sanitized;
		update_option( self::OPTION_KEY, $settings );
		self::log_action( 'save_routes', 'success', 'Route mapping updated.' );
		self::redirect( 'saved', 'routes' );
	}

	public static function handle_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'diagnostics', true );
		}
		check_admin_referer( 'igihe_nextjs_test_connection' );

		$settings = self::get_settings();
		$next_url = self::build_preview_endpoint( $settings );
		if ( ! self::is_valid_http_url( $next_url ) ) {
			self::log_action( 'test_connection', 'error', 'Next.js URL is invalid.' );
			self::redirect( 'invalid_url', 'diagnostics', true );
		}

		$response = wp_remote_request(
			$next_url,
			array(
				'method' => 'HEAD',
				'timeout' => 15,
				'redirection' => 3,
			)
		);

		if ( is_wp_error( $response ) ) {
			self::log_action( 'test_connection', 'error', $response->get_error_message() );
			self::redirect( 'test_failed', 'diagnostics', true );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			self::log_action( 'test_connection', 'error', 'Unexpected response code: ' . $code );
			self::redirect( 'test_failed', 'diagnostics', true );
		}

		self::log_action( 'test_connection', 'success', 'Connection test passed with code ' . $code . '.' );
		self::redirect( 'test_ok', 'diagnostics' );
	}

	public static function handle_clear_logs() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'diagnostics', true );
		}
		check_admin_referer( 'igihe_nextjs_clear_logs' );

		delete_option( self::LOG_KEY );
		self::redirect( 'logs_cleared', 'diagnostics' );
	}

	public static function handle_save_revalidation() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'revalidation', true );
		}
		check_admin_referer( 'igihe_nextjs_save_revalidation' );

		$settings = self::get_settings();
		$settings['revalidation_enabled'] = ! empty( $_POST['revalidation_enabled'] );
		$settings['revalidation_path'] = isset( $_POST['revalidation_path'] )
			? self::sanitize_preview_path( wp_unslash( $_POST['revalidation_path'] ) )
			: '/api/revalidate';

		$secret = isset( $_POST['revalidation_secret'] ) ? trim( wp_unslash( $_POST['revalidation_secret'] ) ) : '';
		if ( '' !== $secret ) {
			$settings['revalidation_secret'] = self::encrypt_value( $secret );
		}

		$allowed_types = array_keys( self::get_editable_post_types() );
		$selected = isset( $_POST['revalidation_post_types'] ) ? (array) $_POST['revalidation_post_types'] : array();
		$settings['revalidation_post_types'] = array_values( array_intersect(
			array_map( 'sanitize_key', $selected ),
			$allowed_types
		) );

		update_option( self::OPTION_KEY, $settings );
		self::log_action( 'save_revalidation', 'success', 'Revalidation settings updated.' );
		self::redirect( 'saved', 'revalidation' );
	}

	public static function handle_revalidate_all() {
		if ( ! current_user_can( 'manage_options' ) ) {
			self::redirect( 'unauthorized', 'revalidate_all', true );
		}
		check_admin_referer( 'igihe_nextjs_revalidate_all' );

		$settings = self::get_settings();
		$url = self::build_revalidation_url( $settings );
		if ( ! $url ) {
			self::redirect( 'revalidation_not_configured', 'revalidate_all', true );
		}

		// No slug = purge all pages.
		$response = wp_remote_get( $url, array( 'timeout' => 15, 'sslverify' => true ) );

		if ( is_wp_error( $response ) ) {
			self::log_action( 'revalidate_all', 'error', $response->get_error_message() );
			self::redirect( 'revalidate_all_failed', 'revalidate_all', true );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 400 ) {
			self::log_action( 'revalidate_all', 'success', 'Full cache revalidation triggered (HTTP ' . $code . ').' );
			self::log_revalidation_entry( 'All pages', 'OK (' . $code . ')' );
			self::redirect( 'revalidate_all_ok', 'revalidate_all' );
		}

		$body = wp_remote_retrieve_body( $response );
		self::log_action( 'revalidate_all', 'error', 'HTTP ' . $code . ': ' . substr( $body, 0, 200 ) );
		self::redirect( 'revalidate_all_failed', 'revalidate_all', true );
	}

	// -------------------------------------------------------
	// AUTO-REVALIDATION HOOKS
	// -------------------------------------------------------

	/**
	 * Trigger revalidation when a post status changes (publish, update, trash, etc).
	 */
	public static function on_post_status_change( $new_status, $old_status, $post ) {
		if ( ! $post || ! isset( $post->post_type ) ) {
			return;
		}

		// Only fire when the post was or is now published (content visible to the public changed).
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}

		// Skip revisions and auto-drafts.
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}

		self::maybe_revalidate_post( $post );
	}

	/**
	 * Trigger revalidation when _thumbnail_id meta changes on a published post.
	 */
	public static function on_thumbnail_meta_change( $meta_id, $post_id, $meta_key, $meta_value = '' ) {
		if ( '_thumbnail_id' !== $meta_key ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return;
		}

		self::maybe_revalidate_post( $post );
	}

	/**
	 * Check settings and dispatch a revalidation request for a single post.
	 */
	private static function maybe_revalidate_post( $post ) {
		static $already_fired = array();

		// Prevent duplicate fires in the same request (e.g. save_post + transition_post_status).
		if ( isset( $already_fired[ $post->ID ] ) ) {
			return;
		}
		$already_fired[ $post->ID ] = true;

		$settings = self::get_settings();

		if ( empty( $settings['revalidation_enabled'] ) ) {
			return;
		}

		$allowed_types = (array) $settings['revalidation_post_types'];
		if ( empty( $allowed_types ) || ! in_array( $post->post_type, $allowed_types, true ) ) {
			return;
		}

		$base_url = self::build_revalidation_url( $settings );
		if ( ! $base_url ) {
			return;
		}

		$slug = $post->post_name ? $post->post_name : '';
		$url = $slug ? add_query_arg( 'slug', $slug, $base_url ) : $base_url;

		// Non-blocking fire-and-forget so saving a post is not slowed down.
		$result = wp_remote_get( $url, array(
			'timeout'  => 5,
			'blocking' => false,
			'sslverify' => true,
		) );

		$status_text = is_wp_error( $result ) ? 'error: ' . $result->get_error_message() : 'triggered';
		$post_label = $post->post_title ? $post->post_title : '#' . $post->ID;
		if ( $slug ) {
			$post_label .= ' (' . $slug . ')';
		}

		self::log_revalidation_entry( $post_label, $status_text );
	}

	// -------------------------------------------------------
	// REVALIDATION HELPERS
	// -------------------------------------------------------

	/**
	 * Build the base revalidation URL (with secret, without slug).
	 *
	 * @return string|false URL or false if not configured.
	 */
	private static function build_revalidation_url( $settings ) {
		$base = isset( $settings['next_base_url'] ) ? rtrim( $settings['next_base_url'], '/' ) : '';
		if ( '' === $base || ! self::is_valid_http_url( $base ) ) {
			return false;
		}

		$path = isset( $settings['revalidation_path'] ) ? $settings['revalidation_path'] : '/api/revalidate';
		$secret = self::get_revalidation_secret( $settings );
		if ( '' === $secret ) {
			return false;
		}

		return add_query_arg( 'secret', $secret, $base . $path );
	}

	/**
	 * Decrypt and return the revalidation secret.
	 */
	private static function get_revalidation_secret( $settings ) {
		if ( empty( $settings['revalidation_secret'] ) ) {
			return '';
		}
		return self::decrypt_value( $settings['revalidation_secret'] );
	}

	/**
	 * Log a revalidation entry to the recent revalidations list (max 15).
	 */
	private static function log_revalidation_entry( $post_label, $status ) {
		$entries = get_option( 'igihe_nextjs_last_revalidation', array() );
		$entries = is_array( $entries ) ? $entries : array();

		$entries[] = array(
			'time'   => current_time( 'mysql' ),
			'post'   => substr( $post_label, 0, 120 ),
			'status' => $status,
		);

		if ( count( $entries ) > 15 ) {
			$entries = array_slice( $entries, -15 );
		}

		update_option( 'igihe_nextjs_last_revalidation', $entries, false );
	}

	public static function register_rest_routes() {
		register_rest_route(
			'igihe-core/v1',
			'/nextjs-contract',
			array(
				'methods'  => 'GET',
				'callback' => array( __CLASS__, 'get_contract_payload' ),
				'permission_callback' => '__return_true',
			)
		);

	}

	public static function get_contract_payload() {
		$settings = self::get_settings();
		$route_map = self::normalize_route_map( $settings );

		return array(
			'module' => self::MODULE_NAME,
			'version' => IGIHE_CORE_VERSION,
			'preview' => array(
				'endpoint' => self::build_preview_endpoint( $settings ),
				'query_params' => array( 'wp_id', 'type', 'slug', 'status', 'path', 'exp', 'sig' ),
				'signature' => array(
					'algorithm' => 'HMAC-SHA256',
					'payload_format' => 'wp_id|type|slug|status|path|exp',
					'ttl_seconds' => (int) $settings['token_ttl'],
				),
			),
			'routes' => $route_map,
			'wp_rest_base' => esc_url_raw( rest_url( 'wp/v2' ) ),
		);
	}

	public static function filter_preview_post_link( $preview_link, $post ) {
		if ( ! $post || ! isset( $post->ID ) ) {
			return $preview_link;
		}

		$settings = self::get_settings();
		$secret = self::get_preview_secret( $settings );
		$endpoint = self::build_preview_endpoint( $settings );

		if ( ! $secret || ! self::is_valid_http_url( $endpoint ) ) {
			return $preview_link;
		}

		if ( $settings['enforce_https'] && stripos( $endpoint, 'https://' ) !== 0 ) {
			return $preview_link;
		}

		$route = self::build_frontend_path( $post, $settings );
		$slug = $post->post_name ? $post->post_name : (string) $post->ID;
		$status = $post->post_status ? $post->post_status : 'draft';
		$exp = time() + (int) $settings['token_ttl'];

		$payload = implode( '|', array(
			(string) $post->ID,
			(string) $post->post_type,
			(string) $slug,
			(string) $status,
			(string) $route,
			(string) $exp,
		) );

		$sig = hash_hmac( 'sha256', $payload, $secret );

		$args = array(
			'wp_id' => (int) $post->ID,
			'type' => $post->post_type,
			'slug' => $slug,
			'status' => $status,
			'path' => $route,
			'exp' => $exp,
			'sig' => $sig,
		);

		return add_query_arg( $args, $endpoint );
	}

	private static function get_settings() {
		$defaults = array(
			'next_base_url' => '',
			'frontend_base_url' => '',
			'preview_api_path' => '/api/draft',
			'secret_source' => 'env',
			'option_secret' => '',
			'token_ttl' => 120,
			'enforce_https' => true,
			'route_map' => array(),
			'revalidation_enabled' => false,
			'revalidation_path' => '/api/revalidate',
			'revalidation_secret' => '',
			'revalidation_post_types' => array(),
		);

		$settings = get_option( self::OPTION_KEY, array() );
		$settings = is_array( $settings ) ? array_merge( $defaults, $settings ) : $defaults;
		$settings['option_secret_masked'] = ! empty( $settings['option_secret'] );
		$settings['route_map'] = self::normalize_route_map( $settings );

		return $settings;
	}

	private static function get_editable_post_types() {
		$post_types = get_post_types(
			array(
				'public' => true,
				'show_ui' => true,
			),
			'objects'
		);

		unset( $post_types['attachment'] );

		if ( isset( $post_types['wp_block'] ) ) {
			unset( $post_types['wp_block'] );
		}

		return $post_types;
	}

	private static function normalize_route_map( $settings ) {
		$route_map = isset( $settings['route_map'] ) && is_array( $settings['route_map'] ) ? $settings['route_map'] : array();
		$post_types = self::get_editable_post_types();
		$normalized = array();

		foreach ( $post_types as $post_type => $obj ) {
			$pattern = isset( $route_map[ $post_type ] ) ? $route_map[ $post_type ] : '';
			$normalized[ $post_type ] = self::sanitize_route_pattern( $pattern );
		}

		return $normalized;
	}

	private static function sanitize_preview_path( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '/api/draft';
		}

		$path = preg_replace( '#\s+#', '', $path );
		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}

		return untrailingslashit( $path );
	}

	private static function sanitize_route_pattern( $pattern ) {
		$pattern = trim( (string) $pattern );
		if ( '' === $pattern ) {
			return '/{slug}';
		}

		if ( '/' !== substr( $pattern, 0, 1 ) ) {
			$pattern = '/' . $pattern;
		}

		$pattern = preg_replace( '/[^A-Za-z0-9_\-\/{\}]+/', '', $pattern );

		if ( '' === $pattern ) {
			return '/{slug}';
		}

		return $pattern;
	}

	private static function get_route_pattern( $post_type, $settings ) {
		$route_map = isset( $settings['route_map'] ) ? $settings['route_map'] : array();
		if ( isset( $route_map[ $post_type ] ) ) {
			return $route_map[ $post_type ];
		}

		return '/{slug}';
	}

	private static function build_frontend_path( $post, $settings ) {
		$pattern = self::get_route_pattern( $post->post_type, $settings );
		$slug = $post->post_name ? $post->post_name : (string) $post->ID;
		$date = mysql2date( 'Y-m-d', $post->post_date ? $post->post_date : current_time( 'mysql' ) );
		$parts = explode( '-', $date );
		$year = isset( $parts[0] ) ? $parts[0] : '';
		$month = isset( $parts[1] ) ? $parts[1] : '';
		$day = isset( $parts[2] ) ? $parts[2] : '';

		$path = strtr(
			$pattern,
			array(
				'{slug}' => $slug,
				'{id}' => (string) $post->ID,
				'{post_type}' => (string) $post->post_type,
				'{year}' => $year,
				'{month}' => $month,
				'{day}' => $day,
			)
		);

		$path = preg_replace( '#/+#', '/', $path );

		if ( '/' !== substr( $path, 0, 1 ) ) {
			$path = '/' . $path;
		}

		return $path;
	}

	private static function get_preview_secret( $settings ) {
		if ( 'env' === $settings['secret_source'] ) {
			if ( defined( 'IGIHE_NEXTJS_PREVIEW_SECRET' ) && IGIHE_NEXTJS_PREVIEW_SECRET ) {
				return (string) IGIHE_NEXTJS_PREVIEW_SECRET;
			}

			$secret = getenv( 'IGIHE_NEXTJS_PREVIEW_SECRET' );
			return $secret ? (string) $secret : '';
		}

		if ( ! empty( $settings['option_secret'] ) ) {
			return self::decrypt_value( $settings['option_secret'] );
		}

		return '';
	}

	private static function build_preview_endpoint( $settings ) {
		$base = isset( $settings['next_base_url'] ) ? rtrim( $settings['next_base_url'], '/' ) : '';
		$path = isset( $settings['preview_api_path'] ) ? $settings['preview_api_path'] : '/api/draft';

		if ( '' === $base ) {
			return '';
		}

		return $base . self::sanitize_preview_path( $path );
	}

	private static function build_health_summary( $settings ) {
		$endpoint = self::build_preview_endpoint( $settings );
		$secret = self::get_preview_secret( $settings );

		return array(
			'next_url_ok' => self::is_valid_http_url( $endpoint ),
			'secret_ok' => ( '' !== $secret ),
		);
	}

	private static function is_valid_http_url( $url ) {
		if ( '' === $url ) {
			return false;
		}

		$validated = wp_http_validate_url( $url );
		if ( ! $validated ) {
			return false;
		}

		$parts = wp_parse_url( $validated );
		if ( empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}

		return true;
	}

	private static function log_action( $action, $status, $message ) {
		$logs = get_option( self::LOG_KEY, array() );
		$logs = is_array( $logs ) ? $logs : array();

		$logs[] = array(
			'time' => current_time( 'mysql' ),
			'action' => $action,
			'status' => $status,
			'message' => $message,
		);

		if ( count( $logs ) > 20 ) {
			$logs = array_slice( $logs, -20 );
		}

		update_option( self::LOG_KEY, $logs );
	}

	private static function get_logs() {
		$logs = get_option( self::LOG_KEY, array() );
		return is_array( $logs ) ? array_reverse( $logs ) : array();
	}

	private static function redirect( $key, $section, $is_error = false ) {
		$base = admin_url( 'admin.php?page=' . self::MENU_SLUG . '&nc_section=' . sanitize_key( $section ) );
		$query_key = $is_error ? 'nc_error' : 'nc_notice';
		$url = add_query_arg( $query_key, sanitize_key( $key ), $base );
		wp_safe_redirect( $url );
		exit;
	}

	private static function render_card_notice( $card, $section, $notice, $error ) {
		if ( $card !== $section ) {
			return;
		}

		if ( $notice ) {
			echo '<div class="nc-notice nc-notice-success">' . esc_html( $notice ) . '</div>';
		}

		if ( $error ) {
			echo '<div class="nc-notice nc-notice-error">' . esc_html( $error ) . '</div>';
		}
	}

	private static function get_nextjs_sample_handler() {
		return "// app/api/draft/route.ts\n"
			. "import { draftMode } from 'next/headers';\n"
			. "import { NextRequest, NextResponse } from 'next/server';\n\n"
			. "export async function GET(req: NextRequest) {\n"
			. "  const p = req.nextUrl.searchParams;\n"
			. "  const wpId = p.get('wp_id') || '';\n"
			. "  const type = p.get('type') || '';\n"
			. "  const slug = p.get('slug') || '';\n"
			. "  const status = p.get('status') || '';\n"
			. "  const path = p.get('path') || '/';\n"
			. "  const exp = p.get('exp') || '';\n"
			. "  const sig = p.get('sig') || '';\n"
			. "\n"
			. "  // 1) Validate exp and signature (HMAC SHA256).\n"
			. "  // 2) Reject if invalid.\n"
			. "  // 3) Enable draft mode.\n"
			. "  (await draftMode()).enable();\n"
			. "  return NextResponse.redirect(new URL(path, req.nextUrl.origin));\n"
			. "}\n";
	}

	private static function encrypt_value( $value ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return base64_encode( $value );
		}

		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		try {
			$iv = random_bytes( 16 );
		} catch ( \Exception $e ) {
			$iv = openssl_random_pseudo_bytes( 16 );
			if ( ! is_string( $iv ) || strlen( $iv ) !== 16 ) {
				return base64_encode( $value );
			}
		}
		$cipher = openssl_encrypt( $value, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return base64_encode( $value );
		}
		return base64_encode( $iv . $cipher );
	}

	private static function decrypt_value( $value ) {
		if ( ! $value ) {
			return '';
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			$decoded = base64_decode( (string) $value, true );
			return is_string( $decoded ) ? $decoded : '';
		}

		$data = base64_decode( (string) $value, true );
		if ( ! is_string( $data ) || strlen( $data ) < 17 ) {
			return '';
		}

		$iv = substr( $data, 0, 16 );
		$cipher = substr( $data, 16 );
		$key = hash( 'sha256', wp_salt( 'auth' ), true );
		$plain = openssl_decrypt( $cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
		return $plain ? $plain : '';
	}
}
