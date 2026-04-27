<?php
/**
 * Content Model: Post Types, Metaboxes and Post Type Switcher
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Content_Model_Post_Types {

	/**
	 * Register custom post types.
	 *
	 * @return void
	 */
	public static function register_post_types() {
		self::register_post_type_advertisement();
		self::register_post_type_advertorial();
		self::register_post_type_announcement();
		self::register_post_type_fact_of_day();
		self::register_post_type_opinion();
	}

	/**
	 * Register post meta with REST schema.
	 *
	 * @return void
	 */
	public static function register_meta() {
		$meta = array(
			'advertisement' => array(
				'ads_image'  => array( 'type' => 'integer', 'show_in_rest' => true, 'sanitize_callback' => 'absint' ),
				'igh_ad_url' => array( 'type' => 'string', 'show_in_rest' => true, 'sanitize_callback' => 'esc_url_raw' ),
			),
			'announcement' => array(
				'file' => array( 'type' => 'integer', 'show_in_rest' => true, 'sanitize_callback' => 'absint' ),
			),
		);

		foreach ( $meta as $post_type => $fields ) {
			foreach ( $fields as $meta_key => $config ) {
				$args = array(
					'type'              => $config['type'],
					'single'            => true,
					'sanitize_callback' => $config['sanitize_callback'],
					'show_in_rest'      => $config['show_in_rest'],
					'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
						return get_post_status( $post_id ) === 'publish' || current_user_can( 'edit_post', $post_id );
					},
				);

				if ( $config['show_in_rest'] && $config['type'] === 'integer' ) {
					$args['show_in_rest'] = array(
						'schema' => array(
							'type' => 'integer',
						),
					);
				}

				register_post_meta( $post_type, $meta_key, $args );
			}
		}

	}

	/**
	 * Register editor metaboxes.
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Current post object.
	 * @return void
	 */
	public static function register_meta_boxes( $post_type = '', $post = null ) {
		add_meta_box(
			'igihe-ads-information',
			'Ads Information',
			array( __CLASS__, 'render_ads_metabox' ),
			'advertisement',
			'normal',
			'default'
		);

		add_meta_box(
			'igihe-announcement-file',
			'Announcement File',
			array( __CLASS__, 'render_announcement_file_metabox' ),
			'announcement',
			'normal',
			'default'
		);

		// Post Type Switcher — show on all public post types for editors+.
		if ( current_user_can( 'edit_others_posts' ) ) {
			$switchable_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'names' );
			unset( $switchable_types['attachment'] );
			foreach ( $switchable_types as $pt ) {
				add_meta_box(
					'igihe-post-type-switcher',
					'Post Type',
					array( __CLASS__, 'render_post_type_switcher_metabox' ),
					$pt,
					'side',
					'default'
				);
			}
		}

	}

	/**
	 * Persist supported custom fields.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public static function save_post_meta( $post_id, $post ) {
		if ( ! isset( $_POST['igihe_content_model_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['igihe_content_model_nonce'] ) ), 'igihe_content_model_save' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( $post->post_type === 'advertisement' ) {
			self::save_int_meta(
				$post_id,
				'ads_image',
				array(
					'attachment' => true,
					'image'      => true,
				)
			);
			self::save_url_meta( $post_id, 'igh_ad_url' );
			self::enforce_advertisement_requirements( $post_id, $post );
		}

		if ( $post->post_type === 'announcement' ) {
			self::save_int_meta(
				$post_id,
				'file',
				array(
					'attachment' => true,
				)
			);
		}

	}
	private static function register_post_type_advertisement() {
		if ( post_type_exists( 'advertisement' ) ) {
			return;
		}

		register_post_type(
			'advertisement',
			array(
				'labels' => array(
					'name'               => 'Advertisements',
					'singular_name'      => 'Advertisement',
					'menu_name'          => 'Advertisements',
					'all_items'          => 'All Advertisements',
					'edit_item'          => 'Edit Advertisement',
					'view_item'          => 'View Advertisement',
					'view_items'         => 'View Advertisements',
					'add_new_item'       => 'Add Advertisement',
					'add_new'            => 'Add Advertisement',
					'new_item'           => 'New Advertisement',
					'parent_item_colon'  => 'Parent Advertisement:',
					'search_items'       => 'Search Advertisements',
					'not_found'          => 'No advertisements found',
					'not_found_in_trash' => 'No advertisements found in Trash',
					'archives'           => 'Advertisement Archives',
					'attributes'         => 'Advertisement Attributes',
				),
				'public'          => true,
				'show_in_rest'    => true,
				'menu_icon'       => 'dashicons-analytics',
				'capability_type' => array( 'advertisement', 'advertisements' ),
				'map_meta_cap'    => true,
				'supports'        => array( 'title', 'revisions', 'page-attributes', 'custom-fields' ),
				'taxonomies'      => array( 'post_tag', 'hashtag' ),
				'delete_with_user'=> false,
			)
		);
	}

	private static function register_post_type_advertorial() {
		if ( post_type_exists( 'advertorial' ) ) {
			return;
		}

		register_post_type(
			'advertorial',
			array(
				'labels' => array(
					'name'               => 'Advertorials',
					'singular_name'      => 'Advertorial',
					'menu_name'          => 'Advertorials',
					'all_items'          => 'All Advertorials',
					'edit_item'          => 'Edit Advertorial',
					'view_item'          => 'View Advertorial',
					'view_items'         => 'View Advertorials',
					'add_new_item'       => 'Add New Advertorial',
					'add_new'            => 'Add New Advertorial',
					'new_item'           => 'New Advertorial',
					'parent_item_colon'  => 'Parent Advertorial:',
					'search_items'       => 'Search Advertorials',
					'not_found'          => 'No advertorials found',
					'not_found_in_trash' => 'No advertorials found in Trash',
					'archives'           => 'Advertorial Archives',
					'attributes'         => 'Advertorial Attributes',
				),
				'public'           => true,
				'show_in_rest'     => true,
				'menu_icon'        => 'dashicons-feedback',
				'map_meta_cap'     => true,
				'supports'         => array( 'title', 'author', 'comments', 'editor', 'excerpt', 'revisions', 'page-attributes', 'thumbnail', 'custom-fields' ),
				'taxonomies'       => array( 'post_tag' ),
				'delete_with_user' => false,
			)
		);
	}

	private static function register_post_type_announcement() {
		if ( post_type_exists( 'announcement' ) ) {
			return;
		}

		register_post_type(
			'announcement',
			array(
				'labels' => array(
					'name'               => 'Announcements',
					'singular_name'      => 'Announcement',
					'menu_name'          => 'Announcements',
					'all_items'          => 'All Announcements',
					'edit_item'          => 'Edit Announcement',
					'view_item'          => 'View Announcement',
					'view_items'         => 'View Announcements',
					'add_new_item'       => 'Add New Announcement',
					'add_new'            => 'Add New Announcement',
					'new_item'           => 'New Announcement',
					'parent_item_colon'  => 'Parent Announcement:',
					'search_items'       => 'Search Announcements',
					'not_found'          => 'No announcements found',
					'not_found_in_trash' => 'No announcements found in Trash',
					'archives'           => 'Announcement Archives',
					'attributes'         => 'Announcement Attributes',
				),
				'public'           => true,
				'show_in_rest'     => true,
				'menu_icon'        => 'dashicons-media-document',
				'map_meta_cap'     => true,
				'supports'         => array( 'title', 'author', 'revisions', 'custom-fields' ),
				'taxonomies'       => array( 'post_tag' ),
				'delete_with_user' => false,
			)
		);
	}

	private static function register_post_type_fact_of_day() {
		if ( post_type_exists( 'fact-of-the-day' ) ) {
			return;
		}

		register_post_type(
			'fact-of-the-day',
			array(
				'labels' => array(
					'name'               => 'Facts of the day',
					'singular_name'      => 'Fact of the day',
					'menu_name'          => 'Facts of the day',
					'all_items'          => 'All Facts of the day',
					'edit_item'          => 'Edit Fact of the day',
					'view_item'          => 'View Fact of the day',
					'view_items'         => 'View Facts of the day',
					'add_new_item'       => 'Add New Fact of the day',
					'add_new'            => 'Add New Fact of the day',
					'new_item'           => 'New Fact of the day',
					'parent_item_colon'  => 'Parent Fact of the day:',
					'search_items'       => 'Search Facts of the day',
					'not_found'          => 'No facts of the day found',
					'not_found_in_trash' => 'No facts of the day found in Trash',
					'archives'           => 'Fact of the day Archives',
					'attributes'         => 'Fact of the day Attributes',
				),
				'public'           => true,
				'show_in_rest'     => true,
				'menu_icon'        => 'dashicons-book-alt',
				'map_meta_cap'     => true,
				'supports'         => array( 'title', 'excerpt', 'revisions', 'custom-fields' ),
				'taxonomies'       => array( 'post_tag' ),
				'delete_with_user' => false,
			)
		);
	}

	private static function register_post_type_opinion() {
		if ( post_type_exists( 'opinion' ) ) {
			return;
		}

		register_post_type(
			'opinion',
			array(
				'labels' => array(
					'name'               => 'Opinions',
					'singular_name'      => 'Opinion',
					'menu_name'          => 'Opinions',
					'all_items'          => 'All Opinions',
					'edit_item'          => 'Edit Opinion',
					'view_item'          => 'View Opinion',
					'view_items'         => 'View Opinions',
					'add_new_item'       => 'Add New Opinion',
					'add_new'            => 'Add New Opinion',
					'new_item'           => 'New Opinion',
					'parent_item_colon'  => 'Parent Opinion:',
					'search_items'       => 'Search Opinions',
					'not_found'          => 'No opinions found',
					'not_found_in_trash' => 'No opinions found in Trash',
					'archives'           => 'Opinion Archives',
					'attributes'         => 'Opinion Attributes',
				),
				'public'           => true,
				'show_in_rest'     => true,
				'menu_icon'        => 'dashicons-format-chat',
				'map_meta_cap'     => true,
				'supports'         => array( 'title', 'author', 'comments', 'editor', 'excerpt', 'revisions', 'page-attributes', 'thumbnail', 'custom-fields' ),
				'taxonomies'       => array( 'category', 'post_tag', 'hashtag' ),
				'delete_with_user' => false,
			)
		);
	}

	public static function render_ads_metabox( $post ) {
		self::render_nonce();
		$image_id = (int) get_post_meta( $post->ID, 'ads_image', true );
		$ad_url   = (string) get_post_meta( $post->ID, 'igh_ad_url', true );
		?>
		<div class="igihe-content-model-fields">
			<?php self::render_media_selector( 'ads_image', $image_id, 'Select Ads Image', 'image' ); ?>
			<label for="igh_ad_url"><strong>Ad Redirect URL</strong></label>
			<input type="url" class="widefat" name="igh_ad_url" id="igh_ad_url" value="<?php echo esc_attr( $ad_url ); ?>" />
		</div>
		<?php
	}

	public static function render_contributor_metabox( $post ) {
		self::render_nonce();
		$name = (string) get_post_meta( $post->ID, 'contributor_name', true );
		$image_id = (int) get_post_meta( $post->ID, 'contributor_image', true );
		?>
		<div class="igihe-content-model-fields">
			<label for="contributor_name"><strong>Contributor Name</strong></label>
			<input type="text" class="widefat" name="contributor_name" id="contributor_name" value="<?php echo esc_attr( $name ); ?>" />
			<?php self::render_media_selector( 'contributor_image', $image_id, 'Select Contributor Image', 'image' ); ?>
		</div>
		<?php
	}

	public static function render_announcement_file_metabox( $post ) {
		self::render_nonce();
		$file_id = (int) get_post_meta( $post->ID, 'file', true );
		?>
		<div class="igihe-content-model-fields">
			<?php self::render_media_selector( 'file', $file_id, 'Select File', '' ); ?>
		</div>
		<?php
	}

	public static function render_post_fields_metabox( $post ) {
		self::render_nonce();
		$fields = array(
			'surtitre'  => 'Sur titre',
			'soustitre' => 'Sous titre',
			'nom_site'  => 'Nom site',
			'url_site'  => 'URL site',
		);
		?>
		<div class="igihe-content-model-fields">
			<?php foreach ( $fields as $key => $label ) : ?>
				<label for="<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label>
				<input
					type="<?php echo $key === 'url_site' ? 'url' : 'text'; ?>"
					class="widefat"
					name="<?php echo esc_attr( $key ); ?>"
					id="<?php echo esc_attr( $key ); ?>"
					value="<?php echo esc_attr( (string) get_post_meta( $post->ID, $key, true ) ); ?>"
				/>
			<?php endforeach; ?>

			<label for="descriptif"><strong>Descriptif</strong></label>
			<?php
			wp_editor(
				(string) get_post_meta( $post->ID, 'descriptif', true ),
				'igihe_descriptif_editor',
				array(
					'textarea_name' => 'descriptif',
					'textarea_rows' => 6,
				)
			);
			?>

			<label for="ps"><strong>PS</strong></label>
			<?php
			wp_editor(
				(string) get_post_meta( $post->ID, 'ps', true ),
				'igihe_ps_editor',
				array(
					'textarea_name' => 'ps',
					'textarea_rows' => 4,
				)
			);
			?>
		</div>
		<?php
	}

	// -------------------------------------------------------
	// POST TYPE SWITCHER
	// -------------------------------------------------------

	public static function render_post_type_switcher_metabox( $post ) {
		$current_type = $post->post_type;
		$post_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'objects' );
		unset( $post_types['attachment'] );
		wp_nonce_field( 'igihe_post_type_switch', 'igihe_post_type_switch_nonce' );
		?>
		<select name="igihe_post_type_switch" id="igihe_post_type_switch" class="widefat">
			<?php foreach ( $post_types as $slug => $obj ) : ?>
				<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $slug, $current_type ); ?>>
					<?php echo esc_html( $obj->labels->singular_name ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<p class="description">Change the post type. Taxonomies not shared with the target type will be detached.</p>
		<?php
	}

	public static function save_post_type_switch( $post_id, $post ) {
		if ( ! isset( $_POST['igihe_post_type_switch_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['igihe_post_type_switch_nonce'] ) ), 'igihe_post_type_switch' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$new_type = isset( $_POST['igihe_post_type_switch'] ) ? sanitize_key( wp_unslash( $_POST['igihe_post_type_switch'] ) ) : '';
		if ( '' === $new_type || $new_type === $post->post_type ) {
			return;
		}

		$valid_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'names' );
		unset( $valid_types['attachment'] );
		if ( ! isset( $valid_types[ $new_type ] ) ) {
			return;
		}

		// Log the change for audit.
		$history = get_post_meta( $post_id, '_post_type_history', true );
		$history = is_array( $history ) ? $history : array();
		$history[] = array(
			'from' => $post->post_type,
			'to'   => $new_type,
			'date' => current_time( 'mysql' ),
			'user' => get_current_user_id(),
		);
		update_post_meta( $post_id, '_post_type_history', $history );

		// Switch the post type directly via SQL to avoid infinite save_post loop.
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array( 'post_type' => $new_type ),
			array( 'ID' => $post_id ),
			array( '%s' ),
			array( '%d' )
		);
		clean_post_cache( $post_id );
	}

	public static function register_bulk_post_type_hooks() {
		$public_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'names' );
		unset( $public_types['attachment'] );
		foreach ( $public_types as $pt ) {
			add_filter( 'bulk_actions-edit-' . $pt, array( __CLASS__, 'register_bulk_post_type_action' ) );
			add_filter( 'handle_bulk_actions-edit-' . $pt, array( __CLASS__, 'handle_bulk_post_type_switch' ), 10, 3 );
		}
	}

	public static function register_bulk_post_type_action( $bulk_actions ) {
		$post_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'objects' );
		unset( $post_types['attachment'] );
		foreach ( $post_types as $slug => $obj ) {
			$bulk_actions[ 'igihe_switch_to_' . $slug ] = 'Move to: ' . $obj->labels->singular_name;
		}
		return $bulk_actions;
	}

	public static function handle_bulk_post_type_switch( $redirect_to, $doaction, $post_ids ) {
		if ( strpos( $doaction, 'igihe_switch_to_' ) !== 0 ) {
			return $redirect_to;
		}

		if ( ! current_user_can( 'edit_others_posts' ) ) {
			return $redirect_to;
		}

		$new_type = substr( $doaction, strlen( 'igihe_switch_to_' ) );
		$valid_types = get_post_types( array( 'public' => true, 'show_ui' => true ), 'names' );
		unset( $valid_types['attachment'] );
		if ( ! isset( $valid_types[ $new_type ] ) ) {
			return $redirect_to;
		}

		global $wpdb;
		$switched = 0;

		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || $post->post_type === $new_type ) {
				continue;
			}

			$history = get_post_meta( $post_id, '_post_type_history', true );
			$history = is_array( $history ) ? $history : array();
			$history[] = array(
				'from' => $post->post_type,
				'to'   => $new_type,
				'date' => current_time( 'mysql' ),
				'user' => get_current_user_id(),
			);
			update_post_meta( $post_id, '_post_type_history', $history );

			$wpdb->update(
				$wpdb->posts,
				array( 'post_type' => $new_type ),
				array( 'ID' => (int) $post_id ),
				array( '%s' ),
				array( '%d' )
			);
			clean_post_cache( (int) $post_id );
			$switched++;
		}

		return add_query_arg( 'igihe_switched_post_type', $switched, $redirect_to );
	}
	private static function render_media_selector( $name, $value, $button_label, $library_type ) {
		$attachment = $value > 0 ? get_post( $value ) : null;
		$is_attachment = $attachment && $attachment->post_type === 'attachment';
		$file_url = $is_attachment ? wp_get_attachment_url( $value ) : '';
		$file_label = $is_attachment ? get_the_title( $value ) : '';
		?>
		<div class="igihe-media-field" data-name="<?php echo esc_attr( $name ); ?>">
			<label for="<?php echo esc_attr( $name ); ?>"><strong><?php echo esc_html( ucwords( str_replace( '_', ' ', $name ) ) ); ?></strong></label>
			<div class="igihe-media-controls">
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<input
					type="text"
					class="regular-text igihe-media-id-display"
					id="<?php echo esc_attr( $name ); ?>_display"
					value="<?php echo $value > 0 ? esc_attr( '#' . (string) $value ) : ''; ?>"
					readonly
					placeholder="No attachment selected"
				/>
				<button
					type="button"
					class="button igihe-media-select"
					data-target="<?php echo esc_attr( $name ); ?>"
					data-library="<?php echo esc_attr( $library_type ); ?>"
				>
					<?php echo esc_html( $button_label ); ?>
				</button>
				<button type="button" class="button-link-delete igihe-media-clear" data-target="<?php echo esc_attr( $name ); ?>">Clear</button>
			</div>
			<p class="description igihe-media-current" data-target="<?php echo esc_attr( $name ); ?>">
				<?php if ( $file_url ) : ?>
					<a href="<?php echo esc_url( $file_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $file_label !== '' ? $file_label : 'View current attachment' ); ?></a>
				<?php else : ?>
					No attachment selected.
				<?php endif; ?>
			</p>
			<?php if ( $is_attachment && wp_attachment_is_image( $value ) ) : ?>
				<div class="igihe-media-preview" data-target="<?php echo esc_attr( $name ); ?>">
					<?php echo wp_kses_post( wp_get_attachment_image( $value, 'thumbnail', false, array( 'class' => 'igihe-media-thumb' ) ) ); ?>
				</div>
			<?php else : ?>
				<div class="igihe-media-preview" data-target="<?php echo esc_attr( $name ); ?>"></div>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_nonce() {
		wp_nonce_field( 'igihe_content_model_save', 'igihe_content_model_nonce' );
	}

	private static function save_int_meta( $post_id, $key, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'attachment' => false,
				'image'      => false,
			)
		);

		if ( ! isset( $_POST[ $key ] ) ) {
			return;
		}

		$value = absint( wp_unslash( $_POST[ $key ] ) );
		if ( $value > 0 && $args['attachment'] ) {
			$attachment = get_post( $value );
			if ( ! $attachment || $attachment->post_type !== 'attachment' ) {
				$value = 0;
			}
		}

		if ( $value > 0 && $args['image'] && ! wp_attachment_is_image( $value ) ) {
			$value = 0;
		}

		if ( $value > 0 ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	private static function save_text_meta( $post_id, $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return;
		}

		$value = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		if ( $value !== '' ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	private static function save_wysiwyg_meta( $post_id, $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return;
		}

		$value = wp_kses_post( wp_unslash( $_POST[ $key ] ) );
		if ( $value !== '' ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}

	private static function save_url_meta( $post_id, $key ) {
		if ( ! isset( $_POST[ $key ] ) ) {
			return;
		}

		$value = esc_url_raw( wp_unslash( $_POST[ $key ] ) );
		if ( $value !== '' ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
	}
	/**
	 * Validate required advertisement fields and prevent invalid publish.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	private static function enforce_advertisement_requirements( $post_id, $post ) {
		$ads_image = (int) get_post_meta( $post_id, 'ads_image', true );
		$ad_url    = (string) get_post_meta( $post_id, 'igh_ad_url', true );
		$is_valid  = $ads_image > 0 && $ad_url !== '';

		if ( $is_valid ) {
			return;
		}

		set_transient(
			self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(),
			array(
				'type'    => 'error',
				'message' => 'Advertisement requires both Ads Image and Ad Redirect URL. Post status was set to Draft.',
			),
			120
		);

		if ( self::$updating_post_status ) {
			return;
		}

		if ( ! in_array( $post->post_status, array( 'publish', 'future', 'pending' ), true ) ) {
			return;
		}

		self::$updating_post_status = true;
		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'draft',
			)
		);
		self::$updating_post_status = false;
	}

	/**
	 * Determine whether contributor fields should be shown on a post.
	 *
	 * @param \WP_Post|null $post Post object.
	 * @return bool
	 */
	private static function should_show_post_contributor_fields( $post ) {
		if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== 'post' || (int) $post->ID <= 0 ) {
			return false;
		}

		$opinion_term_id = self::get_opinion_category_id();
		if ( $opinion_term_id <= 0 ) {
			return false;
		}

		return has_category( $opinion_term_id, $post );
	}

	/**
	 * Determine whether contributor fields should be saved on a standard post.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return bool
	 */
	private static function should_save_post_contributor_fields( $post_id, $post ) {
		if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== 'post' ) {
			return false;
		}

		$opinion_term_id = self::get_opinion_category_id();
		if ( $opinion_term_id <= 0 ) {
			return false;
		}

		if ( isset( $_POST['post_category'] ) && is_array( $_POST['post_category'] ) ) {
			$submitted = array_map( 'absint', wp_unslash( $_POST['post_category'] ) );
			return in_array( $opinion_term_id, $submitted, true );
		}

		return has_category( $opinion_term_id, $post_id );
	}

	/**
	 * Resolve "opinion" category ID once.
	 *
	 * @return int
	 */
	private static function get_opinion_category_id() {
		$term = get_category_by_slug( 'opinion' );
		return ( $term && ! is_wp_error( $term ) ) ? (int) $term->term_id : 0;
	}
}
