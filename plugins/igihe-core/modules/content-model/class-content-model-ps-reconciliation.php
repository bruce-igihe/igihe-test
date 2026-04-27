<?php
/**
 * Content Model: SPIP PS Byline Reconciliation — Taxonomy-Based Approach
 *
 * Imports SPIP ps values as spip_ps_temp taxonomy terms, maps them to byline
 * terms, then applies the mapping to posts.
 *
 * @package Igihe_Core_V3
 */


namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
	}
	
$mb_polyfill_bootstrap = IGIHE_CORE_PATH . '/vendor/symfony/polyfill-mbstring/bootstrap.php';
if ( ! function_exists( 'mb_strtolower' ) && file_exists( $mb_polyfill_bootstrap ) ) {
	require_once $mb_polyfill_bootstrap;
}

trait Content_Model_PS_Reconciliation {

	const TAXONOMY_PS_TEMP    = 'spip_ps_temp';
	const OPTION_PS_IMPORT    = 'igihe_ps_import_state';
	const OPTION_PS_APPLY_LOG = 'igihe_ps_apply_log';
	const PS_IMPORT_BATCH     = 500;

	// -------------------------------------------------------------------------
	// Taxonomy registration
	// -------------------------------------------------------------------------

	public static function init_ps_taxonomy() {
		register_taxonomy(
			self::TAXONOMY_PS_TEMP,
			array( 'post', 'page', 'advertisement', 'advertorial', 'announcement', 'fact-of-the-day', 'opinion' ),
			array(
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => false,
				'show_in_nav_menus'  => false,
				'show_tagcloud'      => false,
				'show_in_rest'       => false,
				'hierarchical'       => false,
				'rewrite'            => false,
				'query_var'          => false,
				'label'              => 'SPIP PS (Temp)',
			)
		);
	}

	// -------------------------------------------------------------------------
	// AJAX: Import from SPIP
	// -------------------------------------------------------------------------

	public static function ajax_ps_import_start() {
		check_ajax_referer( 'igihe_ps_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$conn = self::ps_get_spip_connection();
		if ( is_array( $conn ) ) {
			wp_send_json_error( array( 'message' => isset( $conn['message'] ) ? $conn['message'] : 'SPIP connection failed.' ) );
		}

		$prefix = self::ps_get_spip_prefix();
		$result = mysqli_query( $conn, "SELECT COUNT(*) FROM `{$prefix}articles` WHERE ps != '' AND ps IS NOT NULL" );
		$total  = $result ? (int) mysqli_fetch_row( $result )[0] : 0;
		mysqli_close( $conn );

		if ( $total === 0 ) {
			wp_send_json_error( array( 'message' => 'No SPIP articles with PS found.' ) );
		}

		update_option( self::OPTION_PS_IMPORT, array(
			'status'          => 'running',
			'total'           => $total,
			'processed'       => 0,
			'last_article_id' => 0,
			'started_at'      => current_time( 'mysql' ),
			'completed_at'    => null,
			'error'           => null,
			'terms_created'   => 0,
			'assignments'     => 0,
		), false );

		wp_send_json_success( array( 'total' => $total ) );
	}

	public static function ajax_ps_import_batch() {
		check_ajax_referer( 'igihe_ps_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$state = get_option( self::OPTION_PS_IMPORT, array() );
		if ( empty( $state ) || ( isset( $state['status'] ) && $state['status'] !== 'running' ) ) {
			wp_send_json_error( array( 'message' => 'Import not running.' ) );
		}

		$conn = self::ps_get_spip_connection();
		if ( is_array( $conn ) ) {
			$state['status'] = 'error';
			$state['error']  = isset( $conn['message'] ) ? $conn['message'] : 'SPIP connection failed.';
			update_option( self::OPTION_PS_IMPORT, $state, false );
			wp_send_json_error( array( 'message' => $state['error'] ) );
		}

		global $wpdb;
		$prefix  = self::ps_get_spip_prefix();
		$last_id = (int) ( isset( $state['last_article_id'] ) ? $state['last_article_id'] : 0 );
		$limit   = self::PS_IMPORT_BATCH;

		$sql    = "SELECT id_article, ps FROM `{$prefix}articles` WHERE ps != '' AND ps IS NOT NULL AND id_article > {$last_id} ORDER BY id_article ASC LIMIT {$limit}";
		$result = mysqli_query( $conn, $sql );
		$rows   = array();
		if ( $result ) {
			while ( $row = mysqli_fetch_assoc( $result ) ) {
				$rows[] = $row;
			}
		}
		mysqli_close( $conn );

		if ( empty( $rows ) ) {
			$state['status']       = 'complete';
			$state['completed_at'] = current_time( 'mysql' );
			update_option( self::OPTION_PS_IMPORT, $state, false );
			wp_send_json_success( array(
				'done'      => true,
				'processed' => (int) $state['processed'],
				'total'     => (int) $state['total'],
			) );
		}

		// Bulk-fetch WP post IDs for these article IDs.
		// JOIN wp_posts so we can skip attachments/inherit-status duplicates.
		$article_ids  = array_map( 'intval', array_column( $rows, 'id_article' ) );
		$placeholders = implode( ',', array_fill( 0, count( $article_ids ), '%d' ) );
		$meta_rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value, pm.post_id, p.post_type, p.post_status
				 FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = 'spip_id' AND pm.meta_value IN ({$placeholders})",
				...$article_ids
			),
			ARRAY_A
		);

		// Build spip_id → [ post_ids ], preferring real (non-attachment) posts.
		$article_to_post = array();
		$article_to_post_fallback = array();
		foreach ( $meta_rows as $mr ) {
			$spip_id = (int) $mr['meta_value'];
			$post_id = (int) $mr['post_id'];
			if ( $mr['post_type'] === 'attachment' || $mr['post_status'] === 'inherit' ) {
				$article_to_post_fallback[ $spip_id ][] = $post_id;
			} else {
				$article_to_post[ $spip_id ][] = $post_id;
			}
		}
		// For spip_ids with no real post found, fall back to attachment/inherit.
		foreach ( $article_to_post_fallback as $spip_id => $post_ids ) {
			if ( ! isset( $article_to_post[ $spip_id ] ) ) {
				$article_to_post[ $spip_id ] = $post_ids;
			}
		}

		// Group articles by normalized PS value, assigning all matching WP posts.
		$ps_value_posts = array(); // normalized → array of post_ids
		foreach ( $rows as $row ) {
			$normalized = self::normalize_ps_value( (string) $row['ps'] );
			if ( $normalized === '' ) {
				continue;
			}
			$article_id = (int) $row['id_article'];
			if ( ! isset( $article_to_post[ $article_id ] ) ) {
				continue;
			}
			foreach ( $article_to_post[ $article_id ] as $post_id ) {
				$ps_value_posts[ $normalized ][] = $post_id;
			}
		}

		$max_article_id = max( $article_ids );
		$inserted       = 0;

		if ( ! empty( $ps_value_posts ) ) {
			// Get or create taxonomy terms for each PS value.
			$ttid_map = self::ps_get_or_create_terms( $ps_value_posts );

			// Bulk-insert term relationships.
			$value_rows = array();
			foreach ( $ps_value_posts as $normalized => $post_ids ) {
				if ( ! isset( $ttid_map[ $normalized ] ) ) {
					continue;
				}
				$ttid = (int) $ttid_map[ $normalized ];
				foreach ( $post_ids as $post_id ) {
					$value_rows[] = $wpdb->prepare( '(%d, %d, 0)', $post_id, $ttid );
				}
			}

			if ( ! empty( $value_rows ) ) {
				foreach ( array_chunk( $value_rows, 500 ) as $chunk ) {
					$wpdb->query(
						"INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES "
						. implode( ',', $chunk )
					);
					$inserted += (int) $wpdb->rows_affected;
				}
				wp_update_term_count_now( array_values( $ttid_map ), self::TAXONOMY_PS_TEMP );
			}
		}

		$state['processed']      = (int) $state['processed'] + count( $rows );
		$state['last_article_id'] = $max_article_id;
		$state['assignments']    = (int) $state['assignments'] + $inserted;

		$done = count( $rows ) < $limit;
		if ( $done ) {
			$state['status']       = 'complete';
			$state['completed_at'] = current_time( 'mysql' );
		}
		update_option( self::OPTION_PS_IMPORT, $state, false );

		wp_send_json_success( array(
			'done'      => $done,
			'processed' => (int) $state['processed'],
			'total'     => (int) $state['total'],
		) );
	}

