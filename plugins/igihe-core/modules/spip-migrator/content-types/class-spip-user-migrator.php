<?php
/**
 * SPIP User Migrator
 * Handles user migration from SPIP to WordPress
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_User_Migrator
 * Migrates users from SPIP auteurs table to WordPress users
 */
class SPIP_User_Migrator {

	/**
	 * Entity type identifier
	 */
	const ENTITY_TYPE = 'user';

	/**
	 * Migrate users from SPIP to WordPress
	 *
	 * @return array Result with migration statistics
	 */
	public static function migrate() {
		// Start migration
		$start = SPIP_Migration_Engine::start_migration( self::ENTITY_TYPE );
		if ( ! $start['success'] ) {
			return $start;
		}

		// EXTRACT: Get all users from SPIP
		$extract_result = SPIP_Migration_Engine::extract( array(
			'table'    => 'auteurs',
			'order_by' => 'id_auteur ASC',
		) );

		if ( ! $extract_result['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $extract_result;
		}

		$spip_users = $extract_result['rows'];
		$total      = count( $spip_users );
		$processed  = 0;
		$success    = 0;
		$failed     = 0;
		$skipped    = 0;
		$require_reset = \Igihe_Core_V3\Includes\Migrated_User_Access::is_reset_required();

		// Suppress new user notification emails during migration
		add_filter( 'wp_new_user_notification_email', '__return_false' );
		add_filter( 'wp_new_user_notification_email_admin', '__return_false' );
		if ( class_exists( '\Igihe_Core_V3\Modules\Content_Model' ) ) {
			Content_Model::suspend_byline_auto_sync();
		}

		try {
			// Process each user
			foreach ( $spip_users as $spip_user ) {
				// Cooperative pause: stop processing if status is set to paused
				$current_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE );
				if ( $current_status === 'paused' ) {
					break;
				}

				$spip_id = $spip_user['id_auteur'];

				// Check if already migrated
				$existing_wp_id = SPIP_Redis_Helper::get_mapped_id( self::ENTITY_TYPE, $spip_id );
				if ( $existing_wp_id ) {
					$skipped++;
					$processed++;
					SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $processed, $total );
					continue;
				}

				// TRANSFORM: Convert SPIP user to WordPress user format
				$wp_user_data = self::transform( $spip_user );

				if ( ! $wp_user_data['success'] ) {
					SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE, $spip_id, $wp_user_data['message'] );
					$failed++;
					$processed++;
					SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $processed, $total );
					continue;
				}

				// LOAD: Insert into WordPress
				$load_result = SPIP_Migration_Engine::load( $wp_user_data['data'], self::ENTITY_TYPE );

