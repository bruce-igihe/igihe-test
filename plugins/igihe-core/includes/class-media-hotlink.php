<?php
/**
 * Media hotlink rewrite for SPIP migrations.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Core_Media_Hotlink {

	public static function init() {
		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'filter_attachment_url' ), 20, 2 );
	}

	/**
	 * Return hotlink URL for SPIP migrated attachments.
	 *
	 * @param string $url Current URL.
	 * @param int    $post_id Attachment ID.
	 * @return string
	 */
	public static function filter_attachment_url( $url, $post_id ) {
		$file = get_post_meta( $post_id, '_wp_attached_file', true );
		$marker = 'spip-hotlink/';

		if ( $file && strpos( $file, $marker ) === 0 ) {
			$settings = Igihe_Core_Settings::get_media_settings();
			$base_url = isset( $settings['media_base_url'] ) ? rtrim( $settings['media_base_url'], '/' ) : '';

			if ( ! empty( $base_url ) ) {
				$base_dir = isset( $settings['image_base_directory'] ) ? trim( $settings['image_base_directory'], '/' ) : '';
				$relative = ltrim( substr( $file, strlen( $marker ) ), '/' );

				if ( '' !== $base_dir ) {
					return $base_url . '/' . $base_dir . '/' . $relative;
				}

				return $base_url . '/' . $relative;
			}
		}

		$hotlink_url = get_post_meta( $post_id, 'spip_hotlink_url', true );
		if ( ! empty( $hotlink_url ) ) {
			return $hotlink_url;
		}

		return $url;
	}
}
