<?php
/**
 * Igihe Comments — Commentics Importer
 *
 * Connects to a Commentics database (any version), auto-detects the schema,
 * and imports approved comments into the Igihe Comments database.
 *
 * Handles both Commentics v1-v2 (name/email on comments row) and v3+
 * (separate users table, likes/dislikes columns).
 *
 * Import is triggered via AJAX in configurable batch sizes so it never
 * times out regardless of comment volume.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Igihe_Comments_Import
 */
class Igihe_Comments_Import {

	/** Option key for Commentics source credentials */
	const OPTION_KEY = 'igihe_commentics_source_settings';

	/** Transient key for active import state */
	const STATE_TRANSIENT = 'igh_cmt_import_state';

	const STATE_TRANSIENT_TTL = 3600; // 1 hour

	/** Default batch size */
	const DEFAULT_BATCH = 200;

	// -------------------------------------------------------------------------
	// Init
	// -------------------------------------------------------------------------

	public static function init() {
		add_action( 'wp_ajax_igihe_comments_test_source',  array( __CLASS__, 'ajax_test_source' ) );
		add_action( 'wp_ajax_igihe_comments_import_start', array( __CLASS__, 'ajax_import_start' ) );
		add_action( 'wp_ajax_igihe_comments_import_batch', array( __CLASS__, 'ajax_import_batch' ) );
		add_action( 'wp_ajax_igihe_comments_import_stop',  array( __CLASS__, 'ajax_import_stop' ) );
		add_action( 'wp_ajax_igihe_comments_import_status', array( __CLASS__, 'ajax_import_status' ) );
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public static function get_source_settings() {
		$defaults = array(
			'host'     => '',
			'port'     => '3306',
			'name'     => '',
			'user'     => '',
			'password' => '',
			'prefix'   => 'cmtx_',
		);
		$saved = get_option( self::OPTION_KEY, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	public static function save_source_settings( array $data ) {
		$current = self::get_source_settings();
		$password = (string) wp_unslash( $data['password'] ?? '' );

		$settings = array(
			'host'     => sanitize_text_field( wp_unslash( $data['host'] ?? '' ) ),
			'port'     => absint( wp_unslash( $data['port'] ?? 3306 ) ) ?: 3306,
			'name'     => sanitize_text_field( wp_unslash( $data['name'] ?? '' ) ),
			'user'     => sanitize_text_field( wp_unslash( $data['user'] ?? '' ) ),
			'password' => '' !== $password ? $password : (string) ( $current['password'] ?? '' ), // keep existing when blank
			'prefix'   => preg_replace( '/[^a-zA-Z0-9_]/', '', wp_unslash( $data['prefix'] ?? 'cmtx_' ) ) ?: 'cmtx_',
		);
		update_option( self::OPTION_KEY, $settings );
	}

	// -------------------------------------------------------------------------
	// AJAX handlers
	// -------------------------------------------------------------------------

	public static function ajax_test_source() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized.' );
		}

		$creds = array(
			'host'     => sanitize_text_field( wp_unslash( $_POST['host'] ?? '' ) ),
			'port'     => absint( wp_unslash( $_POST['port'] ?? 3306 ) ),
			'name'     => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'user'     => sanitize_text_field( wp_unslash( $_POST['user'] ?? '' ) ),
			'password' => (string) wp_unslash( $_POST['password'] ?? '' ),
			'prefix'   => preg_replace( '/[^a-zA-Z0-9_]/', '', wp_unslash( $_POST['prefix'] ?? 'cmtx_' ) ) ?: 'cmtx_',
		);

		$conn = self::open_source_connection( $creds );
		if ( ! $conn ) {
			wp_send_json_error( 'Connection failed.' );
		}

		$schema   = self::detect_schema( $conn, $creds['prefix'] );
		$count    = self::count_source_comments( $conn, $creds['prefix'], $schema );
		$conn->close();

		wp_send_json_success( array(
			'schema'  => $schema,
			'count'   => $count,
			'message' => "Connected. Schema: {$schema}. Approved comments: {$count}.",
		) );
	}

	public static function ajax_import_start() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized.' );
		}

