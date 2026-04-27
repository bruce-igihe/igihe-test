<?php
/**
 * SPIP Migration Engine
 * Handles migration operations between SPIP and WordPress
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Migration_Engine
 * Orchestrates ETL operations for SPIP to WordPress migration
 */
class SPIP_Migration_Engine {

	/**
	 * Log migration message
	 *
	 * @param string $entity_type Entity type
	 * @param string $message Log message
	 * @param string $level Log level (info, warning, error)
	 */
	private static function log( $entity_type, $message, $level = 'info' ) {
		$log_message = sprintf(
			'[SPIP Migration][%s][%s] %s',
			strtoupper( $entity_type ),
			strtoupper( $level ),
			$message
		);
		error_log( $log_message );
	}

	/**
	 * Start migration for an entity type
	 *
	 * @param string $entity_type Entity type (user, post, category, etc.)
	 * @return array Result with 'success' and 'message'
	 */
	public static function start_migration( $entity_type ) {
		// Check current status
		$status = SPIP_Redis_Helper::get_status( $entity_type );

		if ( $status === 'in_progress' ) {
			return array(
				'success' => false,
				'message' => "Migration for {$entity_type} is already in progress.",
			);
		}

		// Set status to in_progress
		SPIP_Redis_Helper::set_status( $entity_type, 'in_progress' );
		SPIP_Redis_Helper::set_progress( $entity_type, 0, 1 );
		SPIP_Redis_Helper::start_timer( $entity_type, false );
		SPIP_Redis_Helper::start_timer( $entity_type, false );
		self::log( $entity_type, 'Migration started' );

		return array(
			'success' => true,
			'message' => "Migration for {$entity_type} started.",
		);
	}

	/**
	 * Complete migration for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @param bool   $success Whether migration completed successfully
	 * @return array Result
	 */
	public static function complete_migration( $entity_type, $success = true ) {
		$status = $success ? 'completed' : 'failed';
		SPIP_Redis_Helper::stop_timer( $entity_type );
		$summary = SPIP_Redis_Helper::get_summary( $entity_type );
		if ( ! $summary ) {
			$progress = SPIP_Redis_Helper::get_progress( $entity_type );
			if ( $progress ) {
				SPIP_Redis_Helper::set_summary( $entity_type, array(
					'processed' => (int) $progress['processed'],
					'total'     => (int) $progress['total'],
					'percent'   => (float) $progress['percent'],
					'status'    => $status,
				) );
			}
		}
		SPIP_Redis_Helper::set_status( $entity_type, $status );
		self::log( $entity_type, "Migration {$status}" );

		return array(
			'success' => $success,
			'status'  => $status,
		);
	}

	/**
	 * Extract data from SPIP database
	 *
	 * @param array $config Extract configuration
	 * @return array Extracted rows or error
	 */
	public static function extract( $config ) {
		return SPIP_Database::dynamic_select( $config );
	}

	/**
	 * Transform single record
	 * Override this in specific migration methods
	 *
	 * @param array  $record SPIP record
	 * @param string $entity_type Entity type
	 * @return array Transformed record ready for WordPress
	 */
	public static function transform( $record, $entity_type ) {
		// This is a placeholder - specific transformations happen in migration methods
		return $record;
	}

	/**
	 * Load data into WordPress
	 * Uses appropriate WordPress functions based on entity type
	 *
	 * @param array  $data Transformed data
	 * @param string $entity_type Entity type
	 * @return array Result with 'success', 'wp_id', or 'message'
	 */
	public static function load( $data, $entity_type ) {
		global $wpdb;

		switch ( $entity_type ) {
			case 'user':
				return self::load_user( $data );
			case 'post':
				return self::load_post( $data );
			case 'category':
				return self::load_category( $data );
			default:
				return array(
					'success' => false,
					'message' => "Unknown entity type: {$entity_type}",
				);
		}
	}

