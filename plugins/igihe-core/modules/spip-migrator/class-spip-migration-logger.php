<?php
/**
 * SPIP Migration Logger
 * Handles activity and error logging for migration operations
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Migration_Logger
 * Persistent logging system for migration monitoring
 */
class SPIP_Migration_Logger {

	/**
	 * Option keys for storing logs
	 */
	const ACTIVITY_LOG_KEY = 'igihe_spip_migration_activity_log';
	const ERROR_LOG_KEY    = 'igihe_spip_migration_error_log';

	/**
	 * Maximum number of log entries to keep
	 */
	const MAX_LOG_ENTRIES = 100;

	/**
	 * Log an activity message
	 *
	 * @param string $entity_type Entity type (user, category, tag, etc.)
	 * @param string $action Action performed (migration_started, migration_completed, purge, etc.)
	 * @param string $message Log message
	 * @param array  $data Additional data (counts, IDs, etc.)
	 */
	public static function log_activity( $entity_type, $action, $message, $data = array() ) {
		$entry = array(
			'timestamp'   => current_time( 'mysql' ),
			'entity_type' => $entity_type,
			'action'      => $action,
			'message'     => $message,
			'data'        => $data,
		);

		self::add_log_entry( self::ACTIVITY_LOG_KEY, $entry );
	}

	/**
	 * Log an error message
	 *
	 * @param string $entity_type Entity type
	 * @param string $action Action that failed
	 * @param string $message Error message
	 * @param array  $data Additional error data
	 */
	public static function log_error( $entity_type, $action, $message, $data = array() ) {
		$entry = array(
			'timestamp'   => current_time( 'mysql' ),
			'entity_type' => $entity_type,
			'action'      => $action,
			'message'     => $message,
			'data'        => $data,
		);

		self::add_log_entry( self::ERROR_LOG_KEY, $entry );
	}

	/**
	 * Add a log entry to the specified log
	 *
	 * @param string $log_key Option key for the log
	 * @param array  $entry Log entry
	 */
	private static function add_log_entry( $log_key, $entry ) {
		$logs = get_option( $log_key, array() );

		// Add new entry at the beginning (newest first)
		array_unshift( $logs, $entry );

		// Trim to max entries
		if ( count( $logs ) > self::MAX_LOG_ENTRIES ) {
			$logs = array_slice( $logs, 0, self::MAX_LOG_ENTRIES );
		}

		update_option( $log_key, $logs, false );
	}

	/**
	 * Get activity log entries
	 *
	 * @param int $limit Number of entries to return
	 * @return array Log entries
	 */
	public static function get_activity_log( $limit = 50 ) {
		$logs = get_option( self::ACTIVITY_LOG_KEY, array() );
		return array_slice( $logs, 0, $limit );
	}

	/**
	 * Get error log entries
	 *
	 * @param int $limit Number of entries to return
	 * @return array Log entries
	 */
	public static function get_error_log( $limit = 50 ) {
		$logs = get_option( self::ERROR_LOG_KEY, array() );
		return array_slice( $logs, 0, $limit );
	}

	/**
	 * Clear activity log
	 */
	public static function clear_activity_log() {
		delete_option( self::ACTIVITY_LOG_KEY );
	}

	/**
	 * Clear error log
	 */
	public static function clear_error_log() {
		delete_option( self::ERROR_LOG_KEY );
	}

	/**
	 * Clear all logs
	 */
	public static function clear_all_logs() {
		self::clear_activity_log();
		self::clear_error_log();
	}

	/**
	 * Format log entry for display
	 *
	 * @param array $entry Log entry
	 * @return array Formatted entry
	 */
	public static function format_entry( $entry ) {
		$time_ago = human_time_diff( strtotime( $entry['timestamp'] ), current_time( 'timestamp' ) );
		$elapsed = self::resolve_elapsed( $entry );

		return array(
			'timestamp'   => $entry['timestamp'],
			'time_ago'    => $time_ago,
			'entity_type' => ucfirst( $entry['entity_type'] ),
			'action'      => $entry['action'],
			'message'     => $entry['message'],
			'data'        => $entry['data'],
			'elapsed'     => $elapsed,
		);
	}

	/**
	 * Resolve elapsed time for a log entry.
	 *
	 * @param array $entry
	 * @return string
	 */
	private static function resolve_elapsed( $entry ) {
		if ( empty( $entry['action'] ) ) {
			return '';
		}

		$action = (string) $entry['action'];
		if ( strpos( $action, 'completed' ) === false && strpos( $action, 'failed' ) === false ) {
			return '';
		}

		$data = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();
		if ( isset( $data['elapsed_seconds'] ) ) {
			return self::format_elapsed_seconds( (int) $data['elapsed_seconds'] );
		}

		$status_entity = self::infer_status_entity( $entry );
		if ( $status_entity === '' ) {
			return '';
		}

		$timer = SPIP_Redis_Helper::get_timer( $status_entity );
		if ( ! is_array( $timer ) || empty( $timer['elapsed'] ) ) {
			return '';
		}

		return self::format_elapsed_seconds( (int) $timer['elapsed'] );
	}

	/**
	 * Infer status entity key for elapsed time lookup.
	 *
	 * @param array $entry
	 * @return string
	 */
	private static function infer_status_entity( $entry ) {
		$data = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();
		if ( ! empty( $data['status_entity'] ) ) {
			return sanitize_key( $data['status_entity'] );
		}

		$entity = isset( $entry['entity_type'] ) ? sanitize_key( $entry['entity_type'] ) : '';
		if ( $entity === 'articles' && ! empty( $data['post_type'] ) ) {
			return 'article_' . sanitize_key( $data['post_type'] );
		}

		$map = array(
			'users'      => 'user',
			'categories' => 'category',
			'tags'       => 'tag',
			'media'      => 'media',
			'comments'   => 'comment',
		);
		if ( isset( $map[ $entity ] ) ) {
			return $map[ $entity ];
		}

		$article_types = array( 'advertisement', 'opinion', 'announcement', 'advertorial', 'fact-of-the-day', 'post' );
		if ( in_array( $entity, $article_types, true ) ) {
			return 'article_' . $entity;
		}

		return '';
	}

	/**
	 * Format elapsed seconds into a human-friendly string.
	 *
	 * @param int $seconds
	 * @return string
	 */
	private static function format_elapsed_seconds( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		if ( $seconds === 0 ) {
			return '';
		}

		$hours = floor( $seconds / 3600 );
		$minutes = floor( ( $seconds % 3600 ) / 60 );
		$secs = $seconds % 60;

		if ( $hours > 0 ) {
			return sprintf( '%dh %02dm %02ds', $hours, $minutes, $secs );
		}

		if ( $minutes > 0 ) {
			return sprintf( '%dm %02ds', $minutes, $secs );
		}

		return sprintf( '%ds', $secs );
	}
}
