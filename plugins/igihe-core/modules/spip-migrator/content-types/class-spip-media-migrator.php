<?php
/**
 * SPIP Media Migrator
 *
 * SQL-first migration for SPIP documents into WordPress attachments with hotlinking.
 *
 * @package Igihe_Core_V3
 * @subpackage SPIP_Migrator
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SPIP_Media_Migrator {

	const ENTITY_TYPE        = 'media';
	const STAGING_TABLE      = 'spip_media_stage';
	const DOC_MAP_TABLE      = 'spip_document_map';
	const DEFAULT_ID_OFFSET  = 2000000000;
	const HOTLINK_MARKER     = 'spip-hotlink';
	const STATE_STAGE        = 'stage';
	const STATE_STAGE_OFFSET = 'stage_offset';
	const STATE_STAGE_TOTAL  = 'stage_total';

	/**
	 * Run the media migration (SQL-first, no per-row loops).
	 *
	 * @return array
	 */
	public static function migrate() {
		$current_stage  = SPIP_Redis_Helper::get_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, '' );
		$current_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE );

		if ( $current_stage === '' ) {
			self::reset_runtime_state();

			$start = SPIP_Migration_Engine::start_migration( self::ENTITY_TYPE );
			if ( ! $start['success'] ) {
				return $start;
			}

			SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'validate' );

			SPIP_Migration_Logger::log_activity(
				'media',
				'migration_started',
				'Media migration started',
				array()
			);
		} elseif ( $current_status === 'paused' ) {
			return array(
				'success' => true,
				'status'  => 'paused',
				'message' => 'Migration paused.',
			);
		} elseif ( $current_status !== 'in_progress' ) {
			SPIP_Redis_Helper::set_status( self::ENTITY_TYPE, 'in_progress' );
			SPIP_Redis_Helper::start_timer( self::ENTITY_TYPE, true );
		}

		$result = self::migrate_step();
		if ( ! $result['success'] ) {
			self::reset_runtime_state();
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, false );
			return $result;
		}

		if ( isset( $result['status'] ) && $result['status'] === 'in_progress' ) {
			return $result;
		}

		self::reset_runtime_state();
		SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE, true );
		SPIP_Redis_Helper::set_summary( self::ENTITY_TYPE, array(
			'processed' => (int) $result['processed'],
			'total'     => (int) $result['total'],
			'percent'   => $result['total'] > 0 ? round( ( $result['processed'] / $result['total'] ) * 100, 2 ) : 100,
			'status'    => 'completed',
			'skipped'   => 0,
		) );
		self::flush_object_cache();

		SPIP_Migration_Logger::log_activity(
			'media',
			'migration_completed',
			sprintf( 'Media migration completed: %d attachments', $result['total'] ),
			array( 'total' => $result['total'] )
		);

		return $result;
	}

	/**
	 * Reset resumable runtime state for media migration.
	 *
	 * @return void
	 */
	public static function reset_runtime_state() {
		$keys = array(
			self::STATE_STAGE,
			self::STATE_STAGE_OFFSET,
			self::STATE_STAGE_TOTAL,
		);

		foreach ( $keys as $key ) {
			SPIP_Redis_Helper::clear_runtime_state( self::ENTITY_TYPE, $key );
		}

		SPIP_Articles_Migrator::clear_embedded_media_runtime_state( self::ENTITY_TYPE );
	}

	/**
	 * Advance one resumable media-migration step.
	 *
	 * @return array
	 */
	private static function migrate_step() {
		$stage       = SPIP_Redis_Helper::get_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'validate' );
		$stage_total = 8;

		switch ( $stage ) {
			case 'validate':
				$settings_check = self::validate_media_settings();
				if ( ! $settings_check['success'] ) {
					return $settings_check;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 0, $stage_total, 'Preparing media migration' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'prepare' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Media settings validated. Continuing migration...' );

			case 'prepare':
				$prepare = self::prepare_sql_migration();
				if ( ! $prepare['success'] ) {
					return $prepare;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 1, $stage_total, 'Building document map' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'build_document_map' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Media tables ready. Continuing migration...' );

			case 'build_document_map':
				$map = self::build_document_map();
				if ( ! $map['success'] ) {
					return $map;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 2, $stage_total, 'Staging attachments' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'build_stage' );
				SPIP_Redis_Helper::clear_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_OFFSET );
				SPIP_Redis_Helper::clear_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_TOTAL );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Document map ready. Continuing migration...' );

			case 'build_stage':
				$stage_result = self::build_stage_batch( 1000 );
				if ( ! $stage_result['success'] ) {
					return $stage_result;
				}
				if ( empty( $stage_result['done'] ) ) {
					return array(
						'success' => true,
						'status'  => 'in_progress',
						'message' => sprintf( 'Staging attachments: %d/%d', (int) $stage_result['processed'], (int) $stage_result['total'] ),
					);
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 3, $stage_total, 'Inserting attachments' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'insert_attachments' );
				SPIP_Redis_Helper::clear_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_OFFSET );
				SPIP_Redis_Helper::clear_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_TOTAL );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Attachment staging complete. Continuing migration...' );

			case 'insert_attachments':
				$insert = self::insert_attachments();
				if ( ! $insert['success'] ) {
					return $insert;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 4, $stage_total, 'Inserting attachment meta' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'insert_attachment_meta' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Attachments inserted. Continuing migration...' );

			case 'insert_attachment_meta':
				$meta = self::insert_attachment_meta();
				if ( ! $meta['success'] ) {
					return $meta;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 5, $stage_total, 'Linking featured and custom fields' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'link_featured_and_acf' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Attachment meta inserted. Continuing migration...' );

			case 'link_featured_and_acf':
				$relations = self::link_featured_and_acf();
				if ( ! $relations['success'] ) {
					return $relations;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 6, $stage_total, 'Finalizing media URLs' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'finalize_guids' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Media relationships linked. Continuing migration...' );

			case 'finalize_guids':
				$finalize = self::finalize_media_guids();
				if ( ! $finalize['success'] ) {
					return $finalize;
				}
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, 7, $stage_total, 'Updating embedded media in posts' );
				SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE, 'embedded_media' );
				return array( 'success' => true, 'status' => 'in_progress', 'message' => 'Media URLs finalized. Continuing migration...' );

			case 'embedded_media':
				$embedded = SPIP_Articles_Migrator::process_embedded_media_stage( self::ENTITY_TYPE, null, 300 );
				if ( ! $embedded['success'] ) {
					return $embedded;
				}
				if ( empty( $embedded['done'] ) ) {
					return array(
						'success' => true,
						'status'  => 'in_progress',
						'message' => sprintf( 'Updating embedded media: %d/%d', (int) $embedded['processed'], (int) $embedded['total'] ),
					);
				}

				$total = (int) SPIP_Redis_Helper::get_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_TOTAL, 0 );
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $stage_total, $stage_total, 'Completed' );

				return array(
					'success'   => true,
					'total'     => $total,
					'processed' => $total,
					'migrated'  => $total,
					'failed'    => 0,
					'skipped'   => 0,
					'message'   => sprintf( 'Migration completed: %d attachments', $total ),
				);
		}

		return array(
			'success' => false,
			'message' => sprintf( 'Unknown media migration stage: %s', $stage ),
		);
	}

	/**
	 * Handle AJAX media migration request.
	 */
	public static function handle_ajax_migrate() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to perform this action.' ) );
		}

		// Allow long-running migration to complete without timeout / memory limit.
		@set_time_limit( 0 );
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		$result = self::migrate();
		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}

	/**
	 * Handle AJAX finalize GUIDs request.
	 */
	public static function handle_ajax_finalize_guids() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'igihe_spip_migrator_nonce' ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed.' ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to perform this action.' ) );
		}

		$result = self::finalize_media_guids();
		if ( $result['success'] ) {
			wp_send_json_success( $result );
		} else {
			wp_send_json_error( $result );
		}
	}

	/**
	 * Update GUIDs to final hotlink URLs.
	 *
	 * @return array
	 */
	public static function finalize_media_guids() {
		global $wpdb;

		$settings = self::get_media_settings();
		if ( empty( $settings['media_base_url'] ) || empty( $settings['image_base_directory'] ) ) {
			return array(
				'success' => false,
				'message' => 'Media base URL and image base directory are required.',
			);
		}

		$meta_table = $wpdb->postmeta;

		$sql = "
			UPDATE {$wpdb->posts} p
			INNER JOIN {$meta_table} pm_url
				ON pm_url.post_id = p.ID
				AND pm_url.meta_key = 'spip_hotlink_url'
			INNER JOIN {$meta_table} pm_migrated
				ON pm_migrated.post_id = p.ID
				AND pm_migrated.meta_key = 'spip_migrated'
				AND pm_migrated.meta_value = '1'
			SET p.guid = pm_url.meta_value
			WHERE p.post_type = 'attachment'
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to finalize media GUIDs. %s', $wpdb->last_error ),
			);
		}

		self::flush_object_cache();

		return array(
			'success' => true,
			'message' => 'Media GUIDs updated to hotlink URLs.',
		);
	}

	/**
	 * Prepare required tables.
	 *
	 * @return array
	 */
	private static function prepare_sql_migration() {
		$map = self::ensure_document_map_table();
		if ( ! $map['success'] ) {
			return $map;
		}

		return self::ensure_stage_table();
	}

	/**
	 * Create document map table.
	 *
	 * @return array
	 */
	private static function ensure_document_map_table() {
		global $wpdb;
		$table = $wpdb->prefix . self::DOC_MAP_TABLE;

		$sql = "
			CREATE TABLE IF NOT EXISTS {$table} (
				spip_id BIGINT UNSIGNED PRIMARY KEY,
				wp_id BIGINT UNSIGNED NOT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				UNIQUE KEY wp_id (wp_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to create document map table.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Create stage table.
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
				parent_post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				mode VARCHAR(10) NOT NULL,
				extension VARCHAR(10) NOT NULL,
				post_title TEXT NOT NULL,
				post_content TEXT NOT NULL,
				post_date DATETIME NOT NULL,
				fichier TEXT NOT NULL,
				mime_type VARCHAR(100) NOT NULL,
				guid_placeholder TEXT NOT NULL,
				file_marker TEXT NOT NULL,
				hotlink_url TEXT NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to create media staging table.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Build document map with offset-based IDs.
	 *
	 * @return array
	 */
	private static function build_document_map() {
		global $wpdb;

		$offset = self::get_id_offset();
		$liens_table     = self::get_spip_table_name( 'documents_liens' );
		$map_table       = $wpdb->prefix . self::DOC_MAP_TABLE;

		$result = SPIP_Database::execute_sql(
			"SELECT DISTINCT id_document FROM {$liens_table} WHERE objet = 'article'",
			true
		);
		if ( ! $result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read SPIP documents. %s', $result['message'] ),
			);
		}

		if ( empty( $result['rows'] ) ) {
			return array( 'success' => true, 'total' => 0 );
		}

		$doc_ids = array();
		foreach ( $result['rows'] as $row ) {
			if ( isset( $row['id_document'] ) ) {
				$doc_ids[] = (int) $row['id_document'];
			}
		}

		$collision_count = self::count_attachment_collisions( $doc_ids, $offset );
		if ( $collision_count > 0 ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Attachment ID collision detected for %d records with offset %d.', $collision_count, $offset ),
			);
		}

		$insert_result = self::insert_document_map_rows( $map_table, $doc_ids, $offset );
		if ( ! $insert_result['success'] ) {
			return $insert_result;
		}

		return array( 'success' => true, 'total' => count( $doc_ids ) );
	}

	/**
	 * Build staging rows for attachments.
	 *
	 * @return array
	 */
	private static function build_stage() {
		global $wpdb;

		$documents_table = self::get_spip_table_name( 'documents' );
		$liens_table     = self::get_spip_table_name( 'documents_liens' );
		$stage_table     = $wpdb->prefix . self::STAGING_TABLE;
		$offset          = self::get_id_offset();

		if ( $wpdb->query( "DELETE FROM {$stage_table}" ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to clear media staging table. %s', $wpdb->last_error ),
			);
		}

		$mime_expr     = self::build_mime_type_expr();
		$guid_expr     = self::build_guid_placeholder_expr();
		$file_expr     = self::build_marker_path_expr();
		$hotlink_expr  = self::build_hotlink_url_expr( 'd' );

		$primary_parent = "
			(SELECT id_document, MIN(id_objet) AS parent_id
			 FROM {$liens_table}
			 WHERE objet = 'article'
			 GROUP BY id_document)";

		$sql = "
			SELECT DISTINCT
				d.id_document AS spip_id,
				pp.parent_id AS parent_id,
				d.mode AS mode,
				d.extension AS extension,
				COALESCE(d.titre, '') AS post_title,
				COALESCE(d.descriptif, '') AS post_content,
				COALESCE(NULLIF(d.date, '0000-00-00 00:00:00'), NOW()) AS post_date,
				d.fichier AS fichier,
				{$mime_expr} AS mime_type,
				{$guid_expr} AS guid_placeholder,
				{$file_expr} AS file_marker,
				{$hotlink_expr} AS hotlink_url
			FROM {$documents_table} d
			INNER JOIN {$primary_parent} pp ON pp.id_document = d.id_document
		";

		$result = SPIP_Database::execute_sql( $sql, true );
		if ( ! $result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read SPIP documents. %s', $result['message'] ),
			);
		}

		if ( empty( $result['rows'] ) ) {
			return array(
				'success' => true,
				'total'   => 0,
			);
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

				$values[] = $spip_id;
				$values[] = $spip_id + $offset;
				$values[] = isset( $row['parent_id'] ) ? (int) $row['parent_id'] : 0;
				$values[] = isset( $row['mode'] ) ? (string) $row['mode'] : '';
				$values[] = isset( $row['extension'] ) ? (string) $row['extension'] : '';
				$values[] = isset( $row['post_title'] ) ? (string) $row['post_title'] : '';
				$values[] = isset( $row['post_content'] ) ? (string) $row['post_content'] : '';
				$values[] = isset( $row['post_date'] ) ? (string) $row['post_date'] : gmdate( 'Y-m-d H:i:s' );
				$values[] = isset( $row['fichier'] ) ? (string) $row['fichier'] : '';
				$values[] = isset( $row['mime_type'] ) ? (string) $row['mime_type'] : '';
				$values[] = isset( $row['guid_placeholder'] ) ? (string) $row['guid_placeholder'] : '';
				$values[] = isset( $row['file_marker'] ) ? (string) $row['file_marker'] : '';
				$values[] = isset( $row['hotlink_url'] ) ? (string) $row['hotlink_url'] : '';
				$placeholders[] = "(%d,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)";
			}

			if ( empty( $placeholders ) ) {
				continue;
			}

			$insert_sql = "INSERT INTO {$stage_table}
				(spip_id, wp_id, parent_post_id, mode, extension, post_title, post_content, post_date, fichier, mime_type, guid_placeholder, file_marker, hotlink_url)
				VALUES " . implode( ',', $placeholders );

			if ( $wpdb->query( $wpdb->prepare( $insert_sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to populate media staging rows. %s', $wpdb->last_error ),
				);
			}
		}

		return array(
			'success' => true,
			'total'   => $total,
		);
	}

	/**
	 * Build media staging rows in bounded batches.
	 *
	 * @param int $batch_size
	 * @return array
	 */
	private static function build_stage_batch( $batch_size = 1000 ) {
		global $wpdb;

		$documents_table = self::get_spip_table_name( 'documents' );
		$liens_table     = self::get_spip_table_name( 'documents_liens' );
		$stage_table     = $wpdb->prefix . self::STAGING_TABLE;
		$offset          = self::get_id_offset();
		$batch_size      = max( 1, (int) $batch_size );

		$total = (int) SPIP_Redis_Helper::get_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_TOTAL, 0 );
		$row_offset = (int) SPIP_Redis_Helper::get_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_OFFSET, 0 );

		if ( $total <= 0 ) {
			$count_sql = "SELECT COUNT(DISTINCT d.id_document)
				FROM {$documents_table} d
				INNER JOIN {$liens_table} dl ON dl.id_document = d.id_document
				WHERE dl.objet = 'article'";
			$count_result = SPIP_Database::execute_sql( $count_sql, true );
			if ( ! $count_result['success'] ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to count SPIP documents. %s', $count_result['message'] ),
				);
			}

			$total = isset( $count_result['rows'][0] ) ? (int) array_values( $count_result['rows'][0] )[0] : 0;
			SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_TOTAL, $total );

			if ( $wpdb->query( "DELETE FROM {$stage_table}" ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to clear media staging table. %s', $wpdb->last_error ),
				);
			}
		}

		if ( $total <= 0 ) {
			return array(
				'success'   => true,
				'done'      => true,
				'total'     => 0,
				'processed' => 0,
			);
		}

		$mime_expr     = self::build_mime_type_expr();
		$guid_expr     = self::build_guid_placeholder_expr();
		$file_expr     = self::build_marker_path_expr();
		$hotlink_expr  = self::build_hotlink_url_expr( 'd' );
		$primary_parent = "
			(SELECT id_document, MIN(id_objet) AS parent_id
			 FROM {$liens_table}
			 WHERE objet = 'article'
			 GROUP BY id_document)";

		$sql = "
			SELECT DISTINCT
				d.id_document AS spip_id,
				pp.parent_id AS parent_id,
				d.mode AS mode,
				d.extension AS extension,
				COALESCE(d.titre, '') AS post_title,
				COALESCE(d.descriptif, '') AS post_content,
				COALESCE(NULLIF(d.date, '0000-00-00 00:00:00'), NOW()) AS post_date,
				d.fichier AS fichier,
				{$mime_expr} AS mime_type,
				{$guid_expr} AS guid_placeholder,
				{$file_expr} AS file_marker,
				{$hotlink_expr} AS hotlink_url
			FROM {$documents_table} d
			INNER JOIN {$primary_parent} pp ON pp.id_document = d.id_document
			ORDER BY d.id_document ASC
			LIMIT {$batch_size} OFFSET {$row_offset}
		";

		$result = SPIP_Database::execute_sql( $sql, true );
		if ( ! $result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read SPIP documents. %s', $result['message'] ),
			);
		}

		$rows = $result['rows'];
		if ( empty( $rows ) ) {
			SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $total, max( 1, $total ), 'Staging attachments' );
			return array(
				'success'   => true,
				'done'      => true,
				'total'     => $total,
				'processed' => $total,
			);
		}

		$values = array();
		$placeholders = array();
		foreach ( $rows as $row ) {
			$spip_id = isset( $row['spip_id'] ) ? (int) $row['spip_id'] : 0;
			if ( $spip_id <= 0 ) {
				continue;
			}

			$values[] = $spip_id;
			$values[] = $spip_id + $offset;
			$values[] = isset( $row['parent_id'] ) ? (int) $row['parent_id'] : 0;
			$values[] = isset( $row['mode'] ) ? (string) $row['mode'] : '';
			$values[] = isset( $row['extension'] ) ? (string) $row['extension'] : '';
			$values[] = isset( $row['post_title'] ) ? (string) $row['post_title'] : '';
			$values[] = isset( $row['post_content'] ) ? (string) $row['post_content'] : '';
			$values[] = isset( $row['post_date'] ) ? (string) $row['post_date'] : gmdate( 'Y-m-d H:i:s' );
			$values[] = isset( $row['fichier'] ) ? (string) $row['fichier'] : '';
			$values[] = isset( $row['mime_type'] ) ? (string) $row['mime_type'] : '';
			$values[] = isset( $row['guid_placeholder'] ) ? (string) $row['guid_placeholder'] : '';
			$values[] = isset( $row['file_marker'] ) ? (string) $row['file_marker'] : '';
			$values[] = isset( $row['hotlink_url'] ) ? (string) $row['hotlink_url'] : '';
			$placeholders[] = "(%d,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)";
		}

		if ( ! empty( $placeholders ) ) {
			$insert_sql = "INSERT INTO {$stage_table}
				(spip_id, wp_id, parent_post_id, mode, extension, post_title, post_content, post_date, fichier, mime_type, guid_placeholder, file_marker, hotlink_url)
				VALUES " . implode( ',', $placeholders );

			if ( $wpdb->query( $wpdb->prepare( $insert_sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to populate media staging rows. %s', $wpdb->last_error ),
				);
			}
		}

		$row_offset += count( $rows );
		SPIP_Redis_Helper::set_runtime_state( self::ENTITY_TYPE, self::STATE_STAGE_OFFSET, $row_offset );
		SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE, $row_offset, max( 1, $total ), 'Staging attachments' );

		return array(
			'success'   => true,
			'done'      => $row_offset >= $total,
			'total'     => $total,
			'processed' => $row_offset,
		);
	}

	/**
	 * Insert attachments into wp_posts.
	 *
	 * @return array
	 */
	private static function insert_attachments() {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$author_id   = self::get_default_author_id();
		$meta_table  = $wpdb->postmeta;

		$sql = "
			INSERT INTO {$wpdb->posts}
				(ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status,
				comment_status, ping_status, post_name, post_parent, guid, post_type, post_mime_type)
			SELECT
				s.wp_id AS ID,
				{$author_id} AS post_author,
				s.post_date AS post_date,
				COALESCE(CONVERT_TZ(s.post_date, 'Africa/Kigali', 'UTC'), s.post_date) AS post_date_gmt,
				s.post_content AS post_content,
				s.post_title AS post_title,
				'' AS post_excerpt,
				'inherit' AS post_status,
				'closed' AS comment_status,
				'closed' AS ping_status,
				CONCAT('spip-doc-', s.spip_id) AS post_name,
				CASE WHEN pm.meta_id IS NULL THEN 0 ELSE s.parent_post_id END AS post_parent,
				s.guid_placeholder AS guid,
				'attachment' AS post_type,
				s.mime_type AS post_mime_type
			FROM {$stage_table} s
			LEFT JOIN {$meta_table} pm
				ON pm.post_id = s.parent_post_id
				AND pm.meta_key = 'spip_migrated'
				AND pm.meta_value = '1'
			ON DUPLICATE KEY UPDATE
				post_author = VALUES(post_author),
				post_date = VALUES(post_date),
				post_date_gmt = VALUES(post_date_gmt),
				post_content = VALUES(post_content),
				post_title = VALUES(post_title),
				post_parent = VALUES(post_parent),
				guid = VALUES(guid),
				post_mime_type = VALUES(post_mime_type)
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to insert attachments. %s', $wpdb->last_error ),
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Insert attachment meta (migration markers, hotlink marker path).
	 *
	 * @return array
	 */
	private static function insert_attachment_meta() {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$meta_table  = $wpdb->postmeta;

		$keys = array( 'spip_migrated', 'spip_id', 'spip_migration_date', '_wp_attached_file', 'spip_hotlink_url' );
		$key_list = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";

		$delete_sql = "
			DELETE pm FROM {$meta_table} pm
			INNER JOIN {$stage_table} s ON s.wp_id = pm.post_id
			WHERE pm.meta_key IN ({$key_list})
		";
		if ( $wpdb->query( $delete_sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to clear attachment meta. %s', $wpdb->last_error ),
			);
		}

		$insert_base = "INSERT INTO {$meta_table} (post_id, meta_key, meta_value)";

		$queries = array(
			"{$insert_base} SELECT s.wp_id, 'spip_migrated', '1' FROM {$stage_table} s",
			"{$insert_base} SELECT s.wp_id, 'spip_id', s.spip_id FROM {$stage_table} s",
			"{$insert_base} SELECT s.wp_id, 'spip_migration_date', NOW() FROM {$stage_table} s",
			"{$insert_base} SELECT s.wp_id, '_wp_attached_file', s.file_marker FROM {$stage_table} s",
			"{$insert_base} SELECT s.wp_id, 'spip_hotlink_url', s.hotlink_url FROM {$stage_table} s",
		);

		foreach ( $queries as $sql ) {
			if ( $wpdb->query( $sql ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to insert attachment meta. %s', $wpdb->last_error ),
				);
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Set featured images and custom attachment fields.
	 *
	 * @return array
	 */
	private static function link_featured_and_acf() {
		global $wpdb;

		$documents_table = self::get_spip_table_name( 'documents' );
		$liens_table     = self::get_spip_table_name( 'documents_liens' );
		$meta_table      = $wpdb->postmeta;
		$offset          = self::get_id_offset();

		$migrated_posts = $wpdb->get_col(
			"SELECT post_id FROM {$meta_table} WHERE meta_key = 'spip_migrated' AND meta_value = '1'"
		);
		$migrated_lookup = array_fill_keys( array_map( 'intval', $migrated_posts ), true );

		$attachment_ids = $wpdb->get_col(
			"SELECT pm.post_id
			 FROM {$meta_table} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			 WHERE pm.meta_key = 'spip_migrated'
			 AND pm.meta_value = '1'
			 AND p.post_type = 'attachment'"
		);
		$attachment_lookup = array_fill_keys( array_map( 'intval', $attachment_ids ), true );

		$featured_result = SPIP_Database::execute_sql(
			"SELECT dl.id_objet AS post_id, MIN(dl.id_document) AS doc_id
			 FROM {$liens_table} dl
			 INNER JOIN {$documents_table} d ON d.id_document = dl.id_document
			 WHERE dl.objet = 'article'
			 AND d.mode = 'logoon'
			 AND dl.vu = 'non'
			 GROUP BY dl.id_objet",
			true
		);
		if ( ! $featured_result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read featured image links. %s', $featured_result['message'] ),
			);
		}

		$featured_map = array();
		foreach ( $featured_result['rows'] as $row ) {
			$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			$doc_id  = isset( $row['doc_id'] ) ? (int) $row['doc_id'] : 0;
			if ( $post_id <= 0 || $doc_id <= 0 ) {
				continue;
			}
			if ( ! isset( $migrated_lookup[ $post_id ] ) ) {
				continue;
			}
			$attachment_id = $doc_id + $offset;
			if ( ! isset( $attachment_lookup[ $attachment_id ] ) ) {
				continue;
			}
			$featured_map[ $post_id ] = $attachment_id;
		}

		if ( ! empty( $featured_map ) ) {
			$post_ids = array_keys( $featured_map );
			foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
				$id_list = implode( ',', array_map( 'intval', $chunk ) );
				if ( $wpdb->query( "DELETE FROM {$meta_table} WHERE meta_key = '_thumbnail_id' AND post_id IN ({$id_list})" ) === false ) {
					return array(
						'success' => false,
						'message' => sprintf( 'Failed to clear featured image meta. %s', $wpdb->last_error ),
					);
				}
			}

			$rows = array();
			$values = array();
			foreach ( $featured_map as $post_id => $attachment_id ) {
				$values[] = (int) $post_id;
				$values[] = '_thumbnail_id';
				$values[] = (int) $attachment_id;
				$rows[] = "(%d,%s,%d)";
			}

			foreach ( array_chunk( $rows, 500 ) as $index => $chunk_rows ) {
				$chunk_values = array_slice( $values, $index * 1500, count( $chunk_rows ) * 3 );
				$insert_sql = "INSERT INTO {$meta_table} (post_id, meta_key, meta_value) VALUES " . implode( ',', $chunk_rows );
				if ( $wpdb->query( $wpdb->prepare( $insert_sql, $chunk_values ) ) === false ) {
					return array(
						'success' => false,
						'message' => sprintf( 'Failed to insert featured image meta. %s', $wpdb->last_error ),
					);
				}
			}
		}

		$field_map = array(
			'advertisement' => array(
				'meta_key'   => 'ads_image',
			),
			'announcement' => array(
				'meta_key'   => 'file',
			),
			'opinion' => array(
				'meta_key'   => 'contributor_image',
			),
		);

		$pick_result = SPIP_Database::execute_sql(
			"SELECT id_objet AS post_id, MIN(id_document) AS doc_id
			 FROM {$liens_table}
			 WHERE objet = 'article'
			 GROUP BY id_objet",
			true
		);
		if ( ! $pick_result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read document links for custom field mapping. %s', $pick_result['message'] ),
			);
		}

		$doc_by_post = array();
		foreach ( $pick_result['rows'] as $row ) {
			$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			$doc_id  = isset( $row['doc_id'] ) ? (int) $row['doc_id'] : 0;
			if ( $post_id > 0 && $doc_id > 0 ) {
				$doc_by_post[ $post_id ] = $doc_id;
			}
		}

		foreach ( $field_map as $post_type => $config ) {
			$meta_key  = $config['meta_key'];

			$post_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT p.ID
					 FROM {$wpdb->posts} p
					 INNER JOIN {$meta_table} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
					 WHERE p.post_type = %s",
					$post_type
				)
			);

			if ( empty( $post_ids ) ) {
				continue;
			}

			foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
				$id_list = implode( ',', array_map( 'intval', $chunk ) );
				if ( $wpdb->query( "DELETE FROM {$meta_table} WHERE post_id IN ({$id_list}) AND meta_key = '{$meta_key}'" ) === false ) {
					return array(
						'success' => false,
						'message' => sprintf( 'Failed to clear custom field meta for %s. %s', $post_type, $wpdb->last_error ),
					);
				}
			}

			$field_rows = array();
			$field_values = array();

			foreach ( $post_ids as $post_id ) {
				$doc_id = isset( $doc_by_post[ $post_id ] ) ? (int) $doc_by_post[ $post_id ] : 0;
				if ( $doc_id <= 0 ) {
					continue;
				}
				$attachment_id = $doc_id + $offset;
				if ( ! isset( $attachment_lookup[ $attachment_id ] ) ) {
					continue;
				}

				$field_values[] = (int) $post_id;
				$field_values[] = $meta_key;
				$field_values[] = (int) $attachment_id;
				$field_rows[] = "(%d,%s,%d)";
			}

			foreach ( array_chunk( $field_rows, 500 ) as $index => $chunk_rows ) {
				$chunk_values = array_slice( $field_values, $index * 1500, count( $chunk_rows ) * 3 );
				$insert_fields = "INSERT INTO {$meta_table} (post_id, meta_key, meta_value) VALUES " . implode( ',', $chunk_rows );
				if ( $wpdb->query( $wpdb->prepare( $insert_fields, $chunk_values ) ) === false ) {
					return array(
						'success' => false,
						'message' => sprintf( 'Failed to insert custom field meta for %s. %s', $post_type, $wpdb->last_error ),
					);
				}
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Ensure media settings required for hotlinking are present.
	 *
	 * @return array
	 */
	private static function validate_media_settings() {
		$settings = self::get_media_settings();
		if ( empty( $settings['media_base_url'] ) || empty( $settings['image_base_directory'] ) ) {
			return array(
				'success' => false,
				'message' => 'Media Base URL and Image Base Directory must be configured before migrating media.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Flush object cache after SQL-first media inserts.
	 *
	 * @return void
	 */
	private static function flush_object_cache() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
	}

	/**
	 * Build MIME type SQL expression.
	 *
	 * @return string
	 */
	private static function build_mime_type_expr() {
		$map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'svg'  => 'image/svg+xml',
			'pdf'  => 'application/pdf',
			'mp4'  => 'video/mp4',
			'mp3'  => 'audio/mpeg',
		);

		$case = 'CASE';
		foreach ( $map as $ext => $mime ) {
			$case .= " WHEN LOWER(d.extension) = '" . esc_sql( $ext ) . "' THEN '" . esc_sql( $mime ) . "'";
		}
		$case .= " ELSE CONCAT('application/', LOWER(d.extension)) END";

		return $case;
	}

	/**
	 * Build GUID placeholder expression using marker.
	 *
	 * @return string
	 */
	private static function build_guid_placeholder_expr() {
		$marker_path = self::build_marker_path_expr();
		$base = trailingslashit( site_url() ) . 'wp-content/uploads/';
		return "CONCAT(" . self::quote( $base ) . ", {$marker_path})";
	}

	/**
	 * Build marker path expression for _wp_attached_file.
	 *
	 * @return string
	 */
	private static function build_marker_path_expr() {
		$marker = rtrim( self::HOTLINK_MARKER, '/' ) . '/';
		return "CONCAT(" . self::quote( $marker ) . ", TRIM(LEADING '/' FROM d.fichier))";
	}

	/**
	 * Build hotlink URL expression.
	 *
	 * @param string $alias Table alias.
	 * @return string
	 */
	private static function build_hotlink_url_expr( $alias ) {
		$settings = self::get_media_settings();
		$base_url = $settings['media_base_url'];
		$dir      = $settings['image_base_directory'];

		$prefix = rtrim( $base_url, '/' ) . '/' . trim( $dir, '/' ) . '/';

		return "CASE
			WHEN {$alias}.distant = 'oui' OR {$alias}.fichier LIKE 'http%' THEN {$alias}.fichier
			ELSE CONCAT(" . self::quote( $prefix ) . ", TRIM(LEADING '/' FROM {$alias}.fichier))
		END";
	}

	/**
	 * Get media settings.
	 *
	 * @return array
	 */
	private static function get_media_settings() {
		$settings = SPIP_Migrator_Settings::get_settings();
		return array(
			'media_base_url'       => isset( $settings['media_base_url'] ) ? $settings['media_base_url'] : '',
			'image_base_directory' => isset( $settings['image_base_directory'] ) ? $settings['image_base_directory'] : '',
		);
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
	 * Get default author ID.
	 *
	 * @return int
	 */
	private static function get_default_author_id() {
		$default = get_current_user_id();
		if ( $default <= 0 ) {
			$default = 1;
		}
		return (int) $default;
	}

	/**
	 * Quote a string value for SQL.
	 *
	 * @param string $value
	 * @return string
	 */
	private static function quote( $value ) {
		global $wpdb;
		return $wpdb->prepare( '%s', $value );
	}

	/**
	 * Get the ID offset for attachments.
	 *
	 * @return int
	 */
	private static function get_id_offset() {
		return (int) apply_filters( 'spip_media_id_offset', self::DEFAULT_ID_OFFSET );
	}

	/**
	 * Count collisions for offset attachment IDs.
	 *
	 * @param array $doc_ids
	 * @param int   $offset
	 * @return int
	 */
	private static function count_attachment_collisions( array $doc_ids, $offset ) {
		global $wpdb;

		$collisions = 0;
		foreach ( array_chunk( $doc_ids, 1000 ) as $chunk ) {
			$ids = array_map(
				static function( $id ) use ( $offset ) {
					return (int) $id + $offset;
				},
				$chunk
			);
			$id_list = implode( ',', array_map( 'intval', $ids ) );
			$collisions += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN ({$id_list})" );
		}

		return $collisions;
	}

	/**
	 * Insert document map rows in bulk.
	 *
	 * @param string $map_table
	 * @param array  $doc_ids
	 * @param int    $offset
	 * @return array
	 */
	private static function insert_document_map_rows( $map_table, array $doc_ids, $offset ) {
		global $wpdb;

		foreach ( array_chunk( $doc_ids, 500 ) as $chunk ) {
			$values = array();
			$placeholders = array();
			foreach ( $chunk as $spip_id ) {
				$values[] = (int) $spip_id;
				$values[] = (int) $spip_id + $offset;
				$placeholders[] = "(%d,%d)";
			}

			if ( empty( $placeholders ) ) {
				continue;
			}

			$sql = "INSERT IGNORE INTO {$map_table} (spip_id, wp_id) VALUES " . implode( ',', $placeholders );
			if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to populate document map. %s', $wpdb->last_error ),
				);
			}
		}

		return array( 'success' => true );
	}
}