	/**
	 * Load user into WordPress
	 *
	 * @param array $data User data
	 * @return array Result
	 */
	private static function load_user( $data ) {
		// Check if user already exists by email or login
		$existing_user = null;

		if ( ! empty( $data['user_email'] ) ) {
			$existing_user = get_user_by( 'email', $data['user_email'] );
		}

		if ( ! $existing_user && ! empty( $data['user_login'] ) ) {
			$existing_user = get_user_by( 'login', $data['user_login'] );
		}

		if ( $existing_user ) {
			return array(
				'success' => true,
				'wp_id'   => $existing_user->ID,
				'updated' => false,
				'message' => 'User already exists',
			);
		}

		// Insert new user
		$user_id = wp_insert_user( $data );

		if ( is_wp_error( $user_id ) ) {
			return array(
				'success' => false,
				'message' => $user_id->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'wp_id'   => $user_id,
			'updated' => false,
		);
	}

	/**
	 * Load post into WordPress
	 *
	 * @param array $data Post data
	 * @return array Result
	 */
	private static function load_post( $data ) {
		$post_id = wp_insert_post( $data, true );

		if ( is_wp_error( $post_id ) ) {
			return array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'wp_id'   => $post_id,
		);
	}

	/**
	 * Load category into WordPress
	 *
	 * @param array $data Category data
	 * @return array Result
	 */
	private static function load_category( $data ) {
		$term = wp_insert_term( $data['name'], 'category', $data );

		if ( is_wp_error( $term ) ) {
			// Check if it's a duplicate
			if ( isset( $term->error_data['term_exists'] ) ) {
				return array(
					'success' => true,
					'wp_id'   => $term->error_data['term_exists'],
					'updated' => false,
					'message' => 'Category already exists',
				);
			}

			return array(
				'success' => false,
				'message' => $term->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'wp_id'   => $term['term_id'],
		);
	}

	/**
	 * Execute SQL-based migration
	 * For cross-database INSERT...SELECT operations
	 *
	 * @param string $sql SQL query to execute
	 * @return array Result
	 */
	public static function execute_sql_migration( $sql ) {
		return SPIP_Database::execute_sql( $sql, false );
	}

	/**
	 * Get migration statistics
	 *
	 * @param string $entity_type Entity type
	 * @return array Statistics
	 */
	public static function get_stats( $entity_type ) {
		return array(
			'status'   => SPIP_Redis_Helper::get_status( $entity_type ),
			'progress' => SPIP_Redis_Helper::get_progress( $entity_type ),
			'timer'    => SPIP_Redis_Helper::get_timer( $entity_type ),
			'summary'  => SPIP_Redis_Helper::get_summary( $entity_type ),
			'failed'   => SPIP_Redis_Helper::get_failed_records( $entity_type ),
		);
	}

	/**
	 * Dynamic purge function - works for ANY content type
	 *
	 * Purges all entities migrated from SPIP based on meta tracking.
	 * This is a REUSABLE function configured per entity type.
	 *
	 * @param string $entity_type Entity type (user, category, tag, post, etc.)
	 * @param array  $config Configuration:
	 *   - meta_table: 'usermeta'|'termmeta'|'postmeta'
	 *   - meta_id_field: 'user_id'|'term_id'|'post_id'
	 *   - delete_callback: callable that deletes the entity
	 *   - taxonomy: (optional) for terms, filter by taxonomy
	 *   - reassign_target_finder: (optional) callable to find reassignment target
	 * @return array Result with deleted count, errors
	 */
	public static function purge_migrated( $entity_type, $config ) {
		global $wpdb;

		$current_status = SPIP_Redis_Helper::get_status( $entity_type );
		if ( $current_status === 'in_progress' ) {
			return array(
				'success' => false,
				'message' => "Purge already in progress for {$entity_type}.",
			);
		}

		// Validate config
		$required = array( 'meta_table', 'meta_id_field', 'delete_callback' );
		foreach ( $required as $key ) {
			if ( empty( $config[ $key ] ) ) {
				return array(
					'success' => false,
					'message' => "Missing required config: {$key}",
				);
			}
		}

		$meta_table    = $config['meta_table'];
		$meta_id_field = $config['meta_id_field'];
		$delete_cb     = $config['delete_callback'];
		$taxonomy      = isset( $config['taxonomy'] ) ? $config['taxonomy'] : null;
		$post_type     = isset( $config['post_type'] ) ? $config['post_type'] : null;
		$sql_purge     = ! empty( $config['sql_purge'] );

		if ( $sql_purge && $meta_table === 'postmeta' && $post_type ) {
			$chunk_size = isset( $config['purge_chunk_size'] ) ? (int) $config['purge_chunk_size'] : 2000;
			return self::purge_posts_sql( $entity_type, (array) $post_type, $chunk_size );
		}

		// Build query to get IDs of migrated entities
		if ( $taxonomy ) {
			// For terms, filter by taxonomy
			$query = $wpdb->prepare(
				"SELECT DISTINCT tm.{$meta_id_field}
				FROM {$wpdb->{$meta_table}} tm
				INNER JOIN {$wpdb->term_taxonomy} tt ON tm.term_id = tt.term_id
				WHERE tm.meta_key = %s
				AND tm.meta_value = %s
				AND tt.taxonomy = %s",
				'spip_migrated',
				'1',
				$taxonomy
			);
		} else {
			if ( $post_type ) {
				$post_types = (array) $post_type;
				$post_types = array_map( 'sanitize_key', $post_types );
				$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
				$params = array_merge( array( 'spip_migrated', '1' ), $post_types );

				$query = $wpdb->prepare(
					"SELECT DISTINCT pm.{$meta_id_field}
					FROM {$wpdb->{$meta_table}} pm
					INNER JOIN {$wpdb->posts} p ON pm.{$meta_id_field} = p.ID
					WHERE pm.meta_key = %s
					AND pm.meta_value = %s
					AND p.post_type IN ({$placeholders})",
					$params
				);
			} else {
				// For users/posts, no taxonomy/post_type filter
				$query = $wpdb->prepare(
					"SELECT DISTINCT {$meta_id_field}
					FROM {$wpdb->{$meta_table}}
					WHERE meta_key = %s
					AND meta_value = %s",
					'spip_migrated',
					'1'
				);
			}
		}

		$entity_ids = $wpdb->get_col( $query );

		if ( empty( $entity_ids ) ) {
			SPIP_Redis_Helper::stop_timer( $entity_type );
			SPIP_Redis_Helper::set_status( $entity_type, 'pending' );
			SPIP_Redis_Helper::clear_progress( $entity_type );
			SPIP_Redis_Helper::clear_summary( $entity_type );
			SPIP_Redis_Helper::clear_last_processed( $entity_type );
			SPIP_Redis_Helper::clear_timer( $entity_type );
			SPIP_Redis_Helper::clear_failed_records( $entity_type );
			return array(
				'success' => true,
				'deleted' => 0,
				'errors'  => array(),
				'message' => "No migrated {$entity_type} found to purge.",
			);
		}

		// Find reassignment target if needed (for users/posts)
		$reassign_target = null;
		if ( isset( $config['reassign_target_finder'] ) && is_callable( $config['reassign_target_finder'] ) ) {
			$reassign_target = call_user_func( $config['reassign_target_finder'], $entity_ids );
			if ( ! $reassign_target ) {
				return array(
					'success' => false,
					'message' => "No reassignment target found. Cannot purge {$entity_type}.",
				);
			}
		}

		SPIP_Redis_Helper::set_status( $entity_type, 'in_progress' );

		// Delete entities
		$deleted = 0;
		$errors  = array();

		foreach ( $entity_ids as $entity_id ) {
			$entity_id = (int) $entity_id;

			// Get SPIP ID for error reporting
			$spip_id = get_metadata_raw( $meta_table, $entity_id, 'spip_id', true );

			// Call delete callback
			$args   = $reassign_target ? array( $entity_id, $reassign_target ) : array( $entity_id );
			$result = call_user_func_array( $delete_cb, $args );

			if ( $result ) {
				$deleted++;
			} else {
				$errors[] = array(
					'entity_id' => $entity_id,
					'spip_id'   => $spip_id,
				);
			}
		}

		// Clear Redis state
		SPIP_Redis_Helper::stop_timer( $entity_type );
		SPIP_Redis_Helper::set_status( $entity_type, 'pending' );
		SPIP_Redis_Helper::clear_progress( $entity_type );
		SPIP_Redis_Helper::clear_summary( $entity_type );
		SPIP_Redis_Helper::clear_last_processed( $entity_type );
		SPIP_Redis_Helper::clear_timer( $entity_type );
		SPIP_Redis_Helper::clear_failed_records( $entity_type );

		self::log( $entity_type, "Purged {$deleted} migrated entities" );

		return array(
			'success' => true,
			'deleted' => $deleted,
			'total'   => count( $entity_ids ),
			'errors'  => $errors,
			'message' => sprintf(
				'Purged %d of %d migrated %s',
				$deleted,
				count( $entity_ids ),
				$entity_type
			),
		);
	}

	/**
	 * SQL-first purge for posts to avoid WP API overhead.
	 *
	 * @param string $entity_type Entity type for Redis reset.
	 * @param array  $post_types  Post types to purge.
	 * @return array
	 */
	private static function purge_posts_sql( $entity_type, $post_types, $chunk_size = 2000 ) {
		global $wpdb;

		SPIP_Redis_Helper::set_status( $entity_type, 'in_progress' );
		SPIP_Redis_Helper::start_timer( $entity_type, false );
		SPIP_Redis_Helper::clear_progress( $entity_type );

		$post_types = array_values( array_filter( array_map( 'sanitize_key', (array) $post_types ) ) );
		if ( empty( $post_types ) ) {
			SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity_type );
			return array(
				'success' => false,
				'message' => 'No post types provided for SQL purge.',
			);
		}

		$ids_table   = $wpdb->prefix . 'spip_purge_ids';
		$terms_table = $wpdb->prefix . 'spip_purge_terms';

		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$ids_table}" );
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$terms_table}" );

