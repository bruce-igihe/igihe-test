<?php
/**
 * Igihe Comments Module
 *
 * A self-hosted comment system stored in a separate MySQL database.
 * Provides a REST API for Next.js, admin moderation, and a Commentics importer.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-igihe-comments-db.php';
require_once __DIR__ . '/class-igihe-comments-api.php';
require_once __DIR__ . '/class-igihe-comments-import.php';

/**
 * Class Igihe_Comments
 */
class Igihe_Comments {

	const MENU_SLUG    = 'igihe-comments';
	const PAGE_HOOK    = 'igihe_page_igihe-comments';
	const NONCE_ACTION = 'igihe_comments_save';

	// -------------------------------------------------------------------------
	// Init
	// -------------------------------------------------------------------------

	public static function init() {
		Igihe_Comments_API::init();
		Igihe_Comments_Import::init();

		add_action( 'admin_menu',            array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_igihe_comments_save_db',  array( __CLASS__, 'handle_save_db' ) );
		add_action( 'admin_post_igihe_comments_save_api', array( __CLASS__, 'handle_save_api' ) );
		add_action( 'admin_post_igihe_comments_save_source', array( __CLASS__, 'handle_save_source' ) );
		add_action( 'admin_post_igihe_comments_ensure_schema', array( __CLASS__, 'handle_ensure_schema' ) );

		// AJAX — inline actions not handled by Import class
		add_action( 'wp_ajax_igihe_comments_test_db',   array( __CLASS__, 'ajax_test_db' ) );
		add_action( 'wp_ajax_igihe_comments_moderate',  array( __CLASS__, 'ajax_moderate' ) );
	}

	// -------------------------------------------------------------------------
	// Admin menu
	// -------------------------------------------------------------------------

	public static function add_admin_menu() {
		add_submenu_page(
			'igihe-features',
			'Igihe Comments',
			'Comments',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_admin_page' )
		);
	}

	// -------------------------------------------------------------------------
	// Assets
	// -------------------------------------------------------------------------

	public static function enqueue_assets( $hook ) {
		if ( false === strpos( $hook, self::MENU_SLUG ) ) {
			return;
		}

		wp_enqueue_style(
			'igihe-comments-admin',
			IGIHE_CORE_URL . 'modules/igihe-comments/admin/css/igihe-comments.css',
			array(),
			IGIHE_CORE_VERSION
		);

		wp_enqueue_script(
			'igihe-comments-admin',
			IGIHE_CORE_URL . 'modules/igihe-comments/admin/js/igihe-comments.js',
			array( 'jquery' ),
			IGIHE_CORE_VERSION,
			true
		);

		wp_localize_script( 'igihe-comments-admin', 'igiheCmt', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'igihe_comments_nonce' ),
		) );
	}

	// -------------------------------------------------------------------------
	// POST handlers
	// -------------------------------------------------------------------------

	public static function handle_save_db() {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized.' );

		Igihe_Comments_DB::save_settings( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connection', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_save_api() {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized.' );

		$data = wp_unslash( $_POST );
		// Generate key if requested
		if ( ! empty( $_POST['generate_key'] ) ) {
			$data['api_key'] = Igihe_Comments_API::generate_api_key();
		}
		Igihe_Comments_API::save_settings( $data );
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connection', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_save_source() {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized.' );

		Igihe_Comments_Import::save_source_settings( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'import', 'saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_ensure_schema() {
		check_admin_referer( self::NONCE_ACTION );
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized.' );

		Igihe_Comments_DB::ensure_schema();
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'connection', 'schema' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// AJAX handlers
	// -------------------------------------------------------------------------

	public static function ajax_test_db() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized.' );

		$creds = array(
			'host'     => sanitize_text_field( wp_unslash( $_POST['host'] ?? '' ) ),
			'port'     => absint( wp_unslash( $_POST['port'] ?? 3306 ) ),
			'name'     => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'user'     => sanitize_text_field( wp_unslash( $_POST['user'] ?? '' ) ),
			'password' => (string) wp_unslash( $_POST['password'] ?? '' ),
		);

		$result = Igihe_Comments_DB::test_connection( $creds );
		if ( $result['ok'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		} else {
			wp_send_json_error( $result['message'] );
		}
	}

	public static function ajax_moderate() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized.' );

		$id     = (int) wp_unslash( $_POST['id'] ?? 0 );
		$action = sanitize_key( wp_unslash( $_POST['mod_action'] ?? '' ) );

		$allowed = array( 'approve', 'pending', 'spam', 'trash' );
		if ( ! in_array( $action, $allowed, true ) ) {
			wp_send_json_error( 'Invalid action.' );
		}

		$comment = Igihe_Comments_DB::get_comment( $id );
		if ( ! $comment ) {
			wp_send_json_error( 'Comment not found.' );
		}

		Igihe_Comments_DB::update_comment_status( $id, $action );
		Igihe_Comments_DB::refresh_page_count( $comment['page_id'] );

		wp_send_json_success( array( 'id' => $id, 'status' => $action ) );
	}

	// -------------------------------------------------------------------------
	// Admin page
	// -------------------------------------------------------------------------

	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$tab          = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		$saved        = ! empty( $_GET['saved'] );
		$schema_done  = ! empty( $_GET['schema'] );

		$db_settings  = Igihe_Comments_DB::get_settings();
		$api_settings = Igihe_Comments_API::get_settings();
		$src_settings = Igihe_Comments_Import::get_source_settings();

		$connected    = Igihe_Comments_DB::get_connection() !== false;
		$table_status = $connected ? Igihe_Comments_DB::table_status() : array();
		$global_stats = $connected ? Igihe_Comments_DB::get_global_stats() : array();
		$pending_count = $connected ? Igihe_Comments_DB::count_pending_total() : 0;
		$import_history = $connected ? Igihe_Comments_Import::get_import_history() : array();
		$active_import  = Igihe_Comments_Import::has_active_import();

		$tabs = array(
			'connection'  => 'Connection &amp; API',
			'import'      => 'Commentics Import',
			'moderation'  => 'Moderation' . ( $pending_count > 0 ? ' <span class="igihe-cmt-badge">' . $pending_count . '</span>' : '' ),
		);

		?>
		<div class="wrap igihe-content-model-wrap">
			<h1>Igihe Comments</h1>

			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
			<?php endif; ?>
			<?php if ( $schema_done ) : ?>
				<div class="notice notice-success is-dismissible"><p>Database tables verified / created.</p></div>
			<?php endif; ?>

			<!-- Tab nav -->
			<nav class="nav-tab-wrapper" style="margin-bottom:16px;">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => $slug ), admin_url( 'admin.php' ) ) ); ?>"
					   class="nav-tab<?php echo ( $tab === $slug ) ? ' nav-tab-active' : ''; ?>">
						<?php echo wp_kses_post( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'connection' === $tab ) : ?>
				<?php self::render_tab_connection( $db_settings, $api_settings, $connected, $table_status, $global_stats ); ?>
			<?php elseif ( 'import' === $tab ) : ?>
				<?php self::render_tab_import( $src_settings, $import_history, $active_import, $connected ); ?>
			<?php elseif ( 'moderation' === $tab ) : ?>
				<?php self::render_tab_moderation( $connected, $pending_count ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Connection & API
	// -------------------------------------------------------------------------

	private static function render_tab_connection( $db, $api, $connected, $table_status, $stats ) {
		$connected_class = $connected ? 'igihe-cmt-status-ok' : 'igihe-cmt-status-error';
		$connected_label = $connected ? 'Connected' : 'Not connected';

		$all_tables_ok = ! empty( $table_status ) && count( array_filter( $table_status, fn( $s ) => $s['exists'] ) ) === count( $table_status );
		?>
		<div class="igihe-content-model-grid">

			<!-- DB Connection card (span-3) -->
			<div class="igihe-content-model-card igihe-content-model-card-span-3">
				<h2>
					Target Database
					<span class="igihe-cmt-status-dot <?php echo esc_attr( $connected_class ); ?>" title="<?php echo esc_attr( $connected_label ); ?>"></span>
				</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="igihe_comments_save_db">
					<?php wp_nonce_field( self::NONCE_ACTION ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th><label for="igh_cmt_host">Host</label></th>
							<td><input type="text" id="igh_cmt_host" name="host" value="<?php echo esc_attr( $db['host'] ); ?>" class="regular-text" placeholder="127.0.0.1"></td>
						</tr>
						<tr>
							<th><label for="igh_cmt_port">Port</label></th>
							<td><input type="number" id="igh_cmt_port" name="port" value="<?php echo esc_attr( $db['port'] ); ?>" class="small-text" min="1" max="65535"></td>
						</tr>
						<tr>
							<th><label for="igh_cmt_name">Database name</label></th>
							<td><input type="text" id="igh_cmt_name" name="name" value="<?php echo esc_attr( $db['name'] ); ?>" class="regular-text"></td>
						</tr>
						<tr>
							<th><label for="igh_cmt_user">User</label></th>
							<td><input type="text" id="igh_cmt_user" name="user" value="<?php echo esc_attr( $db['user'] ); ?>" class="regular-text" autocomplete="off"></td>
						</tr>
						<tr>
							<th><label for="igh_cmt_pass">Password</label></th>
							<td><input type="password" id="igh_cmt_pass" name="password" value="" class="regular-text" autocomplete="off" placeholder="Leave blank to keep saved password"></td>
						</tr>
						<tr>
							<th><label for="igh_cmt_prefix">Table prefix</label></th>
							<td>
								<input type="text" id="igh_cmt_prefix" name="prefix" value="<?php echo esc_attr( $db['prefix'] ); ?>" class="small-text" placeholder="igh_cmt_">
								<p class="description">Only letters, numbers, and underscores. Must end with <code>_</code>.</p>
							</td>
						</tr>
					</table>

					<div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:center;">
						<?php submit_button( 'Save &amp; Connect', 'primary', 'submit', false ); ?>
						<button type="button" id="igihe-cmt-test-db" class="button">Test connection</button>
						<span id="igihe-cmt-test-db-result" style="font-size:13px;"></span>
					</div>
				</form>

				<?php if ( $connected ) : ?>
					<hr style="margin:16px 0;">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="igihe_comments_ensure_schema">
						<?php wp_nonce_field( self::NONCE_ACTION ); ?>
						<button type="submit" class="button<?php echo $all_tables_ok ? '' : ' button-primary'; ?>">
							<?php echo $all_tables_ok ? 'Verify tables' : 'Create / verify tables'; ?>
						</button>
						<p class="description" style="margin-top:6px;">Run this once after first connecting, and any time you update the plugin.</p>
					</form>
				<?php endif; ?>
			</div>

			<!-- API Settings card (span-3) -->
			<div class="igihe-content-model-card igihe-content-model-card-span-3">
				<h2>API Settings</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="igihe_comments_save_api">
					<?php wp_nonce_field( self::NONCE_ACTION ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th><label for="igh_api_key">API Key</label></th>
							<td>
								<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
									<input type="text" id="igh_api_key" name="api_key" value="<?php echo esc_attr( $api['api_key'] ); ?>"
									       class="large-text" autocomplete="off" style="font-family:monospace;">
									<button type="submit" name="generate_key" value="1" class="button" title="Replace the current key with a new random one">Generate new</button>
								</div>
								<p class="description">Send as <code>X-Igihe-Comments-Key</code> header from Next.js. Keep secret.</p>
							</td>
						</tr>
						<tr>
							<th>Public reading</th>
							<td>
								<label>
									<input type="checkbox" name="public_read" value="1" <?php checked( $api['public_read'] ); ?>>
									Allow GET /comments and /stats without an API key
								</label>
								<p class="description">Recommended: on. Next.js can cache responses without needing the secret key.</p>
							</td>
						</tr>
						<tr>
							<th>Auto-approve</th>
							<td>
								<label>
									<input type="checkbox" name="auto_approve" value="1" <?php checked( $api['auto_approve'] ); ?>>
									Automatically approve all new comments
								</label>
							</td>
						</tr>
						<tr>
							<th>Trust auto-approve</th>
							<td>
								<label>
									<input type="checkbox" name="trust_auto_approve" value="1" <?php checked( $api['trust_auto_approve'] ); ?>>
									Auto-approve comments from trusted commenters
								</label>
							</td>
						</tr>
						<tr>
							<th>Trusted proxy</th>
							<td>
								<label>
									<input type="checkbox" name="trusted_proxy" value="1" <?php checked( $api['trusted_proxy'] ); ?>>
									Read client IP from <code>X-Forwarded-For</code> / Cloudflare headers
								</label>
								<p class="description">Only enable if your server sits behind a trusted reverse proxy.</p>
							</td>
						</tr>
					</table>

					<?php submit_button( 'Save API Settings', 'primary', 'submit', false ); ?>
				</form>
			</div>

			<!-- Table status card (span-2) -->
			<?php if ( $connected ) : ?>
			<div class="igihe-content-model-card igihe-content-model-card-span-2">
				<h2>Table Status</h2>
				<table class="widefat striped" style="font-size:13px;">
					<thead>
						<tr><th>Table</th><th>Exists</th><th>Rows</th></tr>
					</thead>
					<tbody>
					<?php foreach ( $table_status as $base => $info ) : ?>
						<tr>
							<td><code><?php echo esc_html( Igihe_Comments_DB::table( $base ) ); ?></code></td>
							<td><?php echo $info['exists'] ? '<span style="color:#00733a;">✓</span>' : '<span style="color:#d63638;">✗</span>'; ?></td>
							<td><?php echo esc_html( $info['exists'] ? number_format( $info['count'] ) : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>

			<!-- Stats card (span-4) -->
			<?php if ( $connected && ! empty( $stats ) ) : ?>
			<div class="igihe-content-model-card igihe-content-model-card-span-4">
				<h2>Statistics</h2>
				<table class="widefat striped" style="font-size:13px;">
					<tbody>
						<tr class="<?php echo $stats['approved'] > 0 ? 'igihe-ps-stat-highlight' : ''; ?>">
							<td>Approved comments</td>
							<td><strong><?php echo number_format( $stats['approved'] ?? 0 ); ?></strong></td>
						</tr>
						<tr class="<?php echo ( $stats['pending'] ?? 0 ) > 0 ? 'igihe-ps-stat-error' : ''; ?>">
							<td>Pending review</td>
							<td><strong><?php echo number_format( $stats['pending'] ?? 0 ); ?></strong></td>
						</tr>
						<tr><td>Spam</td><td><?php echo number_format( $stats['spam'] ?? 0 ); ?></td></tr>
						<tr><td>Trash</td><td><?php echo number_format( $stats['trash'] ?? 0 ); ?></td></tr>
						<tr><td>Total comments</td><td><?php echo number_format( $stats['total'] ?? 0 ); ?></td></tr>
						<tr><td>Pages tracked</td><td><?php echo number_format( $stats['pages'] ?? 0 ); ?></td></tr>
						<tr><td>Unique commenters</td><td><?php echo number_format( $stats['commenters'] ?? 0 ); ?></td></tr>
					</tbody>
				</table>
			</div>
			<?php endif; ?>

		</div><!-- .igihe-content-model-grid -->
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Commentics Import
	// -------------------------------------------------------------------------

	private static function render_tab_import( $src, $history, $active_import, $connected ) {
		if ( ! $connected ) {
			echo '<div class="notice notice-warning inline"><p>Connect and verify the target database first (Connection &amp; API tab).</p></div>';
		}
		?>
		<div class="igihe-content-model-grid">

			<!-- Source credentials card (span-3) -->
			<div class="igihe-content-model-card igihe-content-model-card-span-3">
				<h2>Commentics Source Database</h2>
				<p class="description" style="margin-bottom:12px;">
					Enter the credentials for the <strong>old Commentics database</strong> (e.g. the one used by <code>en.igihe.com</code>).
					The importer auto-detects the schema version and imports only approved comments.
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="igihe_comments_save_source">
					<?php wp_nonce_field( self::NONCE_ACTION ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th><label for="igh_src_host">Host</label></th>
							<td><input type="text" id="igh_src_host" name="host" value="<?php echo esc_attr( $src['host'] ); ?>" class="regular-text" placeholder="127.0.0.1"></td>
						</tr>
						<tr>
							<th><label for="igh_src_port">Port</label></th>
							<td><input type="number" id="igh_src_port" name="port" value="<?php echo esc_attr( $src['port'] ); ?>" class="small-text" min="1" max="65535"></td>
						</tr>
						<tr>
							<th><label for="igh_src_name">Database name</label></th>
							<td><input type="text" id="igh_src_name" name="name" value="<?php echo esc_attr( $src['name'] ); ?>" class="regular-text"></td>
						</tr>
						<tr>
							<th><label for="igh_src_user">User</label></th>
							<td><input type="text" id="igh_src_user" name="user" value="<?php echo esc_attr( $src['user'] ); ?>" class="regular-text" autocomplete="off"></td>
						</tr>
						<tr>
							<th><label for="igh_src_pass">Password</label></th>
							<td><input type="password" id="igh_src_pass" name="password" value="" class="regular-text" autocomplete="off" placeholder="Leave blank to keep saved password"></td>
						</tr>
						<tr>
							<th><label for="igh_src_prefix">Table prefix</label></th>
							<td>
								<input type="text" id="igh_src_prefix" name="prefix" value="<?php echo esc_attr( $src['prefix'] ); ?>" class="small-text" placeholder="cmtx_">
								<p class="description">Usually <code>cmtx_</code> (Commentics default) or <code>cm_</code> (older installs).</p>
							</td>
						</tr>
					</table>

					<div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:center;">
						<?php submit_button( 'Save Source Settings', 'secondary', 'submit', false ); ?>
						<button type="button" id="igihe-cmt-test-source" class="button">Test &amp; detect schema</button>
						<span id="igihe-cmt-test-source-result" style="font-size:13px;"></span>
					</div>
				</form>
			</div>

			<!-- Import control card (span-3) -->
			<div class="igihe-content-model-card igihe-content-model-card-span-3">
				<h2>Run Import</h2>

				<?php if ( $active_import ) : ?>
					<div class="notice notice-warning inline" style="margin-bottom:12px;">
						<p><strong>Import in progress.</strong> Resume the page or click Stop below.</p>
					</div>
				<?php endif; ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="igh_import_batch">Batch size</label></th>
						<td>
							<input type="number" id="igh_import_batch" value="200" class="small-text" min="10" max="1000">
							<p class="description">Comments processed per AJAX request. Reduce if you get timeouts.</p>
						</td>
					</tr>
				</table>

				<!-- Progress area -->
				<div id="igihe-cmt-import-progress" style="display:none;margin:12px 0;">
					<div class="igihe-cmt-progress-bar-wrap">
						<div class="igihe-cmt-progress-bar" id="igihe-cmt-progress-bar" style="width:0%"></div>
					</div>
					<p class="description" id="igihe-cmt-progress-label" style="margin-top:4px;">0 / 0 imported</p>
				</div>
				<div id="igihe-cmt-import-done" style="display:none;" class="notice notice-success inline"><p id="igihe-cmt-import-done-msg"></p></div>
				<div id="igihe-cmt-import-error" style="display:none;" class="notice notice-error inline"><p id="igihe-cmt-import-error-msg"></p></div>

				<div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;">
					<button type="button" id="igihe-cmt-import-start" class="button button-primary" <?php echo ! $connected ? 'disabled' : ''; ?>>
						<?php echo $active_import ? 'Resume import' : 'Start import'; ?>
					</button>
					<button type="button" id="igihe-cmt-import-stop" class="button" style="<?php echo $active_import ? '' : 'display:none;'; ?>">Stop import</button>
				</div>
				<p class="description" style="margin-top:8px;">
					The importer skips already-imported comments (by source ID), so it is safe to run multiple times
					or to resume a stopped import.
				</p>
			</div>

			<!-- Import history card (span-6) -->
			<div class="igihe-content-model-card igihe-content-model-card-span-6">
				<h2>Import History</h2>
				<?php if ( empty( $history ) ) : ?>
					<p class="description">No imports have been run yet.</p>
				<?php else : ?>
					<table class="widefat striped" style="font-size:13px;">
						<thead>
							<tr>
								<th>#</th>
								<th>Source</th>
								<th>Status</th>
								<th>Total</th>
								<th>Imported</th>
								<th>Skipped</th>
								<th>Failed</th>
								<th>Started</th>
								<th>Finished</th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $history as $run ) : ?>
							<tr>
								<td><?php echo (int) $run['id']; ?></td>
								<td><?php echo esc_html( $run['source'] ); ?></td>
								<td>
									<?php
									$sc = array( 'done' => '#00733a', 'running' => '#2271b1', 'failed' => '#d63638' );
									$sc_color = $sc[ $run['status'] ] ?? '#50575e';
									?>
									<span style="color:<?php echo esc_attr( $sc_color ); ?>;font-weight:600;"><?php echo esc_html( ucfirst( $run['status'] ) ); ?></span>
								</td>
								<td><?php echo number_format( (int) $run['total'] ); ?></td>
								<td><?php echo number_format( (int) $run['imported'] ); ?></td>
								<td><?php echo number_format( (int) $run['skipped'] ); ?></td>
								<td><?php echo number_format( (int) $run['failed'] ); ?></td>
								<td><?php echo esc_html( $run['started_at'] ); ?></td>
								<td><?php echo esc_html( $run['finished_at'] ?? '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

		</div><!-- .igihe-content-model-grid -->
		<?php
	}

	// -------------------------------------------------------------------------
	// Tab: Moderation
	// -------------------------------------------------------------------------

	private static function render_tab_moderation( $connected, $pending_count ) {
		if ( ! $connected ) {
			echo '<div class="notice notice-warning inline"><p>Connect the target database first.</p></div>';
			return;
		}

		$status   = isset( $_GET['mod_status'] ) ? sanitize_key( $_GET['mod_status'] ) : 'pending';
		$per_page = 50;
		$pg       = max( 1, (int) ( $_GET['mod_page'] ?? 1 ) );
		$offset   = ( $pg - 1 ) * $per_page;

		$statuses   = array( 'pending', 'approved', 'spam', 'trash' );
		$comments   = Igihe_Comments_DB::get_comments_for_moderation( $status, $per_page, $offset );
		$total      = Igihe_Comments_DB::count_moderation_queue( $status );
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );

		?>
		<div class="igihe-content-model-grid">
			<div class="igihe-content-model-card igihe-content-model-card-span-6">
				<div style="display:flex;gap:12px;margin-bottom:12px;flex-wrap:wrap;align-items:center;">
					<?php foreach ( $statuses as $s ) : ?>
						<?php $cnt = Igihe_Comments_DB::count_moderation_queue( $s ); ?>
						<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'moderation', 'mod_status' => $s ), admin_url( 'admin.php' ) ) ); ?>"
						   class="button<?php echo $status === $s ? ' button-primary' : ''; ?>">
							<?php echo esc_html( ucfirst( $s ) ); ?>
							<?php if ( $cnt > 0 ) : ?>
								<span class="igihe-cmt-badge" style="<?php echo $status === $s ? 'background:#fff;color:#2271b1;' : ''; ?>"><?php echo (int) $cnt; ?></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
					<span style="margin-left:auto;font-size:13px;color:#50575e;">
						<?php echo number_format( $total ); ?> comment<?php echo $total !== 1 ? 's' : ''; ?>
					</span>
				</div>

				<?php if ( empty( $comments ) ) : ?>
					<p class="description">No <?php echo esc_html( $status ); ?> comments.</p>
				<?php else : ?>
					<table class="widefat" style="font-size:13px;">
						<thead>
							<tr>
								<th style="width:140px;">Author</th>
								<th>Comment</th>
								<th style="width:160px;">Page</th>
								<th style="width:120px;">Date</th>
								<th style="width:180px;">Actions</th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $comments as $c ) :
							$avatar_url = 'https://www.gravatar.com/avatar/' . esc_attr( $c['email_hash'] ) . '?s=32&d=mp&r=g';
						?>
							<tr id="igihe-cmt-row-<?php echo (int) $c['id']; ?>">
								<td>
									<div style="display:flex;align-items:center;gap:6px;">
										<img src="<?php echo esc_url( $avatar_url ); ?>" alt="" width="32" height="32" style="border-radius:50%;">
										<div>
											<strong><?php echo esc_html( $c['commenter_name'] ); ?></strong>
											<?php if ( $c['is_trusted'] ) : ?><br><span style="color:#00733a;font-size:11px;">Trusted</span><?php endif; ?>
											<?php if ( $c['is_banned'] ) : ?><br><span style="color:#d63638;font-size:11px;">Banned</span><?php endif; ?>
										</div>
									</div>
								</td>
								<td>
									<div style="max-width:400px;">
										<?php echo wp_kses_post( $c['content_html'] ); ?>
									</div>
									<?php if ( $c['parent_id'] > 0 ) : ?>
										<span style="font-size:11px;color:#50575e;">↩ Reply to #<?php echo (int) $c['parent_id']; ?></span>
									<?php endif; ?>
								</td>
								<td style="font-size:12px;">
									<span title="<?php echo esc_attr( $c['page_identifier'] ); ?>">
										<?php echo esc_html( wp_trim_words( $c['page_title'] ?: $c['page_identifier'], 5 ) ); ?>
									</span>
								</td>
								<td style="font-size:12px;"><?php echo esc_html( $c['created_at'] ); ?></td>
								<td>
									<div class="igihe-cmt-mod-actions" data-id="<?php echo (int) $c['id']; ?>" data-page="<?php echo (int) $c['page_id']; ?>">
										<?php if ( 'approved' !== $c['status'] ) : ?>
											<button class="button button-small igihe-cmt-mod-btn" data-action="approve">Approve</button>
										<?php endif; ?>
										<?php if ( 'pending' !== $c['status'] ) : ?>
											<button class="button button-small igihe-cmt-mod-btn" data-action="pending">Pending</button>
										<?php endif; ?>
										<?php if ( 'spam' !== $c['status'] ) : ?>
											<button class="button button-small igihe-cmt-mod-btn" data-action="spam">Spam</button>
										<?php endif; ?>
										<?php if ( 'trash' !== $c['status'] ) : ?>
											<button class="button button-small igihe-cmt-mod-btn" data-action="trash" style="color:#d63638;">Trash</button>
										<?php endif; ?>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>

					<!-- Pagination -->
					<?php if ( $total_pages > 1 ) : ?>
						<div style="margin-top:12px;display:flex;gap:4px;flex-wrap:wrap;">
							<?php for ( $p = 1; $p <= $total_pages; $p++ ) : ?>
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::MENU_SLUG, 'tab' => 'moderation', 'mod_status' => $status, 'mod_page' => $p ), admin_url( 'admin.php' ) ) ); ?>"
								   class="button button-small<?php echo $p === $pg ? ' button-primary' : ''; ?>">
									<?php echo $p; ?>
								</a>
							<?php endfor; ?>
						</div>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
