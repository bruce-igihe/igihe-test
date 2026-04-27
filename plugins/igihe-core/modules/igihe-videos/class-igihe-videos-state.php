<?php
/**
 * IGIHE Videos state helper (Redis with DB fallback)
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_State {

	const KEY_PREFIX = 'igihe_videos:';
	const STATE_TABLE = 'igihe_videos_state';

	/**
	 * @var \Redis|null
	 */
	private static $redis = null;

	/**
	 * @var bool
	 */
	private static $db_ready = false;

	private static function get_connection() {
		if ( self::$redis !== null ) {
			return self::$redis;
		}

		if ( ! class_exists( 'Redis' ) ) {
			return false;
		}

		$redis_host = defined( 'WP_REDIS_HOST' ) ? WP_REDIS_HOST : '127.0.0.1';
		$redis_port = defined( 'WP_REDIS_PORT' ) ? WP_REDIS_PORT : 6379;

		try {
			self::$redis = new \Redis();
			self::$redis->connect( $redis_host, $redis_port );
			return self::$redis;
		} catch ( \Exception $e ) {
			return false;
		}
	}

	private static function ensure_db_table() {
		if ( self::$db_ready ) {
			return true;
		}

		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$table = $wpdb->prefix . self::STATE_TABLE;

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			state_key VARCHAR(128) NOT NULL,
			state_value LONGTEXT NOT NULL,
			expires_at DATETIME NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (state_key)
		) {$charset}";

		if ( $wpdb->query( $sql ) === false ) {
			return false;
		}

		self::$db_ready = true;
		return true;
	}

	public static function set_state( $key, $value, $ttl = 0 ) {
		$redis = self::get_connection();
		$full_key = self::KEY_PREFIX . $key;

		if ( $redis ) {
			if ( $ttl > 0 ) {
				return $redis->set( $full_key, $value, array( 'ex' => (int) $ttl ) );
			}
			return $redis->set( $full_key, $value );
		}

		if ( ! self::ensure_db_table() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;
		$expires_at = $ttl > 0 ? gmdate( 'Y-m-d H:i:s', time() + (int) $ttl ) : null;
		$now = current_time( 'mysql' );

		$sql = "INSERT INTO {$table} (state_key, state_value, expires_at, updated_at)
			VALUES (%s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), expires_at = VALUES(expires_at), updated_at = VALUES(updated_at)";

		return $wpdb->query( $wpdb->prepare( $sql, $full_key, (string) $value, $expires_at, $now ) ) !== false;
	}

	public static function get_state( $key ) {
		$redis = self::get_connection();
		$full_key = self::KEY_PREFIX . $key;

		if ( $redis ) {
			return $redis->get( $full_key );
		}

		if ( ! self::ensure_db_table() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT state_value, expires_at FROM {$table} WHERE state_key = %s", $full_key ),
			ARRAY_A
		);

		if ( ! $row ) {
			return false;
		}

		if ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] ) < time() ) {
			self::delete_state( $key );
			return false;
		}

		return $row['state_value'];
	}

	public static function delete_state( $key ) {
		$redis = self::get_connection();
		$full_key = self::KEY_PREFIX . $key;

		if ( $redis ) {
			return (bool) $redis->del( $full_key );
		}

		if ( ! self::ensure_db_table() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;

		return $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE state_key = %s", $full_key ) ) !== false;
	}

	public static function acquire_lock( $key, $ttl = 600 ) {
		$redis = self::get_connection();
		$full_key = self::KEY_PREFIX . 'lock:' . $key;

		if ( $redis ) {
			return (bool) $redis->set( $full_key, '1', array( 'nx', 'ex' => (int) $ttl ) );
		}

		if ( ! self::ensure_db_table() ) {
			return false;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::STATE_TABLE;
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + (int) $ttl );
		$now = current_time( 'mysql' );

		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT state_key, expires_at FROM {$table} WHERE state_key = %s", $full_key ),
			ARRAY_A
		);

		if ( $existing && ! empty( $existing['expires_at'] ) && strtotime( $existing['expires_at'] ) > time() ) {
			return false;
		}

		$sql = "INSERT INTO {$table} (state_key, state_value, expires_at, updated_at)
			VALUES (%s, %s, %s, %s)
			ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), expires_at = VALUES(expires_at), updated_at = VALUES(updated_at)";

		return $wpdb->query( $wpdb->prepare( $sql, $full_key, '1', $expires_at, $now ) ) !== false;
	}

	public static function release_lock( $key ) {
		return self::delete_state( 'lock:' . $key );
	}
}
