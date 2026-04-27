<?php
/**
 * SPIP Terms Migrator
 * Handles categories and tags migration from SPIP to WordPress
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Terms_Migrator
 * Migrates categories (rubriques) and tags from SPIP to WordPress
 */
class SPIP_Terms_Migrator {

	/**
	 * Entity type identifier for categories
	 */
	const ENTITY_TYPE_CATEGORY = 'category';

	/**
	 * Entity type identifier for tags
	 */
	const ENTITY_TYPE_TAG = 'tag';

	/**
	 * Get SPIP slug from spip_urls table
	 *
	 * @param string $type SPIP object type (rubrique, mot, auteur, article)
	 * @param int    $id_objet SPIP object ID
	 * @return string|null Slug or null if not found
	 */
	private static function get_spip_slug( $type, $id_objet ) {
		// Get all URLs for this object (there may be multiple)
		// Build WHERE condition as SQL string
		$condition = sprintf(
			"type = '%s' AND id_objet = %d",
			esc_sql( $type ),
			intval( $id_objet )
		);

		$result = SPIP_Database::query_records(
			array(
				'table'     => 'urls',
				'condition' => $condition,
			)
		);

		if ( ! $result['success'] || empty( $result['rows'] ) ) {
			return null;
		}

		$urls = $result['rows'];

		// If only one URL, use it
		if ( count( $urls ) === 1 ) {
			return $urls[0]['url'];
		}

		// If multiple URLs, prefer the one with ID suffix (more specific)
		// e.g., prefer "news-26" over "news" to avoid conflicts
		foreach ( $urls as $url_record ) {
			$url = $url_record['url'];
			if ( strpos( $url, '-' . $id_objet ) !== false ) {
				return $url; // Found URL with ID suffix
			}
		}

		// Fall back to first URL
		return $urls[0]['url'];
	}