		// Save source settings if posted
		if ( ! empty( $_POST['host'] ) ) {
			self::save_source_settings( array(
				'host'     => sanitize_text_field( wp_unslash( $_POST['host'] ) ),
				'port'     => absint( wp_unslash( $_POST['port'] ?? 3306 ) ),
				'name'     => sanitize_text_field( wp_unslash( $_POST['name'] ) ),
				'user'     => sanitize_text_field( wp_unslash( $_POST['user'] ) ),
				'password' => (string) wp_unslash( $_POST['password'] ?? '' ),
				'prefix'   => sanitize_text_field( wp_unslash( $_POST['prefix'] ?? 'cmtx_' ) ),
			) );
		}

		$batch = max( 10, min( 1000, (int) wp_unslash( $_POST['batch_size'] ?? self::DEFAULT_BATCH ) ) );

		// Verify target DB is ready
		$schema_result = Igihe_Comments_DB::ensure_schema();
		if ( isset( $schema_result['error'] ) ) {
			wp_send_json_error( 'Target DB not ready: ' . $schema_result['error'] );
		}

		// Open source connection
		$settings = self::get_source_settings();
		$conn     = self::open_source_connection( $settings );
		if ( ! $conn ) {
			wp_send_json_error( 'Cannot connect to source Commentics database.' );
		}

		$schema = self::detect_schema( $conn, $settings['prefix'] );
		$total  = self::count_source_comments( $conn, $settings['prefix'], $schema );
		$conn->close();

		// Create import run
		$run_id = Igihe_Comments_DB::start_import_run( 'commentics' );
		if ( ! $run_id ) {
			wp_send_json_error( 'Could not create import run in target DB.' );
		}
		Igihe_Comments_DB::update_import_run( $run_id, array( 'total' => $total ) );

		// Save state transient
		set_transient( self::STATE_TRANSIENT, array(
			'run_id'     => $run_id,
			'schema'     => $schema,
			'offset'     => 0,
			'batch'      => $batch,
			'total'      => $total,
			'imported'   => 0,
			'skipped'    => 0,
			'failed'     => 0,
			'running'    => true,
		), self::STATE_TRANSIENT_TTL );

