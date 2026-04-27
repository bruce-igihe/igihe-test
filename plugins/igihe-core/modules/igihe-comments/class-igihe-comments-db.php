<?php
/**
 * Igihe Comments — Database layer
 *
 * Manages a separate MySQL database for comments, independent of WordPress.
 * All schema creation, connection handling, and CRUD live here.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Igihe_Comments_DB
 */
class Igihe_Comments_DB {

	/** Default table prefix */
	const DEFAULT_PREFIX = 'igh_cmt_';

	/** Option key for connection settings */
	const OPTION_KEY = 'igihe_comments_db_settings';

	/** @var \mysqli|null */
	private static $connection = null;

	/** @var string|null Last connection error */
	private static $last_error = null;

	// -------------------------------------------------------------------------
	// Connection
	// -------------------------------------------------------------------------

	/**
	 * Return cached connection or open a new one.
	 *
	 * @return \mysqli|false
	 */
	public static function get_connection() {
		if ( self::$connection instanceof \mysqli ) {
			return self::$connection;
		}

		$settings = self::get_settings();
		if ( empty( $settings['host'] ) || empty( $settings['name'] ) || empty( $settings['user'] ) ) {
			self::$last_error = 'Database credentials are not configured.';
			return false;
		}

		$port = ! empty( $settings['port'] ) ? (int) $settings['port'] : 3306;

		$conn = @new \mysqli(
			$settings['host'],
			$settings['user'],
			$settings['password'],
			$settings['name'],
			$port
		);

		if ( $conn->connect_errno ) {
			self::$last_error = $conn->connect_error;
			return false;
		}

		$conn->set_charset( 'utf8mb4' );
		self::$connection = $conn;
		self::$last_error  = null;

		return self::$connection;
	}

	/**
	 * Test a connection using provided credentials (without caching).
	 *
	 * @param array $creds host, port, user, password, name
	 * @return array {ok: bool, message: string}
	 */
	public static function test_connection( array $creds ) {
		$port = ! empty( $creds['port'] ) ? (int) $creds['port'] : 3306;

		$conn = @new \mysqli(
			$creds['host'] ?? '',
			$creds['user'] ?? '',
			$creds['password'] ?? '',
			$creds['name'] ?? '',
			$port
		);

		if ( $conn->connect_errno ) {
			return array( 'ok' => false, 'message' => $conn->connect_error );
		}

		$conn->close();
		return array( 'ok' => true, 'message' => 'Connection successful.' );
	}

	/**
	 * Close the cached connection.
	 */
	public static function close() {
		if ( self::$connection instanceof \mysqli ) {
			self::$connection->close();
			self::$connection = null;
		}
	}

