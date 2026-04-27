<?php
/**
 * Post Migration — URL Tools
 *
 * Handles media URL rewriting and URL find & replace operations.
 * Extracted from includes/class-core-settings.php.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

use Igihe_Core_V3\Includes\Igihe_Core_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Post_Migration_Url_Tools {

	public static function register_actions() {
		add_action( 'admin_post_igihe_rewrite_media_urls', array( __CLASS__, 'handle_rewrite_media_urls' ) );
		add_action( 'admin_post_igihe_url_find_replace', array( __CLASS__, 'handle_url_find_replace' ) );
	}

	public static function handle_rewrite_media_urls() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_rewrite_media_urls' );

		@set_time_limit( 0 );
		ignore_user_abort( true );

		global $wpdb;

		$settings = Igihe_Core_Settings::get_media_settings();
		$base_url = rtrim( $settings['media_base_url'], '/' );
		$base_dir = trim( $settings['image_base_directory'], '/' );

		if ( empty( $base_url ) ) {
			wp_die( esc_html__( 'Media Base URL must be configured before rewriting.', 'igihe-core' ) );
		}

		$prefix = '' !== $base_dir ? $base_url . '/' . $base_dir . '/' : $base_url . '/';
		$marker = 'spip-hotlink/';

		$updated = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} pm_url
			 INNER JOIN {$wpdb->postmeta} pm_file
			   ON pm_file.post_id = pm_url.post_id
			   AND pm_file.meta_key = '_wp_attached_file'
			   AND pm_file.meta_value LIKE %s
			 SET pm_url.meta_value = CONCAT(%s, TRIM(LEADING '/' FROM SUBSTRING(pm_file.meta_value, %d)))
			 WHERE pm_url.meta_key = 'spip_hotlink_url'",
			$wpdb->esc_like( $marker ) . '%',
			$prefix,
			strlen( $marker ) + 1
		) );

		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm_url
			   ON pm_url.post_id = p.ID
			   AND pm_url.meta_key = 'spip_hotlink_url'
			 INNER JOIN {$wpdb->postmeta} pm_file
			   ON pm_file.post_id = p.ID
			   AND pm_file.meta_key = '_wp_attached_file'
			   AND pm_file.meta_value LIKE %s
			 SET p.guid = pm_url.meta_value
			 WHERE p.post_type = 'attachment'",
			$wpdb->esc_like( $marker ) . '%'
		) );

		wp_cache_flush();

		$redirect = add_query_arg(
			'igihe_media_urls_rewritten',
			$updated,
			admin_url( 'admin.php?page=' . Post_Migration::MENU_SLUG )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function handle_url_find_replace() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'igihe-core' ) );
		}
		check_admin_referer( 'igihe_url_find_replace' );

		$confirm = ! empty( $_POST['confirm_replace'] );
		if ( ! $confirm ) {
			wp_die( esc_html__( 'Please confirm the replacement before proceeding.', 'igihe-core' ) );
		}

		$find    = isset( $_POST['find_url'] ) ? sanitize_text_field( wp_unslash( $_POST['find_url'] ) ) : '';
		$replace = isset( $_POST['replace_url'] ) ? sanitize_text_field( wp_unslash( $_POST['replace_url'] ) ) : '';

		if ( $find === '' ) {
			wp_die( esc_html__( 'Find URL cannot be empty.', 'igihe-core' ) );
		}

		if ( $find === $replace ) {
			wp_die( esc_html__( 'Find and Replace URLs must be different.', 'igihe-core' ) );
		}

		@set_time_limit( 0 );
		ignore_user_abort( true );

		global $wpdb;

		$like = '%' . $wpdb->esc_like( $find ) . '%';

		$content_count = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s",
			$find, $replace, $like
		) );

		$excerpt_count = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} SET post_excerpt = REPLACE(post_excerpt, %s, %s) WHERE post_excerpt LIKE %s",
			$find, $replace, $like
		) );

		$meta_count = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->postmeta} SET meta_value = REPLACE(meta_value, %s, %s) WHERE meta_value LIKE %s",
			$find, $replace, $like
		) );

		$guid_count = (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} SET guid = REPLACE(guid, %s, %s) WHERE guid LIKE %s",
			$find, $replace, $like
		) );

		wp_cache_flush();

		$redirect = add_query_arg(
			array(
				'igihe_url_replaced' => 1,
				'content'            => $content_count,
				'excerpt'            => $excerpt_count,
				'meta'               => $meta_count,
				'guid'               => $guid_count,
			),
			admin_url( 'admin.php?page=' . Post_Migration::MENU_SLUG )
		);
		wp_safe_redirect( $redirect );
		exit;
	}
}
