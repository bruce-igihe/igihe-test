<?php
/**
 * IGIHE Videos storage and sync logic
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_Storage {

	const META_VIDEO_ID = 'igh_yt_video_id';
	const META_VIDEO_URL = 'igh_yt_video_url';
	const META_THUMB_URL = 'igh_yt_thumbnail_url';
	const META_LAST_SEEN = 'igh_yt_last_seen';
	const META_MISSING = 'igh_yt_missing_count';

	public static function sync_all_sources() {
		$settings = Igihe_Videos_Settings::get_settings();
		$api_key = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
		if ( empty( $api_key ) ) {
			return array( 'success' => false, 'message' => 'Missing YouTube API key.' );
		}

		$sources = Igihe_Videos_Settings::get_sources();
		if ( empty( $sources ) ) {
			return array( 'success' => true, 'created' => 0, 'skipped' => 0, 'deleted' => 0, 'errors' => 0 );
		}

		$stats = array(
			'success' => true,
			'created' => 0,
			'skipped' => 0,
			'deleted' => 0,
			'errors' => 0,
		);

		foreach ( $sources as $source ) {
			$result = self::sync_source( $source, $api_key, $settings );
			if ( ! empty( $result['error'] ) ) {
				$stats['errors']++;
			}
			$stats['created'] += isset( $result['created'] ) ? (int) $result['created'] : 0;
			$stats['skipped'] += isset( $result['skipped'] ) ? (int) $result['skipped'] : 0;
			$stats['deleted'] += isset( $result['deleted'] ) ? (int) $result['deleted'] : 0;
		}

		if ( $stats['errors'] > 0 ) {
			$stats['success'] = false;
			$stats['message'] = 'Some sources failed to sync. Check term errors.';
		}

		Igihe_Videos_Logger::log_activity( 'YouTube sync completed', $stats );

		return $stats;
	}

	public static function sync_source( $source, $api_key, $settings ) {
		$type = isset( $source['type'] ) ? $source['type'] : '';
		$source_id = isset( $source['id'] ) ? $source['id'] : '';
		$limit = isset( $source['limit'] ) ? (int) $source['limit'] : 10;

		if ( $type === 'manual' ) {
			return array( 'created' => 0, 'skipped' => 0, 'deleted' => 0 );
		}

		$term_id = Igihe_Videos_Settings::get_term_id_for_source( $type, $source_id );
		if ( ! $term_id ) {
			return array( 'error' => true );
		}

		if ( empty( $source_id ) ) {
			self::set_term_error( $term_id, 'Missing source ID.' );
			Igihe_Videos_Logger::log_error( 'Source missing ID', array( 'term_id' => $term_id ) );
			return array( 'error' => true );
		}

		$result = Igihe_Videos_Api::fetch_videos_for_source( $type, $source_id, $limit, $api_key );
		if ( empty( $result['success'] ) ) {
			$message = isset( $result['message'] ) ? $result['message'] : 'YouTube API error.';
			self::set_term_error( $term_id, $message );
			Igihe_Videos_Logger::log_error( 'YouTube API error', array( 'term_id' => $term_id, 'message' => $message ) );
			return array( 'error' => true );
		}

		$fetched_all = isset( $result['fetched_all'] ) ? (bool) $result['fetched_all'] : true;
		$total_results = isset( $result['total_results'] ) ? (int) $result['total_results'] : 0;
		if ( ! $fetched_all && $total_results > 0 ) {
			self::clear_term_error( $term_id );
			Igihe_Videos_Logger::log_activity( 'Deletion skipped due to source limit', array( 'term_id' => $term_id, 'limit' => $limit, 'total' => $total_results ) );
		} else {
			self::clear_term_error( $term_id );
		}
		$videos = isset( $result['videos'] ) ? $result['videos'] : array();
		$post_status = isset( $settings['post_status'] ) ? $settings['post_status'] : 'publish';

		$created = 0;
		$skipped = 0;
		$fetched_ids = array();
		foreach ( $videos as $video ) {
			$video_id = isset( $video['video_id'] ) ? $video['video_id'] : '';
			if ( ! $video_id ) {
				continue;
			}

			$fetched_ids[] = $video_id;
			$post_id = self::get_post_id_by_video_id( $video_id );
			if ( $post_id ) {
				self::mark_seen( $post_id, $video_id );
				self::update_media_meta( $post_id, $video_id );
				wp_set_object_terms( $post_id, array( (int) $term_id ), Igihe_Videos::TAXONOMY, true );
				$skipped++;
				continue;
			}

			self::create_video_post( $video, $term_id, $post_status );
			$created++;
		}

		$deleted = 0;
		if ( $fetched_all ) {
			$deleted = self::handle_missing_posts( $term_id, $fetched_ids );
		}
		update_term_meta( $term_id, Igihe_Videos_Source_Meta::LAST_SYNC_KEY, current_time( 'mysql' ) );

		return array(
			'created' => $created,
			'skipped' => $skipped,
			'deleted' => $deleted,
		);
	}

	public static function sync_single_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== Igihe_Videos::CPT ) {
			return;
		}

		$settings = Igihe_Videos_Settings::get_settings();
		$api_key = isset( $settings['api_key'] ) ? $settings['api_key'] : '';
		if ( empty( $api_key ) ) {
			return;
		}

		$video_id = get_post_meta( $post_id, self::META_VIDEO_ID, true );
		if ( ! $video_id ) {
			$video_id = self::extract_video_id_from_url( get_post_meta( $post_id, self::META_VIDEO_URL, true ) );
			if ( $video_id ) {
				update_post_meta( $post_id, self::META_VIDEO_ID, $video_id );
			}
		}

		if ( ! $video_id ) {
			return;
		}

		$result = Igihe_Videos_Api::fetch_video_by_id( $video_id, $api_key );
		if ( empty( $result['success'] ) ) {
			return;
		}

		self::mark_seen( $post_id, $video_id );
		self::update_media_meta( $post_id, $video_id );

		$video = isset( $result['video'] ) ? $result['video'] : array();
		if ( ! empty( $video['title'] ) ) {
			wp_update_post( array(
				'ID' => $post_id,
				'post_title' => $video['title'],
			) );
		}
	}

	private static function create_video_post( $video, $term_id, $post_status ) {
		$video_id = $video['video_id'];
		$title = isset( $video['title'] ) ? $video['title'] : 'YouTube Video';

		$post_id = wp_insert_post( array(
			'post_type' => Igihe_Videos::CPT,
			'post_status' => $post_status,
			'post_title' => $title,
		) );

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return;
		}

		update_post_meta( $post_id, self::META_VIDEO_ID, $video_id );
		self::update_media_meta( $post_id, $video_id );
		self::mark_seen( $post_id, $video_id );
		wp_set_object_terms( $post_id, array( (int) $term_id ), Igihe_Videos::TAXONOMY, false );
	}

	private static function update_media_meta( $post_id, $video_id ) {
		$video_url = self::build_video_url( $video_id );
		$thumb_url = self::build_thumbnail_url( $video_id );
		update_post_meta( $post_id, self::META_VIDEO_URL, $video_url );
		update_post_meta( $post_id, self::META_THUMB_URL, $thumb_url );
		self::ensure_thumbnail_attachment( $post_id, $video_id, $thumb_url );
	}

	private static function mark_seen( $post_id, $video_id ) {
		update_post_meta( $post_id, self::META_LAST_SEEN, current_time( 'mysql' ) );
		delete_post_meta( $post_id, self::META_MISSING );
	}

	private static function handle_missing_posts( $term_id, $fetched_ids ) {
		$fetched_ids = array_values( array_unique( array_filter( $fetched_ids ) ) );

		$posts = get_posts( array(
			'post_type' => Igihe_Videos::CPT,
			'posts_per_page' => -1,
			'tax_query' => array(
				array(
					'taxonomy' => Igihe_Videos::TAXONOMY,
					'field' => 'term_id',
					'terms' => array( (int) $term_id ),
				),
			),
			'fields' => 'ids',
		) );

		if ( empty( $posts ) ) {
			return 0;
		}

		$deleted = 0;
		foreach ( $posts as $post_id ) {
			$video_id = get_post_meta( $post_id, self::META_VIDEO_ID, true );
			if ( ! $video_id ) {
				continue;
			}

			if ( in_array( $video_id, $fetched_ids, true ) ) {
				continue;
			}

			wp_remove_object_terms( $post_id, array( (int) $term_id ), Igihe_Videos::TAXONOMY );
			if ( self::should_delete_post( $post_id ) ) {
				wp_delete_post( $post_id, true );
				$deleted++;
			}
		}

		return $deleted;
	}

	public static function cleanup_removed_source( $term_id ) {
		$posts = get_posts( array(
			'post_type' => Igihe_Videos::CPT,
			'posts_per_page' => -1,
			'tax_query' => array(
				array(
					'taxonomy' => Igihe_Videos::TAXONOMY,
					'field' => 'term_id',
					'terms' => array( (int) $term_id ),
				),
			),
			'fields' => 'ids',
		) );

		if ( empty( $posts ) ) {
			return 0;
		}

		$deleted = 0;
		foreach ( $posts as $post_id ) {
			wp_remove_object_terms( $post_id, array( (int) $term_id ), Igihe_Videos::TAXONOMY );
			if ( self::should_delete_post( $post_id ) ) {
				wp_delete_post( $post_id, true );
				$deleted++;
			}
		}

		return $deleted;
	}

	private static function should_delete_post( $post_id ) {
		$terms = wp_get_object_terms( $post_id, Igihe_Videos::TAXONOMY, array( 'fields' => 'slugs' ) );
		if ( is_wp_error( $terms ) ) {
			return false;
		}
		if ( empty( $terms ) ) {
			return true;
		}

		$has_manual = in_array( 'manual', $terms, true );
		$non_manual = array_diff( $terms, array( 'manual' ) );
		if ( empty( $non_manual ) ) {
			return ! $has_manual;
		}

		return false;
	}

	private static function get_post_id_by_video_id( $video_id ) {
		global $wpdb;

		$video_id = sanitize_text_field( $video_id );
		if ( $video_id === '' ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = %s AND p.post_status <> 'trash' LIMIT 1",
				self::META_VIDEO_ID,
				$video_id,
				Igihe_Videos::CPT
			)
		);
	}

	public static function extract_video_id_from_url( $url ) {
		$url = (string) $url;
		if ( $url === '' ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! empty( $parts['host'] ) && strpos( $parts['host'], 'youtu.be' ) !== false ) {
			$path = isset( $parts['path'] ) ? trim( $parts['path'], '/' ) : '';
			return $path ? sanitize_text_field( $path ) : '';
		}
		if ( ! empty( $parts['path'] ) ) {
			$path = trim( $parts['path'], '/' );
			if ( strpos( $path, 'shorts/' ) === 0 ) {
				return sanitize_text_field( substr( $path, 7 ) );
			}
			if ( strpos( $path, 'embed/' ) === 0 ) {
				return sanitize_text_field( substr( $path, 6 ) );
			}
		}
		if ( empty( $parts['query'] ) ) {
			return '';
		}

		parse_str( $parts['query'], $query );
		return isset( $query['v'] ) ? sanitize_text_field( $query['v'] ) : '';
	}

	public static function build_video_url( $video_id ) {
		return 'https://www.youtube.com/watch?v=' . rawurlencode( $video_id );
	}

	public static function build_thumbnail_url( $video_id ) {
		return 'https://img.youtube.com/vi/' . rawurlencode( $video_id ) . '/maxresdefault.jpg';
	}

	public static function ensure_thumbnail_attachment( $post_id, $video_id, $thumb_url ) {
		$current_thumb = get_post_thumbnail_id( $post_id );
		if ( $current_thumb ) {
			$attached_video_id = get_post_meta( $current_thumb, 'igh_yt_video_id', true );
			if ( $attached_video_id && $attached_video_id !== $video_id ) {
				return;
			}
			if ( $attached_video_id === $video_id ) {
				if ( get_post_field( 'guid', $current_thumb ) !== $thumb_url ) {
					wp_update_post( array(
						'ID' => $current_thumb,
						'guid' => $thumb_url,
					) );
				}
				update_post_meta( $current_thumb, 'igh_yt_thumb_url', $thumb_url );
				return;
			}
			return;
		}

		$existing = get_posts( array(
			'post_type' => 'attachment',
			'posts_per_page' => 1,
			'fields' => 'ids',
			'meta_key' => 'igh_yt_video_id',
			'meta_value' => $video_id,
		) );

		if ( ! empty( $existing[0] ) ) {
			update_post_meta( (int) $existing[0], 'igh_yt_thumb_url', $thumb_url );
			set_post_thumbnail( $post_id, (int) $existing[0] );
			return;
		}

		$attachment_id = wp_insert_post( array(
			'post_type' => 'attachment',
			'post_title' => 'YouTube Thumbnail ' . $video_id,
			'post_status' => 'inherit',
			'post_mime_type' => 'image/jpeg',
			'guid' => $thumb_url,
			'post_parent' => $post_id,
		) );

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			return;
		}

		update_post_meta( $attachment_id, 'igh_yt_video_id', $video_id );
		update_post_meta( $attachment_id, 'igh_yt_thumb_url', $thumb_url );
		set_post_thumbnail( $post_id, $attachment_id );
	}

	private static function set_term_error( $term_id, $message ) {
		update_term_meta( $term_id, Igihe_Videos_Source_Meta::LAST_ERROR_KEY, $message );
	}

	private static function clear_term_error( $term_id ) {
		delete_term_meta( $term_id, Igihe_Videos_Source_Meta::LAST_ERROR_KEY );
	}
}
