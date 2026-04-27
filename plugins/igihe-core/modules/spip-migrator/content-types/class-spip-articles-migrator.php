<?php
/**
 * SPIP Articles Migrator
 *
 * Handles migration of SPIP articles to WordPress posts/custom post types
 * with SQL-first field population and media handling.
 *
 * @package Igihe_Core_V3
 * @subpackage SPIP_Migrator
 */

namespace Igihe_Core_V3\Modules;

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SPIP_Articles_Migrator
 *
 * Migrates SPIP articles to WordPress with:
 * - Custom post type routing based on rubrique
 * - Native postmeta population for specialized content types
 * - Document/media migration
 * - Author/category/tag relationships via Redis ID mapping
 * - Slug preservation from spip_urls table
 */
class SPIP_Articles_Migrator {

	/**
	 * Option name for storing rubrique → post type mappings
	 */
	const MAPPING_OPTION = 'spip_rubrique_post_type_mapping';
	const RULES_KEY      = 'row_rules';
	const ENTITY_TYPE    = 'article';
	const BYLINE_ENTITY_TYPE = 'byline';
	const STAGING_TABLE  = 'spip_articles_stage';
	const USER_MAP_TABLE = 'spip_user_map';
	const TERM_MAP_TABLE = 'spip_term_map';
	const BYLINE_MIGRATED_META_KEY = 'spip_migrated_byline';
	const STATE_STAGE = 'stage';
	const STATE_SKIPPED = 'skipped';
	const STATE_EMBED_LAST_ID = 'embed_last_id';
	const STATE_EMBED_TOTAL = 'embed_total';
	const STATE_EMBED_PROCESSED = 'embed_processed';
	const STATE_EMBED_UPDATED = 'embed_updated';

	/**
	 * Get default mapping configuration
	 *
	 * @return array
	 */
	private static function get_default_mapping_config() {
		return array(
			'mappings'          => array(),
			'title_patterns'    => array(),
			'default_post_type' => 'post',
		);
	}

	/**
	 * Get rubrique to post type mapping configuration
	 *
	 * @return array Configuration array with mappings, title_patterns, and default_post_type
	 */
	public static function get_rubrique_mapping() {
		return get_option( self::MAPPING_OPTION, self::get_default_mapping_config() );
	}

	/**
	 * Save rubrique to post type mapping configuration
	 *
	 * @param array $mappings Array of rubrique ID => post type mappings
	 * @param array $title_patterns Optional. Array of title pattern configurations
	 * @param string $default_post_type Optional. Default post type for unmapped rubriques
	 * @return bool True on success, false on failure
	 */
	public static function save_rubrique_mapping( $mappings, $title_patterns = null, $default_post_type = 'post', $raw_rules = '' ) {
		// Sanitize mappings
		$clean_mappings = array();
		foreach ( $mappings as $rubrique_id => $post_type ) {
			$rubrique_id = absint( $rubrique_id );
			$post_type   = sanitize_key( $post_type );

			if ( $rubrique_id > 0 && ! empty( $post_type ) ) {
				$clean_mappings[ $rubrique_id ] = $post_type;
			}
		}

		// Use existing title patterns if not provided
		if ( $title_patterns === null ) {
			$current = self::get_rubrique_mapping();
			$title_patterns = $current['title_patterns'];
		}

		$config = array(
			'mappings'          => $clean_mappings,
			'title_patterns'    => $title_patterns,
			'default_post_type' => sanitize_key( $default_post_type ),
		);

		if ( ! empty( $raw_rules ) ) {
			$config['raw_rules'] = $raw_rules;
		}

		return update_option( self::MAPPING_OPTION, $config );
	}

	/**
	 * Save rubrique mapping rules from text input
	 *
	 * @param string $rules_text Rules text
	 * @return array Result with success, config, or errors
	 */
	public static function save_rubrique_mapping_rules( $rules_text ) {
		$parsed = self::parse_rubrique_mapping_rules( $rules_text );
		if ( ! $parsed['success'] ) {
			return $parsed;
		}

		$config              = $parsed['config'];
		$config['raw_rules'] = $rules_text;

		$updated = update_option( self::MAPPING_OPTION, $config );

		// update_option() returns false when the value is unchanged; treat that as success.
		return array(
			'success' => true,
			'updated' => ( $updated !== false ),
			'config'  => $config,
		);
	}

	/**
	 * Reset rubrique mapping to defaults
	 *
	 * @return bool True on success, false on failure
	 */
	public static function reset_rubrique_mapping() {
		return delete_option( self::MAPPING_OPTION );
	}

	/**
	 * Get allowed SPIP fields for rule filters
	 *
	 * @return array
	 */
	public static function get_allowed_spip_fields() {
		return array(
			''                     => 'None',
			'spip_articles.titre'  => 'spip_articles.titre',
		);
	}

	/**
	 * Get mapping rows for the repeater UI
	 *
	 * @return array
	 */
	public static function get_rubrique_mapping_rows() {
		$config = self::get_rubrique_mapping();

		if ( isset( $config[ self::RULES_KEY ] ) && is_array( $config[ self::RULES_KEY ] ) ) {
			return $config[ self::RULES_KEY ];
		}

		$rows = array();

		if ( ! empty( $config['mappings'] ) && is_array( $config['mappings'] ) ) {
			foreach ( $config['mappings'] as $rubrique_id => $post_type ) {
				$rows[] = array(
					'post_type'   => $post_type,
					'rubrique_id' => (int) $rubrique_id,
					'spip_field'  => '',
					'spip_value'  => '',
				);
			}
		}

		if ( ! empty( $config['title_patterns'] ) && is_array( $config['title_patterns'] ) ) {
			foreach ( $config['title_patterns'] as $rule ) {
				$post_type    = isset( $rule['post_type'] ) ? $rule['post_type'] : '';
				$pattern      = isset( $rule['pattern'] ) ? $rule['pattern'] : '';
				$rubrique_ids = isset( $rule['rubrique_ids'] ) ? (array) $rule['rubrique_ids'] : array();

				foreach ( $rubrique_ids as $rubrique_id ) {
					$rows[] = array(
						'post_type'   => $post_type,
						'rubrique_id' => (int) $rubrique_id,
						'spip_field'  => 'spip_articles.titre',
						'spip_value'  => $pattern,
					);
				}
			}
		}

		return $rows;
	}

	/**
	 * Save mapping rows from repeater UI
	 *
	 * @param array $rows Rows array
	 * @return array
	 */
	public static function save_rubrique_mapping_rows( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		$errors         = array();
		$clean_rows     = array();
		$mappings       = array();
		$title_patterns = array();
		$valid_post_types = array_keys( self::get_available_post_types() );
		$valid_spip_fields = array_keys( self::get_allowed_spip_fields() );

		foreach ( $rows as $index => $row ) {
			$post_type   = isset( $row['post_type'] ) ? sanitize_key( $row['post_type'] ) : '';
			$rubrique_id = isset( $row['rubrique_id'] ) ? absint( $row['rubrique_id'] ) : 0;
			$spip_field  = isset( $row['spip_field'] ) ? trim( (string) $row['spip_field'] ) : '';
			$spip_value  = isset( $row['spip_value'] ) ? trim( (string) $row['spip_value'] ) : '';

			if ( self::is_mapping_row_blank( $post_type, $rubrique_id, $spip_field, $spip_value ) ) {
				continue;
			}

			if ( $post_type === '' || $rubrique_id === 0 ) {
				$errors[] = sprintf( 'Row %d: post type and rubrique are required.', $index + 1 );
				continue;
			}

			if ( ! in_array( $post_type, $valid_post_types, true ) ) {
				$errors[] = sprintf( 'Row %d: invalid post type "%s".', $index + 1, $post_type );
				continue;
			}

			if ( $spip_field !== '' && ! in_array( $spip_field, $valid_spip_fields, true ) ) {
				$errors[] = sprintf( 'Row %d: invalid SPIP field "%s".', $index + 1, $spip_field );
				continue;
			}

			if ( $spip_field !== '' && $spip_value === '' ) {
				$errors[] = sprintf( 'Row %d: SPIP field value is required when a field is set.', $index + 1 );
				continue;
			}

			if ( $spip_field === 'spip_articles.titre' && $spip_value !== '' && ! self::is_valid_like_pattern( $spip_value ) ) {
				$errors[] = sprintf( 'Row %d: invalid title pattern "%s".', $index + 1, $spip_value );
				continue;
			}

			$clean_rows[] = array(
				'post_type'   => $post_type,
				'rubrique_id' => $rubrique_id,
				'spip_field'  => $spip_field,
				'spip_value'  => $spip_value,
			);

			if ( $spip_field === '' ) {
				$mappings[ $rubrique_id ] = $post_type;
				continue;
			}

			if ( $spip_field === 'spip_articles.titre' ) {
				$title_patterns[] = array(
					'pattern'      => $spip_value,
					'post_type'    => $post_type,
					'rubrique_ids' => array( $rubrique_id ),
				);
			}
		}

		if ( ! empty( $errors ) ) {
			return array(
				'success' => false,
				'errors'  => $errors,
			);
		}

		$config = array(
			'mappings'          => $mappings,
			'title_patterns'    => $title_patterns,
			'default_post_type' => 'post',
			self::RULES_KEY     => $clean_rows,
		);

		$updated = update_option( self::MAPPING_OPTION, $config );

		return array(
			'success' => true,
			'updated' => ( $updated !== false ),
			'config'  => $config,
		);
	}

	/**
	 * Get mapping rules text for textarea display
	 *
	 * @return string Rules text
	 */
	public static function get_rubrique_mapping_rules_text() {
		$config = self::get_rubrique_mapping();

		if ( isset( $config['raw_rules'] ) && is_string( $config['raw_rules'] ) && $config['raw_rules'] !== '' ) {
			return $config['raw_rules'];
		}

		return self::build_rules_text_from_config( $config );
	}

