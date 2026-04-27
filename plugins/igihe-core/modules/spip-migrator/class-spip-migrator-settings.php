<?php
/**
 * SPIP Migrator Settings Page
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Migrator_Settings
 * Handles settings and configuration for SPIP migration
 */
class SPIP_Migrator_Settings {

	/**
	 * Option key for storing SPIP settings
	 */
	const OPTION_KEY = 'igihe_spip_migrator_settings';
	const CLEANUP_POST_TYPES = array( 'post', 'advertisement', 'advertorial', 'announcement', 'fact-of-the-day', 'opinion' );
	const FRESH_INSTALL_CLEANUP_POST_TYPES = array(
		'post',
		'page',
		'wp_global_styles',
		'wp_navigation',
		'wp_template',
		'wp_template_part',
		'custom_css',
		'customize_changeset',
		'nav_menu_item',
		'revision',
	);
	const ARTIFACT_TABLE_SUFFIXES = array(
		'spip_articles_stage',
		'spip_media_stage',
		'spip_comment_stage',
		'spip_user_map',
		'spip_term_map',
		'spip_document_map',
		'spip_migration_state',
		'spip_migration_id_map',
		'spip_migration_failed',
	);

	/**
	 * Initialize settings
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_submenu_page' ), 11 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'admin_post_igihe_spip_cleanup_residuals', array( __CLASS__, 'handle_cleanup_residuals' ) );
		add_action( 'admin_post_igihe_spip_cleanup_fresh_install', array( __CLASS__, 'handle_cleanup_fresh_install_content' ) );
		add_action( 'admin_post_igihe_spip_cleanup_artifacts', array( __CLASS__, 'handle_cleanup_artifacts' ) );
	}

	/**
	 * Add submenu page
	 */
	public static function add_submenu_page() {
		add_submenu_page(
			'igihe-features',
			'SPIP Migration Settings',
			'SPIP Migration',
			'manage_options',
			'igihe-spip-migrator',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register settings
	 */
	public static function register_settings() {
		register_setting(
			'igihe_spip_migrator_db',
			self::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_db_settings' ),
			)
		);

		add_settings_section(
			'igihe_spip_database',
			'SPIP Database Connection',
			array( __CLASS__, 'render_database_section' ),
			'igihe_spip_migrator_db'
		);

		add_settings_field(
			'spip_db_host',
			'Database Host',
			array( __CLASS__, 'render_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database',
			array( 'name' => 'spip_db_host', 'placeholder' => 'localhost', 'description' => 'Hostname or IP address of the SPIP MySQL server.' )
		);

		add_settings_field(
			'spip_db_name',
			'Database Name',
			array( __CLASS__, 'render_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database',
			array( 'name' => 'spip_db_name', 'placeholder' => 'spip_database', 'description' => 'Name of the SPIP database.' )
		);

		add_settings_field(
			'spip_db_user',
			'Database Username',
			array( __CLASS__, 'render_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database',
			array( 'name' => 'spip_db_user', 'placeholder' => 'username', 'description' => 'MySQL user for the SPIP database.' )
		);

		add_settings_field(
			'spip_db_password',
			'Database Password',
			array( __CLASS__, 'render_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database',
			array( 'name' => 'spip_db_password', 'type' => 'password', 'placeholder' => 'password', 'description' => 'MySQL password for the SPIP database.' )
		);

		add_settings_field(
			'spip_db_prefix',
			'Table Prefix',
			array( __CLASS__, 'render_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database',
			array( 'name' => 'spip_db_prefix', 'placeholder' => 'spip_', 'description' => 'Prefix applied to SPIP tables (usually spip_).' )
		);

		add_settings_field(
			'opinion_byline_source',
			'Opinion Byline Source',
			array( __CLASS__, 'render_opinion_byline_source_field' ),
			'igihe_spip_migrator_db',
			'igihe_spip_database'
		);
	}

	/**
	 * Sanitize database settings
	 */
	public static function sanitize_db_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$source = isset( $settings['opinion_byline_source'] ) ? sanitize_key( $settings['opinion_byline_source'] ) : 'ps_author_nom_site';
		$allowed_sources = array( 'ps_author_nom_site', 'author_ps_nom_site', 'ps_only', 'author_nom_site' );
		if ( ! in_array( $source, $allowed_sources, true ) ) {
			$source = 'ps_author_nom_site';
		}

		return array(
			'spip_db_host'          => isset( $settings['spip_db_host'] ) ? sanitize_text_field( $settings['spip_db_host'] ) : 'localhost',
			'spip_db_name'          => isset( $settings['spip_db_name'] ) ? sanitize_text_field( $settings['spip_db_name'] ) : '',
			'spip_db_user'          => isset( $settings['spip_db_user'] ) ? sanitize_text_field( $settings['spip_db_user'] ) : '',
			'spip_db_password'      => isset( $settings['spip_db_password'] ) ? sanitize_text_field( $settings['spip_db_password'] ) : '',
			'spip_db_prefix'        => isset( $settings['spip_db_prefix'] ) ? sanitize_text_field( $settings['spip_db_prefix'] ) : 'spip_',
			'opinion_byline_source' => $source,
		);
	}

	/**
	 * Get merged settings
	 */
	public static function get_settings() {
		$db = self::get_db_settings();
		$settings = $db;

		if ( class_exists( '\Igihe_Core_V3\Includes\Igihe_Core_Settings' ) ) {
			$media = \Igihe_Core_V3\Includes\Igihe_Core_Settings::get_media_settings();
			if ( ! empty( $media['media_base_url'] ) ) {
				$settings['media_base_url'] = $media['media_base_url'];
			}
			if ( ! empty( $media['image_base_directory'] ) ) {
				$settings['image_base_directory'] = $media['image_base_directory'];
			}
		}

		return $settings;
	}

	/**
	 * Get database settings
	 */
	public static function get_db_settings() {
		$defaults = array(
			'spip_db_host'          => 'localhost',
			'spip_db_name'          => '',
			'spip_db_user'          => '',
			'spip_db_password'      => '',
			'spip_db_prefix'        => 'spip_',
			'opinion_byline_source' => 'ps_author_nom_site',
		);

		$settings = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( $settings, $defaults );
	}

	/**
	 * Render database section
	 */
	public static function render_database_section() {
		// No intro text for this section
	}

	/**
	 * Render opinion byline source select field.
	 */
	public static function render_opinion_byline_source_field() {
		$settings = self::get_db_settings();
		$current  = isset( $settings['opinion_byline_source'] ) ? (string) $settings['opinion_byline_source'] : 'ps_author_nom_site';
		$name     = self::OPTION_KEY . '[opinion_byline_source]';
		$options  = array(
			'ps_author_nom_site' => 'PS → Author Name → nom_site (recommended)',
			'author_ps_nom_site' => 'Author Name → PS → nom_site',
			'ps_only'            => 'PS only',
			'author_nom_site'    => 'Author Name → nom_site (legacy behavior)',
		);

		echo '<select name="' . esc_attr( $name ) . '" class="regular-text">';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description" style="margin-top: 5px;">Controls how <code>contributor_name</code> is derived for migrated opinion posts.</p>';
	}

	/**
	 * Render media section
	 */
	public static function render_media_section() {
		printf(
			'Media Location is now managed in <a href="%s">IGIHE Settings</a>.',
			esc_url( admin_url( 'admin.php?page=igihe-core-settings' ) )
		);
	}

	/**
	 * Render text field
	 */
	public static function render_field( $args ) {
		$settings = self::get_db_settings();
		$name     = isset( $args['name'] ) ? $args['name'] : '';
		$value    = isset( $settings[ $name ] ) ? $settings[ $name ] : '';
		$type     = isset( $args['type'] ) ? $args['type'] : 'text';
		$placeholder = isset( $args['placeholder'] ) ? $args['placeholder'] : '';
		$description = isset( $args['description'] ) ? $args['description'] : '';
		$field_name = self::OPTION_KEY . '[' . esc_attr( $name ) . ']';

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
				<p class="description" style="margin-top: 5px;">
					<?php echo esc_html( $description ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Enqueue scripts
	 */
	public static function enqueue_scripts( $hook ) {
		// Load on any admin page (we'll check internally)
		if ( strpos( $hook, 'igihe-spip-migrator' ) === false ) {
			return;
		}
		$script_path = IGIHE_CORE_V3_PATH . 'modules/spip-migrator/js/settings.js';
		$script_ver  = file_exists( $script_path ) ? filemtime( $script_path ) : IGIHE_CORE_V3_VERSION;

		wp_enqueue_script(
			'igihe-spip-migrator-settings',
			IGIHE_CORE_V3_URL . 'modules/spip-migrator/js/settings.js',
			array( 'jquery' ),
			$script_ver,
			true
		);

		wp_localize_script(
			'igihe-spip-migrator-settings',
			'igiheSpipMigrator',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'igihe_spip_migrator_nonce' ),
			)
		);
	}

	/**
	 * Render settings page
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		global $wpdb;

		$settings = self::get_settings();
		$spip_prefix = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		$spip_prefix = preg_replace( '/[^A-Za-z0-9_]/', '', $spip_prefix );

		// Get SPIP user count
		$spip_users_result = SPIP_Database::get_record_count( array( 'table' => 'auteurs' ) );
		$spip_users_count  = $spip_users_result['success'] ? $spip_users_result['count'] : 0;

		// Get WordPress user counts
		$wp_total_users    = count_users()['total_users'];
		$wp_migrated_users = SPIP_User_Migrator::get_migrated_count();
		$wp_default_users  = $wp_total_users - $wp_migrated_users;

		// Get SPIP categories count (rubriques)
		$spip_categories_result = SPIP_Database::get_record_count( array( 'table' => 'rubriques' ) );
		$spip_categories_count  = $spip_categories_result['success'] ? $spip_categories_result['count'] : 0;

		// Get WordPress categories count
		$wp_total_categories    = wp_count_terms( 'category', array( 'hide_empty' => false ) );
		$wp_migrated_categories = SPIP_Terms_Migrator::get_categories_migrated_count();
		$wp_default_categories  = $wp_total_categories - $wp_migrated_categories;

		// Get SPIP tags count (mots)
		$spip_tags_result = SPIP_Database::get_record_count( array( 'table' => 'mots' ) );
		$spip_tags_count  = $spip_tags_result['success'] ? $spip_tags_result['count'] : 0;

		// Get WordPress tags count
		$wp_total_tags    = wp_count_terms( 'post_tag', array( 'hide_empty' => false ) );
		$wp_migrated_tags = SPIP_Terms_Migrator::get_tags_migrated_count();
		$wp_default_tags  = $wp_total_tags - $wp_migrated_tags;

		// Get rubrique mapping data for Phase 2
		$rubriques_with_counts = SPIP_Articles_Migrator::get_spip_rubriques_with_counts();
		$current_mapping = SPIP_Articles_Migrator::get_rubrique_mapping();
		$available_post_types = SPIP_Articles_Migrator::get_available_post_types();
		$post_type_preview = SPIP_Articles_Migrator::get_article_count_by_post_type();
		$phase2_post_types = array( 'advertisement', 'opinion', 'announcement', 'advertorial', 'fact-of-the-day', 'post' );
		$phase2_wp_counts  = SPIP_Articles_Migrator::get_wp_counts_by_post_type( $phase2_post_types );
		$phase2_content_items = array(
			array(
				'name'        => 'Advertisements',
				'entity'      => 'advertisement',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['advertisement'] ) ? $post_type_preview['advertisement'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['advertisement']['wp_total'] ) ? $phase2_wp_counts['advertisement']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['advertisement']['wp_migrated'] ) ? $phase2_wp_counts['advertisement']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['advertisement']['wp_default'] ) ? $phase2_wp_counts['advertisement']['wp_default'] : 0,
			),
			array(
				'name'        => 'Opinions',
				'entity'      => 'opinion',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['opinion'] ) ? $post_type_preview['opinion'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['opinion']['wp_total'] ) ? $phase2_wp_counts['opinion']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['opinion']['wp_migrated'] ) ? $phase2_wp_counts['opinion']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['opinion']['wp_default'] ) ? $phase2_wp_counts['opinion']['wp_default'] : 0,
			),
			array(
				'name'        => 'Announcements',
				'entity'      => 'announcement',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['announcement'] ) ? $post_type_preview['announcement'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['announcement']['wp_total'] ) ? $phase2_wp_counts['announcement']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['announcement']['wp_migrated'] ) ? $phase2_wp_counts['announcement']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['announcement']['wp_default'] ) ? $phase2_wp_counts['announcement']['wp_default'] : 0,
			),
			array(
				'name'        => 'Advertorials',
				'entity'      => 'advertorial',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['advertorial'] ) ? $post_type_preview['advertorial'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['advertorial']['wp_total'] ) ? $phase2_wp_counts['advertorial']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['advertorial']['wp_migrated'] ) ? $phase2_wp_counts['advertorial']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['advertorial']['wp_default'] ) ? $phase2_wp_counts['advertorial']['wp_default'] : 0,
			),
			array(
				'name'        => 'Fact of the Day',
				'entity'      => 'fact-of-the-day',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['fact-of-the-day'] ) ? $post_type_preview['fact-of-the-day'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['fact-of-the-day']['wp_total'] ) ? $phase2_wp_counts['fact-of-the-day']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['fact-of-the-day']['wp_migrated'] ) ? $phase2_wp_counts['fact-of-the-day']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['fact-of-the-day']['wp_default'] ) ? $phase2_wp_counts['fact-of-the-day']['wp_default'] : 0,
			),
			array(
				'name'        => 'Normal Posts',
				'entity'      => 'post',
				'view_failed' => true,
				'spip_count'  => isset( $post_type_preview['post'] ) ? $post_type_preview['post'] : 0,
				'wp_total'    => isset( $phase2_wp_counts['post']['wp_total'] ) ? $phase2_wp_counts['post']['wp_total'] : 0,
				'wp_migrated' => isset( $phase2_wp_counts['post']['wp_migrated'] ) ? $phase2_wp_counts['post']['wp_migrated'] : 0,
				'wp_default'  => isset( $phase2_wp_counts['post']['wp_default'] ) ? $phase2_wp_counts['post']['wp_default'] : 0,
			),
		);

		$spip_media_result = SPIP_Database::execute_sql(
			sprintf(
				"SELECT COUNT(DISTINCT id_document) as total FROM `%sdocuments_liens` WHERE objet = 'article'",
				$spip_prefix
			),
			true
		);
		$spip_media_count = $spip_media_result['success'] ? (int) $spip_media_result['rows'][0]['total'] : 0;

		$spip_comments_result = SPIP_Database::execute_sql(
			sprintf(
				"SELECT COUNT(*) as total FROM `%sforum` WHERE objet = 'article'",
				$spip_prefix
			),
			true
		);
		$spip_comments_count = $spip_comments_result['success'] ? (int) $spip_comments_result['rows'][0]['total'] : 0;

		$phase3_wp_counts = SPIP_Articles_Migrator::get_wp_counts_by_post_type( array( 'attachment' ) );
		$media_wp_total = isset( $phase3_wp_counts['attachment']['wp_total'] ) ? $phase3_wp_counts['attachment']['wp_total'] : 0;
		$media_wp_migrated = isset( $phase3_wp_counts['attachment']['wp_migrated'] ) ? $phase3_wp_counts['attachment']['wp_migrated'] : 0;
		$media_wp_default = isset( $phase3_wp_counts['attachment']['wp_default'] ) ? $phase3_wp_counts['attachment']['wp_default'] : 0;

		$comments_wp_total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved NOT IN ('trash','spam')"
		);
		$comments_wp_migrated = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT c.comment_ID)
			 FROM {$wpdb->comments} c
			 INNER JOIN {$wpdb->commentmeta} cm ON cm.comment_id = c.comment_ID
			 WHERE cm.meta_key = 'spip_migrated'
			 AND cm.meta_value = '1'
			 AND c.comment_approved NOT IN ('trash','spam')"
		);
		$comments_wp_default = max( 0, $comments_wp_total - $comments_wp_migrated );
		$byline_phase_counts = SPIP_Articles_Migrator::get_byline_phase_counts();
		$byline_phase_total = isset( $byline_phase_counts['eligible_posts'] ) ? (int) $byline_phase_counts['eligible_posts'] : 0;
		$byline_phase_assigned = isset( $byline_phase_counts['assigned_posts'] ) ? (int) $byline_phase_counts['assigned_posts'] : 0;

			$phase3_content_items = array(
			array(
				'name'        => 'Bylines',
				'entity'      => 'bylines',
				'actions'     => true,
				'view_failed' => false,
				'spip_count'  => $byline_phase_total,
				'wp_total'    => $byline_phase_total,
				'wp_migrated' => $byline_phase_assigned,
				'wp_default'  => max( 0, $byline_phase_total - $byline_phase_assigned ),
			),
		);

			$phase4_content_items = array(
			array(
				'name'        => 'Media (Attachments)',
				'entity'      => 'media',
				'actions'     => true,
				'view_failed' => false,
				'spip_count'  => $spip_media_count,
				'wp_total'    => $media_wp_total,
				'wp_migrated' => $media_wp_migrated,
				'wp_default'  => $media_wp_default,
			),
			array(
				'name'        => 'Comments',
				'entity'      => 'comments',
				'actions'     => true,
				'view_failed' => false,
				'spip_count'  => $spip_comments_count,
				'wp_total'    => $comments_wp_total,
				'wp_migrated' => $comments_wp_migrated,
				'wp_default'  => $comments_wp_default,
				),
			);

			$fresh_install_cleanup_stats = self::get_fresh_install_cleanup_stats();
			$artifact_stats = self::get_migration_artifact_stats();
			?>
		<style>
			.log-tab-button {
				border: 1px solid #c3c4c7;
				background: #f0f0f1;
				color: #2c3338;
			}
			.log-tab-button.active {
				background: #2271b1;
				color: white;
				border-color: #2271b1;
			}
			.log-tab-button:hover:not(.active) {
				background: #e5e5e5;
			}
		</style>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

		<!-- SPIP Database Configuration -->
		<div style="background: white; padding: 20px; border: 1px solid #e0e0e0; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1); margin: 20px 0;">
			<h2 style="margin-top: 0;">SPIP Database Configuration</h2>
			<form method="post" action="options.php" id="igihe-spip-db-form">
				<?php
				settings_fields( 'igihe_spip_migrator_db' );
				do_settings_sections( 'igihe_spip_migrator_db' );
				?>
				<div style="display: flex; gap: 10px; align-items: center;">
					<?php submit_button( __( 'Save SPIP Settings', 'igihe-core' ), 'primary', 'submit', false ); ?>
					<button type="button" class="button button-secondary" id="igihe-test-spip-connection">
						<?php esc_html_e( 'Test Connection', 'igihe-core' ); ?>
					</button>
					<span id="igihe-test-connection-result" style="display: inline-flex; align-items: center;"></span>
				</div>
			</form>
			<p class="description" style="margin-top: 10px;">Used by SPIP migration and post-migration tools across IGIHE sites.</p>
		</div>

		<!-- Two Column Layout -->
			<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin: 20px 0;">
				<!-- Migration Logs -->
				<div style="grid-column: 1 / span 2;">
					<div style="background: white; padding: 30px; border: 1px solid #e0e0e0; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
						<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px; padding-bottom: 15px; border-bottom: 1px solid #e0e0e0;">
							<h2 style="margin: 0;">Migration Logs</h2>
							<div style="display: flex; gap: 8px;">
								<button type="button" class="button button-small" id="igihe-copy-logs" title="Copy current tab to clipboard">
									<span class="dashicons dashicons-clipboard" style="vertical-align: middle; margin-top: 3px;"></span> Copy
								</button>
								<button type="button" class="button button-small" id="igihe-clear-logs">Clear All</button>
							</div>
						</div>

						<!-- Tabs -->
						<div style="margin-bottom: 15px;">
							<button class="button log-tab-button active" data-tab="activity" style="margin-right: 5px;">Activity</button>
							<button class="button log-tab-button" data-tab="errors">Errors</button>
						</div>

						<!-- Activity Log -->
						<div id="activity-log-container" class="log-container" style="max-height: 400px; overflow-y: auto; background: #f7f7f7; padding: 15px; border-radius: 3px;">
							<div class="log-loading" style="text-align: center; color: #666;">Loading...</div>
						</div>

						<!-- Error Log -->
						<div id="error-log-container" class="log-container" style="max-height: 400px; overflow-y: auto; background: #f7f7f7; padding: 15px; border-radius: 3px; display: none;">
							<div class="log-loading" style="text-align: center; color: #666;">Loading...</div>
						</div>
					</div>

					<div style="margin-top: 20px; background: white; padding: 30px; border: 1px solid #e0e0e0; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
						<h2 style="margin: 0 0 15px 0; padding-bottom: 15px; border-bottom: 1px solid #e0e0e0;">Rubrique → Post Type Mapping Configuration</h2>
						<?php self::render_rubrique_mapping_ui( $rubriques_with_counts, $current_mapping, $available_post_types, $post_type_preview ); ?>
					</div>
				</div>

			</div>

			<!-- Migration Control Panel -->
			<div style="max-width: 1200px; margin: 40px 0;">
				<div style="background: white; padding: 30px; border: 1px solid #e0e0e0; border-radius: 4px; box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
					<h2 style="margin-top: 0; padding-bottom: 10px; border-bottom: 2px solid #0073aa;">Migration Control Panel</h2>

					<p style="color: #666; margin: 15px 0 20px;">
						Migrate content types individually following the dependency order. Preserve-ID mode is enforced for articles, so any ID collision must be resolved before migration continues.
					</p>

						<div style="display: flex; gap: 10px; margin-bottom: 25px;">
						<button type="button" class="button button-secondary" id="igihe-refresh-migration-status">
							<?php esc_html_e( 'Refresh Status', 'igihe-core' ); ?>
						</button>
						<button type="button" class="button button-primary" id="igihe-migrate-all">
							<?php esc_html_e( 'Migrate All', 'igihe-core' ); ?>
						</button>
							<button type="button" class="button button-secondary" id="igihe-purge-all">
								<?php esc_html_e( 'Purge All', 'igihe-core' ); ?>
							</button>
						</div>

						<div style="margin-bottom: 25px; padding: 15px; border: 1px solid #dcdcde; border-radius: 4px; background: #f6f7f7;">
							<h3 style="margin: 0 0 10px 0; font-size: 14px;">Pre-Migration Cleanup</h3>
							<p style="margin: 0 0 12px 0; color: #50575e;">
								Removes non-migrated WordPress starter content, auto-drafts, and any existing non-migrated posts whose IDs collide with SPIP article IDs.
								This is the cleanup path to run before rerunning preserve-ID migration on a clean site.
							</p>
							<?php if ( isset( $_GET['spip_fresh_cleanup_done'] ) ) : ?>
								<div class="notice notice-success is-dismissible" style="margin: 0 0 12px 0;">
									<p style="margin: 8px 12px;">
										<?php
										echo esc_html(
											sprintf(
												'Cleanup completed. Removed %d post(s), %d comment(s), and cleared %d collision blocker(s).',
												isset( $_GET['spip_fresh_cleanup_posts'] ) ? absint( $_GET['spip_fresh_cleanup_posts'] ) : 0,
												isset( $_GET['spip_fresh_cleanup_comments'] ) ? absint( $_GET['spip_fresh_cleanup_comments'] ) : 0,
												isset( $_GET['spip_fresh_cleanup_collisions'] ) ? absint( $_GET['spip_fresh_cleanup_collisions'] ) : 0
											)
										);
										?>
									</p>
								</div>
							<?php endif; ?>
							<?php if ( isset( $_GET['spip_fresh_cleanup_error'] ) ) : ?>
								<div class="notice notice-error is-dismissible" style="margin: 0 0 12px 0;">
									<p style="margin: 8px 12px;"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['spip_fresh_cleanup_error'] ) ) ); ?></p>
								</div>
							<?php endif; ?>

							<div style="margin-bottom: 12px; font-size: 13px;">
								<strong>Non-migrated cleanup posts:</strong> <?php echo esc_html( (string) $fresh_install_cleanup_stats['post_total'] ); ?>
								<?php if ( ! empty( $fresh_install_cleanup_stats['post_types'] ) ) : ?>
									<div style="margin-top: 6px; color: #50575e;">
										<?php foreach ( $fresh_install_cleanup_stats['post_types'] as $type => $count ) : ?>
											<span style="display: inline-block; margin-right: 10px;">
												<code><?php echo esc_html( $type ); ?></code>: <?php echo esc_html( (string) $count ); ?>
											</span>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</div>
							<div style="margin-bottom: 12px; font-size: 13px;">
								<strong>Non-migrated comments:</strong> <?php echo esc_html( (string) $fresh_install_cleanup_stats['comment_total'] ); ?>
							</div>
							<div style="margin-bottom: 12px; font-size: 13px;">
								<strong>SPIP ID blockers detected:</strong> <?php echo esc_html( (string) $fresh_install_cleanup_stats['collision_total'] ); ?>
								<?php if ( ! empty( $fresh_install_cleanup_stats['collision_preview'] ) ) : ?>
									<div style="margin-top: 6px; color: #50575e;">
										<?php foreach ( $fresh_install_cleanup_stats['collision_preview'] as $preview ) : ?>
											<span style="display: inline-block; margin-right: 10px;">
												<?php echo esc_html( $preview ); ?>
											</span>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</div>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
							      style="display: inline-block;"
							      data-confirm="<?php esc_attr_e( 'Remove non-migrated WordPress starter content and SPIP ID blockers now?', 'igihe-core' ); ?>">
								<?php wp_nonce_field( 'igihe_spip_cleanup_fresh_install' ); ?>
								<input type="hidden" name="action" value="igihe_spip_cleanup_fresh_install" />
								<button type="submit" class="button button-secondary" <?php disabled( $fresh_install_cleanup_stats['post_total'] === 0 && $fresh_install_cleanup_stats['comment_total'] === 0 ); ?>>
									Clean Fresh Install Content
								</button>
							</form>
						</div>

						<div style="margin-bottom: 25px; padding: 15px; border: 1px solid #dcdcde; border-radius: 4px; background: #fcfcfc;">
							<h3 style="margin: 0 0 10px 0; font-size: 14px;">Post-Migration Artifact Cleanup</h3>
							<p style="margin: 0 0 12px 0; color: #50575e;">
								After successful migration and verification, you can remove migration-only artifacts (staging tables, ID maps, runtime state, and migration logs).
								This does <strong>not</strong> delete migrated content.
							</p>
							<?php if ( isset( $_GET['spip_artifacts_cleanup_done'] ) ) : ?>
								<div class="notice notice-success is-dismissible" style="margin: 0 0 12px 0;">
									<p style="margin: 8px 12px;">
										<?php
										echo esc_html(
											sprintf(
												'Artifact cleanup completed. Dropped %d table(s), removed ~%d row(s), cleared %d log option(s).',
												isset( $_GET['spip_artifacts_tables'] ) ? absint( $_GET['spip_artifacts_tables'] ) : 0,
												isset( $_GET['spip_artifacts_rows'] ) ? absint( $_GET['spip_artifacts_rows'] ) : 0,
												isset( $_GET['spip_artifacts_logs'] ) ? absint( $_GET['spip_artifacts_logs'] ) : 0
											)
										);
										?>
									</p>
								</div>
							<?php endif; ?>
							<?php if ( isset( $_GET['spip_artifacts_cleanup_error'] ) ) : ?>
								<div class="notice notice-error is-dismissible" style="margin: 0 0 12px 0;">
									<p style="margin: 8px 12px;"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['spip_artifacts_cleanup_error'] ) ) ); ?></p>
								</div>
							<?php endif; ?>

							<div style="margin-bottom: 12px; font-size: 13px;">
								<strong>Artifact tables detected:</strong> <?php echo esc_html( (string) $artifact_stats['table_count'] ); ?>
								(<?php echo esc_html( (string) $artifact_stats['row_count'] ); ?> estimated row(s) total)
								<?php if ( ! empty( $artifact_stats['tables'] ) ) : ?>
									<div style="margin-top: 6px; color: #50575e;">
										<?php foreach ( $artifact_stats['tables'] as $table_name => $table_rows ) : ?>
											<span style="display: inline-block; margin-right: 10px;">
												<code><?php echo esc_html( $table_name ); ?></code>: <?php echo esc_html( (string) $table_rows ); ?> (est.)
											</span>
										<?php endforeach; ?>
									</div>
								<?php endif; ?>
							</div>

							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
							      style="display: inline-block;"
							      data-confirm="<?php esc_attr_e( 'Remove migration artifacts now? This should be done only after migration verification.', 'igihe-core' ); ?>">
								<?php wp_nonce_field( 'igihe_spip_cleanup_artifacts' ); ?>
								<input type="hidden" name="action" value="igihe_spip_cleanup_artifacts" />
								<button type="submit" class="button button-secondary" <?php disabled( $artifact_stats['table_count'] === 0 ); ?>>
									Cleanup Migration Artifacts
								</button>
							</form>
						</div>

						<?php self::render_migration_phase( 'Phase 1: Foundation', array(
						array(
							'name'          => 'Users',
							'entity'        => 'users',
							'spip_count'    => $spip_users_count,
							'wp_total'      => $wp_total_users,
							'wp_migrated'   => $wp_migrated_users,
							'wp_default'    => $wp_default_users,
						),
						array(
							'name'          => 'Categories',
							'entity'        => 'categories',
							'spip_count'    => $spip_categories_count,
							'wp_total'      => $wp_total_categories,
							'wp_migrated'   => $wp_migrated_categories,
							'wp_default'    => $wp_default_categories,
						),
						array(
							'name'          => 'Tags',
							'entity'        => 'tags',
							'spip_count'    => $spip_tags_count,
							'wp_total'      => $wp_total_tags,
							'wp_migrated'   => $wp_migrated_tags,
							'wp_default'    => $wp_default_tags,
						),
					) ); ?>

					<?php self::render_migration_phase( 'Phase 2: Content Types', $phase2_content_items ); ?>
					<?php self::render_migration_phase( 'Phase 3: Bylines', $phase3_content_items ); ?>
					<?php self::render_migration_phase( 'Phase 4: Media & Comments', $phase4_content_items ); ?>

				</div>
			</div>

		</div>
			<?php
	}

	/**
	 * Get pre-migration residual auto-draft statistics.
	 *
	 * @return array
	 */
	private static function get_residual_cleanup_stats() {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( self::CLEANUP_POST_TYPES ), '%s' ) );
		$args = array_merge( array( 'auto-draft' ), self::CLEANUP_POST_TYPES );
		$sql = $wpdb->prepare(
			"SELECT p.post_type, COUNT(*) as total
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm
				ON pm.post_id = p.ID
				AND pm.meta_key = 'spip_migrated'
				AND pm.meta_value = '1'
			WHERE p.post_status = %s
			AND p.post_type IN ({$placeholders})
			AND pm.post_id IS NULL
			GROUP BY p.post_type
			ORDER BY p.post_type ASC",
			$args
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$by_type = array();
		$total = 0;
		foreach ( (array) $rows as $row ) {
			$type = isset( $row['post_type'] ) ? (string) $row['post_type'] : '';
			$count = isset( $row['total'] ) ? (int) $row['total'] : 0;
			if ( $type === '' || $count <= 0 ) {
				continue;
			}
			$by_type[ $type ] = $count;
			$total += $count;
		}

		return array(
			'total'   => $total,
			'by_type' => $by_type,
		);
	}

	/**
	 * Get non-migrated fresh-install content and SPIP ID blocker stats.
	 *
	 * @return array
	 */
	private static function get_fresh_install_cleanup_stats() {
		global $wpdb;

		$post_ids = self::get_fresh_install_cleanup_post_ids();
		$post_total = count( $post_ids );
		$post_types = array();
		$collision_preview = array();

		if ( ! empty( $post_ids ) ) {
			$id_list = implode( ',', array_map( 'intval', $post_ids ) );
			$rows = $wpdb->get_results(
				"SELECT ID, post_type, post_status
				 FROM {$wpdb->posts}
				 WHERE ID IN ({$id_list})
				 ORDER BY ID ASC",
				ARRAY_A
			);

			foreach ( (array) $rows as $row ) {
				$type = isset( $row['post_type'] ) ? (string) $row['post_type'] : '';
				if ( $type === '' ) {
					continue;
				}

				if ( ! isset( $post_types[ $type ] ) ) {
					$post_types[ $type ] = 0;
				}
				$post_types[ $type ]++;
			}
		}

		$collision_rows = self::get_spip_collision_rows();
		foreach ( array_slice( $collision_rows, 0, 6 ) as $row ) {
			$collision_preview[] = sprintf(
				'#%d (%s, %s)',
				isset( $row['ID'] ) ? (int) $row['ID'] : 0,
				isset( $row['post_type'] ) ? (string) $row['post_type'] : '',
				isset( $row['post_status'] ) ? (string) $row['post_status'] : ''
			);
		}

		$comment_total = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT c.comment_ID)
			 FROM {$wpdb->comments} c
			 LEFT JOIN {$wpdb->commentmeta} cm
			 	ON cm.comment_id = c.comment_ID
			 	AND cm.meta_key = 'spip_migrated'
			 WHERE cm.comment_id IS NULL"
		);

		ksort( $post_types );

		return array(
			'post_total'       => $post_total,
			'post_types'       => $post_types,
			'comment_total'    => $comment_total,
			'collision_total'  => count( $collision_rows ),
			'collision_preview'=> $collision_preview,
		);
	}

	/**
	 * Get migration artifact table statistics.
	 *
	 * @return array
	 */
	private static function get_migration_artifact_stats() {
		global $wpdb;

		$allowed_tables = array();
		foreach ( self::ARTIFACT_TABLE_SUFFIXES as $suffix ) {
			$allowed_tables[] = $wpdb->prefix . $suffix;
		}

		$tables = array();
		$total_rows = 0;
		$status_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW TABLE STATUS LIKE %s',
				$wpdb->esc_like( $wpdb->prefix . 'spip_' ) . '%'
			),
			ARRAY_A
		);

		foreach ( (array) $status_rows as $status_row ) {
			$table_name = isset( $status_row['Name'] ) ? (string) $status_row['Name'] : '';
			if ( $table_name === '' || ! in_array( $table_name, $allowed_tables, true ) ) {
				continue;
			}

			$row_count = isset( $status_row['Rows'] ) ? (int) $status_row['Rows'] : 0;
			$tables[ $table_name ] = $row_count;
			$total_rows += $row_count;
		}

		return array(
			'table_count' => count( $tables ),
			'row_count'   => $total_rows,
			'tables'      => $tables,
		);
	}