	public static function ajax_ps_import_reset() {
		check_ajax_referer( 'igihe_ps_import', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}
		self::ps_delete_all_temp_data();
		delete_option( self::OPTION_PS_IMPORT );
		delete_option( self::OPTION_PS_APPLY_LOG );
		wp_send_json_success( array( 'message' => 'PS data reset.' ) );
	}

	public static function ajax_ps_search_bylines() {
		check_ajax_referer( 'igihe_ps_byline_search', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions.' ) );
		}

		$query = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$query = trim( (string) $query );

		$args = array(
			'taxonomy'   => self::TAXONOMY_BYLINE,
			'hide_empty' => false,
			'orderby'    => 'count',
			'order'      => 'DESC',
			'number'     => 20,
		);
		if ( $query !== '' ) {
			$args['search'] = $query;
		}

		$terms = get_terms( $args );
		if ( is_wp_error( $terms ) ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$items = array();
		foreach ( $terms as $term ) {
			$items[] = array(
				'id'    => (int) $term->term_id,
				'label' => (string) $term->name,
				'count' => (int) $term->count,
			);
		}

		wp_send_json_success( array( 'items' => $items ) );
	}

	// -------------------------------------------------------------------------
	// Admin-post: Map
	// -------------------------------------------------------------------------

	public static function handle_ps_auto_map() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_auto_map' );

		$count = self::run_ps_auto_map();

		wp_safe_redirect( add_query_arg( array(
			'page'               => self::MENU_SLUG,
			'igihe_ps_auto_mapped' => $count,
		), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_ps_create_missing_bylines() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_create_missing_bylines' );

		$count = self::run_ps_create_missing_bylines();

		wp_safe_redirect( add_query_arg( array(
			'page'                      => self::MENU_SLUG,
			'igihe_ps_created_missing'  => $count,
		), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_ps_save_mappings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_save_mappings' );

		$raw_mappings = isset( $_POST['ps_mappings'] ) && is_array( $_POST['ps_mappings'] )
			? wp_unslash( $_POST['ps_mappings'] )
			: array();
		$raw_new_names = isset( $_POST['ps_new_name'] ) && is_array( $_POST['ps_new_name'] )
			? wp_unslash( $_POST['ps_new_name'] )
			: array();
		$raw_existing_ids = isset( $_POST['ps_existing_id'] ) && is_array( $_POST['ps_existing_id'] )
			? wp_unslash( $_POST['ps_existing_id'] )
			: array();
		$raw_existing_names = isset( $_POST['ps_existing_name'] ) && is_array( $_POST['ps_existing_name'] )
			? wp_unslash( $_POST['ps_existing_name'] )
			: array();

		$saved   = 0;
		$created = 0;

		foreach ( $raw_mappings as $ps_term_id => $value ) {
			$ps_term_id = (int) $ps_term_id;
			$value      = sanitize_text_field( (string) $value );

			if ( $value === '' ) {
				continue;
			}

			if ( $value === 'ignore' ) {
				update_term_meta( $ps_term_id, 'spip_ps_map_status', 'ignored' );
				update_term_meta( $ps_term_id, 'spip_ps_mapped_byline_id', 0 );
				$saved++;
				continue;
			}

			if ( $value === 'new' ) {
				$new_name = isset( $raw_new_names[ $ps_term_id ] )
					? sanitize_text_field( (string) $raw_new_names[ $ps_term_id ] )
					: '';
				if ( $new_name === '' ) {
					continue;
				}
				$result = wp_insert_term( $new_name, self::TAXONOMY_BYLINE );
				if ( is_wp_error( $result ) ) {
					$existing = get_term_by( 'name', $new_name, self::TAXONOMY_BYLINE );
					$byline_term_id = ( $existing && ! is_wp_error( $existing ) ) ? (int) $existing->term_id : 0;
				} else {
					$byline_term_id = (int) $result['term_id'];
					$created++;
				}
				if ( $byline_term_id > 0 ) {
					update_term_meta( $ps_term_id, 'spip_ps_map_status', 'manual' );
					update_term_meta( $ps_term_id, 'spip_ps_mapped_byline_id', $byline_term_id );
					$saved++;
				}
				continue;
			}

			if ( $value === 'existing' ) {
				$byline_term_id = isset( $raw_existing_ids[ $ps_term_id ] )
					? absint( $raw_existing_ids[ $ps_term_id ] )
					: 0;

				if ( $byline_term_id <= 0 && isset( $raw_existing_names[ $ps_term_id ] ) ) {
					$existing_name = sanitize_text_field( (string) $raw_existing_names[ $ps_term_id ] );
					if ( $existing_name !== '' ) {
						$existing = get_term_by( 'name', $existing_name, self::TAXONOMY_BYLINE );
						$byline_term_id = ( $existing && ! is_wp_error( $existing ) ) ? (int) $existing->term_id : 0;
					}
				}

				if ( $byline_term_id > 0 ) {
					$byline_term = get_term( $byline_term_id, self::TAXONOMY_BYLINE );
					if ( $byline_term && ! is_wp_error( $byline_term ) ) {
						update_term_meta( $ps_term_id, 'spip_ps_map_status', 'manual' );
						update_term_meta( $ps_term_id, 'spip_ps_mapped_byline_id', $byline_term_id );
						$saved++;
					}
				}
				continue;
			}

			$byline_term_id = (int) $value;
			if ( $byline_term_id > 0 ) {
				$byline_term = get_term( $byline_term_id, self::TAXONOMY_BYLINE );
				if ( $byline_term && ! is_wp_error( $byline_term ) ) {
					update_term_meta( $ps_term_id, 'spip_ps_map_status', 'manual' );
					update_term_meta( $ps_term_id, 'spip_ps_mapped_byline_id', $byline_term_id );
					$saved++;
				}
			}
		}

		$filter_back = isset( $_POST['ps_map_filter'] ) ? sanitize_key( wp_unslash( $_POST['ps_map_filter'] ) ) : '';
		$page_back   = isset( $_POST['ps_map_page'] ) ? max( 0, (int) wp_unslash( $_POST['ps_map_page'] ) ) : 0;

		wp_safe_redirect( add_query_arg( array_filter( array(
			'page'                    => self::MENU_SLUG,
			'igihe_ps_saved_mappings' => $saved,
			'igihe_ps_created_bylines'=> $created > 0 ? $created : false,
			'ps_map_filter'           => $filter_back !== '' ? $filter_back : false,
			'ps_map_page'             => $page_back > 0 ? $page_back : false,
		), function( $v ) { return $v !== false; } ), admin_url( 'admin.php' ) ) . '#igihe-ps-recon-card' );
		exit;
	}

	// -------------------------------------------------------------------------
	// Admin-post: Apply / Rollback / Cleanup
	// -------------------------------------------------------------------------

	public static function handle_ps_apply() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_apply' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		$result = self::run_ps_apply();

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( array(
				'page'          => self::MENU_SLUG,
				'igihe_ps_error'=> rawurlencode( $result->get_error_message() ),
			), admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array(
			'page'             => self::MENU_SLUG,
			'igihe_ps_applied' => 1,
			'igihe_ps_changed' => (int) $result['changed_posts'],
		), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_ps_rollback() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_rollback' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		$result = self::run_ps_rollback();

		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( array(
				'page'          => self::MENU_SLUG,
				'igihe_ps_error'=> rawurlencode( $result->get_error_message() ),
			), admin_url( 'admin.php' ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array(
			'page'                => self::MENU_SLUG,
			'igihe_ps_rolled_back'=> 1,
			'igihe_ps_restored'   => (int) $result['restored_posts'],
		), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_ps_cleanup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Insufficient permissions.' );
		}
		check_admin_referer( 'igihe_ps_cleanup' );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}

		self::ps_delete_all_temp_data();
		delete_option( self::OPTION_PS_IMPORT );
		delete_option( self::OPTION_PS_APPLY_LOG );

		wp_safe_redirect( add_query_arg( array(
			'page'            => self::MENU_SLUG,
			'igihe_ps_cleaned'=> 1,
		), admin_url( 'admin.php' ) ) );
		exit;
	}

	// -------------------------------------------------------------------------
	// State / stats for admin page
	// -------------------------------------------------------------------------

	public static function get_ps_import_state() {
		$defaults = array(
			'status'          => 'idle',
			'total'           => 0,
			'processed'       => 0,
			'last_article_id' => 0,
			'started_at'      => null,
			'completed_at'    => null,
			'error'           => null,
			'terms_created'   => 0,
			'assignments'     => 0,
		);
		$stored = get_option( self::OPTION_PS_IMPORT, array() );
		return wp_parse_args( is_array( $stored ) ? $stored : array(), $defaults );
	}

	public static function get_ps_mapping_stats() {
		global $wpdb;
		$tax = self::TAXONOMY_PS_TEMP;

		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
			$tax
		) );

		if ( $total === 0 ) {
			return array( 'total' => 0, 'auto' => 0, 'manual' => 0, 'ignored' => 0, 'pending' => 0 );
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT COALESCE(tm.meta_value, 'pending') AS map_status, COUNT(*) AS cnt
			 FROM {$wpdb->term_taxonomy} tt
			 LEFT JOIN {$wpdb->termmeta} tm
			   ON tm.term_id = tt.term_id AND tm.meta_key = 'spip_ps_map_status'
			 WHERE tt.taxonomy = %s
			 GROUP BY map_status",
			$tax
		), ARRAY_A );

		$counts = array( 'auto' => 0, 'manual' => 0, 'ignored' => 0, 'pending' => 0 );
		foreach ( $rows as $row ) {
			$s = (string) $row['map_status'];
			if ( isset( $counts[ $s ] ) ) {
				$counts[ $s ] = (int) $row['cnt'];
			} else {
				$counts['pending'] += (int) $row['cnt'];
			}
		}

		return array_merge( array( 'total' => $total ), $counts );
	}

	public static function get_ps_mapping_terms( $limit = 50, $offset = 0, $status_filter = '' ) {
		global $wpdb;
		$tax        = self::TAXONOMY_PS_TEMP;
		$tax_safe   = esc_sql( $tax );

		// Build an extra WHERE fragment for status filtering.
		$status_fragment = '';
		$extra_args      = array();
		if ( $status_filter === 'pending' ) {
			$status_fragment = " AND (tm_status.meta_value IS NULL OR tm_status.meta_value = 'pending')";
		} elseif ( $status_filter !== '' ) {
			$status_fragment = ' AND tm_status.meta_value = %s';
			$extra_args[]    = $status_filter;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, tt.count,
				        COALESCE(tm_status.meta_value,'pending') AS map_status,
				        COALESCE(tm_byline.meta_value,'0')        AS mapped_byline_id
				 FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt
				   ON tt.term_id = t.term_id AND tt.taxonomy = '{$tax_safe}'
				 LEFT JOIN {$wpdb->termmeta} tm_status
				   ON tm_status.term_id = t.term_id AND tm_status.meta_key = 'spip_ps_map_status'
				 LEFT JOIN {$wpdb->termmeta} tm_byline
				   ON tm_byline.term_id = t.term_id AND tm_byline.meta_key = 'spip_ps_mapped_byline_id'
				 WHERE 1=1{$status_fragment}
				 ORDER BY tt.count DESC, t.name ASC
				 LIMIT %d OFFSET %d",
				...array_merge( $extra_args, array( $limit, $offset ) )
			),
			ARRAY_A
		);

		// Fetch byline names in one go.
		$byline_ids   = array_filter( array_unique( array_map( 'intval', array_column( $rows, 'mapped_byline_id' ) ) ) );
		$byline_names = array();
		if ( ! empty( $byline_ids ) ) {
			foreach ( $byline_ids as $bid ) {
				$term = get_term( $bid, self::TAXONOMY_BYLINE );
				if ( $term && ! is_wp_error( $term ) ) {
					$byline_names[ $bid ] = $term->name;
				}
			}
		}

		foreach ( $rows as &$row ) {
			$bid = (int) $row['mapped_byline_id'];
			$row['mapped_byline_name'] = ( $bid > 0 && isset( $byline_names[ $bid ] ) )
				? $byline_names[ $bid ]
				: '';
		}
		unset( $row );

		return $rows;
	}

