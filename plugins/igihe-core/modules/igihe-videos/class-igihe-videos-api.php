<?php
/**
 * IGIHE Videos YouTube API client
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_Api {

	const API_BASE = 'https://www.googleapis.com/youtube/v3';

	public static function fetch_videos_for_source( $source_type, $source_id, $limit, $api_key ) {
		$source_type = sanitize_key( $source_type );
		$source_id = sanitize_text_field( $source_id );
		$limit = max( 1, (int) $limit );

		if ( empty( $api_key ) ) {
			return array( 'success' => false, 'message' => 'Missing YouTube API key.' );
		}

		if ( $source_type === 'manual' ) {
			return array( 'success' => true, 'videos' => array() );
		}

		if ( $source_type === 'channel' ) {
			$playlist_id = self::get_uploads_playlist_id( $source_id, $api_key );
			if ( ! $playlist_id ) {
				return array( 'success' => false, 'message' => 'Failed to resolve channel uploads playlist.' );
			}
			return self::fetch_playlist_items( $playlist_id, $limit, $api_key );
		}

		if ( $source_type === 'playlist' ) {
			return self::fetch_playlist_items( $source_id, $limit, $api_key );
		}

		return array( 'success' => false, 'message' => 'Unknown source type.' );
	}

	public static function fetch_video_by_id( $video_id, $api_key ) {
		$video_id = sanitize_text_field( $video_id );

		$url = add_query_arg( array(
			'part' => 'snippet',
			'id' => $video_id,
			'key' => $api_key,
		), self::API_BASE . '/videos' );

		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) ) {
			return array( 'success' => false, 'message' => $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code !== 200 || empty( $data['items'][0] ) ) {
			return array( 'success' => false, 'message' => 'YouTube API error.' );
		}

		$item = $data['items'][0];
		$snippet = isset( $item['snippet'] ) ? $item['snippet'] : array();

		return array(
			'success' => true,
			'video' => array(
				'video_id' => $video_id,
				'title' => isset( $snippet['title'] ) ? $snippet['title'] : '',
				'published_at' => isset( $snippet['publishedAt'] ) ? $snippet['publishedAt'] : '',
			),
		);
	}

	private static function get_uploads_playlist_id( $channel_id, $api_key ) {
		$url = add_query_arg( array(
			'part' => 'contentDetails',
			'id' => $channel_id,
			'key' => $api_key,
		), self::API_BASE . '/channels' );

		$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( $code !== 200 || empty( $data['items'][0]['contentDetails']['relatedPlaylists']['uploads'] ) ) {
			return null;
		}

		return $data['items'][0]['contentDetails']['relatedPlaylists']['uploads'];
	}

	private static function fetch_playlist_items( $playlist_id, $limit, $api_key ) {
		$videos = array();
		$page_token = '';
		$remaining = $limit;
		$total_results = 0;

		while ( $remaining > 0 ) {
			$max_results = min( 50, $remaining );
			$args = array(
				'part' => 'snippet',
				'playlistId' => $playlist_id,
				'key' => $api_key,
				'maxResults' => $max_results,
			);
			if ( $page_token ) {
				$args['pageToken'] = $page_token;
			}

			$url = add_query_arg( $args, self::API_BASE . '/playlistItems' );
			$response = wp_remote_get( $url, array( 'timeout' => 20 ) );
			if ( is_wp_error( $response ) ) {
				return array( 'success' => false, 'message' => $response->get_error_message() );
			}

			$code = wp_remote_retrieve_response_code( $response );
			$body = wp_remote_retrieve_body( $response );
			$data = json_decode( $body, true );

			if ( $code !== 200 || ! empty( $data['error'] ) ) {
				return array( 'success' => false, 'message' => 'YouTube API error.' );
			}

			if ( isset( $data['pageInfo']['totalResults'] ) ) {
				$total_results = (int) $data['pageInfo']['totalResults'];
			}

			if ( empty( $data['items'] ) ) {
				break;
			}

			foreach ( $data['items'] as $item ) {
				$snippet = isset( $item['snippet'] ) ? $item['snippet'] : array();
				$resource = isset( $snippet['resourceId'] ) ? $snippet['resourceId'] : array();
				if ( empty( $resource['videoId'] ) ) {
					continue;
				}

				$videos[] = array(
					'video_id' => $resource['videoId'],
					'title' => isset( $snippet['title'] ) ? $snippet['title'] : '',
					'published_at' => isset( $snippet['publishedAt'] ) ? $snippet['publishedAt'] : '',
				);
			}

			$remaining = $limit - count( $videos );
			$page_token = isset( $data['nextPageToken'] ) ? $data['nextPageToken'] : '';
			if ( empty( $page_token ) ) {
				break;
			}
		}

		return array(
			'success' => true,
			'videos' => $videos,
			'total_results' => $total_results,
			'fetched_all' => $total_results > 0 ? ( count( $videos ) >= $total_results ) : true,
		);
	}
}
