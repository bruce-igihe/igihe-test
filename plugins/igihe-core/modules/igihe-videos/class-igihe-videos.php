<?php
/**
 * IGIHE Videos module
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos {

	const MODULE_NAME = 'igihe-videos';
	const CPT = 'igh-yt-videos';
	const TAXONOMY = 'igh-yt-source';
	const CRON_HOOK = 'igihe_videos_cron_sync';

	public static function init() {
		require_once __DIR__ . '/class-igihe-videos-settings.php';
		require_once __DIR__ . '/class-igihe-videos-source-meta.php';
		require_once __DIR__ . '/class-igihe-videos-api.php';
		require_once __DIR__ . '/class-igihe-videos-storage.php';
		require_once __DIR__ . '/class-igihe-videos-state.php';
		require_once __DIR__ . '/class-igihe-videos-logger.php';

		add_action( 'init', array( __CLASS__, 'register_post_type_and_taxonomy' ) );
		add_action( 'init', array( __CLASS__, 'ensure_manual_term' ), 20 );
		add_action( 'init', array( __CLASS__, 'register_meta' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'register_metabox' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save_video_meta' ), 15, 2 );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'maybe_sync_on_save' ), 20, 3 );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'ensure_manual_source' ), 30, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'hide_taxonomy_menu' ), 99 );
		add_action( 'admin_init', array( __CLASS__, 'redirect_taxonomy_screen' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_fields' ) );
		add_filter( 'image_downsize', array( __CLASS__, 'filter_image_downsize' ), 10, 3 );

		add_filter( 'bulk_actions-edit-' . self::CPT, array( __CLASS__, 'register_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . self::CPT, array( __CLASS__, 'handle_bulk_actions' ), 10, 3 );
		add_action( 'quick_edit_custom_box', array( __CLASS__, 'render_quick_edit' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );

		add_action( 'admin_post_igihe_videos_run_sync', array( __CLASS__, 'handle_run_sync' ) );
		add_action( 'admin_post_igihe_videos_sync_post', array( __CLASS__, 'handle_sync_post' ) );
		add_action( 'wp_ajax_igihe_videos_test_connection', array( __CLASS__, 'handle_test_connection' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_sync' ) );
		add_action( 'update_option_' . Igihe_Videos_Settings::OPTION_KEY, array( __CLASS__, 'maybe_reschedule_cron' ), 10, 2 );
		add_action( 'igihe_feature_disabled', array( __CLASS__, 'on_feature_disabled' ), 10, 1 );

		Igihe_Videos_Settings::init();
		Igihe_Videos_Source_Meta::init();
		Igihe_Videos_Settings::maybe_schedule_cron();
	}

	public static function register_post_type_and_taxonomy() {
		register_post_type( self::CPT, array(
			'labels' => array(
				'name' => 'Youtube Videos',
				'singular_name' => 'Youtube Video',
				'menu_name' => 'Youtube Videos',
				'all_items' => 'All Youtube Videos',
				'edit_item' => 'Edit Youtube Video',
				'view_item' => 'View Youtube Video',
				'add_new_item' => 'Add Youtube Video',
				'add_new' => 'Add Youtube Video',
				'new_item' => 'New Youtube Video',
				'parent_item_colon' => 'Parent Youtube Videos:',
				'search_items' => 'Search Youtube Videos',
				'not_found' => 'No youtube videos found',
				'not_found_in_trash' => 'No youtube videos found in Trash',
				'item_updated' => 'Youtube Video updated.',
			),
			'public' => true,
			'show_in_rest' => true,
			'menu_icon' => 'dashicons-youtube',
			'supports' => array( 'title', 'thumbnail' ),
			'delete_with_user' => false,
		) );

		register_taxonomy( self::TAXONOMY, array( self::CPT ), array(
			'labels' => array(
				'name' => 'Sources',
				'singular_name' => 'Source',
				'menu_name' => 'Sources',
				'all_items' => 'All Sources',
				'edit_item' => 'Edit Source',
				'view_item' => 'View Source',
				'update_item' => 'Update Source',
				'add_new_item' => 'Add New Source',
				'new_item_name' => 'New Source Name',
				'parent_item' => 'Parent Source',
				'parent_item_colon' => 'Parent Source:',
				'search_items' => 'Search Sources',
				'not_found' => 'No sources found',
				'no_terms' => 'No sources',
				'items_list_navigation' => 'Sources list navigation',
				'items_list' => 'Sources list',
				'back_to_items' => '\u2190 Go to sources',
			),
			'public' => true,
			'hierarchical' => true,
			'show_in_menu' => false,
			'show_in_rest' => true,
			'show_admin_column' => true,
			'sort' => true,
		) );
	}

	public static function ensure_manual_term() {
		if ( ! taxonomy_exists( self::TAXONOMY ) ) {
			return;
		}

		$manual = get_term_by( 'slug', 'manual', self::TAXONOMY );
		if ( $manual ) {
			return;
		}

		Igihe_Videos_Source_Meta::allow_term_writes( true );
		wp_insert_term( 'Manual Source', self::TAXONOMY, array( 'slug' => 'manual' ) );
		Igihe_Videos_Source_Meta::allow_term_writes( false );
	}

	public static function hide_taxonomy_menu() {
		$parent = 'edit.php?post_type=' . self::CPT;
		$slug = 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . self::CPT;

		remove_submenu_page( $parent, $slug );

		global $submenu;
		if ( isset( $submenu[ $parent ] ) ) {
			foreach ( $submenu[ $parent ] as $index => $item ) {
				if ( isset( $item[2] ) && $item[2] === $slug ) {
					unset( $submenu[ $parent ][ $index ] );
				}
			}
		}
	}

	public static function redirect_taxonomy_screen() {
		if ( ! isset( $_GET['taxonomy'] ) || $_GET['taxonomy'] !== self::TAXONOMY ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . Igihe_Videos_Settings::SETTINGS_PAGE ) );
		exit;
	}

	public static function register_meta() {
		register_post_meta( self::CPT, Igihe_Videos_Storage::META_VIDEO_ID, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback' => '__return_true',
		) );
		register_post_meta( self::CPT, Igihe_Videos_Storage::META_VIDEO_URL, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'esc_url_raw',
			'auth_callback' => '__return_true',
		) );
		register_post_meta( self::CPT, Igihe_Videos_Storage::META_THUMB_URL, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'esc_url_raw',
			'auth_callback' => '__return_true',
		) );
		register_post_meta( self::CPT, Igihe_Videos_Storage::META_LAST_SEEN, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback' => '__return_true',
		) );
	}

	public static function run_sync() {
		if ( ! Igihe_Videos_State::acquire_lock( 'global_sync', 900 ) ) {
			return array( 'success' => false, 'message' => 'Sync already running.' );
		}

		$result = Igihe_Videos_Storage::sync_all_sources();
		Igihe_Videos_State::release_lock( 'global_sync' );

		return $result;
	}

	public static function handle_run_sync() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_videos_run_sync' );

		$result = self::run_sync();
		Igihe_Videos_State::set_state( 'last_result', wp_json_encode( $result ), 300 );

		$redirect = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=igihe-videos-settings' );
		$redirect = add_query_arg( 'igh_yt_sync_notice', 1, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function handle_sync_post() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_videos_sync_post' );

		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		if ( $post_id > 0 ) {
			Igihe_Videos_Storage::sync_single_post( $post_id );
		}

		$redirect = wp_get_referer() ? wp_get_referer() : admin_url( 'edit.php?post_type=' . self::CPT );
		$redirect = add_query_arg( 'igh_yt_synced_one', 1, $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function register_metabox() {
		add_meta_box(
			'igihe_videos_sync_box',
			'YouTube Sync',
			array( __CLASS__, 'render_metabox' ),
			self::CPT,
			'side',
			'high'
		);
	}

	public static function render_metabox( $post ) {
		wp_nonce_field( 'igihe_videos_meta', 'igihe_videos_meta_nonce' );

		$video_url = get_post_meta( $post->ID, Igihe_Videos_Storage::META_VIDEO_URL, true );
		$video_id = get_post_meta( $post->ID, Igihe_Videos_Storage::META_VIDEO_ID, true );
		if ( $video_id && ! has_post_thumbnail( $post->ID ) ) {
			$thumb_url = Igihe_Videos_Storage::build_thumbnail_url( $video_id );
			Igihe_Videos_Storage::ensure_thumbnail_attachment( $post->ID, $video_id, $thumb_url );
		}
		$sync_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'igihe_videos_sync_post',
					'post_id' => $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'igihe_videos_sync_post'
		);
		echo '<p><label for="igh-yt-video-url"><strong>Video URL</strong></label></p>';
		echo '<input type="url" id="igh-yt-video-url" name="igh_yt_video_url" value="' . esc_attr( $video_url ) . '" class="widefat" placeholder="https://www.youtube.com/watch?v=..." />';
		echo '<p class="description">Use a YouTube URL or video ID for manual entries.</p>';
		echo '<p><a class="button" href="' . esc_url( $sync_url ) . '">Sync from YouTube</a></p>';
	}

	public static function render_quick_edit( $column, $post_type ) {
		if ( $post_type !== self::CPT || $column !== 'title' ) {
			return;
		}
		echo '<fieldset class="inline-edit-col-right">';
		echo '<div class="inline-edit-col">';
		echo '<label class="alignleft">';
		echo '<input type="checkbox" name="igh_yt_quick_sync" value="1" />';
		echo '<span class="checkbox-title">Sync from YouTube</span>';
		echo '</label>';
		echo '</div>';
		echo '</fieldset>';
	}

	public static function maybe_sync_on_save( $post_id, $post, $update ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( isset( $_POST['igh_yt_quick_sync'] ) && (int) $_POST['igh_yt_quick_sync'] === 1 ) {
			if ( isset( $_POST['_inline_edit'] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_POST['_inline_edit'] ) );
				if ( ! wp_verify_nonce( $nonce, 'inlineeditnonce' ) ) {
					return;
				}
			}
			Igihe_Videos_Storage::sync_single_post( $post_id );
		}
	}

	public static function save_video_meta( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['igihe_videos_meta_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['igihe_videos_meta_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'igihe_videos_meta' ) ) {
			return;
		}
		if ( $post->post_type !== self::CPT ) {
			return;
		}

		$raw = isset( $_POST['igh_yt_video_url'] ) ? trim( wp_unslash( $_POST['igh_yt_video_url'] ) ) : '';
		if ( $raw === '' ) {
			delete_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_URL );
			delete_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_ID );
			return;
		}

		$video_id = Igihe_Videos_Storage::extract_video_id_from_url( $raw );
		if ( $video_id === '' ) {
			$video_id = sanitize_text_field( $raw );
		}

		if ( $video_id !== '' ) {
			update_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_ID, $video_id );
			update_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_URL, Igihe_Videos_Storage::build_video_url( $video_id ) );
			$thumb_url = Igihe_Videos_Storage::build_thumbnail_url( $video_id );
			update_post_meta( $post_id, Igihe_Videos_Storage::META_THUMB_URL, $thumb_url );
			Igihe_Videos_Storage::ensure_thumbnail_attachment( $post_id, $video_id, $thumb_url );
		} else {
			$video_url = esc_url_raw( $raw );
			if ( $video_url !== '' ) {
				update_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_URL, $video_url );
			}
		}
	}

	public static function ensure_manual_source( $post_id, $post, $update ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$terms = wp_get_object_terms( $post_id, self::TAXONOMY, array( 'fields' => 'ids' ) );
		if ( ! empty( $terms ) ) {
			return;
		}

		$manual_term = get_term_by( 'slug', 'manual', self::TAXONOMY );
		if ( $manual_term ) {
			wp_set_object_terms( $post_id, array( (int) $manual_term->term_id ), self::TAXONOMY, false );
		}
	}

	public static function register_bulk_actions( $actions ) {
		$actions['igh_yt_sync'] = 'Sync from YouTube';
		return $actions;
	}

	public static function handle_bulk_actions( $redirect_url, $action, $post_ids ) {
		if ( $action !== 'igh_yt_sync' ) {
			return $redirect_url;
		}

		check_admin_referer( 'bulk-posts' );
		foreach ( (array) $post_ids as $post_id ) {
			Igihe_Videos_Storage::sync_single_post( (int) $post_id );
		}

		return add_query_arg( 'igh_yt_synced', count( $post_ids ), $redirect_url );
	}

	public static function enqueue_admin_assets( $hook ) {
		if ( $hook !== 'edit.php' ) {
			return;
		}
		if ( ! isset( $_GET['post_type'] ) || $_GET['post_type'] !== self::CPT ) {
			return;
		}

		wp_enqueue_script(
			'igihe-videos-admin',
			plugins_url( 'admin/js/settings.js', __FILE__ ),
			array( 'jquery' ),
			IGIHE_CORE_V3_VERSION,
			true
		);
	}

	public static function maybe_reschedule_cron( $old_value, $new_value ) {
		Igihe_Videos_Settings::schedule_cron();
	}

	public static function on_feature_disabled( $feature_slug ) {
		if ( $feature_slug !== self::MODULE_NAME ) {
			return;
		}

		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	public static function admin_notices() {
		if ( isset( $_GET['taxonomy'] ) && $_GET['taxonomy'] === self::TAXONOMY ) {
			echo '<div class="notice notice-info"><p>Sources are managed from YouTube Videos settings and are read-only here.</p></div>';
		}
		if ( isset( $_GET['igh_yt_synced_one'] ) && current_user_can( 'edit_posts' ) ) {
			echo '<div class="notice notice-success"><p>Video synced from YouTube.</p></div>';
		}
		if ( isset( $_GET['igh_yt_synced'] ) && current_user_can( 'edit_posts' ) ) {
			$count = (int) $_GET['igh_yt_synced'];
			printf( '<div class="notice notice-success"><p>Synced %d YouTube videos.</p></div>', $count );
		}

		if ( isset( $_GET['igh_yt_sync_notice'] ) && current_user_can( 'manage_options' ) ) {
			$raw = Igihe_Videos_State::get_state( 'last_result' );
			$result = $raw ? json_decode( $raw, true ) : array();
			if ( ! empty( $result['success'] ) ) {
				$created = isset( $result['created'] ) ? (int) $result['created'] : 0;
				$skipped = isset( $result['skipped'] ) ? (int) $result['skipped'] : 0;
				$deleted = isset( $result['deleted'] ) ? (int) $result['deleted'] : 0;
				printf(
					'<div class="notice notice-success"><p>Sync complete. Created: %d, Skipped: %d, Deleted: %d.</p></div>',
					$created,
					$skipped,
					$deleted
				);
			} else {
				echo '<div class="notice notice-error"><p>Sync failed. Check source errors.</p></div>';
			}
		}

		if ( isset( $_GET['igh_yt_readonly'] ) ) {
			echo '<div class="notice notice-warning"><p>Sources are managed from YouTube Videos settings and are read-only here.</p></div>';
		}
	}

	public static function handle_test_connection() {
		check_ajax_referer( 'igihe_videos_test_connection', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}

		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( $api_key === '' ) {
			wp_send_json_error( array( 'message' => 'API key is required.' ), 400 );
		}

		$url = add_query_arg( array(
			'part' => 'id',
			'id' => 'dQw4w9WgXcQ',
			'key' => $api_key,
		), 'https://www.googleapis.com/youtube/v3/videos' );

		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) ) {
			wp_send_json_error( array( 'message' => $response->get_error_message() ) );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code !== 200 ) {
			$message = 'Connection failed.';
			if ( isset( $data['error']['message'] ) ) {
				$message = $data['error']['message'];
			}
			wp_send_json_error( array( 'message' => $message ), $code );
		}

		wp_send_json_success( array( 'message' => 'Connection successful.' ) );
	}

	public static function filter_image_downsize( $downsize, $id, $size ) {
		$video_id = get_post_meta( $id, 'igh_yt_video_id', true );
		if ( ! $video_id ) {
			return $downsize;
		}

		$thumb_url = get_post_meta( $id, 'igh_yt_thumb_url', true );
		if ( ! $thumb_url ) {
			$thumb_url = Igihe_Videos_Storage::build_thumbnail_url( $video_id );
		}

		return array( $thumb_url, 0, 0, true );
	}

	public static function register_rest_fields() {
		register_rest_field(
			self::CPT,
			'video_url',
			array(
				'get_callback' => array( __CLASS__, 'get_rest_video_url' ),
				'schema' => array(
					'description' => 'YouTube video URL',
					'type' => 'string',
					'context' => array( 'view', 'edit' ),
				),
			)
		);
	}

	public static function get_rest_video_url( $object ) {
		$post_id = isset( $object['id'] ) ? (int) $object['id'] : 0;
		if ( ! $post_id ) {
			return null;
		}

		$url = get_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_URL, true );
		if ( $url ) {
			return $url;
		}

		$video_id = get_post_meta( $post_id, Igihe_Videos_Storage::META_VIDEO_ID, true );
		return $video_id ? Igihe_Videos_Storage::build_video_url( $video_id ) : null;
	}
}
