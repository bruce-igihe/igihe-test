<?php
/**
 * SPIP to WordPress Migration Module
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Migrator
 * Handles migration of content from SPIP databases to WordPress
 */
class SPIP_Migrator {

	/**
	 * Module name
	 */
	const MODULE_NAME = 'spip-migrator';

	/**
	 * Module slug
	 */
	const MODULE_SLUG = 'spip_migrator';

	/**
	 * Initialize the module
	 */
	public static function init() {
		// Load database class
		require_once dirname( __FILE__ ) . '/class-spip-database.php';

		// Load Redis helper class
		require_once dirname( __FILE__ ) . '/class-spip-redis-helper.php';

		// Load settings class
		require_once dirname( __FILE__ ) . '/class-spip-migrator-settings.php';

		// Load migration engine class
		require_once dirname( __FILE__ ) . '/class-spip-migration-engine.php';

		// Load logger class
		require_once dirname( __FILE__ ) . '/class-spip-migration-logger.php';

		// Load content-type migrators
		require_once dirname( __FILE__ ) . '/content-types/class-spip-user-migrator.php';
		require_once dirname( __FILE__ ) . '/content-types/class-spip-terms-migrator.php';
		require_once dirname( __FILE__ ) . '/content-types/class-spip-articles-migrator.php';
		require_once dirname( __FILE__ ) . '/content-types/class-spip-media-migrator.php';
		require_once dirname( __FILE__ ) . '/content-types/class-spip-other-migrator.php';

		// Initialize settings page
		SPIP_Migrator_Settings::init();

		// Register AJAX handlers
		add_action( 'wp_ajax_igihe_test_spip_connection', array( 'Igihe_Core_V3\Modules\SPIP_Database', 'handle_ajax_test_connection' ) );

		// Users migration
		add_action( 'wp_ajax_igihe_migrate_users', array( 'Igihe_Core_V3\Modules\SPIP_User_Migrator', 'handle_ajax_migrate' ) );
		add_action( 'wp_ajax_igihe_get_failed_users', array( __CLASS__, 'ajax_get_failed_users' ) );
		add_action( 'wp_ajax_igihe_get_failed_records', array( __CLASS__, 'ajax_get_failed_records' ) );
		add_action( 'wp_ajax_igihe_get_migration_stats', array( __CLASS__, 'ajax_get_migration_stats' ) );
		add_action( 'wp_ajax_igihe_pause_migration', array( __CLASS__, 'ajax_pause_migration' ) );
		add_action( 'wp_ajax_igihe_resume_migration', array( __CLASS__, 'ajax_resume_migration' ) );
		add_action( 'wp_ajax_igihe_pause_users', array( __CLASS__, 'ajax_pause_users' ) );
		add_action( 'wp_ajax_igihe_resume_users', array( __CLASS__, 'ajax_resume_users' ) );

		// Categories migration
		add_action( 'wp_ajax_igihe_migrate_categories', array( 'Igihe_Core_V3\Modules\SPIP_Terms_Migrator', 'handle_ajax_migrate_categories' ) );

		// Tags migration
		add_action( 'wp_ajax_igihe_migrate_tags', array( 'Igihe_Core_V3\Modules\SPIP_Terms_Migrator', 'handle_ajax_migrate_tags' ) );

		// Articles rubrique mapping configuration
		add_action( 'wp_ajax_igihe_save_rubrique_mapping', array( 'Igihe_Core_V3\Modules\SPIP_Articles_Migrator', 'handle_ajax_save_mapping' ) );
		add_action( 'wp_ajax_igihe_reset_rubrique_mapping', array( 'Igihe_Core_V3\Modules\SPIP_Articles_Migrator', 'handle_ajax_reset_mapping' ) );
		add_action( 'wp_ajax_igihe_migrate_articles', array( 'Igihe_Core_V3\Modules\SPIP_Articles_Migrator', 'handle_ajax_migrate_by_post_type' ) );
		add_action( 'wp_ajax_igihe_migrate_bylines', array( 'Igihe_Core_V3\Modules\SPIP_Articles_Migrator', 'handle_ajax_migrate_bylines' ) );
		add_action( 'wp_ajax_igihe_migrate_media', array( 'Igihe_Core_V3\Modules\SPIP_Media_Migrator', 'handle_ajax_migrate' ) );
		add_action( 'wp_ajax_igihe_finalize_media_guids', array( 'Igihe_Core_V3\Modules\SPIP_Media_Migrator', 'handle_ajax_finalize_guids' ) );
		add_action( 'wp_ajax_igihe_migrate_comments', array( 'Igihe_Core_V3\Modules\SPIP_Other_Migrator', 'handle_ajax_migrate_comments' ) );

		// Dynamic purge handler (works for ALL content types)
		add_action( 'wp_ajax_igihe_purge_migrated', array( __CLASS__, 'ajax_purge_migrated' ) );

		// Logging handlers
		add_action( 'wp_ajax_igihe_get_migration_logs', array( __CLASS__, 'ajax_get_logs' ) );
		add_action( 'wp_ajax_igihe_clear_migration_logs', array( __CLASS__, 'ajax_clear_logs' ) );
		// Migrated user access handled by core settings (always-on).
		// login_form notice removed; per-user error message is enough.

		// Ensure taxonomies apply to Phase 2 custom post types
		add_action( 'init', array( __CLASS__, 'register_phase2_taxonomies' ), 20 );

		// Normalize media library queries during migration
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'normalize_media_library_query' ), 20 );
		add_action( 'pre_get_posts', array( __CLASS__, 'normalize_media_library_list_query' ), 20 );
	}

	/**
	 * Get module information
	 */
	public static function get_info() {
		return array(
			'name'        => 'SPIP Migrator',
			'description' => 'Migrate content from SPIP databases to WordPress',
			'version'     => '0.1.0',
			'author'      => 'Bruce Mugwaneza',
		);
	}

	/**
	 * Return hotlink URL for migrated attachments.
	 *
	 * @param string $url Current URL
	 * @param int    $post_id Attachment ID
	 * @return string
	 */
	public static function filter_attachment_url( $url, $post_id ) {
		$hotlink_url = get_post_meta( $post_id, 'spip_hotlink_url', true );
		if ( ! empty( $hotlink_url ) ) {
			return $hotlink_url;
		}

		$file = get_post_meta( $post_id, '_wp_attached_file', true );
		$marker = 'spip-hotlink/';
		if ( ! $file || strpos( $file, $marker ) !== 0 ) {
			return $url;
		}

		$settings = SPIP_Migrator_Settings::get_settings();
		$base_url = isset( $settings['media_base_url'] ) ? rtrim( $settings['media_base_url'], '/' ) : '';
		$base_dir = isset( $settings['image_base_directory'] ) ? trim( $settings['image_base_directory'], '/' ) : '';

		if ( empty( $base_url ) || empty( $base_dir ) ) {
			return $url;
		}

		$relative = ltrim( substr( $file, strlen( $marker ) ), '/' );

		return $base_url . '/' . $base_dir . '/' . $relative;
	}

	/**
	 * Normalize media library AJAX queries to avoid empty post__in filters.
	 *
	 * @param array $query
	 * @return array
	 */
	public static function normalize_media_library_query( $query ) {
		if ( ! is_admin() || ! isset( $query['post_type'] ) || $query['post_type'] !== 'attachment' ) {
			return $query;
		}

		if ( isset( $query['post__in'] ) && is_array( $query['post__in'] ) && empty( $query['post__in'] ) ) {
			unset( $query['post__in'] );
		}

		if ( empty( $query['post_status'] ) ) {
			$query['post_status'] = 'inherit';
		}

		return $query;
	}

	/**
	 * Normalize media library list table queries in upload.php.
	 *
	 * @param \WP_Query $query
	 * @return void
	 */
	public static function normalize_media_library_list_query( $query ) {
		global $pagenow;

		if ( ! is_admin() || $pagenow !== 'upload.php' || ! $query->is_main_query() ) {
			return;
		}

		if ( $query->get( 'post_type' ) !== 'attachment' ) {
			return;
		}

		$post__in = $query->get( 'post__in' );
		if ( is_array( $post__in ) && empty( $post__in ) ) {
			$query->set( 'post__in', null );
		}

		if ( ! $query->get( 'post_status' ) ) {
			$query->set( 'post_status', 'inherit' );
		}
	}

	// Migrated user access logic moved to core settings.

	// login_form_message removed intentionally; rely on per-user login error instead.

	/**
	 * Return failed user migration records from Redis
	 */
	public static function ajax_get_failed_users() {
		self::assert_admin_ajax();
		$failed = SPIP_Redis_Helper::get_failed_records( 'user' );
		wp_send_json_success( array( 'failed' => $failed ) );
	}

	/**
	 * Return failed migration records for a given entity
	 */
	public static function ajax_get_failed_records() {
		self::assert_admin_ajax();

		$entity = isset( $_POST['entity'] ) ? sanitize_text_field( wp_unslash( $_POST['entity'] ) ) : '';
		if ( empty( $entity ) ) {
			wp_send_json_error( array( 'message' => 'Entity type required' ), 400 );
		}

		$failed = SPIP_Redis_Helper::get_failed_records( $entity );
		wp_send_json_success( array( 'failed' => $failed ) );
	}

	/**
	 * Return migration status/progress for a given entity
	 */
	public static function ajax_get_migration_stats() {
		self::assert_admin_ajax();

		$entity = isset( $_POST['entity'] ) ? sanitize_text_field( wp_unslash( $_POST['entity'] ) ) : '';
		if ( empty( $entity ) ) {
			wp_send_json_error( array( 'message' => 'Entity type required' ), 400 );
		}

		$status_entity = self::map_entity_to_status( $entity );
		$stats = SPIP_Migration_Engine::get_stats( $status_entity );

		wp_send_json_success( array(
			'entity' => $entity,
			'status' => $stats['status'],
			'progress' => $stats['progress'],
			'timer' => $stats['timer'],
			'summary' => $stats['summary'],
		) );
	}

	/**
	 * Pause migration for an entity
	 */
	public static function ajax_pause_migration() {
		self::assert_admin_ajax();

		$entity = isset( $_POST['entity'] ) ? sanitize_text_field( wp_unslash( $_POST['entity'] ) ) : '';
		if ( empty( $entity ) ) {
			wp_send_json_error( array( 'message' => 'Entity type required' ), 400 );
		}

		$status_entity = self::map_entity_to_status( $entity );
		SPIP_Redis_Helper::set_status( $status_entity, 'paused' );
		SPIP_Redis_Helper::pause_timer( $status_entity );
		wp_send_json_success( array( 'status' => 'paused' ) );
	}

	/**
	 * Resume migration for an entity
	 */
	public static function ajax_resume_migration() {
		self::assert_admin_ajax();

		$entity = isset( $_POST['entity'] ) ? sanitize_text_field( wp_unslash( $_POST['entity'] ) ) : '';
		if ( empty( $entity ) ) {
			wp_send_json_error( array( 'message' => 'Entity type required' ), 400 );
		}

		$status_entity = self::map_entity_to_status( $entity );
		SPIP_Redis_Helper::set_status( $status_entity, 'pending' );
		wp_send_json_success( array( 'status' => 'pending' ) );
	}

	/**
	 * Map UI entity slug to status entity key
	 *
	 * @param string $entity Entity slug
	 * @return string
	 */
	private static function map_entity_to_status( $entity ) {
		switch ( $entity ) {
			case 'users':
				return 'user';
			case 'categories':
				return 'category';
			case 'tags':
				return 'tag';
			case 'advertisement':
				return 'article_advertisement';
			case 'opinion':
				return 'article_opinion';
			case 'announcement':
				return 'article_announcement';
			case 'advertorial':
				return 'article_advertorial';
			case 'fact-of-the-day':
				return 'article_fact-of-the-day';
			case 'post':
				return 'article_post';
			case 'bylines':
				return 'byline';
			case 'media':
				return 'media';
			case 'comments':
				return 'comment';
			default:
				return $entity;
		}
	}

	/**
	 * Pause users migration
	 */
	public static function ajax_pause_users() {
		self::assert_admin_ajax();
		SPIP_Redis_Helper::set_status( 'user', 'paused' );
		SPIP_Redis_Helper::pause_timer( 'user' );
		wp_send_json_success( array( 'status' => 'paused' ) );
	}

	/**
	 * Resume users migration (sets status to in_progress; client should call migrate again)
	 */
	public static function ajax_resume_users() {
		self::assert_admin_ajax();
		SPIP_Redis_Helper::set_status( 'user', 'pending' );
		wp_send_json_success( array( 'status' => 'pending' ) );
	}

	/**
	 * Dynamic purge handler - works for ANY content type
	 * Replaces entity-specific purge functions
	 */
	public static function ajax_purge_migrated() {
		self::assert_admin_ajax();

		// Get entity type from POST
		$entity = isset( $_POST['entity'] ) ? sanitize_text_field( wp_unslash( $_POST['entity'] ) ) : '';
		if ( empty( $entity ) ) {
			wp_send_json_error( array( 'message' => 'Entity type required' ), 400 );
		}

		// Entity configuration map
		$configs = array(
			'users' => array(
				'entity_type'             => 'user',
				'meta_table'              => 'usermeta',
				'meta_id_field'           => 'user_id',
				'delete_callback'         => 'wp_delete_user',
				'reassign_target_finder'  => function( $migrated_ids ) {
					// Find non-migrated administrator
					$admin_ids = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => -1 ) );
					foreach ( $admin_ids as $aid ) {
						if ( ! in_array( (int) $aid, $migrated_ids, true ) ) {
							return (int) $aid;
						}
					}
					// Fall back to any non-migrated user
					$all_ids = get_users( array( 'fields' => 'ID', 'number' => -1 ) );
					foreach ( $all_ids as $uid ) {
						if ( ! in_array( (int) $uid, $migrated_ids, true ) ) {
							return (int) $uid;
						}
					}
					return null;
				},
			),
			'categories' => array(
				'entity_type'    => 'category',
				'meta_table'     => 'termmeta',
				'meta_id_field'  => 'term_id',
				'delete_callback' => function( $term_id ) {
					return wp_delete_term( $term_id, 'category' );
				},
				'taxonomy'       => 'category',
			),
			'tags' => array(
				'entity_type'    => 'tag',
				'meta_table'     => 'termmeta',
				'meta_id_field'  => 'term_id',
				'delete_callback' => function( $term_id ) {
					return wp_delete_term( $term_id, 'post_tag' );
				},
				'taxonomy'       => 'post_tag',
			),
			'advertisement' => array(
				'entity_type'    => 'article_advertisement',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'advertisement',
				'sql_purge'      => true,
				'purge_chunk_size' => 2000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'advertisement' );
				},
			),
			'opinion' => array(
				'entity_type'    => 'article_opinion',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'opinion',
				'sql_purge'      => true,
				'purge_chunk_size' => 2000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'opinion' );
				},
			),
			'announcement' => array(
				'entity_type'    => 'article_announcement',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'announcement',
				'sql_purge'      => true,
				'purge_chunk_size' => 2000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'announcement' );
				},
			),
			'advertorial' => array(
				'entity_type'    => 'article_advertorial',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'advertorial',
				'sql_purge'      => true,
				'purge_chunk_size' => 2000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'advertorial' );
				},
			),
			'fact-of-the-day' => array(
				'entity_type'    => 'article_fact-of-the-day',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'fact-of-the-day',
				'sql_purge'      => true,
				'purge_chunk_size' => 2000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'fact-of-the-day' );
				},
			),
			'post' => array(
				'entity_type'    => 'article_post',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'post',
				'sql_purge'      => true,
				'purge_chunk_size' => 50000,
				'reset_state_callback' => function() {
					SPIP_Articles_Migrator::reset_post_type_runtime_state_for_post_type( 'post' );
				},
			),
			'bylines' => array(
				'entity_type'   => 'byline',
				'custom_purge'  => array( 'Igihe_Core_V3\Modules\SPIP_Articles_Migrator', 'purge_migrated_bylines' ),
			),
			'media' => array(
				'entity_type'    => 'media',
				'meta_table'     => 'postmeta',
				'meta_id_field'  => 'post_id',
				'delete_callback' => function( $post_id ) {
					return wp_delete_post( $post_id, true );
				},
				'post_type'      => 'attachment',
				'sql_purge'      => true,
				'purge_chunk_size' => 10000,
				'reset_state_callback' => array( 'Igihe_Core_V3\Modules\SPIP_Media_Migrator', 'reset_runtime_state' ),
			),
			'comments' => array(
				'entity_type'  => 'comment',
				'custom_purge' => array( 'Igihe_Core_V3\Modules\SPIP_Other_Migrator', 'purge_comments' ),
			),
		);

		if ( ! isset( $configs[ $entity ] ) ) {
			wp_send_json_error( array( 'message' => "Unknown entity type: {$entity}" ), 400 );
		}

		$config = $configs[ $entity ];
		if ( isset( $config['custom_purge'] ) && is_callable( $config['custom_purge'] ) ) {
			$result = call_user_func( $config['custom_purge'] );
		} else {
			$result = SPIP_Migration_Engine::purge_migrated( $config['entity_type'], $config );
		}

		// Log the purge operation
		if ( $result['success'] ) {
			if ( isset( $config['reset_state_callback'] ) && is_callable( $config['reset_state_callback'] ) ) {
				call_user_func( $config['reset_state_callback'] );
			}

			SPIP_Migration_Logger::log_activity(
				$entity,
				'purge_completed',
				sprintf( 'Purged %d of %d migrated %s', $result['deleted'], $result['total'], $entity ),
				array(
					'deleted' => $result['deleted'],
					'total'   => $result['total'],
					'errors'  => count( $result['errors'] ),
				)
			);

			if ( ! empty( $result['errors'] ) ) {
				SPIP_Migration_Logger::log_error(
					$entity,
					'purge_partial_failure',
					sprintf( 'Purge completed with %d errors', count( $result['errors'] ) ),
					array( 'errors' => $result['errors'] )
				);
			}

			wp_send_json_success( $result );
		} else {
			SPIP_Migration_Logger::log_error(
				$entity,
				'purge_failed',
				$result['message'],
				$result
			);
			wp_send_json_error( $result, 400 );
		}
	}

	/**
	 * AJAX handler to get migration logs
	 */
	public static function ajax_get_logs() {
		self::assert_admin_ajax();

		$activity_logs = SPIP_Migration_Logger::get_activity_log( 50 );
		$error_logs    = SPIP_Migration_Logger::get_error_log( 50 );

		// Format logs
		$activity_formatted = array_map( array( 'Igihe_Core_V3\Modules\SPIP_Migration_Logger', 'format_entry' ), $activity_logs );
		$error_formatted    = array_map( array( 'Igihe_Core_V3\Modules\SPIP_Migration_Logger', 'format_entry' ), $error_logs );

		wp_send_json_success(
			array(
				'activity' => $activity_formatted,
				'errors'   => $error_formatted,
			)
		);
	}

	/**
	 * AJAX handler to clear migration logs
	 */
	public static function ajax_clear_logs() {
		self::assert_admin_ajax();

		$log_type = isset( $_POST['log_type'] ) ? sanitize_text_field( wp_unslash( $_POST['log_type'] ) ) : 'all';

		switch ( $log_type ) {
			case 'activity':
				SPIP_Migration_Logger::clear_activity_log();
				break;
			case 'errors':
				SPIP_Migration_Logger::clear_error_log();
				break;
			case 'all':
			default:
				SPIP_Migration_Logger::clear_all_logs();
				break;
		}

		wp_send_json_success( array( 'message' => 'Logs cleared successfully' ) );
	}

	/**
	 * Common nonce and capability checks for admin-ajax
	 */
	private static function assert_admin_ajax() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ), 403 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}
	}

	/**
	 * Attach categories and tags to Phase 2 custom post types.
	 *
	 * @return void
	 */
	public static function register_phase2_taxonomies() {
		$post_types = array( 'advertisement', 'opinion', 'announcement', 'advertorial', 'fact-of-the-day' );

		foreach ( $post_types as $post_type ) {
			register_taxonomy_for_object_type( 'post_tag', $post_type );
		}

		// Opinion content should keep category support.
		register_taxonomy_for_object_type( 'category', 'opinion' );

		$without_categories = array( 'advertisement', 'announcement', 'advertorial', 'fact-of-the-day' );
		foreach ( $without_categories as $post_type ) {
			unregister_taxonomy_for_object_type( 'category', $post_type );
		}
	}
}
