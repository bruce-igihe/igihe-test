<?php
/**
 * Content Model Module
 *
 * Owns core post types, taxonomies and custom fields previously managed by SCF/ACF.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-content-model-post-types.php';
require_once __DIR__ . '/class-content-model-taxonomies.php';
require_once __DIR__ . '/class-content-model-byline.php';
require_once __DIR__ . '/class-content-model-ps-reconciliation.php';
require_once __DIR__ . '/class-content-model-post-limits.php';

class Content_Model {

	const MENU_SLUG = 'igihe-content-model';
	const TAXONOMY_BYLINE = 'byline';
	const TERM_META_BYLINE_IMAGE = 'byline_image';
	const TERM_META_BYLINE_USER  = 'byline_user_id';
	const OPTION_BYLINE_CONTROL = 'igihe_core_byline_control';
	const OPTION_POST_LIMIT_RULES = 'igihe_content_model_post_limit_rules';
	const NOTICE_TRANSIENT_PREFIX = 'igihe_content_model_notice_';
	private static $updating_post_status = false;
	private static $enforcing_post_limits = false;

	use Content_Model_Post_Types;
	use Content_Model_Taxonomies;
	use Content_Model_Byline;
	use Content_Model_PS_Reconciliation;
	use Content_Model_Post_Limits;

	/**
	 * Initialize module hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_taxonomies' ), 9 );
		add_action( 'init', array( __CLASS__, 'register_post_types' ), 9 );
		add_action( 'init', array( __CLASS__, 'attach_byline_to_all_supported_post_types' ), 30 );
		add_action( 'init', array( __CLASS__, 'register_meta' ), 20 );
		add_action( 'init', array( __CLASS__, 'register_byline_term_meta' ), 20 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_fields' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_meta_boxes' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'save_post_meta' ), 10, 2 );
		add_action( 'save_post', array( __CLASS__, 'save_post_type_switch' ), 5, 2 );
		add_action( 'save_post', array( __CLASS__, 'auto_assign_byline_from_post_author' ), 30, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'enforce_post_limit_rules_on_publish' ), 20, 3 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_admin_notices' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ), 30 );
		add_action( 'admin_post_igihe_content_model_cleanup_legacy', array( __CLASS__, 'handle_cleanup_legacy' ) );
		add_action( 'admin_post_igihe_sync_byline_users', array( __CLASS__, 'handle_sync_byline_users' ) );
		add_action( 'admin_post_igihe_assign_posts_to_bylines', array( __CLASS__, 'handle_assign_posts_to_bylines' ) );
		add_action( 'admin_post_igihe_save_byline_control', array( __CLASS__, 'handle_save_byline_control' ) );
		add_action( 'init', array( __CLASS__, 'init_ps_taxonomy' ), 9 );
		add_action( 'wp_ajax_igihe_ps_import_start', array( __CLASS__, 'ajax_ps_import_start' ) );
		add_action( 'wp_ajax_igihe_ps_import_batch', array( __CLASS__, 'ajax_ps_import_batch' ) );
		add_action( 'wp_ajax_igihe_ps_import_reset', array( __CLASS__, 'ajax_ps_import_reset' ) );
		add_action( 'wp_ajax_igihe_ps_search_bylines', array( __CLASS__, 'ajax_ps_search_bylines' ) );
		add_action( 'admin_post_igihe_ps_auto_map', array( __CLASS__, 'handle_ps_auto_map' ) );
		add_action( 'admin_post_igihe_ps_create_missing_bylines', array( __CLASS__, 'handle_ps_create_missing_bylines' ) );
		add_action( 'admin_post_igihe_ps_save_mappings', array( __CLASS__, 'handle_ps_save_mappings' ) );
		add_action( 'admin_post_igihe_ps_apply', array( __CLASS__, 'handle_ps_apply' ) );
		add_action( 'admin_post_igihe_ps_rollback', array( __CLASS__, 'handle_ps_rollback' ) );
		add_action( 'admin_post_igihe_ps_cleanup', array( __CLASS__, 'handle_ps_cleanup' ) );
		add_action( 'admin_post_igihe_save_post_limit_rules', array( __CLASS__, 'handle_save_post_limit_rules' ) );
		add_action( 'admin_post_igihe_sync_post_limit_rules', array( __CLASS__, 'handle_sync_post_limit_rules' ) );

		// Post type switcher bulk action (deferred to admin_init so CPTs are registered).
		add_action( 'admin_init', array( __CLASS__, 'register_bulk_post_type_hooks' ) );

		// Byline taxonomy term meta UI.
		add_action( 'byline_add_form_fields', array( __CLASS__, 'render_byline_term_add_fields' ) );
		add_action( 'byline_edit_form_fields', array( __CLASS__, 'render_byline_term_edit_fields' ), 10, 2 );
		add_action( 'created_byline', array( __CLASS__, 'save_byline_term_meta' ) );
		add_action( 'edited_byline', array( __CLASS__, 'save_byline_term_meta' ) );
		add_filter( 'manage_edit-byline_columns', array( __CLASS__, 'byline_term_columns' ) );
		add_filter( 'manage_byline_custom_column', array( __CLASS__, 'byline_term_column_content' ), 10, 3 );

		// Auto-sync byline directory when enabled.
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ) );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
		add_action( 'set_user_role', array( __CLASS__, 'on_user_role_change' ), 10, 3 );
		add_action( 'delete_user', array( __CLASS__, 'on_user_deleted' ) );
	}
	/**
	 * Enqueue admin assets.
	 *
	 * @param string $hook Current hook.
	 * @return void
	 */
	public static function enqueue_admin_assets( $hook ) {
		$allowed_hooks = array( 'post.php', 'post-new.php', 'igihe-core_page_' . self::MENU_SLUG, 'edit-tags.php', 'term.php' );
		if ( ! in_array( $hook, $allowed_hooks, true ) ) {
			return;
		}

		// On taxonomy screens, only load for the byline taxonomy.
		if ( in_array( $hook, array( 'edit-tags.php', 'term.php' ), true ) ) {
			$taxonomy = isset( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : '';
			if ( self::TAXONOMY_BYLINE !== $taxonomy ) {
				return;
			}
		}

		wp_enqueue_media();

		$css_path = IGIHE_CORE_PATH . 'modules/content-model/admin/css/content-model.css';
		$js_path  = IGIHE_CORE_PATH . 'modules/content-model/admin/js/content-model.js';

		wp_enqueue_style(
			'igihe-content-model',
			IGIHE_CORE_URL . 'modules/content-model/admin/css/content-model.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : IGIHE_CORE_VERSION
		);

		wp_enqueue_script(
			'igihe-content-model',
			IGIHE_CORE_URL . 'modules/content-model/admin/js/content-model.js',
			array( 'jquery', 'jquery-ui-autocomplete' ),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : IGIHE_CORE_VERSION,
			true
		);

		wp_localize_script( 'igihe-content-model', 'igihePsImport', array(
			'nonce'             => wp_create_nonce( 'igihe_ps_import' ),
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'bylineSearchNonce' => wp_create_nonce( 'igihe_ps_byline_search' ),
		) );
	}
	/**
	 * Add content model submenu page.
	 *
	 * @return void
	 */
	public static function add_admin_menu() {
		add_submenu_page(
			'igihe-features',
			'Content Model',
			'Content Model',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_admin_page' )
		);
	}

	/**
	 * Render content model admin page.
	 *
	 * @return void
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$post_type_counts = array();
		foreach ( array( 'advertisement', 'advertorial', 'announcement', 'fact-of-the-day', 'opinion' ) as $type ) {
			$post_type_counts[ $type ] = wp_count_posts( $type )->publish + wp_count_posts( $type )->draft + wp_count_posts( $type )->pending + wp_count_posts( $type )->private;
		}

		$deleted      = isset( $_GET['deleted_scf_records'] ) ? absint( $_GET['deleted_scf_records'] ) : 0;
		$cleanup_error = isset( $_GET['cleanup_error'] ) ? sanitize_key( wp_unslash( $_GET['cleanup_error'] ) ) : '';
		$bylines_synced  = isset( $_GET['igihe_bylines_synced'] ) ? absint( $_GET['igihe_bylines_synced'] ) : -1;
		$bylines_assigned = isset( $_GET['igihe_bylines_assigned'] ) ? absint( $_GET['igihe_bylines_assigned'] ) : -1;
		$limit_rules_saved = isset( $_GET['igihe_post_limit_rules_saved'] ) ? absint( $_GET['igihe_post_limit_rules_saved'] ) : -1;
		$limit_rules_sync_actions = isset( $_GET['igihe_post_limit_sync_actions'] ) ? absint( $_GET['igihe_post_limit_sync_actions'] ) : -1;
		$limit_rules_sync_dry = isset( $_GET['igihe_post_limit_sync_dry'] ) ? absint( $_GET['igihe_post_limit_sync_dry'] ) : 0;
		$legacy_stats = self::get_legacy_schema_stats();
		$default_max_id = $legacy_stats['max_id'] > 0 ? $legacy_stats['max_id'] : 100000;
		$post_limit_rules = self::get_post_limit_rules();
		$post_types_for_rules = self::get_post_types_for_limit_rules();
		$taxonomies_for_rules = self::get_taxonomies_for_limit_rules();
		$byline_summary    = self::get_byline_control_summary();
		$ps_import_state   = self::get_ps_import_state();
		$ps_mapping_stats  = self::get_ps_mapping_stats();
		$ps_map_filter     = isset( $_GET['ps_map_filter'] ) ? sanitize_key( wp_unslash( $_GET['ps_map_filter'] ) ) : '';
		$ps_map_page       = max( 0, isset( $_GET['ps_map_page'] ) ? (int) wp_unslash( $_GET['ps_map_page'] ) : 0 );
		$ps_mapping_terms  = self::get_ps_mapping_terms( 50, $ps_map_page * 50, $ps_map_filter );
		$ps_apply_preview  = self::get_ps_apply_preview();

		ob_start();
		?>
		<div class="wrap igihe-content-model-wrap">
			<h1>Content Model</h1>
			<?php if ( $deleted > 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Removed %d legacy SCF/ACF schema records.', $deleted ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $cleanup_error !== '' ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( self::get_cleanup_error_message( $cleanup_error ) ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( $bylines_synced >= 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Synced %d users with posts to byline terms.', $bylines_synced ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $bylines_assigned >= 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Assigned byline terms to %d existing posts.', $bylines_assigned ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $limit_rules_saved >= 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Saved %d post limit rule(s).', $limit_rules_saved ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( $limit_rules_sync_actions >= 0 ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( $limit_rules_sync_dry ? 'Post limit dry run would apply %d action(s).' : 'Post limit sync applied %d action(s).', $limit_rules_sync_actions ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_bylines_settings_saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>Byline control settings saved.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_auto_mapped'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Auto-map complete: %d PS terms mapped to bylines.', (int) $_GET['igihe_ps_auto_mapped'] ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_saved_mappings'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Mappings saved: %d updated%s.', (int) $_GET['igihe_ps_saved_mappings'], isset( $_GET['igihe_ps_created_bylines'] ) && (int) $_GET['igihe_ps_created_bylines'] > 0 ? sprintf( ', %d new byline term(s) created', (int) $_GET['igihe_ps_created_bylines'] ) : '' ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_applied'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'PS bylines applied. %d posts updated.', isset( $_GET['igihe_ps_changed'] ) ? (int) $_GET['igihe_ps_changed'] : 0 ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_rolled_back'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Rollback complete. %d posts restored.', isset( $_GET['igihe_ps_restored'] ) ? (int) $_GET['igihe_ps_restored'] : 0 ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_cleaned'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p>PS reconciliation data has been reset.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_created_missing'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( 'Created %d new byline term(s) for unmatched PS values. All pending PS terms are now mapped.', (int) $_GET['igihe_ps_created_missing'] ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_ps_error'] ) ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php echo esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['igihe_ps_error'] ) ) ) ); ?></p></div>
			<?php endif; ?>

			<div class="igihe-content-model-grid">
				<div class="igihe-content-model-card igihe-content-model-card-span-2">
					<h2>Registered Post Types</h2>
					<table class="widefat striped">
						<thead><tr><th>Post Type</th><th>Count</th></tr></thead>
						<tbody>
							<?php foreach ( $post_type_counts as $type => $count ) : ?>
								<tr>
									<td><code><?php echo esc_html( $type ); ?></code></td>
									<td><?php echo esc_html( (string) $count ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div class="igihe-content-model-card igihe-content-model-card-span-2">
					<h2>Byline Control</h2>
					<p class="description">Use <code>byline</code> taxonomy terms as the public author directory. This supports both WordPress users and external authors.</p>
					<table class="widefat striped igihe-mb-12">
						<tbody>
							<tr><td>Users with posts</td><td><strong><?php echo esc_html( (string) $byline_summary['users_with_posts'] ); ?></strong></td></tr>
							<tr><td>Byline terms</td><td><strong><?php echo esc_html( (string) $byline_summary['term_count'] ); ?></strong></td></tr>
							<tr><td>Last sync</td><td><strong><?php echo $byline_summary['last_synced_at'] !== '' ? esc_html( $byline_summary['last_synced_at'] ) : 'Never'; ?></strong></td></tr>
							<tr><td>Last synced count</td><td><strong><?php echo esc_html( (string) $byline_summary['last_synced_count'] ); ?></strong></td></tr>
							<tr><td>Last assignment</td><td><strong><?php echo $byline_summary['last_assigned_at'] !== '' ? esc_html( $byline_summary['last_assigned_at'] ) : 'Never'; ?></strong></td></tr>
							<tr><td>Last assigned posts</td><td><strong><?php echo esc_html( (string) $byline_summary['last_assigned_count'] ); ?></strong></td></tr>
						</tbody>
					</table>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-mb-12">
						<?php wp_nonce_field( 'igihe_save_byline_control' ); ?>
						<input type="hidden" name="action" value="igihe_save_byline_control" />
						<label class="igihe-core-checkbox">
							<input type="checkbox" name="auto_sync_enabled" value="1" <?php checked( ! empty( $byline_summary['auto_sync_enabled'] ) ); ?> />
							Enable automatic byline sync on user create/update/role change.
						</label>
						<p><button type="submit" class="button button-primary">Save Byline Control</button></p>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_sync_byline_users' ); ?>
						<input type="hidden" name="action" value="igihe_sync_byline_users" />
						<input type="hidden" name="redirect" value="<?php echo esc_attr( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>" />
						<button type="submit" class="button button-secondary">Sync Users to Bylines</button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-mt-8">
						<?php wp_nonce_field( 'igihe_assign_posts_to_bylines' ); ?>
						<input type="hidden" name="action" value="igihe_assign_posts_to_bylines" />
						<input type="hidden" name="redirect" value="<?php echo esc_attr( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ); ?>" />
						<button type="submit" class="button button-secondary">Assign Posts to Bylines</button>
					</form>
				</div>

				<div class="igihe-content-model-card igihe-content-model-card-span-2">
					<h2>Custom Fields</h2>
					<p>Custom fields are now managed natively in IGIHE Core metaboxes and stored as plain WordPress post meta.</p>
					<ul>
						<li><code>advertisement</code>: <code>ads_image</code>, <code>igh_ad_url</code></li>
						<li><code>announcement</code>: <code>file</code></li>
						<li><code>opinion</code>/<code>post</code>: <code>contributor_name</code>, <code>contributor_image</code></li>
						<li><code>post</code>: <code>surtitre</code>, <code>soustitre</code>, <code>descriptif</code>, <code>ps</code>, <code>nom_site</code>, <code>url_site</code></li>
					</ul>
				</div>

				<div class="igihe-content-model-card igihe-content-model-card-span-4">
					<h2>Post Limits</h2>
					<p>Enforce published-post limits by post type and taxonomy conditions. When a new post is published, older matching posts are adjusted according to the selected action.</p>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_save_post_limit_rules' ); ?>
						<input type="hidden" name="action" value="igihe_save_post_limit_rules" />
						<div id="igihe-post-limit-rules" data-taxonomies="<?php echo esc_attr( wp_json_encode( $taxonomies_for_rules ) ); ?>">
							<table class="widefat striped">
								<thead>
									<tr>
										<th class="igihe-plr-col-on"     scope="col">On</th>
										<th class="igihe-plr-col-type"   scope="col">Post Type</th>
										<th class="igihe-plr-col-tax"    scope="col">Taxonomy</th>
										<th class="igihe-plr-col-cond"   scope="col">Condition</th>
										<th class="igihe-plr-col-terms"  scope="col">Terms (IDs)</th>
										<th class="igihe-plr-col-limit"  scope="col">Limit</th>
										<th class="igihe-plr-col-action" scope="col">Action</th>
										<th class="igihe-plr-col-move"   scope="col">Move To Term ID</th>
									</tr>
								</thead>
								<tbody id="igihe-post-limit-rules-body">
									<?php
									$rows = ! empty( $post_limit_rules ) ? $post_limit_rules : array(
										array(
											'enabled' => 1,
											'post_type' => 'advertisement',
											'taxonomy' => 'category',
											'match_mode' => 'all_terms',
											'term_ids' => array(),
											'limit' => 1,
											'overflow_action' => 'draft_post',
											'fallback_term_id' => 0,
											'protect_current_post' => 1,
										),
									);
									foreach ( $rows as $idx => $rule ) :
										self::render_post_limit_rule_row( $idx, $rule, $post_types_for_rules, $taxonomies_for_rules );
									endforeach;
									?>
								</tbody>
							</table>
							<p class="igihe-mt-10">
								<button type="button" class="button" id="igihe-add-post-limit-rule">Add Rule</button>
							</p>
						</div>
						<p class="description">
							`remove_matching_terms` and `move_to_term` are valid only with `include_terms`. `move_to_term` requires a fallback term ID in the same taxonomy.
						</p>
						<p>
							<button type="submit" class="button button-primary">Save Settings</button>
						</p>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					      data-confirm="<?php esc_attr_e( 'Run post-limit sync on existing content?', 'igihe-core' ); ?>">
						<?php wp_nonce_field( 'igihe_sync_post_limit_rules' ); ?>
						<input type="hidden" name="action" value="igihe_sync_post_limit_rules" />
						<label class="igihe-label-block">
							<input type="checkbox" name="dry_run" value="1" checked />
							Dry run first (recommended)
						</label>
						<button type="submit" class="button button-secondary">Sync Now</button>
					</form>
				</div>

				<div class="igihe-content-model-card <?php echo $legacy_stats['count'] > 0 ? 'igihe-content-model-card-danger' : ''; ?> igihe-content-model-card-span-2">
					<h2>Legacy SCF Cleanup</h2>
					<p>Use this only after validating that SCF is no longer required. This removes legacy schema records that can cause article ID collisions during preserve-ID migration.</p>
					<p>
						<strong>Detected legacy schema records:</strong>
						<?php echo esc_html( (string) $legacy_stats['count'] ); ?>
						<?php if ( $legacy_stats['count'] > 0 ) : ?>
							(IDs <?php echo esc_html( (string) $legacy_stats['min_id'] ); ?> - <?php echo esc_html( (string) $legacy_stats['max_id'] ); ?>)
						<?php endif; ?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_content_model_cleanup_legacy' ); ?>
						<input type="hidden" name="action" value="igihe_content_model_cleanup_legacy" />
						<p>
							<label for="igihe_cleanup_max_id"><strong>Delete only IDs up to</strong></label><br />
							<input type="number" min="1" id="igihe_cleanup_max_id" name="max_id" value="<?php echo esc_attr( (string) $default_max_id ); ?>" />
						</p>
						<p>
							<label>
								<input type="checkbox" name="confirm_cleanup" value="1" />
								I confirm this irreversible cleanup.
							</label>
						</p>
						<button type="submit" class="button button-secondary"
						        <?php disabled( $legacy_stats['count'] === 0 ); ?>
						        data-confirm="<?php esc_attr_e( 'Remove legacy SCF schema records now? This cannot be undone.', 'igihe-core' ); ?>">
							Remove Legacy SCF Schema Records
						</button>
					</form>
				</div>

				<?php self::render_ps_card( $ps_import_state, $ps_mapping_stats, $ps_mapping_terms, $ps_apply_preview ); ?>

			</div>
		</div>
		<?php
		echo ob_get_clean();
	}

	/**
	 * Remove legacy SCF/ACF schema posts that occupy low IDs.
	 *
	 * @return void
	 */
	public static function handle_cleanup_legacy() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}

		check_admin_referer( 'igihe_content_model_cleanup_legacy' );

		$max_id = isset( $_POST['max_id'] ) ? absint( wp_unslash( $_POST['max_id'] ) ) : 0;
		$confirm = isset( $_POST['confirm_cleanup'] ) && wp_unslash( $_POST['confirm_cleanup'] ) === '1';

		if ( ! $confirm ) {
			self::redirect_cleanup_error( 'confirm' );
		}

		if ( $max_id <= 0 ) {
			self::redirect_cleanup_error( 'maxid' );
		}

		global $wpdb;
		$types = array( 'acf-field', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$prepare_args = array_merge( $types, array( $max_id ) );
		$select_sql = call_user_func_array(
			array( $wpdb, 'prepare' ),
			array_merge(
				array( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) AND ID <= %d" ),
				$prepare_args
			)
		);
		$post_ids = $wpdb->get_col( $select_sql );

		$deleted = 0;
		if ( ! empty( $post_ids ) ) {
			$id_list = implode( ',', array_map( 'intval', $post_ids ) );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$id_list})" );
			$deleted = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$id_list})" );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'               => self::MENU_SLUG,
					'deleted_scf_records'=> $deleted,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
	/**
	 * Render one-time admin notices for this module.
	 *
	 * @return void
	 */
	public static function render_admin_notices() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// Bulk post type switch notice.
		if ( isset( $_GET['igihe_switched_post_type'] ) ) {
			$count = absint( $_GET['igihe_switched_post_type'] );
			if ( $count > 0 ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( 'Switched %d post(s) to the new post type.', $count ) ) . '</p></div>';
			}
		}

		$transient_key = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
		$notice = get_transient( $transient_key );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return;
		}

		delete_transient( $transient_key );
		$type = isset( $notice['type'] ) ? sanitize_key( (string) $notice['type'] ) : 'info';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
			<p><?php echo esc_html( (string) $notice['message'] ); ?></p>
		</div>
		<?php
	}
	/**
	 * Get legacy SCF schema stats.
	 *
	 * @return array
	 */
	private static function get_legacy_schema_stats() {
		global $wpdb;
		$types = array( 'acf-field', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page' );
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sql = call_user_func_array(
			array( $wpdb, 'prepare' ),
			array_merge(
				array( "SELECT COUNT(*) as count, MIN(ID) as min_id, MAX(ID) as max_id FROM {$wpdb->posts} WHERE post_type IN ({$placeholders})" ),
				$types
			)
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return array(
			'count'  => isset( $row['count'] ) ? (int) $row['count'] : 0,
			'min_id' => isset( $row['min_id'] ) ? (int) $row['min_id'] : 0,
			'max_id' => isset( $row['max_id'] ) ? (int) $row['max_id'] : 0,
		);
	}

	/**
	 * Human-readable cleanup errors.
	 *
	 * @param string $key Error key.
	 * @return string
	 */
	private static function get_cleanup_error_message( $key ) {
		$map = array(
			'confirm' => 'Please confirm cleanup before running it.',
			'maxid'   => 'Please provide a valid maximum ID for cleanup.',
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : 'Cleanup could not be completed.';
	}

	/**
	 * Redirect helper for cleanup errors.
	 *
	 * @param string $error_key Error key.
	 * @return void
	 */
	private static function redirect_cleanup_error( $error_key ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'          => self::MENU_SLUG,
					'cleanup_error' => sanitize_key( $error_key ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