		wp_send_json_success( array(
			'run_id'  => $run_id,
			'schema'  => $schema,
			'total'   => $total,
			'message' => "Import started. Schema: {$schema}. Total approved comments: {$total}.",
		) );
	}

	public static function ajax_import_batch() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized.' );
		}

		$state = get_transient( self::STATE_TRANSIENT );
		if ( ! $state || empty( $state['running'] ) ) {
			wp_send_json_error( 'No active import. Start an import first.' );
		}

		$settings = self::get_source_settings();
		$conn     = self::open_source_connection( $settings );
		if ( ! $conn ) {
			wp_send_json_error( 'Cannot connect to source database.' );
		}

		$result = self::process_batch( $conn, $settings['prefix'], $state );
		$conn->close();

		// Update state
		$state['offset']   += $state['batch'];
		$state['imported'] += $result['imported'];
		$state['skipped']  += $result['skipped'];
		$state['failed']   += $result['failed'];

		$done = $state['offset'] >= $state['total'];
		if ( $done ) {
			$state['running'] = false;
			Igihe_Comments_DB::update_import_run( $state['run_id'], array(
				'status'         => 'done',
				'imported'       => $state['imported'],
				'skipped'        => $state['skipped'],
				'failed'         => $state['failed'],
				'offset_reached' => $state['offset'],
			) );
		} else {
			Igihe_Comments_DB::update_import_run( $state['run_id'], array(
				'imported'       => $state['imported'],
				'skipped'        => $state['skipped'],
				'failed'         => $state['failed'],
				'offset_reached' => $state['offset'],
			) );
		}

		set_transient( self::STATE_TRANSIENT, $state, self::STATE_TRANSIENT_TTL );

		wp_send_json_success( array(
			'done'       => $done,
			'offset'     => $state['offset'],
			'total'      => $state['total'],
			'imported'   => $state['imported'],
			'skipped'    => $state['skipped'],
			'failed'     => $state['failed'],
			'batch_imported' => $result['imported'],
		) );
	}

	public static function ajax_import_stop() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized.' );
		}

		$state = get_transient( self::STATE_TRANSIENT );
		if ( $state && ! empty( $state['run_id'] ) ) {
			Igihe_Comments_DB::update_import_run( $state['run_id'], array(
				'status'         => 'failed',
				'imported'       => $state['imported'] ?? 0,
				'skipped'        => $state['skipped']  ?? 0,
				'failed'         => $state['failed']   ?? 0,
				'offset_reached' => $state['offset']   ?? 0,
				'notes'          => 'Manually stopped.',
			) );
		}

		delete_transient( self::STATE_TRANSIENT );
		wp_send_json_success( array( 'message' => 'Import stopped.' ) );
	}

	public static function ajax_import_status() {
		check_ajax_referer( 'igihe_comments_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized.' );
		}

		$state = get_transient( self::STATE_TRANSIENT );
		if ( ! $state ) {
			wp_send_json_success( array( 'running' => false ) );
		} else {
			wp_send_json_success( $state );
		}
	}

	// -------------------------------------------------------------------------
	// Core import logic
	// -------------------------------------------------------------------------

	/**
	 * Open a mysqli connection to the source Commentics database.
	 */
	private static function open_source_connection( array $creds ) {
		$port = ! empty( $creds['port'] ) ? (int) $creds['port'] : 3306;
		$conn = @new \mysqli(
			$creds['host']     ?? '',
			$creds['user']     ?? '',
			$creds['password'] ?? '',
			$creds['name']     ?? '',
			$port
		);
		if ( $conn->connect_errno ) {
			return null;
		}
		$conn->set_charset( 'utf8mb4' );
		return $conn;
	}

	/**
	 * Auto-detect Commentics schema version.
	 *
	 * Old (v1-v2): name/email directly on comments, vote_up/vote_down columns
	 * New (v3+):   separate users table, likes/dislikes columns
	 *
	 * @return string 'old' or 'new'
	 */
	public static function detect_schema( \mysqli $conn, $prefix ) {
		$prefix_e = $conn->real_escape_string( $prefix );
		$res = $conn->query( "SHOW TABLES LIKE '{$prefix_e}users'" );
		if ( $res && $res->num_rows > 0 ) {
			return 'new';
		}
		return 'old';
	}

	/**
	 * Count approved source comments.
	 */
	private static function count_source_comments( \mysqli $conn, $prefix, $schema ) {
		$prefix_e = $conn->real_escape_string( $prefix );
		$table    = $prefix_e . 'comments';
		$res      = $conn->query( "SELECT COUNT(*) AS c FROM `$table` WHERE `is_approved` = 1" );
		return $res ? (int) $res->fetch_object()->c : 0;
	}

	/**
	 * Process one batch of source comments.
	 *
	 * @param \mysqli $conn
	 * @param string  $prefix  Commentics table prefix (e.g. cmtx_ or cm_)
	 * @param array   $state   {schema, offset, batch, ...}
	 * @return array {imported, skipped, failed}
	 */
	private static function process_batch( \mysqli $conn, $prefix, array $state ) {
		$schema  = $state['schema'];
		$offset  = (int) $state['offset'];
		$batch   = (int) $state['batch'];
		$prefix_e = $conn->real_escape_string( $prefix );

		$result = array( 'imported' => 0, 'skipped' => 0, 'failed' => 0 );

		if ( 'new' === $schema ) {
			$rows = self::fetch_new_schema( $conn, $prefix_e, $offset, $batch );
		} else {
			$rows = self::fetch_old_schema( $conn, $prefix_e, $offset, $batch );
		}

		// Group by page identifier first so we minimise DB round-trips
		$pages_cache     = array();
		$commenters_cache = array();

		foreach ( $rows as $row ) {
			// Skip duplicates
			if ( Igihe_Comments_DB::is_source_id_imported( $row['source_id'], 'commentics_import' ) ) {
				$result['skipped']++;
				continue;
			}

			// Resolve page
			$identifier = $row['identifier'] ?? '';
			if ( ! isset( $pages_cache[ $identifier ] ) ) {
				$page = Igihe_Comments_DB::get_or_create_page(
					$identifier,
					$row['page_title'] ?? '',
					$row['page_url']   ?? ''
				);
				$pages_cache[ $identifier ] = $page;
			}
			$page = $pages_cache[ $identifier ];
			if ( ! $page ) {
				$result['failed']++;
				continue;
			}

			// Resolve commenter (keyed by name+email_hash)
			$commenter_key = md5( strtolower( trim( $row['email'] ) ) ) . '::' . $row['name'];
			if ( ! isset( $commenters_cache[ $commenter_key ] ) ) {
				$commenter = Igihe_Comments_DB::get_or_create_commenter(
					$row['name'],
					$row['email'],
					$row['website'] ?? ''
				);
				$commenters_cache[ $commenter_key ] = $commenter;
			}
			$commenter = $commenters_cache[ $commenter_key ];
			if ( ! $commenter ) {
				$result['failed']++;
				continue;
			}

			// Render HTML
			$content_html = Igihe_Comments_API::render_comment_html( $row['content'] );

			// Depth from parent nesting (we track parent_id; depth computed later if needed)
			$comment_id = Igihe_Comments_DB::insert_comment( array(
				'page_id'      => $page['id'],
				'commenter_id' => $commenter['id'],
				'parent_id'    => 0, // resolved in post-pass below
				'depth'        => 0,
				'content'      => $row['content'],
				'content_html' => $content_html,
				'ip_address'   => $row['ip'] ?? '',
				'status'       => 'approved',
				'source'       => 'commentics_import',
				'source_id'    => (int) $row['source_id'],
				'created_at'   => $row['created_at'] ?? null,
			) );

			if ( $comment_id ) {
				$result['imported']++;
			} else {
				$result['failed']++;
			}
		}

		// Second pass: resolve parent_id references via source_id mapping
		// (done per-batch to avoid memory pressure)
		self::resolve_parent_ids( $rows );

		return $result;
	}

	/**
	 * Fetch rows from new Commentics schema (v3+: users table, likes/dislikes).
	 */
	private static function fetch_new_schema( \mysqli $conn, $prefix_e, $offset, $batch ) {
		$sql = "
			SELECT
				c.`id`          AS source_id,
				c.`comment`     AS content,
				c.`reply_to`    AS reply_to,
				c.`ip_address`  AS ip,
				c.`date_added`  AS created_at,
				u.`name`        AS name,
				u.`email`       AS email,
				u.`website`     AS website,
				p.`cmtx_identifier` AS identifier,
				p.`name`        AS page_title,
				p.`url`         AS page_url
			FROM `{$prefix_e}comments` c
			LEFT JOIN `{$prefix_e}users`  u ON u.`id`   = c.`subscriber_id`
			LEFT JOIN `{$prefix_e}pages`  p ON p.`id`   = c.`page_id`
			WHERE c.`is_approved` = 1
			ORDER BY c.`id` ASC
			LIMIT $batch OFFSET $offset
		";

		return self::run_fetch( $conn, $sql );
	}

	/**
	 * Fetch rows from old Commentics schema (v1-v2: name/email on comments row).
	 */
	private static function fetch_old_schema( \mysqli $conn, $prefix_e, $offset, $batch ) {
		// Detect column names for the page identifier field (varies by version)
		$pages_table = $prefix_e . 'pages';
		$id_col      = 'url';  // default fallback

		$res = $conn->query( "SHOW COLUMNS FROM `$pages_table` LIKE 'cmtx_identifier'" );
		if ( $res && $res->num_rows > 0 ) {
			$id_col = 'cmtx_identifier';
		} else {
			$res2 = $conn->query( "SHOW COLUMNS FROM `$pages_table` LIKE 'identifier'" );
			if ( $res2 && $res2->num_rows > 0 ) {
				$id_col = 'identifier';
			}
		}

		// Detect timestamp column (dated vs date_added)
		$comments_table = $prefix_e . 'comments';
		$date_col = 'dated';
		$res3 = $conn->query( "SHOW COLUMNS FROM `$comments_table` LIKE 'date_added'" );
		if ( $res3 && $res3->num_rows > 0 ) {
			$date_col = 'date_added';
		}

		// Detect reply column (reply_to vs parent_id)
		$reply_col = '0';
		$res4 = $conn->query( "SHOW COLUMNS FROM `$comments_table` LIKE 'reply_to'" );
		if ( $res4 && $res4->num_rows > 0 ) {
			$reply_col = 'c.`reply_to`';
		}

		$sql = "
			SELECT
				c.`id`           AS source_id,
				c.`comment`      AS content,
				{$reply_col}     AS reply_to,
				c.`ip_address`   AS ip,
				c.`{$date_col}`  AS created_at,
				c.`name`         AS name,
				c.`email`        AS email,
				c.`website`      AS website,
				p.`{$id_col}`    AS identifier,
				p.`name`         AS page_title,
				p.`url`          AS page_url
			FROM `{$comments_table}` c
			LEFT JOIN `{$pages_table}` p ON p.`id` = c.`page_id`
			WHERE c.`is_approved` = 1
			ORDER BY c.`id` ASC
			LIMIT $batch OFFSET $offset
		";

		return self::run_fetch( $conn, $sql );
	}

	/**
	 * Run a SELECT query and return all rows as assoc array.
	 */
	private static function run_fetch( \mysqli $conn, $sql ) {
		$res = $conn->query( $sql );
		if ( ! $res ) return array();

		$rows = array();
		while ( $row = $res->fetch_assoc() ) {
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * After batch insert, resolve parent_id via source_id → igh_cmt ID mapping.
	 *
	 * Commentics stores reply_to as the source comment ID.
	 * We look up the mapped ID and update parent_id + depth.
	 */
	private static function resolve_parent_ids( array $rows ) {
		$conn = Igihe_Comments_DB::get_connection();
		if ( ! $conn ) return;

		$tc = Igihe_Comments_DB::table( 'comments' );

		foreach ( $rows as $row ) {
			$reply_to = (int) ( $row['reply_to'] ?? 0 );
			if ( $reply_to <= 0 ) continue;

			// Find our ID for this source comment
			$our_id_res = $conn->query(
				"SELECT `id` FROM `$tc` WHERE `source` = 'commentics_import' AND `source_id` = {$row['source_id']} LIMIT 1"
			);
			if ( ! $our_id_res || $our_id_res->num_rows === 0 ) continue;
			$our_id = (int) $our_id_res->fetch_object()->id;

			// Find parent's mapped ID
			$parent_res = $conn->query(
				"SELECT `id`, `depth` FROM `$tc` WHERE `source` = 'commentics_import' AND `source_id` = $reply_to LIMIT 1"
			);
			if ( ! $parent_res || $parent_res->num_rows === 0 ) continue;
			$parent_row = $parent_res->fetch_assoc();
			$parent_id  = (int) $parent_row['id'];
			$depth      = min( (int) $parent_row['depth'] + 1, 5 );

			$conn->query( "UPDATE `$tc` SET `parent_id` = $parent_id, `depth` = $depth WHERE `id` = $our_id" );
		}
	}

	// -------------------------------------------------------------------------
	// Import history
	// -------------------------------------------------------------------------

	public static function get_import_history() {
		return Igihe_Comments_DB::get_import_runs( 10 );
	}

	public static function has_active_import() {
		$state = get_transient( self::STATE_TRANSIENT );
		return $state && ! empty( $state['running'] );
	}
}