	/**
	 * Build rules text from config
	 *
	 * @param array $config Mapping configuration
	 * @return string
	 */
	private static function build_rules_text_from_config( $config ) {
		$lines = array();

		if ( ! empty( $config['mappings'] ) && is_array( $config['mappings'] ) ) {
			ksort( $config['mappings'] );
			foreach ( $config['mappings'] as $rubrique_id => $post_type ) {
				$lines[] = sprintf( 'wp.cpt=%s|spip.rubrique=%d', $post_type, (int) $rubrique_id );
			}
		}

		if ( ! empty( $config['title_patterns'] ) && is_array( $config['title_patterns'] ) ) {
			foreach ( $config['title_patterns'] as $rule ) {
				$post_type    = isset( $rule['post_type'] ) ? $rule['post_type'] : '';
				$pattern      = isset( $rule['pattern'] ) ? $rule['pattern'] : '';
				$rubrique_ids = isset( $rule['rubrique_ids'] ) ? (array) $rule['rubrique_ids'] : array();

				if ( empty( $post_type ) || empty( $pattern ) ) {
					continue;
				}

				if ( empty( $rubrique_ids ) ) {
					$lines[] = sprintf( 'wp.cpt=%s|spip.rubrique=*&LIKE="%s"', $post_type, $pattern );
					continue;
				}

				foreach ( $rubrique_ids as $rubrique_id ) {
					$lines[] = sprintf(
						'wp.cpt=%s|spip.rubrique=%d&LIKE="%s"',
						$post_type,
						(int) $rubrique_id,
						$pattern
					);
				}
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Parse rules text into mapping configuration
	 *
	 * @param string $rules_text Rules text
	 * @return array Result with success, config, or errors
	 */
	private static function parse_rubrique_mapping_rules( $rules_text ) {
		$rules_text = str_replace( "\r\n", "\n", (string) $rules_text );
		$lines      = explode( "\n", $rules_text );
		$errors     = array();
		$has_rules  = false;
		$config     = self::get_default_mapping_config();
		$config['mappings']       = array();
		$config['title_patterns'] = array();

		$valid_post_types = array_keys( self::get_available_post_types() );

		foreach ( $lines as $index => $line_raw ) {
			$line = trim( $line_raw );

			if ( $line === '' || strpos( $line, '#' ) === 0 ) {
				continue;
			}

			$has_rules = true;

			if ( preg_match( '/^spip\.rubrique::(\d+)\s*=\s*wp\.cpt:([a-z0-9-]+)$/i', $line, $matches ) ) {
				$rubrique_id = (int) $matches[1];
				$post_type   = sanitize_key( $matches[2] );
				if ( ! in_array( $post_type, $valid_post_types, true ) ) {
					$errors[] = sprintf( 'Line %d: invalid post type "%s".', $index + 1, $matches[2] );
					continue;
				}
				$config['mappings'][ $rubrique_id ] = $post_type;
				continue;
			}

			if ( preg_match( '/^wp\.cpt=([a-z0-9-]+)\s*\|\s*spip\.rubrique=(\d+)\s*$/i', $line, $matches ) ) {
				$post_type   = sanitize_key( $matches[1] );
				$rubrique_id = (int) $matches[2];
				if ( ! in_array( $post_type, $valid_post_types, true ) ) {
					$errors[] = sprintf( 'Line %d: invalid post type "%s".', $index + 1, $matches[1] );
					continue;
				}
				$config['mappings'][ $rubrique_id ] = $post_type;
				continue;
			}

			if ( preg_match( '/^spip\.rubrique::(\d+|\*)\s*LIKE\s*\"([^\"]+)\"\s*=\s*wp\.cpt:([a-z0-9-]+)$/i', $line, $matches ) ) {
				$rubrique_id = $matches[1];
				$pattern     = trim( $matches[2] );
				$post_type   = sanitize_key( $matches[3] );
				if ( ! in_array( $post_type, $valid_post_types, true ) ) {
					$errors[] = sprintf( 'Line %d: invalid post type "%s".', $index + 1, $matches[3] );
					continue;
				}
				if ( ! self::is_valid_like_pattern( $pattern ) ) {
					$errors[] = sprintf( 'Line %d: invalid LIKE pattern "%s".', $index + 1, $pattern );
					continue;
				}
				$config['title_patterns'][] = array(
					'pattern'      => $pattern,
					'post_type'    => $post_type,
					'rubrique_ids' => $rubrique_id === '*' ? array() : array( (int) $rubrique_id ),
				);
				continue;
			}

			if ( preg_match( '/^wp\.cpt=([a-z0-9-]+)\s*\|\s*spip\.rubrique=(\d+|\*)\s*&\s*LIKE=\"([^\"]+)\"$/i', $line, $matches ) ) {
				$post_type   = sanitize_key( $matches[1] );
				$rubrique_id = $matches[2];
				$pattern     = trim( $matches[3] );
				if ( ! in_array( $post_type, $valid_post_types, true ) ) {
					$errors[] = sprintf( 'Line %d: invalid post type "%s".', $index + 1, $matches[1] );
					continue;
				}
				if ( ! self::is_valid_like_pattern( $pattern ) ) {
					$errors[] = sprintf( 'Line %d: invalid LIKE pattern "%s".', $index + 1, $pattern );
					continue;
				}
				$config['title_patterns'][] = array(
					'pattern'      => $pattern,
					'post_type'    => $post_type,
					'rubrique_ids' => $rubrique_id === '*' ? array() : array( (int) $rubrique_id ),
				);
				continue;
			}

			$errors[] = sprintf( 'Line %d: unrecognized rule format.', $index + 1 );
		}

		if ( ! $has_rules ) {
			$errors[] = 'No rules provided.';
		}

		if ( ! empty( $errors ) ) {
			return array(
				'success' => false,
				'errors'  => $errors,
			);
		}

		return array(
			'success' => true,
			'config'  => $config,
		);
	}

	/**
	 * Check whether a mapping row is intentionally blank.
	 *
	 * @param string $post_type Post type slug.
	 * @param int    $rubrique_id Rubrique ID.
	 * @param string $spip_field Optional SPIP field.
	 * @param string $spip_value Optional SPIP field value.
	 * @return bool
	 */
	private static function is_mapping_row_blank( $post_type, $rubrique_id, $spip_field, $spip_value ) {
		return $post_type === '' && $rubrique_id === 0 && $spip_field === '' && $spip_value === '';
	}

	/**
	 * Validate SQL LIKE pattern input
	 *
	 * @param string $pattern Pattern string
	 * @return bool
	 */
	private static function is_valid_like_pattern( $pattern ) {
		return (bool) preg_match( '/^[A-Za-z0-9 %_\-\.]+$/', $pattern );
	}

	/**
	 * Match a SQL LIKE-style pattern against a string
	 *
	 * @param string $pattern LIKE pattern (%, _ wildcards)
	 * @param string $value Value to test
	 * @return bool
	 */
	private static function match_like_pattern( $pattern, $value ) {
		$regex = preg_quote( $pattern, '/' );
		$regex = str_replace( array( '%', '_' ), array( '.*', '.' ), $regex );
		return (bool) preg_match( '/^' . $regex . '$/i', $value );
	}

	/**
	 * Order rules so field-specific filters run before generic rubrique mappings.
	 *
	 * @param array $rules
	 * @return array
	 */
	private static function get_ordered_rules( $rules ) {
		$rules = is_array( $rules ) ? $rules : array();
		$indexed = array();

		foreach ( $rules as $index => $rule ) {
			$has_field = ! empty( $rule['spip_field'] );
			$indexed[] = array(
				'weight' => $has_field ? 0 : 1,
				'index'  => $index,
				'rule'   => $rule,
			);
		}

		usort( $indexed, function( $a, $b ) {
			if ( $a['weight'] === $b['weight'] ) {
				return $a['index'] <=> $b['index'];
			}
			return $a['weight'] <=> $b['weight'];
		} );

		return array_values( array_map( function( $item ) {
			return $item['rule'];
		}, $indexed ) );
	}

	/**
	 * Build SQL condition for a single rule
	 *
	 * @param array $rule Rule row
	 * @return string
	 */
	private static function build_rule_condition( $rule ) {
		$rubrique_id = isset( $rule['rubrique_id'] ) ? (int) $rule['rubrique_id'] : 0;
		$spip_field  = isset( $rule['spip_field'] ) ? $rule['spip_field'] : '';
		$spip_value  = isset( $rule['spip_value'] ) ? $rule['spip_value'] : '';

		if ( $rubrique_id <= 0 ) {
			return '';
		}

		if ( $spip_field === '' ) {
			return 'id_rubrique = ' . $rubrique_id;
		}

		if ( $spip_field === 'spip_articles.titre' && $spip_value !== '' ) {
			$pattern = str_replace( "'", "''", $spip_value );
			return "id_rubrique = {$rubrique_id} AND titre LIKE '{$pattern}'";
		}

		return '';
	}

	/**
	 * Build SQL where clause for a rule with precedence exclusions
	 *
	 * @param array $rule Rule row
	 * @param array $prior_conditions Prior rule conditions
	 * @return string
	 */
	private static function build_rule_where( $rule, $prior_conditions ) {
		$current_condition = self::build_rule_condition( $rule );
		if ( $current_condition === '' ) {
			return '';
		}

		if ( empty( $prior_conditions ) ) {
			return $current_condition;
		}

		return $current_condition . ' AND NOT (' . implode( ' OR ', $prior_conditions ) . ')';
	}

	/**
	 * Get fully-qualified SPIP table name with prefix
	 *
	 * @param string $table Table name without prefix
	 * @return string
	 */
	private static function get_spip_table_name( $table ) {
		$settings = SPIP_Migrator_Settings::get_settings();
		$prefix   = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';
		return $prefix . $table;
	}

	/**
	 * Get all SPIP rubriques with article counts
	 *
	 * @return array Array of rubriques with id, titre, and article_count
	 */
	public static function get_spip_rubriques_with_counts() {
		$rubriques_table = self::get_spip_table_name( 'rubriques' );
		$articles_table  = self::get_spip_table_name( 'articles' );

		$result = SPIP_Database::execute_sql(
			sprintf(
				'SELECT r.id_rubrique, r.titre, r.id_parent, COUNT(a.id_article) as article_count
			 FROM %1$s r
			 LEFT JOIN %2$s a ON r.id_rubrique = a.id_rubrique
			 GROUP BY r.id_rubrique
			 ORDER BY article_count DESC',
				$rubriques_table,
				$articles_table
			),
			true
		);

		if ( ! $result['success'] ) {
			return array();
		}

		return $result['rows'];
	}

	/**
	 * Get article count preview by post type based on current mappings
	 *
	 * @return array Array of post_type => count
	 */
	public static function get_article_count_by_post_type() {
		$config = self::get_rubrique_mapping();
		$counts = array();

		$articles_table = self::get_spip_table_name( 'articles' );
		$total_articles = 0;
		$total_result = SPIP_Database::execute_sql(
			sprintf( 'SELECT COUNT(*) as count FROM %1$s', $articles_table ),
			true
		);
		if ( $total_result['success'] && ! empty( $total_result['rows'] ) ) {
			$total_articles = (int) $total_result['rows'][0]['count'];
		}

		if ( isset( $config[ self::RULES_KEY ] ) && is_array( $config[ self::RULES_KEY ] ) && ! empty( $config[ self::RULES_KEY ] ) ) {
			$rules = self::get_ordered_rules( $config[ self::RULES_KEY ] );
			$prior_conditions = array();
			foreach ( $rules as $rule ) {
				$post_type = isset( $rule['post_type'] ) ? $rule['post_type'] : '';
				$condition = self::build_rule_condition( $rule );
				$where     = self::build_rule_where( $rule, $prior_conditions );

				if ( $condition !== '' ) {
					$prior_conditions[] = $condition;
				}

				if ( $post_type === '' || $where === '' ) {
					continue;
				}

				$sql = sprintf(
					'SELECT COUNT(*) as count FROM %1$s WHERE %2$s',
					$articles_table,
					$where
				);

				$result = SPIP_Database::execute_sql( $sql, true );
				if ( ! $result['success'] || empty( $result['rows'] ) ) {
					continue;
				}

				$count = (int) $result['rows'][0]['count'];
				if ( ! isset( $counts[ $post_type ] ) ) {
					$counts[ $post_type ] = 0;
				}
				$counts[ $post_type ] += $count;
			}

			if ( $total_articles > 0 ) {
				$assigned = array_sum( $counts );
				$default_post_type = isset( $config['default_post_type'] ) ? $config['default_post_type'] : 'post';
				if ( ! isset( $counts[ $default_post_type ] ) ) {
					$counts[ $default_post_type ] = 0;
				}
				$remaining = max( 0, $total_articles - $assigned );
				$counts[ $default_post_type ] += $remaining;
			}
		} else {
			// Fallback to mapping-based counts
			$rubriques = self::get_spip_rubriques_with_counts();

			foreach ( $rubriques as $rubrique ) {
				$rubrique_id = (int) $rubrique['id_rubrique'];
				$count = (int) $rubrique['article_count'];

				if ( isset( $config['mappings'][ $rubrique_id ] ) ) {
					$post_type = $config['mappings'][ $rubrique_id ];
				} else {
					$post_type = $config['default_post_type'];
				}

				if ( ! isset( $counts[ $post_type ] ) ) {
					$counts[ $post_type ] = 0;
				}
				$counts[ $post_type ] += $count;
			}
		}

		foreach ( $counts as $post_type => $count ) {
			if ( $count < 0 ) {
				$counts[ $post_type ] = 0;
			}
		}

		// Always show default post type in preview, even if zero.
		$default_post_type = isset( $config['default_post_type'] ) ? $config['default_post_type'] : 'post';
		if ( ! isset( $counts[ $default_post_type ] ) ) {
			$counts[ $default_post_type ] = 0;
		}

		foreach ( array_keys( self::get_available_post_types() ) as $post_type ) {
			if ( ! isset( $counts[ $post_type ] ) ) {
				$counts[ $post_type ] = 0;
			}
		}

		$ordered_counts = array();
		foreach ( array_keys( self::get_available_post_types() ) as $post_type ) {
			$ordered_counts[ $post_type ] = isset( $counts[ $post_type ] ) ? $counts[ $post_type ] : 0;
		}

		foreach ( $counts as $post_type => $count ) {
			if ( ! isset( $ordered_counts[ $post_type ] ) ) {
				$ordered_counts[ $post_type ] = $count;
			}
		}

		return $ordered_counts;
	}

	/**
	 * Get available WordPress post types for mapping
	 *
	 * @return array Array of post type slug => label
	 */
	public static function get_available_post_types() {
		return array(
			'post'            => 'Standard Post',
			'advertisement'   => 'Advertisement',
			'opinion'         => 'Opinion',
			'announcement'    => 'Announcement',
			'advertorial'     => 'Advertorial',
			'fact-of-the-day' => 'Fact of the Day',
		);
	}

	/**
	 * Migrate articles for a specific post type
	 *
	 * @param string $post_type Target post type
	 * @return array
	 */
	public static function migrate_by_post_type( $post_type ) {
		$post_type = sanitize_key( $post_type );
		$allowed_post_types = array_keys( self::get_available_post_types() );
		if ( ! in_array( $post_type, $allowed_post_types, true ) ) {
			return array(
				'success' => false,
				'message' => "Invalid post type: {$post_type}",
			);
		}

		$status_entity = self::ENTITY_TYPE . '_' . $post_type;
		$current_stage = SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_STAGE, '' );
		$current_status = SPIP_Redis_Helper::get_status( $status_entity );

		if ( $current_stage === '' ) {
			self::reset_post_type_runtime_state( $status_entity );

			$start = SPIP_Migration_Engine::start_migration( $status_entity );
			if ( ! $start['success'] ) {
				return $start;
			}

			SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'prepare' );
			SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_SKIPPED, 0 );
		} elseif ( $current_status === 'paused' ) {
			return array(
				'success' => true,
				'status'  => 'paused',
				'message' => 'Migration paused.',
			);
		} elseif ( $current_status !== 'in_progress' ) {
			SPIP_Redis_Helper::set_status( $status_entity, 'in_progress' );
			SPIP_Redis_Helper::start_timer( $status_entity, true );
		}

		$preview_counts = self::get_article_count_by_post_type();
		$spip_count     = isset( $preview_counts[ $post_type ] ) ? (int) $preview_counts[ $post_type ] : 0;
		if ( $spip_count <= 0 ) {
			self::reset_post_type_runtime_state( $status_entity );
			SPIP_Migration_Engine::complete_migration( $status_entity, true );
			SPIP_Redis_Helper::set_summary( $status_entity, array(
				'processed' => 0,
				'total'     => 0,
				'percent'   => 100,
				'status'    => 'completed',
				'skipped'   => 0,
			) );

			return array(
				'success'   => true,
				'total'     => 0,
				'processed' => 0,
				'migrated'  => 0,
				'failed'    => 0,
				'skipped'   => 0,
				'message'   => sprintf( 'No SPIP articles matched %s. Nothing to migrate.', $post_type ),
			);
		}

		if ( $current_stage === '' ) {
			SPIP_Migration_Logger::log_activity(
				'articles',
				'migration_started',
				sprintf( 'Articles migration (%s) started', $post_type ),
				array( 'post_type' => $post_type )
			);
		}

		$result = self::migrate_by_post_type_step( $post_type, $status_entity );
		if ( ! $result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Articles migration (%s) failed: %s', $post_type, $result['message'] ),
				array(
					'post_type' => $post_type,
					'error'     => $result['message'],
				)
			);
			self::reset_post_type_runtime_state( $status_entity );
			SPIP_Migration_Engine::complete_migration( $status_entity, false );
			return $result;
		}

		if ( isset( $result['status'] ) && $result['status'] === 'in_progress' ) {
			return $result;
		}

		self::reset_post_type_runtime_state( $status_entity );
		SPIP_Migration_Engine::complete_migration( $status_entity, true );
		SPIP_Redis_Helper::set_summary( $status_entity, array(
			'processed' => (int) $result['processed'],
			'total'     => (int) $result['total'],
			'percent'   => $result['total'] > 0 ? round( ( $result['processed'] / $result['total'] ) * 100, 2 ) : 0,
			'status'    => 'completed',
			'skipped'   => (int) $result['skipped'],
		) );
		SPIP_Migration_Logger::log_activity(
			'articles',
			'migration_completed',
			sprintf( 'Articles migration (%s) completed: %d migrated', $post_type, $result['migrated'] ),
			array(
				'post_type' => $post_type,
				'total'     => $result['total'],
				'migrated'  => $result['migrated'],
				'failed'    => 0,
				'skipped'   => (int) $result['skipped'],
			)
		);

