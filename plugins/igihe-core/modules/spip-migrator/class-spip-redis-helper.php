<?php
/**
 * SPIP Redis Helper
 * Handles Redis operations for migration ID mapping and state tracking
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Redis_Helper
 * Manages Redis operations for migration tracking and ID mapping
 */
class SPIP_Redis_Helper {

	/**
	 * Redis connection
	 *
	 * @var \Redis|null
	 */
	private static $redis = null;

	/**
	 * Key prefix for migration operations
	 */
	const KEY_PREFIX = 'spip_migration:';

	/**
	 * DB fallback table names (suffixes)
	 */
	const STATE_TABLE  = 'spip_migration_state';
	const ID_MAP_TABLE = 'spip_migration_id_map';
	const FAILED_TABLE = 'spip_migration_failed';

	/**
	 * Track whether DB fallback tables are ready.
	 *
	 * @var bool
	 */
	private static $db_ready = false;

	/**
	 * Get Redis connection
	 *
	 * @return \Redis|false Redis instance or false on failure
	 */
	private static function get_connection() {
		if ( self::$redis !== null ) {
			return self::$redis;
		}

		if ( ! class_exists( 'Redis' ) ) {
			error_log( 'SPIP Migration: Redis extension not available' );
			return false;
		}

		// Use wp-config.php constants if available, otherwise use defaults
		$redis_host = defined( 'WP_REDIS_HOST' ) ? WP_REDIS_HOST : '127.0.0.1';
		$redis_port = defined( 'WP_REDIS_PORT' ) ? WP_REDIS_PORT : 6379;

		try {
			self::$redis = new \Redis();
			self::$redis->connect( $redis_host, $redis_port );
			return self::$redis;
		} catch ( \Exception $e ) {
			error_log( 'SPIP Migration: Redis connection failed - ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Ensure DB fallback tables exist.
	 *
	 * @return bool
	 */
	private static function ensure_db_tables() {
		if ( self::$db_ready ) {
			return true;
		}

		global $wpdb;

		$charset = $wpdb->get_charset_collate();
		$state_table  = $wpdb->prefix . self::STATE_TABLE;
		$id_map_table = $wpdb->prefix . self::ID_MAP_TABLE;
		$failed_table = $wpdb->prefix . self::FAILED_TABLE;

		$state_sql = "CREATE TABLE IF NOT EXISTS {$state_table} (
			entity_type VARCHAR(64) NOT NULL,
			data_key VARCHAR(64) NOT NULL,
			data_value LONGTEXT NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (entity_type, data_key)
		) {$charset}";

		$id_map_sql = "CREATE TABLE IF NOT EXISTS {$id_map_table} (
			entity_type VARCHAR(64) NOT NULL,
			spip_id BIGINT UNSIGNED NOT NULL,
			wp_id BIGINT UNSIGNED NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (entity_type, spip_id),
			KEY wp_id (wp_id)
		) {$charset}";

		$failed_sql = "CREATE TABLE IF NOT EXISTS {$failed_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_type VARCHAR(64) NOT NULL,
			spip_id BIGINT UNSIGNED NOT NULL,
			error LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY entity_type (entity_type)
		) {$charset}";

		if ( $wpdb->query( $state_sql ) === false ) {
			return false;
		}
		if ( $wpdb->query( $id_map_sql ) === false ) {
			return false;
		}
		if ( $wpdb->query( $failed_sql ) === false ) {
			return false;
		}

		self::$db_ready = true;
		return true;
	}

	/**
	 * DB fallback: set state value for an entity.
	 *
	 * @param string $entity_type
	 * @param string $key
	 * @param string $value
	 * @return bool
	 */
	private static function db_set_state( $entity_type, $key, $value ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;
		$now = current_time( 'mysql' );

		$sql = "
			INSERT INTO {$table} (entity_type, data_key, data_value, updated_at)
			VALUES (%s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE data_value = VALUES(data_value), updated_at = VALUES(updated_at)
		";

		return $wpdb->query( $wpdb->prepare( $sql, $entity_type, $key, $value, $now ) ) !== false;
	}

	/**
	 * DB fallback: get state value for an entity.
	 *
	 * @param string $entity_type
	 * @param string $key
	 * @return string|false
	 */
	private static function db_get_state( $entity_type, $key ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;

		$value = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT data_value FROM {$table} WHERE entity_type = %s AND data_key = %s",
				$entity_type,
				$key
			)
		);

