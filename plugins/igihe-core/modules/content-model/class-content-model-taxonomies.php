<?php
/**
 * Content Model: Taxonomies, Byline Term Meta and REST Fields
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Content_Model_Taxonomies {

	public static function register_taxonomies() {
		if ( ! taxonomy_exists( self::TAXONOMY_BYLINE ) ) {
			register_taxonomy(
				self::TAXONOMY_BYLINE,
				array( 'post', 'opinion' ),
				array(
					'labels' => array(
						'name'                       => 'Bylines',
						'singular_name'              => 'Byline',
						'menu_name'                  => 'Bylines',
						'all_items'                  => 'All Bylines',
						'edit_item'                  => 'Edit Byline',
						'view_item'                  => 'View Byline',
						'update_item'                => 'Update Byline',
						'add_new_item'               => 'Add New Byline',
						'new_item_name'              => 'New Byline Name',
						'search_items'               => 'Search Bylines',
						'popular_items'              => 'Popular Bylines',
						'separate_items_with_commas' => 'Separate bylines with commas',
						'add_or_remove_items'        => 'Add or remove bylines',
						'choose_from_most_used'      => 'Choose from the most used bylines',
						'not_found'                  => 'No bylines found',
						'no_terms'                   => 'No bylines',
						'items_list_navigation'      => 'Bylines list navigation',
						'items_list'                 => 'Bylines list',
						'back_to_items'              => '← Go to bylines',
					),
					'public'            => true,
					'hierarchical'      => false,
					'show_in_menu'      => true,
					'show_in_rest'      => true,
					'show_admin_column' => true,
					'sort'              => true,
					'rewrite'           => array( 'slug' => 'byline' ),
				)
			);
		}

		if ( ! taxonomy_exists( 'hashtag' ) ) {
			register_taxonomy(
				'hashtag',
				array( 'post', 'opinion', 'advertisement' ),
				array(
					'labels' => array(
						'name'                       => 'HashTags',
						'singular_name'              => 'Hashtag',
						'menu_name'                  => 'HashTags',
						'all_items'                  => 'All HashTags',
						'edit_item'                  => 'Edit Hashtag',
						'view_item'                  => 'View Hashtag',
						'update_item'                => 'Update Hashtag',
						'add_new_item'               => 'Add New Hashtag',
						'new_item_name'              => 'New Hashtag Name',
						'search_items'               => 'Search HashTags',
						'popular_items'              => 'Popular HashTags',
						'separate_items_with_commas' => 'Separate hashtags with commas',
						'add_or_remove_items'        => 'Add or remove hashtags',
						'choose_from_most_used'      => 'Choose from the most used hashtags',
						'not_found'                  => 'No hashtags found',
						'no_terms'                   => 'No hashtags',
						'items_list_navigation'      => 'HashTags list navigation',
						'items_list'                 => 'HashTags list',
						'back_to_items'              => '← Go to hashtags',
					),
					'public'            => true,
					'hierarchical'      => false,
					'show_in_menu'      => true,
					'show_in_rest'      => true,
					'show_admin_column' => true,
					'sort'              => true,
				)
			);
		}
	}

	/**
	 * Ensure byline taxonomy is available across all author-supported post types.
	 *
	 * @return void
	 */
	public static function attach_byline_to_all_supported_post_types() {
		if ( ! taxonomy_exists( self::TAXONOMY_BYLINE ) ) {
			return;
		}

		foreach ( self::get_byline_supported_post_types() as $post_type ) {
			register_taxonomy_for_object_type( self::TAXONOMY_BYLINE, $post_type );
		}
	}
	public static function register_rest_fields() {
		register_rest_field(
			'advertisement',
			'ads_image',
			array(
				'get_callback' => function( $post_arr ) {
					$attachment_id = isset( $post_arr['id'] ) ? (int) get_post_meta( (int) $post_arr['id'], 'ads_image', true ) : 0;
					return self::format_attachment_for_rest( $attachment_id );
				},
				'update_callback' => null,
				'schema' => array(
					'type' => array( 'object', 'null' ),
					'context' => array( 'view', 'edit' ),
				),
			)
		);

		// Byline taxonomy: embed term meta in REST responses.
		foreach ( self::get_byline_rest_post_types() as $byline_type ) {
		$byline_callback = function( $post_arr ) {
			$post_id = isset( $post_arr['id'] ) ? (int) $post_arr['id'] : 0;
			$terms = wp_get_object_terms( $post_id, self::TAXONOMY_BYLINE );
			if ( is_wp_error( $terms ) ) {
				return array();
			}
			$bylines = array();
			foreach ( $terms as $term ) {
				$image_id = (int) get_term_meta( $term->term_id, self::TERM_META_BYLINE_IMAGE, true );
				$user_id  = (int) get_term_meta( $term->term_id, self::TERM_META_BYLINE_USER, true );

				$bylines[] = array(
					'id'          => $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'description' => $term->description,
					'image'       => $image_id > 0 ? self::format_attachment_for_rest( $image_id ) : self::get_default_byline_image_for_rest(),
					'user_id'     => $user_id > 0 ? $user_id : null,
				);
			}

			if ( ! empty( $bylines ) ) {
				return $bylines;
			}

			return self::get_author_fallback_bylines( $post_id );
		};

		register_rest_field(
			$byline_type,
			'bylines',
			array(
				'get_callback' => $byline_callback,
				'update_callback' => null,
				'schema' => array(
					'type' => 'array',
					'context' => array( 'view', 'edit' ),
					'items' => array(
						'type' => 'object',
						'properties' => array(
							'id'   => array( 'type' => 'integer' ),
							'name' => array( 'type' => 'string' ),
							'slug' => array( 'type' => 'string' ),
							'description' => array( 'type' => 'string' ),
							'image' => array( 'type' => array( 'object', 'null' ) ),
							'user_id' => array( 'type' => array( 'integer', 'null' ) ),
						),
					),
				),
			)
		);

		// Backward-compatible alias; clients should migrate to `bylines`.
		register_rest_field(
			$byline_type,
			'contributors',
			array(
				'get_callback'    => $byline_callback,
				'update_callback' => null,
				'schema'          => array(
					'type'    => 'array',
					'context' => array( 'view', 'edit' ),
				),
			)
		);
		} // end foreach byline_type.

		register_rest_field(
			'announcement',
			'file',
			array(
				'get_callback' => function( $post_arr ) {
					$attachment_id = isset( $post_arr['id'] ) ? (int) get_post_meta( (int) $post_arr['id'], 'file', true ) : 0;
					return self::format_attachment_for_rest( $attachment_id );
				},
				'update_callback' => null,
				'schema' => array(
					'type' => array( 'object', 'null' ),
					'context' => array( 'view', 'edit' ),
				),
			)
		);

		// Featured image field on all public post types — bypasses _embed permission issues.
		$public_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $public_types as $post_type ) {
			register_rest_field(
				$post_type,
				'featured_image',
				array(
					'get_callback'    => array( __CLASS__, 'get_featured_image_for_rest' ),
					'update_callback' => null,
					'schema'          => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'Featured image data with sizes.',
						'context'     => array( 'view', 'edit' ),
					),
				)
			);
		}
	}

	/**
	 * REST callback: return featured image data for a post.
	 *
	 * @param array $post_arr REST post array.
	 * @return array|null
	 */
	public static function get_featured_image_for_rest( $post_arr ) {
		$post_id       = isset( $post_arr['id'] ) ? (int) $post_arr['id'] : 0;
		$attachment_id = (int) get_post_thumbnail_id( $post_id );

		if ( $attachment_id <= 0 ) {
			return null;
		}

		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return null;
		}

		$url      = wp_get_attachment_url( $attachment_id );
		$alt      = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$caption  = $post->post_excerpt;

		$sizes = array();
		$registered_sizes = array( 'thumbnail', 'medium', 'medium_large', 'large' );
		foreach ( $registered_sizes as $size ) {
			$src = wp_get_attachment_image_src( $attachment_id, $size );
			if ( $src ) {
				$sizes[ $size ] = array(
					'url'    => $src[0],
					'width'  => $src[1],
					'height' => $src[2],
				);
			}
		}

		// Full size.
		$sizes['full'] = array(
			'url'    => $url,
			'width'  => isset( $metadata['width'] ) ? (int) $metadata['width'] : 0,
			'height' => isset( $metadata['height'] ) ? (int) $metadata['height'] : 0,
		);

		return array(
			'id'        => $attachment_id,
			'url'       => $url,
			'alt'       => $alt ? (string) $alt : '',
			'caption'   => $caption ? (string) $caption : '',
			'mime_type' => get_post_mime_type( $attachment_id ),
			'width'     => isset( $metadata['width'] ) ? (int) $metadata['width'] : 0,
			'height'    => isset( $metadata['height'] ) ? (int) $metadata['height'] : 0,
			'sizes'     => $sizes,
		);
	}
	public static function register_byline_term_meta() {
		register_term_meta( self::TAXONOMY_BYLINE, self::TERM_META_BYLINE_IMAGE, array(
			'type'              => 'integer',
			'single'            => true,
			'sanitize_callback' => 'absint',
			'show_in_rest'      => true,
		) );

		register_term_meta( self::TAXONOMY_BYLINE, self::TERM_META_BYLINE_USER, array(
			'type'              => 'integer',
			'single'            => true,
			'sanitize_callback' => 'absint',
			'show_in_rest'      => true,
		) );
	}
	private static function get_byline_supported_post_types() {
		$post_types = get_post_types( array( 'show_ui' => true ), 'names' );
		$supported = array();

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}

			if ( post_type_supports( $post_type, 'author' ) ) {
				$supported[] = $post_type;
			}
		}

		return array_values( array_unique( $supported ) );
	}

	private static function get_byline_rest_post_types() {
		$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );
		$supported = self::get_byline_supported_post_types();
		return array_values( array_intersect( $post_types, $supported ) );
	}

	private static function get_default_byline_image_for_rest() {
		$url = self::get_default_avatar_url();
		return array(
			'id'        => 0,
			'url'       => $url,
			'alt'       => 'Default avatar',
			'title'     => 'Default avatar',
			'caption'   => '',
			'mime_type' => 'image/jpeg',
			'sizes'     => array(),
		);
	}

	private static function get_default_avatar_url() {
		$url = get_avatar_url(
			0,
			array(
				'size'    => 96,
				'default' => get_option( 'avatar_default', 'mm' ),
				'force_default' => true,
			)
		);

		if ( ! is_string( $url ) || '' === $url ) {
			return 'https://secure.gravatar.com/avatar/74316957b88e3a4fc37f329e0a3d4ab8db716e5a1a94a60074109cf66aaf5f6e?s=96&d=mm';
		}

		return $url;
	}
	private static function format_attachment_for_rest( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return null;
		}

		$post = get_post( $attachment_id );
		if ( ! $post || $post->post_type !== 'attachment' ) {
			return null;
		}

		return array(
			'id'        => $attachment_id,
			'url'       => wp_get_attachment_url( $attachment_id ),
			'title'     => get_the_title( $attachment_id ),
			'mime_type' => get_post_mime_type( $attachment_id ),
		);
	}
}
