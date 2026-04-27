<?php
/**
 * IGIHE Videos settings
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_Settings {

	const OPTION_KEY = 'igh_yt_settings';
	const SETTINGS_PAGE = 'igihe-videos-settings';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ), 12 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule_cron' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_post_igihe_videos_save_sources', array( __CLASS__, 'handle_save_sources' ) );
	}

	public static function add_settings_page() {
		add_submenu_page(
			'igihe-features',
			'YouTube Videos Settings',
			'YouTube Videos',
			'manage_options',
			self::SETTINGS_PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			'igihe_videos_settings',
			self::OPTION_KEY,
			array(
				'type' => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);

		add_settings_section(
			'igihe_videos_api',
			'API Settings',
			'__return_false',
			'igihe_videos_settings_api'
		);

		add_settings_field(
			'igh_yt_api_key',
			'YouTube API Key',
			array( __CLASS__, 'render_api_key' ),
			'igihe_videos_settings_api',
			'igihe_videos_api'
		);

		add_settings_section(
			'igihe_videos_sync',
			'Sync Settings',
			'__return_false',
			'igihe_videos_settings_sync'
		);

		add_settings_field(
			'igh_yt_enable_cron',
			'Enable Scheduled Sync',
			array( __CLASS__, 'render_enable_cron' ),
			'igihe_videos_settings_sync',
			'igihe_videos_sync'
		);

		add_settings_field(
			'igh_yt_interval',
			'Sync Interval',
			array( __CLASS__, 'render_interval' ),
			'igihe_videos_settings_sync',
			'igihe_videos_sync'
		);

		add_settings_field(
			'igh_yt_post_status',
			'Default Post Status',
			array( __CLASS__, 'render_post_status' ),
			'igihe_videos_settings_sync',
			'igihe_videos_sync'
		);
	}

	public static function sanitize_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$allowed_intervals = array( 'hourly', 'twicedaily', 'daily' );
		$allowed_status = array( 'publish', 'draft', 'private' );

		$existing = self::get_settings();

		return array(
			'api_key' => isset( $settings['api_key'] ) ? sanitize_text_field( $settings['api_key'] ) : '',
			'enable_cron' => ! empty( $settings['enable_cron'] ) ? 1 : 0,
			'interval' => isset( $settings['interval'] ) && in_array( $settings['interval'], $allowed_intervals, true ) ? $settings['interval'] : 'hourly',
			'post_status' => isset( $settings['post_status'] ) && in_array( $settings['post_status'], $allowed_status, true ) ? $settings['post_status'] : 'publish',
			'sources' => isset( $settings['sources'] ) ? $settings['sources'] : ( isset( $existing['sources'] ) ? $existing['sources'] : array() ),
		);
	}

	public static function get_settings() {
		$defaults = array(
			'api_key' => '',
			'enable_cron' => 1,
			'interval' => 'hourly',
			'post_status' => 'publish',
			'sources' => array(),
		);

		$settings = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( $settings, $defaults );
	}

	public static function get_sources() {
		$settings = self::get_settings();
		return isset( $settings['sources'] ) && is_array( $settings['sources'] ) ? $settings['sources'] : array();
	}

	public static function get_term_id_for_source( $type, $source_id ) {
		$slug = self::build_source_slug( $type, $source_id );
		$term = get_term_by( 'slug', $slug, Igihe_Videos::TAXONOMY );
		return $term ? (int) $term->term_id : 0;
	}

	public static function render_api_key() {
		$settings = self::get_settings();
		$value = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
		printf(
			'<input type="password" name="%s[api_key]" value="%s" class="regular-text" autocomplete="off" />',
			esc_attr( self::OPTION_KEY ),
			esc_attr( $value )
		);
		echo '<p class="description">Enter your YouTube Data API v3 key.</p>';
	}

	public static function render_enable_cron() {
		$settings = self::get_settings();
		$checked = ! empty( $settings['enable_cron'] ) ? 'checked' : '';
		echo '<label>';
		echo '<input type="checkbox" name="' . esc_attr( self::OPTION_KEY ) . '[enable_cron]" value="1" ' . $checked . ' />';
		echo 'Enable scheduled sync';
		echo '</label>';
	}

	public static function render_interval() {
		$settings = self::get_settings();
		$current = isset( $settings['interval'] ) ? $settings['interval'] : 'hourly';
		$options = array(
			'hourly' => 'Hourly',
			'twicedaily' => 'Twice Daily',
			'daily' => 'Daily',
		);

		echo '<select name="' . esc_attr( self::OPTION_KEY ) . '[interval]">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	public static function render_post_status() {
		$settings = self::get_settings();
		$current = isset( $settings['post_status'] ) ? $settings['post_status'] : 'publish';
		$options = array(
			'publish' => 'Publish',
			'draft' => 'Draft',
			'private' => 'Private',
		);

		echo '<select name="' . esc_attr( self::OPTION_KEY ) . '[post_status]">';
		foreach ( $options as $value => $label ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$sync_url = wp_nonce_url(
			add_query_arg( 'action', 'igihe_videos_run_sync', admin_url( 'admin-post.php' ) ),
			'igihe_videos_run_sync'
		);

		$source_saved = isset( $_GET['igh_yt_sources_saved'] );
		?>
		<style>
			.igihe-card {
				background: #fff;
				border: 1px solid #e0e0e0;
				border-radius: 4px;
				padding: 24px;
				box-shadow: 0 1px 3px rgba(0,0,0,0.06);
			}
			.igihe-grid {
				display: grid;
				grid-template-columns: 1.1fr 0.9fr;
				gap: 20px;
				margin-top: 20px;
			}
			.igihe-card table {
				width: 100%;
				table-layout: fixed;
			}
			.igihe-card th,
			.igihe-card td {
				word-break: break-word;
				overflow-wrap: anywhere;
			}
			.igihe-table-wrap {
				overflow-x: auto;
			}
			.igihe-sources-table input,
			.igihe-sources-table select {
				width: 100%;
			}
			.igihe-card h2 {
				margin-top: 0;
				padding-bottom: 10px;
				border-bottom: 1px solid #e0e0e0;
			}
			.igihe-tab-btn {
				border: 1px solid #c3c4c7;
				background: #f0f0f1;
				color: #2c3338;
			}
			.igihe-tab-btn.active {
				background: #2271b1;
				color: #fff;
				border-color: #2271b1;
			}
			@media (max-width: 1100px) {
				.igihe-grid {
					grid-template-columns: 1fr;
				}
			}
		</style>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php if ( $source_saved ) : ?>
				<div class="notice notice-success"><p>YouTube sources saved.</p></div>
			<?php endif; ?>

			<div class="igihe-grid">
				<div>
					<div class="igihe-card">
						<h2>Settings</h2>
						<form method="post" action="options.php">
							<?php settings_fields( 'igihe_videos_settings' ); ?>
							<?php do_settings_sections( 'igihe_videos_settings_api' ); ?>
							<?php do_settings_sections( 'igihe_videos_settings_sync' ); ?>

							<div style="display: flex; gap: 10px; align-items: center; margin-top: 20px;">
								<?php submit_button( __( 'Save Changes', 'igihe-core' ), 'primary', 'submit', false ); ?>
								<button type="button" class="button" id="igihe-videos-test-connection">Test Connection</button>
								<span id="igihe-videos-test-result" style="margin-left: 6px;"></span>
							</div>
						</form>
					</div>

					<div class="igihe-card" style="margin-top: 20px;">
						<h2>YouTube Sources</h2>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'igihe_videos_save_sources' ); ?>
							<input type="hidden" name="action" value="igihe_videos_save_sources" />
							<?php self::render_sources(); ?>
							<div style="display: flex; gap: 10px; align-items: center; margin-top: 16px;">
								<button type="submit" class="button button-primary">Save Sources</button>
								<button type="button" class="button" id="igihe-yt-add-source">Add Source</button>
								<a class="button" href="<?php echo esc_url( $sync_url ); ?>">Run Sync Now</a>
							</div>
						</form>
					</div>
				</div>

				<div>
					<div class="igihe-card">
						<h2>Source Monitoring</h2>
						<div class="igihe-table-wrap">
							<?php self::render_monitoring_table(); ?>
						</div>
					</div>

					<div class="igihe-card" style="margin-top: 20px;">
						<h2>Logs</h2>
						<div style="margin-bottom: 10px;">
							<button class="button igihe-tab-btn active" data-tab="activity">Activity</button>
							<button class="button igihe-tab-btn" data-tab="errors">Errors</button>
						</div>
						<div id="igihe-log-activity"><?php self::render_logs( 'activity' ); ?></div>
						<div id="igihe-log-errors" style="display:none;"><?php self::render_logs( 'errors' ); ?></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	public static function render_sources() {
		$sources = self::get_sources();
		?>
		<table class="widefat striped igihe-sources-table">
			<thead>
				<tr>
					<th style="width: 22%;">Label</th>
					<th style="width: 18%;">Type</th>
					<th style="width: 38%;">Source ID</th>
					<th style="width: 14%;">Limit</th>
					<th style="width: 8%;"></th>
				</tr>
			</thead>
			<tbody id="igihe-yt-sources-body">
				<?php if ( empty( $sources ) ) : ?>
					<tr>
						<td><input type="text" name="sources[0][label]" value="" class="regular-text" /></td>
						<td>
							<select name="sources[0][type]">
								<option value="channel">Channel</option>
								<option value="playlist">Playlist</option>
							</select>
						</td>
						<td><input type="text" name="sources[0][id]" value="" class="regular-text" /></td>
						<td><input type="number" name="sources[0][limit]" value="10" min="1" max="200" /></td>
						<td></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $sources as $index => $source ) : ?>
						<tr>
							<td><input type="text" name="sources[<?php echo (int) $index; ?>][label]" value="<?php echo esc_attr( $source['label'] ); ?>" class="regular-text" /></td>
							<td>
								<select name="sources[<?php echo (int) $index; ?>][type]">
									<option value="channel" <?php selected( $source['type'], 'channel' ); ?>>Channel</option>
									<option value="playlist" <?php selected( $source['type'], 'playlist' ); ?>>Playlist</option>
								</select>
							</td>
							<td><input type="text" name="sources[<?php echo (int) $index; ?>][id]" value="<?php echo esc_attr( $source['id'] ); ?>" class="regular-text" /></td>
							<td><input type="number" name="sources[<?php echo (int) $index; ?>][limit]" value="<?php echo esc_attr( $source['limit'] ); ?>" min="1" max="200" /></td>
							<td><button type="button" class="button-link delete-yt-source">✕</button></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>

		<template id="igihe-yt-source-template">
			<tr>
				<td><input type="text" class="yt-source-label regular-text" /></td>
				<td>
					<select class="yt-source-type">
						<option value="channel">Channel</option>
						<option value="playlist">Playlist</option>
					</select>
				</td>
				<td><input type="text" class="yt-source-id regular-text" /></td>
				<td><input type="number" class="yt-source-limit" value="10" min="1" max="200" /></td>
				<td><button type="button" class="button-link delete-yt-source">✕</button></td>
			</tr>
		</template>
		<?php
	}

	private static function render_monitoring_table() {
		$terms = get_terms( array(
			'taxonomy' => Igihe_Videos::TAXONOMY,
			'hide_empty' => false,
		) );

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			echo '<p>No sources found.</p>';
			return;
		}

		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th>Name</th><th>Type</th><th>Limit</th><th>Videos</th><th>Last Sync</th>';
		echo '</tr></thead><tbody>';

		foreach ( $terms as $term ) {
			$type = get_term_meta( $term->term_id, Igihe_Videos_Source_Meta::TYPE_KEY, true );
			$limit = get_term_meta( $term->term_id, Igihe_Videos_Source_Meta::LIMIT_KEY, true );
			$last_sync = get_term_meta( $term->term_id, Igihe_Videos_Source_Meta::LAST_SYNC_KEY, true );

			echo '<tr>';
			echo '<td>' . esc_html( $term->name ) . '</td>';
			echo '<td>' . esc_html( $type ? $type : 'manual' ) . '</td>';
			echo '<td>' . esc_html( $limit ? $limit : 10 ) . '</td>';
			echo '<td>' . esc_html( $term->count ) . '</td>';
			echo '<td>' . esc_html( $last_sync ? $last_sync : 'Never' ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	private static function render_logs( $type ) {
		$entries = $type === 'errors'
			? Igihe_Videos_Logger::get_errors( 50 )
			: Igihe_Videos_Logger::get_activity( 50 );

		if ( empty( $entries ) ) {
			echo '<div style="color:#666;">No log entries.</div>';
			return;
		}

		echo '<div style="max-height: 260px; overflow-y: auto; background: #f7f7f7; padding: 12px; border-radius: 3px;">';
		foreach ( $entries as $entry ) {
			$time = isset( $entry['timestamp'] ) ? $entry['timestamp'] : '';
			$message = isset( $entry['message'] ) ? $entry['message'] : '';
			echo '<div style="padding: 8px 0; border-bottom: 1px solid #e0e0e0;">';
			echo '<div style="font-size:11px; color:#999;">' . esc_html( $time ) . '</div>';
			echo '<div style="font-size:12px; color:#333;">' . esc_html( $message ) . '</div>';
			echo '</div>';
		}
		echo '</div>';
	}

	public static function handle_save_sources() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_videos_save_sources' );

		$settings = self::get_settings();
		$existing_sources = isset( $settings['sources'] ) ? $settings['sources'] : array();
		$sources = isset( $_POST['sources'] ) ? (array) wp_unslash( $_POST['sources'] ) : array();
		$sanitized = self::sanitize_sources( $sources );

		$existing_slugs = array();
		foreach ( $existing_sources as $source ) {
			if ( empty( $source['type'] ) || empty( $source['id'] ) ) {
				continue;
			}
			$existing_slugs[] = self::build_source_slug( $source['type'], $source['id'] );
		}
		$new_slugs = array();
		foreach ( $sanitized as $source ) {
			$new_slugs[] = self::build_source_slug( $source['type'], $source['id'] );
		}
		$removed_slugs = array_diff( $existing_slugs, $new_slugs );
		if ( ! empty( $removed_slugs ) ) {
			foreach ( $removed_slugs as $slug ) {
				$term = get_term_by( 'slug', $slug, Igihe_Videos::TAXONOMY );
				if ( $term && $term->slug !== 'manual' ) {
					Igihe_Videos_Storage::cleanup_removed_source( (int) $term->term_id );
				}
			}
		}

		$settings['sources'] = $sanitized;
		update_option( self::OPTION_KEY, $settings );
		self::sync_sources_to_terms( $sanitized );

		$redirect = admin_url( 'admin.php?page=' . self::SETTINGS_PAGE );
		$redirect = add_query_arg( 'igh_yt_sources_saved', 1, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	private static function sanitize_sources( $sources ) {
		$allowed_types = array( 'channel', 'playlist' );
		$clean = array();

		foreach ( $sources as $row ) {
			$type = isset( $row['type'] ) ? sanitize_key( $row['type'] ) : '';
			$source_id = isset( $row['id'] ) ? sanitize_text_field( $row['id'] ) : '';
			$label = isset( $row['label'] ) ? sanitize_text_field( $row['label'] ) : '';
			$limit = isset( $row['limit'] ) ? (int) $row['limit'] : 10;

			if ( ! in_array( $type, $allowed_types, true ) ) {
				continue;
			}
			if ( $source_id === '' ) {
				continue;
			}
			if ( $label === '' ) {
				$label = strtoupper( $type ) . ' ' . $source_id;
			}
			if ( $limit <= 0 ) {
				$limit = 10;
			}

			$clean[] = array(
				'type' => $type,
				'id' => $source_id,
				'label' => $label,
				'limit' => min( $limit, 200 ),
			);
		}

		return $clean;
	}

	public static function schedule_cron() {
		$settings = self::get_settings();
		$enabled = ! empty( $settings['enable_cron'] );
		$interval = isset( $settings['interval'] ) ? $settings['interval'] : 'hourly';

		$timestamp = wp_next_scheduled( Igihe_Videos::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, Igihe_Videos::CRON_HOOK );
		}

		if ( $enabled ) {
			wp_schedule_event( time() + 60, $interval, Igihe_Videos::CRON_HOOK );
		}
	}

	public static function maybe_schedule_cron() {
		$settings = self::get_settings();
		if ( empty( $settings['enable_cron'] ) ) {
			return;
		}

		if ( ! wp_next_scheduled( Igihe_Videos::CRON_HOOK ) ) {
			self::schedule_cron();
		}
	}

	public static function enqueue_assets( $hook ) {
		if ( strpos( $hook, self::SETTINGS_PAGE ) === false ) {
			return;
		}

		$script_path = plugin_dir_path( __FILE__ ) . 'admin/js/settings.js';
		$version = file_exists( $script_path ) ? filemtime( $script_path ) : IGIHE_CORE_V3_VERSION;

		wp_enqueue_script(
			'igihe-videos-settings',
			plugins_url( 'admin/js/settings.js', __FILE__ ),
			array( 'jquery' ),
			$version,
			true
		);

		wp_localize_script(
			'igihe-videos-settings',
			'igiheVideosSettings',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'igihe_videos_test_connection' ),
			)
		);
	}

	private static function sync_sources_to_terms( $sources ) {
		$sources = is_array( $sources ) ? $sources : array();

		Igihe_Videos_Source_Meta::allow_term_writes( true );

		$manual_term = get_term_by( 'slug', 'manual', Igihe_Videos::TAXONOMY );
		if ( ! $manual_term ) {
			$manual_term = wp_insert_term( 'Manual Source', Igihe_Videos::TAXONOMY, array( 'slug' => 'manual' ) );
		}

		$desired_slugs = array( 'manual' );
		foreach ( $sources as $source ) {
			$slug = self::build_source_slug( $source['type'], $source['id'] );
			$desired_slugs[] = $slug;

			$existing = get_term_by( 'slug', $slug, Igihe_Videos::TAXONOMY );
			if ( ! $existing ) {
				$created = wp_insert_term( $source['label'], Igihe_Videos::TAXONOMY, array( 'slug' => $slug ) );
				if ( is_wp_error( $created ) ) {
					continue;
				}
				$term_id = $created['term_id'];
			} else {
				$term_id = $existing->term_id;
				wp_update_term( $term_id, Igihe_Videos::TAXONOMY, array( 'name' => $source['label'] ) );
			}

			update_term_meta( $term_id, Igihe_Videos_Source_Meta::TYPE_KEY, $source['type'] );
			update_term_meta( $term_id, Igihe_Videos_Source_Meta::ID_KEY, $source['id'] );
			update_term_meta( $term_id, Igihe_Videos_Source_Meta::LIMIT_KEY, (int) $source['limit'] );
		}

		$terms = get_terms( array(
			'taxonomy' => Igihe_Videos::TAXONOMY,
			'hide_empty' => false,
		) );

		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				if ( ! in_array( $term->slug, $desired_slugs, true ) ) {
					wp_delete_term( $term->term_id, Igihe_Videos::TAXONOMY );
				}
			}
		}

		Igihe_Videos_Source_Meta::allow_term_writes( false );
	}

	private static function build_source_slug( $type, $source_id ) {
		$base = 'yt-' . sanitize_key( $type ) . '-' . sanitize_title( $source_id );
		return substr( $base, 0, 190 );
	}
}
