<?php
/**
 * Media Management - Cloudflare R2 client and offload helpers.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Media_Management_R2 {

	const PUBLIC_TEST_DIRECTORY = '_igihe-r2-tests';
	const PUBLIC_TEST_FILENAME  = 'igihe-r2-public-test.txt';
	const META_OFFLOADED     = '_igihe_media_offloaded';
	const META_RELATIVE_PATH = '_igihe_media_relative_path';
	const META_REMOTE_KEY    = '_igihe_media_remote_key';
	const META_REMOTE_URL    = '_igihe_media_remote_url';
	const META_UPLOADED_KEYS = '_igihe_media_uploaded_keys';
	const META_OFFLOADED_AT  = '_igihe_media_offloaded_at';
	const META_LOCAL_DELETED = '_igihe_media_local_deleted';

	private static function get_env_map() {
		return array(
			'r2_account_id' => 'IGIHE_MEDIA_R2_ACCOUNT_ID',
			'r2_endpoint'   => 'IGIHE_MEDIA_R2_ENDPOINT',
			'r2_bucket'     => 'IGIHE_MEDIA_R2_BUCKET',
			'r2_region'     => 'IGIHE_MEDIA_R2_REGION',
			'r2_access_key' => 'IGIHE_MEDIA_R2_ACCESS_KEY_ID',
			'r2_secret_key' => 'IGIHE_MEDIA_R2_SECRET_ACCESS_KEY',
			'cdn_base_url'  => 'IGIHE_MEDIA_CDN_BASE_URL',
			'object_prefix' => 'IGIHE_MEDIA_OBJECT_PREFIX',
		);
	}

	public static function has_env_override( $key ) {
		$env_map = self::get_env_map();
		if ( empty( $env_map[ $key ] ) ) {
			return false;
		}

		$env_value = getenv( $env_map[ $key ] );
		return false !== $env_value && '' !== trim( (string) $env_value );
	}

	public static function has_env_credentials() {
		return self::has_env_override( 'r2_access_key' ) && self::has_env_override( 'r2_secret_key' );
	}

	public static function get_credential_source( $settings ) {
		if ( self::has_env_credentials() ) {
			return 'env';
		}

		$settings = is_array( $settings ) ? $settings : array();
		if ( ! empty( $settings['r2_access_key'] ) && ! empty( $settings['r2_secret_key'] ) ) {
			return 'option';
		}

		return 'missing';
	}

	public static function get_effective_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$env_map   = self::get_env_map();

		foreach ( $env_map as $key => $env_key ) {
			$env_value = getenv( $env_key );
			if ( false !== $env_value && '' !== trim( (string) $env_value ) ) {
				$settings[ $key ] = trim( (string) $env_value );
			}
		}

		$settings['r2_region'] = ! empty( $settings['r2_region'] ) ? (string) $settings['r2_region'] : 'auto';
		$settings['object_prefix'] = isset( $settings['object_prefix'] ) ? trim( (string) $settings['object_prefix'], '/' ) : '';

		if ( empty( $settings['r2_endpoint'] ) && ! empty( $settings['r2_account_id'] ) ) {
			$settings['r2_endpoint'] = 'https://' . $settings['r2_account_id'] . '.r2.cloudflarestorage.com';
		}

		if ( ! empty( $settings['r2_endpoint'] ) ) {
			$settings['r2_endpoint'] = rtrim( (string) $settings['r2_endpoint'], '/' );
		}

		if ( ! empty( $settings['cdn_base_url'] ) ) {
			$settings['cdn_base_url'] = rtrim( (string) $settings['cdn_base_url'], '/' );
		}

		return $settings;
	}

	public static function has_required_config( $settings ) {
		$settings = self::get_effective_settings( $settings );
		$required = array( 'r2_endpoint', 'r2_bucket', 'r2_access_key', 'r2_secret_key', 'r2_region' );

		foreach ( $required as $key ) {
			if ( empty( $settings[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	public static function can_serve_public_urls( $settings ) {
		$settings = self::get_effective_settings( $settings );

		if ( empty( $settings['cdn_base_url'] ) ) {
			return false;
		}

		return ! self::public_base_uses_api_endpoint( $settings );
	}

	public static function public_base_uses_api_endpoint( $settings ) {
		$settings = self::get_effective_settings( $settings );

		if ( empty( $settings['cdn_base_url'] ) || empty( $settings['r2_endpoint'] ) ) {
			return false;
		}

		$public_host   = wp_parse_url( $settings['cdn_base_url'], PHP_URL_HOST );
		$endpoint_host = wp_parse_url( $settings['r2_endpoint'], PHP_URL_HOST );

		if ( ! is_string( $public_host ) || ! is_string( $endpoint_host ) || '' === $public_host || '' === $endpoint_host ) {
			return false;
		}

		return strtolower( $public_host ) === strtolower( $endpoint_host );
	}

	public static function public_base_overlaps_object_prefix( $settings ) {
		$settings = self::get_effective_settings( $settings );

		if ( empty( $settings['cdn_base_url'] ) || empty( $settings['object_prefix'] ) ) {
			return false;
		}

		$public_path = wp_parse_url( $settings['cdn_base_url'], PHP_URL_PATH );
		$public_path = is_string( $public_path ) ? trim( $public_path, '/' ) : '';
		$prefix      = trim( (string) $settings['object_prefix'], '/' );

		if ( '' === $public_path || '' === $prefix ) {
			return false;
		}

		$public_segments = array_values( array_filter( explode( '/', $public_path ), 'strlen' ) );
		$prefix_segments = array_values( array_filter( explode( '/', $prefix ), 'strlen' ) );

		if ( empty( $public_segments ) || empty( $prefix_segments ) ) {
			return false;
		}

		$public_last  = strtolower( (string) $public_segments[ count( $public_segments ) - 1 ] );
		$prefix_first = strtolower( (string) $prefix_segments[0] );

		return $public_last === $prefix_first;
	}

	public static function build_object_key( $settings, $relative_path ) {
		$settings      = self::get_effective_settings( $settings );
		$relative_path = ltrim( str_replace( '\\', '/', (string) $relative_path ), '/' );

		if ( '' === $settings['object_prefix'] ) {
			return $relative_path;
		}

		return $settings['object_prefix'] . '/' . $relative_path;
	}

	public static function build_public_url( $settings, $object_key ) {
		$settings   = self::get_effective_settings( $settings );
		$object_key = ltrim( (string) $object_key, '/' );

		if ( self::can_serve_public_urls( $settings ) ) {
			return $settings['cdn_base_url'] . '/' . $object_key;
		}

		return '';
	}

	public static function get_configured_prefix( $settings ) {
		$settings = self::get_effective_settings( $settings );

		return ! empty( $settings['object_prefix'] ) ? trim( (string) $settings['object_prefix'], '/' ) . '/' : '';
	}

	public static function get_public_test_key( $settings ) {
		return self::get_configured_prefix( $settings ) . self::PUBLIC_TEST_DIRECTORY . '/' . self::get_site_test_slug() . '.txt';
	}

	public static function get_public_test_url( $settings ) {
		return self::build_public_url( $settings, self::get_public_test_key( $settings ) );
	}

	public static function list_objects( $settings, $limit = 50 ) {
		$settings = self::get_effective_settings( $settings );
		$limit    = min( 100, max( 1, (int) $limit ) );

		if ( ! self::has_required_config( $settings ) ) {
			return array(
				'success' => false,
				'message' => 'R2 configuration is incomplete.',
				'objects' => array(),
			);
		}

		$response = self::request_bucket(
			'GET',
			$settings,
			array(
				'list-type' => '2',
				'max-keys'  => (string) $limit,
				'prefix'    => self::get_configured_prefix( $settings ),
			)
		);

		if ( empty( $response['success'] ) ) {
			return array(
				'success' => false,
				'message' => 'List objects failed: ' . $response['message'],
				'objects' => array(),
			);
		}

		return array(
			'success' => true,
			'message' => 'OK',
			'objects' => self::parse_list_objects_response( (string) $response['body'], $settings ),
		);
	}

	public static function delete_object( $settings, $object_key ) {
		$settings    = self::get_effective_settings( $settings );
		$object_key  = ltrim( str_replace( '\\', '/', (string) $object_key ), '/' );
		$prefix      = self::get_configured_prefix( $settings );

		if ( '' === $object_key ) {
			return array( 'success' => false, 'message' => 'Missing object key.' );
		}

		if ( '/' === substr( $object_key, -1 ) ) {
			return array( 'success' => false, 'message' => 'Refusing to delete a directory marker.' );
		}

		if ( '' !== $prefix && 0 !== strpos( $object_key, $prefix ) ) {
			return array( 'success' => false, 'message' => 'Refusing to delete an object outside the configured prefix.' );
		}

		$result = self::request( 'DELETE', $settings, $object_key );
		if ( empty( $result['success'] ) ) {
			return array( 'success' => false, 'message' => 'Delete failed: ' . $result['message'] );
		}

		return array( 'success' => true, 'message' => 'Deleted ' . $object_key . '.' );
	}

	public static function test_connection( $settings ) {
		$settings = self::get_effective_settings( $settings );

		if ( ! self::has_required_config( $settings ) ) {
			return array(
				'success' => false,
				'message' => 'R2 configuration is incomplete. Fill endpoint/bucket/keys/region.',
			);
		}

		$prefix = ! empty( $settings['object_prefix'] ) ? trim( $settings['object_prefix'], '/' ) . '/' : '';
		$key    = $prefix . 'igihe-connection-test-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ) . '.txt';
		$body   = 'IGIHE R2 connection test ' . gmdate( 'c' );

		$put = self::request( 'PUT', $settings, $key, $body, 'text/plain' );
		if ( ! $put['success'] ) {
			return array(
				'success' => false,
				'message' => 'PUT test failed: ' . $put['message'],
			);
		}

		$get = self::request( 'GET', $settings, $key );
		if ( ! $get['success'] ) {
			self::request( 'DELETE', $settings, $key );
			return array(
				'success' => false,
				'message' => 'GET test failed after upload: ' . $get['message'],
			);
		}

		$delete = self::request( 'DELETE', $settings, $key );
		if ( ! $delete['success'] ) {
			return array(
				'success' => false,
				'message' => 'Cleanup DELETE failed after successful API test: ' . $delete['message'],
			);
		}

		$cdn_check = '';
		if ( empty( $settings['cdn_base_url'] ) ) {
			$cdn_check = ' Public delivery URL is not configured yet.';
		} elseif ( self::public_base_uses_api_endpoint( $settings ) ) {
			$cdn_check = ' Public Base URL points to the authenticated S3 API endpoint. Use your custom domain or public bucket URL before enabling R2 serving.';
		} else {
			$public_test_key  = self::get_public_test_key( $settings );
			$public_test_body = 'IGIHE R2 public verification file for ' . home_url( '/' ) . ' Last updated: ' . gmdate( 'c' ) . "\n";
			$public_test_put  = self::request( 'PUT', $settings, $public_test_key, $public_test_body, 'text/plain' );

			if ( ! $public_test_put['success'] ) {
				return array(
					'success' => false,
					'message' => 'Public verification file upload failed after successful API test: ' . $public_test_put['message'],
				);
			}

			$cdn_url = self::build_public_url( $settings, $public_test_key );
			if ( ! empty( $cdn_url ) ) {
				$cdn_check = ' Public verification file: ' . $cdn_url . '.';
			}
		}

		if ( self::public_base_overlaps_object_prefix( $settings ) ) {
			$cdn_check .= ' Public Base URL path and Object Prefix overlap. Verify you are not doubling the path segment in generated URLs.';
		}

		return array(
			'success' => true,
			'message' => 'R2 connection OK (PUT/GET/DELETE succeeded).' . $cdn_check,
		);
	}

	public static function offload_attachment( $attachment_id, $settings ) {
		$attachment_id = (int) $attachment_id;
		$settings      = self::get_effective_settings( $settings );

		$preflight = self::preflight_attachment( $attachment_id, $settings );
		if ( empty( $preflight['success'] ) ) {
			return array(
				'success' => false,
				'message' => isset( $preflight['message'] ) ? (string) $preflight['message'] : 'Attachment preflight failed.',
				'preflight' => $preflight,
			);
		}

		$previous_meta = array(
			self::META_OFFLOADED     => get_post_meta( $attachment_id, self::META_OFFLOADED, true ),
			self::META_RELATIVE_PATH => get_post_meta( $attachment_id, self::META_RELATIVE_PATH, true ),
			self::META_REMOTE_KEY    => get_post_meta( $attachment_id, self::META_REMOTE_KEY, true ),
			self::META_REMOTE_URL    => get_post_meta( $attachment_id, self::META_REMOTE_URL, true ),
			self::META_UPLOADED_KEYS => get_post_meta( $attachment_id, self::META_UPLOADED_KEYS, true ),
			self::META_OFFLOADED_AT  => get_post_meta( $attachment_id, self::META_OFFLOADED_AT, true ),
			self::META_LOCAL_DELETED => get_post_meta( $attachment_id, self::META_LOCAL_DELETED, true ),
		);

		$uploaded_keys = array();
		$primary_rel   = (string) $preflight['primary_relative'];
		$primary_key   = (string) $preflight['primary_key'];

		foreach ( $preflight['files'] as $file ) {
			$key         = (string) $file['object_key'];
			$contentType = (string) $file['content_type'];
			$result      = self::request_from_file( 'PUT', $settings, $key, (string) $file['absolute_path'], $contentType );

			if ( ! $result['success'] ) {
				self::delete_uploaded_keys( $settings, $uploaded_keys );
				return array(
					'success' => false,
					'message' => 'Upload failed for ' . basename( (string) $file['absolute_path'] ) . ': ' . $result['message'],
					'preflight' => $preflight,
				);
			}

			$head = self::request( 'HEAD', $settings, $key );
			if ( empty( $head['success'] ) ) {
				self::delete_uploaded_keys( $settings, array_merge( $uploaded_keys, array( $key ) ) );
				return array(
					'success' => false,
					'message' => 'Upload verification failed for ' . basename( (string) $file['absolute_path'] ) . ': ' . $head['message'],
					'preflight' => $preflight,
				);
			}

			$uploaded_keys[] = $key;
		}

		$remote_url = self::build_public_url( $settings, $primary_key );

		update_post_meta( $attachment_id, self::META_OFFLOADED, '1' );
		update_post_meta( $attachment_id, self::META_RELATIVE_PATH, $primary_rel );
		update_post_meta( $attachment_id, self::META_REMOTE_KEY, $primary_key );
		update_post_meta( $attachment_id, self::META_REMOTE_URL, $remote_url );
		update_post_meta( $attachment_id, self::META_UPLOADED_KEYS, wp_json_encode( $uploaded_keys ) );
		update_post_meta( $attachment_id, self::META_OFFLOADED_AT, current_time( 'mysql' ) );

		$deleted_files = array();
		$delete_errors = array();
		if ( empty( $settings['testing_mode'] ) ) {
			$delete_result = self::delete_local_files( $preflight['files'] );
			$deleted_files = $delete_result['deleted'];
			$delete_errors = $delete_result['errors'];
			update_post_meta( $attachment_id, self::META_LOCAL_DELETED, empty( $delete_errors ) ? '1' : 'partial' );
		} else {
			update_post_meta( $attachment_id, self::META_LOCAL_DELETED, '0' );
		}

		return array(
			'success'      => true,
			'message'      => empty( $delete_errors ) ? 'Attachment offloaded.' : 'Attachment offloaded, but some local files could not be deleted.',
			'uploaded_keys'=> $uploaded_keys,
			'primary_key'  => $primary_key,
			'remote_url'   => $remote_url,
			'previous_meta'=> $previous_meta,
			'preflight'    => $preflight,
			'deleted_files'=> $deleted_files,
			'delete_errors'=> $delete_errors,
		);
	}

	public static function preflight_attachment( $attachment_id, $settings ) {
		$attachment_id = (int) $attachment_id;
		$settings      = self::get_effective_settings( $settings );

		$result = array(
			'success'          => false,
			'message'          => '',
			'attachment_id'    => $attachment_id,
			'primary_relative' => '',
			'primary_key'      => '',
			'primary_url'      => '',
			'total_bytes'      => 0,
			'files'            => array(),
			'warnings'         => array(),
		);

		if ( $attachment_id <= 0 ) {
			$result['message'] = 'Invalid attachment id.';
			return $result;
		}

		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			$result['message'] = 'Post is not an attachment.';
			return $result;
		}

		if ( ! self::has_required_config( $settings ) ) {
			$result['message'] = 'R2 configuration is incomplete.';
			return $result;
		}

		$relative = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$relative = is_string( $relative ) ? str_replace( '\\', '/', $relative ) : '';
		$relative = ltrim( $relative, '/' );
		if ( '' === $relative ) {
			$result['message'] = 'Attachment has no local file reference.';
			return $result;
		}

		if ( 0 === strpos( $relative, 'spip-hotlink/' ) ) {
			$result['message'] = 'SPIP hotlink attachment is excluded from R2 offload.';
			return $result;
		}

		if ( preg_match( '#(^|/)\.\.(/|$)#', $relative ) || preg_match( '#^[a-zA-Z]:/#', $relative ) ) {
			$result['message'] = 'Attachment file path is unsafe.';
			return $result;
		}

		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			$result['message'] = 'Uploads directory is unavailable.';
			return $result;
		}

		$basedir = rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' );
		$files   = self::build_attachment_file_plan( $attachment_id, $relative, $basedir, $settings );
		if ( empty( $files ) ) {
			$result['message'] = 'No attachment files found to evaluate.';
			return $result;
		}

		$max_mb    = isset( $settings['max_file_size_mb'] ) ? max( 1, (int) $settings['max_file_size_mb'] ) : 50;
		$max_bytes = $max_mb * 1024 * 1024;
		$errors    = array();

		foreach ( $files as $file ) {
			if ( empty( $file['exists'] ) ) {
				$errors[] = 'Local file missing: ' . $file['relative_path'];
				continue;
			}

			if ( empty( $file['inside_uploads'] ) ) {
				$errors[] = 'File is outside uploads directory: ' . $file['relative_path'];
				continue;
			}

			if ( ! isset( $file['size'] ) || $file['size'] < 0 ) {
				$errors[] = 'Could not read file size: ' . $file['relative_path'];
				continue;
			}

			if ( $file['size'] > $max_bytes ) {
				$errors[] = 'File exceeds max offload size limit (' . $max_mb . ' MB): ' . $file['relative_path'];
			}

			$result['total_bytes'] += (int) $file['size'];
		}

		$result['files']            = $files;
		$result['primary_relative'] = $relative;
		$result['primary_key']      = self::build_object_key( $settings, $relative );
		$result['primary_url']      = self::build_public_url( $settings, $result['primary_key'] );

		if ( empty( $result['primary_url'] ) && ! empty( $settings['cdn_base_url'] ) ) {
			$result['warnings'][] = 'Public URL could not be generated for the primary object.';
		}

		if ( ! empty( $errors ) ) {
			$result['message'] = implode( '; ', array_slice( $errors, 0, 3 ) );
			if ( count( $errors ) > 3 ) {
				$result['message'] .= '; +' . ( count( $errors ) - 3 ) . ' more';
			}
			return $result;
		}

		$result['success'] = true;
		$result['message'] = 'Ready for R2 offload.';
		return $result;
	}

	public static function rollback_attachment( $attachment_id, $payload, $settings ) {
		$attachment_id = (int) $attachment_id;
		$payload       = is_array( $payload ) ? $payload : array();
		$settings      = self::get_effective_settings( $settings );

		$keys = array(
			self::META_OFFLOADED,
			self::META_RELATIVE_PATH,
			self::META_REMOTE_KEY,
			self::META_REMOTE_URL,
			self::META_UPLOADED_KEYS,
			self::META_OFFLOADED_AT,
			self::META_LOCAL_DELETED,
		);

		foreach ( $keys as $key ) {
			delete_post_meta( $attachment_id, $key );
		}

		$previous_meta = isset( $payload['previous_meta'] ) && is_array( $payload['previous_meta'] ) ? $payload['previous_meta'] : array();
		foreach ( $previous_meta as $meta_key => $meta_value ) {
			if ( ! in_array( $meta_key, $keys, true ) ) {
				continue;
			}
			if ( '' !== (string) $meta_value ) {
				update_post_meta( $attachment_id, $meta_key, $meta_value );
			}
		}

		$delete_remote = ! empty( $settings['delete_remote_on_rollback'] );
		if ( $delete_remote && self::has_required_config( $settings ) ) {
			$uploaded_keys = isset( $payload['uploaded_keys'] ) && is_array( $payload['uploaded_keys'] ) ? $payload['uploaded_keys'] : array();
			foreach ( $uploaded_keys as $key ) {
				self::request( 'DELETE', $settings, (string) $key );
			}
		}

		return array(
			'success' => true,
			'message' => 'Attachment rollback complete.',
		);
	}

	private static function build_attachment_file_plan( $attachment_id, $primary_relative, $upload_basedir, $settings ) {
		$relative_paths = array( $primary_relative => true );
		$meta           = wp_get_attachment_metadata( $attachment_id );

		if ( is_array( $meta ) && ! empty( $meta['file'] ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$meta_dir = dirname( str_replace( '\\', '/', (string) $meta['file'] ) );
			$meta_dir = '.' === $meta_dir ? '' : trim( $meta_dir, '/' );

			foreach ( $meta['sizes'] as $size_data ) {
				if ( empty( $size_data['file'] ) ) {
					continue;
				}
				$relative = ( '' !== $meta_dir ? $meta_dir . '/' : '' ) . ltrim( (string) $size_data['file'], '/' );
				$relative_paths[ $relative ] = true;
			}
		}

		$files = array();
		foreach ( array_keys( $relative_paths ) as $relative ) {
			$relative = ltrim( str_replace( '\\', '/', (string) $relative ), '/' );
			$absolute = $upload_basedir . '/' . $relative;
			$exists   = file_exists( $absolute );
			$real     = $exists ? realpath( $absolute ) : false;
			$real     = false !== $real ? str_replace( '\\', '/', $real ) : '';
			$inside   = '' !== $real && 0 === strpos( $real, $upload_basedir . '/' );
			$size     = $exists ? filesize( $absolute ) : false;
			$key      = self::build_object_key( $settings, $relative );

			$files[] = array(
				'relative_path'  => $relative,
				'absolute_path'  => $absolute,
				'object_key'     => $key,
				'public_url'     => self::build_public_url( $settings, $key ),
				'content_type'   => $exists ? self::detect_content_type( $absolute ) : '',
				'size'           => false === $size ? -1 : (int) $size,
				'exists'         => $exists,
				'inside_uploads' => $inside,
				'is_primary'     => $relative === $primary_relative,
			);
		}

		return $files;
	}

	private static function delete_uploaded_keys( $settings, $uploaded_keys ) {
		foreach ( array_unique( array_filter( array_map( 'strval', (array) $uploaded_keys ) ) ) as $key ) {
			self::request( 'DELETE', $settings, $key );
		}
	}

	private static function delete_local_files( $files ) {
		$deleted = array();
		$errors  = array();

		$files = is_array( $files ) ? array_reverse( $files ) : array();
		foreach ( $files as $file ) {
			if ( empty( $file['absolute_path'] ) || empty( $file['exists'] ) || empty( $file['inside_uploads'] ) ) {
				continue;
			}

			$path = (string) $file['absolute_path'];
			if ( ! file_exists( $path ) ) {
				continue;
			}

			if ( @unlink( $path ) ) {
				$deleted[] = isset( $file['relative_path'] ) ? (string) $file['relative_path'] : $path;
			} else {
				$errors[] = isset( $file['relative_path'] ) ? (string) $file['relative_path'] : $path;
			}
		}

		return array(
			'deleted' => $deleted,
			'errors'  => $errors,
		);
	}

	private static function detect_content_type( $file_path ) {
		$wp_filetype = wp_check_filetype( $file_path );
		if ( ! empty( $wp_filetype['type'] ) ) {
			return (string) $wp_filetype['type'];
		}

		if ( function_exists( 'mime_content_type' ) ) {
			$detected = mime_content_type( $file_path );
			if ( is_string( $detected ) && '' !== $detected ) {
				return $detected;
			}
		}

		return 'application/octet-stream';
	}

	private static function request_from_file( $method, $settings, $object_key, $file_path, $content_type ) {
		$hash = hash_file( 'sha256', $file_path );
		if ( false === $hash ) {
			return array( 'success' => false, 'message' => 'Could not hash file from disk.' );
		}

		if ( function_exists( 'curl_init' ) ) {
			return self::request_stream_from_file( $method, $settings, $object_key, $file_path, $content_type, $hash );
		}

		$body = file_get_contents( $file_path );
		if ( false === $body ) {
			return array( 'success' => false, 'message' => 'Could not read file from disk.' );
		}

		return self::request( $method, $settings, $object_key, $body, $content_type, $hash );
	}

	private static function request_stream_from_file( $method, $settings, $object_key, $file_path, $content_type, $precomputed_hash ) {
		$context = self::build_request_context( $method, $settings, $object_key, $precomputed_hash, $content_type );
		if ( empty( $context['url'] ) ) {
			return array( 'success' => false, 'message' => 'Could not build R2 request.' );
		}

		$file_handle = fopen( $file_path, 'rb' );
		if ( false === $file_handle ) {
			return array( 'success' => false, 'message' => 'Could not open file for streaming upload.' );
		}

		$file_size = filesize( $file_path );
		$headers   = array();
		foreach ( $context['headers'] as $name => $value ) {
			$headers[] = $name . ': ' . $value;
		}
		if ( false !== $file_size ) {
			$headers[] = 'Content-Length: ' . (int) $file_size;
		}
		$headers[] = 'Expect:';

		$curl = curl_init( $context['url'] );
		curl_setopt( $curl, CURLOPT_CUSTOMREQUEST, strtoupper( (string) $method ) );
		curl_setopt( $curl, CURLOPT_HTTPHEADER, $headers );
		curl_setopt( $curl, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $curl, CURLOPT_HEADER, false );
		curl_setopt( $curl, CURLOPT_TIMEOUT, 45 );
		curl_setopt( $curl, CURLOPT_FOLLOWLOCATION, false );
		curl_setopt( $curl, CURLOPT_SSL_VERIFYPEER, true );
		curl_setopt( $curl, CURLOPT_SSL_VERIFYHOST, 2 );
		curl_setopt( $curl, CURLOPT_UPLOAD, true );
		curl_setopt( $curl, CURLOPT_INFILE, $file_handle );
		if ( false !== $file_size ) {
			curl_setopt( $curl, CURLOPT_INFILESIZE, (int) $file_size );
		}

		$body = curl_exec( $curl );
		if ( false === $body ) {
			$error = curl_error( $curl );
			curl_close( $curl );
			fclose( $file_handle );
			return array(
				'success' => false,
				'message' => '' !== $error ? $error : 'Streaming upload failed.',
				'code'    => 0,
			);
		}

		$status_code = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		curl_close( $curl );
		fclose( $file_handle );

		return array(
			'success' => $status_code >= 200 && $status_code < 300,
			'message' => ( $status_code >= 200 && $status_code < 300 ) ? 'OK' : ( 'HTTP ' . $status_code ),
			'code'    => $status_code,
			'body'    => is_string( $body ) ? $body : '',
		);
	}

	private static function request( $method, $settings, $object_key, $body = '', $content_type = '', $precomputed_hash = '' ) {
		$context = self::build_request_context(
			$method,
			$settings,
			$object_key,
			'' !== $precomputed_hash ? $precomputed_hash : hash( 'sha256', (string) $body ),
			$content_type
		);

		if ( empty( $context['url'] ) ) {
			return array(
				'success' => false,
				'message' => 'Could not build R2 request.',
				'code'    => 0,
			);
		}

		$args = array(
			'method'      => strtoupper( (string) $method ),
			'headers'     => $context['headers'],
			'timeout'     => 45,
			'redirection' => 0,
			'blocking'    => true,
		);

		if ( 'GET' !== $args['method'] && 'DELETE' !== $args['method'] ) {
			$args['body'] = $body;
		}

		$response = wp_remote_request( $context['url'], $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
				'code'    => 0,
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$ok = $status_code >= 200 && $status_code < 300;

		return array(
			'success' => $ok,
			'message' => $ok ? 'OK' : ( 'HTTP ' . $status_code . ' ' . wp_remote_retrieve_response_message( $response ) ),
			'code'    => $status_code,
			'body'    => wp_remote_retrieve_body( $response ),
		);
	}

	private static function request_bucket( $method, $settings, $query_args = array() ) {
		$context = self::build_bucket_request_context( $method, $settings, $query_args, hash( 'sha256', '' ) );
		if ( empty( $context['url'] ) ) {
			return array(
				'success' => false,
				'message' => 'Could not build R2 bucket request.',
				'code'    => 0,
			);
		}

		$response = wp_remote_request(
			$context['url'],
			array(
				'method'      => strtoupper( (string) $method ),
				'headers'     => $context['headers'],
				'timeout'     => 45,
				'redirection' => 0,
				'blocking'    => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
				'code'    => 0,
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$ok          = $status_code >= 200 && $status_code < 300;

		return array(
			'success' => $ok,
			'message' => $ok ? 'OK' : ( 'HTTP ' . $status_code . ' ' . wp_remote_retrieve_response_message( $response ) ),
			'code'    => $status_code,
			'body'    => wp_remote_retrieve_body( $response ),
		);
	}

	private static function build_bucket_request_context( $method, $settings, $query_args, $payload_hash ) {
		$settings = self::get_effective_settings( $settings );
		$method   = strtoupper( (string) $method );
		$bucket   = (string) $settings['r2_bucket'];
		$endpoint = rtrim( (string) $settings['r2_endpoint'], '/' );
		$query    = self::build_canonical_query_string( $query_args );
		$url      = $endpoint . '/' . rawurlencode( $bucket ) . ( '' !== $query ? '?' . $query : '' );

		return self::build_signed_context( $method, $settings, $url, $payload_hash );
	}

	private static function build_request_context( $method, $settings, $object_key, $payload_hash, $content_type = '' ) {
		$settings   = self::get_effective_settings( $settings );
		$method     = strtoupper( (string) $method );
		$object_key = ltrim( (string) $object_key, '/' );
		$bucket     = (string) $settings['r2_bucket'];
		$endpoint   = rtrim( (string) $settings['r2_endpoint'], '/' );

		$url = $endpoint . '/' . rawurlencode( $bucket ) . '/' . self::encode_s3_key( $object_key );

		$context = self::build_signed_context( $method, $settings, $url, $payload_hash );
		if ( '' !== $content_type && ! empty( $context['headers'] ) ) {
			$context['headers']['Content-Type'] = $content_type;
		}

		return $context;
	}

	private static function build_signed_context( $method, $settings, $url, $payload_hash ) {
		$amz_date     = gmdate( 'Ymd\THis\Z' );
		$date_stamp   = gmdate( 'Ymd' );

		$parsed = wp_parse_url( $url );
		$host   = isset( $parsed['host'] ) ? (string) $parsed['host'] : '';
		$path   = isset( $parsed['path'] ) ? (string) $parsed['path'] : '/';
		$query  = isset( $parsed['query'] ) ? (string) $parsed['query'] : '';

		$canonical_headers =
			'host:' . strtolower( $host ) . "\n" .
			'x-amz-content-sha256:' . $payload_hash . "\n" .
			'x-amz-date:' . $amz_date . "\n";
		$signed_headers = 'host;x-amz-content-sha256;x-amz-date';

		$canonical_request =
			$method . "\n" .
			$path . "\n" .
			$query . "\n" .
			$canonical_headers . "\n" .
			$signed_headers . "\n" .
			$payload_hash;

		$algorithm      = 'AWS4-HMAC-SHA256';
		$credential_scope = $date_stamp . '/' . $settings['r2_region'] . '/s3/aws4_request';
		$string_to_sign =
			$algorithm . "\n" .
			$amz_date . "\n" .
			$credential_scope . "\n" .
			hash( 'sha256', $canonical_request );

		$signing_key = self::get_signature_key( (string) $settings['r2_secret_key'], $date_stamp, (string) $settings['r2_region'], 's3' );
		$signature   = hash_hmac( 'sha256', $string_to_sign, $signing_key );

		$authorization = $algorithm .
			' Credential=' . $settings['r2_access_key'] . '/' . $credential_scope .
			', SignedHeaders=' . $signed_headers .
			', Signature=' . $signature;

		$headers = array(
			'Host'                 => strtolower( $host ),
			'x-amz-date'           => $amz_date,
			'x-amz-content-sha256' => $payload_hash,
			'Authorization'        => $authorization,
		);

		return array(
			'url'     => $url,
			'headers' => $headers,
			'method'  => $method,
		);
	}

	private static function build_canonical_query_string( $query_args ) {
		if ( empty( $query_args ) || ! is_array( $query_args ) ) {
			return '';
		}

		ksort( $query_args );
		$parts = array();

		foreach ( $query_args as $key => $value ) {
			if ( null === $value ) {
				continue;
			}

			$parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		}

		return implode( '&', $parts );
	}

	private static function parse_list_objects_response( $body, $settings ) {
		if ( '' === trim( (string) $body ) ) {
			return array();
		}

		$xml = simplexml_load_string( (string) $body );
		if ( false === $xml || empty( $xml->Contents ) ) {
			return array();
		}

		$objects = array();
		foreach ( $xml->Contents as $item ) {
			$key = isset( $item->Key ) ? (string) $item->Key : '';
			if ( '' === $key ) {
				continue;
			}

			$size = isset( $item->Size ) ? (int) $item->Size : 0;
			if ( '/' === substr( $key, -1 ) && 0 === $size ) {
				continue;
			}

			$objects[] = array(
				'key'           => $key,
				'size'          => $size,
				'last_modified' => isset( $item->LastModified ) ? (string) $item->LastModified : '',
				'public_url'    => self::build_public_url( $settings, $key ),
				'is_test_file'  => $key === self::get_public_test_key( $settings ),
			);
		}

		return $objects;
	}

	private static function get_site_test_slug() {
		$home_url = home_url( '/' );
		$host     = wp_parse_url( $home_url, PHP_URL_HOST );
		$path     = wp_parse_url( $home_url, PHP_URL_PATH );

		$source = trim( (string) $host . '-' . trim( (string) $path, '/' ), '-' );
		$slug   = strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', $source ) );
		$slug   = trim( (string) $slug, '-' );

		if ( '' === $slug ) {
			$slug = 'wordpress-site';
		}

		if ( strlen( $slug ) > 80 ) {
			$slug = substr( $slug, 0, 64 ) . '-' . substr( hash( 'sha256', $home_url ), 0, 12 );
		}

		return $slug;
	}

	private static function encode_s3_key( $key ) {
		$parts = explode( '/', (string) $key );
		$parts = array_map( 'rawurlencode', $parts );
		return implode( '/', $parts );
	}

	private static function get_signature_key( $key, $date_stamp, $region_name, $service_name ) {
		$k_date    = hash_hmac( 'sha256', $date_stamp, 'AWS4' . $key, true );
		$k_region  = hash_hmac( 'sha256', $region_name, $k_date, true );
		$k_service = hash_hmac( 'sha256', $service_name, $k_region, true );
		return hash_hmac( 'sha256', 'aws4_request', $k_service, true );
	}
}
