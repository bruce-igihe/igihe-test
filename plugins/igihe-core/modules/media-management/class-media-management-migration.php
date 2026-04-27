<?php
/**
 * Media Management migration and rollback runs.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Media_Management_Migration {

	const DB_VERSION         = '1.0.0';
	const OPTION_DB_VERSION  = 'igihe_media_management_db_version';
	const ACTION_NONCE       = 'igihe_media_management_nonce';
	const RUN_TYPE_MIGRATION = 'migration';
	const RUN_TYPE_ROLLBACK  = 'rollback';
	const CRON_HOOK          = 'igihe_media_process_run_cron';
	const CRON_DELAY_SECONDS = 30;

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_create_tables' ) );
		add_action( 'wp_ajax_igihe_media_start_run', array( __CLASS__, 'ajax_start_run' ) );
		add_action( 'wp_ajax_igihe_media_process_run', array( __CLASS__, 'ajax_process_run' ) );
		add_action( 'wp_ajax_igihe_media_start_rollback', array( __CLASS__, 'ajax_start_rollback' ) );
		add_action( 'wp_ajax_igihe_media_get_run_status', array( __CLASS__, 'ajax_get_run_status' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'process_background_run' ) );
	}

	public static function maybe_create_tables() {
		$installed = get_option( self::OPTION_DB_VERSION, '' );
		if ( self::DB_VERSION === $installed ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs_table();
		$items   = self::items_table();

		$sql_runs = "CREATE TABLE {$runs} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			run_type VARCHAR(20) NOT NULL,
			mode VARCHAR(20) NOT NULL,
			status VARCHAR(20) NOT NULL,
			total_items BIGINT UNSIGNED NOT NULL DEFAULT 0,
			processed_items BIGINT UNSIGNED NOT NULL DEFAULT 0,
			success_items BIGINT UNSIGNED NOT NULL DEFAULT 0,
			failed_items BIGINT UNSIGNED NOT NULL DEFAULT 0,
			cursor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			context LONGTEXT NULL,
			message TEXT NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			completed_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY run_type (run_type),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset};";

		$sql_items = "CREATE TABLE {$items} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			run_id BIGINT UNSIGNED NOT NULL,
			attachment_id BIGINT UNSIGNED NOT NULL,
			action VARCHAR(20) NOT NULL,
			status VARCHAR(20) NOT NULL,
			payload LONGTEXT NULL,
			error_message TEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY run_id (run_id),
			KEY attachment_id (attachment_id),
			KEY action (action)
		) {$charset};";

		dbDelta( $sql_runs );
		dbDelta( $sql_items );

		update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
	}

	public static function ajax_start_run() {
		self::guard_ajax();

		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'execute';
		$mode = in_array( $mode, array( 'execute', 'dry-run' ), true ) ? $mode : 'execute';
		$settings = Media_Management_Settings::get_settings();

		if ( 'execute' === $mode ) {
			if ( ! Media_Management_R2::has_required_config( $settings ) ) {
				wp_send_json_error( array( 'message' => 'R2 configuration is incomplete. Save valid endpoint/bucket/credentials first.' ), 400 );
			}
		}

		$manifest = self::build_migration_manifest();
		$total = isset( $manifest['candidate_ids'] ) && is_array( $manifest['candidate_ids'] ) ? count( $manifest['candidate_ids'] ) : 0;
		$run_id = self::create_run(
			array(
				'run_type' => self::RUN_TYPE_MIGRATION,
				'mode'     => $mode,
				'status'   => $total > 0 ? 'running' : 'completed',
				'total_items' => $total,
				'message'  => $total > 0 ? '' : 'No eligible local attachments found.',
				'context'  => wp_json_encode(
					array(
						'created_from'               => 'ajax_start_run',
						'selection_strategy'         => 'filesystem-first',
						'candidate_ids'              => isset( $manifest['candidate_ids'] ) ? array_values( $manifest['candidate_ids'] ) : array(),
						'candidate_file_count'       => isset( $manifest['candidate_file_count'] ) ? (int) $manifest['candidate_file_count'] : 0,
						'duplicate_attachment_match_count' => isset( $manifest['duplicate_attachment_match_count'] ) ? (int) $manifest['duplicate_attachment_match_count'] : 0,
						'local_primary_file_count'   => isset( $manifest['local_primary_file_count'] ) ? (int) $manifest['local_primary_file_count'] : 0,
						'unmatched_local_file_count' => isset( $manifest['unmatched_local_file_count'] ) ? (int) $manifest['unmatched_local_file_count'] : 0,
						'unmatched_local_files'      => isset( $manifest['unmatched_local_files'] ) ? array_values( $manifest['unmatched_local_files'] ) : array(),
						'stale_attachment_count'     => isset( $manifest['stale_attachment_count'] ) ? (int) $manifest['stale_attachment_count'] : 0,
						'stale_attachment_samples'   => isset( $manifest['stale_attachment_samples'] ) ? array_values( $manifest['stale_attachment_samples'] ) : array(),
						'generated_at'               => gmdate( 'c' ),
					)
				),
			)
		);

		if ( ! $run_id ) {
			wp_send_json_error( array( 'message' => 'Failed to create migration run.' ), 500 );
		}

		$run = self::get_run( $run_id );
		if ( $run && 'running' === $run['status'] ) {
			self::schedule_background_run( $run_id, 5 );
		}
		wp_send_json_success( array( 'run' => $run ) );
	}

	public static function ajax_start_rollback() {
		self::guard_ajax();

		$settings = Media_Management_Settings::get_settings();
		if ( empty( $settings['testing_mode'] ) ) {
			wp_send_json_error( array( 'message' => 'Rollback is available only when Testing Mode is enabled.' ), 400 );
		}

		$source_run_id = isset( $_POST['source_run_id'] ) ? absint( wp_unslash( $_POST['source_run_id'] ) ) : 0;
		if ( $source_run_id <= 0 ) {
			$source_run_id = self::get_latest_migration_run_id();
		}

		if ( $source_run_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'No previous migration run found for rollback.' ), 400 );
		}

		$source_run = self::get_run( $source_run_id );
		if ( ! $source_run || self::RUN_TYPE_MIGRATION !== $source_run['run_type'] ) {
			wp_send_json_error( array( 'message' => 'Invalid source run selected for rollback.' ), 400 );
		}
		if ( 'execute' !== $source_run['mode'] ) {
			wp_send_json_error( array( 'message' => 'Dry-run migrations cannot be rolled back because they do not change attachments.' ), 400 );
		}

		$total = self::count_run_items( $source_run_id, 'offload', 'success' );
		$run_id = self::create_run(
			array(
				'run_type'    => self::RUN_TYPE_ROLLBACK,
				'mode'        => 'execute',
				'status'      => $total > 0 ? 'running' : 'completed',
				'total_items' => $total,
				'message'     => $total > 0 ? '' : 'No successful items found in selected run.',
				'context'     => wp_json_encode( array( 'source_run_id' => $source_run_id ) ),
			)
		);

		if ( ! $run_id ) {
			wp_send_json_error( array( 'message' => 'Failed to create rollback run.' ), 500 );
		}

		$run = self::get_run( $run_id );
		if ( $run && 'running' === $run['status'] ) {
			self::schedule_background_run( $run_id, 5 );
		}
		wp_send_json_success( array( 'run' => $run ) );
	}

	public static function ajax_process_run() {
		self::guard_ajax();

		$run_id = isset( $_POST['run_id'] ) ? absint( wp_unslash( $_POST['run_id'] ) ) : 0;
		if ( $run_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Invalid run id.' ), 400 );
		}

		$run = self::get_run( $run_id );
		if ( ! $run ) {
			wp_send_json_error( array( 'message' => 'Run not found.' ), 404 );
		}

		if ( 'running' !== $run['status'] ) {
			wp_send_json_success( array( 'run' => $run, 'done' => true ) );
		}

		self::process_run_batch_with_lock( (int) $run['id'] );

		$updated_run = self::get_run( $run_id );
		if ( $updated_run && 'running' === $updated_run['status'] ) {
			self::schedule_background_run( $run_id );
		}
		wp_send_json_success(
			array(
				'run'  => $updated_run,
				'done' => 'running' !== $updated_run['status'],
			)
		);
	}

	public static function ajax_get_run_status() {
		self::guard_ajax();

		$run_id = isset( $_POST['run_id'] ) ? absint( wp_unslash( $_POST['run_id'] ) ) : 0;
		if ( $run_id <= 0 ) {
			$run_id = self::get_latest_running_run_id();
		}

		if ( $run_id <= 0 ) {
			wp_send_json_success(
				array(
					'run'  => null,
					'done' => true,
				)
			);
		}

		$run = self::get_run( $run_id );
		if ( ! $run ) {
			wp_send_json_error( array( 'message' => 'Run not found.' ), 404 );
		}

		if ( 'running' === $run['status'] ) {
			self::maybe_process_run_from_status_poll( $run );
			$run = self::get_run( $run_id );
			self::schedule_background_run( $run_id, 5 );
		}

		wp_send_json_success(
			array(
				'run'  => $run,
				'done' => 'running' !== $run['status'],
			)
		);
	}

	public static function process_background_run( $run_id = 0 ) {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			$run_id = self::get_latest_running_run_id();
		}

		if ( $run_id <= 0 ) {
			return;
		}

		self::process_run_batch_with_lock( $run_id );
		$updated_run = self::get_run( $run_id );

		if ( $updated_run && 'running' === $updated_run['status'] ) {
			self::schedule_background_run( $run_id );
		}
	}

	private static function process_run_batch_with_lock( $run_id ) {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			return false;
		}

		$lock_key = self::get_run_lock_key( $run_id );
		if ( get_transient( $lock_key ) ) {
			return false;
		}

		set_transient( $lock_key, 1, 5 * MINUTE_IN_SECONDS );

		$run = self::get_run( $run_id );
		if ( $run && 'running' === $run['status'] ) {
			self::process_run_batch( $run );
		}

		delete_transient( $lock_key );
		return true;
	}

	private static function maybe_process_run_from_status_poll( $run ) {
		$run = is_array( $run ) ? $run : array();
		$run_id = ! empty( $run['id'] ) ? (int) $run['id'] : 0;

		if ( $run_id <= 0 || empty( $run['status'] ) || 'running' !== $run['status'] ) {
			return;
		}

		if ( get_transient( self::get_run_lock_key( $run_id ) ) ) {
			return;
		}

		$next_scheduled = wp_next_scheduled( self::CRON_HOOK, array( $run_id ) );
		if ( false !== $next_scheduled && $next_scheduled > time() ) {
			return;
		}

		self::process_run_batch_with_lock( $run_id );
	}

	private static function process_run_batch( $run ) {
		if ( ! is_array( $run ) || empty( $run['id'] ) || 'running' !== $run['status'] ) {
			return;
		}

		$settings   = Media_Management_Settings::get_settings();
		$batch_size = isset( $settings['batch_size'] ) ? (int) $settings['batch_size'] : 20;
		$batch_size = min( 200, max( 5, $batch_size ) );

		if ( self::RUN_TYPE_MIGRATION === $run['run_type'] ) {
			self::process_migration_batch( $run, $batch_size, $settings );
		} elseif ( self::RUN_TYPE_ROLLBACK === $run['run_type'] ) {
			self::process_rollback_batch( $run, $batch_size, $settings );
		}
	}

	private static function schedule_background_run( $run_id, $delay = self::CRON_DELAY_SECONDS ) {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			return;
		}

		if ( wp_next_scheduled( self::CRON_HOOK, array( $run_id ) ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 1, (int) $delay ), self::CRON_HOOK, array( $run_id ) );
	}

	private static function get_run_lock_key( $run_id ) {
		return 'igihe_media_run_lock_' . (int) $run_id;
	}

	public static function get_recent_runs( $limit = 15 ) {
		global $wpdb;
		$limit = max( 1, (int) $limit );
		$runs  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM " . self::runs_table() . ' ORDER BY id DESC LIMIT %d',
				$limit
			),
			ARRAY_A
		);

		return is_array( $runs ) ? array_map( array( __CLASS__, 'normalize_run_row' ), $runs ) : array();
	}

	public static function get_latest_migration_run_id() {
		global $wpdb;

		$run_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM " . self::runs_table() . " WHERE run_type = %s AND mode = %s AND status IN ('completed','running','failed') ORDER BY id DESC LIMIT 1",
				self::RUN_TYPE_MIGRATION,
				'execute'
			)
		);

		return $run_id ? (int) $run_id : 0;
	}

	public static function get_latest_running_run_id() {
		global $wpdb;

		$run_id = $wpdb->get_var(
			"SELECT id FROM " . self::runs_table() . " WHERE status = 'running' ORDER BY id DESC LIMIT 1"
		);

		return $run_id ? (int) $run_id : 0;
	}

	public static function get_background_status( $run_id ) {
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			return array(
				'scheduled' => false,
				'locked'    => false,
			);
		}

		return array(
			'scheduled' => (bool) wp_next_scheduled( self::CRON_HOOK, array( $run_id ) ),
			'locked'    => (bool) get_transient( self::get_run_lock_key( $run_id ) ),
		);
	}

	public static function get_run_item_breakdown( $run_id ) {
		global $wpdb;
		$run_id = (int) $run_id;
		if ( $run_id <= 0 ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT action, status, COUNT(*) AS count
				 FROM " . self::items_table() . '
				 WHERE run_id = %d
				 GROUP BY action, status
				 ORDER BY action ASC, status ASC',
				$run_id
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	public static function get_run_item_samples( $run_id, $status = 'failed', $limit = 10 ) {
		global $wpdb;
		$run_id = (int) $run_id;
		$status = sanitize_key( $status );
		$limit  = max( 1, min( 50, (int) $limit ) );
		if ( $run_id <= 0 || '' === $status ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, attachment_id, action, status, payload, error_message, created_at
				 FROM " . self::items_table() . '
				 WHERE run_id = %d
				   AND status = %s
				 ORDER BY id ASC
				 LIMIT %d',
				$run_id,
				$status,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		foreach ( $rows as &$row ) {
			$payload = ! empty( $row['payload'] ) ? json_decode( (string) $row['payload'], true ) : array();
			$row['payload'] = is_array( $payload ) ? $payload : array();
		}
		unset( $row );

		return $rows;
	}

	private static function process_migration_batch( $run, $batch_size, $settings ) {
		$context = isset( $run['context'] ) && is_array( $run['context'] ) ? $run['context'] : array();
		$uses_manifest_cursor = ! empty( $context['candidate_ids'] ) && is_array( $context['candidate_ids'] );
		$ids = self::get_migration_candidate_ids( $run, $batch_size );
		if ( empty( $ids ) ) {
			self::complete_run( (int) $run['id'], 'Migration completed.' );
			return;
		}

		$processed = 0;
		$success   = 0;
		$failed    = 0;
		$last_id   = $run['cursor_id'];
		$bytes_seen = 0;
		$started_at = microtime( true );
		$max_seconds = isset( $settings['max_request_seconds'] ) ? (int) $settings['max_request_seconds'] : 12;
		$max_seconds = min( 30, max( 5, $max_seconds ) );
		$max_batch_mb = isset( $settings['max_batch_bytes_mb'] ) ? (int) $settings['max_batch_bytes_mb'] : 30;
		$max_batch_bytes = max( 1, $max_batch_mb ) * 1024 * 1024;

		foreach ( $ids as $attachment_id ) {
			if ( $processed > 0 && ( microtime( true ) - $started_at ) >= $max_seconds ) {
				break;
			}

			$attachment_id = (int) $attachment_id;
			$preflight     = Media_Management_R2::preflight_attachment( $attachment_id, $settings );
			$preflight_payload = self::build_preflight_payload( $preflight );

			if ( $processed > 0 && ! empty( $preflight['success'] ) && ( $bytes_seen + (int) $preflight['total_bytes'] ) > $max_batch_bytes ) {
				break;
			}

			$last_id       = $uses_manifest_cursor ? ( (int) $run['cursor_id'] + $processed + 1 ) : $attachment_id;
			++$processed;
			$bytes_seen += ! empty( $preflight['total_bytes'] ) ? (int) $preflight['total_bytes'] : 0;

			if ( 'dry-run' === $run['mode'] ) {
				if ( ! empty( $preflight['success'] ) ) {
					++$success;
					self::insert_item(
						array(
							'run_id'        => $run['id'],
							'attachment_id' => $attachment_id,
							'action'        => 'preflight',
							'status'        => 'success',
							'payload'       => wp_json_encode( $preflight_payload ),
						)
					);
				} else {
					++$failed;
					self::insert_item(
						array(
							'run_id'        => $run['id'],
							'attachment_id' => $attachment_id,
							'action'        => 'preflight',
							'status'        => 'failed',
							'payload'       => wp_json_encode( $preflight_payload ),
							'error_message' => isset( $preflight['message'] ) ? (string) $preflight['message'] : 'Preflight failed',
						)
					);
				}
				continue;
			}

			if ( empty( $preflight['success'] ) ) {
				++$failed;
				self::insert_item(
					array(
						'run_id'        => $run['id'],
						'attachment_id' => $attachment_id,
						'action'        => 'offload',
						'status'        => 'failed',
						'payload'       => wp_json_encode( $preflight_payload ),
						'error_message' => isset( $preflight['message'] ) ? (string) $preflight['message'] : 'Preflight failed',
					)
				);
				continue;
			}

			$offload = Media_Management_R2::offload_attachment( $attachment_id, $settings );
			if ( ! empty( $offload['success'] ) ) {
				++$success;
				self::insert_item(
					array(
						'run_id'        => $run['id'],
						'attachment_id' => $attachment_id,
						'action'        => 'offload',
						'status'        => 'success',
						'payload'       => wp_json_encode(
							array(
								'previous_meta' => isset( $offload['previous_meta'] ) ? $offload['previous_meta'] : array(),
								'uploaded_keys' => isset( $offload['uploaded_keys'] ) ? $offload['uploaded_keys'] : array(),
								'remote_url'    => isset( $offload['remote_url'] ) ? $offload['remote_url'] : '',
								'preflight'     => $preflight_payload,
								'deleted_files' => isset( $offload['deleted_files'] ) ? $offload['deleted_files'] : array(),
								'delete_errors' => isset( $offload['delete_errors'] ) ? $offload['delete_errors'] : array(),
							)
						),
					)
				);
			} else {
				++$failed;
				self::insert_item(
					array(
						'run_id'        => $run['id'],
						'attachment_id' => $attachment_id,
						'action'        => 'offload',
						'status'        => 'failed',
						'payload'       => wp_json_encode( $preflight_payload ),
						'error_message' => isset( $offload['message'] ) ? (string) $offload['message'] : 'Offload failed',
					)
				);
			}
		}

		self::update_run_progress( (int) $run['id'], $processed, $success, $failed, $last_id );

		$updated = self::get_run( (int) $run['id'] );
		if ( $updated['processed_items'] >= $updated['total_items'] ) {
			self::complete_run( (int) $run['id'], 'Migration completed.' );
		}
	}

	private static function build_preflight_payload( $preflight ) {
		$preflight = is_array( $preflight ) ? $preflight : array();
		$files = array();

		foreach ( isset( $preflight['files'] ) && is_array( $preflight['files'] ) ? $preflight['files'] : array() as $file ) {
			$files[] = array(
				'relative_path' => isset( $file['relative_path'] ) ? (string) $file['relative_path'] : '',
				'object_key'    => isset( $file['object_key'] ) ? (string) $file['object_key'] : '',
				'public_url'    => isset( $file['public_url'] ) ? (string) $file['public_url'] : '',
				'size'          => isset( $file['size'] ) ? (int) $file['size'] : 0,
				'exists'        => ! empty( $file['exists'] ),
				'is_primary'    => ! empty( $file['is_primary'] ),
				'content_type'  => isset( $file['content_type'] ) ? (string) $file['content_type'] : '',
			);
		}

		return array(
			'success'          => ! empty( $preflight['success'] ),
			'message'          => isset( $preflight['message'] ) ? (string) $preflight['message'] : '',
			'primary_relative' => isset( $preflight['primary_relative'] ) ? (string) $preflight['primary_relative'] : '',
			'primary_key'      => isset( $preflight['primary_key'] ) ? (string) $preflight['primary_key'] : '',
			'primary_url'      => isset( $preflight['primary_url'] ) ? (string) $preflight['primary_url'] : '',
			'total_bytes'      => isset( $preflight['total_bytes'] ) ? (int) $preflight['total_bytes'] : 0,
			'file_count'       => count( $files ),
			'files'            => $files,
			'warnings'         => isset( $preflight['warnings'] ) && is_array( $preflight['warnings'] ) ? array_values( $preflight['warnings'] ) : array(),
		);
	}

	private static function process_rollback_batch( $run, $batch_size, $settings ) {
		$context       = is_array( $run['context'] ) ? $run['context'] : array();
		$source_run_id = isset( $context['source_run_id'] ) ? (int) $context['source_run_id'] : 0;
		if ( $source_run_id <= 0 ) {
			self::fail_run( (int) $run['id'], 'Rollback run has no source migration run.' );
			return;
		}

		$items = self::get_source_items_for_rollback( $source_run_id, $run['cursor_id'], $batch_size );
		if ( empty( $items ) ) {
			self::complete_run( (int) $run['id'], 'Rollback completed.' );
			return;
		}

		$processed = 0;
		$success   = 0;
		$failed    = 0;
		$last_id   = $run['cursor_id'];

		foreach ( $items as $item ) {
			$processed++;
			$last_id       = (int) $item['id'];
			$attachment_id = (int) $item['attachment_id'];
			$payload       = json_decode( (string) $item['payload'], true );

			$result = Media_Management_R2::rollback_attachment( $attachment_id, is_array( $payload ) ? $payload : array(), $settings );
			if ( ! empty( $result['success'] ) ) {
				$success++;
				self::insert_item(
					array(
						'run_id'        => $run['id'],
						'attachment_id' => $attachment_id,
						'action'        => 'rollback',
						'status'        => 'success',
						'payload'       => '',
					)
				);
			} else {
				$failed++;
				self::insert_item(
					array(
						'run_id'        => $run['id'],
						'attachment_id' => $attachment_id,
						'action'        => 'rollback',
						'status'        => 'failed',
						'payload'       => '',
						'error_message' => isset( $result['message'] ) ? (string) $result['message'] : 'Rollback failed',
					)
				);
			}
		}

		self::update_run_progress( (int) $run['id'], $processed, $success, $failed, $last_id );

		$updated = self::get_run( (int) $run['id'] );
		if ( $updated['processed_items'] >= $updated['total_items'] ) {
			self::complete_run( (int) $run['id'], 'Rollback completed.' );
		}
	}

	private static function get_source_items_for_rollback( $source_run_id, $after_item_id, $limit ) {
		global $wpdb;

		$items = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, attachment_id, payload
				 FROM " . self::items_table() . "
				 WHERE run_id = %d
				   AND action = %s
				   AND status = %s
				   AND id > %d
				 ORDER BY id ASC
				 LIMIT %d",
				$source_run_id,
				'offload',
				'success',
				$after_item_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $items ) ? $items : array();
	}

	private static function build_migration_manifest() {
		$local_files = self::discover_local_upload_files();
		$manifest = array(
			'candidate_ids'              => array(),
			'candidate_file_count'       => 0,
			'duplicate_attachment_match_count' => 0,
			'local_primary_file_count'   => count( $local_files ),
			'unmatched_local_file_count' => 0,
			'unmatched_local_files'      => array(),
			'stale_attachment_count'     => 0,
			'stale_attachment_samples'   => array(),
		);

		if ( empty( $local_files ) ) {
			return $manifest;
		}

		$matched = self::find_attachment_ids_for_local_files( $local_files );
		$matched_files = isset( $matched['matched_files'] ) ? $matched['matched_files'] : array();
		$candidate_ids = isset( $matched['attachment_ids'] ) ? $matched['attachment_ids'] : array();

		$manifest['candidate_ids'] = array_values( array_unique( array_map( 'intval', $candidate_ids ) ) );
		sort( $manifest['candidate_ids'], SORT_NUMERIC );
		$manifest['candidate_file_count'] = count( array_values( array_intersect( $local_files, $matched_files ) ) );
		$manifest['duplicate_attachment_match_count'] = max( 0, count( $manifest['candidate_ids'] ) - $manifest['candidate_file_count'] );

		$unmatched_files = array_values( array_diff( $local_files, $matched_files ) );
		sort( $unmatched_files, SORT_STRING );
		$manifest['unmatched_local_file_count'] = count( $unmatched_files );
		$manifest['unmatched_local_files'] = array_slice( $unmatched_files, 0, 20 );

		$stale = self::find_stale_attachment_references( $matched_files );
		$manifest['stale_attachment_count'] = isset( $stale['count'] ) ? (int) $stale['count'] : 0;
		$manifest['stale_attachment_samples'] = isset( $stale['samples'] ) ? array_values( $stale['samples'] ) : array();

		return $manifest;
	}

	private static function discover_local_upload_files() {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return array();
		}

		$basedir = rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' );
		$years   = glob( $basedir . '/[0-9][0-9][0-9][0-9]', GLOB_ONLYDIR );
		if ( ! is_array( $years ) ) {
			return array();
		}

		$files = array();
		foreach ( $years as $year_dir ) {
			$months = glob( rtrim( (string) $year_dir, '/' ) . '/[0-9][0-9]', GLOB_ONLYDIR );
			if ( ! is_array( $months ) ) {
				continue;
			}

			foreach ( $months as $month_dir ) {
				$entries = @scandir( $month_dir );
				if ( ! is_array( $entries ) ) {
					continue;
				}

				foreach ( $entries as $entry ) {
					if ( '.' === $entry || '..' === $entry ) {
						continue;
					}

					$absolute = rtrim( (string) $month_dir, '/' ) . '/' . $entry;
					if ( ! is_file( $absolute ) ) {
						continue;
					}

					$relative = ltrim( str_replace( $basedir, '', str_replace( '\\', '/', $absolute ) ), '/' );
					if ( preg_match( '#^[0-9]{4}/[0-9]{2}/#', $relative ) ) {
						$files[] = $relative;
					}
				}
			}
		}

		$files = array_values( array_unique( $files ) );
		sort( $files, SORT_STRING );
		return $files;
	}

	private static function find_attachment_ids_for_local_files( $local_files ) {
		global $wpdb;
		$local_files = array_values( array_unique( array_filter( array_map( 'strval', (array) $local_files ) ) ) );
		if ( empty( $local_files ) ) {
			return array(
				'attachment_ids' => array(),
				'matched_files'  => array(),
			);
		}

		$attachment_ids = array();
		$matched_files  = array();
		foreach ( array_chunk( $local_files, 500 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$query = $wpdb->prepare(
				"SELECT DISTINCT p.ID, pm_file.meta_value AS attached_file
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm_file
				   ON pm_file.post_id = p.ID
				  AND pm_file.meta_key = '_wp_attached_file'
				 LEFT JOIN {$wpdb->postmeta} pm_off
				   ON pm_off.post_id = p.ID
				  AND pm_off.meta_key = %s
				 WHERE p.post_type = 'attachment'
				   AND p.post_status <> 'trash'
				   AND pm_file.meta_value IN ($placeholders)
				   AND pm_file.meta_value NOT LIKE 'spip-hotlink/%%'
				   AND (pm_off.meta_value IS NULL OR pm_off.meta_value <> '1')",
				array_merge( array( Media_Management_R2::META_OFFLOADED ), $chunk )
			);

			$rows = $wpdb->get_results( $query, ARRAY_A );
			if ( ! is_array( $rows ) ) {
				continue;
			}

			foreach ( $rows as $row ) {
				$attachment_ids[] = (int) $row['ID'];
				if ( ! empty( $row['attached_file'] ) ) {
					$matched_files[] = (string) $row['attached_file'];
				}
			}
		}

		return array(
			'attachment_ids' => array_values( array_unique( $attachment_ids ) ),
			'matched_files'  => array_values( array_unique( $matched_files ) ),
		);
	}

	private static function find_stale_attachment_references( $matched_files ) {
		global $wpdb;
		$all_rows = $wpdb->get_results(
			"SELECT DISTINCT p.ID, pm_file.meta_value AS attached_file
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm_file
			   ON pm_file.post_id = p.ID
			  AND pm_file.meta_key = '_wp_attached_file'
			 LEFT JOIN {$wpdb->postmeta} pm_off
			   ON pm_off.post_id = p.ID
			  AND pm_off.meta_key = '" . Media_Management_R2::META_OFFLOADED . "'
			 WHERE p.post_type = 'attachment'
			   AND p.post_status <> 'trash'
			   AND pm_file.meta_value <> ''
			   AND pm_file.meta_value NOT LIKE 'spip-hotlink/%'
			   AND (pm_off.meta_value IS NULL OR pm_off.meta_value <> '1')",
			ARRAY_A
		);

		if ( ! is_array( $all_rows ) ) {
			return array( 'count' => 0, 'samples' => array() );
		}

		$matched_lookup = array_fill_keys( array_values( array_unique( array_map( 'strval', (array) $matched_files ) ) ), true );
		$count   = 0;
		$samples = array();

		foreach ( $all_rows as $row ) {
			$file = isset( $row['attached_file'] ) ? (string) $row['attached_file'] : '';
			if ( '' === $file || isset( $matched_lookup[ $file ] ) ) {
				continue;
			}

			++$count;
			if ( count( $samples ) < 20 ) {
				$samples[] = array(
					'attachment_id' => isset( $row['ID'] ) ? (int) $row['ID'] : 0,
					'attached_file' => $file,
				);
			}
		}

		return array(
			'count'   => $count,
			'samples' => $samples,
		);
	}

	private static function count_migration_candidates() {
		$manifest = self::build_migration_manifest();
		return isset( $manifest['candidate_ids'] ) && is_array( $manifest['candidate_ids'] ) ? count( $manifest['candidate_ids'] ) : 0;
	}

	private static function get_migration_candidate_ids( $run, $limit ) {
		$run     = is_array( $run ) ? $run : array();
		$context = isset( $run['context'] ) && is_array( $run['context'] ) ? $run['context'] : array();
		$offset  = isset( $run['cursor_id'] ) ? max( 0, (int) $run['cursor_id'] ) : 0;
		$limit   = max( 1, (int) $limit );

		if ( ! empty( $context['candidate_ids'] ) && is_array( $context['candidate_ids'] ) ) {
			$ids = array_slice( array_values( array_map( 'intval', $context['candidate_ids'] ) ), $offset, $limit );
			return array_values( array_filter( $ids ) );
		}

		global $wpdb;
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm_file
				   ON pm_file.post_id = p.ID
				  AND pm_file.meta_key = '_wp_attached_file'
				 LEFT JOIN {$wpdb->postmeta} pm_off
				   ON pm_off.post_id = p.ID
				  AND pm_off.meta_key = %s
				 WHERE p.post_type = 'attachment'
				   AND p.post_status <> 'trash'
				   AND p.ID > %d
				   AND pm_file.meta_value <> ''
				   AND pm_file.meta_value NOT LIKE 'spip-hotlink/%%'
				   AND (pm_off.meta_value IS NULL OR pm_off.meta_value <> '1')
				 GROUP BY p.ID
				 ORDER BY p.ID ASC
				 LIMIT %d",
				Media_Management_R2::META_OFFLOADED,
				$offset,
				$limit
			)
		);

		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	private static function count_run_items( $run_id, $action, $status ) {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM " . self::items_table() . ' WHERE run_id = %d AND action = %s AND status = %s',
				$run_id,
				$action,
				$status
			)
		);

		return (int) $count;
	}

	private static function create_run( $data ) {
		global $wpdb;

		$defaults = array(
			'run_type'      => self::RUN_TYPE_MIGRATION,
			'mode'          => 'execute',
			'status'        => 'running',
			'total_items'   => 0,
			'processed_items' => 0,
			'success_items' => 0,
			'failed_items'  => 0,
			'cursor_id'     => 0,
			'context'       => '',
			'message'       => '',
			'created_by'    => (int) get_current_user_id(),
			'created_at'    => current_time( 'mysql', true ),
			'updated_at'    => current_time( 'mysql', true ),
			'completed_at'  => null,
		);

		$data = wp_parse_args( $data, $defaults );

		$inserted = $wpdb->insert(
			self::runs_table(),
			array(
				'run_type'      => $data['run_type'],
				'mode'          => $data['mode'],
				'status'        => $data['status'],
				'total_items'   => (int) $data['total_items'],
				'processed_items' => (int) $data['processed_items'],
				'success_items' => (int) $data['success_items'],
				'failed_items'  => (int) $data['failed_items'],
				'cursor_id'     => (int) $data['cursor_id'],
				'context'       => $data['context'],
				'message'       => $data['message'],
				'created_by'    => (int) $data['created_by'],
				'created_at'    => $data['created_at'],
				'updated_at'    => $data['updated_at'],
				'completed_at'  => $data['completed_at'],
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	private static function get_run( $run_id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM " . self::runs_table() . ' WHERE id = %d LIMIT 1',
				$run_id
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return self::normalize_run_row( $row );
	}

	private static function normalize_run_row( $row ) {
		$row['id']              = (int) $row['id'];
		$row['total_items']     = (int) $row['total_items'];
		$row['processed_items'] = (int) $row['processed_items'];
		$row['success_items']   = (int) $row['success_items'];
		$row['failed_items']    = (int) $row['failed_items'];
		$row['cursor_id']       = (int) $row['cursor_id'];
		$row['created_by']      = (int) $row['created_by'];
		$row['progress_pct']    = $row['total_items'] > 0 ? round( ( $row['processed_items'] / $row['total_items'] ) * 100, 2 ) : 100;
		$row['context']         = ! empty( $row['context'] ) ? json_decode( (string) $row['context'], true ) : array();

		if ( ! is_array( $row['context'] ) ) {
			$row['context'] = array();
		}

		return $row;
	}

	private static function update_run_progress( $run_id, $processed_delta, $success_delta, $failed_delta, $cursor_id ) {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE " . self::runs_table() . "
				 SET processed_items = processed_items + %d,
				     success_items = success_items + %d,
				     failed_items = failed_items + %d,
				     cursor_id = %d,
				     updated_at = %s
				 WHERE id = %d",
				(int) $processed_delta,
				(int) $success_delta,
				(int) $failed_delta,
				(int) $cursor_id,
				current_time( 'mysql', true ),
				(int) $run_id
			)
		);
	}

	private static function complete_run( $run_id, $message = '' ) {
		global $wpdb;
		$wpdb->update(
			self::runs_table(),
			array(
				'status'       => 'completed',
				'message'      => $message,
				'updated_at'   => current_time( 'mysql', true ),
				'completed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $run_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	private static function fail_run( $run_id, $message = '' ) {
		global $wpdb;
		$wpdb->update(
			self::runs_table(),
			array(
				'status'       => 'failed',
				'message'      => $message,
				'updated_at'   => current_time( 'mysql', true ),
				'completed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $run_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	private static function insert_item( $data ) {
		global $wpdb;

		$defaults = array(
			'run_id'        => 0,
			'attachment_id' => 0,
			'action'        => 'offload',
			'status'        => 'success',
			'payload'       => '',
			'error_message' => '',
			'created_at'    => current_time( 'mysql', true ),
		);
		$data = wp_parse_args( $data, $defaults );

		$wpdb->insert(
			self::items_table(),
			array(
				'run_id'        => (int) $data['run_id'],
				'attachment_id' => (int) $data['attachment_id'],
				'action'        => (string) $data['action'],
				'status'        => (string) $data['status'],
				'payload'       => (string) $data['payload'],
				'error_message' => (string) $data['error_message'],
				'created_at'    => (string) $data['created_at'],
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	private static function guard_ajax() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ), 403 );
		}

		check_ajax_referer( self::ACTION_NONCE, 'nonce' );
	}

	private static function runs_table() {
		global $wpdb;
		return $wpdb->prefix . 'igihe_media_runs';
	}

	private static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'igihe_media_run_items';
	}
}
