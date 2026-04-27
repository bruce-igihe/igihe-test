<?php
/**
 * Post Migration module entry point (always-on)
 *
 * Admin tools for post-migration housekeeping:
 *  - Migrated user access (passwords, reset flags)
 *  - Media URL rewrite and URL find & replace
 *  - Post-migration scan and fix operations
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-post-migration-fixes.php';
require_once __DIR__ . '/class-post-migration-url-tools.php';
require_once __DIR__ . '/class-post-migration-user-access.php';

class Post_Migration {

	const MENU_SLUG = 'igihe-post-migration';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_submenu_page' ), 14 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		Post_Migration_Fixes::init();
		Post_Migration_Url_Tools::register_actions();
	}

	public static function register_settings() {
		Post_Migration_User_Access::register_settings();
	}

	public static function add_submenu_page() {
		add_submenu_page(
			'igihe-features',
			'Post Migration',
			'Post Migration',
			'manage_options',
			self::MENU_SLUG,
			array( __CLASS__, 'render_admin_page' )
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( strpos( $hook, self::MENU_SLUG ) === false ) {
			return;
		}

		$style_path = IGIHE_CORE_V3_PATH . 'admin/css/core-settings.css';
		$version    = file_exists( $style_path ) ? filemtime( $style_path ) : IGIHE_CORE_V3_VERSION;

		wp_enqueue_style(
			'igihe-post-migration',
			IGIHE_CORE_V3_URL . 'admin/css/core-settings.css',
			array(),
			$version
		);

		$script_path = IGIHE_CORE_V3_PATH . 'modules/post-migration/js/post-migration.js';
		wp_enqueue_script(
			'igihe-post-migration',
			IGIHE_CORE_V3_URL . 'modules/post-migration/js/post-migration.js',
			array(),
			file_exists( $script_path ) ? (string) filemtime( $script_path ) : IGIHE_CORE_V3_VERSION,
			true
		);
	}

	public static function render_admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php if ( isset( $_GET['igihe_media_urls_rewritten'] ) ) : ?>
				<div class="notice notice-success"><p><?php printf( esc_html__( 'Rewritten media URLs for %d attachments.', 'igihe-core' ), (int) $_GET['igihe_media_urls_rewritten'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_url_replaced'] ) ) : ?>
				<div class="notice notice-success">
					<p><?php
						printf(
							esc_html__( 'URL replacement complete: %d in post content, %d in post excerpts, %d in post meta, %d in GUIDs.', 'igihe-core' ),
							isset( $_GET['content'] ) ? (int) $_GET['content'] : 0,
							isset( $_GET['excerpt'] ) ? (int) $_GET['excerpt'] : 0,
							isset( $_GET['meta'] ) ? (int) $_GET['meta'] : 0,
							isset( $_GET['guid'] ) ? (int) $_GET['guid'] : 0
						);
					?></p>
				</div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_migrated_password_updated'] ) ) : ?>
				<div class="notice notice-success"><p><?php printf( esc_html__( 'Updated passwords for %d migrated users.', 'igihe-core' ), (int) $_GET['igihe_migrated_password_updated'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_migrated_password_skipped'] ) && (int) $_GET['igihe_migrated_password_skipped'] > 0 ) : ?>
				<div class="notice notice-warning"><p><?php printf( esc_html__( 'Skipped %d migrated users because no password could be resolved.', 'igihe-core' ), (int) $_GET['igihe_migrated_password_skipped'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_scan_complete'] ) ) : ?>
				<div class="notice notice-info"><p>Migration scan complete. See results below.</p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['igihe_fix_type'] ) ) : ?>
				<div class="notice notice-success"><p><?php printf( esc_html__( 'Fixed %d records (%s). Re-scan to verify.', 'igihe-core' ), (int) $_GET['igihe_fix_count'], esc_html( sanitize_text_field( wp_unslash( $_GET['igihe_fix_type'] ) ) ) ); ?></p></div>
			<?php endif; ?>

			<div class="igihe-core-settings">

				<div class="igihe-core-card">
					<h2>Migrated User Access</h2>
					<form method="post" action="options.php">
						<?php
						settings_fields( 'igihe_core_user_access' );
						do_settings_sections( 'igihe_core_user_access' );
						submit_button( 'Save User Access' );
						?>
					</form>

					<hr class="igihe-core-divider" />

					<p class="description">Apply the configured default password(s) to existing migrated users.</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_apply_migrated_password' ); ?>
						<input type="hidden" name="action" value="igihe_apply_migrated_password" />
						<label class="igihe-core-checkbox">
							<input type="checkbox" name="clear_reset" value="1" />
							Clear reset-required flags so users can log in without changing their password.
						</label>
						<button type="submit" class="button button-secondary">Apply Default Password to Migrated Users</button>
					</form>
				</div>

				<div class="igihe-core-card">
					<h2>Media URL Rewrite</h2>
					<p class="description">Rewrite all migrated media URLs to match the current Media Base URL and Image Base Directory settings (configured on the Media Management page).</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_rewrite_media_urls' ); ?>
						<input type="hidden" name="action" value="igihe_rewrite_media_urls" />
						<button type="submit" class="button button-secondary">Rewrite Media URLs</button>
					</form>
				</div>

				<div class="igihe-core-card">
					<h2>URL Find &amp; Replace</h2>
					<p class="description">Search and replace a URL string across all post content, excerpts, post meta, and GUIDs. Useful after domain migrations, CDN changes, or media directory restructuring.</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					      data-confirm="<?php esc_attr_e( 'This will replace all occurrences in the database. This cannot be undone. Proceed?', 'igihe-core' ); ?>">
						<?php wp_nonce_field( 'igihe_url_find_replace' ); ?>
						<input type="hidden" name="action" value="igihe_url_find_replace" />
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row"><label for="igihe_find_url">Find URL</label></th>
								<td>
									<input type="text" id="igihe_find_url" name="find_url" class="regular-text" placeholder="https://en-images.igihe.com/IMG/" required />
									<p class="description">The URL string to find (e.g. old domain or path).</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="igihe_replace_url">Replace With</label></th>
								<td>
									<input type="text" id="igihe_replace_url" name="replace_url" class="regular-text" placeholder="https://en-images.igihe.com/" required />
									<p class="description">The replacement URL string.</p>
								</td>
							</tr>
						</table>
						<p>
							<label>
								<input type="checkbox" name="confirm_replace" value="1" />
								I confirm this bulk replacement. This cannot be undone.
							</label>
						</p>
						<button type="submit" class="button button-secondary">Find &amp; Replace URLs</button>
					</form>
				</div>

				<div class="igihe-core-card">
					<h2>Post-Migration Fixes</h2>
					<p class="description">Scan for and fix common issues after SPIP migration.</p>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom: 16px;">
						<?php wp_nonce_field( 'igihe_migration_scan' ); ?>
						<input type="hidden" name="action" value="igihe_migration_scan" />
						<button type="submit" class="button button-primary">Scan for Issues</button>
					</form>

					<?php
					$scan = Post_Migration_Fixes::get_scan_results();
					if ( is_array( $scan ) ) :
					?>
					<table class="widefat striped" style="margin-top: 12px;">
						<thead>
							<tr>
								<th>Issue</th>
								<th>Found</th>
								<th>Fixable</th>
								<th>Action</th>
							</tr>
						</thead>
						<tbody>
							<?php
							$fix_actions = array(
								'missing_featured'    => array( 'action' => 'igihe_migration_fix_featured', 'nonce' => 'igihe_migration_fix_featured', 'label' => 'Fix from SPIP' ),
								'broken_thumbnails'   => array( 'action' => 'igihe_migration_fix_broken_thumbs', 'nonce' => 'igihe_migration_fix_broken_thumbs', 'label' => 'Remove Broken' ),
								'missing_authors'     => array( 'action' => 'igihe_migration_fix_authors', 'nonce' => 'igihe_migration_fix_authors', 'label' => 'Assign Current User' ),
								'orphaned_attachments'=> array( 'action' => 'igihe_migration_fix_orphaned', 'nonce' => 'igihe_migration_fix_orphaned', 'label' => 'Unlink Parent' ),
								'trashed_parents'     => array( 'action' => 'igihe_migration_fix_trashed_parents', 'nonce' => 'igihe_migration_fix_trashed_parents', 'label' => 'Detach from Parent' ),
								'legacy_meta'         => array( 'action' => 'igihe_migration_fix_legacy_meta', 'nonce' => 'igihe_migration_fix_legacy_meta', 'label' => 'Delete Legacy Fields' ),
							);
							foreach ( $scan as $key => $item ) :
								$has_fix = isset( $fix_actions[ $key ] ) && $item['fixable'] > 0;
							?>
							<tr>
								<td>
									<strong><?php echo esc_html( $item['label'] ); ?></strong><br />
									<span class="description"><?php echo esc_html( $item['description'] ); ?></span>
								</td>
								<td><?php echo esc_html( (string) $item['count'] ); ?></td>
								<td><?php echo esc_html( (string) $item['fixable'] ); ?></td>
								<td>
									<?php if ( $has_fix ) : ?>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
											<?php wp_nonce_field( $fix_actions[ $key ]['nonce'] ); ?>
											<input type="hidden" name="action" value="<?php echo esc_attr( $fix_actions[ $key ]['action'] ); ?>" />
											<button type="submit" class="button button-secondary button-small"><?php echo esc_html( $fix_actions[ $key ]['label'] ); ?></button>
										</form>
									<?php elseif ( $item['count'] === 0 ) : ?>
										<span style="color: green;">OK</span>
									<?php else : ?>
										<span class="description">Manual review</span>
									<?php endif; ?>
								</td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php else : ?>
						<p class="description">Click "Scan for Issues" to check for migration inconsistencies.</p>
					<?php endif; ?>
				</div>

			</div>
		</div>
		<?php
	}
}