	/**
	 * Cleanup non-migrated residual auto-drafts before migration.
	 *
	 * @return void
	 */
	public static function handle_cleanup_residuals() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}

		check_admin_referer( 'igihe_spip_cleanup_residuals' );

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( self::CLEANUP_POST_TYPES ), '%s' ) );
		$params = array_merge( array( 'auto-draft' ), self::CLEANUP_POST_TYPES );
		$sql = $wpdb->prepare(
			"SELECT p.ID
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} pm
				ON pm.post_id = p.ID
				AND pm.meta_key = 'spip_migrated'
				AND pm.meta_value = '1'
			WHERE p.post_status = %s
			AND p.post_type IN ({$placeholders})
			AND pm.post_id IS NULL",
			$params
		);
		$post_ids = array_map( 'intval', (array) $wpdb->get_col( $sql ) );

		$deleted = 0;
		if ( ! empty( $post_ids ) ) {
			$id_list = implode( ',', $post_ids );
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$id_list})" );
			$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$id_list})" );
			$deleted = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$id_list})" );
		}

		$query_args = array(
			'page'               => 'igihe-spip-migrator',
			'spip_cleanup_done'  => 1,
			'spip_cleanup_deleted' => $deleted,
		);

		wp_safe_redirect( add_query_arg( $query_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Cleanup non-migrated fresh-install content and SPIP preserve-ID blockers.
	 *
	 * @return void
	 */
	public static function handle_cleanup_fresh_install_content() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}

		check_admin_referer( 'igihe_spip_cleanup_fresh_install' );

		global $wpdb;

		$post_ids = self::get_fresh_install_cleanup_post_ids();
		$comment_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				"SELECT DISTINCT c.comment_ID
				 FROM {$wpdb->comments} c
				 LEFT JOIN {$wpdb->commentmeta} cm
				 	ON cm.comment_id = c.comment_ID
				 	AND cm.meta_key = 'spip_migrated'
				 WHERE cm.comment_id IS NULL"
			)
		);
		$collision_count = count( self::get_spip_collision_rows() );

		$post_deleted = 0;
		$comment_deleted = 0;
		$error_message = '';

		if ( ! empty( $post_ids ) ) {
			$post_id_list = implode( ',', array_map( 'intval', $post_ids ) );
			$comment_ids = array_values(
				array_unique(
					array_merge(
						$comment_ids,
						array_map(
							'intval',
							(array) $wpdb->get_col( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$post_id_list})" )
						)
					)
				)
			);

			$touched_tt_ids = array_map(
				'intval',
				(array) $wpdb->get_col( "SELECT DISTINCT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id IN ({$post_id_list})" )
			);

			if ( $wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$post_id_list})" ) === false ) {
				$error_message = 'Failed to delete term relationships for fresh-install cleanup.';
			}

			if ( $error_message === '' && $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$post_id_list})" ) === false ) {
				$error_message = 'Failed to delete post meta for fresh-install cleanup.';
			}

			if ( $error_message === '' && $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$post_id_list})" ) === false ) {
				$error_message = 'Failed to delete posts for fresh-install cleanup.';
			} elseif ( $error_message === '' ) {
				$post_deleted = count( $post_ids );
			}

			if ( $error_message === '' && ! empty( $touched_tt_ids ) ) {
				$tt_list = implode( ',', array_map( 'intval', $touched_tt_ids ) );
				$wpdb->query(
					"UPDATE {$wpdb->term_taxonomy} tt
					 SET tt.count = (
					 	SELECT COUNT(*) FROM {$wpdb->term_relationships} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
					 )
					 WHERE tt.term_taxonomy_id IN ({$tt_list})"
				);
			}
		}

		if ( $error_message === '' && ! empty( $comment_ids ) ) {
			$comment_id_list = implode( ',', array_map( 'intval', $comment_ids ) );
			if ( $wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE comment_id IN ({$comment_id_list})" ) === false ) {
				$error_message = 'Failed to delete comment meta for fresh-install cleanup.';
			}

			if ( $error_message === '' && $wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_ID IN ({$comment_id_list})" ) === false ) {
				$error_message = 'Failed to delete comments for fresh-install cleanup.';
			} elseif ( $error_message === '' ) {
				$comment_deleted = count( $comment_ids );
			}
		}

		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'last_changed', microtime(), 'posts' );
			wp_cache_set( 'last_changed', microtime(), 'terms' );
			wp_cache_set( 'last_changed', microtime(), 'comment' );
		}

		if ( $error_message !== '' ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => 'igihe-spip-migrator',
						'spip_fresh_cleanup_error' => $error_message,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'igihe-spip-migrator',
					'spip_fresh_cleanup_done' => 1,
					'spip_fresh_cleanup_posts' => $post_deleted,
					'spip_fresh_cleanup_comments' => $comment_deleted,
					'spip_fresh_cleanup_collisions' => $collision_count,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Cleanup migration artifacts after verified migration.
	 *
	 * @return void
	 */
	public static function handle_cleanup_artifacts() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}

		check_admin_referer( 'igihe_spip_cleanup_artifacts' );

		global $wpdb;
		$dropped_tables = 0;
		$total_rows = 0; // Estimated rows from table status.
		$error_message = '';
		$allowed_tables = array();
		foreach ( self::ARTIFACT_TABLE_SUFFIXES as $suffix ) {
			$allowed_tables[] = $wpdb->prefix . $suffix;
		}

		$status_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SHOW TABLE STATUS LIKE %s',
				$wpdb->esc_like( $wpdb->prefix . 'spip_' ) . '%'
			),
			ARRAY_A
		);
		$estimated_rows = array();
		foreach ( (array) $status_rows as $status_row ) {
			$table_name = isset( $status_row['Name'] ) ? (string) $status_row['Name'] : '';
			if ( $table_name === '' || ! in_array( $table_name, $allowed_tables, true ) ) {
				continue;
			}
			$estimated_rows[ $table_name ] = isset( $status_row['Rows'] ) ? (int) $status_row['Rows'] : 0;
		}

		foreach ( self::ARTIFACT_TABLE_SUFFIXES as $suffix ) {
			$table_name = $wpdb->prefix . $suffix;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) );
			if ( $exists !== $table_name ) {
				continue;
			}

			$total_rows += isset( $estimated_rows[ $table_name ] ) ? (int) $estimated_rows[ $table_name ] : 0;
			$drop_result = $wpdb->query( "DROP TABLE IF EXISTS `{$table_name}`" );
			if ( $drop_result === false ) {
				$error_message = 'Failed to drop migration artifact table: ' . $table_name;
				break;
			}

			$dropped_tables++;
		}

		if ( $error_message === '' ) {
			if ( class_exists( '\Igihe_Core_V3\Modules\SPIP_Redis_Helper' ) ) {
				SPIP_Redis_Helper::clear_all_data();
			}

			$cleared_logs = 0;
			if ( delete_option( SPIP_Migration_Logger::ACTIVITY_LOG_KEY ) ) {
				$cleared_logs++;
			}
			if ( delete_option( SPIP_Migration_Logger::ERROR_LOG_KEY ) ) {
				$cleared_logs++;
			}

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'                        => 'igihe-spip-migrator',
						'spip_artifacts_cleanup_done' => 1,
						'spip_artifacts_tables'       => $dropped_tables,
						'spip_artifacts_rows'         => $total_rows,
						'spip_artifacts_logs'         => $cleared_logs,
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'                         => 'igihe-spip-migrator',
					'spip_artifacts_cleanup_error' => $error_message,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Collect non-migrated WordPress post IDs that should be cleared before a fresh migration.
	 *
	 * @return int[]
	 */
	private static function get_fresh_install_cleanup_post_ids() {
		global $wpdb;

		$post_ids = array();

		$placeholders = implode( ',', array_fill( 0, count( self::FRESH_INSTALL_CLEANUP_POST_TYPES ), '%s' ) );
		$params = array_merge( array( 'spip_migrated' ), self::FRESH_INSTALL_CLEANUP_POST_TYPES );
		$sql = $wpdb->prepare(
			"SELECT DISTINCT p.ID
			 FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->postmeta} pm
			 	ON pm.post_id = p.ID
			 	AND pm.meta_key = %s
			 WHERE p.post_type IN ({$placeholders})
			 AND pm.post_id IS NULL",
			$params
		);

		$post_ids = array_merge( $post_ids, array_map( 'intval', (array) $wpdb->get_col( $sql ) ) );

		foreach ( self::get_spip_collision_rows() as $row ) {
			$post_ids[] = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
		}

		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		sort( $post_ids, SORT_NUMERIC );

		return $post_ids;
	}

	/**
	 * Get existing non-migrated WordPress posts whose IDs collide with SPIP article IDs.
	 *
	 * @return array
	 */
	private static function get_spip_collision_rows() {
		global $wpdb;

		$settings    = self::get_settings();
		$spip_prefix = isset( $settings['spip_db_prefix'] ) ? preg_replace( '/[^A-Za-z0-9_]/', '', (string) $settings['spip_db_prefix'] ) : 'spip_';
		$articles_table = $spip_prefix . 'articles';
		$wp_candidate_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				"SELECT DISTINCT p.ID
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm
				 	ON pm.post_id = p.ID
				 	AND pm.meta_key = 'spip_migrated'
				 WHERE pm.post_id IS NULL
				 ORDER BY p.ID ASC"
			)
		);

		if ( empty( $wp_candidate_ids ) ) {
			return array();
		}

		$spip_ids = array();
		foreach ( array_chunk( $wp_candidate_ids, 1000 ) as $chunk ) {
			$id_list = implode( ',', array_map( 'intval', $chunk ) );
			$result = SPIP_Database::execute_sql(
				"SELECT a.id_article AS ID
				 FROM {$articles_table} a
				 WHERE a.id_article IN ({$id_list})
				 ORDER BY a.id_article ASC",
				true
			);

			if ( ! $result['success'] ) {
				return array();
			}

			foreach ( (array) $result['rows'] as $row ) {
				$spip_ids[] = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
			}
		}

		$spip_ids = array_values( array_unique( array_filter( $spip_ids ) ) );

		$collision_rows = array();
		foreach ( array_chunk( $spip_ids, 1000 ) as $chunk ) {
			$id_list = implode( ',', array_map( 'intval', $chunk ) );
			$rows = $wpdb->get_results(
				"SELECT p.ID, p.post_type, p.post_status, p.post_title
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm
				 	ON pm.post_id = p.ID
				 	AND pm.meta_key = 'spip_migrated'
				 WHERE p.ID IN ({$id_list})
				 AND pm.post_id IS NULL
				 ORDER BY p.ID ASC",
				ARRAY_A
			);

			if ( ! empty( $rows ) ) {
				$collision_rows = array_merge( $collision_rows, $rows );
			}
		}

		return $collision_rows;
	}

	/**
	 * Render a migration phase section
	 */
	private static function render_migration_phase( $phase_title, $items ) {
		?>
		<div style="margin-bottom: 35px;">
			<h3 style="color: #23282d; margin-bottom: 15px; font-size: 15px; font-weight: 600;">
				<?php echo esc_html( $phase_title ); ?>
			</h3>
			<table class="wp-list-table widefat fixed striped" style="border: 1px solid #c3c4c7;">
				<thead>
					<tr>
						<th style="width: 20%; padding: 12px; font-weight: 600;">Content Type</th>
						<th style="width: 35%; padding: 12px; font-weight: 600;">Counts</th>
						<th style="width: 45%; padding: 12px; font-weight: 600;">Actions & Status</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $items as $item ) :
						$entity_slug = isset( $item['entity'] ) ? $item['entity'] : strtolower( $item['name'] );
						$actions_enabled = ! isset( $item['actions'] ) || $item['actions'];
						$view_failed = ! isset( $item['view_failed'] ) || $item['view_failed'];
					?>
						<tr data-entity="<?php echo esc_attr( $entity_slug ); ?>">
							<td style="padding: 12px;">
								<strong><?php echo esc_html( $item['name'] ); ?></strong>
							</td>
							<td style="padding: 12px; font-size: 13px;">
								<div style="margin-bottom: 5px;">
									<strong>SPIP:</strong>
									<span class="spip-count" style="color: #d63638; font-weight: 600; font-family: 'Courier New', monospace;">
										<?php echo esc_html( $item['spip_count'] ); ?>
									</span>
								</div>
								<div style="margin-bottom: 5px;">
									<strong>WordPress Total:</strong>
									<span class="wp-total-count" style="font-family: 'Courier New', monospace; font-weight: 600;">
										<?php echo esc_html( $item['wp_total'] ); ?>
									</span>
									<span style="color: #666; font-size: 11px;">
										(Default: <span class="wp-default-count"><?php echo esc_html( $item['wp_default'] ); ?></span> |
										Migrated: <span class="wp-migrated-count" style="color: #00a32a;"><?php echo esc_html( $item['wp_migrated'] ); ?></span>)
									</span>
								</div>
							</td>
							<td style="padding: 12px;">
								<div style="margin-bottom: 10px; display: flex; gap: 8px; align-items: center;">
									<button
										type="button"
										class="button button-primary migrate-button"
										data-entity="<?php echo esc_attr( $entity_slug ); ?>"
										<?php echo $actions_enabled ? '' : 'disabled'; ?>>
										Migrate
									</button>
									<button
										type="button"
										class="button pause-button"
										data-entity="<?php echo esc_attr( $entity_slug ); ?>"
										style="display: none;"
										<?php echo $actions_enabled ? '' : 'disabled'; ?>>
										Pause
									</button>
									<button
										type="button"
										class="button button-secondary purge-button"
										data-entity="<?php echo esc_attr( $entity_slug ); ?>"
										<?php echo $actions_enabled ? '' : 'disabled'; ?>>
										Purge
									</button>
									<?php if ( $actions_enabled && ! empty( $item['extra_actions'] ) && is_array( $item['extra_actions'] ) ) : ?>
										<?php foreach ( $item['extra_actions'] as $extra_action ) :
											$label = isset( $extra_action['label'] ) ? $extra_action['label'] : 'Action';
											$action = isset( $extra_action['action'] ) ? $extra_action['action'] : '';
											$class = isset( $extra_action['class'] ) ? $extra_action['class'] : '';
										?>
											<button
												type="button"
												class="button button-secondary extra-action-button <?php echo esc_attr( $class ); ?>"
												data-entity="<?php echo esc_attr( $entity_slug ); ?>"
												data-action="<?php echo esc_attr( $action ); ?>">
												<?php echo esc_html( $label ); ?>
											</button>
										<?php endforeach; ?>
									<?php endif; ?>
									<?php if ( $actions_enabled && $view_failed ) : ?>
										<a href="#" class="view-failed" data-entity="<?php echo esc_attr( $entity_slug ); ?>" style="text-decoration: none;">View Failed</a>
									<?php elseif ( ! $actions_enabled ) : ?>
										<span style="color: #999; font-size: 12px;">Not available</span>
									<?php endif; ?>
								</div>
								<!-- Progress Bar -->
								<div class="migration-progress-container" style="display: none; margin-bottom: 10px;">
									<div style="background: #f0f0f1; border-radius: 3px; height: 20px; position: relative; overflow: hidden;">
										<div class="migration-progress-bar" style="background: linear-gradient(90deg, #0073aa 0%, #005177 100%); height: 100%; width: 0%; transition: width 0.3s;"></div>
										<span class="migration-progress-text" style="position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); font-size: 11px; font-weight: 600; color: #1d2327;">0%</span>
									</div>
								</div>
								<!-- Status Details -->
								<div class="migration-status-details" style="font-size: 12px; color: #666;">
									<div class="migration-status-line"></div>
									<div class="migration-processed" style="display: none;">
										<strong>Processed:</strong> <span class="processed-count">0</span> / <span class="total-count">0</span>
									</div>
									<div class="migration-elapsed" style="display: none;">
										<strong>Elapsed:</strong> <span class="elapsed-time">0s</span>
									</div>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render rubrique mapping configuration UI
	 */
	private static function render_rubrique_mapping_ui( $rubriques_with_counts, $current_mapping, $available_post_types, $post_type_preview ) {
		$rows = SPIP_Articles_Migrator::get_rubrique_mapping_rows();
		$rubrique_options = '';
		foreach ( $rubriques_with_counts as $rubrique ) {
			$rubrique_options .= sprintf(
				'<option value="%d">%d — %s</option>',
				(int) $rubrique['id_rubrique'],
				(int) $rubrique['id_rubrique'],
				esc_html( $rubrique['titre'] )
			);
		}
		?>
		<div id="rubrique-mapping-section">
			<p style="color: #666; margin: 0 0 15px 0; font-size: 13px;">
				Define only the rules you have verified. Custom post types without a matching French rubrique should be left unmapped; unmatched articles will fall back to the default <code>post</code> route.
			</p>

			<!-- Post Type Preview -->
			<div style="margin-bottom: 15px; padding: 15px; background: #f6fff8; border-radius: 4px; border-left: 4px solid #00a32a;">
				<h4 style="margin: 0 0 10px 0; font-size: 14px;">Article Distribution Preview:</h4>
				<div id="post-type-preview" style="display: flex; flex-wrap: wrap; gap: 15px; font-size: 13px;">
					<?php foreach ( $post_type_preview as $post_type => $count ) : ?>
						<div style="padding: 8px 12px; background: #f0f0f1; border-radius: 3px;">
							<strong><?php echo esc_html( ucfirst( str_replace( '-', ' ', $post_type ) ) ); ?>:</strong>
							<span class="post-type-count" data-type="<?php echo esc_attr( $post_type ); ?>" style="color: #2271b1; font-weight: 600; font-family: 'Courier New', monospace;">
								<?php echo esc_html( number_format( $count ) ); ?>
							</span>
						</div>
					<?php endforeach; ?>
				</div>
			</div>

			<!-- Repeater Table -->
			<div style="margin-bottom: 15px; border: 1px solid #e0e0e0; border-radius: 4px; overflow: hidden;">
				<table class="wp-list-table widefat fixed striped" style="margin: 0;">
					<thead>
						<tr>
							<th style="width: 5%; padding: 10px;">#</th>
							<th style="width: 25%; padding: 10px;">Custom Post Type</th>
							<th style="width: 25%; padding: 10px;">Rubrique</th>
							<th style="width: 20%; padding: 10px;">Spip Field (Optional)</th>
							<th style="width: 20%; padding: 10px;">Spip Field Value (Optional)</th>
							<th style="width: 5%; padding: 10px;"></th>
						</tr>
					</thead>
					<tbody id="rubrique-mapping-rows">
						<?php if ( empty( $rows ) ) : ?>
							<?php $rows = array(
								array( 'post_type' => '', 'rubrique_id' => '', 'spip_field' => '', 'spip_value' => '' ),
							); ?>
						<?php endif; ?>
						<?php foreach ( $rows as $index => $row ) : ?>
							<tr class="rubrique-row">
								<td style="padding: 10px;"><?php echo esc_html( $index + 1 ); ?></td>
								<td style="padding: 10px;">
									<input type="text" class="rubrique-post-type" value="<?php echo esc_attr( $row['post_type'] ); ?>" style="width: 100%;" placeholder="advertisement" />
								</td>
								<td style="padding: 10px;">
									<select class="rubrique-id" style="width: 100%;">
										<option value="">Select rubrique</option>
										<?php
										foreach ( $rubriques_with_counts as $rubrique ) {
											$selected = (int) $row['rubrique_id'] === (int) $rubrique['id_rubrique'] ? 'selected' : '';
											printf(
												'<option value="%d" %s>%d — %s</option>',
												(int) $rubrique['id_rubrique'],
												$selected,
												(int) $rubrique['id_rubrique'],
												esc_html( $rubrique['titre'] )
											);
										}
										?>
									</select>
								</td>
								<td style="padding: 10px;">
									<input type="text" class="rubrique-spip-field" value="<?php echo esc_attr( $row['spip_field'] ); ?>" style="width: 100%;" placeholder="spip_articles.titre" />
								</td>
								<td style="padding: 10px;">
									<input type="text" class="rubrique-spip-value" value="<?php echo esc_attr( $row['spip_value'] ); ?>" style="width: 100%;" placeholder="Fun Fact%" />
								</td>
								<td style="padding: 10px; text-align: center;">
									<button type="button" class="button-link delete-rubrique-row" aria-label="Remove row">✕</button>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<template id="rubrique-row-template">
				<tr class="rubrique-row">
					<td style="padding: 10px;"></td>
					<td style="padding: 10px;">
						<input type="text" class="rubrique-post-type" style="width: 100%;" placeholder="advertisement" />
					</td>
					<td style="padding: 10px;">
						<select class="rubrique-id" style="width: 100%;">
							<option value="">Select rubrique</option>
							<?php echo $rubrique_options; ?>
						</select>
					</td>
					<td style="padding: 10px;">
						<input type="text" class="rubrique-spip-field" style="width: 100%;" placeholder="spip_articles.titre" />
					</td>
					<td style="padding: 10px;">
						<input type="text" class="rubrique-spip-value" style="width: 100%;" placeholder="Fun Fact%" />
					</td>
					<td style="padding: 10px; text-align: center;">
						<button type="button" class="button-link delete-rubrique-row" aria-label="Remove row">✕</button>
					</td>
				</tr>
			</template>

			<div style="display: flex; justify-content: flex-end; margin-bottom: 10px;">
				<button type="button" class="button" id="add-rubrique-row">Add Row</button>
			</div>

			<!-- Action Buttons -->
			<div style="display: flex; gap: 10px; align-items: center;">
				<button type="button" class="button button-primary" id="save-rubrique-mapping">
					Save Mapping
				</button>
				<button type="button" class="button button-secondary" id="reset-rubrique-mapping">
					Reset to Defaults
				</button>
				<span id="rubrique-mapping-status" style="margin-left: 10px; font-style: italic; color: #666;"></span>
			</div>

			<!-- Rubrique Reference -->
			<div style="margin-top: 15px; padding: 12px; background: #fff9e6; border-left: 4px solid #f0b849; border-radius: 3px;">
				<h4 style="margin: 0 0 8px 0; font-size: 13px; color: #996800;">
					<span class="dashicons dashicons-info" style="font-size: 16px; vertical-align: middle;"></span>
					Rubrique Reference (read-only)
				</h4>
				<div style="max-height: 200px; overflow-y: auto; font-size: 12px; color: #666; background: #fff; padding: 8px; border-radius: 3px; border: 1px solid #f0e6cc;">
					<?php foreach ( $rubriques_with_counts as $rubrique ) : ?>
						<div style="display: flex; justify-content: space-between; gap: 8px;">
							<span><strong><?php echo esc_html( $rubrique['id_rubrique'] ); ?></strong> — <?php echo esc_html( $rubrique['titre'] ); ?></span>
							<span style="font-family: 'Courier New', monospace;"><?php echo esc_html( number_format( $rubrique['article_count'] ) ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
