<?php
/**
 * Post-Migration Fixes
 *
 * Scans for and fixes common issues after SPIP-to-WordPress migration.
 * Moved from includes/class-post-migration-fixes.php.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Post_Migration_Fixes {

	const SCAN_TRANSIENT = 'igihe_migration_scan_results';
	const MEDIA_ID_OFFSET = 2000000000;

	/**
	 * Legacy SPIP meta keys to remove from posts.
	 */
	const LEGACY_META_KEYS = array(
		'surtitre',
		'soustitre',
		'descriptif',
		'ps',
		'nom_site',
		'url_site',
		'contributor_name',
		'contributor_image',
	);

	public static function init() {
		add_action( 'admin_post_igihe_migration_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_igihe_migration_fix_featured', array( __CLASS__, 'handle_fix_featured_images' ) );
		add_action( 'admin_post_igihe_migration_fix_broken_thumbs', array( __CLASS__, 'handle_fix_broken_thumbnails' ) );
		add_action( 'admin_post_igihe_migration_fix_authors', array( __CLASS__, 'handle_fix_missing_authors' ) );
		add_action( 'admin_post_igihe_migration_fix_orphaned', array( __CLASS__, 'handle_fix_orphaned_attachments' ) );
		add_action( 'admin_post_igihe_migration_fix_legacy_meta', array( __CLASS__, 'handle_fix_legacy_meta' ) );
		add_action( 'admin_post_igihe_migration_fix_trashed_parents', array( __CLASS__, 'handle_fix_trashed_parent_attachments' ) );
	}

	/**
	 * Run all scans and store results.
	 */
	public static function handle_scan() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_scan' );

		@set_time_limit( 0 );

		$results = array(
			'missing_featured'    => self::scan_missing_featured_images(),
			'broken_thumbnails'   => self::scan_broken_thumbnails(),
			'missing_authors'     => self::scan_missing_authors(),
			'empty_content'       => self::scan_empty_content(),
			'orphaned_attachments'=> self::scan_orphaned_attachments(),
			'trashed_parents'     => self::scan_trashed_parent_attachments(),
			'legacy_meta'         => self::scan_legacy_meta(),
		);

		set_transient( self::SCAN_TRANSIENT, $results, 3600 );

		wp_safe_redirect( add_query_arg(
			array( 'igihe_scan_complete' => 1 ),
			admin_url( 'admin.php?page=' . Post_Migration::MENU_SLUG )
		) );
		exit;
	}

	/**
	 * Get cached scan results.
	 *
	 * @return array|false
	 */
	public static function get_scan_results() {
		return get_transient( self::SCAN_TRANSIENT );
	}

	// -------------------------------------------------------
	// SCANS
	// -------------------------------------------------------

	/**
	 * Migrated posts with no _thumbnail_id that have a non-inline image in SPIP.
	 */
	private static function scan_missing_featured_images() {
		global $wpdb;

		$missing_in_wp = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_thumbnail_id'
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND pt.meta_value IS NULL"
		);

		$fixable = 0;
		if ( $missing_in_wp > 0 && self::spip_available() ) {
			$fixable = self::count_spip_fixable_featured();
		}

		return array(
			'count'   => $missing_in_wp,
			'fixable' => $fixable,
			'label'   => 'Missing Featured Images',
			'description' => sprintf(
				'%d migrated posts have no featured image. %d can be auto-fixed from SPIP data.',
				$missing_in_wp,
				$fixable
			),
		);
	}

	/**
	 * Posts where _thumbnail_id points to a non-existent attachment.
	 */
	private static function scan_broken_thumbnails() {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_status != 'trash'
			 LEFT JOIN {$wpdb->posts} att ON att.ID = pm.meta_value AND att.post_type = 'attachment'
			 WHERE pm.meta_key = '_thumbnail_id'
			 AND pm.meta_value > 0
			 AND att.ID IS NULL"
		);

		return array(
			'count'   => $count,
			'fixable' => $count,
			'label'   => 'Broken Featured Images',
			'description' => sprintf(
				'%d posts have _thumbnail_id pointing to a non-existent attachment.',
				$count
			),
		);
	}

	/**
	 * Migrated posts with post_author = 0 or pointing to non-existent user.
	 */
	private static function scan_missing_authors() {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->users} u ON u.ID = p.post_author
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND (p.post_author = 0 OR u.ID IS NULL)"
		);

		return array(
			'count'   => $count,
			'fixable' => $count,
			'label'   => 'Missing Post Authors',
			'description' => sprintf(
				'%d migrated posts have no author or point to a non-existent user.',
				$count
			),
		);
	}

	/**
	 * Migrated posts with empty post_content.
	 */
	private static function scan_empty_content() {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND (p.post_content = '' OR p.post_content IS NULL)"
		);

		return array(
			'count'   => $count,
			'fixable' => 0,
			'label'   => 'Empty Post Content',
			'description' => sprintf(
				'%d migrated posts have no content. Review manually.',
				$count
			),
		);
	}

	/**
	 * Migrated attachments whose post_parent points to a non-existent post.
	 */
	private static function scan_orphaned_attachments() {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->posts} a
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = a.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 WHERE a.post_type = 'attachment'
			 AND a.post_parent > 0
			 AND p.ID IS NULL"
		);

		return array(
			'count'   => $count,
			'fixable' => $count,
			'label'   => 'Orphaned Attachments',
			'description' => sprintf(
				'%d migrated attachments reference a non-existent parent post.',
				$count
			),
		);
	}

	/**
	 * Attachments whose post_parent points to a trashed or non-published post.
	 * These cause 401 errors in REST API _embed responses.
	 */
	private static function scan_trashed_parent_attachments() {
		global $wpdb;

		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*)
			 FROM {$wpdb->posts} a
			 INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 WHERE a.post_type = 'attachment'
			 AND a.post_status = 'inherit'
			 AND a.post_parent > 0
			 AND p.post_status IN ('trash', 'draft', 'private', 'auto-draft')"
		);

		return array(
			'count'   => $count,
			'fixable' => $count,
			'label'   => 'Attachments with Trashed/Draft Parents',
			'description' => sprintf(
				'%d attachments have a parent post that is trashed or unpublished. This causes REST API 401 errors for featured images.',
				$count
			),
		);
	}

	/**
	 * Legacy SPIP meta fields that should be cleaned up.
	 */
	private static function scan_legacy_meta() {
		global $wpdb;

		$keys = self::LEGACY_META_KEYS;
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('post', 'opinion')
				 WHERE pm.meta_key IN ({$placeholders})",
				...$keys
			)
		);

		return array(
			'count'   => $count,
			'fixable' => $count,
			'label'   => 'Legacy SPIP Meta Fields',
			'description' => sprintf(
				'%d legacy meta entries (surtitre, soustitre, descriptif, ps, nom_site, url_site, contributor_name, contributor_image) can be removed.',
				$count
			),
		);
	}

	// -------------------------------------------------------
	// FIXES
	// -------------------------------------------------------

	/**
	 * Fix missing featured images using SPIP data.
	 *
	 * Criteria: dl.vu = 'non' AND document is an image type, any mode.
	 * Falls back to first linked image document if no vu='non' candidate.
	 */
	public static function handle_fix_featured_images() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_featured' );

		@set_time_limit( 0 );
		ignore_user_abort( true );

		global $wpdb;

		if ( ! self::spip_available() ) {
			wp_die( esc_html__( 'SPIP database is not configured or unreachable.', 'igihe-core' ) );
		}

		$offset = self::get_media_offset();
		$settings = SPIP_Migrator_Settings::get_settings();
		$prefix   = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		$documents_table = $prefix . 'documents';
		$liens_table     = $prefix . 'documents_liens';

		$image_extensions = "'jpg','jpeg','png','gif','webp','svg','bmp','tiff','tif','ico'";

		// Primary: vu='non' (portfolio/featured image in SPIP)
		$sql_primary = "
			SELECT dl.id_objet AS post_id, MIN(dl.id_document) AS doc_id
			FROM {$liens_table} dl
			INNER JOIN {$documents_table} d ON d.id_document = dl.id_document
			WHERE dl.objet = 'article'
			AND dl.vu = 'non'
			AND LOWER(d.extension) IN ({$image_extensions})
			GROUP BY dl.id_objet
		";

		// Fallback: first linked image document (any vu)
		$sql_fallback = "
			SELECT dl.id_objet AS post_id, MIN(dl.id_document) AS doc_id
			FROM {$liens_table} dl
			INNER JOIN {$documents_table} d ON d.id_document = dl.id_document
			WHERE dl.objet = 'article'
			AND LOWER(d.extension) IN ({$image_extensions})
			GROUP BY dl.id_objet
		";

		$primary_result  = SPIP_Database::execute_sql( $sql_primary, true );
		$fallback_result = SPIP_Database::execute_sql( $sql_fallback, true );

		$spip_map = array();

		// Build fallback map first
		if ( $fallback_result['success'] && ! empty( $fallback_result['rows'] ) ) {
			foreach ( $fallback_result['rows'] as $row ) {
				$pid = (int) $row['post_id'];
				$did = (int) $row['doc_id'];
				if ( $pid > 0 && $did > 0 ) {
					$spip_map[ $pid ] = $did + $offset;
				}
			}
		}

		// Override with primary (vu='non' takes priority)
		if ( $primary_result['success'] && ! empty( $primary_result['rows'] ) ) {
			foreach ( $primary_result['rows'] as $row ) {
				$pid = (int) $row['post_id'];
				$did = (int) $row['doc_id'];
				if ( $pid > 0 && $did > 0 ) {
					$spip_map[ $pid ] = $did + $offset;
				}
			}
		}

		if ( empty( $spip_map ) ) {
			self::redirect_fix_result( 'featured', 0 );
		}

		// Get WP posts missing _thumbnail_id
		$missing_ids = $wpdb->get_col(
			"SELECT DISTINCT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_thumbnail_id'
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND pt.meta_value IS NULL"
		);

		if ( empty( $missing_ids ) ) {
			self::redirect_fix_result( 'featured', 0 );
		}

		// Get valid attachment IDs for verification
		$attachment_ids = $wpdb->get_col(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID >= " . (int) $offset
		);
		$attachment_lookup = array_fill_keys( array_map( 'intval', $attachment_ids ), true );

		$fixed        = 0;
		$values       = array();
		$placeholders = array();

		foreach ( $missing_ids as $wp_post_id ) {
			$wp_post_id = (int) $wp_post_id;
			if ( ! isset( $spip_map[ $wp_post_id ] ) ) {
				continue;
			}
			$attachment_id = $spip_map[ $wp_post_id ];
			if ( ! isset( $attachment_lookup[ $attachment_id ] ) ) {
				continue;
			}
			$values[] = $wp_post_id;
			$values[] = '_thumbnail_id';
			$values[] = $attachment_id;
			$placeholders[] = '(%d,%s,%d)';
			$fixed++;
		}

		if ( ! empty( $placeholders ) ) {
			foreach ( array_chunk( $placeholders, 500 ) as $idx => $chunk ) {
				$chunk_values = array_slice( $values, $idx * 1500, count( $chunk ) * 3 );
				$sql = "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $chunk );
				$wpdb->query( $wpdb->prepare( $sql, $chunk_values ) );
			}
		}

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'featured', $fixed );
	}

	/**
	 * Remove broken _thumbnail_id entries.
	 */
	public static function handle_fix_broken_thumbnails() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_broken_thumbs' );

		global $wpdb;

		$deleted = (int) $wpdb->query(
			"DELETE pm FROM {$wpdb->postmeta} pm
			 LEFT JOIN {$wpdb->posts} att ON att.ID = pm.meta_value AND att.post_type = 'attachment'
			 WHERE pm.meta_key = '_thumbnail_id'
			 AND pm.meta_value > 0
			 AND att.ID IS NULL"
		);

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'broken_thumbs', $deleted );
	}

	/**
	 * Reassign migrated posts with missing authors to default admin.
	 */
	public static function handle_fix_missing_authors() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_authors' );

		global $wpdb;

		$default_author = (int) get_current_user_id();
		if ( $default_author <= 0 ) {
			$default_author = 1;
		}

		$updated = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->users} u ON u.ID = p.post_author
			 SET p.post_author = %d
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND (p.post_author = 0 OR u.ID IS NULL)",
			$default_author
		) );

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'authors', $updated );
	}

	/**
	 * Reset post_parent to 0 for orphaned attachments.
	 */
	public static function handle_fix_orphaned_attachments() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_orphaned' );

		global $wpdb;

		$updated = (int) $wpdb->query(
			"UPDATE {$wpdb->posts} a
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = a.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 SET a.post_parent = 0
			 WHERE a.post_type = 'attachment'
			 AND a.post_parent > 0
			 AND p.ID IS NULL"
		);

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'orphaned', $updated );
	}

	/**
	 * Detach attachments from trashed/draft parent posts by setting post_parent to 0.
	 */
	public static function handle_fix_trashed_parent_attachments() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_trashed_parents' );

		global $wpdb;

		$updated = (int) $wpdb->query(
			"UPDATE {$wpdb->posts} a
			 INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent
			 SET a.post_parent = 0
			 WHERE a.post_type = 'attachment'
			 AND a.post_status = 'inherit'
			 AND a.post_parent > 0
			 AND p.post_status IN ('trash', 'draft', 'private', 'auto-draft')"
		);

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'trashed_parents', $updated );
	}

	/**
	 * Delete all legacy SPIP meta fields from posts and opinions.
	 */
	public static function handle_fix_legacy_meta() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_migration_fix_legacy_meta' );

		@set_time_limit( 0 );
		ignore_user_abort( true );

		global $wpdb;

		$keys         = self::LEGACY_META_KEYS;
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE pm FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type IN ('post', 'opinion')
				 WHERE pm.meta_key IN ({$placeholders})",
				...$keys
			)
		);

		wp_cache_flush();
		delete_transient( self::SCAN_TRANSIENT );
		self::redirect_fix_result( 'legacy_meta', $deleted );
	}

	// -------------------------------------------------------
	// HELPERS
	// -------------------------------------------------------

	private static function spip_available() {
		if ( ! class_exists( '\Igihe_Core_V3\Modules\SPIP_Database' ) ) {
			return false;
		}
		$conn = SPIP_Database::get_connection();
		if ( is_array( $conn ) && isset( $conn['success'] ) && ! $conn['success'] ) {
			return false;
		}
		if ( $conn instanceof \mysqli ) {
			mysqli_close( $conn );
		}
		return true;
	}

	private static function count_spip_fixable_featured() {
		global $wpdb;

		$settings        = SPIP_Migrator_Settings::get_settings();
		$prefix          = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		$liens_table     = $prefix . 'documents_liens';
		$documents_table = $prefix . 'documents';
		$image_extensions = "'jpg','jpeg','png','gif','webp','svg','bmp','tiff','tif','ico'";

		// Get SPIP article IDs that have at least one image document
		$sql = "
			SELECT DISTINCT dl.id_objet AS post_id
			FROM {$liens_table} dl
			INNER JOIN {$documents_table} d ON d.id_document = dl.id_document
			WHERE dl.objet = 'article'
			AND LOWER(d.extension) IN ({$image_extensions})
		";
		$result = SPIP_Database::execute_sql( $sql, true );
		if ( ! $result['success'] || empty( $result['rows'] ) ) {
			return 0;
		}

		$spip_article_ids = array();
		foreach ( $result['rows'] as $row ) {
			$spip_article_ids[] = (int) $row['post_id'];
		}

		// Intersect with WP posts missing featured images
		$missing_ids = $wpdb->get_col(
			"SELECT DISTINCT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated' AND pm.meta_value = '1'
			 LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_thumbnail_id'
			 WHERE p.post_type IN ('post', 'opinion')
			 AND p.post_status != 'trash'
			 AND pt.meta_value IS NULL"
		);

		$missing_set = array_fill_keys( array_map( 'intval', $missing_ids ), true );
		$fixable     = 0;
		foreach ( $spip_article_ids as $id ) {
			if ( isset( $missing_set[ $id ] ) ) {
				$fixable++;
			}
		}

		return $fixable;
	}

	private static function get_media_offset() {
		return (int) apply_filters( 'spip_media_id_offset', self::MEDIA_ID_OFFSET );
	}

	private static function redirect_fix_result( $type, $count ) {
		wp_safe_redirect( add_query_arg(
			array(
				'igihe_fix_type'  => sanitize_key( $type ),
				'igihe_fix_count' => (int) $count,
			),
			admin_url( 'admin.php?page=' . Post_Migration::MENU_SLUG )
		) );
		exit;
	}
}