				if ( ! $load_result['success'] ) {
					SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE, $spip_id, $load_result['message'] );
					$failed++;
				} else {
					// Store ID mapping in Redis
					SPIP_Redis_Helper::map_id( self::ENTITY_TYPE, $spip_id, $load_result['wp_id'] );

					// Mark user as SPIP migrated and enforce password reset
					update_user_meta( $load_result['wp_id'], 'spip_migrated', true );
					update_user_meta( $load_result['wp_id'], 'spip_id', $spip_id );
					update_user_meta( $load_result['wp_id'], 'spip_migration_date', current_time( 'mysql' ) );
					if ( $require_reset ) {
						update_user_meta( $load_result['wp_id'], 'password_reset_required', true );
					} else {
						delete_user_meta( $load_result['wp_id'], 'password_reset_required' );
					}

					$success++;
				}

				$processed++;
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $processed, $total );
				SPIP_Redis_Helper::set_last_processed( self::ENTITY_TYPE, $spip_id );
			}
		} finally {
			// Re-enable new user notification emails
			remove_filter( 'wp_new_user_notification_email', '__return_false' );
			remove_filter( 'wp_new_user_notification_email_admin', '__return_false' );

			if ( class_exists( '\Igihe_Core_V3\Modules\Content_Model' ) ) {
				Content_Model::resume_byline_auto_sync();
			}
		}

		// If paused, do not mark as completed; return current stats
		$final_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE );
		if ( $final_status === 'paused' ) {
			return array(
				'success'   => true,
				'status'    => 'paused',
				'total'     => $total,
				'processed' => $processed,
				'migrated'  => $success,
				'failed'    => $failed,
				'skipped'   => $skipped,
				'message'   => sprintf(
					'Migration paused: %d processed of %d, %d migrated, %d failed, %d skipped',
					$processed,
					$total,
					$success,
					$failed,
					$skipped
				),
			);
		}

		// Complete migration
		SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, $failed === 0 );

		// Log completion
		SPIP_Migration_Logger::log_activity(
			'users',
			'migration_completed',
			sprintf( 'User migration completed: %d migrated, %d failed, %d skipped', $success, $failed, $skipped ),
			array(
				'total'     => $total,
				'migrated'  => $success,
				'failed'    => $failed,
				'skipped'   => $skipped,
			)
		);

		if ( $failed > 0 ) {
			SPIP_Migration_Logger::log_error(
				'users',
				'migration_partial_failure',
				sprintf( '%d users failed to migrate', $failed ),
				array( 'failed_count' => $failed )
			);
		}

		return array(
			'success'   => true,
			'total'     => $total,
			'processed' => $processed,
			'migrated'  => $success,
			'failed'    => $failed,
			'skipped'   => $skipped,
			'message'   => sprintf(
				'Migration completed: %d total, %d migrated, %d failed, %d skipped',
				$total,
				$success,
				$failed,
				$skipped
			),
		);
	}

	/**
	 * Transform SPIP user to WordPress user format
	 *
	 * @param array $spip_user SPIP auteur record
	 * @return array Result with transformed data or error
	 */
	private static function transform( $spip_user ) {
		$spip_id = $spip_user['id_auteur'];

		// Generate login if missing
		$login = self::generate_login( $spip_user );
		if ( ! $login ) {
			return array(
				'success' => false,
				'message' => 'Failed to generate user login',
			);
		}

		// Generate email if missing
		$email = self::generate_email( $spip_user );
		if ( ! $email ) {
			return array(
				'success' => false,
				'message' => 'Failed to generate user email',
			);
		}

		// Map SPIP status to WordPress role
		$role = self::map_role( $spip_user['statut'] );

		// Split nom into first/last name if possible
		$name_parts = explode( ' ', trim( $spip_user['nom'] ), 2 );
		$first_name = isset( $name_parts[0] ) ? $name_parts[0] : '';
		$last_name  = isset( $name_parts[1] ) ? $name_parts[1] : '';

		// Prepare WordPress user data
		$user_pass = \Igihe_Core_V3\Includes\Migrated_User_Access::get_default_password_for_roles( array( $role ) );
		if ( $user_pass === '' ) {
			$user_pass = wp_generate_password( 20, true );
		}

		$wp_user_data = array(
			'user_login'   => $login,
			'user_email'   => $email,
			'user_pass'    => $user_pass,
			'display_name' => ! empty( $spip_user['nom'] ) ? $spip_user['nom'] : $login,
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'role'         => $role,
			'user_url'     => ! empty( $spip_user['url_site'] ) ? esc_url_raw( $spip_user['url_site'] ) : '',
			'description'  => ! empty( $spip_user['bio'] ) ? $spip_user['bio'] : '',
		);

		return array(
			'success' => true,
			'data'    => $wp_user_data,
		);
	}

	/**
	 * Cached list of existing usernames for collision detection
	 *
	 * @var array|null
	 */
	private static $existing_usernames = null;

	/**
	 * Generate user login from SPIP data
	 *
	 * @param array $spip_user SPIP user record
	 * @return string Generated login
	 */
	private static function generate_login( $spip_user ) {
		// Preload all existing usernames once (O(1) lookups instead of O(n) queries)
		// WordPress usernames are case-insensitive, so store as lowercase for consistent matching
		if ( self::$existing_usernames === null ) {
			global $wpdb;
			$usernames                = $wpdb->get_col( "SELECT user_login FROM {$wpdb->users}" );
			$usernames_lower          = array_map( 'strtolower', $usernames );
			self::$existing_usernames = array_flip( $usernames_lower );
		}

		// Priority 1: Use existing SPIP login if available and valid
		if ( ! empty( $spip_user['login'] ) && trim( $spip_user['login'] ) !== '' ) {
			$base_login = sanitize_user( $spip_user['login'], true );
		} else {
			// Priority 2: Generate from nom (sanitize to remove spaces, special chars)
			// "Théophile Niyitegeka" -> "thophile-niyitegeka" -> "thophile_niyitegeka"
			$nom_sanitized = sanitize_user( $spip_user['nom'], true );

			// If sanitization resulted in empty string, use ID-based login
			if ( empty( $nom_sanitized ) || strlen( $nom_sanitized ) < 3 ) {
				$base_login = 'user_' . $spip_user['id_auteur'];
			} else {
				$base_login = $nom_sanitized;
			}
		}

		// WordPress username max length is 60 characters
		// If generated username is too long, fall back to user_ID
		if ( strlen( $base_login ) > 60 ) {
			$base_login = 'user_' . $spip_user['id_auteur'];
		}

		// Ensure uniqueness by checking in-memory cache (O(1) instead of O(n))
		// WordPress usernames are case-insensitive, so normalize to lowercase for cache checks
		$login   = $base_login;
		$counter = 1;

		while ( isset( self::$existing_usernames[ strtolower( $login ) ] ) ) {
			$login = $base_login . '_' . $counter;
			$counter++;

			// Safety check: if incremented username also exceeds 60 chars, use shorter base
			if ( strlen( $login ) > 60 ) {
				$base_login = 'user_' . $spip_user['id_auteur'];
				$login      = $base_login . '_' . $counter;
			}
		}

		// Add newly generated login to cache (lowercase for case-insensitive matching)
		self::$existing_usernames[ strtolower( $login ) ] = true;

		return $login;
	}

	/**
	 * Generate user email from SPIP data
	 *
	 * @param array $spip_user SPIP user record
	 * @return string Generated email
	 */
	private static function generate_email( $spip_user ) {
		// Use existing email if available and valid
		if ( ! empty( $spip_user['email'] ) && is_email( $spip_user['email'] ) ) {
			$email = sanitize_email( $spip_user['email'] );

			// Check if email already exists in WordPress
			if ( ! email_exists( $email ) ) {
				return $email;
			}
		}

		// Generate placeholder email
		$spip_id = $spip_user['id_auteur'];
		return "user_{$spip_id}@igihe.com";
	}

	/**
	 * Map SPIP status to WordPress role
	 *
	 * @param string $spip_status SPIP status (0minirezo, 1comite, 6forum, etc.)
	 * @return string WordPress role
	 */
	private static function map_role( $spip_status ) {
		$role_map = array(
			'0minirezo' => 'administrator',
			'1comite'   => 'editor',
			'6forum'    => 'subscriber',
		);

		return isset( $role_map[ $spip_status ] ) ? $role_map[ $spip_status ] : 'subscriber';
	}

	/**
	 * Get count of migrated users
	 *
	 * @return int Count of users migrated from SPIP
	 */
	public static function get_migrated_count() {
		global $wpdb;
		$count = $wpdb->get_var(
			"SELECT COUNT(DISTINCT user_id)
			FROM {$wpdb->usermeta}
			WHERE meta_key = 'spip_migrated'
			AND meta_value = '1'"
		);
		return (int) $count;
	}

	/**
	 * Get migration statistics
	 *
	 * @return array Statistics
	 */
	public static function get_stats() {
		return SPIP_Migration_Engine::get_stats( self::ENTITY_TYPE );
	}

	/**
	 * Handle AJAX migration request
	 */
	public static function handle_ajax_migrate() {
		// Verify nonce
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
		}

		// Check permissions
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to perform this action.' ) );
		}

		// Allow long-running migration to complete without timeout.
		@set_time_limit( 0 );
		ignore_user_abort( true );

		// Run migration
		$result = self::migrate();

		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}
}