		return $result;
	}

	/**
	 * Reset per-entity runtime state used by resumable article migration.
	 *
	 * @param string $status_entity
	 * @return void
	 */
	private static function reset_post_type_runtime_state( $status_entity ) {
		$keys = array(
			self::STATE_STAGE,
			self::STATE_SKIPPED,
			self::STATE_EMBED_LAST_ID,
			self::STATE_EMBED_TOTAL,
			self::STATE_EMBED_PROCESSED,
			self::STATE_EMBED_UPDATED,
		);

		foreach ( $keys as $key ) {
			SPIP_Redis_Helper::clear_runtime_state( $status_entity, $key );
		}
	}

	/**
	 * Public wrapper used by purge/reset flows.
	 *
	 * @param string $post_type
	 * @return void
	 */
	public static function reset_post_type_runtime_state_for_post_type( $post_type ) {
		$post_type = sanitize_key( $post_type );
		if ( $post_type === '' ) {
			return;
		}

		self::reset_post_type_runtime_state( self::ENTITY_TYPE . '_' . $post_type );
	}

	/**
	 * Advance one resumable migration step for a post type.
	 *
	 * @param string $post_type
	 * @param string $status_entity
	 * @return array
	 */
	private static function migrate_by_post_type_step( $post_type, $status_entity ) {
		global $wpdb;

		$stage = SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_STAGE, 'prepare' );
		$stage_total = 7;

		switch ( $stage ) {
			case 'prepare':
				SPIP_Redis_Helper::set_progress( $status_entity, 0, $stage_total, 'Preparing migration' );
				$prepare = self::prepare_sql_migration();
				if ( ! $prepare['success'] ) {
					return $prepare;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'build_stage' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Preparation complete. Continuing migration...',
				);

			case 'build_stage':
				SPIP_Redis_Helper::set_progress( $status_entity, 1, $stage_total, 'Building staging set' );
				$stage_result = self::build_stage_for_post_type( $post_type );
				if ( ! $stage_result['success'] ) {
					return $stage_result;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'resolve_collisions' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Stage built. Continuing migration...',
				);

			case 'resolve_collisions':
				SPIP_Redis_Helper::set_progress( $status_entity, 2, $stage_total, 'Resolving collisions' );
				$collision_check = self::handle_post_id_collisions( $post_type, $status_entity );
				if ( ! $collision_check['success'] ) {
					return $collision_check;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_SKIPPED, (int) $collision_check['skipped'] );
				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'insert_posts' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Collision check complete. Continuing migration...',
				);

			case 'insert_posts':
				SPIP_Redis_Helper::set_progress( $status_entity, 3, $stage_total, 'Inserting posts' );
				$insert_result = self::insert_posts_from_stage( $post_type );
				if ( ! $insert_result['success'] ) {
					return $insert_result;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'insert_meta' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Posts inserted. Continuing migration...',
				);

			case 'insert_meta':
				SPIP_Redis_Helper::set_progress( $status_entity, 4, $stage_total, 'Inserting meta' );
				$meta_result = self::insert_meta_from_stage( $post_type );
				if ( ! $meta_result['success'] ) {
					return $meta_result;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'link_taxonomies' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Meta inserted. Continuing migration...',
				);

			case 'link_taxonomies':
				SPIP_Redis_Helper::set_progress( $status_entity, 5, $stage_total, 'Linking taxonomies' );
				$rel_result = self::insert_relationships_from_stage( $post_type );
				if ( ! $rel_result['success'] ) {
					return $rel_result;
				}

				SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'embedded_media' );
				return array(
					'success' => true,
					'status'  => 'in_progress',
					'message' => 'Taxonomies linked. Continuing migration...',
				);

			case 'embedded_media':
				$embed_result = self::process_embedded_media_stage( $status_entity, array( $post_type ), 300 );
				if ( ! $embed_result['success'] ) {
					return $embed_result;
				}

				if ( ! empty( $embed_result['done'] ) ) {
					SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_STAGE, 'finalize' );
				}

				return array(
					'success' => true,
					'status'  => ! empty( $embed_result['done'] ) ? 'in_progress' : 'in_progress',
					'message' => ! empty( $embed_result['done'] )
						? 'Embedded media updated. Finalizing...'
						: sprintf(
							'Updating embedded media: %d/%d',
							(int) $embed_result['processed'],
							(int) $embed_result['total']
						),
				);

			case 'finalize':
				SPIP_Redis_Helper::set_progress( $status_entity, 7, $stage_total, 'Finalizing' );
				self::bump_cache_versions();

				$total = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->prefix}" . self::STAGING_TABLE . " WHERE post_type = %s",
						$post_type
					)
				);
				$skipped = (int) SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_SKIPPED, 0 );

				SPIP_Redis_Helper::set_progress( $status_entity, $total, max( 1, $total ), 'Completed' );

				return array(
					'success'   => true,
					'total'     => $total,
					'processed' => $total,
					'migrated'  => $total,
					'failed'    => 0,
					'skipped'   => $skipped,
					'message'   => sprintf(
						'Migration completed: %d total, %d migrated, 0 failed, %d skipped',
						$total + $skipped,
						$total,
						$skipped
					),
				);
		}

		return array(
			'success' => false,
			'message' => sprintf( 'Unknown migration stage for %s: %s', $post_type, $stage ),
		);
	}

	/**
	 * Get dashboard counts for the dedicated byline phase.
	 *
	 * @return array
	 */
	public static function get_byline_phase_counts() {
		global $wpdb;

		$post_types = self::get_byline_phase_post_types();
		if ( empty( $post_types ) || ! taxonomy_exists( Content_Model::TAXONOMY_BYLINE ) ) {
			return array(
				'eligible_posts' => 0,
				'assigned_posts' => 0,
			);
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( array( 'spip_migrated', '1' ), $post_types );

		$eligible_sql = $wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm
				ON pm.post_id = p.ID
				AND pm.meta_key = %s
				AND pm.meta_value = %s
			 WHERE p.post_type IN ({$placeholders})
			 AND p.post_status NOT IN ('trash','auto-draft','inherit')",
			$params
		);
		$eligible_posts = (int) $wpdb->get_var( $eligible_sql );

		$assigned_sql = $wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm
				ON pm.post_id = p.ID
				AND pm.meta_key = %s
				AND pm.meta_value = %s
			 INNER JOIN {$wpdb->term_relationships} tr
				ON tr.object_id = p.ID
			 INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = %s
			 WHERE p.post_type IN ({$placeholders})
			 AND p.post_status NOT IN ('trash','auto-draft','inherit')",
			array_merge( array( 'spip_migrated', '1', Content_Model::TAXONOMY_BYLINE ), $post_types )
		);
		$assigned_posts = (int) $wpdb->get_var( $assigned_sql );

		return array(
			'eligible_posts' => $eligible_posts,
			'assigned_posts' => min( $eligible_posts, $assigned_posts ),
		);
	}

	/**
	 * Migrate byline assignments in a dedicated SQL-first phase.
	 *
	 * @return array
	 */
	public static function migrate_bylines() {
		$entity = self::BYLINE_ENTITY_TYPE;
		$start  = SPIP_Migration_Engine::start_migration( $entity );
		if ( ! $start['success'] ) {
			return $start;
		}

		SPIP_Migration_Logger::log_activity(
			'bylines',
			'migration_started',
			'Byline assignment started',
			array()
		);

		$result = self::migrate_bylines_sql();
		if ( ! $result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'bylines',
				'migration_failed',
				$result['message'],
				array()
			);
			SPIP_Migration_Engine::complete_migration( $entity, false );
			return $result;
		}

		SPIP_Migration_Engine::complete_migration( $entity, true );
		SPIP_Redis_Helper::set_summary( $entity, array(
			'processed' => (int) $result['processed'],
			'total'     => (int) $result['total'],
			'percent'   => $result['total'] > 0 ? round( ( $result['processed'] / $result['total'] ) * 100, 2 ) : 100,
			'status'    => 'completed',
			'skipped'   => (int) $result['skipped'],
		) );
		SPIP_Migration_Logger::log_activity(
			'bylines',
			'migration_completed',
			sprintf( 'Byline assignment completed: %d assigned, %d skipped', (int) $result['migrated'], (int) $result['skipped'] ),
			array(
				'total'    => (int) $result['total'],
				'assigned' => (int) $result['migrated'],
				'skipped'  => (int) $result['skipped'],
			)
		);

		return $result;
	}

	/**
	 * Purge dedicated byline assignments created during migration.
	 *
	 * @return array
	 */
	public static function purge_migrated_bylines() {
		global $wpdb;

		$entity     = self::BYLINE_ENTITY_TYPE;
		$post_types = self::get_byline_phase_post_types();
		if ( empty( $post_types ) || ! taxonomy_exists( Content_Model::TAXONOMY_BYLINE ) ) {
			return array(
				'success' => true,
				'deleted' => 0,
				'total'   => 0,
				'errors'  => array(),
				'message' => 'No eligible byline-supported post types found to purge.',
			);
		}

		SPIP_Redis_Helper::set_status( $entity, 'in_progress' );
		SPIP_Redis_Helper::set_progress( $entity, 0, 1, 'Purging bylines' );
		SPIP_Redis_Helper::start_timer( $entity, false );
		SPIP_Redis_Helper::clear_failed_records( $entity );

		$post_ids = self::get_migrated_byline_candidate_post_ids();
		$total    = count( $post_ids );
		if ( $total === 0 ) {
			SPIP_Redis_Helper::stop_timer( $entity );
			SPIP_Redis_Helper::set_status( $entity, 'pending' );
			SPIP_Redis_Helper::clear_progress( $entity );
			SPIP_Redis_Helper::clear_failed_records( $entity );
			return array(
				'success' => true,
				'deleted' => 0,
				'total'   => 0,
				'errors'  => array(),
				'message' => 'No migrated posts found for byline purge.',
			);
		}

		$byline_tax     = esc_sql( Content_Model::TAXONOMY_BYLINE );
		$post_table     = $wpdb->prefix . 'spip_byline_purge_posts';
		$touched_table  = $wpdb->prefix . 'spip_byline_purge_touched';
		$orphaned_table = $wpdb->prefix . 'spip_byline_purge_orphaned';

		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$post_table}" );
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$touched_table}" );
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$orphaned_table}" );

		if ( $wpdb->query( "CREATE TEMPORARY TABLE {$post_table} (post_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ||
			$wpdb->query( "CREATE TEMPORARY TABLE {$touched_table} (term_taxonomy_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ||
			$wpdb->query( "CREATE TEMPORARY TABLE {$orphaned_table} (term_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ) {
			SPIP_Redis_Helper::set_status( $entity, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity );
			return array(
				'success' => false,
				'message' => 'Failed to prepare temporary purge tables for bylines.',
			);
		}

		foreach ( array_chunk( $post_ids, 1000 ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $post_id ) {
				$placeholders[] = '(%d)';
				$values[]       = (int) $post_id;
			}

			$sql = "INSERT IGNORE INTO {$post_table} (post_id) VALUES " . implode( ',', $placeholders );
			if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
				SPIP_Redis_Helper::set_status( $entity, 'failed' );
				SPIP_Redis_Helper::stop_timer( $entity );
				return array(
					'success' => false,
					'message' => 'Failed to stage posts for byline purge.',
				);
			}
		}

		$wpdb->query( "
			INSERT IGNORE INTO {$touched_table} (term_taxonomy_id)
			SELECT DISTINCT tr.term_taxonomy_id
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$post_table} pt ON pt.post_id = tr.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = '{$byline_tax}'
		" );

		if ( $wpdb->query( "
			DELETE tr
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$post_table} pt ON pt.post_id = tr.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = '{$byline_tax}'
		" ) === false ) {
			SPIP_Redis_Helper::set_status( $entity, 'failed' );
			SPIP_Redis_Helper::stop_timer( $entity );
			return array(
				'success' => false,
				'message' => 'Failed to remove byline relationships from migrated posts.',
			);
		}

		$wpdb->query( "
			UPDATE {$wpdb->term_taxonomy} tt
			INNER JOIN {$touched_table} t ON t.term_taxonomy_id = tt.term_taxonomy_id
			SET tt.count = (
				SELECT COUNT(*) FROM {$wpdb->term_relationships} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
			)
		" );

		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$orphaned_table} (term_id)
				 SELECT DISTINCT tm.term_id
				 FROM {$wpdb->termmeta} tm
				 INNER JOIN {$wpdb->term_taxonomy} tt
				 	ON tt.term_id = tm.term_id
				 	AND tt.taxonomy = %s
				 LEFT JOIN {$wpdb->term_relationships} tr
				 	ON tr.term_taxonomy_id = tt.term_taxonomy_id
				 WHERE tm.meta_key = %s
				 AND tm.meta_value = '1'
				 AND tr.object_id IS NULL",
				Content_Model::TAXONOMY_BYLINE,
				self::BYLINE_MIGRATED_META_KEY
			)
		);

		$orphaned_term_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT term_id FROM {$orphaned_table}" ) );
		if ( ! empty( $orphaned_term_ids ) ) {
			$id_list = implode( ',', $orphaned_term_ids );
			$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id IN ({$id_list})" );
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_id IN ({$id_list}) AND taxonomy = '{$byline_tax}'" );
			$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN ({$id_list})" );
			clean_term_cache( $orphaned_term_ids, Content_Model::TAXONOMY_BYLINE );
		}

		SPIP_Redis_Helper::set_progress( $entity, $total, $total, 'Completed' );
		SPIP_Redis_Helper::stop_timer( $entity );
		SPIP_Redis_Helper::set_status( $entity, 'pending' );
		SPIP_Redis_Helper::clear_progress( $entity );
		SPIP_Redis_Helper::clear_failed_records( $entity );

		return array(
			'success' => true,
			'deleted' => $total,
			'total'   => $total,
			'errors'  => array(),
			'message' => sprintf( 'Purged byline assignments from %d migrated posts.', $total ),
		);
	}

	/**
	 * Run dedicated SQL-first byline assignment.
	 *
	 * @return array
	 */
	private static function migrate_bylines_sql() {
		global $wpdb;

		if ( ! taxonomy_exists( Content_Model::TAXONOMY_BYLINE ) ) {
			return array(
				'success' => false,
				'message' => 'Byline taxonomy is not registered.',
			);
		}

		$access = self::validate_spip_access();
		if ( ! $access['success'] ) {
			return $access;
		}

		$entity     = self::BYLINE_ENTITY_TYPE;
		$stage_total = 5;
		SPIP_Redis_Helper::set_progress( $entity, 0, $stage_total, 'Collecting migrated posts' );
		SPIP_Redis_Helper::clear_failed_records( $entity );

		$rows_result = self::get_byline_phase_rows();
		if ( ! $rows_result['success'] ) {
			return $rows_result;
		}

		$rows  = $rows_result['rows'];
		$total = count( $rows );
		if ( $total === 0 ) {
			SPIP_Redis_Helper::set_progress( $entity, $stage_total, $stage_total, 'Completed' );
			return array(
				'success'   => true,
				'total'     => 0,
				'processed' => 0,
				'migrated'  => 0,
				'failed'    => 0,
				'skipped'   => 0,
				'message'   => 'No migrated posts are ready for byline assignment.',
			);
		}

		$desired_terms = array();
		$assignments   = array();
		$skipped       = 0;

		foreach ( $rows as $row ) {
			$post_id    = (int) $row['post_id'];
			$user_id    = (int) $row['post_author'];
			$ps_name    = self::normalize_byline_name( isset( $row['spip_ps'] ) ? (string) $row['spip_ps'] : '' );
			$author_name = self::normalize_byline_name( isset( $row['display_name'] ) ? (string) $row['display_name'] : '' );

			if ( $author_name === '' ) {
				$author_name = self::normalize_byline_name( isset( $row['user_login'] ) ? (string) $row['user_login'] : '' );
			}

			if ( $ps_name !== '' ) {
				$desired_key = self::build_byline_assignment_key( $ps_name, 0 );
				if ( ! isset( $desired_terms[ $desired_key ] ) ) {
					$desired_terms[ $desired_key ] = array(
						'name'        => $ps_name,
						'name_key'    => self::normalize_byline_name( $ps_name ),
						'expected_slug' => sanitize_title( $ps_name ),
						'user_id'     => 0,
						'source'      => 'ps',
						'link_user'   => false,
					);
				}
			} else {
				if ( $author_name === '' || $user_id <= 0 ) {
					$skipped++;
					SPIP_Redis_Helper::add_failed_record( $entity, $post_id, 'No PS or fallback author available for byline assignment.' );
					continue;
				}

				$desired_key = self::build_byline_assignment_key( $author_name, $user_id );
				if ( ! isset( $desired_terms[ $desired_key ] ) ) {
					$desired_terms[ $desired_key ] = array(
						'name'        => $author_name,
						'name_key'    => self::normalize_byline_name( $author_name ),
						'expected_slug' => sanitize_title( $author_name ),
						'user_id'     => $user_id,
						'source'      => 'author',
						'link_user'   => true,
					);
				}
			}

			$assignments[] = array(
				'post_id'     => $post_id,
				'desired_key' => $desired_key,
			);
		}

		SPIP_Redis_Helper::set_progress( $entity, 1, $stage_total, 'Resolving byline terms' );

		if ( empty( $assignments ) || empty( $desired_terms ) ) {
			return array(
				'success'   => true,
				'total'     => $total,
				'processed' => $total,
				'migrated'  => 0,
				'failed'    => 0,
				'skipped'   => $skipped,
				'message'   => sprintf( 'No byline assignments were created. %d post(s) skipped.', $skipped ),
			);
		}

		$term_result = self::ensure_byline_terms_for_phase_assignments( $desired_terms );
		if ( ! $term_result['success'] ) {
			return $term_result;
		}

		$assignment_rows = array();
		foreach ( $assignments as $assignment ) {
			$desired_key = $assignment['desired_key'];
			if ( empty( $term_result['term_taxonomy_ids'][ $desired_key ] ) ) {
				$skipped++;
				SPIP_Redis_Helper::add_failed_record( $entity, (int) $assignment['post_id'], 'Resolved byline term was missing a taxonomy row.' );
				continue;
			}

			$assignment_rows[] = array(
				'post_id'          => (int) $assignment['post_id'],
				'term_taxonomy_id' => (int) $term_result['term_taxonomy_ids'][ $desired_key ],
			);
		}

		SPIP_Redis_Helper::set_progress( $entity, 2, $stage_total, 'Replacing existing byline relationships' );

		$assignment_result = self::replace_byline_relationships_for_posts( $assignment_rows );
		if ( ! $assignment_result['success'] ) {
			return $assignment_result;
		}

		SPIP_Redis_Helper::set_progress( $entity, 3, $stage_total, 'Refreshing taxonomy counts' );

		if ( ! empty( $term_result['term_ids'] ) ) {
			clean_term_cache( array_values( array_unique( array_map( 'intval', $term_result['term_ids'] ) ) ), Content_Model::TAXONOMY_BYLINE );
		}

		SPIP_Redis_Helper::set_progress( $entity, 4, $stage_total, 'Finalizing' );
		self::bump_cache_versions();
		SPIP_Redis_Helper::set_progress( $entity, $stage_total, $stage_total, 'Completed' );

		$assigned = count( $assignment_rows );

		return array(
			'success'   => true,
			'total'     => $total,
			'processed' => $total,
			'migrated'  => $assigned,
			'failed'    => 0,
			'skipped'   => $skipped,
			'message'   => sprintf( 'Byline assignment completed: %d assigned, %d skipped.', $assigned, $skipped ),
		);
	}

	/**
	 * Fetch migrated posts eligible for the dedicated byline phase.
	 *
	 * @return array
	 */
	private static function get_byline_phase_rows() {
		global $wpdb;

		$post_types = self::get_byline_phase_post_types();
		if ( empty( $post_types ) ) {
			return array(
				'success' => true,
				'rows'    => array(),
			);
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( array( 'spip_migrated', '1', 'spip_id' ), $post_types );

		$sql = $wpdb->prepare(
			"SELECT p.ID AS post_id,
			        p.post_author,
			        CAST(pm_spip.meta_value AS UNSIGNED) AS spip_id,
			        u.display_name,
			        u.user_login
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm
			 	ON pm.post_id = p.ID
			 	AND pm.meta_key = %s
			 	AND pm.meta_value = %s
			 INNER JOIN {$wpdb->postmeta} pm_spip
			 	ON pm_spip.post_id = p.ID
			 	AND pm_spip.meta_key = %s
			 LEFT JOIN {$wpdb->users} u
			 	ON u.ID = p.post_author
			 WHERE p.post_type IN ({$placeholders})
			 AND p.post_status NOT IN ('trash','auto-draft','inherit')
			 ORDER BY p.ID ASC",
			$params
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( empty( $rows ) ) {
			return array(
				'success' => true,
				'rows'    => array(),
			);
		}

		$spip_ids = array_values( array_unique( array_filter( array_map( 'intval', wp_list_pluck( $rows, 'spip_id' ) ) ) ) );
		$ps_lookup = array();

		if ( ! empty( $spip_ids ) ) {
			$articles_table = self::get_spip_table_name( 'articles' );
			foreach ( array_chunk( $spip_ids, 1000 ) as $chunk ) {
				$id_list = implode( ',', array_map( 'intval', $chunk ) );
				$result = SPIP_Database::execute_sql(
					"SELECT id_article, COALESCE(ps, '') AS ps
					 FROM {$articles_table}
					 WHERE id_article IN ({$id_list})",
					true
				);

				if ( ! $result['success'] ) {
					return array(
						'success' => false,
						'message' => sprintf( 'Failed to read SPIP PS values: %s', $result['message'] ),
					);
				}

				foreach ( (array) $result['rows'] as $spip_row ) {
					$ps_lookup[ (int) $spip_row['id_article'] ] = isset( $spip_row['ps'] ) ? (string) $spip_row['ps'] : '';
				}
			}
		}

		foreach ( $rows as &$row ) {
			$spip_id = isset( $row['spip_id'] ) ? (int) $row['spip_id'] : 0;
			$row['spip_ps'] = isset( $ps_lookup[ $spip_id ] ) ? $ps_lookup[ $spip_id ] : '';
		}
		unset( $row );

		return array(
			'success' => true,
			'rows'    => $rows,
		);
	}

	/**
	 * Get migrated post IDs eligible for byline purge.
	 *
	 * @return array
	 */
	private static function get_migrated_byline_candidate_post_ids() {
		global $wpdb;

		$post_types = self::get_byline_phase_post_types();
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$params       = array_merge( array( 'spip_migrated', '1' ), $post_types );

		$sql = $wpdb->prepare(
			"SELECT DISTINCT p.ID
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm
			 	ON pm.post_id = p.ID
			 	AND pm.meta_key = %s
			 	AND pm.meta_value = %s
			 WHERE p.post_type IN ({$placeholders})
			 AND p.post_status NOT IN ('trash','auto-draft','inherit')",
			$params
		);

		return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	}

	/**
	 * Post types whose migrated posts should receive dedicated byline assignments.
	 *
	 * @return array
	 */
	private static function get_byline_phase_post_types() {
		$post_types = array( 'post', 'opinion', 'announcement', 'advertorial' );

		return array_values(
			array_filter(
				$post_types,
				function( $post_type ) {
					return post_type_exists( $post_type ) && self::should_assign_bylines( $post_type );
				}
			)
		);
	}

	/**
	 * Replace byline relationships for migrated posts in bulk.
	 *
	 * @param array $assignment_rows Assignment rows.
	 * @return array
	 */
	private static function replace_byline_relationships_for_posts( $assignment_rows ) {
		global $wpdb;

		if ( empty( $assignment_rows ) ) {
			return array(
				'success'  => true,
				'assigned' => 0,
			);
		}

		$assign_table  = $wpdb->prefix . 'spip_byline_assign_phase';
		$post_table    = $wpdb->prefix . 'spip_byline_posts_phase';
		$touched_table = $wpdb->prefix . 'spip_byline_touched_phase';
		$byline_tax    = esc_sql( Content_Model::TAXONOMY_BYLINE );

		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$assign_table}" );
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$post_table}" );
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$touched_table}" );

		if ( $wpdb->query( "CREATE TEMPORARY TABLE {$assign_table} (object_id BIGINT UNSIGNED PRIMARY KEY, term_taxonomy_id BIGINT UNSIGNED NOT NULL, KEY term_taxonomy_id (term_taxonomy_id)) ENGINE=InnoDB" ) === false ||
			$wpdb->query( "CREATE TEMPORARY TABLE {$post_table} (post_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ||
			$wpdb->query( "CREATE TEMPORARY TABLE {$touched_table} (term_taxonomy_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB" ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to prepare temporary tables for byline assignment.',
			);
		}

		foreach ( array_chunk( $assignment_rows, 500 ) as $chunk ) {
			$assign_placeholders = array();
			$assign_values       = array();
			$post_placeholders   = array();
			$post_values         = array();

			foreach ( $chunk as $row ) {
				$assign_placeholders[] = '(%d,%d)';
				$assign_values[]       = (int) $row['post_id'];
				$assign_values[]       = (int) $row['term_taxonomy_id'];
				$post_placeholders[]   = '(%d)';
				$post_values[]         = (int) $row['post_id'];
			}

			$assign_sql = "INSERT INTO {$assign_table} (object_id, term_taxonomy_id) VALUES " . implode( ',', $assign_placeholders );
			$post_sql   = "INSERT IGNORE INTO {$post_table} (post_id) VALUES " . implode( ',', $post_placeholders );

			if ( $wpdb->query( $wpdb->prepare( $assign_sql, $assign_values ) ) === false ||
				$wpdb->query( $wpdb->prepare( $post_sql, $post_values ) ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to stage byline assignments.',
				);
			}
		}

		$wpdb->query( "
			INSERT IGNORE INTO {$touched_table} (term_taxonomy_id)
			SELECT DISTINCT tr.term_taxonomy_id
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$post_table} pt ON pt.post_id = tr.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = '{$byline_tax}'
		" );

		if ( $wpdb->query( "
			DELETE tr
			FROM {$wpdb->term_relationships} tr
			INNER JOIN {$post_table} pt ON pt.post_id = tr.object_id
			INNER JOIN {$wpdb->term_taxonomy} tt
				ON tt.term_taxonomy_id = tr.term_taxonomy_id
				AND tt.taxonomy = '{$byline_tax}'
		" ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to clear existing byline relationships.',
			);
		}

		if ( $wpdb->query( "
			INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order)
			SELECT object_id, term_taxonomy_id, 0
			FROM {$assign_table}
		" ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to insert byline relationships.',
			);
		}

		$wpdb->query( "
			INSERT IGNORE INTO {$touched_table} (term_taxonomy_id)
			SELECT DISTINCT term_taxonomy_id
			FROM {$assign_table}
		" );

		$wpdb->query( "
			UPDATE {$wpdb->term_taxonomy} tt
			INNER JOIN {$touched_table} t ON t.term_taxonomy_id = tt.term_taxonomy_id
			SET tt.count = (
				SELECT COUNT(*)
				FROM {$wpdb->term_relationships} tr
				WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
			)
		" );

		return array(
			'success'  => true,
			'assigned' => count( $assignment_rows ),
		);
	}

	/**
	 * Ensure byline terms exist for the dedicated migration phase.
	 *
	 * @param array $desired_terms Desired term definitions.
	 * @return array
	 */
	private static function ensure_byline_terms_for_phase_assignments( $desired_terms ) {
		global $wpdb;

		$taxonomy = esc_sql( Content_Model::TAXONOMY_BYLINE );
		$existing_rows = $wpdb->get_results(
			"SELECT t.term_id, t.name, t.slug, tt.term_taxonomy_id,
			        MAX(CASE WHEN tm.meta_key = 'byline_user_id' THEN CAST(tm.meta_value AS UNSIGNED) ELSE 0 END) AS byline_user_id
			 FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt
			 	ON tt.term_id = t.term_id
			 	AND tt.taxonomy = '{$taxonomy}'
			 LEFT JOIN {$wpdb->termmeta} tm
			 	ON tm.term_id = t.term_id
			 	AND tm.meta_key = 'byline_user_id'
			 GROUP BY t.term_id, t.name, t.slug, tt.term_taxonomy_id",
			ARRAY_A
		);

		$existing_by_user = array();
		$existing_by_slug = array();
		$existing_by_name = array();
		$used_slugs       = array();

		foreach ( (array) $existing_rows as $row ) {
			$record = array(
				'term_id'          => (int) $row['term_id'],
				'term_taxonomy_id' => (int) $row['term_taxonomy_id'],
				'name'             => (string) $row['name'],
				'name_key'         => self::normalize_byline_name( $row['name'] ),
				'slug'             => (string) $row['slug'],
				'user_id'          => (int) $row['byline_user_id'],
			);

			if ( $record['user_id'] > 0 && ! isset( $existing_by_user[ $record['user_id'] ] ) ) {
				$existing_by_user[ $record['user_id'] ] = $record;
			}
			if ( ! isset( $existing_by_slug[ $record['slug'] ] ) ) {
				$existing_by_slug[ $record['slug'] ] = $record;
			}
			if ( ! isset( $existing_by_name[ $record['name_key'] ] ) ) {
				$existing_by_name[ $record['name_key'] ] = array();
			}
			$existing_by_name[ $record['name_key'] ][] = $record;
			$used_slugs[ $record['slug'] ] = true;
		}

		$term_taxonomy_ids = array();
		$term_ids          = array();
		$terms_to_create   = array();
		$user_links        = array();
		$migrated_term_ids = array();

		foreach ( $desired_terms as $desired_key => $desired ) {
			$match         = null;
			$name_key      = $desired['name_key'];
			$expected_slug = isset( $desired['expected_slug'] ) ? (string) $desired['expected_slug'] : '';
			$user_id       = (int) $desired['user_id'];
			$is_author     = isset( $desired['source'] ) && $desired['source'] === 'author';

			if ( $is_author && $user_id > 0 && isset( $existing_by_user[ $user_id ] ) ) {
				$match = $existing_by_user[ $user_id ];
			}

			if ( null === $match && $expected_slug !== '' && isset( $existing_by_slug[ $expected_slug ] ) ) {
				$candidate = $existing_by_slug[ $expected_slug ];
				if ( ! $is_author || ( (int) $candidate['user_id'] === 0 || (int) $candidate['user_id'] === $user_id ) ) {
					$match = $candidate;
				}
			}

			if ( null === $match && ! $is_author && isset( $existing_by_name[ $name_key ] ) ) {
				$match = $existing_by_name[ $name_key ][0];
			}

			if ( null !== $match ) {
				$term_taxonomy_ids[ $desired_key ] = (int) $match['term_taxonomy_id'];
				$term_ids[ $desired_key ]          = (int) $match['term_id'];

				if ( $is_author && ! empty( $desired['link_user'] ) && $user_id > 0 && (int) $match['user_id'] === 0 && $match['slug'] === $expected_slug ) {
					$user_links[ (int) $match['term_id'] ] = $user_id;
				}
				continue;
			}

			$base_slug = $expected_slug !== '' ? $expected_slug : sanitize_title( $desired['name'] );
			if ( $base_slug === '' ) {
				$base_slug = 'byline-' . md5( $desired_key );
			}

			$slug = self::generate_unique_byline_slug( $base_slug, $used_slugs, true );
			$used_slugs[ $slug ] = true;
			$terms_to_create[] = array(
				'desired_key' => $desired_key,
				'name'        => $desired['name'],
				'slug'        => $slug,
				'user_id'     => $user_id,
				'link_user'   => ! empty( $desired['link_user'] ) && $slug === $expected_slug,
			);
		}

		if ( ! empty( $terms_to_create ) ) {
			$created_by_slug = array();

			foreach ( array_chunk( $terms_to_create, 200 ) as $chunk ) {
				$placeholders = array();
				$values       = array();

				foreach ( $chunk as $row ) {
					$placeholders[] = '(%s,%s,%d)';
					$values[]       = $row['name'];
					$values[]       = $row['slug'];
					$values[]       = 0;
					$created_by_slug[ $row['slug'] ] = $row;
				}

				$sql = "INSERT INTO {$wpdb->terms} (name, slug, term_group) VALUES " . implode( ',', $placeholders );
				if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
					return array(
						'success' => false,
						'message' => 'Failed to create byline terms.',
					);
				}
			}

			$created_slugs = array_values( array_unique( array_column( $terms_to_create, 'slug' ) ) );
			$created_terms = array();
			foreach ( array_chunk( $created_slugs, 200 ) as $slug_chunk ) {
				$placeholders = implode( ',', array_fill( 0, count( $slug_chunk ), '%s' ) );
				$sql          = "SELECT term_id, slug FROM {$wpdb->terms} WHERE slug IN ({$placeholders})";
				$rows         = $wpdb->get_results( $wpdb->prepare( $sql, $slug_chunk ), ARRAY_A );
				foreach ( (array) $rows as $row ) {
					$created_terms[ $row['slug'] ] = (int) $row['term_id'];
				}
			}

			if ( ! empty( $created_terms ) ) {
				$term_ids_to_insert = array_values( array_unique( array_values( $created_terms ) ) );
				$tt_placeholders    = array();
				$tt_values          = array();

				foreach ( $term_ids_to_insert as $term_id ) {
					$tt_placeholders[] = '(%d,%s,%s,%d,%d)';
					$tt_values[]       = $term_id;
					$tt_values[]       = $taxonomy;
					$tt_values[]       = '';
					$tt_values[]       = 0;
					$tt_values[]       = 0;
				}

				$tt_sql = "INSERT IGNORE INTO {$wpdb->term_taxonomy} (term_id, taxonomy, description, parent, count) VALUES " . implode( ',', $tt_placeholders );
				if ( $wpdb->query( $wpdb->prepare( $tt_sql, $tt_values ) ) === false ) {
					return array(
						'success' => false,
						'message' => 'Failed to create byline taxonomy rows.',
					);
				}

				$term_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT term_id, term_taxonomy_id
						 FROM {$wpdb->term_taxonomy}
						 WHERE taxonomy = %s
						 AND term_id IN (" . implode( ',', array_fill( 0, count( $term_ids_to_insert ), '%d' ) ) . ')',
						array_merge( array( Content_Model::TAXONOMY_BYLINE ), $term_ids_to_insert )
					),
					ARRAY_A
				);

				$tt_by_term_id = array();
				foreach ( (array) $term_rows as $term_row ) {
					$tt_by_term_id[ (int) $term_row['term_id'] ] = (int) $term_row['term_taxonomy_id'];
				}

				foreach ( $created_terms as $slug => $term_id ) {
					if ( empty( $created_by_slug[ $slug ] ) ) {
						continue;
					}

					$created = $created_by_slug[ $slug ];
					$term_ids[ $created['desired_key'] ] = (int) $term_id;
					$term_taxonomy_ids[ $created['desired_key'] ] = isset( $tt_by_term_id[ $term_id ] ) ? (int) $tt_by_term_id[ $term_id ] : 0;
					$migrated_term_ids[] = (int) $term_id;

					if ( ! empty( $created['link_user'] ) && (int) $created['user_id'] > 0 ) {
						$user_links[ (int) $term_id ] = (int) $created['user_id'];
					}
				}
			}
		}

		if ( ! empty( $migrated_term_ids ) ) {
			$placeholders = array();
			$values       = array();
			foreach ( array_unique( $migrated_term_ids ) as $term_id ) {
				$placeholders[] = '(%d,%s,%s)';
				$values[]       = (int) $term_id;
				$values[]       = self::BYLINE_MIGRATED_META_KEY;
				$values[]       = '1';
			}

			$sql = "INSERT INTO {$wpdb->termmeta} (term_id, meta_key, meta_value) VALUES " . implode( ',', $placeholders );
			if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to mark migration-created bylines.',
				);
			}
		}

		if ( ! empty( $user_links ) ) {
			$term_ids_for_meta = array_keys( $user_links );
			$wpdb->query(
				"DELETE FROM {$wpdb->termmeta}
				 WHERE meta_key = 'byline_user_id'
				 AND term_id IN (" . implode( ',', array_map( 'intval', $term_ids_for_meta ) ) . ')'
			);

			$placeholders = array();
			$values       = array();
			foreach ( $user_links as $term_id => $user_id ) {
				$placeholders[] = '(%d,%s,%s)';
				$values[]       = (int) $term_id;
				$values[]       = 'byline_user_id';
				$values[]       = (string) (int) $user_id;
			}

			$sql = "INSERT INTO {$wpdb->termmeta} (term_id, meta_key, meta_value) VALUES " . implode( ',', $placeholders );
			if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to update byline user links.',
				);
			}
		}

		return array(
			'success'           => true,
			'term_taxonomy_ids' => array_filter( $term_taxonomy_ids ),
			'term_ids'          => array_filter( $term_ids ),
		);
	}

	/**
	 * SQL-first migration for a specific post type.
	 *
	 * @param string $post_type Target post type.
	 * @param string $status_entity Status key.
	 * @return array
	 */
	private static function migrate_by_post_type_sql( $post_type, $status_entity ) {
		global $wpdb;

		$stage_total = 7;
		SPIP_Redis_Helper::set_progress( $status_entity, 0, $stage_total, 'Preparing migration' );

		$prepare = self::prepare_sql_migration();
		if ( ! $prepare['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Preparation failed (%s): %s', $post_type, $prepare['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $prepare['message'] );
			return $prepare;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 1, $stage_total, 'Building staging set' );
		$stage = self::build_stage_for_post_type( $post_type );
		if ( ! $stage['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Staging failed (%s): %s', $post_type, $stage['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $stage['message'] );
			return $stage;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 2, $stage_total, 'Resolving collisions' );
		$collision_check = self::handle_post_id_collisions( $post_type, $status_entity );
		if ( ! $collision_check['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Collision check failed (%s): %s', $post_type, $collision_check['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $collision_check['message'] );
			return $collision_check;
		}

		$total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}" . self::STAGING_TABLE . " WHERE post_type = %s",
			$post_type
		) );
		SPIP_Redis_Helper::set_progress( $status_entity, 0, max( 1, $total ) );

		SPIP_Redis_Helper::set_progress( $status_entity, 3, $stage_total, 'Inserting posts' );
		$insert_result = self::insert_posts_from_stage( $post_type );
		if ( ! $insert_result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Post insert failed (%s): %s', $post_type, $insert_result['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $insert_result['message'] );
			return $insert_result;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 4, $stage_total, 'Inserting meta' );
		$meta_result = self::insert_meta_from_stage( $post_type );
		if ( ! $meta_result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Meta insert failed (%s): %s', $post_type, $meta_result['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $meta_result['message'] );
			return $meta_result;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 5, $stage_total, 'Linking taxonomies' );
		$rel_result = self::insert_relationships_from_stage( $post_type );
		if ( ! $rel_result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Relationship insert failed (%s): %s', $post_type, $rel_result['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $rel_result['message'] );
			return $rel_result;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 6, $stage_total, 'Updating embedded media' );
		$embed_result = self::replace_embedded_media_in_posts( array( $post_type ) );
		if ( ! $embed_result['success'] ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_failed',
				sprintf( 'Embedded media update failed (%s): %s', $post_type, $embed_result['message'] ),
				array( 'post_type' => $post_type )
			);
			SPIP_Redis_Helper::add_failed_record( $status_entity, 0, $embed_result['message'] );
			return $embed_result;
		}

		SPIP_Redis_Helper::set_progress( $status_entity, 7, $stage_total, 'Finalizing' );
		self::bump_cache_versions();

		SPIP_Redis_Helper::set_progress( $status_entity, $total, max( 1, $total ), 'Completed' );

		return array(
			'success'   => true,
			'total'     => $total,
			'processed' => $total,
			'migrated'  => $total,
			'failed'    => 0,
			'skipped'   => $collision_check['skipped'],
			'message'   => sprintf(
				'Migration completed: %d total, %d migrated, 0 failed, %d skipped',
				$total + (int) $collision_check['skipped'],
				$total,
				(int) $collision_check['skipped']
			),
		);
	}

	/**
	 * Prepare SQL-first migration: mapping tables and staging table.
	 *
	 * @return array
	 */
	private static function prepare_sql_migration() {
		$access = self::validate_spip_access();
		if ( ! $access['success'] ) {
			return $access;
		}

		$mapping = self::ensure_mapping_tables();
		if ( ! $mapping['success'] ) {
			return $mapping;
		}

		return self::ensure_staging_table();
	}

	/**
	 * Validate SPIP connection and table access.
	 *
	 * @return array
	 */
	private static function validate_spip_access() {
		$settings = SPIP_Migrator_Settings::get_settings();
		$host = isset( $settings['spip_db_host'] ) ? $settings['spip_db_host'] : '';
		$db   = isset( $settings['spip_db_name'] ) ? $settings['spip_db_name'] : '';
		$user = isset( $settings['spip_db_user'] ) ? $settings['spip_db_user'] : '';

		$checks = array(
			'articles'      => 'SELECT 1 FROM %s LIMIT 1',
			'urls'          => 'SELECT 1 FROM %s LIMIT 1',
			'auteurs_liens' => 'SELECT 1 FROM %s LIMIT 1',
			'auteurs'       => 'SELECT 1 FROM %s LIMIT 1',
			'mots_liens'    => 'SELECT 1 FROM %s LIMIT 1',
			'documents'     => 'SELECT 1 FROM %s LIMIT 1',
		);

		foreach ( $checks as $table => $sql_tpl ) {
			$table_name = self::get_spip_table_name( $table );
			$sql = sprintf( $sql_tpl, $table_name );
			$result = SPIP_Database::execute_sql( $sql, true );
			if ( ! $result['success'] ) {
				return array(
					'success' => false,
					'message' => sprintf(
						'SPIP access failed for %s: %s (host=%s, db=%s, user=%s)',
						$table_name,
						$result['message'],
						$host,
						$db,
						$user
					),
				);
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Ensure mapping tables exist and are populated from Phase 1/1.5 meta.
	 *
	 * @return array
	 */
	private static function ensure_mapping_tables() {
		global $wpdb;

		$user_map = $wpdb->prefix . self::USER_MAP_TABLE;
		$term_map = $wpdb->prefix . self::TERM_MAP_TABLE;

		$charset = $wpdb->get_charset_collate();
		$user_sql = "CREATE TABLE IF NOT EXISTS {$user_map} (
			spip_id BIGINT UNSIGNED NOT NULL,
			wp_id BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY (spip_id),
			KEY wp_id (wp_id)
		) {$charset}";

		$term_sql = "CREATE TABLE IF NOT EXISTS {$term_map} (
			spip_id BIGINT UNSIGNED NOT NULL,
			term_id BIGINT UNSIGNED NOT NULL,
			term_taxonomy_id BIGINT UNSIGNED NOT NULL,
			taxonomy VARCHAR(32) NOT NULL,
			PRIMARY KEY (spip_id, taxonomy),
			KEY term_taxonomy_id (term_taxonomy_id),
			KEY taxonomy (taxonomy)
		) {$charset}";

		if ( $wpdb->query( $user_sql ) === false || $wpdb->query( $term_sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to create mapping tables.',
			);
		}

		$user_insert = "
			INSERT INTO {$user_map} (spip_id, wp_id)
			SELECT CAST(um.meta_value AS UNSIGNED) AS spip_id, um.user_id AS wp_id
			FROM {$wpdb->usermeta} um
			WHERE um.meta_key = 'spip_id'
			ON DUPLICATE KEY UPDATE wp_id = VALUES(wp_id)
		";
		if ( $wpdb->query( $user_insert ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to populate user mapping table.',
			);
		}

		$term_insert = "
			INSERT INTO {$term_map} (spip_id, term_id, term_taxonomy_id, taxonomy)
			SELECT CAST(tm.meta_value AS UNSIGNED) AS spip_id, tt.term_id, tt.term_taxonomy_id, tt.taxonomy
			FROM {$wpdb->termmeta} tm
			INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
			WHERE tm.meta_key = 'spip_id'
			ON DUPLICATE KEY UPDATE term_id = VALUES(term_id), term_taxonomy_id = VALUES(term_taxonomy_id)
		";
		if ( $wpdb->query( $term_insert ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to populate term mapping table.',
			);
		}

		return array(
			'success' => true,
		);
	}

	/**
	 * Ensure staging table exists.
	 *
	 * @return array
	 */
	private static function ensure_staging_table() {
		global $wpdb;

		$table = $wpdb->prefix . self::STAGING_TABLE;
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			spip_id BIGINT UNSIGNED NOT NULL,
			rubrique_id BIGINT UNSIGNED NOT NULL,
			post_type VARCHAR(32) NOT NULL,
			spip_author_id BIGINT UNSIGNED NULL,
			post_author BIGINT UNSIGNED NOT NULL,
			post_status VARCHAR(20) NOT NULL,
			post_date DATETIME NOT NULL,
			post_modified DATETIME NOT NULL,
			post_title TEXT NOT NULL,
			post_content LONGTEXT NOT NULL,
			post_excerpt TEXT NOT NULL,
			slug_raw VARCHAR(255) NOT NULL,
			slug_final VARCHAR(255) NOT NULL,
			spip_ps LONGTEXT NULL,
			virtuel LONGTEXT NULL,
			PRIMARY KEY (spip_id, post_type),
			KEY post_type (post_type),
			KEY slug_final (slug_final),
			KEY rubrique_id (rubrique_id)
		) {$charset}";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to create staging table.',
			);
		}

		$column_exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA = %s
				AND TABLE_NAME = %s
				AND COLUMN_NAME = 'spip_author_id'",
				DB_NAME,
				$table
			)
		);
		if ( $column_exists === 0 ) {
			$alter = "ALTER TABLE {$table} ADD COLUMN spip_author_id BIGINT UNSIGNED NULL AFTER post_type";
			if ( $wpdb->query( $alter ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to alter staging table for spip_author_id.',
				);
			}
		}

		$ps_column_exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.COLUMNS
				WHERE TABLE_SCHEMA = %s
				AND TABLE_NAME = %s
				AND COLUMN_NAME = 'spip_ps'",
				DB_NAME,
				$table
			)
		);
		if ( $ps_column_exists === 0 ) {
			$alter = "ALTER TABLE {$table} ADD COLUMN spip_ps LONGTEXT NULL AFTER slug_final";
			if ( $wpdb->query( $alter ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to alter staging table for spip_ps.',
				);
			}
		}

		return array(
			'success' => true,
		);
	}

	/**
	 * Build staging rows for a post type using mapping rules.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function build_stage_for_post_type( $post_type ) {
		global $wpdb;

		$config = self::get_rubrique_mapping();
		$rules  = isset( $config[ self::RULES_KEY ] ) && is_array( $config[ self::RULES_KEY ] )
			? $config[ self::RULES_KEY ]
			: self::get_rubrique_mapping_rows();
		$rules = self::get_ordered_rules( $rules );
		$default_post_type = isset( $config['default_post_type'] ) ? $config['default_post_type'] : 'post';

		if ( empty( $rules ) && $post_type !== $default_post_type ) {
			return array(
				'success' => false,
				'message' => sprintf( 'No routing rules are configured for post type "%s".', $post_type ),
			);
		}

		$prior_conditions = array();
		$default_author = self::get_default_author_id();

		$articles_table = self::get_spip_table_name( 'articles' );
		$urls_table     = self::get_spip_table_name( 'urls' );
		$authors_table  = self::get_spip_table_name( 'auteurs_liens' );

		$status_expr = self::build_status_sql();
		$slug_expr   = self::build_slug_sql_spip( $urls_table );
		$date_expr   = "COALESCE(NULLIF(a.date, '0000-00-00 00:00:00'), NOW())";
		$modified_expr = "COALESCE(NULLIF(a.date_modif, '0000-00-00 00:00:00'), {$date_expr})";
		$author_subquery = "
			(SELECT al_inner.id_objet, MIN(al_inner.id_auteur) AS id_auteur
			 FROM {$authors_table} al_inner
			 WHERE al_inner.objet = 'article'
			 GROUP BY al_inner.id_objet)";

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$delete_sql = $wpdb->prepare(
			"DELETE FROM {$stage_table} WHERE post_type = %s",
			$post_type
		);
		if ( $wpdb->query( $delete_sql ) === false ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to clear staging rows. %s', $wpdb->last_error ),
			);
		}

		$all_rows = array();
		foreach ( $rules as $rule ) {
			$condition = self::build_rule_condition( $rule );
			if ( $condition !== '' ) {
				$prior_conditions[] = $condition;
			}

			if ( empty( $rule['post_type'] ) || $rule['post_type'] !== $post_type ) {
				continue;
			}

			$where = self::build_rule_where( $rule, array_slice( $prior_conditions, 0, -1 ) );
			if ( $where === '' ) {
				continue;
			}

			$sql = "
				SELECT
					a.id_article AS spip_id,
					a.id_rubrique AS rubrique_id,
					al.id_auteur AS spip_author_id,
					{$status_expr} AS post_status,
					{$date_expr} AS post_date,
					{$modified_expr} AS post_modified,
					COALESCE(a.titre, '') AS post_title,
					COALESCE(a.texte, '') AS post_content,
					COALESCE(NULLIF(a.chapo, ''), a.descriptif, '') AS post_excerpt,
					{$slug_expr} AS slug_raw,
					COALESCE(a.ps, '') AS spip_ps,
					a.virtuel AS virtuel
				FROM {$articles_table} a
				LEFT JOIN {$author_subquery} al ON al.id_objet = a.id_article
				WHERE {$where}
			";

			$result = SPIP_Database::execute_sql( $sql, true );
			if ( ! $result['success'] ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to read SPIP articles: %s', $result['message'] ),
				);
			}

			if ( ! empty( $result['rows'] ) ) {
				$all_rows = array_merge( $all_rows, $result['rows'] );
			}
		}

		if ( $post_type === $default_post_type ) {
			$remaining_where = '';
			if ( ! empty( $prior_conditions ) ) {
				$remaining_where = 'NOT (' . implode( ' OR ', $prior_conditions ) . ')';
			}

			$sql = "
				SELECT
					a.id_article AS spip_id,
					a.id_rubrique AS rubrique_id,
					al.id_auteur AS spip_author_id,
					{$status_expr} AS post_status,
					{$date_expr} AS post_date,
					{$modified_expr} AS post_modified,
					COALESCE(a.titre, '') AS post_title,
					COALESCE(a.texte, '') AS post_content,
					COALESCE(NULLIF(a.chapo, ''), a.descriptif, '') AS post_excerpt,
					{$slug_expr} AS slug_raw,
					COALESCE(a.ps, '') AS spip_ps,
					a.virtuel AS virtuel
				FROM {$articles_table} a
				LEFT JOIN {$author_subquery} al ON al.id_objet = a.id_article
				" . ( $remaining_where ? "WHERE {$remaining_where}" : '' ) . "
			";

			$result = SPIP_Database::execute_sql( $sql, true );
			if ( ! $result['success'] ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to read SPIP articles: %s', $result['message'] ),
				);
			}

			if ( ! empty( $result['rows'] ) ) {
				$all_rows = array_merge( $all_rows, $result['rows'] );
			}
		}

		if ( empty( $all_rows ) ) {
			return array(
				'success' => false,
				'message' => 'No staging rows found for the selected post type.',
			);
		}

		$insert_result = self::insert_stage_rows( $post_type, $default_author, $all_rows );
		if ( ! $insert_result['success'] ) {
			return $insert_result;
		}

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$normalize_sql = $wpdb->prepare(
			"UPDATE {$stage_table}
			 SET slug_raw = SUBSTRING_INDEX(TRIM(BOTH '/' FROM slug_raw), '/', -1),
			 slug_final = SUBSTRING_INDEX(TRIM(BOTH '/' FROM slug_final), '/', -1)
			 WHERE post_type = %s
			 AND (slug_raw LIKE '%/%' OR slug_final LIKE '%/%')",
			$post_type
		);
		$wpdb->query( $normalize_sql );

		$user_map = $wpdb->prefix . self::USER_MAP_TABLE;
		$wpdb->query( "
			UPDATE {$stage_table} s
			LEFT JOIN {$user_map} um ON um.spip_id = s.spip_author_id
			SET s.post_author = COALESCE(um.wp_id, {$default_author})
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type )
		);

		$dup_sql = "
			UPDATE {$stage_table} s
			INNER JOIN (
				SELECT post_type, slug_raw
				FROM {$stage_table}
				WHERE post_type = " . $wpdb->prepare( '%s', $post_type ) . "
				GROUP BY post_type, slug_raw
				HAVING COUNT(*) > 1
			) d ON d.post_type = s.post_type AND d.slug_raw = s.slug_raw
			SET s.slug_final = CONCAT(s.slug_raw, '-', s.spip_id)
		";
		$wpdb->query( $dup_sql );

		$collision_sql = "
			UPDATE {$stage_table} s
			INNER JOIN {$wpdb->posts} p
				ON p.post_name = s.slug_final
				AND p.post_type = s.post_type
				AND p.post_status NOT IN ('trash', 'auto-draft')
			SET s.slug_final = CONCAT(s.slug_raw, '-', s.spip_id)
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
		";
		$wpdb->query( $collision_sql );

		return array(
			'success' => true,
		);
	}

	/**
	 * Insert staging rows into WordPress staging table in batches.
	 *
	 * @param string $post_type
	 * @param int    $default_author
	 * @param array  $rows
	 * @return array
	 */
	private static function insert_stage_rows( $post_type, $default_author, $rows ) {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$batch_size = 500;
		$chunks = array_chunk( $rows, $batch_size );

		foreach ( $chunks as $chunk ) {
			$values = array();
			$placeholders = array();

			foreach ( $chunk as $row ) {
				$values[] = (int) $row['spip_id'];
				$values[] = (int) $row['rubrique_id'];
				$values[] = $post_type;
				$values[] = isset( $row['spip_author_id'] ) ? (int) $row['spip_author_id'] : null;
				$values[] = (int) $default_author;
				$values[] = (string) $row['post_status'];
				$values[] = (string) $row['post_date'];
				$values[] = (string) $row['post_modified'];
				$values[] = (string) $row['post_title'];
				$values[] = (string) $row['post_content'];
				$values[] = (string) $row['post_excerpt'];
				$values[] = (string) $row['slug_raw'];
				$values[] = (string) $row['slug_raw'];
				$values[] = isset( $row['spip_ps'] ) ? (string) $row['spip_ps'] : '';
				$values[] = isset( $row['virtuel'] ) ? (string) $row['virtuel'] : null;

				$placeholders[] = "(%d,%d,%s,%d,%d,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)";
			}

			$sql = "INSERT INTO {$stage_table} (
				spip_id, rubrique_id, post_type, spip_author_id, post_author, post_status, post_date, post_modified,
				post_title, post_content, post_excerpt, slug_raw, slug_final, spip_ps, virtuel
			) VALUES " . implode( ',', $placeholders );

			if ( $wpdb->query( $wpdb->prepare( $sql, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to populate staging rows. %s', $wpdb->last_error ),
				);
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Insert posts from staging into wp_posts.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function insert_posts_from_stage( $post_type ) {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$posts_table = $wpdb->posts;
		$guid_base   = home_url( '/' );
		$guid_base_sql = $wpdb->prepare( '%s', $guid_base );

		$sql = "
			INSERT INTO {$posts_table} (
				ID, post_author, post_date, post_date_gmt,
				post_content, post_title, post_excerpt,
				post_status, comment_status, ping_status,
				post_password, post_name, to_ping, pinged,
				post_modified, post_modified_gmt,
				post_content_filtered, post_parent, guid,
				menu_order, post_type, post_mime_type, comment_count
			)
			SELECT
				s.spip_id,
				s.post_author,
				s.post_date,
				s.post_date,
				s.post_content,
				s.post_title,
				s.post_excerpt,
				s.post_status,
				'open',
				'open',
				'',
				s.slug_final,
				'',
				'',
				s.post_modified,
				s.post_modified,
				'',
				0,
				CONCAT({$guid_base_sql}, s.slug_final, '/'),
				0,
				s.post_type,
				'',
				0
			FROM {$stage_table} s
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
			ON DUPLICATE KEY UPDATE
				post_author = VALUES(post_author),
				post_date = VALUES(post_date),
				post_date_gmt = VALUES(post_date_gmt),
				post_content = VALUES(post_content),
				post_title = VALUES(post_title),
				post_excerpt = VALUES(post_excerpt),
				post_status = VALUES(post_status),
				post_name = VALUES(post_name),
				post_modified = VALUES(post_modified),
				post_modified_gmt = VALUES(post_modified_gmt),
				guid = VALUES(guid),
				post_type = VALUES(post_type)
		";

		if ( $wpdb->query( $sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to insert posts from staging.',
			);
		}

		return array(
			'success' => true,
		);
	}

	/**
	 * Insert postmeta from staging.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function insert_meta_from_stage( $post_type ) {
		global $wpdb;

		$settings = SPIP_Migrator_Settings::get_settings();
		$spip_db  = isset( $settings['spip_db_name'] ) ? $settings['spip_db_name'] : '';
		$spip_prefix = isset( $settings['spip_db_prefix'] ) ? $settings['spip_db_prefix'] : 'spip_';

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$postmeta = $wpdb->postmeta;

		$delete_sql = "
			DELETE pm
			FROM {$postmeta} pm
			INNER JOIN {$stage_table} s ON s.spip_id = pm.post_id
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
			AND pm.meta_key IN ('spip_migrated','spip_id','spip_migration_date','igh_ad_url','contributor_name','spip_authors_wp_ids')
		";
		$wpdb->query( $delete_sql );

		$insert_sql = "
			INSERT INTO {$postmeta} (post_id, meta_key, meta_value)
			SELECT s.spip_id, 'spip_migrated', '1'
			FROM {$stage_table} s
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
		";
		if ( $wpdb->query( $insert_sql ) === false ) {
			return array(
				'success' => false,
				'message' => 'Failed to insert spip_migrated meta.',
			);
		}

		$insert_id_sql = "
			INSERT INTO {$postmeta} (post_id, meta_key, meta_value)
			SELECT s.spip_id, 'spip_id', CAST(s.spip_id AS CHAR)
			FROM {$stage_table} s
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
		";
		$wpdb->query( $insert_id_sql );

		$insert_date_sql = "
			INSERT INTO {$postmeta} (post_id, meta_key, meta_value)
			SELECT s.spip_id, 'spip_migration_date', NOW()
			FROM {$stage_table} s
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
		";
		$wpdb->query( $insert_date_sql );

		if ( $post_type === 'advertisement' ) {
			$ad_insert = "
				INSERT INTO {$postmeta} (post_id, meta_key, meta_value)
				SELECT s.spip_id, 'igh_ad_url', s.virtuel
				FROM {$stage_table} s
				WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
				AND s.virtuel IS NOT NULL AND s.virtuel <> ''
			";
			if ( $wpdb->query( $ad_insert ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to insert igh_ad_url meta.',
				);
			}

		}

		if ( $post_type === 'opinion' ) {
			$stage_ids = $wpdb->get_col(
				$wpdb->prepare( "SELECT spip_id FROM {$stage_table} WHERE post_type = %s", $post_type )
			);

			if ( ! empty( $stage_ids ) ) {
				$spip_articles = self::get_spip_table_name( 'articles' );
				$spip_authors  = self::get_spip_table_name( 'auteurs' );
				$spip_links    = self::get_spip_table_name( 'auteurs_liens' );

				$chunks = array_chunk( $stage_ids, 500 );

				foreach ( $chunks as $chunk ) {
					$id_list = implode( ',', array_map( 'intval', $chunk ) );
					$sql = "
						SELECT
							a.id_article AS spip_id,
							au.nom AS author_name,
							a.nom_site AS nom_site,
							a.ps AS ps
						FROM {$spip_articles} a
						LEFT JOIN (
							SELECT al_inner.id_objet, MIN(al_inner.id_auteur) AS id_auteur
							FROM {$spip_links} al_inner
							WHERE al_inner.objet = 'article'
							GROUP BY al_inner.id_objet
						) al ON al.id_objet = a.id_article
						LEFT JOIN {$spip_authors} au ON au.id_auteur = al.id_auteur
						WHERE a.id_article IN ({$id_list})
					";

					$result = SPIP_Database::execute_sql( $sql, true );
					if ( ! $result['success'] ) {
						return array(
							'success' => false,
							'message' => sprintf( 'Failed to read contributor names: %s', $result['message'] ),
						);
					}

					if ( empty( $result['rows'] ) ) {
						continue;
					}

					$values = array();
					$placeholders = array();
					foreach ( $result['rows'] as $row ) {
						$name = self::resolve_contributor_name_from_sources(
							isset( $row['ps'] ) ? (string) $row['ps'] : '',
							isset( $row['author_name'] ) ? (string) $row['author_name'] : '',
							isset( $row['nom_site'] ) ? (string) $row['nom_site'] : ''
						);
						if ( $name === '' ) {
							continue;
						}
						$values[] = (int) $row['spip_id'];
						$values[] = 'contributor_name';
						$values[] = $name;
						$placeholders[] = "(%d,%s,%s)";
					}

					if ( ! empty( $placeholders ) ) {
						$insert = "INSERT INTO {$postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $placeholders );
						if ( $wpdb->query( $wpdb->prepare( $insert, $values ) ) === false ) {
							return array(
								'success' => false,
								'message' => 'Failed to insert contributor_name meta.',
							);
						}
					}

				}
			}
		}

		$author_meta_result = self::insert_multi_author_meta_from_stage( $post_type );
		if ( ! $author_meta_result['success'] ) {
			return $author_meta_result;
		}

		return array(
			'success' => true,
		);
	}

	/**
	 * Insert term relationships from staging.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function insert_relationships_from_stage( $post_type ) {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$term_map = $wpdb->prefix . self::TERM_MAP_TABLE;
		$rel_table = $wpdb->term_relationships;
		$tt_table = $wpdb->term_taxonomy;

		if ( self::should_assign_categories( $post_type ) ) {
			$cat_insert = "
				INSERT IGNORE INTO {$rel_table} (object_id, term_taxonomy_id, term_order)
				SELECT s.spip_id, tm.term_taxonomy_id, 0
				FROM {$stage_table} s
				INNER JOIN {$term_map} tm ON tm.spip_id = s.rubrique_id AND tm.taxonomy = 'category'
				WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
			";
			if ( $wpdb->query( $cat_insert ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to insert category relationships.',
				);
			}
		}

		if ( self::should_assign_tags( $post_type ) ) {
			$tag_map = $wpdb->get_results(
				"SELECT spip_id, term_taxonomy_id FROM {$term_map} WHERE taxonomy = 'post_tag'",
				ARRAY_A
			);
			$tag_lookup = array();
			foreach ( $tag_map as $row ) {
				$tag_lookup[ (int) $row['spip_id'] ] = (int) $row['term_taxonomy_id'];
			}

			$stage_ids = $wpdb->get_col(
				$wpdb->prepare( "SELECT spip_id FROM {$stage_table} WHERE post_type = %s", $post_type )
			);

			if ( ! empty( $stage_ids ) && ! empty( $tag_lookup ) ) {
				$spip_mots = self::get_spip_table_name( 'mots_liens' );
				$chunks = array_chunk( $stage_ids, 500 );

				foreach ( $chunks as $chunk ) {
					$id_list = implode( ',', array_map( 'intval', $chunk ) );
					$sql = "
						SELECT id_objet, id_mot
						FROM {$spip_mots}
						WHERE objet = 'article'
						AND id_objet IN ({$id_list})
					";
					$result = SPIP_Database::execute_sql( $sql, true );
					if ( ! $result['success'] ) {
						return array(
							'success' => false,
							'message' => sprintf( 'Failed to read SPIP tag links: %s', $result['message'] ),
						);
					}

					if ( empty( $result['rows'] ) ) {
						continue;
					}

					$values = array();
					$placeholders = array();
					foreach ( $result['rows'] as $row ) {
						$spip_tag_id = (int) $row['id_mot'];
						if ( ! isset( $tag_lookup[ $spip_tag_id ] ) ) {
							continue;
						}
						$values[] = (int) $row['id_objet'];
						$values[] = (int) $tag_lookup[ $spip_tag_id ];
						$values[] = 0;
						$placeholders[] = "(%d,%d,%d)";
					}

					if ( ! empty( $placeholders ) ) {
						$insert = "INSERT IGNORE INTO {$rel_table} (object_id, term_taxonomy_id, term_order) VALUES " . implode( ',', $placeholders );
						$wpdb->query( $wpdb->prepare( $insert, $values ) );
					}
				}
			}
		}

		$touched_table = $wpdb->prefix . 'spip_term_touched';
		$wpdb->query( "DROP TEMPORARY TABLE IF EXISTS {$touched_table}" );
		$wpdb->query( "CREATE TEMPORARY TABLE {$touched_table} (term_taxonomy_id BIGINT UNSIGNED PRIMARY KEY)" );
		$wpdb->query( "
			INSERT IGNORE INTO {$touched_table} (term_taxonomy_id)
			SELECT DISTINCT tr.term_taxonomy_id
			FROM {$rel_table} tr
			INNER JOIN {$stage_table} s ON s.spip_id = tr.object_id
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
		" );

		$wpdb->query( "
			UPDATE {$tt_table} tt
			INNER JOIN {$touched_table} t ON t.term_taxonomy_id = tt.term_taxonomy_id
			SET tt.count = (
				SELECT COUNT(*) FROM {$rel_table} tr WHERE tr.term_taxonomy_id = tt.term_taxonomy_id
			)
		" );

		return array(
			'success' => true,
		);
	}

	/**
	 * Decide if byline relationships should be assigned for a post type.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private static function should_assign_bylines( $post_type ) {
		return taxonomy_exists( Content_Model::TAXONOMY_BYLINE ) && is_object_in_taxonomy( $post_type, Content_Model::TAXONOMY_BYLINE );
	}

	/**
	 * Normalize a byline label for storage and matching.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function normalize_byline_name( $value ) {
		$value = html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = wp_strip_all_tags( $value );
		$value = preg_replace( '/\s+/u', ' ', $value );
		return trim( (string) $value );
	}

	/**
	 * Build a deterministic assignment key for a desired byline target.
	 *
	 * @param string $name Byline name.
	 * @param int    $user_id Linked user ID.
	 * @return string
	 */
	private static function build_byline_assignment_key( $name, $user_id ) {
		$name_key = self::normalize_byline_name( $name );
		if ( (int) $user_id > 0 ) {
			return 'user:' . (int) $user_id;
		}

		return 'name:' . md5( $name_key );
	}

	/**
	 * Generate a unique byline slug without invoking term-insert hooks.
	 *
	 * @param string $name Desired term name or slug base.
	 * @param array  $used_slugs Slug lookup, passed by reference.
	 * @param bool   $preserve_base When true, treat $name as a sanitized slug base.
	 * @return string
	 */
	private static function generate_unique_byline_slug( $name, &$used_slugs, $preserve_base = false ) {
		$base_slug = $preserve_base ? sanitize_title( (string) $name ) : sanitize_title( $name );
		if ( $base_slug === '' ) {
			$base_slug = 'byline';
		}

		$base_slug = substr( $base_slug, 0, 180 );
		$slug      = $base_slug;
		$suffix    = 2;

		while ( isset( $used_slugs[ $slug ] ) ) {
			$slug = substr( $base_slug, 0, 180 ) . '-' . $suffix;
			$suffix++;
		}

		return $slug;
	}

	/**
	 * Decide if category relationships should be assigned for a post type.
	 *
	 * @param string $post_type
	 * @return bool
	 */
	private static function should_assign_categories( $post_type ) {
		return is_object_in_taxonomy( $post_type, 'category' );
	}

	/**
	 * Decide if tag relationships should be assigned for a post type.
	 *
	 * @param string $post_type
	 * @return bool
	 */
	private static function should_assign_tags( $post_type ) {
		return is_object_in_taxonomy( $post_type, 'post_tag' );
	}

	/**
	 * Store multi-author mappings as postmeta.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function insert_multi_author_meta_from_stage( $post_type ) {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$user_map_table = $wpdb->prefix . self::USER_MAP_TABLE;
		$postmeta = $wpdb->postmeta;

		$stage_ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT spip_id FROM {$stage_table} WHERE post_type = %s", $post_type )
		);

		if ( empty( $stage_ids ) ) {
			return array( 'success' => true );
		}

		$user_map_rows = $wpdb->get_results(
			"SELECT spip_id, wp_id FROM {$user_map_table}",
			ARRAY_A
		);

		$user_lookup = array();
		foreach ( $user_map_rows as $row ) {
			$user_lookup[ (int) $row['spip_id'] ] = (int) $row['wp_id'];
		}

		if ( empty( $user_lookup ) ) {
			return array( 'success' => true );
		}

		$spip_links = self::get_spip_table_name( 'auteurs_liens' );
		$chunks = array_chunk( $stage_ids, 500 );

		foreach ( $chunks as $chunk ) {
			$id_list = implode( ',', array_map( 'intval', $chunk ) );
			$sql = "
				SELECT id_objet, id_auteur
				FROM {$spip_links}
				WHERE objet = 'article'
				AND id_objet IN ({$id_list})
				ORDER BY id_objet ASC, id_auteur ASC
			";

			$result = SPIP_Database::execute_sql( $sql, true );
			if ( ! $result['success'] ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to read SPIP authors: %s', $result['message'] ),
				);
			}

			if ( empty( $result['rows'] ) ) {
				continue;
			}

			$article_authors = array();
			foreach ( $result['rows'] as $row ) {
				$article_id = (int) $row['id_objet'];
				$spip_author_id = (int) $row['id_auteur'];

				if ( ! isset( $user_lookup[ $spip_author_id ] ) ) {
					continue;
				}

				if ( ! isset( $article_authors[ $article_id ] ) ) {
					$article_authors[ $article_id ] = array();
				}

				$article_authors[ $article_id ][ $user_lookup[ $spip_author_id ] ] = true;
			}

			if ( empty( $article_authors ) ) {
				continue;
			}

			$values = array();
			$placeholders = array();
			foreach ( $article_authors as $article_id => $authors ) {
				$author_ids = array_keys( $authors );
				if ( empty( $author_ids ) ) {
					continue;
				}
				$values[] = (int) $article_id;
				$values[] = 'spip_authors_wp_ids';
				$values[] = implode( ',', $author_ids );
				$placeholders[] = "(%d,%s,%s)";
			}

			if ( empty( $placeholders ) ) {
				continue;
			}

			$insert = "INSERT INTO {$postmeta} (post_id, meta_key, meta_value) VALUES " . implode( ',', $placeholders );
			if ( $wpdb->query( $wpdb->prepare( $insert, $values ) ) === false ) {
				return array(
					'success' => false,
					'message' => 'Failed to insert spip_authors_wp_ids meta.',
				);
			}
		}

		return array( 'success' => true );
	}

	/**
	 * Bump cached query versions for posts/terms.
	 *
	 * @return void
	 */
	private static function bump_cache_versions() {
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'last_changed', microtime(), 'posts' );
			wp_cache_set( 'last_changed', microtime(), 'terms' );
		}
	}

	/**
	 * Check for WP post ID collisions without spip_migrated marker.
	 *
	 * @param string $post_type
	 * @return array
	 */
	private static function handle_post_id_collisions( $post_type, $status_entity ) {
		global $wpdb;

		$stage_table = $wpdb->prefix . self::STAGING_TABLE;
		$sql = "
			SELECT p.ID FROM {$wpdb->posts} p
			INNER JOIN {$stage_table} s ON s.spip_id = p.ID
			LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = 'spip_migrated'
			WHERE s.post_type = " . $wpdb->prepare( '%s', $post_type ) . "
			AND (pm.meta_value IS NULL OR pm.meta_value <> '1')
		";
		$collision_ids = $wpdb->get_col( $sql );
		$count = count( $collision_ids );
		$sample_ids = array_map( 'intval', array_slice( $collision_ids, 0, 50 ) );

		if ( $count === 0 ) {
			return array(
				'success' => true,
				'skipped' => 0,
			);
		}

		$collision_rows = array();
		if ( ! empty( $sample_ids ) ) {
			$collision_rows = $wpdb->get_results(
				"SELECT p.ID, p.post_type, p.post_status, p.post_title
				 FROM {$wpdb->posts} p
				 WHERE p.ID IN (" . implode( ',', array_map( 'intval', $sample_ids ) ) . ")
				 ORDER BY p.ID ASC",
				ARRAY_A
			);
		}

		$collisions = array();
		foreach ( (array) $collision_rows as $row ) {
			$collisions[] = array(
				'id'        => (int) $row['ID'],
				'post_type' => isset( $row['post_type'] ) ? (string) $row['post_type'] : '',
				'status'    => isset( $row['post_status'] ) ? (string) $row['post_status'] : '',
				'title'     => isset( $row['post_title'] ) ? (string) $row['post_title'] : '',
			);
		}

		foreach ( $collision_ids as $spip_id ) {
			SPIP_Redis_Helper::add_failed_record(
				$status_entity,
				(int) $spip_id,
				'ID collision detected for existing WordPress post without spip_migrated marker.',
				false
			);
		}

		SPIP_Migration_Logger::log_error(
			'articles',
			'id_collision_blocked',
			sprintf( 'Detected %d ID collisions for %s and stopped migration.', $count, $post_type ),
				array(
					'post_type'          => $post_type,
					'collision_count'    => $count,
					'spip_ids'           => $sample_ids,
					'spip_ids_truncated' => $count > count( $sample_ids ),
					'collisions'         => $collisions,
					'collisions_truncated' => $count > count( $collisions ),
				)
			);

		SPIP_Migration_Logger::log_activity(
			'articles',
			'migration_notice',
			sprintf( 'Migration blocked for %s due to %d existing WordPress IDs.', $post_type, $count ),
			array( 'post_type' => $post_type, 'collision_count' => $count )
		);

		$preview = array();
		foreach ( array_slice( $collisions, 0, 5 ) as $row ) {
			$preview[] = sprintf( '#%d (%s, %s)', $row['id'], $row['post_type'], $row['status'] );
		}
		$preview_text = empty( $preview ) ? '' : ' Conflicts: ' . implode( ', ', $preview ) . '.';

		return array(
			'success' => false,
			'message' => sprintf( 'Preserve-ID preflight failed: %d ID collision(s) for %s.', $count, $post_type ) . $preview_text,
		);
	}

	/**
	 * Build SQL slug selection with perma priority.
	 *
	 * @param string $spip_urls
	 * @return string
	 */
	private static function build_slug_sql_spip( $spip_urls ) {
		$normalized = "CASE
			WHEN INSTR(TRIM(BOTH '/' FROM su.url), '/') > 0 THEN SUBSTRING_INDEX(TRIM(BOTH '/' FROM su.url), '/', -1)
			ELSE TRIM(BOTH '/' FROM su.url)
		END";

		return "COALESCE((
			SELECT {$normalized}
			FROM {$spip_urls} su
			WHERE su.type = 'article' AND su.id_objet = a.id_article
			ORDER BY su.perma DESC,
				(su.url LIKE CONCAT('%-', a.id_article)) DESC,
				su.date DESC,
				su.segments ASC
			LIMIT 1
		), CONCAT('article-', a.id_article))";
	}

	/**
	 * Build SQL for SPIP -> WP post_status mapping.
	 *
	 * @return string
	 */
	private static function build_status_sql() {
		return "CASE
			WHEN a.statut = 'publie' THEN 'publish'
			WHEN a.statut = 'prop' THEN 'pending'
			WHEN a.statut = 'prepa' THEN 'draft'
			WHEN a.statut = 'poubelle' THEN 'trash'
			ELSE 'draft'
		END";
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
	 * Build fully qualified SPIP table identifier.
	 *
	 * @param string $db
	 * @param string $table
	 * @return string
	 */
	private static function qualify_spip_table( $db, $table ) {
		$db = preg_replace( '/[^A-Za-z0-9_]/', '', $db );
		$table = preg_replace( '/[^A-Za-z0-9_]/', '', $table );
		return sprintf( '`%s`.`%s`', $db, $table );
	}

	/**
	 * Transform SPIP article into WordPress post array
	 *
	 * @param array  $article SPIP article
	 * @param string $post_type Target post type
	 * @return array
	 */
	private static function transform_article( $article, $post_type ) {
		$spip_id = (int) $article['id_article'];
		$title   = isset( $article['titre'] ) ? $article['titre'] : '';
		$content = isset( $article['texte'] ) ? $article['texte'] : '';
		$excerpt = isset( $article['chapo'] ) ? $article['chapo'] : '';
		$status  = ( isset( $article['statut'] ) && $article['statut'] === 'publie' ) ? 'publish' : 'draft';
		$date    = isset( $article['date'] ) && $article['date'] ? $article['date'] : current_time( 'mysql' );

		$author_id = self::get_author_id( $spip_id );
		$slug = self::get_spip_article_slug( $spip_id );

		$post_data = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_status'  => $status,
			'post_type'    => $post_type,
			'post_date'    => $date,
			'post_author'  => $author_id,
		);

		if ( ! empty( $slug ) ) {
			$post_data['post_name'] = wp_unique_post_slug( $slug, 0, $status, $post_type, 0 );
		}

		return array(
			'success' => true,
			'data'    => $post_data,
		);
	}

	/**
	 * Get SPIP article slug from urls table
	 *
	 * @param int $spip_id SPIP article ID
	 * @return string|null
	 */
	private static function get_spip_article_slug( $spip_id ) {
		$condition = sprintf( "type = 'article' AND id_objet = %d", (int) $spip_id );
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
		if ( count( $urls ) === 1 ) {
			return self::normalize_spip_slug( $urls[0]['url'] );
		}

		foreach ( $urls as $url_record ) {
			$url = $url_record['url'];
			if ( strpos( $url, '-' . $spip_id ) !== false ) {
				return self::normalize_spip_slug( $url );
			}
		}

		return self::normalize_spip_slug( $urls[0]['url'] );
	}

	/**
	 * Normalize SPIP URL to a WP-friendly slug.
	 *
	 * @param string $url
	 * @return string
	 */
	private static function normalize_spip_slug( $url ) {
		$url = trim( (string) $url, '/' );
		if ( $url === '' ) {
			return '';
		}

		if ( strpos( $url, '/' ) !== false ) {
			$url = basename( $url );
		}

		return $url;
	}

	/**
	 * Resolve author ID using SPIP author links
	 *
	 * @param int $spip_article_id SPIP article ID
	 * @return int
	 */
	private static function get_author_id( $spip_article_id ) {
		$default_author = get_current_user_id();
		if ( $default_author <= 0 ) {
			$default_author = 1;
		}

		$condition = sprintf( "objet = 'article' AND id_objet = %d", (int) $spip_article_id );
		$result = SPIP_Database::query_records(
			array(
				'table'     => 'auteurs_liens',
				'condition' => $condition,
				'limit'     => 1,
			)
		);

		if ( ! $result['success'] || empty( $result['rows'] ) ) {
			return $default_author;
		}

		$spip_author_id = (int) $result['rows'][0]['id_auteur'];
		$wp_author_id = SPIP_Redis_Helper::get_mapped_id( 'user', $spip_author_id );
		return $wp_author_id ? (int) $wp_author_id : $default_author;
	}

	/**
	 * Apply categories and tags to a post based on SPIP relations
	 *
	 * @param int   $post_id WordPress post ID
	 * @param array $article SPIP article data
	 * @return void
	 */
	private static function apply_article_terms( $post_id, $article ) {
		$category_ids = array();
		if ( isset( $article['id_rubrique'] ) ) {
			$mapped_category = SPIP_Redis_Helper::get_mapped_id( 'category', (int) $article['id_rubrique'] );
			if ( $mapped_category ) {
				$category_ids[] = (int) $mapped_category;
			}
		}

		if ( empty( $category_ids ) ) {
			$default_category = (int) get_option( 'default_category' );
			if ( $default_category > 0 ) {
				$category_ids[] = $default_category;
			}
		}

		if ( ! empty( $category_ids ) ) {
			wp_set_post_terms( $post_id, $category_ids, 'category', false );
		}

		$tag_ids = self::get_tag_ids( (int) $article['id_article'] );
		if ( ! empty( $tag_ids ) ) {
			wp_set_post_terms( $post_id, $tag_ids, 'post_tag', false );
		}
	}

	/**
	 * Populate non-media fields (e.g., ad redirect URL, contributor name).
	 *
	 * @param int    $post_id WordPress post ID
	 * @param string $post_type WordPress post type
	 * @param array  $article SPIP article data
	 * @return void
	 */
	private static function populate_non_media_fields( $post_id, $post_type, $article ) {
		if ( $post_type === 'advertisement' || $post_type === 'fact-of-the-day' ) {
			$ad_url = isset( $article['virtuel'] ) ? trim( (string) $article['virtuel'] ) : '';
			if ( $ad_url !== '' ) {
				self::update_meta_field( $post_id, 'igh_ad_url', esc_url_raw( $ad_url ) );
			}
		}

		if ( $post_type === 'opinion' ) {
			$contributor_name = self::get_contributor_name( $article );
			if ( $contributor_name !== '' ) {
				self::update_meta_field( $post_id, 'contributor_name', $contributor_name );
			}
		}
	}

	/**
	 * Resolve contributor name for opinions.
	 *
	 * @param array $article SPIP article data
	 * @return string
	 */
	private static function get_contributor_name( $article ) {
		$spip_article_id = isset( $article['id_article'] ) ? (int) $article['id_article'] : 0;
		$author_name = self::get_author_name( $spip_article_id );
		$ps = isset( $article['ps'] ) ? (string) $article['ps'] : '';
		$nom_site = isset( $article['nom_site'] ) ? (string) $article['nom_site'] : '';
		return self::resolve_contributor_name_from_sources( $ps, $author_name, $nom_site );
	}

	/**
	 * Resolve contributor_name using configured SPIP opinion byline source priority.
	 *
	 * @param string $ps        SPIP ps field.
	 * @param string $author    Linked SPIP author name.
	 * @param string $nom_site  SPIP nom_site.
	 * @return string
	 */
	private static function resolve_contributor_name_from_sources( $ps, $author, $nom_site ) {
		$ps = trim( (string) $ps );
		$author = trim( (string) $author );
		$nom_site = trim( (string) $nom_site );

		$settings = get_option( 'igihe_spip_migrator_settings', array() );
		$source = is_array( $settings ) && isset( $settings['opinion_byline_source'] )
			? sanitize_key( (string) $settings['opinion_byline_source'] )
			: 'ps_author_nom_site';

		switch ( $source ) {
			case 'ps_only':
				return $ps;
			case 'author_nom_site':
				return self::first_non_empty_value( array( $author, $nom_site ) );
			case 'author_ps_nom_site':
				return self::first_non_empty_value( array( $author, $ps, $nom_site ) );
			case 'ps_author_nom_site':
			default:
				return self::first_non_empty_value( array( $ps, $author, $nom_site ) );
		}
	}

	private static function first_non_empty_value( $values ) {
		foreach ( (array) $values as $value ) {
			$clean = trim( (string) $value );
			if ( $clean !== '' ) {
				return $clean;
			}
		}
		return '';
	}

	/**
	 * Get the first linked author name from SPIP.
	 *
	 * @param int $spip_article_id SPIP article ID
	 * @return string
	 */
	private static function get_author_name( $spip_article_id ) {
		if ( $spip_article_id <= 0 ) {
			return '';
		}

		$condition = sprintf( "objet = 'article' AND id_objet = %d", $spip_article_id );
		$link_result = SPIP_Database::query_records(
			array(
				'table'     => 'auteurs_liens',
				'condition' => $condition,
				'limit'     => 1,
			)
		);

		if ( ! $link_result['success'] || empty( $link_result['rows'] ) ) {
			return '';
		}

		$spip_author_id = (int) $link_result['rows'][0]['id_auteur'];
		if ( $spip_author_id <= 0 ) {
			return '';
		}

		$author_result = SPIP_Database::query_records(
			array(
				'table'     => 'auteurs',
				'columns'   => array( 'nom' ),
				'condition' => sprintf( 'id_auteur = %d', $spip_author_id ),
				'limit'     => 1,
			)
		);

		if ( ! $author_result['success'] || empty( $author_result['rows'] ) ) {
			return '';
		}

		return isset( $author_result['rows'][0]['nom'] ) ? trim( (string) $author_result['rows'][0]['nom'] ) : '';
	}

	/**
	 * Update post meta safely by meta key.
	 *
	 * @param int    $post_id WordPress post ID
	 * @param string $field_name Meta key
	 * @param mixed  $value Field value
	 * @return void
	 */
	private static function update_meta_field( $post_id, $field_name, $value ) {
		update_post_meta( $post_id, $field_name, $value );
	}

	/**
	 * Get tag IDs for an article
	 *
	 * @param int $spip_article_id SPIP article ID
	 * @return array
	 */
	private static function get_tag_ids( $spip_article_id ) {
		$condition = sprintf( "objet = 'article' AND id_objet = %d", (int) $spip_article_id );
		$result = SPIP_Database::query_records(
			array(
				'table'     => 'mots_liens',
				'condition' => $condition,
			)
		);

		if ( ! $result['success'] || empty( $result['rows'] ) ) {
			return array();
		}

		$tag_ids = array();
		foreach ( $result['rows'] as $row ) {
			$spip_tag_id = (int) $row['id_mot'];
			$wp_tag_id = SPIP_Redis_Helper::get_mapped_id( 'tag', $spip_tag_id );
			if ( $wp_tag_id ) {
				$tag_ids[] = (int) $wp_tag_id;
			}
		}

		return array_values( array_unique( $tag_ids ) );
	}

	/**
	 * Replace SPIP document tags inside migrated posts with hotlinked media HTML.
	 *
	 * @return array
	 */
	public static function replace_embedded_media_in_posts( $post_types = null ) {
		global $wpdb;

		if ( $post_types === null ) {
			$post_types = array_keys( self::get_available_post_types() );
		} elseif ( is_string( $post_types ) ) {
			$post_types = array( $post_types );
		}

		$post_types = array_values( array_filter( array_map( 'sanitize_key', (array) $post_types ) ) );
		if ( empty( $post_types ) ) {
			return array( 'success' => true, 'processed' => 0, 'updated' => 0 );
		}

		$escaped_types = array_map( 'esc_sql', $post_types );
		$post_type_sql = "'" . implode( "','", $escaped_types ) . "'";

		self::normalize_migrated_slugs( $post_type_sql );

		$last_id = 0;
		$processed = 0;
		$updated = 0;
		$batch_size = 300;

		while ( true ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID, p.post_content
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm
						ON pm.post_id = p.ID
						AND pm.meta_key = 'spip_migrated'
						AND pm.meta_value = '1'
					 WHERE p.ID > %d
					 AND p.post_type IN ({$post_type_sql})
					 AND (p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s)
					 ORDER BY p.ID ASC
					 LIMIT %d",
					$last_id,
					'%<doc%',
					'%<img%',
					'%<emb%',
					$batch_size
				),
				ARRAY_A
			);

			if ( empty( $rows ) ) {
				break;
			}

			$doc_ids = array();
			foreach ( $rows as $row ) {
				$doc_ids = array_merge( $doc_ids, self::extract_spip_doc_ids( $row['post_content'] ) );
			}
			$doc_ids = array_values( array_unique( array_map( 'intval', $doc_ids ) ) );

			$doc_map = self::get_attachment_map_by_spip_ids( $doc_ids );
			$missing = array_diff( $doc_ids, array_keys( $doc_map ) );
			if ( ! empty( $missing ) ) {
				$spip_docs = self::get_spip_doc_map_by_ids( $missing );
				if ( ! $spip_docs['success'] ) {
					return array(
						'success' => false,
						'message' => $spip_docs['message'],
					);
				}
				$doc_map = $doc_map + $spip_docs['map'];
			}

			foreach ( $rows as $row ) {
				$content = $row['post_content'];
				$new_content = self::replace_spip_media_tags( $content, $doc_map );
				$processed++;
				if ( $new_content === $content ) {
					$last_id = (int) $row['ID'];
					continue;
				}

				$updated_row = $wpdb->update(
					$wpdb->posts,
					array( 'post_content' => $new_content ),
					array( 'ID' => (int) $row['ID'] ),
					array( '%s' ),
					array( '%d' )
				);

				if ( $updated_row !== false ) {
					$updated++;
				}

				$last_id = (int) $row['ID'];
			}
		}

		return array(
			'success'   => true,
			'processed' => $processed,
			'updated'   => $updated,
		);
	}

	/**
	 * Process embedded media replacement in bounded batches for a migration entity.
	 *
	 * @param string     $status_entity
	 * @param array|null $post_types
	 * @param int        $batch_size
	 * @return array
	 */
	public static function process_embedded_media_stage( $status_entity, $post_types = null, $batch_size = 300 ) {
		global $wpdb;

		if ( $post_types === null ) {
			$post_types = array_keys( self::get_available_post_types() );
		} elseif ( is_string( $post_types ) ) {
			$post_types = array( $post_types );
		}

		$post_types = array_values( array_filter( array_map( 'sanitize_key', (array) $post_types ) ) );
		if ( empty( $post_types ) ) {
			return array(
				'success'   => true,
				'done'      => true,
				'processed' => 0,
				'updated'   => 0,
				'total'     => 0,
			);
		}

		$escaped_types = array_map( 'esc_sql', $post_types );
		$post_type_sql = "'" . implode( "','", $escaped_types ) . "'";

		$total = (int) SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_EMBED_TOTAL, 0 );
		if ( $total <= 0 ) {
			$total = (int) $wpdb->get_var(
				"SELECT COUNT(*)
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm
					ON pm.post_id = p.ID
					AND pm.meta_key = 'spip_migrated'
					AND pm.meta_value = '1'
				 WHERE p.post_type IN ({$post_type_sql})
				 AND (p.post_content LIKE '%<doc%' OR p.post_content LIKE '%<img%' OR p.post_content LIKE '%<emb%')"
			);
			SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_EMBED_TOTAL, $total );
		}

		if ( $total <= 0 ) {
			self::clear_embedded_media_runtime_state( $status_entity );
			return array(
				'success'   => true,
				'done'      => true,
				'processed' => 0,
				'updated'   => 0,
				'total'     => 0,
			);
		}

		self::normalize_migrated_slugs( $post_type_sql );

		$last_id   = (int) SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_EMBED_LAST_ID, 0 );
		$processed = (int) SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_EMBED_PROCESSED, 0 );
		$updated   = (int) SPIP_Redis_Helper::get_runtime_state( $status_entity, self::STATE_EMBED_UPDATED, 0 );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_content
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm
					ON pm.post_id = p.ID
					AND pm.meta_key = 'spip_migrated'
					AND pm.meta_value = '1'
				 WHERE p.ID > %d
				 AND p.post_type IN ({$post_type_sql})
				 AND (p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s)
				 ORDER BY p.ID ASC
				 LIMIT %d",
				$last_id,
				'%<doc%',
				'%<img%',
				'%<emb%',
				max( 1, (int) $batch_size )
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			SPIP_Redis_Helper::set_progress( $status_entity, $total, max( 1, $total ), 'Updating embedded media' );
			self::clear_embedded_media_runtime_state( $status_entity );
			return array(
				'success'   => true,
				'done'      => true,
				'processed' => $total,
				'updated'   => $updated,
				'total'     => $total,
			);
		}

		$doc_ids = array();
		foreach ( $rows as $row ) {
			$doc_ids = array_merge( $doc_ids, self::extract_spip_doc_ids( $row['post_content'] ) );
		}
		$doc_ids = array_values( array_unique( array_map( 'intval', $doc_ids ) ) );

		$doc_map = self::get_attachment_map_by_spip_ids( $doc_ids );
		$missing = array_diff( $doc_ids, array_keys( $doc_map ) );
		if ( ! empty( $missing ) ) {
			$spip_docs = self::get_spip_doc_map_by_ids( $missing );
			if ( ! $spip_docs['success'] ) {
				return array(
					'success' => false,
					'message' => $spip_docs['message'],
				);
			}
			$doc_map = $doc_map + $spip_docs['map'];
		}

		foreach ( $rows as $row ) {
			$content     = $row['post_content'];
			$new_content = self::replace_spip_media_tags( $content, $doc_map );
			$processed++;
			$last_id = (int) $row['ID'];

			if ( $new_content === $content ) {
				continue;
			}

			$updated_row = $wpdb->update(
				$wpdb->posts,
				array( 'post_content' => $new_content ),
				array( 'ID' => (int) $row['ID'] ),
				array( '%s' ),
				array( '%d' )
			);

			if ( $updated_row === false ) {
				return array(
					'success' => false,
					'message' => sprintf( 'Failed to update embedded media content. %s', $wpdb->last_error ),
				);
			}

			if ( $updated_row > 0 ) {
				$updated++;
			}
		}

		SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_EMBED_LAST_ID, $last_id );
		SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_EMBED_PROCESSED, $processed );
		SPIP_Redis_Helper::set_runtime_state( $status_entity, self::STATE_EMBED_UPDATED, $updated );
		SPIP_Redis_Helper::set_progress( $status_entity, $processed, max( 1, $total ), 'Updating embedded media' );

		return array(
			'success'   => true,
			'done'      => $processed >= $total,
			'processed' => $processed,
			'updated'   => $updated,
			'total'     => $total,
		);
	}

	/**
	 * Clear runtime keys used by the embedded-media batch stage.
	 *
	 * @param string $status_entity
	 * @return void
	 */
	public static function clear_embedded_media_runtime_state( $status_entity ) {
		$keys = array(
			self::STATE_EMBED_LAST_ID,
			self::STATE_EMBED_TOTAL,
			self::STATE_EMBED_PROCESSED,
			self::STATE_EMBED_UPDATED,
		);

		foreach ( $keys as $key ) {
			SPIP_Redis_Helper::clear_runtime_state( $status_entity, $key );
		}
	}

	/**
	 * Normalize slugs for migrated posts with path segments.
	 *
	 * @param string $post_type_sql Prepared post type list.
	 * @return void
	 */
	private static function normalize_migrated_slugs( $post_type_sql ) {
		global $wpdb;

		$sql = "
			UPDATE {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm
				ON pm.post_id = p.ID
				AND pm.meta_key = 'spip_migrated'
				AND pm.meta_value = '1'
			SET p.post_name = SUBSTRING_INDEX(TRIM(BOTH '/' FROM p.post_name), '/', -1)
			WHERE p.post_type IN ({$post_type_sql})
			AND p.post_name LIKE '%/%'
		";

		$wpdb->query( $sql );
	}

	/**
	 * Extract document IDs from SPIP content.
	 *
	 * @param string $content
	 * @return array
	 */
	private static function extract_spip_doc_ids( $content ) {
		if ( $content === '' ) {
			return array();
		}

		$ids = array();
		if ( preg_match_all( '/<\\s*(doc|img|emb)(\\d+)(\\|[^>]*)?>/i', $content, $matches ) ) {
			foreach ( $matches[2] as $id ) {
				$ids[] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * Replace SPIP media tags with HTML.
	 *
	 * @param string $content
	 * @param array  $doc_map
	 * @return string
	 */
	private static function replace_spip_media_tags( $content, array $doc_map ) {
		if ( $content === '' || empty( $doc_map ) ) {
			return $content;
		}

		return preg_replace_callback(
			'/<\\s*(doc|img|emb)(\\d+)(\\|[^>]*)?>/i',
			function( $matches ) use ( $doc_map ) {
				$type = strtolower( $matches[1] );
				$doc_id = (int) $matches[2];
				$options = isset( $matches[3] ) ? $matches[3] : '';

				if ( ! isset( $doc_map[ $doc_id ] ) ) {
					return $matches[0];
				}

				$data = $doc_map[ $doc_id ];
				$align_class = self::parse_spip_alignment( $options );
				$url = $data['url'];
				$title = $data['title'];
				$desc = $data['description'];
				$is_image = strpos( $data['mime'], 'image/' ) === 0 || $type === 'img';

				$classes = array( 'spip-document', 'spip-document-' . $doc_id );
				if ( $align_class !== '' ) {
					$classes[] = $align_class;
				}

				$caption = self::build_spip_caption( $title, $desc, $is_image );
				$alt = $title !== '' ? $title : $desc;

				if ( $is_image ) {
					$html = '<figure class="' . esc_attr( implode( ' ', $classes ) ) . '">';
					$html .= '<img src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" />';
					if ( $caption !== '' ) {
						$html .= '<figcaption>' . esc_html( $caption ) . '</figcaption>';
					}
					$html .= '</figure>';
					return $html;
				}

				$link_text = $title !== '' ? $title : self::guess_filename( $url );
				$html = '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">';
				$html .= '<a href="' . esc_url( $url ) . '">' . esc_html( $link_text ) . '</a>';
				if ( $caption !== '' ) {
					$html .= '<div class="spip-caption">' . esc_html( $caption ) . '</div>';
				}
				$html .= '</div>';
				return $html;
			},
			$content
		);
	}

	/**
	 * Build caption text from SPIP title/description.
	 *
	 * @param string $title
	 * @param string $desc
	 * @param bool   $is_image
	 * @return string
	 */
	private static function build_spip_caption( $title, $desc, $is_image ) {
		$title = trim( (string) $title );
		$desc  = trim( (string) $desc );

		if ( $title !== '' && $desc !== '' ) {
			return $title . ' - ' . $desc;
		}

		if ( $desc !== '' ) {
			return $desc;
		}

		if ( $title !== '' && ! $is_image ) {
			return $title;
		}

		return '';
	}

	/**
	 * Map SPIP doc IDs to attachment metadata.
	 *
	 * @param array $doc_ids
	 * @return array
	 */
	private static function get_attachment_map_by_spip_ids( array $doc_ids ) {
		global $wpdb;

		$doc_ids = array_values( array_filter( array_unique( array_map( 'intval', $doc_ids ) ) ) );
		if ( empty( $doc_ids ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $doc_ids ), '%d' ) );

		$sql = "
			SELECT pm_spip.meta_value AS spip_id,
				pm_url.meta_value AS hotlink_url,
				p.post_title,
				p.post_content,
				p.post_mime_type
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm_spip
				ON pm_spip.post_id = p.ID
				AND pm_spip.meta_key = 'spip_id'
			INNER JOIN {$wpdb->postmeta} pm_url
				ON pm_url.post_id = p.ID
				AND pm_url.meta_key = 'spip_hotlink_url'
			INNER JOIN {$wpdb->postmeta} pm_mig
				ON pm_mig.post_id = p.ID
				AND pm_mig.meta_key = 'spip_migrated'
				AND pm_mig.meta_value = '1'
			WHERE p.post_type = 'attachment'
			AND pm_spip.meta_value IN ({$placeholders})
		";

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $doc_ids ), ARRAY_A );
		$map = array();
		foreach ( $rows as $row ) {
			$spip_id = (int) $row['spip_id'];
			if ( $spip_id <= 0 ) {
				continue;
			}
			$map[ $spip_id ] = array(
				'url'         => $row['hotlink_url'],
				'title'       => isset( $row['post_title'] ) ? (string) $row['post_title'] : '',
				'description' => isset( $row['post_content'] ) ? (string) $row['post_content'] : '',
				'mime'        => isset( $row['post_mime_type'] ) ? (string) $row['post_mime_type'] : '',
			);
		}

		return $map;
	}

	/**
	 * Load SPIP document metadata for embedded media replacement.
	 *
	 * @param array $doc_ids
	 * @return array
	 */
	private static function get_spip_doc_map_by_ids( array $doc_ids ) {
		$doc_ids = array_values( array_filter( array_unique( array_map( 'intval', $doc_ids ) ) ) );
		if ( empty( $doc_ids ) ) {
			return array(
				'success' => true,
				'map'     => array(),
			);
		}

		$documents_table = self::get_spip_table_name( 'documents' );
		$id_list = implode( ',', $doc_ids );

		$sql = sprintf(
			'SELECT id_document AS spip_id, fichier, titre, descriptif, extension, distant
			FROM %1$s
			WHERE id_document IN (%2$s)',
			$documents_table,
			$id_list
		);

		$result = SPIP_Database::execute_sql( $sql, true );
		if ( ! $result['success'] ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Failed to read SPIP documents for embeds: %s', $result['message'] ),
				'map'     => array(),
			);
		}

		$settings = SPIP_Migrator_Settings::get_settings();
		$base_url = isset( $settings['media_base_url'] ) ? (string) $settings['media_base_url'] : '';
		$dir      = isset( $settings['image_base_directory'] ) ? (string) $settings['image_base_directory'] : '';

		$prefix = '';
		if ( $base_url !== '' ) {
			$prefix = rtrim( $base_url, '/' ) . '/';
			if ( $dir !== '' ) {
				$prefix .= trim( $dir, '/' ) . '/';
			}
		}

		$map = array();
		foreach ( $result['rows'] as $row ) {
			$spip_id = isset( $row['spip_id'] ) ? (int) $row['spip_id'] : 0;
			if ( $spip_id <= 0 ) {
				continue;
			}

			$fichier = isset( $row['fichier'] ) ? (string) $row['fichier'] : '';
			if ( $fichier === '' ) {
				continue;
			}

			$extension = isset( $row['extension'] ) ? (string) $row['extension'] : '';
			if ( $extension === '' ) {
				$extension = self::extract_extension_from_path( $fichier );
			}

			$map[ $spip_id ] = array(
				'url'         => self::build_spip_hotlink_url( $fichier, isset( $row['distant'] ) ? (string) $row['distant'] : '', $prefix ),
				'title'       => isset( $row['titre'] ) ? (string) $row['titre'] : '',
				'description' => isset( $row['descriptif'] ) ? (string) $row['descriptif'] : '',
				'mime'        => self::build_mime_from_extension( $extension ),
			);
		}

		return array(
			'success' => true,
			'map'     => $map,
		);
	}

	/**
	 * Build hotlink URL for a SPIP document.
	 *
	 * @param string $fichier
	 * @param string $distant
	 * @param string $prefix
	 * @return string
	 */
	private static function build_spip_hotlink_url( $fichier, $distant, $prefix ) {
		$fichier = (string) $fichier;
		if ( $fichier === '' ) {
			return '';
		}

		if ( $distant === 'oui' || stripos( $fichier, 'http' ) === 0 ) {
			return $fichier;
		}

		if ( $prefix === '' ) {
			return $fichier;
		}

		return $prefix . ltrim( $fichier, '/' );
	}

	/**
	 * Resolve mime type from extension.
	 *
	 * @param string $extension
	 * @return string
	 */
	private static function build_mime_from_extension( $extension ) {
		$extension = strtolower( (string) $extension );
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

		if ( isset( $map[ $extension ] ) ) {
			return $map[ $extension ];
		}

		if ( $extension === '' ) {
			return 'application/octet-stream';
		}

		return 'application/' . $extension;
	}

	/**
	 * Extract file extension from a path.
	 *
	 * @param string $path
	 * @return string
	 */
	private static function extract_extension_from_path( $path ) {
		$path = parse_url( $path, PHP_URL_PATH );
		if ( ! $path ) {
			return '';
		}

		$ext = pathinfo( $path, PATHINFO_EXTENSION );
		return $ext ? strtolower( $ext ) : '';
	}

	/**
	 * Parse alignment flags from SPIP tag options.
	 *
	 * @param string $options
	 * @return string
	 */
	private static function parse_spip_alignment( $options ) {
		if ( $options === '' ) {
			return '';
		}

		$options = trim( $options, '|' );
		if ( $options === '' ) {
			return '';
		}

		$parts = array_filter( array_map( 'trim', explode( '|', $options ) ) );
		foreach ( $parts as $part ) {
			$flag = strtolower( $part );
			switch ( $flag ) {
				case 'center':
				case 'centre':
					return 'aligncenter';
				case 'left':
				case 'gauche':
					return 'alignleft';
				case 'right':
				case 'droite':
					return 'alignright';
				default:
					break;
			}
		}

		return '';
	}

	/**
	 * Guess a filename from a URL.
	 *
	 * @param string $url
	 * @return string
	 */
	private static function guess_filename( $url ) {
		$path = parse_url( $url, PHP_URL_PATH );
		if ( $path ) {
			$base = basename( $path );
			if ( $base !== '' ) {
				return $base;
			}
		}

		return 'Download file';
	}

	/**
	 * AJAX handler for saving rubrique mapping
	 */
	public static function handle_ajax_save_mapping() {
		check_ajax_referer( 'igihe_spip_migrator_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied' ) );
		}

		$rows   = isset( $_POST['rows'] ) ? (array) $_POST['rows'] : array();
		$result = self::save_rubrique_mapping_rows( $rows );

		if ( $result['success'] ) {
			// Log activity
			SPIP_Migration_Logger::log_activity(
				'article',
				'config',
				'Rubrique mapping configuration saved',
				array( 'rows' => $rows )
			);

			wp_send_json_success( array(
				'message'      => 'Mapping saved successfully',
				'post_type_preview' => self::get_article_count_by_post_type(),
			) );
		} else {
			$error_message = 'Failed to save mapping.';
			if ( ! empty( $result['errors'] ) ) {
				$error_message .= ' ' . implode( ' ', $result['errors'] );
			}
			wp_send_json_error( array( 'message' => $error_message ) );
		}
	}

	/**
	 * AJAX handler for migrating articles by post type
	 */
	public static function handle_ajax_migrate_by_post_type() {
		check_ajax_referer( 'igihe_spip_migrator_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied' ) );
		}

		// Allow long-running migration to complete without timeout / memory limit.
		@set_time_limit( 0 );
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		$post_type = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : '';
		if ( empty( $post_type ) ) {
			wp_send_json_error( array( 'message' => 'Post type is required.' ) );
		}

		try {
			$result = self::migrate_by_post_type( $post_type );
			if ( $result['success'] ) {
				wp_send_json_success( $result );
			} else {
				wp_send_json_error( $result );
			}
		} catch ( \Throwable $e ) {
			SPIP_Migration_Logger::log_error(
				'articles',
				'migration_exception',
				$e->getMessage(),
				array( 'post_type' => $post_type )
			);
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * AJAX handler for dedicated byline migration.
	 *
	 * @return void
	 */
	public static function handle_ajax_migrate_bylines() {
		check_ajax_referer( 'igihe_spip_migrator_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied' ) );
		}

		@set_time_limit( 0 );
		ignore_user_abort( true );
		wp_raise_memory_limit( 'admin' );

		try {
			$result = self::migrate_bylines();
			if ( $result['success'] ) {
				wp_send_json_success( $result );
			}

			wp_send_json_error( $result );
		} catch ( \Throwable $e ) {
			SPIP_Migration_Logger::log_error(
				'bylines',
				'migration_exception',
				$e->getMessage(),
				array()
			);
			wp_send_json_error( array( 'message' => $e->getMessage() ), 500 );
		}
	}

	/**
	 * AJAX handler for resetting rubrique mapping to defaults
	 */
	public static function handle_ajax_reset_mapping() {
		check_ajax_referer( 'igihe_spip_migrator_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied' ) );
		}

		if ( self::reset_rubrique_mapping() ) {
			// Log activity
			SPIP_Migration_Logger::log_activity(
				'article',
				'config',
				'Rubrique mapping reset to defaults',
				array()
			);

			wp_send_json_success( array(
				'message'      => 'Mapping reset to defaults',
				'post_type_preview' => self::get_article_count_by_post_type(),
			) );
		} else {
			wp_send_json_error( array( 'message' => 'Failed to reset mapping' ) );
		}
	}

	/**
	 * Determine post type for an article based on rubrique and title
	 *
	 * @param array $article Article data from SPIP
	 * @return string WordPress post type slug
	 */
	private static function determine_post_type( $article ) {
		$rubrique_id = (int) $article['id_rubrique'];
		$title = $article['titre'];

		// Get mapping configuration from WordPress options (NOT hardcoded)
		$config = self::get_rubrique_mapping();

		// Row-based rules take precedence (ordered)
		if ( isset( $config[ self::RULES_KEY ] ) && is_array( $config[ self::RULES_KEY ] ) ) {
			$rules = self::get_ordered_rules( $config[ self::RULES_KEY ] );
			foreach ( $rules as $rule ) {
				$rule_rubrique = isset( $rule['rubrique_id'] ) ? (int) $rule['rubrique_id'] : 0;
				$rule_post_type = isset( $rule['post_type'] ) ? $rule['post_type'] : '';
				$rule_field = isset( $rule['spip_field'] ) ? $rule['spip_field'] : '';
				$rule_value = isset( $rule['spip_value'] ) ? $rule['spip_value'] : '';

				if ( $rule_rubrique !== $rubrique_id || $rule_post_type === '' ) {
					continue;
				}

				if ( $rule_field === '' ) {
					return $rule_post_type;
				}

				if ( $rule_field === 'spip_articles.titre' && $rule_value !== '' ) {
					if ( self::match_like_pattern( $rule_value, $title ) ) {
						return $rule_post_type;
					}
				}
			}
		}

		// Check title pattern rules (fallback)
		if ( ! empty( $config['title_patterns'] ) && is_array( $config['title_patterns'] ) ) {
			foreach ( $config['title_patterns'] as $rule ) {
				$pattern      = isset( $rule['pattern'] ) ? $rule['pattern'] : '';
				$post_type    = isset( $rule['post_type'] ) ? $rule['post_type'] : '';
				$rubrique_ids = isset( $rule['rubrique_ids'] ) ? (array) $rule['rubrique_ids'] : array();

				if ( $pattern === '' || $post_type === '' ) {
					continue;
				}

				if ( ! empty( $rubrique_ids ) && ! in_array( $rubrique_id, $rubrique_ids, true ) ) {
					continue;
				}

				if ( self::match_like_pattern( $pattern, $title ) ) {
					return $post_type;
				}
			}
		}

		// Check rubrique mapping
		if ( isset( $config['mappings'][ $rubrique_id ] ) ) {
			return $config['mappings'][ $rubrique_id ];
		}

		// Default post type for unmapped rubriques
		return $config['default_post_type'];
	}

	/**
	 * Get migration statistics
	 *
	 * @return array Statistics array
	 */
	public static function get_stats() {
		global $wpdb;
		$articles_table = self::get_spip_table_name( 'articles' );

		// Get SPIP counts
		$spip_result = SPIP_Database::execute_sql(
			"SELECT COUNT(*) as total FROM {$articles_table}",
			true
		);
		$spip_total = $spip_result['success'] ? (int) $spip_result['rows'][0]['total'] : 0;

		// Get SPIP published count
		$spip_published_result = SPIP_Database::execute_sql(
			"SELECT COUNT(*) as total FROM {$articles_table} WHERE statut = 'publie'",
			true
		);
		$spip_published = $spip_published_result['success'] ? (int) $spip_published_result['rows'][0]['total'] : 0;

		// Get WordPress migrated count (query postmeta for spip_migrated = 1)
		$wp_migrated = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT post_id)
			 FROM {$wpdb->postmeta}
			 WHERE meta_key = 'spip_migrated'
			 AND meta_value = '1'"
		);

		// Get WordPress total posts count (all post types)
		$wp_total_posts = wp_count_posts( 'post' );
		$wp_total = $wp_total_posts->publish + $wp_total_posts->draft + $wp_total_posts->pending;

		// WordPress default posts (not migrated from SPIP)
		$wp_default = $wp_total - $wp_migrated;

		return array(
			'spip_total'     => $spip_total,
			'spip_published' => $spip_published,
			'wp_total'       => $wp_total,
			'wp_migrated'    => $wp_migrated,
			'wp_default'     => $wp_default,
			'status'         => SPIP_Redis_Helper::get_status( 'article' ),
		);
	}

	/**
	 * Get WordPress counts per post type
	 *
	 * @param array $post_types Post type slugs
	 * @return array
	 */
	public static function get_wp_counts_by_post_type( $post_types ) {
		global $wpdb;

		$post_types = array_filter( array_map( 'sanitize_key', (array) $post_types ) );
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );

		$total_sql = "
			SELECT post_type, COUNT(*) as total
			FROM {$wpdb->posts}
			WHERE post_type IN ({$placeholders})
			AND post_status NOT IN ('trash', 'auto-draft')
			GROUP BY post_type
		";

		$migrated_sql = "
			SELECT p.post_type, COUNT(DISTINCT p.ID) as migrated
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
			WHERE p.post_type IN ({$placeholders})
			AND p.post_status NOT IN ('trash', 'auto-draft')
			AND pm.meta_key = 'spip_migrated'
			AND pm.meta_value = '1'
			GROUP BY p.post_type
		";

		$total_rows    = $wpdb->get_results( $wpdb->prepare( $total_sql, $post_types ), ARRAY_A );
		$migrated_rows = $wpdb->get_results( $wpdb->prepare( $migrated_sql, $post_types ), ARRAY_A );

		$totals   = array();
		$migrated = array();

		foreach ( $total_rows as $row ) {
			$totals[ $row['post_type'] ] = (int) $row['total'];
		}

		foreach ( $migrated_rows as $row ) {
			$migrated[ $row['post_type'] ] = (int) $row['migrated'];
		}

		$results = array();
		foreach ( $post_types as $post_type ) {
			$total_count    = isset( $totals[ $post_type ] ) ? $totals[ $post_type ] : 0;
			$migrated_count = isset( $migrated[ $post_type ] ) ? $migrated[ $post_type ] : 0;
			$default_count  = max( 0, $total_count - $migrated_count );

			$results[ $post_type ] = array(
				'wp_total'    => $total_count,
				'wp_migrated' => $migrated_count,
				'wp_default'  => $default_count,
			);
		}

		return $results;
	}
}
