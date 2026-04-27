<?php
/**
 * Media Management module.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-media-management-r2.php';
require_once __DIR__ . '/class-media-management-migration.php';
require_once __DIR__ . '/class-media-management-settings.php';

class Media_Management {

	public static function init() {
		Media_Management_Settings::init();
		Media_Management_Migration::init();

		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'filter_attachment_url' ), 25, 2 );
		add_filter( 'image_downsize', array( __CLASS__, 'filter_image_downsize' ), 20, 3 );
		add_filter( 'wp_calculate_image_srcset', array( __CLASS__, 'filter_image_srcset' ), 20, 5 );
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'maybe_offload_upload' ), 20, 2 );
	}

	public static function maybe_offload_upload( $data, $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return $data;
		}

		$settings = Media_Management_Settings::get_settings();
		if ( empty( $settings['enable_offload_uploads'] ) ) {
			return $data;
		}

		if ( ! self::is_r2_configured( $settings ) ) {
			return $data;
		}

		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return $data;
		}

		$offloaded = get_post_meta( $attachment_id, Media_Management_R2::META_OFFLOADED, true );
		if ( '1' === (string) $offloaded ) {
			return $data;
		}

		$lock_key = 'igihe_media_offload_lock_' . $attachment_id;
		if ( get_transient( $lock_key ) ) {
			return $data;
		}

		set_transient( $lock_key, 1, 45 );
		Media_Management_R2::offload_attachment( $attachment_id, $settings );
		delete_transient( $lock_key );

		return $data;
	}

	public static function filter_attachment_url( $url, $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! self::should_serve_r2( $post_id ) ) {
			return $url;
		}

		$settings = Media_Management_Settings::get_settings();

		$remote_url = get_post_meta( $post_id, Media_Management_R2::META_REMOTE_URL, true );
		if ( ! empty( $remote_url ) ) {
			return (string) $remote_url;
		}

		$remote_key = get_post_meta( $post_id, Media_Management_R2::META_REMOTE_KEY, true );
		if ( empty( $remote_key ) ) {
			return $url;
		}

		$public_url = Media_Management_R2::build_public_url( $settings, (string) $remote_key );
		if ( '' === $public_url ) {
			return $url;
		}

		return $public_url;
	}

	public static function filter_image_downsize( $downsize, $id, $size ) {
		$id = (int) $id;
		if ( $id <= 0 || ! self::should_serve_r2( $id ) ) {
			return $downsize;
		}

		$settings = Media_Management_Settings::get_settings();
		$meta     = wp_get_attachment_metadata( $id );
		if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
			return $downsize;
		}

		$relative = (string) $meta['file'];
		$width    = ! empty( $meta['width'] ) ? (int) $meta['width'] : 0;
		$height   = ! empty( $meta['height'] ) ? (int) $meta['height'] : 0;
		$is_intermediate = false;

		if ( is_array( $size ) || ( is_string( $size ) && 'full' !== $size ) ) {
			$intermediate = image_get_intermediate_size( $id, $size );
			if ( is_array( $intermediate ) && ! empty( $intermediate['file'] ) ) {
				$dir = dirname( $meta['file'] );
				$dir = '.' === $dir ? '' : trim( $dir, '/' );
				$relative = ( '' !== $dir ? $dir . '/' : '' ) . ltrim( (string) $intermediate['file'], '/' );
				$width = isset( $intermediate['width'] ) ? (int) $intermediate['width'] : $width;
				$height = isset( $intermediate['height'] ) ? (int) $intermediate['height'] : $height;
				$is_intermediate = true;
			}
		}

		$object_key = Media_Management_R2::build_object_key( $settings, $relative );
		$url        = Media_Management_R2::build_public_url( $settings, $object_key );
		if ( '' === $url ) {
			return $downsize;
		}

		return array( $url, $width, $height, $is_intermediate );
	}

	public static function filter_image_srcset( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 || ! self::should_serve_r2( $attachment_id ) ) {
			return $sources;
		}

		if ( empty( $sources ) || ! is_array( $sources ) ) {
			return $sources;
		}

		$settings = Media_Management_Settings::get_settings();
		$uploads  = wp_get_upload_dir();
		$base_url = isset( $uploads['baseurl'] ) ? rtrim( (string) $uploads['baseurl'], '/' ) : '';
		if ( '' === $base_url ) {
			return $sources;
		}

		foreach ( $sources as $width => $source ) {
			if ( empty( $source['url'] ) ) {
				continue;
			}

			$current_url = (string) $source['url'];
			if ( strpos( $current_url, $base_url . '/' ) !== 0 ) {
				continue;
			}

			$relative = ltrim( substr( $current_url, strlen( $base_url ) ), '/' );
			$key      = Media_Management_R2::build_object_key( $settings, $relative );
			$url      = Media_Management_R2::build_public_url( $settings, $key );
			if ( '' !== $url ) {
				$sources[ $width ]['url'] = $url;
			}
		}

		return $sources;
	}

	private static function should_serve_r2( $attachment_id ) {
		$settings = Media_Management_Settings::get_settings();
		if ( empty( $settings['serve_mode'] ) || 'r2' !== $settings['serve_mode'] ) {
			return false;
		}

		if ( ! Media_Management_R2::can_serve_public_urls( $settings ) ) {
			return false;
		}

		return self::is_offloaded( (int) $attachment_id );
	}

	private static function is_offloaded( $attachment_id ) {
		return '1' === (string) get_post_meta( (int) $attachment_id, Media_Management_R2::META_OFFLOADED, true );
	}

	private static function is_r2_configured( $settings ) {
		return Media_Management_R2::has_required_config( $settings );
	}
}
