<?php
/**
 * Content Model: Byline Sync, User Sync and Admin Handlers
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Content_Model_Byline {

	private static $byline_auto_sync_suspended = false;

	public static function auto_assign_byline_from_post_author( $post_id, $post ) {
		if ( ! ( $post instanceof \WP_Post ) ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, self::get_byline_supported_post_types(), true ) ) {
			return;
		}

		if ( in_array( $post->post_status, array( 'auto-draft', 'inherit', 'trash' ), true ) ) {
			return;
		}

		if ( ! taxonomy_exists( self::TAXONOMY_BYLINE ) ) {
			return;
		}

		$existing = wp_get_object_terms( $post_id, self::TAXONOMY_BYLINE, array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $existing ) && ! empty( $existing ) ) {
			return;
		}

		$user_id = (int) $post->post_author;
		if ( $user_id <= 0 ) {
			return;
		}

		$term_id = self::sync_user_to_byline_term( $user_id );
		if ( $term_id <= 0 ) {
			return;
		}

		wp_set_object_terms( $post_id, array( $term_id ), self::TAXONOMY_BYLINE, false );
	}
	public static function render_byline_term_add_fields() {
		?>
		<div class="form-field">
			<label for="byline_image">Author Image</label>
			<div class="igihe-media-field" data-name="byline_image">
				<div class="igihe-media-controls">
					<input type="hidden" name="byline_image" id="byline_image" value="" />
					<input type="text" class="regular-text igihe-media-id-display" id="byline_image_display" value="" readonly placeholder="No image selected" />
					<button type="button" class="button igihe-media-select" data-target="byline_image" data-library="image">Select Image</button>
					<button type="button" class="button-link-delete igihe-media-clear" data-target="byline_image">Clear</button>
				</div>
				<div class="igihe-media-preview" data-target="byline_image"></div>
			</div>
		</div>
		<div class="form-field">
			<label for="byline_user_id">Linked WordPress User</label>
			<?php
			wp_dropdown_users( array(
				'name'             => 'byline_user_id',
				'id'               => 'byline_user_id',
				'show_option_none' => '— No linked user —',
				'option_none_value'=> '0',
				'selected'         => 0,
			) );
			?>
			<p>Optionally link this byline to an existing WordPress user account.</p>
		</div>
		<?php
	}

	public static function render_byline_term_edit_fields( $term, $taxonomy ) {
		$image_id = (int) get_term_meta( $term->term_id, self::TERM_META_BYLINE_IMAGE, true );
		$user_id  = (int) get_term_meta( $term->term_id, self::TERM_META_BYLINE_USER, true );
		$attachment = $image_id > 0 ? get_post( $image_id ) : null;
		$is_attachment = $attachment && $attachment->post_type === 'attachment';
		?>
		<tr class="form-field">
			<th scope="row"><label for="byline_image">Author Image</label></th>
			<td>
				<div class="igihe-media-field" data-name="byline_image">
					<div class="igihe-media-controls">
						<input type="hidden" name="byline_image" id="byline_image" value="<?php echo esc_attr( (string) $image_id ); ?>" />
						<input type="text" class="regular-text igihe-media-id-display" id="byline_image_display" value="<?php echo $image_id > 0 ? esc_attr( '#' . $image_id ) : ''; ?>" readonly placeholder="No image selected" />
						<button type="button" class="button igihe-media-select" data-target="byline_image" data-library="image">Select Image</button>
						<button type="button" class="button-link-delete igihe-media-clear" data-target="byline_image">Clear</button>
					</div>
					<?php if ( $is_attachment && wp_attachment_is_image( $image_id ) ) : ?>
						<div class="igihe-media-preview" data-target="byline_image">
							<?php echo wp_kses_post( wp_get_attachment_image( $image_id, 'thumbnail', false, array( 'class' => 'igihe-media-thumb' ) ) ); ?>
						</div>
					<?php else : ?>
						<div class="igihe-media-preview" data-target="byline_image"></div>
					<?php endif; ?>
				</div>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row"><label for="byline_user_id">Linked WordPress User</label></th>
			<td>
				<?php
				wp_dropdown_users( array(
					'name'             => 'byline_user_id',
					'id'               => 'byline_user_id',
					'show_option_none' => '— No linked user —',
					'option_none_value'=> '0',
					'selected'         => $user_id,
				) );
				?>
				<p class="description">Optionally link to a WordPress user account.</p>
			</td>
		</tr>
		<?php
	}

	public static function save_byline_term_meta( $term_id ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			return;
		}

		if ( isset( $_POST['byline_image'] ) ) {
			$val = absint( wp_unslash( $_POST['byline_image'] ) );
			$val > 0 ? update_term_meta( $term_id, self::TERM_META_BYLINE_IMAGE, $val ) : delete_term_meta( $term_id, self::TERM_META_BYLINE_IMAGE );
		}

		if ( isset( $_POST['byline_user_id'] ) ) {
			$val = absint( wp_unslash( $_POST['byline_user_id'] ) );
			$val > 0 ? update_term_meta( $term_id, self::TERM_META_BYLINE_USER, $val ) : delete_term_meta( $term_id, self::TERM_META_BYLINE_USER );
		}
	}

	public static function byline_term_columns( $columns ) {
		$columns['byline_image'] = 'Author Image';
		$columns['byline_user']  = 'Linked User';
		return $columns;
	}

	public static function byline_term_column_content( $content, $column_name, $term_id ) {
		if ( 'byline_image' === $column_name ) {
			$image_id = (int) get_term_meta( $term_id, self::TERM_META_BYLINE_IMAGE, true );
			if ( $image_id > 0 && wp_attachment_is_image( $image_id ) ) {
				$content = wp_get_attachment_image( $image_id, array( 40, 40 ), false, array( 'style' => 'border-radius: 50%;' ) );
			} else {
				$content = '—';
			}
		}

		if ( 'byline_user' === $column_name ) {
			$user_id = (int) get_term_meta( $term_id, self::TERM_META_BYLINE_USER, true );
			if ( $user_id > 0 ) {
				$user = get_user_by( 'id', $user_id );
				$content = $user ? esc_html( $user->display_name ) : '—';
			} else {
				$content = '—';
			}
		}

		return $content;
	}

	// -------------------------------------------------------
	// BYLINE SYNC & MIGRATION
	// -------------------------------------------------------

	public static function on_user_register( $user_id ) {
		if ( ! self::is_byline_auto_sync_enabled() ) {
			return;
		}
		self::sync_user_to_byline_term( (int) $user_id );
	}

	public static function suspend_byline_auto_sync() {
		self::$byline_auto_sync_suspended = true;
	}

	public static function resume_byline_auto_sync() {
		self::$byline_auto_sync_suspended = false;
	}

	public static function on_profile_update( $user_id, $old_user_data ) {
		if ( ! self::is_byline_auto_sync_enabled() ) {
			return;
		}
		self::sync_user_to_byline_term( (int) $user_id );
	}

	public static function on_user_role_change( $user_id, $role, $old_roles ) {
		if ( ! self::is_byline_auto_sync_enabled() ) {
			return;
		}
		self::sync_user_to_byline_term( (int) $user_id );
	}

	public static function on_user_deleted( $user_id ) {
		$existing = get_terms( array(
			'taxonomy'   => self::TAXONOMY_BYLINE,
			'hide_empty' => false,
			'meta_key'   => self::TERM_META_BYLINE_USER,
			'meta_value' => (int) $user_id,
			'number'     => 1,
		) );

		if ( empty( $existing ) || is_wp_error( $existing ) ) {
			return;
		}

		delete_term_meta( (int) $existing[0]->term_id, self::TERM_META_BYLINE_USER );
	}

	private static function sync_user_to_byline_term( $user_id ) {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return 0;
		}

		$name = $user->display_name ? $user->display_name : $user->user_login;
		$slug = sanitize_title( $name );
		$description = (string) get_user_meta( $user_id, 'description', true );

		// Check if term already exists (by linked user meta or slug).
		$existing = get_terms( array(
			'taxonomy'   => self::TAXONOMY_BYLINE,
			'hide_empty' => false,
			'meta_key'   => self::TERM_META_BYLINE_USER,
			'meta_value' => $user_id,
			'number'     => 1,
		) );

		if ( ! empty( $existing ) && ! is_wp_error( $existing ) ) {
			$term = $existing[0];
			wp_update_term( $term->term_id, self::TAXONOMY_BYLINE, array(
				'name'        => $name,
				'description' => $description,
			) );
			self::sync_user_avatar_to_byline_term( $term->term_id, $user_id );
			return $term->term_id;
		}

		// Check by slug match.
		$term_by_slug = get_term_by( 'slug', $slug, self::TAXONOMY_BYLINE );
		if ( $term_by_slug ) {
			update_term_meta( $term_by_slug->term_id, self::TERM_META_BYLINE_USER, $user_id );
			wp_update_term( $term_by_slug->term_id, self::TAXONOMY_BYLINE, array(
				'name'        => $name,
				'description' => $description,
			) );
			self::sync_user_avatar_to_byline_term( $term_by_slug->term_id, $user_id );
			return $term_by_slug->term_id;
		}

		// Create new term.
		$result = wp_insert_term( $name, self::TAXONOMY_BYLINE, array(
			'slug'        => $slug,
			'description' => $description,
		) );
		if ( is_wp_error( $result ) ) {
			return 0;
		}

		$term_id = $result['term_id'];
		update_term_meta( $term_id, self::TERM_META_BYLINE_USER, $user_id );
		self::sync_user_avatar_to_byline_term( $term_id, $user_id );

		return $term_id;
	}

	/**
	 * Bulk sync all users with posts to byline terms.
	 */
	public static function handle_sync_byline_users() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_sync_byline_users' );

		$user_ids = self::get_user_ids_with_posts();
		$synced = 0;

		foreach ( $user_ids as $user_id ) {
			$term_id = self::sync_user_to_byline_term( (int) $user_id );
			if ( $term_id > 0 ) {
				$synced++;
			}
		}

		$settings = self::get_byline_control_settings();
		$settings['last_synced_at'] = current_time( 'mysql' );
		$settings['last_synced_count'] = $synced;
		update_option( self::OPTION_BYLINE_CONTROL, $settings, false );

		$redirect = isset( $_POST['redirect'] ) ? wp_unslash( $_POST['redirect'] ) : '';
		$default_redirect = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$redirect_to = wp_validate_redirect( $redirect, $default_redirect );

		wp_safe_redirect( add_query_arg(
			array(
				'igihe_bylines_synced' => $synced,
			),
			$redirect_to
		) );
		exit;
	}

	/**
	 * Assign existing posts to linked byline terms based on post_author.
	 */
	public static function handle_assign_posts_to_bylines() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_assign_posts_to_bylines' );

		global $wpdb;

		$user_ids = self::get_user_ids_with_posts();
		$assigned = 0;
		$touched_tt_ids = array();

		foreach ( $user_ids as $user_id ) {
			$term_id = self::sync_user_to_byline_term( (int) $user_id );
			if ( $term_id <= 0 ) {
				continue;
			}

			$term_obj = get_term( $term_id, self::TAXONOMY_BYLINE );
			if ( ! $term_obj || is_wp_error( $term_obj ) || empty( $term_obj->term_taxonomy_id ) ) {
				continue;
			}

			$tt_id = (int) $term_obj->term_taxonomy_id;
			if ( $tt_id <= 0 ) {
				continue;
			}

			$assigned += self::assign_posts_by_author_to_term_taxonomy( (int) $user_id, $tt_id );
			$touched_tt_ids[] = $tt_id;
		}

		$touched_tt_ids = array_values( array_unique( array_map( 'absint', $touched_tt_ids ) ) );
		if ( ! empty( $touched_tt_ids ) ) {
			wp_update_term_count_now( $touched_tt_ids, self::TAXONOMY_BYLINE );
		}

		$settings = self::get_byline_control_settings();
		$settings['last_assigned_at'] = current_time( 'mysql' );
		$settings['last_assigned_count'] = (int) $assigned;
		update_option( self::OPTION_BYLINE_CONTROL, $settings, false );

		$redirect = isset( $_POST['redirect'] ) ? wp_unslash( $_POST['redirect'] ) : '';
		$default_redirect = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$redirect_to = wp_validate_redirect( $redirect, $default_redirect );

		wp_safe_redirect( add_query_arg(
			array(
				'igihe_bylines_assigned' => (int) $assigned,
			),
			$redirect_to
		) );
		exit;
	}

	public static function handle_save_byline_control() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_save_byline_control' );

		$settings = self::get_byline_control_settings();
		$settings['auto_sync_enabled'] = ! empty( $_POST['auto_sync_enabled'] ) ? 1 : 0;
		update_option( self::OPTION_BYLINE_CONTROL, $settings, false );

		wp_safe_redirect( add_query_arg(
			array(
				'page' => self::MENU_SLUG,
				'igihe_bylines_settings_saved' => 1,
			),
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public static function get_byline_control_settings() {
		$settings = get_option( self::OPTION_BYLINE_CONTROL, array() );
		$settings = is_array( $settings ) ? $settings : array();

		return wp_parse_args( $settings, array(
			'auto_sync_enabled' => 1,
			'last_synced_at'    => '',
			'last_synced_count' => 0,
			'last_assigned_at'  => '',
			'last_assigned_count' => 0,
		) );
	}

	public static function get_byline_control_summary() {
		$settings = self::get_byline_control_settings();
		$term_count = wp_count_terms( array(
			'taxonomy' => self::TAXONOMY_BYLINE,
			'hide_empty' => false,
		) );

		return array(
			'auto_sync_enabled' => ! empty( $settings['auto_sync_enabled'] ),
			'last_synced_at'    => (string) $settings['last_synced_at'],
			'last_synced_count' => (int) $settings['last_synced_count'],
			'last_assigned_at'  => (string) $settings['last_assigned_at'],
			'last_assigned_count' => (int) $settings['last_assigned_count'],
			'term_count'        => is_wp_error( $term_count ) ? 0 : (int) $term_count,
			'users_with_posts'  => count( self::get_user_ids_with_posts() ),
		);
	}
	private static function is_byline_auto_sync_enabled() {
		if ( self::$byline_auto_sync_suspended ) {
			return false;
		}

		$settings = self::get_byline_control_settings();
		return ! empty( $settings['auto_sync_enabled'] );
	}

	private static function get_user_ids_with_posts() {
		global $wpdb;
		$ids = $wpdb->get_col(
			"SELECT DISTINCT post_author
			 FROM {$wpdb->posts}
			 WHERE post_author > 0
			 AND post_type NOT IN ('revision','nav_menu_item')
			 AND post_status NOT IN ('auto-draft','inherit')"
		);

		return array_map( 'absint', is_array( $ids ) ? $ids : array() );
	}

	private static function assign_posts_by_author_to_term_taxonomy( $user_id, $term_taxonomy_id ) {
		global $wpdb;
		$post_types = self::get_byline_supported_post_types();
		if ( empty( $post_types ) ) {
			return 0;
		}

		$type_placeholders = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$prepare_args = array_merge( array( $term_taxonomy_id, $user_id ), $post_types );

		$posts_sql = call_user_func_array(
			array( $wpdb, 'prepare' ),
			array_merge(
				array(
			"SELECT p.ID
			 FROM {$wpdb->posts} p
			 LEFT JOIN {$wpdb->term_relationships} tr
			   ON tr.object_id = p.ID
			  AND tr.term_taxonomy_id = %d
			 WHERE p.post_author = %d
			   AND p.post_type IN ({$type_placeholders})
			   AND p.post_status NOT IN ('auto-draft','inherit','trash')
			   AND tr.object_id IS NULL"
				),
				$prepare_args
			)
		);

		$post_ids = $wpdb->get_col( $posts_sql );
		if ( empty( $post_ids ) ) {
			return 0;
		}

		$assigned = 0;
		$chunks = array_chunk( array_map( 'absint', $post_ids ), 500 );
		foreach ( $chunks as $chunk ) {
			$values = array();
			foreach ( $chunk as $post_id ) {
				$values[] = sprintf( '(%d,%d,0)', $post_id, $term_taxonomy_id );
			}

			if ( empty( $values ) ) {
				continue;
			}

			$sql = "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES " . implode( ',', $values );
			$result = $wpdb->query( $sql );
			if ( is_numeric( $result ) && (int) $result > 0 ) {
				$assigned += (int) $result;
			}
		}

		return (int) $assigned;
	}

	private static function sync_user_avatar_to_byline_term( $term_id, $user_id ) {
		$avatar_id = (int) get_user_meta( $user_id, 'wp_user_avatar', true );
		if ( $avatar_id > 0 ) {
			update_term_meta( $term_id, self::TERM_META_BYLINE_IMAGE, $avatar_id );
		}
	}

	private static function normalize_ps_byline_text( $value ) {
		$value = trim( wp_strip_all_tags( (string) $value ) );
		if ( $value === '' ) {
			return '';
		}
		$value = preg_replace( '/\s+/u', ' ', $value );
		return trim( (string) $value );
	}

	private static function is_author_fallback_byline_assignment( $post_author, $term_ids ) {
		$post_author = absint( $post_author );
		$term_ids = array_values( array_filter( array_map( 'absint', (array) $term_ids ) ) );
		if ( $post_author <= 0 || count( $term_ids ) !== 1 ) {
			return false;
		}

		$term_id = $term_ids[0];
		$linked_user_id = (int) get_term_meta( $term_id, self::TERM_META_BYLINE_USER, true );
		if ( $linked_user_id > 0 ) {
			return $linked_user_id === $post_author;
		}

		// Legacy fallback detection: some earlier runs created author-named terms without linked_user_id.
		$term = get_term( $term_id, self::TAXONOMY_BYLINE );
		$user = get_user_by( 'id', $post_author );
		if ( ! $term || is_wp_error( $term ) || ! $user ) {
			return false;
		}

		$term_name = self::normalize_ps_byline_text( (string) $term->name );
		$term_slug = sanitize_title( (string) $term->slug );

		$user_display = self::normalize_ps_byline_text( (string) $user->display_name );
		$user_login   = self::normalize_ps_byline_text( (string) $user->user_login );
		$user_nicename = self::normalize_ps_byline_text( (string) $user->user_nicename );

		$user_slugs = array(
			sanitize_title( $user_display ),
			sanitize_title( $user_login ),
			sanitize_title( $user_nicename ),
		);
		$user_names = array( $user_display, $user_login, $user_nicename );

		if ( in_array( $term_name, $user_names, true ) ) {
			return true;
		}

		return in_array( $term_slug, $user_slugs, true );
	}

	private static function find_or_create_byline_term_by_name( $name ) {
		$name = self::normalize_ps_byline_text( $name );
		if ( $name === '' ) {
			return 0;
		}

		$term = get_term_by( 'name', $name, self::TAXONOMY_BYLINE );
		if ( $term && ! is_wp_error( $term ) ) {
			return (int) $term->term_id;
		}

		$insert = wp_insert_term( $name, self::TAXONOMY_BYLINE );
		if ( is_wp_error( $insert ) ) {
			$existing = get_term_by( 'slug', sanitize_title( $name ), self::TAXONOMY_BYLINE );
			return ( $existing && ! is_wp_error( $existing ) ) ? (int) $existing->term_id : 0;
		}

		return isset( $insert['term_id'] ) ? (int) $insert['term_id'] : 0;
	}

	private static function get_author_fallback_bylines( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || (int) $post->post_author <= 0 ) {
			return array();
		}

		$user_id = (int) $post->post_author;
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return array();
		}

		$existing = get_terms( array(
			'taxonomy'   => self::TAXONOMY_BYLINE,
			'hide_empty' => false,
			'meta_key'   => self::TERM_META_BYLINE_USER,
			'meta_value' => $user_id,
			'number'     => 1,
		) );

		if ( ! empty( $existing ) && ! is_wp_error( $existing ) ) {
			$term = $existing[0];
			$image_id = (int) get_term_meta( $term->term_id, self::TERM_META_BYLINE_IMAGE, true );
			return array(
				array(
					'id'          => (int) $term->term_id,
					'name'        => (string) $term->name,
					'slug'        => (string) $term->slug,
					'description' => (string) $term->description,
					'image'       => $image_id > 0 ? self::format_attachment_for_rest( $image_id ) : self::get_default_byline_image_for_rest(),
					'user_id'     => $user_id,
				),
			);
		}

		return array(
			array(
				'id'          => 0,
				'name'        => (string) $user->display_name,
				'slug'        => sanitize_title( (string) $user->display_name ),
				'description' => (string) get_user_meta( $user_id, 'description', true ),
				'image'       => self::get_default_byline_image_for_rest(),
				'user_id'     => $user_id,
			),
		);
	}
}