		return $value !== null ? $value : false;
	}

	/**
	 * DB fallback: delete state value for an entity.
	 *
	 * @param string $entity_type
	 * @param string $key
	 * @return bool
	 */
	private static function db_delete_state( $entity_type, $key ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;

		return $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE entity_type = %s AND data_key = %s",
				$entity_type,
				$key
			)
		) !== false;
	}

	/**
	 * DB fallback: map SPIP ID to WP ID.
	 *
	 * @param string $entity_type
	 * @param int    $spip_id
	 * @param int    $wp_id
	 * @return bool
	 */
	private static function db_map_id( $entity_type, $spip_id, $wp_id ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::ID_MAP_TABLE;
		$now = current_time( 'mysql' );

		$sql = "
			INSERT INTO {$table} (entity_type, spip_id, wp_id, updated_at)
			VALUES (%s, %d, %d, %s)
			ON DUPLICATE KEY UPDATE wp_id = VALUES(wp_id), updated_at = VALUES(updated_at)
		";

		return $wpdb->query( $wpdb->prepare( $sql, $entity_type, $spip_id, $wp_id, $now ) ) !== false;
	}

	/**
	 * DB fallback: get WP ID from SPIP ID.
	 *
	 * @param string $entity_type
	 * @param int    $spip_id
	 * @return int|false
	 */
	private static function db_get_mapped_id( $entity_type, $spip_id ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::ID_MAP_TABLE;

		$wp_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT wp_id FROM {$table} WHERE entity_type = %s AND spip_id = %d",
				$entity_type,
				$spip_id
			)
		);

		return $wp_id !== null ? (int) $wp_id : false;
	}

	/**
	 * DB fallback: bulk map IDs.
	 *
	 * @param string $entity_type
	 * @param array  $mappings
	 * @return bool
	 */
	private static function db_map_ids_bulk( $entity_type, $mappings ) {
		if ( empty( $mappings ) ) {
			return true;
		}
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::ID_MAP_TABLE;
		$now = current_time( 'mysql' );
		$values = array();
		$placeholders = array();

		foreach ( $mappings as $spip_id => $wp_id ) {
			$values[] = $entity_type;
			$values[] = (int) $spip_id;
			$values[] = (int) $wp_id;
			$values[] = $now;
			$placeholders[] = "(%s,%d,%d,%s)";
		}

		$sql = "INSERT INTO {$table} (entity_type, spip_id, wp_id, updated_at) VALUES " . implode( ',', $placeholders ) . "
			ON DUPLICATE KEY UPDATE wp_id = VALUES(wp_id), updated_at = VALUES(updated_at)";

		return $wpdb->query( $wpdb->prepare( $sql, $values ) ) !== false;
	}

	/**
	 * DB fallback: record failed migration.
	 *
	 * @param string $entity_type
	 * @param int    $spip_id
	 * @param string $error
	 * @return bool
	 */
	private static function db_add_failed_record( $entity_type, $spip_id, $error ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::FAILED_TABLE;
		$now = current_time( 'mysql' );

		return $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (entity_type, spip_id, error, created_at) VALUES (%s, %d, %s, %s)",
				$entity_type,
				$spip_id,
				$error,
				$now
			)
		) !== false;
	}

	/**
	 * DB fallback: get failed records.
	 *
	 * @param string $entity_type
	 * @return array
	 */
	private static function db_get_failed_records( $entity_type ) {
		if ( ! self::ensure_db_tables() ) {
			return array();
		}

		global $wpdb;
		$table = $wpdb->prefix . self::FAILED_TABLE;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT spip_id, error, created_at FROM {$table} WHERE entity_type = %s ORDER BY id ASC",
				$entity_type
			),
			ARRAY_A
		);

		$failed = array();
		foreach ( $rows as $row ) {
			$failed[] = array(
				'spip_id' => isset( $row['spip_id'] ) ? (int) $row['spip_id'] : 0,
				'error'   => isset( $row['error'] ) ? $row['error'] : '',
				'time'    => isset( $row['created_at'] ) ? $row['created_at'] : '',
			);
		}

		return $failed;
	}

	/**
	 * DB fallback: clear failed records.
	 *
	 * @param string $entity_type
	 * @return bool
	 */
	private static function db_clear_failed_records( $entity_type ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::FAILED_TABLE;

		return $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE entity_type = %s",
				$entity_type
			)
		) !== false;
	}

	/**
	 * DB fallback: clear all entity state.
	 *
	 * @param string $entity_type
	 * @return bool
	 */
	private static function db_clear_entity_data( $entity_type ) {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$state_table  = $wpdb->prefix . self::STATE_TABLE;
		$id_map_table = $wpdb->prefix . self::ID_MAP_TABLE;
		$failed_table = $wpdb->prefix . self::FAILED_TABLE;

		$ok = $wpdb->query( $wpdb->prepare( "DELETE FROM {$state_table} WHERE entity_type = %s", $entity_type ) ) !== false;
		$ok = $ok && ( $wpdb->query( $wpdb->prepare( "DELETE FROM {$id_map_table} WHERE entity_type = %s", $entity_type ) ) !== false );
		$ok = $ok && ( $wpdb->query( $wpdb->prepare( "DELETE FROM {$failed_table} WHERE entity_type = %s", $entity_type ) ) !== false );

		return $ok;
	}

	/**
	 * DB fallback: clear all state.
	 *
	 * @return bool
	 */
	private static function db_clear_all_data() {
		if ( ! self::ensure_db_tables() ) {
			return false;
		}

		global $wpdb;
		$state_table  = $wpdb->prefix . self::STATE_TABLE;
		$id_map_table = $wpdb->prefix . self::ID_MAP_TABLE;
		$failed_table = $wpdb->prefix . self::FAILED_TABLE;

		$ok = $wpdb->query( "TRUNCATE TABLE {$state_table}" ) !== false;
		$ok = $ok && ( $wpdb->query( "TRUNCATE TABLE {$id_map_table}" ) !== false );
		$ok = $ok && ( $wpdb->query( "TRUNCATE TABLE {$failed_table}" ) !== false );

		return $ok;
	}

	/**
	 * Store ID mapping (SPIP ID -> WordPress ID)
	 *
	 * @param string $entity_type Entity type (e.g., 'user', 'post', 'category')
	 * @param int    $spip_id SPIP entity ID
	 * @param int    $wp_id WordPress entity ID
	 * @param int    $ttl Time to live in seconds (default: 7 days)
	 * @return bool Success status
	 */
	public static function map_id( $entity_type, $spip_id, $wp_id, $ttl = 604800 ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_map_id( $entity_type, (int) $spip_id, (int) $wp_id );
		}

		$key = self::KEY_PREFIX . "id_map:{$entity_type}:{$spip_id}";
		return $redis->setex( $key, $ttl, $wp_id );
	}

	/**
	 * Get mapped WordPress ID from SPIP ID
	 *
	 * @param string $entity_type Entity type
	 * @param int    $spip_id SPIP entity ID
	 * @return int|false WordPress ID or false if not found
	 */
	public static function get_mapped_id( $entity_type, $spip_id ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_get_mapped_id( $entity_type, (int) $spip_id );
		}

		$key   = self::KEY_PREFIX . "id_map:{$entity_type}:{$spip_id}";
		$wp_id = $redis->get( $key );
		return $wp_id !== false ? (int) $wp_id : false;
	}

	/**
	 * Store multiple ID mappings at once
	 *
	 * @param string $entity_type Entity type
	 * @param array  $mappings Array of ['spip_id' => wp_id]
	 * @param int    $ttl Time to live in seconds
	 * @return bool Success status
	 */
	public static function map_ids_bulk( $entity_type, $mappings, $ttl = 604800 ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_map_ids_bulk( $entity_type, (array) $mappings );
		}

		$redis->multi();
		foreach ( $mappings as $spip_id => $wp_id ) {
			$key = self::KEY_PREFIX . "id_map:{$entity_type}:{$spip_id}";
			$redis->setex( $key, $ttl, $wp_id );
		}
		$results = $redis->exec();
		return ! in_array( false, $results, true );
	}

	/**
	 * Set migration status
	 *
	 * @param string $entity_type Entity type
	 * @param string $status Status (pending, in_progress, completed, failed)
	 * @return bool Success status
	 */
	public static function set_status( $entity_type, $status ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_set_state( $entity_type, 'status', (string) $status );
		}

		$key = self::KEY_PREFIX . "status:{$entity_type}";
		return $redis->set( $key, $status );
	}

	/**
	 * Get migration status
	 *
	 * @param string $entity_type Entity type
	 * @return string|false Status or false if not found
	 */
	public static function get_status( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'status' );
			return $value !== false ? $value : false;
		}

		$key = self::KEY_PREFIX . "status:{$entity_type}";
		return $redis->get( $key );
	}

	/**
	 * Set migration progress
	 *
	 * @param string $entity_type Entity type
	 * @param int    $processed Number of records processed
	 * @param int    $total Total records to process
	 * @return bool Success status
	 */
	public static function set_progress( $entity_type, $processed, $total, $stage = null ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_set_state( $entity_type, 'progress', wp_json_encode( array(
				'processed' => $processed,
				'total'     => $total,
				'percent'   => $total > 0 ? round( ( $processed / $total ) * 100, 2 ) : 0,
				'updated'   => current_time( 'mysql' ),
				'stage'     => $stage,
			) ) );
		}

		$data = array(
			'processed' => $processed,
			'total'     => $total,
			'percent'   => $total > 0 ? round( ( $processed / $total ) * 100, 2 ) : 0,
			'updated'   => current_time( 'mysql' ),
		);

		if ( $stage ) {
			$data['stage'] = $stage;
		}

		$key   = self::KEY_PREFIX . "progress:{$entity_type}";
		$value = json_encode( $data );
		return $redis->set( $key, $value );
	}

	/**
	 * Get migration progress
	 *
	 * @param string $entity_type Entity type
	 * @return array|false Progress data or false
	 */
	public static function get_progress( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'progress' );
			return $value ? json_decode( $value, true ) : false;
		}

		$key   = self::KEY_PREFIX . "progress:{$entity_type}";
		$value = $redis->get( $key );
		return $value ? json_decode( $value, true ) : false;
	}

	/**
	 * Store last migration summary for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @param array  $summary Summary data
	 * @return bool Success status
	 */
	public static function set_summary( $entity_type, $summary ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_set_state( $entity_type, 'summary', wp_json_encode( $summary ) );
		}

		$key = self::KEY_PREFIX . "summary:{$entity_type}";
		return $redis->set( $key, json_encode( $summary ) );
	}

	/**
	 * Get last migration summary for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @return array|false Summary data or false
	 */
	public static function get_summary( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'summary' );
			return $value ? json_decode( $value, true ) : false;
		}

		$key = self::KEY_PREFIX . "summary:{$entity_type}";
		$value = $redis->get( $key );
		return $value ? json_decode( $value, true ) : false;
	}

	/**
	 * Store an arbitrary migration runtime value for an entity.
	 *
	 * @param string $entity_type Entity type.
	 * @param string $state_key Runtime key.
	 * @param mixed  $value Value to store.
	 * @return bool Success status.
	 */
	public static function set_runtime_state( $entity_type, $state_key, $value ) {
		$state_key = sanitize_key( $state_key );
		if ( $state_key === '' ) {
			return false;
		}

		$encoded = ( is_scalar( $value ) || $value === null ) ? (string) $value : wp_json_encode( $value );
		$redis   = self::get_connection();

		if ( ! $redis ) {
			return self::db_set_state( $entity_type, 'runtime_' . $state_key, $encoded );
		}

		$key = self::KEY_PREFIX . "runtime:{$entity_type}:{$state_key}";
		return $redis->set( $key, $encoded );
	}

	/**
	 * Read an arbitrary migration runtime value for an entity.
	 *
	 * @param string $entity_type Entity type.
	 * @param string $state_key Runtime key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_runtime_state( $entity_type, $state_key, $default = false ) {
		$state_key = sanitize_key( $state_key );
		if ( $state_key === '' ) {
			return $default;
		}

		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'runtime_' . $state_key );
		} else {
			$key   = self::KEY_PREFIX . "runtime:{$entity_type}:{$state_key}";
			$value = $redis->get( $key );
		}

		if ( $value === false || $value === null ) {
			return $default;
		}

		$decoded = json_decode( $value, true );
		if ( json_last_error() === JSON_ERROR_NONE && ! is_null( $decoded ) ) {
			return $decoded;
		}

		return $value;
	}

	/**
	 * Clear an arbitrary migration runtime value for an entity.
	 *
	 * @param string $entity_type Entity type.
	 * @param string $state_key Runtime key.
	 * @return bool Success status.
	 */
	public static function clear_runtime_state( $entity_type, $state_key ) {
		$state_key = sanitize_key( $state_key );
		if ( $state_key === '' ) {
			return false;
		}

		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_delete_state( $entity_type, 'runtime_' . $state_key );
		}

		$key = self::KEY_PREFIX . "runtime:{$entity_type}:{$state_key}";
		return $redis->del( $key ) > 0;
	}

	/**
	 * Start or resume an elapsed timer for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @param bool   $resume Whether to resume existing elapsed time
	 * @return bool Success status
	 */
	public static function start_timer( $entity_type, $resume = false ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$data = array(
				'started_at' => time(),
				'elapsed'    => 0,
				'ended_at'   => 0,
			);
			if ( $resume ) {
				$existing = self::db_get_state( $entity_type, 'timer' );
				if ( $existing ) {
					$decoded = json_decode( $existing, true );
					if ( is_array( $decoded ) && isset( $decoded['elapsed'] ) ) {
						$data['elapsed'] = (int) $decoded['elapsed'];
					}
				}
			}
			return self::db_set_state( $entity_type, 'timer', wp_json_encode( $data ) );
		}

		$key = self::get_timer_key( $entity_type );
		$data = array(
			'started_at' => time(),
			'elapsed'    => 0,
			'ended_at'   => 0,
		);

		if ( $resume ) {
			$existing = $redis->get( $key );
			if ( $existing ) {
				$decoded = json_decode( $existing, true );
				if ( is_array( $decoded ) && isset( $decoded['elapsed'] ) ) {
					$data['elapsed'] = (int) $decoded['elapsed'];
				}
			}
		}

		return $redis->set( $key, json_encode( $data ) );
	}

	/**
	 * Pause an elapsed timer for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function pause_timer( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$data = self::get_timer( $entity_type );
			if ( ! $data || empty( $data['started_at'] ) ) {
				return false;
			}
			$elapsed = (int) $data['elapsed'] + ( time() - (int) $data['started_at'] );
			$data['elapsed'] = $elapsed;
			$data['started_at'] = 0;
			$data['ended_at'] = 0;
			return self::db_set_state( $entity_type, 'timer', wp_json_encode( $data ) );
		}

		$key = self::get_timer_key( $entity_type );
		$data = self::get_timer( $entity_type );
		if ( ! $data || empty( $data['started_at'] ) ) {
			return false;
		}

		$elapsed = (int) $data['elapsed'] + ( time() - (int) $data['started_at'] );
		$data['elapsed'] = $elapsed;
		$data['started_at'] = 0;
		$data['ended_at'] = 0;

		return $redis->set( $key, json_encode( $data ) );
	}

	/**
	 * Stop an elapsed timer and store the total elapsed seconds.
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function stop_timer( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$data = self::get_timer( $entity_type );
			if ( ! $data ) {
				$data = array(
					'started_at' => 0,
					'elapsed'    => 0,
					'ended_at'   => 0,
				);
			}
			$elapsed = (int) $data['elapsed'];
			if ( ! empty( $data['started_at'] ) ) {
				$elapsed += time() - (int) $data['started_at'];
			}
			$data['started_at'] = 0;
			$data['elapsed'] = $elapsed;
			$data['ended_at'] = time();
			return self::db_set_state( $entity_type, 'timer', wp_json_encode( $data ) );
		}

		$key = self::get_timer_key( $entity_type );
		$data = self::get_timer( $entity_type );
		if ( ! $data ) {
			$data = array(
				'started_at' => 0,
				'elapsed'    => 0,
				'ended_at'   => 0,
			);
		}

		$elapsed = (int) $data['elapsed'];
		if ( ! empty( $data['started_at'] ) ) {
			$elapsed += time() - (int) $data['started_at'];
		}

		$data['started_at'] = 0;
		$data['elapsed'] = $elapsed;
		$data['ended_at'] = time();

		return $redis->set( $key, json_encode( $data ) );
	}

	/**
	 * Get timer data for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @return array|false Timer data or false
	 */
	public static function get_timer( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'timer' );
			return $value ? json_decode( $value, true ) : false;
		}

		$key = self::get_timer_key( $entity_type );
		$value = $redis->get( $key );
		return $value ? json_decode( $value, true ) : false;
	}

	/**
	 * Clear timer data for an entity.
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_timer( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_delete_state( $entity_type, 'timer' );
		}

		$key = self::get_timer_key( $entity_type );
		return (bool) $redis->del( $key );
	}

	/**
	 * Get Redis key for timer data.
	 *
	 * @param string $entity_type Entity type
	 * @return string
	 */
	private static function get_timer_key( $entity_type ) {
		return self::KEY_PREFIX . "timer:{$entity_type}";
	}

	/**
	 * Store last processed ID (for resumability)
	 *
	 * @param string $entity_type Entity type
	 * @param int    $last_id Last processed SPIP ID
	 * @return bool Success status
	 */
	public static function set_last_processed( $entity_type, $last_id ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_set_state( $entity_type, 'last_processed', (string) (int) $last_id );
		}

		$key = self::KEY_PREFIX . "last_processed:{$entity_type}";
		return $redis->set( $key, $last_id );
	}

	/**
	 * Get last processed ID
	 *
	 * @param string $entity_type Entity type
	 * @return int|false Last processed ID or false
	 */
	public static function get_last_processed( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			$value = self::db_get_state( $entity_type, 'last_processed' );
			return $value !== false ? (int) $value : false;
		}

		$key     = self::KEY_PREFIX . "last_processed:{$entity_type}";
		$last_id = $redis->get( $key );
		return $last_id !== false ? (int) $last_id : false;
	}

	/**
	 * Add failed record for review
	 *
	 * @param string $entity_type Entity type
	 * @param int    $spip_id SPIP ID that failed
	 * @param string $error Error message
	 * @param bool   $log Whether to log to migration logs
	 * @return bool Success status
	 */
	public static function add_failed_record( $entity_type, $spip_id, $error, $log = true ) {
		if ( $log && class_exists( 'Igihe_Core_V3\Modules\SPIP_Migration_Logger' ) ) {
			SPIP_Migration_Logger::log_error(
				$entity_type,
				'failed_record',
				(string) $error,
				array( 'spip_id' => $spip_id )
			);
		}

		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_add_failed_record( $entity_type, (int) $spip_id, (string) $error );
		}

		$key   = self::KEY_PREFIX . "failed:{$entity_type}";
		$value = json_encode( array(
			'spip_id' => $spip_id,
			'error'   => $error,
			'time'    => current_time( 'mysql' ),
		) );
		return $redis->rPush( $key, $value );
	}

	/**
	 * Get all failed records
	 *
	 * @param string $entity_type Entity type
	 * @return array Failed records
	 */
	public static function get_failed_records( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_get_failed_records( $entity_type );
		}

		$key    = self::KEY_PREFIX . "failed:{$entity_type}";
		$values = $redis->lRange( $key, 0, -1 );

		return array_map( function( $value ) {
			return json_decode( $value, true );
		}, $values );
	}

	/**
	 * Clear all migration data for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_entity_data( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_clear_entity_data( $entity_type );
		}

		$pattern = self::KEY_PREFIX . "*:{$entity_type}*";
		$keys    = $redis->keys( $pattern );

		if ( empty( $keys ) ) {
			return true;
		}

		return $redis->del( $keys ) > 0;
	}

	/**
	 * Clear all migration data
	 *
	 * @return bool Success status
	 */
	public static function clear_all_data() {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_clear_all_data();
		}

		$pattern = self::KEY_PREFIX . '*';
		$keys    = $redis->keys( $pattern );

		if ( empty( $keys ) ) {
			return true;
		}

		return $redis->del( $keys ) > 0;
	}

	/**
	 * Clear progress data for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_progress( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_delete_state( $entity_type, 'progress' );
		}

		$key = self::KEY_PREFIX . "progress:{$entity_type}";
		return $redis->del( $key ) > 0;
	}

	/**
	 * Clear summary data for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_summary( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_delete_state( $entity_type, 'summary' );
		}

		$key = self::KEY_PREFIX . "summary:{$entity_type}";
		return $redis->del( $key ) > 0;
	}

	/**
	 * Clear last processed ID for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_last_processed( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_delete_state( $entity_type, 'last_processed' );
		}

		$key = self::KEY_PREFIX . "last_processed:{$entity_type}";
		return $redis->del( $key ) > 0;
	}

	/**
	 * Clear failed records for an entity type
	 *
	 * @param string $entity_type Entity type
	 * @return bool Success status
	 */
	public static function clear_failed_records( $entity_type ) {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return self::db_clear_failed_records( $entity_type );
		}

		$key = self::KEY_PREFIX . "failed:{$entity_type}";
		return $redis->del( $key ) > 0;
	}

	/**
	 * Test Redis connection
	 *
	 * @return array Result with 'success' and 'message'
	 */
	public static function test_connection() {
		$redis = self::get_connection();
		if ( ! $redis ) {
			return array(
				'success' => false,
				'message' => 'Failed to connect to Redis',
			);
		}

		try {
			$redis->ping();
			return array(
				'success' => true,
				'message' => 'Redis connection successful',
			);
		} catch ( \Exception $e ) {
			return array(
				'success' => false,
				'message' => 'Redis ping failed: ' . $e->getMessage(),
			);
		}
	}
}
