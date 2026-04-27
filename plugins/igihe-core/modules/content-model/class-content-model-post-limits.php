<?php
/**
 * Content Model: Post Limit Rules
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Content_Model_Post_Limits {

	// -------------------------------------------------------
	// POST LIMIT RULES
	// -------------------------------------------------------

	private static function render_post_limit_rule_row( $idx, $rule, $post_types, $taxonomies ) {
		$rule = self::sanitize_post_limit_rule( $rule );
		$name_prefix = 'post_limit_rules[' . (int) $idx . ']';
		?>
		<tr class="igihe-post-limit-rule-row">
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name_prefix ); ?>[enabled]" value="1" <?php checked( ! empty( $rule['enabled'] ) ); ?> />
				</label>
				<input type="hidden" name="<?php echo esc_attr( $name_prefix ); ?>[protect_current_post]" value="1" />
			</td>
			<td>
				<select name="<?php echo esc_attr( $name_prefix ); ?>[post_type]" class="widefat">
					<?php foreach ( $post_types as $pt => $label ) : ?>
						<option value="<?php echo esc_attr( $pt ); ?>" <?php selected( $rule['post_type'], $pt ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="<?php echo esc_attr( $name_prefix ); ?>[taxonomy]" class="widefat">
					<option value="">Select taxonomy</option>
					<?php foreach ( $taxonomies as $tax => $label ) : ?>
						<option value="<?php echo esc_attr( $tax ); ?>" <?php selected( $rule['taxonomy'], $tax ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td>
				<select name="<?php echo esc_attr( $name_prefix ); ?>[match_mode]" class="widefat igihe-post-limit-match-mode">
					<option value="all_terms" <?php selected( $rule['match_mode'], 'all_terms' ); ?>>All</option>
					<option value="include_terms" <?php selected( $rule['match_mode'], 'include_terms' ); ?>>Include</option>
					<option value="exclude_terms" <?php selected( $rule['match_mode'], 'exclude_terms' ); ?>>Exclude</option>
				</select>
			</td>
			<td>
				<input
					type="text"
					name="<?php echo esc_attr( $name_prefix ); ?>[term_ids]"
					class="widefat igihe-post-limit-term-ids"
					value="<?php echo esc_attr( implode( ',', array_map( 'intval', (array) $rule['term_ids'] ) ) ); ?>"
					placeholder="70,72,205"
					<?php disabled( $rule['match_mode'] === 'all_terms' ); ?>
				/>
			</td>
			<td>
				<input type="number" min="1" step="1" name="<?php echo esc_attr( $name_prefix ); ?>[limit]" class="small-text" value="<?php echo esc_attr( (string) max( 1, (int) $rule['limit'] ) ); ?>" />
			</td>
			<td>
				<select name="<?php echo esc_attr( $name_prefix ); ?>[overflow_action]" class="widefat igihe-post-limit-action">
					<option value="draft_post" <?php selected( $rule['overflow_action'], 'draft_post' ); ?>>Draft oldest</option>
					<option value="remove_matching_terms" <?php selected( $rule['overflow_action'], 'remove_matching_terms' ); ?>>Remove matching term(s)</option>
					<option value="move_to_term" <?php selected( $rule['overflow_action'], 'move_to_term' ); ?>>Move to term</option>
				</select>
			</td>
			<td>
				<div class="igihe-plr-last-col">
					<input type="number" min="1" step="1" name="<?php echo esc_attr( $name_prefix ); ?>[fallback_term_id]" class="small-text igihe-post-limit-fallback-term" value="<?php echo esc_attr( (string) absint( $rule['fallback_term_id'] ) ); ?>" <?php disabled( $rule['overflow_action'] !== 'move_to_term' ); ?> />
					<button type="button" class="button-link-delete igihe-remove-post-limit-rule">Remove</button>
				</div>
			</td>
		</tr>
		<?php
	}

	private static function get_post_types_for_limit_rules() {
		$objects = get_post_types( array( 'show_ui' => true ), 'objects' );
		$options = array();
		foreach ( $objects as $post_type => $obj ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}
			$options[ $post_type ] = isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : $post_type;
		}
		ksort( $options );
		return $options;
	}

	private static function get_taxonomies_for_limit_rules() {
		$objects = get_taxonomies( array( 'show_ui' => true ), 'objects' );
		$options = array();
		foreach ( $objects as $taxonomy => $obj ) {
			$options[ $taxonomy ] = isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name . ' (' . $taxonomy . ')' : $taxonomy;
		}
		ksort( $options );
		return $options;
	}

	public static function get_post_limit_rules() {
		$rules = get_option( self::OPTION_POST_LIMIT_RULES, array() );
		$rules = is_array( $rules ) ? $rules : array();
		$clean = array();
		foreach ( $rules as $rule ) {
			$parsed = self::sanitize_post_limit_rule( $rule );
			if ( self::is_valid_post_limit_rule( $parsed ) ) {
				$clean[] = $parsed;
			}
		}
		return $clean;
	}

	private static function sanitize_post_limit_rule( $rule ) {
		$rule = is_array( $rule ) ? $rule : array();
		$match_mode = isset( $rule['match_mode'] ) ? sanitize_key( (string) $rule['match_mode'] ) : 'all_terms';
		if ( ! in_array( $match_mode, array( 'all_terms', 'include_terms', 'exclude_terms' ), true ) ) {
			$match_mode = 'all_terms';
		}
		$overflow_action = isset( $rule['overflow_action'] ) ? sanitize_key( (string) $rule['overflow_action'] ) : 'draft_post';
		if ( ! in_array( $overflow_action, array( 'draft_post', 'remove_matching_terms', 'move_to_term' ), true ) ) {
			$overflow_action = 'draft_post';
		}
		$term_ids_raw = isset( $rule['term_ids'] ) ? $rule['term_ids'] : array();
		if ( ! is_array( $term_ids_raw ) ) {
			$term_ids_raw = preg_split( '/\s*,\s*/', (string) $term_ids_raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		$term_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $term_ids_raw ) ) ) );

		return array(
			'enabled'             => ! empty( $rule['enabled'] ) ? 1 : 0,
			'post_type'           => isset( $rule['post_type'] ) ? sanitize_key( (string) $rule['post_type'] ) : '',
			'taxonomy'            => isset( $rule['taxonomy'] ) ? sanitize_key( (string) $rule['taxonomy'] ) : '',
			'match_mode'          => $match_mode,
			'term_ids'            => $term_ids,
			'limit'               => max( 1, absint( isset( $rule['limit'] ) ? $rule['limit'] : 1 ) ),
			'overflow_action'     => $overflow_action,
			'fallback_term_id'    => absint( isset( $rule['fallback_term_id'] ) ? $rule['fallback_term_id'] : 0 ),
			'protect_current_post'=> ! isset( $rule['protect_current_post'] ) || ! empty( $rule['protect_current_post'] ) ? 1 : 0,
		);
	}

	private static function is_valid_post_limit_rule( $rule ) {
		if ( empty( $rule['post_type'] ) || ! post_type_exists( $rule['post_type'] ) ) {
			return false;
		}
		if ( empty( $rule['taxonomy'] ) || ! taxonomy_exists( $rule['taxonomy'] ) ) {
			return false;
		}
		if ( ! is_object_in_taxonomy( $rule['post_type'], $rule['taxonomy'] ) ) {
			return false;
		}
		if ( $rule['match_mode'] !== 'all_terms' && empty( $rule['term_ids'] ) ) {
			return false;
		}
		foreach ( (array) $rule['term_ids'] as $term_id ) {
			$term = get_term( (int) $term_id, $rule['taxonomy'] );
			if ( ! $term || is_wp_error( $term ) ) {
				return false;
			}
		}
		if ( in_array( $rule['overflow_action'], array( 'remove_matching_terms', 'move_to_term' ), true ) && $rule['match_mode'] !== 'include_terms' ) {
			return false;
		}
		if ( $rule['overflow_action'] === 'move_to_term' ) {
			$fallback = get_term( (int) $rule['fallback_term_id'], $rule['taxonomy'] );
			if ( ! $fallback || is_wp_error( $fallback ) ) {
				return false;
			}
			if ( in_array( (int) $rule['fallback_term_id'], array_map( 'intval', (array) $rule['term_ids'] ), true ) ) {
				return false;
			}
		}
		return true;
	}

	public static function handle_save_post_limit_rules() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_save_post_limit_rules' );

		$raw_rules = isset( $_POST['post_limit_rules'] ) ? wp_unslash( $_POST['post_limit_rules'] ) : array();
		$raw_rules = is_array( $raw_rules ) ? $raw_rules : array();
		$rules = array();
		foreach ( $raw_rules as $rule ) {
			$parsed = self::sanitize_post_limit_rule( $rule );
			if ( self::is_valid_post_limit_rule( $parsed ) ) {
				$rules[] = $parsed;
			}
		}

		update_option( self::OPTION_POST_LIMIT_RULES, $rules, false );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::MENU_SLUG,
					'igihe_post_limit_rules_saved' => count( $rules ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function handle_sync_post_limit_rules() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_sync_post_limit_rules' );

		$dry_run = ! empty( $_POST['dry_run'] );
		@set_time_limit( 0 );
		ignore_user_abort( true );

		$rules = self::get_post_limit_rules();
		$actions = 0;
		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) ) {
				continue;
			}
			$actions += self::enforce_single_post_limit_rule( $rule, 0, false, $dry_run );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::MENU_SLUG,
					'igihe_post_limit_sync_actions' => (int) $actions,
					'igihe_post_limit_sync_dry' => $dry_run ? 1 : 0,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function enforce_post_limit_rules_on_publish( $new_status, $old_status, $post ) {
		if ( self::$enforcing_post_limits ) {
			return;
		}
		if ( ! ( $post instanceof \WP_Post ) ) {
			return;
		}
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}

		$rules = self::get_post_limit_rules();
		if ( empty( $rules ) ) {
			return;
		}

		self::$enforcing_post_limits = true;
		$affected = 0;
		foreach ( $rules as $rule ) {
			if ( empty( $rule['enabled'] ) || $rule['post_type'] !== $post->post_type ) {
				continue;
			}
			if ( ! self::post_matches_limit_rule( $post->ID, $rule ) ) {
				continue;
			}
			$affected += self::enforce_single_post_limit_rule( $rule, (int) $post->ID, true, false );
		}
		self::$enforcing_post_limits = false;

		if ( $affected > 0 && is_admin() ) {
			set_transient(
				self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
				array(
					'type'    => 'warning',
					'message' => sprintf( 'Post limit rules adjusted %d older post(s) after publish.', $affected ),
				),
				120
			);
		}
	}

	private static function enforce_single_post_limit_rule( $rule, $current_post_id = 0, $is_publish_event = false, $dry_run = false ) {
		$current_post_id = absint( $current_post_id );
		$protect_current = ! empty( $rule['protect_current_post'] ) && $current_post_id > 0 && $is_publish_event;

		$candidate_args = self::get_post_limit_rule_query_args( $rule, $protect_current ? array( $current_post_id ) : array(), 1 );
		if ( empty( $candidate_args ) ) {
			return 0;
		}
		$count_query = new \WP_Query( $candidate_args );
		$total_candidates = (int) $count_query->found_posts;
		wp_reset_postdata();

		$effective_limit = (int) $rule['limit'];
		if ( $protect_current ) {
			$effective_limit = max( 0, $effective_limit - 1 );
		}

		$overflow = max( 0, $total_candidates - $effective_limit );
		if ( $overflow <= 0 ) {
			return 0;
		}

		$affected = 0;
		$chunk_size = 200;
		$remaining = $overflow;
		while ( $remaining > 0 ) {
			$batch_args = self::get_post_limit_rule_query_args( $rule, $protect_current ? array( $current_post_id ) : array(), min( $chunk_size, $remaining ) );
			if ( empty( $batch_args ) ) {
				break;
			}
			$batch_query = new \WP_Query( $batch_args );
			$post_ids = array_map( 'absint', (array) $batch_query->posts );
			wp_reset_postdata();
			if ( empty( $post_ids ) ) {
				break;
			}
			$affected += self::apply_post_limit_overflow_action( $rule, $post_ids, $dry_run );
			$remaining -= count( $post_ids );
		}

		return (int) $affected;
	}

	private static function get_post_limit_rule_query_args( $rule, $exclude_post_ids, $posts_per_page ) {
		$args = array(
			'post_type'              => $rule['post_type'],
			'post_status'            => 'publish',
			'fields'                 => 'ids',
			'posts_per_page'         => max( 1, (int) $posts_per_page ),
			'orderby'                => array( 'date' => 'ASC', 'ID' => 'ASC' ),
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$exclude_post_ids = array_values( array_filter( array_map( 'absint', (array) $exclude_post_ids ) ) );
		if ( ! empty( $exclude_post_ids ) ) {
			$args['post__not_in'] = $exclude_post_ids;
		}

		if ( $rule['match_mode'] === 'include_terms' ) {
			$args['tax_query'] = array(
				array(
					'taxonomy'         => $rule['taxonomy'],
					'field'            => 'term_id',
					'terms'            => array_map( 'intval', (array) $rule['term_ids'] ),
					'operator'         => 'IN',
					'include_children' => false,
				),
			);
		} elseif ( $rule['match_mode'] === 'exclude_terms' ) {
			$args['tax_query'] = array(
				array(
					'taxonomy'         => $rule['taxonomy'],
					'field'            => 'term_id',
					'terms'            => array_map( 'intval', (array) $rule['term_ids'] ),
					'operator'         => 'NOT IN',
					'include_children' => false,
				),
			);
		}

		return $args;
	}

	private static function post_matches_limit_rule( $post_id, $rule ) {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== $rule['post_type'] ) {
			return false;
		}
		if ( $rule['match_mode'] === 'all_terms' ) {
			return true;
		}
		$term_ids = wp_get_object_terms( $post_id, $rule['taxonomy'], array( 'fields' => 'ids' ) );
		if ( is_wp_error( $term_ids ) ) {
			return false;
		}
		$term_ids = array_map( 'intval', (array) $term_ids );
		$selected = array_map( 'intval', (array) $rule['term_ids'] );
		$intersection = array_intersect( $term_ids, $selected );
		if ( $rule['match_mode'] === 'include_terms' ) {
			return ! empty( $intersection );
		}
		if ( $rule['match_mode'] === 'exclude_terms' ) {
			return empty( $intersection );
		}
		return false;
	}

	private static function apply_post_limit_overflow_action( $rule, $post_ids, $dry_run = false ) {
		$post_ids = array_values( array_filter( array_map( 'absint', (array) $post_ids ) ) );
		if ( empty( $post_ids ) ) {
			return 0;
		}
		if ( $dry_run ) {
			return count( $post_ids );
		}

		$affected = 0;
		if ( $rule['overflow_action'] === 'draft_post' ) {
			foreach ( $post_ids as $post_id ) {
				$result = wp_update_post(
					array(
						'ID'          => $post_id,
						'post_status' => 'draft',
					),
					true
				);
				if ( ! is_wp_error( $result ) ) {
					$affected++;
				}
			}
			return $affected;
		}

		$match_term_ids = array_map( 'intval', (array) $rule['term_ids'] );
		if ( empty( $match_term_ids ) ) {
			return 0;
		}

		foreach ( $post_ids as $post_id ) {
			$removed = wp_remove_object_terms( $post_id, $match_term_ids, $rule['taxonomy'] );
			if ( is_wp_error( $removed ) ) {
				continue;
			}

			if ( $rule['overflow_action'] === 'move_to_term' && ! empty( $rule['fallback_term_id'] ) ) {
				$added = wp_add_object_terms( $post_id, array( (int) $rule['fallback_term_id'] ), $rule['taxonomy'] );
				if ( is_wp_error( $added ) ) {
					continue;
				}
			}

			$affected++;
		}

		return $affected;
	}
}