	public static function get_ps_apply_preview() {
		global $wpdb;
		$tax        = esc_sql( self::TAXONOMY_PS_TEMP );
		$byline_tax = esc_sql( self::TAXONOMY_BYLINE );

		$mapped_terms = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT t.term_id)
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = '{$tax}'
			 INNER JOIN {$wpdb->termmeta} tm1 ON tm1.term_id = t.term_id
			   AND tm1.meta_key = 'spip_ps_map_status' AND tm1.meta_value IN ('auto','manual')
			 INNER JOIN {$wpdb->termmeta} tm2 ON tm2.term_id = t.term_id
			   AND tm2.meta_key = 'spip_ps_mapped_byline_id' AND CAST(tm2.meta_value AS UNSIGNED) > 0"
		);

		$affected_posts = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT tr.object_id)
			 FROM {$wpdb->term_relationships} tr
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = '{$tax}'
			 INNER JOIN {$wpdb->termmeta} tm1 ON tm1.term_id = tt.term_id
			   AND tm1.meta_key = 'spip_ps_map_status' AND tm1.meta_value IN ('auto','manual')
			 INNER JOIN {$wpdb->termmeta} tm2 ON tm2.term_id = tt.term_id
			   AND tm2.meta_key = 'spip_ps_mapped_byline_id' AND CAST(tm2.meta_value AS UNSIGNED) > 0"
		);

		$apply_log = get_option( self::OPTION_PS_APPLY_LOG, null );

		return array(
			'mapped_terms'   => $mapped_terms,
			'affected_posts' => $affected_posts,
			'has_log'        => ! empty( $apply_log ),
			'log_size'       => is_array( $apply_log ) ? count( $apply_log ) : 0,
		);
	}

	// -------------------------------------------------------------------------
	// Admin page card
	// -------------------------------------------------------------------------

	public static function render_ps_card( $ps_import_state, $ps_mapping_stats, $ps_mapping_terms, $ps_apply_preview ) {
		$import_status  = isset( $ps_import_state['status'] ) ? $ps_import_state['status'] : 'idle';
		$import_total   = (int) ( isset( $ps_import_state['total'] ) ? $ps_import_state['total'] : 0 );
		$import_done    = (int) ( isset( $ps_import_state['processed'] ) ? $ps_import_state['processed'] : 0 );
		$import_started = ! empty( $ps_import_state['started_at'] ) ? (string) $ps_import_state['started_at'] : '';
		$import_finished= ! empty( $ps_import_state['completed_at'] ) ? (string) $ps_import_state['completed_at'] : '';

		$map_total   = (int) ( isset( $ps_mapping_stats['total'] ) ? $ps_mapping_stats['total'] : 0 );
		$map_auto    = (int) ( isset( $ps_mapping_stats['auto'] ) ? $ps_mapping_stats['auto'] : 0 );
		$map_manual  = (int) ( isset( $ps_mapping_stats['manual'] ) ? $ps_mapping_stats['manual'] : 0 );
		$map_ignored = (int) ( isset( $ps_mapping_stats['ignored'] ) ? $ps_mapping_stats['ignored'] : 0 );
		$map_pending = (int) ( isset( $ps_mapping_stats['pending'] ) ? $ps_mapping_stats['pending'] : 0 );

		$apply_mapped   = (int) ( isset( $ps_apply_preview['mapped_terms'] ) ? $ps_apply_preview['mapped_terms'] : 0 );
		$apply_posts    = (int) ( isset( $ps_apply_preview['affected_posts'] ) ? $ps_apply_preview['affected_posts'] : 0 );
		$has_log        = ! empty( $ps_apply_preview['has_log'] );
		$log_size       = (int) ( isset( $ps_apply_preview['log_size'] ) ? $ps_apply_preview['log_size'] : 0 );

		// Determine active step.
		$step = 1;
		if ( $import_status === 'complete' ) {
			$step = ( $map_pending > 0 || $map_total === 0 ) ? 2 : 3;
		}

		// Status filter for mapping table (read from GET for pagination links).
		$map_filter = isset( $_GET['ps_map_filter'] ) ? sanitize_key( wp_unslash( $_GET['ps_map_filter'] ) ) : '';
		$map_page   = max( 0, isset( $_GET['ps_map_page'] ) ? (int) wp_unslash( $_GET['ps_map_page'] ) : 0 );
		$per_page   = 50;

		$admin_url  = admin_url( 'admin.php' );
		$page_slug  = self::MENU_SLUG;
		?>
		<div class="igihe-content-model-card igihe-content-model-card-span-6" id="igihe-ps-recon-card">
			<h2>SPIP PS Byline Reconciliation</h2>

			<?php /* Step indicator */ ?>
			<div class="igihe-ps-steps" role="list" aria-label="<?php esc_attr_e( 'Setup steps', 'igihe-core' ); ?>">
				<div class="igihe-ps-step <?php echo $step === 1 ? 'igihe-ps-step-active' : ( $step > 1 ? 'igihe-ps-step-done' : 'igihe-ps-step-pending' ); ?>"
				     role="listitem"
				     <?php echo $step === 1 ? 'aria-current="step"' : ''; ?>>
					<span class="igihe-ps-step-label">1. Import PS</span>
					<span class="igihe-ps-step-num">from SPIP</span>
				</div>
				<div class="igihe-ps-step <?php echo $step === 2 ? 'igihe-ps-step-active' : ( $step > 2 ? 'igihe-ps-step-done' : 'igihe-ps-step-pending' ); ?>"
				     role="listitem"
				     <?php echo $step === 2 ? 'aria-current="step"' : ''; ?>>
					<span class="igihe-ps-step-label">2. Map</span>
					<span class="igihe-ps-step-num">PS &rarr; Byline</span>
				</div>
				<div class="igihe-ps-step <?php echo $step === 3 ? 'igihe-ps-step-active' : 'igihe-ps-step-pending'; ?>"
				     role="listitem"
				     <?php echo $step === 3 ? 'aria-current="step"' : ''; ?>>
					<span class="igihe-ps-step-label">3. Apply</span>
					<span class="igihe-ps-step-num">to posts</span>
				</div>
			</div>

			<?php /* ---- STEP 1: IMPORT ---- */ ?>
			<h3 class="igihe-ps-step-h3">Step 1 &mdash; Import PS values from SPIP</h3>
			<p class="description">Reads every SPIP article with a non-empty <code>ps</code> field, creates a <code>spip_ps_temp</code> taxonomy term for each distinct value, and links it to the matching WordPress post via <code>spip_id</code> post meta.</p>

			<?php if ( $import_status === 'idle' || $import_status === 'error' ) : ?>
				<?php if ( $import_status === 'error' && ! empty( $ps_import_state['error'] ) ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $ps_import_state['error'] ); ?></p></div>
				<?php endif; ?>
				<button type="button" class="button button-primary" id="igihe-ps-import-start">
					Import PS from SPIP
				</button>
			<?php elseif ( $import_status === 'running' ) : ?>
				<p class="description igihe-ps-running-meta">
					Import in progress: <?php echo esc_html( number_format( $import_done ) ); ?> / <?php echo esc_html( number_format( $import_total ) ); ?> articles processed.
				</p>
				<button type="button" class="button button-primary" id="igihe-ps-import-start">
					Resume Import
				</button>
			<?php else : /* complete */ ?>
				<p>
					<strong class="igihe-ps-import-complete">&#10003; Import complete.</strong>
					<?php if ( $import_started ) : ?>
						Started: <?php echo esc_html( $import_started ); ?>.
					<?php endif; ?>
					<?php if ( $import_finished ) : ?>
						Finished: <?php echo esc_html( $import_finished ); ?>.
					<?php endif; ?>
					<?php echo esc_html( number_format( $import_done ) ); ?> articles processed,
					<?php echo esc_html( number_format( (int) $ps_import_state['assignments'] ) ); ?> post assignments created,
					<strong><?php echo esc_html( number_format( $map_total ) ); ?></strong> distinct PS terms.
				</p>
			<?php endif; ?>

			<div id="igihe-ps-import-progress-wrap" class="igihe-ps-import-progress-wrap">
				<div class="igihe-ps-import-progress-bar-outer">
					<div class="igihe-ps-import-progress-bar-inner"
					     id="igihe-ps-import-bar"
					     role="progressbar"
					     aria-valuenow="0"
					     aria-valuemin="0"
					     aria-valuemax="100"
					     aria-label="<?php esc_attr_e( 'Import progress', 'igihe-core' ); ?>"
					     style="width:0%"></div>
				</div>
				<p class="description" id="igihe-ps-import-label" role="status" aria-live="polite">Starting&hellip;</p>
			</div>

			<?php if ( $import_status !== 'idle' ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
				      class="igihe-ps-reset-form"
				      data-confirm="<?php esc_attr_e( 'This will delete all imported PS data, mappings, and the apply log. Are you sure?', 'igihe-core' ); ?>">
					<?php wp_nonce_field( 'igihe_ps_cleanup' ); ?>
					<input type="hidden" name="action" value="igihe_ps_cleanup" />
					<button type="submit" class="button button-secondary button-small">Reset &amp; Start Over</button>
				</form>
			<?php endif; ?>

			<hr class="igihe-ps-section-divider" />

			<?php /* ---- STEP 2: MAP ---- */ ?>
			<h3 class="igihe-ps-step-h3">Step 2 &mdash; Map PS values to Byline terms</h3>

			<?php if ( $import_status !== 'complete' ) : ?>
				<p class="description">Complete Step 1 first.</p>
			<?php elseif ( $map_total === 0 ) : ?>
				<p class="description">No PS terms found. Try re-running the import.</p>
			<?php else : ?>
				<p class="description">
					<strong><?php echo esc_html( number_format( $map_total ) ); ?></strong> distinct PS terms &mdash;
					<span class="igihe-ps-status-auto"><?php echo esc_html( $map_auto ); ?> auto-mapped</span>,
					<span class="igihe-ps-status-manual"><?php echo esc_html( $map_manual ); ?> manual</span>,
					<span class="igihe-ps-status-ignored"><?php echo esc_html( $map_ignored ); ?> ignored</span>,
					<span class="igihe-ps-status-pending"><?php echo esc_html( $map_pending ); ?> pending</span>.
				</p>

				<?php if ( $map_pending > 0 ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-ps-inline-block-form">
						<?php wp_nonce_field( 'igihe_ps_auto_map' ); ?>
						<input type="hidden" name="action" value="igihe_ps_auto_map" />
						<button type="submit" class="button button-secondary">Auto-Map Exact Matches</button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="igihe-ps-inline-block-form"
					      data-confirm="<?php esc_attr_e( 'This will create a new byline term for every unmatched PS value (agencies, combined authors, etc.) and map them all. Proceed?', 'igihe-core' ); ?>">
						<?php wp_nonce_field( 'igihe_ps_create_missing_bylines' ); ?>
						<input type="hidden" name="action" value="igihe_ps_create_missing_bylines" />
						<button type="submit" class="button button-secondary">Create Bylines for All Pending</button>
					</form>
					<p class="description igihe-ps-automap-hint">
						<em>Auto-Map</em> matches PS values to existing bylines by name. <em>Create Bylines for All Pending</em> creates a new byline term for every remaining unmatched PS value (agencies, combined authors, etc.) so nothing stays pending.
					</p>
				<?php endif; ?>

				<?php
				// Mapping table with pagination.
				$filter_links = array(
					''        => 'All',
					'pending' => 'Pending',
					'auto'    => 'Auto-mapped',
					'manual'  => 'Manual',
					'ignored' => 'Ignored',
				);
				echo '<p class="subsubsub igihe-ps-filter-bar">';
				$first = true;
				foreach ( $filter_links as $fval => $flabel ) {
					if ( ! $first ) echo ' | ';
					$url        = add_query_arg( array( 'page' => $page_slug, 'ps_map_filter' => $fval, 'ps_map_page' => 0 ), $admin_url );
					$is_current = ( $map_filter === $fval );
					$aria_cur   = $is_current ? ' aria-current="page"' : '';
					echo '<a href="' . esc_url( $url ) . '#igihe-ps-recon-card"' . $aria_cur . '>' . esc_html( $flabel ) . '</a>';
					$first = false;
				}
				echo '</p>';
				?>

				<?php if ( ! empty( $ps_mapping_terms ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_ps_save_mappings' ); ?>
						<input type="hidden" name="action" value="igihe_ps_save_mappings" />
						<input type="hidden" name="ps_map_filter" value="<?php echo esc_attr( $map_filter ); ?>" />
						<input type="hidden" name="ps_map_page" value="<?php echo esc_attr( (string) $map_page ); ?>" />

						<table class="widefat striped igihe-ps-mapping-table">
							<caption class="screen-reader-text"><?php esc_html_e( 'PS value to byline mapping', 'igihe-core' ); ?></caption>
							<thead>
								<tr>
									<th scope="col">PS Value</th>
									<th scope="col">Posts</th>
									<th scope="col">Status</th>
									<th scope="col">Map to Byline</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $ps_mapping_terms as $term ) :
									$tid         = (int) $term['term_id'];
									$ps_name     = (string) $term['name'];
									$post_count  = (int) $term['count'];
									$map_status  = (string) $term['map_status'];
									$byline_id   = (int) $term['mapped_byline_id'];
									$byline_name = (string) $term['mapped_byline_name'];

									$status_label = array(
										'auto'    => '<span class="igihe-ps-status-auto">auto</span>',
										'manual'  => '<span class="igihe-ps-status-manual">manual</span>',
										'ignored' => '<span class="igihe-ps-status-ignored">ignored</span>',
										'pending' => '<span class="igihe-ps-status-pending">&#9679; pending</span>',
									);
									$status_html = isset( $status_label[ $map_status ] ) ? $status_label[ $map_status ] : esc_html( $map_status );
								?>
								<tr>
									<td><strong><?php echo esc_html( $ps_name ); ?></strong></td>
									<td><?php echo esc_html( number_format( $post_count ) ); ?></td>
									<td><?php echo $status_html; /* already escaped */ ?></td>
									<td>
										<select name="ps_mappings[<?php echo esc_attr( (string) $tid ); ?>]"
										        class="igihe-ps-mapping-select igihe-ps-mapping-mode"
										        aria-label="<?php echo esc_attr( sprintf( 'Map "%s" to byline', $ps_name ) ); ?>">
											<option value="">— no change —</option>
											<option value="ignore">Ignore (skip this PS)</option>
											<option value="existing">Select existing byline</option>
											<option value="new">+ Create new byline</option>
										</select>
										<span class="igihe-ps-existing-wrap">
											<input type="hidden"
											       name="ps_existing_id[<?php echo esc_attr( (string) $tid ); ?>]"
											       class="igihe-ps-existing-id"
											       value="<?php echo esc_attr( (string) $byline_id ); ?>" />
											<input type="text"
											       name="ps_existing_name[<?php echo esc_attr( (string) $tid ); ?>]"
											       class="igihe-ps-byline-search regular-text"
											       value="<?php echo esc_attr( $byline_name ); ?>"
											       placeholder="Search existing byline"
											       autocomplete="off"
											       aria-label="<?php echo esc_attr( sprintf( 'Search existing byline for "%s"', $ps_name ) ); ?>" />
										</span>
										<input type="text"
										       name="ps_new_name[<?php echo esc_attr( (string) $tid ); ?>]"
										       class="igihe-ps-new-name-input"
										       placeholder="New byline name"
										       aria-label="<?php esc_attr_e( 'New byline name', 'igihe-core' ); ?>" />
										<?php if ( $byline_id > 0 && $byline_name !== '' ) : ?>
											<span class="igihe-ps-byline-current">
												Currently: <?php echo esc_html( $byline_name ); ?>
											</span>
										<?php endif; ?>
									</td>
								</tr>
								<?php endforeach; ?>
							</tbody>
						</table>

						<div class="igihe-ps-mapping-sticky-save">
							<button type="submit" class="button button-primary">Save Mappings on This Page</button>
						</div>
					</form>

					<?php
					// Pagination.
					$count_for_filter = 0;
					switch ( $map_filter ) {
						case 'auto':    $count_for_filter = $map_auto;    break;
						case 'manual':  $count_for_filter = $map_manual;  break;
						case 'ignored': $count_for_filter = $map_ignored; break;
						case 'pending': $count_for_filter = $map_pending; break;
						default:        $count_for_filter = $map_total;   break;
					}
					$total_pages = (int) ceil( $count_for_filter / $per_page );
					if ( $total_pages > 1 ) :
						echo '<div class="igihe-ps-pagination">';
						if ( $map_page > 0 ) {
							$prev_url = add_query_arg( array( 'page' => $page_slug, 'ps_map_filter' => $map_filter, 'ps_map_page' => $map_page - 1 ), $admin_url );
							echo '<a href="' . esc_url( $prev_url ) . '#igihe-ps-recon-card" class="button button-secondary button-small">&laquo; Prev</a> ';
						}
						echo '<span class="description">' . esc_html( sprintf( 'Page %d of %d', $map_page + 1, $total_pages ) ) . '</span>';
						if ( $map_page + 1 < $total_pages ) {
							$next_url = add_query_arg( array( 'page' => $page_slug, 'ps_map_filter' => $map_filter, 'ps_map_page' => $map_page + 1 ), $admin_url );
							echo ' <a href="' . esc_url( $next_url ) . '#igihe-ps-recon-card" class="button button-secondary button-small">Next &raquo;</a>';
						}
						echo '</div>';
					endif;
					?>

				<?php else : ?>
					<p class="description">No terms found<?php echo $map_filter !== '' ? ' for this filter.' : '.'; ?></p>
				<?php endif; ?>
			<?php endif; ?>

			<hr class="igihe-ps-section-divider" />

			<?php /* ---- STEP 3: APPLY ---- */ ?>
			<h3 class="igihe-ps-step-h3">Step 3 &mdash; Apply mapped bylines to posts</h3>

			<?php if ( $import_status !== 'complete' || $map_total === 0 ) : ?>
				<p class="description">Complete Steps 1 and 2 first.</p>
			<?php elseif ( $apply_mapped === 0 ) : ?>
				<p class="description">No mapped PS terms yet. Finish mapping in Step 2 first.</p>
			<?php else : ?>
				<p>
					<strong><?php echo esc_html( number_format( $apply_mapped ) ); ?></strong> PS terms are mapped &rarr;
					<strong><?php echo esc_html( number_format( $apply_posts ) ); ?></strong> posts will have their bylines replaced.
				</p>

				<?php if ( ! $has_log ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
					      data-confirm="<?php echo esc_attr( sprintf( 'This will replace the bylines on %s posts. A rollback log will be saved. Proceed?', number_format( $apply_posts ) ) ); ?>">
						<?php wp_nonce_field( 'igihe_ps_apply' ); ?>
						<input type="hidden" name="action" value="igihe_ps_apply" />
						<button type="submit" class="button button-primary">Apply Bylines</button>
					</form>
				<?php else : ?>
					<div class="notice notice-success inline">
						<p><strong>&#10003; Apply has run.</strong> <?php echo esc_html( number_format( $log_size ) ); ?> posts were changed. The rollback log is saved.</p>
					</div>
					<p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						      class="igihe-ps-inline-form"
						      data-confirm="<?php esc_attr_e( 'Rollback will restore the bylines to their state before the last apply. Proceed?', 'igihe-core' ); ?>">
							<?php wp_nonce_field( 'igihe_ps_rollback' ); ?>
							<input type="hidden" name="action" value="igihe_ps_rollback" />
							<button type="submit" class="button button-secondary">Rollback Last Apply</button>
						</form>
						&nbsp;
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						      class="igihe-ps-inline-form"
						      data-confirm="<?php esc_attr_e( 'Apply again? This will replace bylines based on current mappings and overwrite the existing rollback log.', 'igihe-core' ); ?>">
							<?php wp_nonce_field( 'igihe_ps_apply' ); ?>
							<input type="hidden" name="action" value="igihe_ps_apply" />
							<button type="submit" class="button button-primary">Re-Apply</button>
						</form>
					</p>
				<?php endif; ?>
			<?php endif; ?>

		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Workers
	// -------------------------------------------------------------------------

	private static function run_ps_auto_map() {
		global $wpdb;
		$tax = esc_sql( self::TAXONOMY_PS_TEMP );

		$ps_terms = $wpdb->get_results(
			"SELECT t.term_id, t.name
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = '{$tax}'
			 WHERE t.term_id NOT IN (
			     SELECT term_id FROM {$wpdb->termmeta}
			     WHERE meta_key = 'spip_ps_map_status'
			       AND meta_value IN ('auto','manual','ignored')
			 )",
			ARRAY_A
		);

		if ( empty( $ps_terms ) ) {
			return 0;
		}

		$byline_index = self::ps_get_byline_lookup_index();
		$mapped       = 0;

		foreach ( $ps_terms as $term ) {
			$term_id    = (int) $term['term_id'];
			$normalized = self::normalize_for_match( (string) $term['name'] );
			// Also try after stripping leading "By " / "BY " prefix (common in SPIP PS values).
			$stripped   = preg_replace( '/^by\s+/i', '', $normalized );

			$byline_id = null;
			if ( isset( $byline_index[ $normalized ] ) ) {
				$byline_id = (int) $byline_index[ $normalized ];
			} elseif ( $stripped !== $normalized && isset( $byline_index[ $stripped ] ) ) {
				$byline_id = (int) $byline_index[ $stripped ];
			}

			if ( $byline_id !== null ) {
				update_term_meta( $term_id, 'spip_ps_map_status', 'auto' );
				update_term_meta( $term_id, 'spip_ps_mapped_byline_id', $byline_id );
				$mapped++;
			}
		}

		return $mapped;
	}

	private static function run_ps_create_missing_bylines() {
		global $wpdb;
		$tax = esc_sql( self::TAXONOMY_PS_TEMP );

		// Get all pending PS terms (no map status set, or explicitly pending).
		$ps_terms = $wpdb->get_results(
			"SELECT t.term_id, t.name
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = '{$tax}'
			 WHERE t.term_id NOT IN (
			     SELECT term_id FROM {$wpdb->termmeta}
			     WHERE meta_key = 'spip_ps_map_status'
			       AND meta_value IN ('auto','manual','ignored')
			 )",
			ARRAY_A
		);

		if ( empty( $ps_terms ) ) {
			return 0;
		}

		$created = 0;

		foreach ( $ps_terms as $term ) {
			$ps_term_id = (int) $term['term_id'];

			// Decode HTML entities stored by WordPress (e.g. &amp; → &).
			$byline_name = html_entity_decode( (string) $term['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$byline_name = trim( $byline_name );

			if ( $byline_name === '' ) {
				continue;
			}

			// Find or create the byline term.
			$existing = get_term_by( 'name', $byline_name, self::TAXONOMY_BYLINE );
			if ( $existing && ! is_wp_error( $existing ) ) {
				$byline_term_id = (int) $existing->term_id;
			} else {
				$result = wp_insert_term( $byline_name, self::TAXONOMY_BYLINE );
				if ( is_wp_error( $result ) ) {
					// May already exist under a slightly different slug — try again by name.
					$existing = get_term_by( 'name', $byline_name, self::TAXONOMY_BYLINE );
					$byline_term_id = ( $existing && ! is_wp_error( $existing ) ) ? (int) $existing->term_id : 0;
				} else {
					$byline_term_id = (int) $result['term_id'];
					$created++;
				}
			}

			if ( $byline_term_id > 0 ) {
				update_term_meta( $ps_term_id, 'spip_ps_map_status', 'manual' );
				update_term_meta( $ps_term_id, 'spip_ps_mapped_byline_id', $byline_term_id );
			}
		}

		return $created;
	}

	private static function run_ps_apply() {
		global $wpdb;
		$tax        = esc_sql( self::TAXONOMY_PS_TEMP );
		$byline_tax = esc_sql( self::TAXONOMY_BYLINE );

		// Get byline term_id → term_taxonomy_id map.
		$byline_tt_rows = $wpdb->get_results(
			"SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = '{$byline_tax}'",
			ARRAY_A
		);
		$byline_tid_to_ttid = array();
		foreach ( $byline_tt_rows as $r ) {
			$byline_tid_to_ttid[ (int) $r['term_id'] ] = (int) $r['term_taxonomy_id'];
		}
		$all_byline_ttids = array_values( $byline_tid_to_ttid );

		// Get mapped PS terms: ps_ttid → byline_term_id.
		$mapped_rows = $wpdb->get_results(
			"SELECT tt.term_taxonomy_id AS ps_ttid, tm2.meta_value AS byline_tid
			 FROM {$wpdb->term_taxonomy} tt
			 INNER JOIN {$wpdb->termmeta} tm1
			   ON tm1.term_id = tt.term_id AND tm1.meta_key = 'spip_ps_map_status'
			   AND tm1.meta_value IN ('auto','manual')
			 INNER JOIN {$wpdb->termmeta} tm2
			   ON tm2.term_id = tt.term_id AND tm2.meta_key = 'spip_ps_mapped_byline_id'
			   AND CAST(tm2.meta_value AS UNSIGNED) > 0
			 WHERE tt.taxonomy = '{$tax}'",
			ARRAY_A
		);

		if ( empty( $mapped_rows ) ) {
			return new \WP_Error( 'no_mapped_terms', 'No mapped PS terms found. Map PS values to bylines first.' );
		}

		$ps_ttid_to_byline_tid = array();
		foreach ( $mapped_rows as $mr ) {
			$ps_ttid_to_byline_tid[ (int) $mr['ps_ttid'] ] = (int) $mr['byline_tid'];
		}
		$ps_ttids = array_keys( $ps_ttid_to_byline_tid );

		// Get all post→PS assignments.
		$ps_ttid_ph = implode( ',', $ps_ttids );
		$post_ps_rows = $wpdb->get_results(
			"SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships}
			 WHERE term_taxonomy_id IN ({$ps_ttid_ph})",
			ARRAY_A
		);

		if ( empty( $post_ps_rows ) ) {
			return new \WP_Error( 'no_posts', 'No posts found with mapped PS terms.' );
		}

		// Build post_id → byline_term_id map. If a post has multiple PS terms, pick the one with the most posts (first in ps_ttid order).
		$post_to_byline_tid = array();
		foreach ( $post_ps_rows as $row ) {
			$post_id  = (int) $row['object_id'];
			$ps_ttid  = (int) $row['term_taxonomy_id'];
			if ( ! isset( $post_to_byline_tid[ $post_id ] ) && isset( $ps_ttid_to_byline_tid[ $ps_ttid ] ) ) {
				$post_to_byline_tid[ $post_id ] = (int) $ps_ttid_to_byline_tid[ $ps_ttid ];
			}
		}

		if ( empty( $post_to_byline_tid ) ) {
			return new \WP_Error( 'no_changes', 'No posts to update.' );
		}

		$all_post_ids = array_keys( $post_to_byline_tid );
		$apply_log    = array();

		// Process in chunks: get old bylines, delete, insert new.
		foreach ( array_chunk( $all_post_ids, 1000 ) as $chunk_ids ) {
			$chunk_ph = implode( ',', $chunk_ids );

			// Get current byline relationships for these posts.
			if ( ! empty( $all_byline_ttids ) ) {
				$byline_ttid_ph = implode( ',', $all_byline_ttids );
				$old_rows = $wpdb->get_results(
					"SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships}
					 WHERE object_id IN ({$chunk_ph})
					 AND term_taxonomy_id IN ({$byline_ttid_ph})",
					ARRAY_A
				);
				$post_old = array();
				foreach ( $old_rows as $row ) {
					$post_old[ (int) $row['object_id'] ][] = (int) $row['term_taxonomy_id'];
				}
			} else {
				$post_old = array();
			}

			// Build log + new relationships.
			$insert_rows = array();
			foreach ( $chunk_ids as $post_id ) {
				$new_byline_tid  = $post_to_byline_tid[ $post_id ];
				if ( ! isset( $byline_tid_to_ttid[ $new_byline_tid ] ) ) {
					continue;
				}
				$new_byline_ttid = $byline_tid_to_ttid[ $new_byline_tid ];
				$old_ttids       = isset( $post_old[ $post_id ] ) ? $post_old[ $post_id ] : array();

				$apply_log[ $post_id ] = array(
					'old' => $old_ttids,
					'new' => array( $new_byline_ttid ),
				);
				$insert_rows[] = $wpdb->prepare( '(%d, %d, 0)', $post_id, $new_byline_ttid );
			}

			// Delete all current byline relationships for this chunk.
			if ( ! empty( $all_byline_ttids ) ) {
				$byline_ttid_ph = implode( ',', $all_byline_ttids );
				$wpdb->query(
					"DELETE FROM {$wpdb->term_relationships}
					 WHERE object_id IN ({$chunk_ph})
					 AND term_taxonomy_id IN ({$byline_ttid_ph})"
				);
			}

			// Insert new byline relationships.
			if ( ! empty( $insert_rows ) ) {
				foreach ( array_chunk( $insert_rows, 500 ) as $ins_chunk ) {
					$wpdb->query(
						"INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES "
						. implode( ',', $ins_chunk )
					);
				}
			}
		}

		// Update byline term counts and flush term cache.
		if ( ! empty( $all_byline_ttids ) ) {
			wp_update_term_count_now( $all_byline_ttids, self::TAXONOMY_BYLINE );
		}
		$byline_term_ids = array_keys( $byline_tid_to_ttid );
		if ( ! empty( $byline_term_ids ) ) {
			clean_term_cache( $byline_term_ids, self::TAXONOMY_BYLINE );
		}

		// Save apply log.
		update_option( self::OPTION_PS_APPLY_LOG, $apply_log, false );

		return array( 'changed_posts' => count( $apply_log ) );
	}

	private static function run_ps_rollback() {
		global $wpdb;
		$byline_tax = self::TAXONOMY_BYLINE;

		$apply_log = get_option( self::OPTION_PS_APPLY_LOG, null );
		if ( empty( $apply_log ) || ! is_array( $apply_log ) ) {
			return new \WP_Error( 'no_log', 'No apply log found. Nothing to roll back.' );
		}

		$restored = 0;

		foreach ( array_chunk( array_keys( $apply_log ), 1000 ) as $chunk_ids ) {
			$chunk_ph = implode( ',', $chunk_ids );

			// Collect new_ttids (what was applied) and old_ttids (what to restore) for this chunk.
			$new_ttids_all = array();
			$insert_rows   = array();

			foreach ( $chunk_ids as $post_id ) {
				$entry     = $apply_log[ $post_id ];
				$old_ttids = is_array( $entry['old'] ) ? array_map( 'intval', $entry['old'] ) : array();
				$new_ttids = is_array( $entry['new'] ) ? array_map( 'intval', $entry['new'] ) : array();

				$new_ttids_all = array_unique( array_merge( $new_ttids_all, $new_ttids ) );

				foreach ( $old_ttids as $ttid ) {
					$insert_rows[] = $wpdb->prepare( '(%d, %d, 0)', (int) $post_id, $ttid );
				}
				$restored++;
			}

			// Delete applied relationships for this chunk.
			if ( ! empty( $new_ttids_all ) ) {
				$new_ttid_ph = implode( ',', $new_ttids_all );
				$wpdb->query(
					"DELETE FROM {$wpdb->term_relationships}
					 WHERE object_id IN ({$chunk_ph})
					 AND term_taxonomy_id IN ({$new_ttid_ph})"
				);
			}

			// Re-insert old relationships.
			if ( ! empty( $insert_rows ) ) {
				foreach ( array_chunk( $insert_rows, 500 ) as $ins_chunk ) {
					$wpdb->query(
						"INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES "
						. implode( ',', $ins_chunk )
					);
				}
			}
		}

		// Update all byline term counts and flush term cache.
		$byline_rows = $wpdb->get_results(
			"SELECT term_id, term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = '" . esc_sql( $byline_tax ) . "'",
			ARRAY_A
		);
		if ( ! empty( $byline_rows ) ) {
			$byline_ttids    = array_map( 'intval', array_column( $byline_rows, 'term_taxonomy_id' ) );
			$byline_term_ids = array_map( 'intval', array_column( $byline_rows, 'term_id' ) );
			wp_update_term_count_now( $byline_ttids, $byline_tax );
			clean_term_cache( $byline_term_ids, $byline_tax );
		}

		delete_option( self::OPTION_PS_APPLY_LOG );

		return array( 'restored_posts' => $restored );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	private static function ps_get_or_create_terms( array $ps_value_posts ) {
		global $wpdb;
		$tax    = self::TAXONOMY_PS_TEMP;
		$values = array_keys( $ps_value_posts );

		if ( empty( $values ) ) {
			return array();
		}

		// Check existing terms.
		$name_ph = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$existing = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.name, tt.term_taxonomy_id
				 FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.taxonomy = %s AND t.name IN ({$name_ph})",
				...array_merge( array( $tax ), $values )
			),
			ARRAY_A
		);

		$result         = array(); // name → term_taxonomy_id
		$existing_names = array();
		foreach ( $existing as $row ) {
			$result[ $row['name'] ]  = (int) $row['term_taxonomy_id'];
			$existing_names[]        = $row['name'];
		}

		// Create missing.
		$missing = array_diff( $values, $existing_names );
		foreach ( $missing as $ps_value ) {
			$inserted = wp_insert_term( $ps_value, $tax );
			if ( ! is_wp_error( $inserted ) ) {
				$result[ $ps_value ] = (int) $inserted['term_taxonomy_id'];
				update_term_meta( (int) $inserted['term_id'], 'spip_ps_map_status', 'pending' );
				update_term_meta( (int) $inserted['term_id'], 'spip_ps_mapped_byline_id', 0 );
			} elseif ( $inserted->get_error_code() === 'term_exists' ) {
				// Race condition: term was just created.
				$existing_term = get_term_by( 'name', $ps_value, $tax );
				if ( $existing_term ) {
					$result[ $ps_value ] = (int) $existing_term->term_taxonomy_id;
				}
			}
		}

		return $result;
	}

	private static function normalize_ps_value( $value ) {
		$value = html_entity_decode( trim( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return preg_replace( '/\s+/', ' ', $value );
	}

	private static function normalize_for_match( $value ) {
		$value = self::to_lowercase_for_match( trim( (string) $value ) );
		// Strip trailing punctuation (e.g. "Théophile Niyitegeka." → "Théophile Niyitegeka").
		$value = rtrim( $value, ' .,;:!?-' );
		$value = preg_replace( '/\s+/', ' ', trim( $value ) );
		// Transliterate common diacritics so "Elisee" matches "Elisée", "Venuste" matches "Vénuste", etc.
		static $diacritic_map = array(
			'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
			'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
			'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
			'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
			'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
			'ý' => 'y', 'ÿ' => 'y',
			'ñ' => 'n', 'ç' => 'c',
			'ğ' => 'g', 'ş' => 's', 'ı' => 'i', // Turkish
		);
		return strtr( $value, $diacritic_map );
	}

	private static function to_lowercase_for_match( $value ) {
		$value = (string) $value;

		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $value, 'UTF-8' );
		}

		// Fallback for environments without mbstring/polyfill.
		static $upper_to_lower = array(
			'À' => 'à', 'Á' => 'á', 'Â' => 'â', 'Ã' => 'ã', 'Ä' => 'ä', 'Å' => 'å',
			'È' => 'è', 'É' => 'é', 'Ê' => 'ê', 'Ë' => 'ë',
			'Ì' => 'ì', 'Í' => 'í', 'Î' => 'î', 'Ï' => 'ï',
			'Ò' => 'ò', 'Ó' => 'ó', 'Ô' => 'ô', 'Õ' => 'õ', 'Ö' => 'ö', 'Ø' => 'ø',
			'Ù' => 'ù', 'Ú' => 'ú', 'Û' => 'û', 'Ü' => 'ü',
			'Ý' => 'ý', 'Ÿ' => 'ÿ',
			'Ñ' => 'ñ', 'Ç' => 'ç',
			'Ğ' => 'ğ', 'Ş' => 'ş', 'İ' => 'i', 'I' => 'i',
		);

		return strtolower( strtr( $value, $upper_to_lower ) );
	}

	private static function ps_get_byline_lookup_index() {
		global $wpdb;
		$tax = esc_sql( self::TAXONOMY_BYLINE );

		$rows = $wpdb->get_results(
			"SELECT t.term_id, t.name
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
			 WHERE tt.taxonomy = '{$tax}'",
			ARRAY_A
		);

		$index = array();
		foreach ( $rows as $row ) {
			$key = self::normalize_for_match( (string) $row['name'] );
			if ( ! isset( $index[ $key ] ) ) {
				$index[ $key ] = (int) $row['term_id'];
			}
		}
		return $index;
	}

	private static function ps_delete_all_temp_data() {
		global $wpdb;
		$tax = self::TAXONOMY_PS_TEMP;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.term_id, tt.term_taxonomy_id
				 FROM {$wpdb->terms} t
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 WHERE tt.taxonomy = %s",
				$tax
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return;
		}

		$term_ids = implode( ',', array_map( 'intval', array_column( $rows, 'term_id' ) ) );
		$ttids    = implode( ',', array_map( 'intval', array_column( $rows, 'term_taxonomy_id' ) ) );

		$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$ttids})" );
		$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id IN ({$term_ids})" );
		$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$ttids})" );
		$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN ({$term_ids})" );
	}

	private static function ps_get_spip_connection() {
		if ( ! class_exists( __NAMESPACE__ . '\\SPIP_Database' ) ) {
			$path = IGIHE_CORE_PATH . 'modules/spip-migrator/class-spip-database.php';
			if ( file_exists( $path ) ) {
				require_once $path;
			}
		}
		if ( ! class_exists( __NAMESPACE__ . '\\SPIP_Database' ) ) {
			return array( 'success' => false, 'message' => 'SPIP_Database class not found.' );
		}
		return SPIP_Database::get_connection();
	}

	private static function ps_get_spip_prefix() {
		if ( ! class_exists( __NAMESPACE__ . '\\SPIP_Migrator_Settings' ) ) {
			$path = IGIHE_CORE_PATH . 'modules/spip-migrator/class-spip-migrator-settings.php';
			if ( file_exists( $path ) ) {
				require_once $path;
			}
		}
		if ( class_exists( __NAMESPACE__ . '\\SPIP_Migrator_Settings' ) ) {
			$settings = SPIP_Migrator_Settings::get_settings();
			$prefix   = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		} else {
			$prefix = 'spip_';
		}
		return preg_replace( '/[^A-Za-z0-9_]/', '', $prefix );
	}

}