		if ( $wpdb->query( "CREATE TEMPORARY TABLE {$ids_table} (post_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ) {
			SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity_type );
			return array(
				'success' => false,
				'message' => 'Failed to create purge staging table.',
			);
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$params = array_merge( array( 'spip_migrated', '1' ), $post_types );
		$insert_ids = $wpdb->prepare(
			"INSERT INTO {$ids_table} (post_id)
			SELECT DISTINCT pm.post_id
			FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = %s
			AND pm.meta_value = %s
			AND p.post_type IN ({$placeholders})",
			$params
		);

		if ( $wpdb->query( $insert_ids ) === false ) {
			SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity_type );
			return array(
				'success' => false,
				'message' => 'Failed to collect posts for purge.',
			);
		}

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ids_table}" );
		if ( $total === 0 ) {
			SPIP_Redis_Helper::stop_timer( $entity_type );
			SPIP_Redis_Helper::set_status( $entity_type, 'pending' );
			SPIP_Redis_Helper::clear_progress( $entity_type );
			SPIP_Redis_Helper::clear_summary( $entity_type );
			SPIP_Redis_Helper::clear_last_processed( $entity_type );
			SPIP_Redis_Helper::clear_timer( $entity_type );
			SPIP_Redis_Helper::clear_failed_records( $entity_type );
			return array(
				'success' => true,
				'deleted' => 0,
				'total'   => 0,
				'errors'  => array(),
				'message' => "No migrated {$entity_type} found to purge.",
			);
		}

		SPIP_Redis_Helper::set_progress( $entity_type, 0, $total, 'Purging' );

		if ( $wpdb->query( "CREATE TEMPORARY TABLE {$terms_table} (term_taxonomy_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ) {
			SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity_type );
			return array(
				'success' => false,
				'message' => 'Failed to create term tracking table.',
			);
		}

		if ( $wpdb->query( "
			INSERT IGNORE INTO {$terms_table} (term_taxonomy_id)
			SELECT DISTINCT tr.term_taxonomy_id
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$ids_table} s ON s.post_id = tr.object_id
		" ) === false ) {
			SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity_type );
			return array(
				'success' => false,
				'message' => 'Failed to track term relationships for purge.',
			);
		}

		$chunk_size = (int) $chunk_size;
		$deleted = 0;

		if ( $chunk_size <= 0 ) {
			if ( $wpdb->query( "
				DELETE tr FROM {$wpdb->term_relationships} tr
				INNER JOIN {$ids_table} s ON s.post_id = tr.object_id
			" ) === false ) {
				SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
				SPIP_Redis_Helper::stop_timer( $entity_type );
				return array(
					'success' => false,
					'message' => 'Failed to delete term relationships.',
				);
			}

			if ( $wpdb->query( "
				DELETE pm FROM {$wpdb->postmeta} pm
				INNER JOIN {$ids_table} s ON s.post_id = pm.post_id
			" ) === false ) {
				SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
				SPIP_Redis_Helper::stop_timer( $entity_type );
				return array(
					'success' => false,
					'message' => 'Failed to delete post meta.',
				);
			}

			if ( $wpdb->query( "
				DELETE p FROM {$wpdb->posts} p
				INNER JOIN {$ids_table} s ON s.post_id = p.ID
			" ) === false ) {
				SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
				SPIP_Redis_Helper::stop_timer( $entity_type );
				return array(
					'success' => false,
					'message' => 'Failed to delete posts.',
				);
			}

			$deleted = $total;
			SPIP_Redis_Helper::set_progress( $entity_type, $deleted, $total, 'Purging' );
		} else {
			$chunk_size = max( 1, $chunk_size );
			while ( true ) {
				$chunk_ids = $wpdb->get_col(
					$wpdb->prepare( "SELECT post_id FROM {$ids_table} LIMIT %d", $chunk_size )
				);
				if ( empty( $chunk_ids ) ) {
					break;
				}

				$id_list = implode( ',', array_map( 'intval', $chunk_ids ) );

				if ( $wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$id_list})" ) === false ) {
					SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
					SPIP_Redis_Helper::stop_timer( $entity_type );
					return array(
						'success' => false,
						'message' => 'Failed to delete term relationships.',
					);
				}

				if ( $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$id_list})" ) === false ) {
					SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
					SPIP_Redis_Helper::stop_timer( $entity_type );
					return array(
						'success' => false,
						'message' => 'Failed to delete post meta.',
					);
				}

				if ( $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$id_list})" ) === false ) {
					SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
					SPIP_Redis_Helper::stop_timer( $entity_type );
					return array(
						'success' => false,
						'message' => 'Failed to delete posts.',
					);
				}

				if ( $wpdb->query( "DELETE FROM {$ids_table} WHERE post_id IN ({$id_list})" ) === false ) {
					SPIP_Redis_Helper::set_status( $entity_type, 'failed' );
					SPIP_Redis_Helper::stop_timer( $entity_type );
					return array(
						'success' => false,
						'message' => 'Failed to update purge staging table.',
					);
				}

				$deleted += count( $chunk_ids );
				SPIP_Redis_Helper::set_progress( $entity_type, $deleted, $total, 'Purging' );
			}
		}

		$wpdb->query( "
			UPDATE {$wpdb->term_taxonomy} tt
			INNER JOIN {$terms_table} t ON t.term_taxonomy_id = tt.term_taxonomy_id
			SET tt.count = (
				SELECT COUNT(*) FROM {$wpdb->term_relationships} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
			)
		" );

		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'last_changed', microtime(), 'posts' );
			wp_cache_set( 'last_changed', microtime(), 'terms' );
		}

		SPIP_Redis_Helper::stop_timer( $entity_type );
		SPIP_Redis_Helper::set_status( $entity_type, 'pending' );
		SPIP_Redis_Helper::clear_progress( $entity_type );
		SPIP_Redis_Helper::clear_failed_records( $entity_type );

		self::log( $entity_type, "Purged {$deleted} migrated entities (SQL)" );

		return array(
			'success' => true,
			'deleted' => $deleted,
			'total'   => $total,
			'errors'  => array(),
			'message' => sprintf(
				'Purged %d of %d migrated %s',
				$deleted,
				$total,
				$entity_type
			),
		);
	}
}