	/**
	 * Migrate categories from SPIP to WordPress
	 *
	 * @return array Result with migration statistics
	 */
	public static function migrate_categories() {
		// Start migration
		$start = SPIP_Migration_Engine::start_migration( self::ENTITY_TYPE_CATEGORY );
		if ( ! $start['success'] ) {
			return $start;
		}

		// EXTRACT: Get all categories from SPIP (rubriques)
		// Order by profondeur (depth) then id to ensure parents are created first
		$extract_result = SPIP_Migration_Engine::extract( array(
			'table'    => 'rubriques',
			'order_by' => 'profondeur ASC, id_rubrique ASC',
		) );

		if ( ! $extract_result['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE_CATEGORY, false );
			return $extract_result;
		}

		$spip_categories = $extract_result['rows'];
		$total           = count( $spip_categories );
		$processed       = 0;
		$success         = 0;
		$failed          = 0;
		$skipped         = 0;

		// Process each category
		foreach ( $spip_categories as $spip_category ) {
			// Cooperative pause
			$current_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE_CATEGORY );
			if ( $current_status === 'paused' ) {
				break;
			}

			$spip_id = $spip_category['id_rubrique'];

			// Check if already migrated
			$existing_wp_id = SPIP_Redis_Helper::get_mapped_id( self::ENTITY_TYPE_CATEGORY, $spip_id );
			if ( $existing_wp_id ) {
				$skipped++;
				$processed++;
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_CATEGORY, $processed, $total );
				continue;
			}

			// TRANSFORM: Convert SPIP category to WordPress category format
			$wp_category_data = self::transform_category( $spip_category );

			if ( ! $wp_category_data['success'] ) {
				SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE_CATEGORY, $spip_id, $wp_category_data['message'] );
				$failed++;
				$processed++;
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_CATEGORY, $processed, $total );
				continue;
			}

			// LOAD: Insert into WordPress
			$load_result = self::load_category( $wp_category_data['data'] );

			if ( ! $load_result['success'] ) {
				SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE_CATEGORY, $spip_id, $load_result['message'] );
				$failed++;
			} else {
				// Store ID mapping in Redis
				SPIP_Redis_Helper::map_id( self::ENTITY_TYPE_CATEGORY, $spip_id, $load_result['term_id'] );

				// Mark category as SPIP migrated with term meta
				add_term_meta( $load_result['term_id'], 'spip_migrated', true, true );
				add_term_meta( $load_result['term_id'], 'spip_id', $spip_id, true );
				add_term_meta( $load_result['term_id'], 'spip_migration_date', current_time( 'mysql' ), true );

				$success++;
			}

			$processed++;
			SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_CATEGORY, $processed, $total );
			SPIP_Redis_Helper::set_last_processed( self::ENTITY_TYPE_CATEGORY, $spip_id );
		}

		// If paused, return current stats
		$final_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE_CATEGORY );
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
		SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE_CATEGORY, $failed === 0 );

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
	 * Migrate tags from SPIP to WordPress
	 *
	 * @return array Result with migration statistics
	 */
	public static function migrate_tags() {
		// Start migration
		$start = SPIP_Migration_Engine::start_migration( self::ENTITY_TYPE_TAG );
		if ( ! $start['success'] ) {
			return $start;
		}

		// EXTRACT: Get tags from SPIP (mots from group "tags" - id_groupe = 3)
		// For now, we'll migrate ALL mots as tags regardless of group
		// since custom taxonomies are not being used
		$extract_result = SPIP_Migration_Engine::extract( array(
			'table'    => 'mots',
			'order_by' => 'id_mot ASC',
		) );

		if ( ! $extract_result['success'] ) {
			SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE_TAG, false );
			return $extract_result;
		}

		$spip_tags = $extract_result['rows'];
		$total     = count( $spip_tags );
		$processed = 0;
		$success   = 0;
		$failed    = 0;
		$skipped   = 0;

		// Process each tag
		foreach ( $spip_tags as $spip_tag ) {
			// Cooperative pause
			$current_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE_TAG );
			if ( $current_status === 'paused' ) {
				break;
			}

			$spip_id = $spip_tag['id_mot'];

			// Check if already migrated
			$existing_wp_id = SPIP_Redis_Helper::get_mapped_id( self::ENTITY_TYPE_TAG, $spip_id );
			if ( $existing_wp_id ) {
				$skipped++;
				$processed++;
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_TAG, $processed, $total );
				continue;
			}

			// TRANSFORM: Convert SPIP tag to WordPress tag format
			$wp_tag_data = self::transform_tag( $spip_tag );

			if ( ! $wp_tag_data['success'] ) {
				SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE_TAG, $spip_id, $wp_tag_data['message'] );
				$failed++;
				$processed++;
				SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_TAG, $processed, $total );
				continue;
			}

			// LOAD: Insert into WordPress
			$load_result = self::load_tag( $wp_tag_data['data'] );

			if ( ! $load_result['success'] ) {
				SPIP_Redis_Helper::add_failed_record( self::ENTITY_TYPE_TAG, $spip_id, $load_result['message'] );
				$failed++;
			} else {
				// Store ID mapping in Redis
				SPIP_Redis_Helper::map_id( self::ENTITY_TYPE_TAG, $spip_id, $load_result['term_id'] );

				// Mark tag as SPIP migrated with term meta
				add_term_meta( $load_result['term_id'], 'spip_migrated', true, true );
				add_term_meta( $load_result['term_id'], 'spip_id', $spip_id, true );
				add_term_meta( $load_result['term_id'], 'spip_migration_date', current_time( 'mysql' ), true );

				$success++;
			}

			$processed++;
			SPIP_Redis_Helper::set_progress( self::ENTITY_TYPE_TAG, $processed, $total );
			SPIP_Redis_Helper::set_last_processed( self::ENTITY_TYPE_TAG, $spip_id );
		}

		// If paused, return current stats
		$final_status = SPIP_Redis_Helper::get_status( self::ENTITY_TYPE_TAG );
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
		SPIP_Migration_Engine::complete_migration( self::ENTITY_TYPE_TAG, $failed === 0 );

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
	 * Transform SPIP category to WordPress category format
	 *
	 * @param array $spip_category SPIP rubrique record
	 * @return array Result with transformed data or error
	 */
	private static function transform_category( $spip_category ) {
		$spip_id = $spip_category['id_rubrique'];

		// Get category name
		$name = ! empty( $spip_category['titre'] ) ? $spip_category['titre'] : 'Category ' . $spip_id;

		// Get description
		$description = ! empty( $spip_category['descriptif'] ) ? $spip_category['descriptif'] : '';

		// Get slug from spip_urls table (preserve SEO and handle duplicates)
		$slug = self::get_spip_slug( 'rubrique', $spip_id );

		// If no slug found, generate one
		if ( empty( $slug ) ) {
			$slug = sanitize_title( $name );
		}

		// Ensure slug is unique in WordPress (even if from SPIP)
		// WordPress doesn't allow duplicate slugs in the same taxonomy
		$existing_term = get_term_by( 'slug', $slug, 'category' );
		if ( $existing_term ) {
			// Slug already exists, make it unique by appending SPIP ID
			$slug = $slug . '-' . $spip_id;
		}

		// Get parent category (if exists and already migrated)
		$parent_id = 0;
		if ( ! empty( $spip_category['id_parent'] ) && $spip_category['id_parent'] > 0 ) {
			$parent_wp_id = SPIP_Redis_Helper::get_mapped_id( self::ENTITY_TYPE_CATEGORY, $spip_category['id_parent'] );
			if ( $parent_wp_id ) {
				$parent_id = $parent_wp_id;
			}
		}

		// Prepare WordPress category data
		$wp_category_data = array(
			'name'        => $name,
			'slug'        => $slug,
			'description' => $description,
			'parent'      => $parent_id,
			'taxonomy'    => 'category',
			'spip_id'     => $spip_id, // Pass along for reference
		);

		return array(
			'success' => true,
			'data'    => $wp_category_data,
		);
	}

	/**
	 * Transform SPIP tag to WordPress tag format
	 *
	 * @param array $spip_tag SPIP mot record
	 * @return array Result with transformed data or error
	 */
	private static function transform_tag( $spip_tag ) {
		$spip_id = $spip_tag['id_mot'];

		// Get tag name
		$name = ! empty( $spip_tag['titre'] ) ? $spip_tag['titre'] : 'Tag ' . $spip_id;

		// Get description
		$description = ! empty( $spip_tag['descriptif'] ) ? $spip_tag['descriptif'] : '';

		// Get slug from spip_urls table (preserve SEO and handle duplicates)
		$slug = self::get_spip_slug( 'mot', $spip_id );

		// If no slug found, generate one
		if ( empty( $slug ) ) {
			$slug = sanitize_title( $name );
		}

		// Ensure slug is unique in WordPress (even if from SPIP)
		// WordPress doesn't allow duplicate slugs in the same taxonomy
		$existing_term = get_term_by( 'slug', $slug, 'post_tag' );
		if ( $existing_term ) {
			// Slug already exists, make it unique by appending SPIP ID
			$slug = $slug . '-' . $spip_id;
		}

		// Prepare WordPress tag data
		$wp_tag_data = array(
			'name'        => $name,
			'slug'        => $slug,
			'description' => $description,
			'taxonomy'    => 'post_tag',
			'spip_id'     => $spip_id, // Pass along for reference
		);

		return array(
			'success' => true,
			'data'    => $wp_tag_data,
		);
	}

	/**
	 * Load category into WordPress
	 *
	 * @param array $category_data WordPress category data
	 * @return array Result with term_id or error
	 */
	private static function load_category( $category_data ) {
		// Use wp_insert_term to create category with preserved slug
		$args = array(
			'description' => $category_data['description'],
			'parent'      => $category_data['parent'],
		);

		// Preserve SPIP slug for SEO and to allow duplicate names
		if ( ! empty( $category_data['slug'] ) ) {
			$args['slug'] = $category_data['slug'];
		}

		$result = wp_insert_term(
			$category_data['name'],
			'category',
			$args
		);

		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'message' => $result->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'term_id' => $result['term_id'],
		);
	}

	/**
	 * Load tag into WordPress
	 *
	 * @param array $tag_data WordPress tag data
	 * @return array Result with term_id or error
	 */
	private static function load_tag( $tag_data ) {
		// Use wp_insert_term to create tag with preserved slug
		$args = array(
			'description' => $tag_data['description'],
		);

		// Preserve SPIP slug for SEO and to allow duplicate names
		if ( ! empty( $tag_data['slug'] ) ) {
			$args['slug'] = $tag_data['slug'];
		}

		$result = wp_insert_term(
			$tag_data['name'],
			'post_tag',
			$args
		);

		if ( is_wp_error( $result ) ) {
			// If term already exists, get its ID
			if ( $result->get_error_code() === 'term_exists' ) {
				$term_id = $result->get_error_data();
				return array(
					'success' => true,
					'term_id' => $term_id,
				);
			}

			return array(
				'success' => false,
				'message' => $result->get_error_message(),
			);
		}

		return array(
			'success' => true,
			'term_id' => $result['term_id'],
		);
	}

	/**
	 * Get count of migrated categories
	 *
	 * @return int Count of categories migrated from SPIP
	 */
	public static function get_categories_migrated_count() {
		global $wpdb;
		$count = $wpdb->get_var(
			"SELECT COUNT(DISTINCT tm.term_id)
			FROM {$wpdb->termmeta} tm
			INNER JOIN {$wpdb->term_taxonomy} tt ON tm.term_id = tt.term_id
			WHERE tm.meta_key = 'spip_migrated'
			AND tm.meta_value = '1'
			AND tt.taxonomy = 'category'"
		);
		return (int) $count;
	}

	/**
	 * Get count of migrated tags
	 *
	 * @return int Count of tags migrated from SPIP
	 */
	public static function get_tags_migrated_count() {
		global $wpdb;
		$count = $wpdb->get_var(
			"SELECT COUNT(DISTINCT tm.term_id)
			FROM {$wpdb->termmeta} tm
			INNER JOIN {$wpdb->term_taxonomy} tt ON tm.term_id = tt.term_id
			WHERE tm.meta_key = 'spip_migrated'
			AND tm.meta_value = '1'
			AND tt.taxonomy = 'post_tag'"
		);
		return (int) $count;
	}

	/**
	 * Handle AJAX migration request for categories
	 */
	public static function handle_ajax_migrate_categories() {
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
		$result = self::migrate_categories();

		// Log the operation
		if ( $result['success'] ) {
			SPIP_Migration_Logger::log_activity(
				'categories',
				'migration_completed',
				sprintf( 'Category migration completed: %d migrated, %d failed, %d skipped', $result['migrated'], $result['failed'], $result['skipped'] ),
				array(
					'total'     => $result['total'],
					'migrated'  => $result['migrated'],
					'failed'    => $result['failed'],
					'skipped'   => $result['skipped'],
				)
			);

			if ( $result['failed'] > 0 ) {
				SPIP_Migration_Logger::log_error(
					'categories',
					'migration_partial_failure',
					sprintf( '%d categories failed to migrate', $result['failed'] ),
					array( 'failed_count' => $result['failed'] )
				);
			}

			wp_send_json_success( $result );
		} else {
			SPIP_Migration_Logger::log_error(
				'categories',
				'migration_failed',
				$result['message'],
				$result
			);
			wp_send_json_error( $result );
		}
	}

	/**
	 * Handle AJAX migration request for tags
	 */
	public static function handle_ajax_migrate_tags() {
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
		$result = self::migrate_tags();

		// Log the operation
		if ( $result['success'] ) {
			SPIP_Migration_Logger::log_activity(
				'tags',
				'migration_completed',
				sprintf( 'Tag migration completed: %d migrated, %d failed, %d skipped', $result['migrated'], $result['failed'], $result['skipped'] ),
				array(
					'total'     => $result['total'],
					'migrated'  => $result['migrated'],
					'failed'    => $result['failed'],
					'skipped'   => $result['skipped'],
				)
			);

			if ( $result['failed'] > 0 ) {
				SPIP_Migration_Logger::log_error(
					'tags',
					'migration_partial_failure',
					sprintf( '%d tags failed to migrate', $result['failed'] ),
					array( 'failed_count' => $result['failed'] )
				);
			}

			wp_send_json_success( $result );
		} else {
			SPIP_Migration_Logger::log_error(
				'tags',
				'migration_failed',
				$result['message'],
				$result
			);
			wp_send_json_error( $result );
		}
	}
}
