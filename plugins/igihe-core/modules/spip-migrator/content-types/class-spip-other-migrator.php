<?php
/**
 * SPIP Other Migrator
 *
 * Handles SQL-first migration for comments (spip_forum).
 *
 * @package Igihe_Core_V3
 * @subpackage SPIP_Migrator
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SPIP_Other_Migrator {

	const ENTITY_TYPE       = 'comment';
	const STAGING_TABLE     = 'spip_comment_stage';
	const DEFAULT_ID_OFFSET = 3000000000;

	/**
	 * Migrate comments from spip_forum (SQL-first).
	 *
	 * @return array
	 */
	public static function migrate_comments() {
		$start = SPIP_Migration_Engine::start_migration( self::ENTITY_TYPE );
		if ( ! $start['success'] ) {
			return $start;
		}

		$stage_total = 5;
		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 0, $stage_total, 'Preparing comment migration' );

		$prep = self::ensure_stage_table();
		if ( ! $prep['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $prep;
		}

		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 1, $stage_total, 'Staging comments' );
		$stage = self::build_stage();
		if ( ! $stage['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $stage;
		}

		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 2, $stage_total, 'Inserting comments' );
		$insert = self::insert_comments();
		if ( ! $insert['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $insert;
		}

		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 3, $stage_total, 'Inserting comment meta' );
		$meta = self::insert_comment_meta();
		if ( ! $meta['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $meta;
		}

		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 4, $stage_total, 'Updating comment counts' );
		$counts = self::update_comment_counts();
		if ( ! $counts['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $counts;
		}

		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $stage_total, $stage_total, 'Completed' );
		SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, true );

		SPIP_Migration_Logger::log_activity(
			'comments',
			'migration_completed',
			sprintf( 'Comment migration completed: %d comments', $stage['total'] ),
			array( 'total' => $stage['total'] )
		);

		return array(
			'success'   => true,
			'total'     => $stage['total'],
			'processed' => $stage['total'],
			'migrated'  => $stage['total'],
			'failed'    => 0,
			'skipped'   => 0,
			'message'   => sprintf( 'Migration completed: %d comments', $stage['total'] ),
		);
	}

	/**
	 * Handle AJAX comment migration request.
	 */
	public static function handle_ajax_migrate_comments() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to perform this action.' ) );
		}

		// Allow long-running migration to complete without timeout.
		@set_time_limit( 0 );
		ignore_user_abort( true );

		$result = self::migrate_comments();
		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}

	/**
	 * Purge migrated comments.
	 *
	 * @return array
	 */
	public static function purge_comments() {
		global $wpdb;

		SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'in_progress' );
		SPIP_Redis_Helper::start_timer( self::ENTITY_TYPE, false );

		$meta_table = $wpdb->commentmeta;
		$comments_table = $wpdb->comments;

		$ids_sql = "
			SELECT DISTINCT cm.comment_id
			FROM {$meta_table} cm
			WHERE cm.meta_key = 'spip_migrated'
			AND cm.meta_value = '1'
		";

		$comment_ids = $wpdb->get_col( $ids_sql );
		if ( empty( $comment_ids ) ) {
			SPIP_Redis_Helper::stop_timer( self::ENTITY_TYPE );
			SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'pending' );
			return array(
				'success' => true,
				'deleted' => 0,
				'total'   => 0,
				'message' => 'No migrated comments found to purge.',
			);
		}

		$id_list = implode( ',', array_map( 'intval', $comment_ids ) );

		if ( $wpdb->query( "DELETE FROM {$meta_table} WHERE comment_id IN ({$id_list})" ) === false ) {
			SPIP_Redis_Helper::stop_timer( self::ENTITY_TYPE );
			SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'failed' );
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to delete comment meta. %s', $wpdb->last_error ),
			);
		}

		if ( $wpdb->query( "DELETE FROM {$comments_table} WHERE comment_ID IN ({$id_list})" ) === false ) {
			SPIP_Redis_Helper::stop_timer( self::ENTITY_TYPE );
			SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'failed' );
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to delete comments. %s', $wpdb->last_error ),
			);
		}

		SPIP_Redis_Helper::stop_timer( self::ENTITY_TYPE );
		SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'pending' );

		return array(
			'success' => true,
			'deleted' => count( $comment_ids ),
			'total'   => count( $comment_ids ),
			'message' => sprintf( 'Purged %d migrated comments', count( $comment_ids ) ),
		);
	}

	/**
	 * Ensure comment staging table exists.
	 *
	 * @return array
	 */
	private static function ensure_stage_table() {
		global $wpdb;
		$table = $wpdb->prefix . self::STAGING_TABLE;

		$sql = "
			CREATE TABLE IF NOT EXISTS {$table} (
				spip_id BIGINT UNSIGNED PRIMARY KEY,
				wp_id BIGINT UNSIGNED NOT NULL,
				post_id BIGINT UNSIGNED NOT NULL,
				parent_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				comment_date DATETIME NOT NULL,
				comment_date_gmt DATETIME NOT NULL,
				comment_author TEXT NOT NULL,
				comment_author_email VARCHAR(100) NOT NULL,
				comment_author_url VARCHAR(200) NOT NULL,
				comment_author_ip VARCHAR(100) NOT NULL,
				comment_content TEXT NOT NULL,
				comment_approved VARCHAR(20) NOT NULL DEFAULT '1'
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to create comment staging table.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Build staging rows for comments.
	 *
	 * @return array
	 */
	private static function build_stage() {
		global $wpdb;

		$forum_table = self::get_spip_table_name( 'forum' );
		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$offset = self::get_id_offset();
		$user_map_table = $wpdb->prefix . 'spip_user_map';

		if ( $wpdb->query( "DELETE FROM {$stage_table}" ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to clear comment staging table. %s', $wpdb->last_error ),
			);
		}

		$status_expr = self::build_comment_status_expr();
		$date_expr = "COALESCE(NULLIF(f.date_heure, '0000-00-00 00:00:00'), NOW())";

		$sql = "
			SELECT
				f.id_forum AS spip_id,
				f.id_objet AS post_id,
				f.id_parent AS parent_id,
				f.id_auteur AS spip_author_id,
				{$date_expr} AS comment_date,
				COALESCE(CONVERT_TZ({$date_expr}, 'Africa/Kigali', 'UTC'), {$date_expr}) AS comment_date_gmt,
				COALESCE(f.auteur, '') AS comment_author,
				COALESCE(f.email_auteur, '') AS comment_author_email,
				COALESCE(f.url_site, '') AS comment_author_url,
				COALESCE(f.ip, '') AS comment_author_ip,
				COALESCE(f.texte, '') AS comment_content,
				{$status_expr} AS comment_approved
			FROM {$forum_table} f
			WHERE f.objet = 'article'
		";

		$result = SPIP_Database::execute_sql( $sql, true );
		if ( ! $result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read SPIP comments. %s', $result['message'] ),
			);
		}

		if ( empty( $result['rows'] ) ) {
			return array(
				'success' => true,
				'total'   => 0,
			);
		}

		$user_map = array();
		$user_rows = $wpdb->get_results( "SELECT spip_id, wp_id FROM {$user_map_table}", ARRAY_A );
		foreach ( $user_rows as $row ) {
			$user_map[ (int) $row['spip_id'] ] = (int) $row['wp_id'];
		}

		$rows = $result['rows'];
		$total = count( $rows );
		$chunk_size = 500;

		for ( $i = 0; $i < $total; $i += $chunk_size ) {
			$chunk = array_slice( $rows, $i, $chunk_size );
			$values = array();
			$placeholders = array();

			foreach ( $chunk as $row ) {
				$spip_id = isset( $row['spip_id'] ) ? (int) $row['spip_id'] : 0;
				if ( $spip_id <= 0 ) {
					continue;
				}

				$spip_author_id = isset( $row['spip_author_id'] ) ? (int) $row['spip_author_id'] : 0;
				$user_id = $spip_author_id && isset( $user_map[ $spip_author_id ] ) ? $user_map[ $spip_author_id ] : 0;
				$parent_id = isset( $row['parent_id'] ) ? (int) $row['parent_id'] : 0;

				$values[] = $spip_id;
				$values[] = $spip_id + $offset;
				$values[] = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
				$values[] = $parent_id > 0 ? $parent_id + $offset : 0;
				$values[] = $user_id;
				$values[] = isset( $row['comment_date'] ) ? (string) $row['comment_date'] : gmdate( 'Y-m-d H:i:s' );
				$values[] = isset( $row['comment_date_gmt'] ) ? (string) $row['comment_date_gmt'] : gmdate( 'Y-m-d H:i:s' );
				$values[] = isset( $row['comment_author'] ) ? (string) $row['comment_author'] : '';
				$values[] = isset( $row['comment_author_email'] ) ? (string) $row['comment_author_email'] : '';
				$values[] = isset( $row['comment_author_url'] ) ? (string) $row['comment_author_url'] : '';
				$values[] = isset( $row['comment_author_ip'] ) ? (string) $row['comment_author_ip'] : '';
				$values[] = isset( $row['comment_content'] ) ? (string) $row['comment_content'] : '';
				$values[] = isset( $row['comment_approved'] ) ? (string) $row['comment_approved'] : '0';
				$placeholders[] = "(%d,%d,%d,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s)";
			}

			if ( empty( $placeholders ) ) {
				continue;
			}

			$insert_sql = "INSERT INTO {$stage_table}
				(spip_id, wp_id, post_id, parent_id, user_id, comment_date, comment_date_gmt,
				 comment_author, comment_author_email, comment_author_url, comment_author_ip,
				 comment_content, comment_approved)
				VALUES " . implode( ',', $placeholders );

			if ( $wpdb->query( $wpdb->prepare( $insert_sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to populate comment staging rows. %s', $wpdb->last_error ),
				);
			}
		}

		return array(
			'success' => true,
			'total'   => $total,
		);
	}

	/**
	 * Insert comments into wp_comments.
	 *
	 * @return array
	 */
	private static function insert_comments() {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$meta_table = $wpdb->postmeta;

		$sql = "
			INSERT INTO {$wpdb->comments}
				(comment_ID, comment_post_ID, comment_author, comment_author_email, comment_author_url,
				 comment_author_IP, comment_date, comment_date_gmt, comment_content, comment_approved,
				 comment_type, comment_parent, user_id)
			SELECT
				s.wp_id AS comment_ID,
				s.post_id AS comment_post_ID,
				s.comment_author AS comment_author,
				s.comment_author_email AS comment_author_email,
				s.comment_author_url AS comment_author_url,
				s.comment_author_ip AS comment_author_IP,
				s.comment_date AS comment_date,
				s.comment_date_gmt AS comment_date_gmt,
				s.comment_content AS comment_content,
				s.comment_approved AS comment_approved,
				'comment' AS comment_type,
				s.parent_id AS comment_parent,
				s.user_id AS user_id
			FROM {$stage_table} s
			INNER JOIN {$wpdb->posts} p ON p.ID = s.post_id
			INNER JOIN {$meta_table} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			ON DUPLICATE KEY UPDATE
				comment_post_ID = VALUES(comment_post_ID),
				comment_author = VALUES(comment_author),
				comment_author_email = VALUES(comment_author_email),
				comment_author_url = VALUES(comment_author_url),
				comment_author_IP = VALUES(comment_author_IP),
				comment_date = VALUES(comment_date),
				comment_date_gmt = VALUES(comment_date_gmt),
				comment_content = VALUES(comment_content),
				comment_approved = VALUES(comment_approved),
				comment_parent = VALUES(comment_parent),
				user_id = VALUES(user_id)
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to insert comments. %s', $wpdb->last_error ),
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Insert comment meta for migrated comments.
	 *
	 * @return array
	 */
	private static function insert_comment_meta() {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$meta_table  = $wpdb->commentmeta;

		$keys = array( 'spip_migrated', 'spip_id', 'spip_migration_date' );
		$key_list = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";

		$delete_sql = "
			DELETE cm FROM {$meta_table} cm
			INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
			INNER JOIN {$stage_table} s ON s.wp_id = c.comment_ID
			WHERE cm.meta_key IN ({$key_list})
		";
		if ( $wpdb->query( $delete_sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to clear comment meta. %s', $wpdb->last_error ),
			);
		}

		$insert_base = "INSERT INTO {$meta_table} (comment_id, meta_key, meta_value)";
		$queries = array(
			"{$insert_base} SELECT c.comment_ID, 'spip_migrated', '1' FROM {$stage_table} s INNER JOIN {$wpdb->comments} c ON c.comment_ID = s.wp_id",
			"{$insert_base} SELECT c.comment_ID, 'spip_id', s.spip_id FROM {$stage_table} s INNER JOIN {$wpdb->comments} c ON c.comment_ID = s.wp_id",
			"{$insert_base} SELECT c.comment_ID, 'spip_migration_date', NOW() FROM {$stage_table} s INNER JOIN {$wpdb->comments} c ON c.comment_ID = s.wp_id",
		);

		foreach ( $queries as $sql ) {
			if ( $wpdb->query( $sql ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to insert comment meta. %s', $wpdb->last_error ),
				);
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Update comment counts for touched posts.
	 *
	 * @return array
	 */
	private static function update_comment_counts() {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$post_ids = $wpdb->get_col(
			"SELECT DISTINCT c.comment_post_ID
			 FROM {$wpdb->comments} c
			 INNER JOIN {$stage_table} s ON s.wp_id = c.comment_ID"
		);

		if ( empty( $post_ids ) ) {
			return array( 'success' => true );
		}

		$id_list = implode( ',', array_map( 'intval', $post_ids ) );

		$sql = "
			UPDATE {$wpdb->posts} p
			SET p.comment_count = (
				SELECT COUNT(*) FROM {$wpdb->comments} c
				WHERE c.comment_post_ID = p.ID
				AND c.comment_approved = '1'
			)
			WHERE p.ID IN ({$id_list})
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to update comment counts. %s', $wpdb->last_error ),
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Build comment approval mapping.
	 *
	 * @return string
	 */
	private static function build_comment_status_expr() {
		return "CASE
			WHEN f.statut = 'publie' THEN '1'
			WHEN f.statut = 'prop' THEN '0'
			WHEN f.statut = 'spam' THEN 'spam'
			WHEN f.statut = 'off' THEN 'trash'
			ELSE '0'
		END";
	}

	/**
	 * Get SPIP table name with prefix.
	 *
	 * @param string $table
	 * @return string
	 */
	private static function get_spip_table_name( $table ) {
		$settings = SPIP_Migrator_Settings::get_settings();
		$prefix   = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		return $prefix . $table;
	}

	/**
	 * Get comment ID offset.
	 *
	 * @return int
	 */
	private static function get_id_offset() {
		return (int) apply_filters( 'spip_comment_id_offset', self::DEFAULT_ID_OFFSET );
	}
}
