<?php
/**
 * IGIHE Videos logger
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_Logger {

	const ACTIVITY_KEY = 'igh_yt_activity_log';
	const ERROR_KEY = 'igh_yt_error_log';
	const MAX_ENTRIES = 100;

	public static function log_activity( $message, $data = array() ) {
		self::add_entry( self::ACTIVITY_KEY, $message, $data );
	}

	public static function log_error( $message, $data = array() ) {
		self::add_entry( self::ERROR_KEY, $message, $data );
	}

	public static function get_activity( $limit = 50 ) {
		$entries = get_option( self::ACTIVITY_KEY, array() );
		return array_slice( $entries, 0, $limit );
	}

	public static function get_errors( $limit = 50 ) {
		$entries = get_option( self::ERROR_KEY, array() );
		return array_slice( $entries, 0, $limit );
	}

	private static function add_entry( $key, $message, $data ) {
		$entries = get_option( $key, array() );
		$entry = array(
			'timestamp' => current_time( 'mysql' ),
			'message' => $message,
			'data' => $data,
		);

		array_unshift( $entries, $entry );
		if ( count( $entries ) > self::MAX_ENTRIES ) {
			$entries = array_slice( $entries, 0, self::MAX_ENTRIES );
		}

		update_option( $key, $entries, false );
	}
}