	/**
	 * Return the last connection error string.
	 */
	public static function get_last_error() {
		return self::$last_error;
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	/**
	 * Get stored DB settings.
	 */
	public static function get_settings() {
		$defaults = array(
			'host'     => '',
			'port'     => '3306',
			'name'     => '',
			'user'     => '',
			'password' => '',
			'prefix'   => self::DEFAULT_PREFIX,
		);
		$saved = get_option( self::OPTION_KEY, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Save DB settings (password is stored as-is; wp-config.php-level security assumed).
	 */
	public static function save_settings( array $data ) {
		$current = self::get_settings();
		$password = (string) wp_unslash( $data['password'] ?? '' );

		$settings = array(
			'host'     => sanitize_text_field( wp_unslash( $data['host'] ?? '' ) ),
			'port'     => absint( wp_unslash( $data['port'] ?? 3306 ) ) ?: 3306,
			'name'     => sanitize_text_field( wp_unslash( $data['name'] ?? '' ) ),
			'user'     => sanitize_text_field( wp_unslash( $data['user'] ?? '' ) ),
			'password' => '' !== $password ? $password : (string) ( $current['password'] ?? '' ), // keep existing when blank
			'prefix'   => self::sanitize_prefix( wp_unslash( $data['prefix'] ?? self::DEFAULT_PREFIX ) ),
		);
		update_option( self::OPTION_KEY, $settings );
		// Reset cached connection
		self::close();
	}

	/**
	 * Sanitize a table prefix — alphanumeric + underscore only, must end with _.
	 */
	public static function sanitize_prefix( $prefix ) {
		$prefix = preg_replace( '/[^a-zA-Z0-9_]/', '', (string) $prefix );
		if ( '' === $prefix ) {
			return self::DEFAULT_PREFIX;
		}
		if ( '_' !== substr( $prefix, -1 ) ) {
			$prefix .= '_';
		}
		return $prefix;
	}

	/**
	 * Return the full table name for a given base name.
	 */
	public static function table( $base ) {
		$s = self::get_settings();
		$prefix = $s['prefix'] ?? self::DEFAULT_PREFIX;
		return $prefix . $base;
	}

	// -------------------------------------------------------------------------
	// Schema bootstrap
	// -------------------------------------------------------------------------

	/**
	 * Ensure all tables exist, creating them if necessary.
	 * Returns array of {table => 'ok'|'created'|error_string}.
	 */
	public static function ensure_schema() {
		$conn = self::get_connection();
		if ( ! $conn ) {
			return array( 'error' => self::$last_error );
		}

		$results = array();
		foreach ( self::schema_definitions() as $base => $ddl ) {
			$table = self::table( $base );
			$full_ddl = str_replace( '{TABLE}', $conn->real_escape_string( $table ), $ddl );

			// Check if table exists
			$res = $conn->query( "SHOW TABLES LIKE '" . $conn->real_escape_string( $table ) . "'" );
			if ( $res && $res->num_rows > 0 ) {
				$results[ $base ] = 'ok';
			} else {
				if ( $conn->query( $full_ddl ) ) {
					$results[ $base ] = 'created';
				} else {
					$results[ $base ] = $conn->error;
				}
			}
		}

		return $results;
	}

	/**
	 * Return table status: exists, row count, creation status.
	 */
	public static function table_status() {
		$conn = self::get_connection();
		if ( ! $conn ) {
			return array();
		}

		$status = array();
		foreach ( array_keys( self::schema_definitions() ) as $base ) {
			$table  = self::table( $base );
			$res    = $conn->query( "SHOW TABLES LIKE '" . $conn->real_escape_string( $table ) . "'" );
			$exists = $res && $res->num_rows > 0;

			$count = 0;
			if ( $exists ) {
				$crow = $conn->query( 'SELECT COUNT(*) AS c FROM `' . $table . '`' );
				if ( $crow ) {
					$count = (int) $crow->fetch_object()->c;
				}
			}
			$status[ $base ] = array( 'exists' => $exists, 'count' => $count );
		}

		return $status;
	}

	/**
	 * DDL for each table.  {TABLE} is replaced at runtime.
	 */
	private static function schema_definitions() {
		return array(
			'pages' => "
				CREATE TABLE `{TABLE}` (
					`id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
					`identifier`    VARCHAR(512)    NOT NULL,
					`title`         VARCHAR(512)    NOT NULL DEFAULT '',
					`url`           VARCHAR(1024)   NOT NULL DEFAULT '',
					`comment_count` INT UNSIGNED    NOT NULL DEFAULT 0,
					`is_open`       TINYINT(1)      NOT NULL DEFAULT 1,
					`created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
					`updated_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					UNIQUE KEY `identifier` (`identifier`(255))
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",

			'commenters' => "
				CREATE TABLE `{TABLE}` (
					`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
					`name`       VARCHAR(255)    NOT NULL,
					`email_hash` CHAR(32)        NOT NULL DEFAULT '',
					`website`    VARCHAR(1024)   NOT NULL DEFAULT '',
					`is_trusted` TINYINT(1)      NOT NULL DEFAULT 0,
					`is_banned`  TINYINT(1)      NOT NULL DEFAULT 0,
					`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					KEY `email_hash` (`email_hash`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",

			'comments' => "
				CREATE TABLE `{TABLE}` (
					`id`           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
					`page_id`      BIGINT UNSIGNED  NOT NULL,
					`commenter_id` BIGINT UNSIGNED  NOT NULL,
					`parent_id`    BIGINT UNSIGNED  NOT NULL DEFAULT 0,
					`depth`        TINYINT UNSIGNED NOT NULL DEFAULT 0,
					`content`      TEXT             NOT NULL,
					`content_html` TEXT             NOT NULL,
					`ip_address`   VARCHAR(45)      NOT NULL DEFAULT '',
					`status`       ENUM('pending','approved','spam','trash') NOT NULL DEFAULT 'pending',
					`likes`        INT UNSIGNED     NOT NULL DEFAULT 0,
					`dislikes`     INT UNSIGNED     NOT NULL DEFAULT 0,
					`reports`      INT UNSIGNED     NOT NULL DEFAULT 0,
					`is_sticky`    TINYINT(1)       NOT NULL DEFAULT 0,
					`source`       VARCHAR(64)      NOT NULL DEFAULT 'web',
					`source_id`    BIGINT           NOT NULL DEFAULT 0,
					`created_at`   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
					`updated_at`   DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					KEY `page_status` (`page_id`, `status`),
					KEY `parent_id`   (`parent_id`),
					KEY `source`      (`source`, `source_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",

			'votes' => "
				CREATE TABLE `{TABLE}` (
					`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
					`comment_id` BIGINT UNSIGNED NOT NULL,
					`ip_address` VARCHAR(45)     NOT NULL,
					`vote`       TINYINT         NOT NULL DEFAULT 0,
					`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					UNIQUE KEY `comment_ip` (`comment_id`, `ip_address`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",

			'reports' => "
				CREATE TABLE `{TABLE}` (
					`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
					`comment_id` BIGINT UNSIGNED NOT NULL,
					`ip_address` VARCHAR(45)     NOT NULL,
					`reason`     VARCHAR(255)    NOT NULL DEFAULT '',
					`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
					PRIMARY KEY (`id`),
					UNIQUE KEY `comment_ip` (`comment_id`, `ip_address`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",

			'import_runs' => "
				CREATE TABLE `{TABLE}` (
					`id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
					`source`         VARCHAR(64)     NOT NULL DEFAULT 'commentics',
					`status`         ENUM('running','done','failed') NOT NULL DEFAULT 'running',
					`total`          INT UNSIGNED    NOT NULL DEFAULT 0,
					`imported`       INT UNSIGNED    NOT NULL DEFAULT 0,
					`skipped`        INT UNSIGNED    NOT NULL DEFAULT 0,
					`failed`         INT UNSIGNED    NOT NULL DEFAULT 0,
					`offset_reached` INT UNSIGNED    NOT NULL DEFAULT 0,
					`notes`          TEXT            NOT NULL,
					`started_at`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
					`finished_at`    DATETIME        NULL,
					PRIMARY KEY (`id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
			",
		);
	}

	// -------------------------------------------------------------------------
	// CRUD — pages
	// -------------------------------------------------------------------------

	/**
	 * Get an existing page record by identifier.
	 * Returns page row or false when not found.
	 */
	public static function get_page_by_identifier( $identifier ) {
		$conn = self::get_connection();
		if ( ! $conn ) {
			return false;
		}

		$table = self::table( 'pages' );
		$id_e  = $conn->real_escape_string( $identifier );

		$row = $conn->query( "SELECT * FROM `$table` WHERE `identifier` = '$id_e' LIMIT 1" );
		if ( $row && $row->num_rows > 0 ) {
			return $row->fetch_assoc();
		}

		return false;
	}

	/**
	 * Get or create a page record by identifier.
	 * Returns page row or false.
	 */
	public static function get_or_create_page( $identifier, $title = '', $url = '' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$existing = self::get_page_by_identifier( $identifier );
		if ( $existing ) {
			return $existing;
		}

		$table = self::table( 'pages' );
		$id_e  = $conn->real_escape_string( $identifier );
		$title_e = $conn->real_escape_string( $title );
		$url_e   = $conn->real_escape_string( $url );
		$conn->query( "INSERT INTO `$table` (`identifier`, `title`, `url`) VALUES ('$id_e', '$title_e', '$url_e')" );
		if ( $conn->insert_id ) {
			return array( 'id' => $conn->insert_id, 'identifier' => $identifier, 'title' => $title, 'url' => $url, 'comment_count' => 0, 'is_open' => 1 );
		}
		return false;
	}

	/**
	 * Update cached comment count for a page.
	 */
	public static function refresh_page_count( $page_id ) {
		$conn = self::get_connection();
		if ( ! $conn ) return;

		$pid   = (int) $page_id;
		$tpg   = self::table( 'pages' );
		$tcmt  = self::table( 'comments' );
		$conn->query( "UPDATE `$tpg` SET `comment_count` = (SELECT COUNT(*) FROM `$tcmt` WHERE `page_id` = $pid AND `status` = 'approved') WHERE `id` = $pid" );
	}

	// -------------------------------------------------------------------------
	// CRUD — commenters
	// -------------------------------------------------------------------------

	/**
	 * Get or create a commenter by email hash + name.
	 * Never stores raw email — only MD5 hash.
	 */
	public static function get_or_create_commenter( $name, $email, $website = '' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$hash    = md5( strtolower( trim( $email ) ) );
		$table   = self::table( 'commenters' );
		$hash_e  = $conn->real_escape_string( $hash );
		$name_e  = $conn->real_escape_string( $name );

		$row = $conn->query( "SELECT * FROM `$table` WHERE `email_hash` = '$hash_e' AND `name` = '$name_e' LIMIT 1" );
		if ( $row && $row->num_rows > 0 ) {
			return $row->fetch_assoc();
		}

		$web_e = $conn->real_escape_string( $website );
		$conn->query( "INSERT INTO `$table` (`name`, `email_hash`, `website`) VALUES ('$name_e', '$hash_e', '$web_e')" );
		if ( $conn->insert_id ) {
			return array( 'id' => $conn->insert_id, 'name' => $name, 'email_hash' => $hash, 'website' => $website, 'is_trusted' => 0, 'is_banned' => 0 );
		}
		return false;
	}

	// -------------------------------------------------------------------------
	// CRUD — comments (read)
	// -------------------------------------------------------------------------

	/**
	 * Fetch approved comments for a page, with commenter join.
	 *
	 * @param int    $page_id
	 * @param int    $limit
	 * @param int    $offset
	 * @param string $order  'asc' or 'desc'
	 * @return array
	 */
	public static function get_approved_comments( $page_id, $limit = 50, $offset = 0, $order = 'asc' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return array();

		$pid    = (int) $page_id;
		$limit  = min( (int) $limit, 200 );
		$offset = (int) $offset;
		$order  = ( 'desc' === strtolower( $order ) ) ? 'DESC' : 'ASC';

		$tc  = self::table( 'comments' );
		$tco = self::table( 'commenters' );

		$sql = "
			SELECT c.*, co.`name` AS commenter_name, co.`email_hash`, co.`website`, co.`is_trusted`
			FROM `$tc` c
			JOIN `$tco` co ON co.`id` = c.`commenter_id`
			WHERE c.`page_id` = $pid AND c.`status` = 'approved'
			ORDER BY c.`created_at` $order
			LIMIT $limit OFFSET $offset
		";

		$res = $conn->query( $sql );
		if ( ! $res ) return array();

		$rows = array();
		while ( $row = $res->fetch_assoc() ) {
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Fetch a single comment row with commenter data.
	 */
	public static function get_comment( $comment_id ) {
		$conn = self::get_connection();
		if ( ! $conn ) return null;

		$id  = (int) $comment_id;
		$tc  = self::table( 'comments' );
		$tco = self::table( 'commenters' );

		$sql = "
			SELECT c.*, co.`name` AS commenter_name, co.`email_hash`, co.`website`, co.`is_trusted`, co.`is_banned`
			FROM `$tc` c
			JOIN `$tco` co ON co.`id` = c.`commenter_id`
			WHERE c.`id` = $id LIMIT 1
		";

		$res = $conn->query( $sql );
		if ( ! $res || $res->num_rows === 0 ) return null;
		return $res->fetch_assoc();
	}

	/**
	 * Count comments for a page by status.
	 */
	public static function count_comments( $page_id, $status = 'approved' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return 0;

		$pid    = (int) $page_id;
		$status = $conn->real_escape_string( $status );
		$tc     = self::table( 'comments' );

		$res = $conn->query( "SELECT COUNT(*) AS c FROM `$tc` WHERE `page_id` = $pid AND `status` = '$status'" );
		return $res ? (int) $res->fetch_object()->c : 0;
	}

	/**
	 * Count all pending comments across all pages.
	 */
	public static function count_pending_total() {
		$conn = self::get_connection();
		if ( ! $conn ) return 0;

		$tc  = self::table( 'comments' );
		$res = $conn->query( "SELECT COUNT(*) AS c FROM `$tc` WHERE `status` = 'pending'" );
		return $res ? (int) $res->fetch_object()->c : 0;
	}

	/**
	 * Get global stats: total comments, approved, pending, spam, commenters.
	 */
	public static function get_global_stats() {
		$conn = self::get_connection();
		if ( ! $conn ) return array();

		$tc  = self::table( 'comments' );
		$tco = self::table( 'commenters' );

		$stats = array( 'total' => 0, 'approved' => 0, 'pending' => 0, 'spam' => 0, 'pages' => 0, 'commenters' => 0 );

		$res = $conn->query( "SELECT `status`, COUNT(*) AS c FROM `$tc` GROUP BY `status`" );
		if ( $res ) {
			while ( $row = $res->fetch_assoc() ) {
				$stats[ $row['status'] ] = (int) $row['c'];
				$stats['total'] += (int) $row['c'];
			}
		}

		$res2 = $conn->query( "SELECT COUNT(*) AS c FROM `" . self::table( 'pages' ) . "`" );
		if ( $res2 ) $stats['pages'] = (int) $res2->fetch_object()->c;

		$res3 = $conn->query( "SELECT COUNT(*) AS c FROM `$tco`" );
		if ( $res3 ) $stats['commenters'] = (int) $res3->fetch_object()->c;

		return $stats;
	}

	// -------------------------------------------------------------------------
	// CRUD — comments (write)
	// -------------------------------------------------------------------------

	/**
	 * Insert a new comment.
	 *
	 * @param array $data page_id, commenter_id, parent_id, depth, content, content_html, ip_address, status, source
	 * @return int|false Inserted ID or false
	 */
	public static function insert_comment( array $data ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$tc = self::table( 'comments' );

		$page_id      = (int) ( $data['page_id']      ?? 0 );
		$commenter_id = (int) ( $data['commenter_id'] ?? 0 );
		$parent_id    = (int) ( $data['parent_id']    ?? 0 );
		$depth        = (int) ( $data['depth']        ?? 0 );
		$content      = $conn->real_escape_string( $data['content']      ?? '' );
		$content_html = $conn->real_escape_string( $data['content_html'] ?? '' );
		$ip           = $conn->real_escape_string( $data['ip_address']   ?? '' );
		$status       = $conn->real_escape_string( $data['status']       ?? 'pending' );
		$source       = $conn->real_escape_string( $data['source']       ?? 'web' );
		$source_id    = (int) ( $data['source_id']    ?? 0 );
		$created_at   = isset( $data['created_at'] )
			? "'" . $conn->real_escape_string( $data['created_at'] ) . "'"
			: 'NOW()';

		$sql = "
			INSERT INTO `$tc`
				(`page_id`, `commenter_id`, `parent_id`, `depth`, `content`, `content_html`,
				 `ip_address`, `status`, `source`, `source_id`, `created_at`)
			VALUES
				($page_id, $commenter_id, $parent_id, $depth, '$content', '$content_html',
				 '$ip', '$status', '$source', $source_id, $created_at)
		";

		if ( $conn->query( $sql ) ) {
			return $conn->insert_id;
		}
		return false;
	}

	/**
	 * Update comment status.
	 */
	public static function update_comment_status( $comment_id, $status ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$id      = (int) $comment_id;
		$tc      = self::table( 'comments' );
		$status_e = $conn->real_escape_string( $status );
		return $conn->query( "UPDATE `$tc` SET `status` = '$status_e' WHERE `id` = $id" );
	}

	// -------------------------------------------------------------------------
	// CRUD — votes
	// -------------------------------------------------------------------------

	/**
	 * Record a vote. Returns 'voted', 'changed', 'removed', or 'error'.
	 *
	 * @param int    $comment_id
	 * @param string $ip
	 * @param int    $vote +1 or -1
	 */
	public static function record_vote( $comment_id, $ip, $vote ) {
		$conn = self::get_connection();
		if ( ! $conn ) return 'error';

		$cid    = (int) $comment_id;
		$ip_e   = $conn->real_escape_string( $ip );
		$vote   = $vote > 0 ? 1 : -1;
		$tv     = self::table( 'votes' );
		$tc     = self::table( 'comments' );

		// Check existing
		$existing = $conn->query( "SELECT `id`, `vote` FROM `$tv` WHERE `comment_id` = $cid AND `ip_address` = '$ip_e' LIMIT 1" );
		$action   = 'voted';

		if ( $existing && $existing->num_rows > 0 ) {
			$row = $existing->fetch_assoc();
			if ( (int) $row['vote'] === $vote ) {
				// Same vote — remove (toggle off)
				$conn->query( "DELETE FROM `$tv` WHERE `id` = {$row['id']}" );
				$action = 'removed';
				$vote   = 0; // so delta calculation works
				// Recalculate from scratch
				self::recalculate_votes( $cid );
				return $action;
			}
			$conn->query( "UPDATE `$tv` SET `vote` = $vote WHERE `id` = {$row['id']}" );
			$action = 'changed';
		} else {
			$conn->query( "INSERT INTO `$tv` (`comment_id`, `ip_address`, `vote`) VALUES ($cid, '$ip_e', $vote)" );
		}

		self::recalculate_votes( $cid );
		return $action;
	}

	/**
	 * Recalculate and persist likes/dislikes for a comment.
	 */
	private static function recalculate_votes( $comment_id ) {
		$conn = self::get_connection();
		if ( ! $conn ) return;

		$cid = (int) $comment_id;
		$tv  = self::table( 'votes' );
		$tc  = self::table( 'comments' );

		$conn->query( "
			UPDATE `$tc` SET
				`likes`    = (SELECT COUNT(*) FROM `$tv` WHERE `comment_id` = $cid AND `vote` = 1),
				`dislikes` = (SELECT COUNT(*) FROM `$tv` WHERE `comment_id` = $cid AND `vote` = -1)
			WHERE `id` = $cid
		" );
	}

	// -------------------------------------------------------------------------
	// CRUD — reports
	// -------------------------------------------------------------------------

	/**
	 * Record a report. Returns 'reported' or 'already_reported' or 'error'.
	 */
	public static function record_report( $comment_id, $ip, $reason = '' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return 'error';

		$cid    = (int) $comment_id;
		$ip_e   = $conn->real_escape_string( $ip );
		$reason_e = $conn->real_escape_string( $reason );
		$tr     = self::table( 'reports' );
		$tc     = self::table( 'comments' );

		$existing = $conn->query( "SELECT `id` FROM `$tr` WHERE `comment_id` = $cid AND `ip_address` = '$ip_e' LIMIT 1" );
		if ( $existing && $existing->num_rows > 0 ) {
			return 'already_reported';
		}

		$conn->query( "INSERT INTO `$tr` (`comment_id`, `ip_address`, `reason`) VALUES ($cid, '$ip_e', '$reason_e')" );
		$conn->query( "UPDATE `$tc` SET `reports` = `reports` + 1 WHERE `id` = $cid" );
		return 'reported';
	}

	// -------------------------------------------------------------------------
	// Import run tracking
	// -------------------------------------------------------------------------

	/**
	 * Start an import run, return run ID.
	 */
	public static function start_import_run( $source = 'commentics' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$tir    = self::table( 'import_runs' );
		$source_e = $conn->real_escape_string( $source );
		$conn->query( "INSERT INTO `$tir` (`source`, `status`, `notes`) VALUES ('$source_e', 'running', '')" );
		return $conn->insert_id ?: false;
	}

	/**
	 * Update progress on a run.
	 */
	public static function update_import_run( $run_id, array $fields ) {
		$conn = self::get_connection();
		if ( ! $conn ) return;

		$tir    = self::table( 'import_runs' );
		$id     = (int) $run_id;
		$parts  = array();

		$int_fields = array( 'total', 'imported', 'skipped', 'failed', 'offset_reached' );
		foreach ( $int_fields as $f ) {
			if ( isset( $fields[ $f ] ) ) {
				$parts[] = "`$f` = " . (int) $fields[ $f ];
			}
		}
		if ( isset( $fields['status'] ) ) {
			$s = $conn->real_escape_string( $fields['status'] );
			$parts[] = "`status` = '$s'";
			if ( 'done' === $fields['status'] || 'failed' === $fields['status'] ) {
				$parts[] = '`finished_at` = NOW()';
			}
		}
		if ( isset( $fields['notes'] ) ) {
			$n = $conn->real_escape_string( $fields['notes'] );
			$parts[] = "`notes` = '$n'";
		}

		if ( $parts ) {
			$conn->query( "UPDATE `$tir` SET " . implode( ', ', $parts ) . " WHERE `id` = $id" );
		}
	}

	/**
	 * Get recent import runs.
	 */
	public static function get_import_runs( $limit = 10 ) {
		$conn = self::get_connection();
		if ( ! $conn ) return array();

		$tir  = self::table( 'import_runs' );
		$lim  = (int) $limit;
		$res  = $conn->query( "SELECT * FROM `$tir` ORDER BY `id` DESC LIMIT $lim" );
		if ( ! $res ) return array();

		$rows = array();
		while ( $row = $res->fetch_assoc() ) {
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Check if a source_id was already imported.
	 */
	public static function is_source_id_imported( $source_id, $source = 'commentics_import' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return false;

		$tc     = self::table( 'comments' );
		$sid    = (int) $source_id;
		$src_e  = $conn->real_escape_string( $source );
		$res    = $conn->query( "SELECT `id` FROM `$tc` WHERE `source` = '$src_e' AND `source_id` = $sid LIMIT 1" );
		return $res && $res->num_rows > 0;
	}

	// -------------------------------------------------------------------------
	// Moderation queries
	// -------------------------------------------------------------------------

	/**
	 * Get comments for moderation (paginated).
	 *
	 * @param string $status  'pending', 'approved', 'spam', 'trash'
	 * @param int    $limit
	 * @param int    $offset
	 * @return array
	 */
	public static function get_comments_for_moderation( $status = 'pending', $limit = 50, $offset = 0 ) {
		$conn = self::get_connection();
		if ( ! $conn ) return array();

		$status_e = $conn->real_escape_string( $status );
		$limit    = min( (int) $limit, 200 );
		$offset   = (int) $offset;

		$tc  = self::table( 'comments' );
		$tco = self::table( 'commenters' );
		$tpg = self::table( 'pages' );

		$sql = "
			SELECT c.*, co.`name` AS commenter_name, co.`email_hash`, co.`is_trusted`, co.`is_banned`,
			       p.`identifier` AS page_identifier, p.`title` AS page_title
			FROM `$tc` c
			JOIN `$tco` co ON co.`id` = c.`commenter_id`
			JOIN `$tpg` p  ON p.`id`  = c.`page_id`
			WHERE c.`status` = '$status_e'
			ORDER BY c.`created_at` DESC
			LIMIT $limit OFFSET $offset
		";

		$res  = $conn->query( $sql );
		if ( ! $res ) return array();

		$rows = array();
		while ( $row = $res->fetch_assoc() ) {
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Count comments by status for moderation badge.
	 */
	public static function count_moderation_queue( $status = 'pending' ) {
		$conn = self::get_connection();
		if ( ! $conn ) return 0;

		$status_e = $conn->real_escape_string( $status );
		$tc       = self::table( 'comments' );
		$res      = $conn->query( "SELECT COUNT(*) AS c FROM `$tc` WHERE `status` = '$status_e'" );
		return $res ? (int) $res->fetch_object()->c : 0;
	}
}
