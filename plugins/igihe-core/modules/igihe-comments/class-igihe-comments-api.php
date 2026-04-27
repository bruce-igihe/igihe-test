<?php
/**
 * Igihe Comments — REST API
 *
 * Namespace:  /wp-json/igihe-comments/v1/
 * Auth:       X-Igihe-Comments-Key header (required for write; optional for read if public reading enabled)
 *
 * Public routes (read-only, enforced if public_read is on):
 *   GET  /comments          ?page_identifier=&per_page=&page=&order=
 *   GET  /pages/{id}/stats
 *
 * Authenticated write routes:
 *   POST /comments                        (submit)
 *   POST /comments/{id}/vote              (like/dislike)
 *   POST /comments/{id}/report            (flag)
 *
 * Admin-only routes (WP manage_options cap):
 *   GET  /moderate          ?status=&per_page=&page=
 *   POST /moderate/{id}     {action: approve|spam|trash|delete}
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Igihe_Comments_API
 */
class Igihe_Comments_API {

	const REST_NAMESPACE = 'igihe-comments/v1';

	/** Option key for API settings */
	const OPTION_KEY = 'igihe_comments_api_settings';

	/** Rate-limit: max submits per window */
	const RATE_LIMIT_MAX    = 3;
	const RATE_LIMIT_WINDOW = 300; // seconds

	// -------------------------------------------------------------------------
	// Init
	// -------------------------------------------------------------------------

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		$ns = self::REST_NAMESPACE;

		// GET: list comments / POST: submit comment (combined so GET is not overwritten)
		register_rest_route( $ns, '/comments', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_comments' ),
				'permission_callback' => array( __CLASS__, 'permission_read' ),
				'args'                => self::args_list_comments(),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'post_comment' ),
				'permission_callback' => array( __CLASS__, 'permission_write' ),
				'args'                => self::args_post_comment(),
			),
		) );

		// Authenticated: vote
		register_rest_route( $ns, '/comments/(?P<id>\d+)/vote', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'post_vote' ),
			'permission_callback' => array( __CLASS__, 'permission_write' ),
			'args'                => array(
				'id'   => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'vote' => array( 'type' => 'integer', 'required' => true, 'enum' => array( 1, -1 ) ),
			),
		) );

		// Authenticated: report
		register_rest_route( $ns, '/comments/(?P<id>\d+)/report', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'post_report' ),
			'permission_callback' => array( __CLASS__, 'permission_write' ),
			'args'                => array(
				'id'     => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'reason' => array( 'type' => 'string', 'required' => false, 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );

		// Public: page stats
		register_rest_route( $ns, '/pages/(?P<identifier>[^/]+)/stats', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_page_stats' ),
			'permission_callback' => array( __CLASS__, 'permission_read' ),
		) );

		// Admin: moderation list
		register_rest_route( $ns, '/moderate', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'get_moderate' ),
			'permission_callback' => array( __CLASS__, 'permission_admin' ),
			'args'                => array(
				'status'   => array( 'type' => 'string', 'default' => 'pending', 'enum' => array( 'pending', 'approved', 'spam', 'trash' ) ),
				'per_page' => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ),
				'page'     => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			),
		) );

		// Admin: moderation action
		register_rest_route( $ns, '/moderate/(?P<id>\d+)', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'post_moderate' ),
			'permission_callback' => array( __CLASS__, 'permission_admin' ),
			'args'                => array(
				'id'     => array( 'type' => 'integer', 'required' => true, 'minimum' => 1 ),
				'action' => array( 'type' => 'string', 'required' => true, 'enum' => array( 'approve', 'pending', 'spam', 'trash' ) ),
			),
		) );
	}

	// -------------------------------------------------------------------------
	// Permission callbacks
	// -------------------------------------------------------------------------

	/**
	 * Read permission: always allow if public_read is on, else check API key.
	 */
	public static function permission_read( \WP_REST_Request $request ) {
		$settings = self::get_settings();
		if ( ! empty( $settings['public_read'] ) ) {
			return true;
		}
		return self::check_api_key( $request );
	}

	/**
	 * Write permission: always require API key.
	 */
	public static function permission_write( \WP_REST_Request $request ) {
		return self::check_api_key( $request );
	}

	/**
	 * Admin permission: WP capability check.
	 */
	public static function permission_admin() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Validate the X-Igihe-Comments-Key header against stored key.
	 */
	private static function check_api_key( \WP_REST_Request $request ) {
		$settings = self::get_settings();
		$stored   = $settings['api_key'] ?? '';

		if ( '' === $stored ) {
			return new \WP_Error( 'no_api_key', 'API key not configured on server.', array( 'status' => 503 ) );
		}

		$provided = $request->get_header( 'X-Igihe-Comments-Key' );
		if ( ! $provided ) {
			$provided = $request->get_param( '_key' ); // fallback query param
		}

		if ( ! hash_equals( $stored, (string) $provided ) ) {
			return new \WP_Error( 'forbidden', 'Invalid or missing API key.', array( 'status' => 403 ) );
		}

		return true;
	}

	// -------------------------------------------------------------------------
	// Route handlers
	// -------------------------------------------------------------------------

	/**
	 * GET /comments
	 */
	public static function get_comments( \WP_REST_Request $request ) {
		$identifier = $request->get_param( 'page_identifier' );
		if ( ! $identifier ) {
			return new \WP_Error( 'missing_param', 'page_identifier is required.', array( 'status' => 400 ) );
		}

		$page = self::get_page_from_identifier( $request );
		if ( ! $page ) {
			return rest_ensure_response( array( 'data' => array(), 'total' => 0 ) );
		}

		$per_page = min( (int) $request->get_param( 'per_page' ), 200 );
		$pg       = max( 1, (int) $request->get_param( 'page' ) );
		$order    = $request->get_param( 'order' ) === 'desc' ? 'desc' : 'asc';
		$offset   = ( $pg - 1 ) * $per_page;

		$comments = Igihe_Comments_DB::get_approved_comments( $page['id'], $per_page, $offset, $order );
		$total    = Igihe_Comments_DB::count_comments( $page['id'], 'approved' );

		return rest_ensure_response( array(
			'data'     => array_map( array( __CLASS__, 'format_comment' ), $comments ),
			'total'    => $total,
			'per_page' => $per_page,
			'page'     => $pg,
		) );
	}

	/**
	 * POST /comments
	 */
	public static function post_comment( \WP_REST_Request $request ) {
		$settings = self::get_settings();
		$ip       = self::get_client_ip();

		// Honeypot check
		if ( $request->get_param( 'website_confirm' ) ) {
			return rest_ensure_response( array( 'status' => 'ok' ) ); // silent discard
		}

		// Rate limit
		$rate_key = 'igh_cmt_rate_' . md5( $ip );
		$count    = (int) get_transient( $rate_key );
		if ( $count >= self::RATE_LIMIT_MAX ) {
			return new \WP_Error( 'rate_limited', 'Too many comments. Please wait before submitting again.', array( 'status' => 429 ) );
		}

		$identifier = sanitize_text_field( $request->get_param( 'page_identifier' ) );
		$name       = sanitize_text_field( $request->get_param( 'name' ) );
		$email      = sanitize_email( $request->get_param( 'email' ) );
		$website    = esc_url_raw( $request->get_param( 'website' ) ?? '' );
		$content    = trim( $request->get_param( 'content' ) );
		$parent_id  = (int) $request->get_param( 'parent_id' );

		if ( ! $identifier || ! $name || ! $email || ! $content ) {
			return new \WP_Error( 'missing_fields', 'Required fields missing.', array( 'status' => 400 ) );
		}

		if ( strlen( $content ) > 10000 ) {
			return new \WP_Error( 'too_long', 'Comment too long (max 10,000 characters).', array( 'status' => 400 ) );
		}

		// Get/create page
		$title = sanitize_text_field( $request->get_param( 'page_title' ) ?? '' );
		$url   = esc_url_raw( $request->get_param( 'page_url' ) ?? '' );
		$page  = Igihe_Comments_DB::get_or_create_page( $identifier, $title, $url );
		if ( ! $page ) {
			return new \WP_Error( 'db_error', 'Could not register page.', array( 'status' => 500 ) );
		}

		if ( ! $page['is_open'] ) {
			return new \WP_Error( 'closed', 'Comments are closed for this page.', array( 'status' => 403 ) );
		}

		// Get/create commenter
		$commenter = Igihe_Comments_DB::get_or_create_commenter( $name, $email, $website );
		if ( ! $commenter ) {
			return new \WP_Error( 'db_error', 'Could not register commenter.', array( 'status' => 500 ) );
		}

		if ( ! empty( $commenter['is_banned'] ) ) {
			return new \WP_Error( 'banned', 'You are not allowed to comment.', array( 'status' => 403 ) );
		}

		// Resolve depth
		$depth = 0;
		if ( $parent_id > 0 ) {
			$parent = Igihe_Comments_DB::get_comment( $parent_id );
			if ( ! $parent || (int) $parent['page_id'] !== (int) $page['id'] ) {
				return new \WP_Error( 'invalid_parent', 'Invalid parent comment.', array( 'status' => 400 ) );
			}
			$depth = min( (int) $parent['depth'] + 1, 5 ); // cap nesting
		}

		// Determine status
		$auto_approve = ! empty( $settings['auto_approve'] );
		$trusted_auto = ! empty( $settings['trust_auto_approve'] ) && ! empty( $commenter['is_trusted'] );
		$status = ( $auto_approve || $trusted_auto ) ? 'approved' : 'pending';

		// Sanitize content
		$content_html = self::render_comment_html( $content );

		$comment_id = Igihe_Comments_DB::insert_comment( array(
			'page_id'      => $page['id'],
			'commenter_id' => $commenter['id'],
			'parent_id'    => $parent_id,
			'depth'        => $depth,
			'content'      => $content,
			'content_html' => $content_html,
			'ip_address'   => $ip,
			'status'       => $status,
			'source'       => 'web',
		) );

		if ( ! $comment_id ) {
			return new \WP_Error( 'db_error', 'Failed to save comment.', array( 'status' => 500 ) );
		}

		// Rate limit increment
		set_transient( $rate_key, $count + 1, self::RATE_LIMIT_WINDOW );

		if ( 'approved' === $status ) {
			Igihe_Comments_DB::refresh_page_count( $page['id'] );
		}

		return rest_ensure_response( array(
			'status'  => $status,
			'id'      => $comment_id,
			'message' => 'approved' === $status
				? 'Comment posted.'
				: 'Comment submitted and pending review.',
		) );
	}

	/**
	 * POST /comments/{id}/vote
	 */
	public static function post_vote( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$vote = (int) $request->get_param( 'vote' );
		$ip   = self::get_client_ip();

		$comment = Igihe_Comments_DB::get_comment( $id );
		if ( ! $comment || 'approved' !== $comment['status'] ) {
			return new \WP_Error( 'not_found', 'Comment not found.', array( 'status' => 404 ) );
		}

		$result = Igihe_Comments_DB::record_vote( $id, $ip, $vote );
		if ( 'error' === $result ) {
			return new \WP_Error( 'db_error', 'Could not record vote.', array( 'status' => 500 ) );
		}

		$updated = Igihe_Comments_DB::get_comment( $id );
		return rest_ensure_response( array(
			'result'   => $result,
			'likes'    => (int) $updated['likes'],
			'dislikes' => (int) $updated['dislikes'],
		) );
	}

	/**
	 * POST /comments/{id}/report
	 */
	public static function post_report( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$reason = sanitize_text_field( $request->get_param( 'reason' ) ?? '' );
		$ip     = self::get_client_ip();

		$comment = Igihe_Comments_DB::get_comment( $id );
		if ( ! $comment || 'approved' !== $comment['status'] ) {
			return new \WP_Error( 'not_found', 'Comment not found.', array( 'status' => 404 ) );
		}

		$result = Igihe_Comments_DB::record_report( $id, $ip, $reason );
		return rest_ensure_response( array( 'result' => $result ) );
	}

	/**
	 * GET /pages/{identifier}/stats
	 */
	public static function get_page_stats( \WP_REST_Request $request ) {
		$identifier = urldecode( $request->get_param( 'identifier' ) );
		$page       = Igihe_Comments_DB::get_page_by_identifier( sanitize_text_field( $identifier ) );
		if ( ! $page ) {
			return rest_ensure_response( array( 'comment_count' => 0, 'is_open' => true ) );
		}

		return rest_ensure_response( array(
			'comment_count' => (int) $page['comment_count'],
			'is_open'       => (bool) $page['is_open'],
		) );
	}

	/**
	 * GET /moderate
	 */
	public static function get_moderate( \WP_REST_Request $request ) {
		$status   = $request->get_param( 'status' );
		$per_page = (int) $request->get_param( 'per_page' );
		$pg       = (int) $request->get_param( 'page' );
		$offset   = ( $pg - 1 ) * $per_page;

		$comments = Igihe_Comments_DB::get_comments_for_moderation( $status, $per_page, $offset );
		$total    = Igihe_Comments_DB::count_moderation_queue( $status );

		return rest_ensure_response( array(
			'data'     => $comments,
			'total'    => $total,
			'per_page' => $per_page,
			'page'     => $pg,
		) );
	}

	/**
	 * POST /moderate/{id}
	 */
	public static function post_moderate( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$action = $request->get_param( 'action' );

		$comment = Igihe_Comments_DB::get_comment( $id );
		if ( ! $comment ) {
			return new \WP_Error( 'not_found', 'Comment not found.', array( 'status' => 404 ) );
		}

		Igihe_Comments_DB::update_comment_status( $id, $action );
		Igihe_Comments_DB::refresh_page_count( $comment['page_id'] );

		return rest_ensure_response( array( 'id' => $id, 'status' => $action ) );
	}

	// -------------------------------------------------------------------------
	// Args schemas
	// -------------------------------------------------------------------------

	private static function args_list_comments() {
		return array(
			'page_identifier' => array( 'type' => 'string', 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
			'per_page'        => array( 'type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ),
			'page'            => array( 'type' => 'integer', 'default' => 1, 'minimum' => 1 ),
			'order'           => array( 'type' => 'string', 'default' => 'asc', 'enum' => array( 'asc', 'desc' ) ),
		);
	}

	private static function args_post_comment() {
		return array(
			'page_identifier' => array( 'type' => 'string', 'required' => true ),
			'page_title'      => array( 'type' => 'string', 'required' => false, 'default' => '' ),
			'page_url'        => array( 'type' => 'string', 'required' => false, 'default' => '' ),
			'name'            => array( 'type' => 'string', 'required' => true ),
			'email'           => array( 'type' => 'string', 'required' => true, 'format' => 'email' ),
			'website'         => array( 'type' => 'string', 'required' => false, 'default' => '' ),
			'content'         => array( 'type' => 'string', 'required' => true ),
			'parent_id'       => array( 'type' => 'integer', 'required' => false, 'default' => 0 ),
			'website_confirm' => array( 'type' => 'string', 'required' => false, 'default' => '' ), // honeypot
		);
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Format a DB comment row for the REST response.
	 * Strips all PII — only email_hash (for Gravatar) is exposed.
	 */
	public static function format_comment( array $row ) {
		return array(
			'id'            => (int) $row['id'],
			'page_id'       => (int) $row['page_id'],
			'parent_id'     => (int) $row['parent_id'],
			'depth'         => (int) $row['depth'],
			'content_html'  => $row['content_html'],
			'commenter'     => array(
				'name'       => $row['commenter_name'],
				'avatar_url' => 'https://www.gravatar.com/avatar/' . $row['email_hash'] . '?s=48&d=mp&r=g',
				'website'    => $row['website'] ?? '',
				'is_trusted' => (bool) $row['is_trusted'],
			),
			'likes'         => (int) $row['likes'],
			'dislikes'      => (int) $row['dislikes'],
			'reports'       => (int) $row['reports'],
			'is_sticky'     => (bool) $row['is_sticky'],
			'created_at'    => $row['created_at'],
		);
	}

	/**
	 * Get or create a page from request params.
	 */
	private static function get_page_from_identifier( \WP_REST_Request $request ) {
		$identifier = sanitize_text_field( $request->get_param( 'page_identifier' ) );
		return Igihe_Comments_DB::get_page_by_identifier( $identifier );
	}

	/**
	 * Convert raw comment text to safe HTML.
	 * Allows line breaks, converts URLs to links, strips everything else.
	 */
	public static function render_comment_html( $text ) {
		// Auto-link plain URLs BEFORE escaping so we can work with raw URLs
		$text = strip_tags( $text );
		$text = preg_replace_callback(
			'~(https?://[^\s<>"\'&]+(?:&(?:amp;)?[^\s<>"\'&]*)*)~i',
			function( $m ) {
				$url = esc_url( $m[1] );
				// Display text: escape the raw URL (not yet HTML-encoded at this point)
				return '<a href="' . $url . '" rel="nofollow noopener noreferrer" target="_blank">' . esc_html( $m[1] ) . '</a>';
			},
			$text
		);
		// Now HTML-encode the remaining plain text, but preserve the <a> tags we just built
		// Split on our links, escape everything else, then rejoin
		$parts  = preg_split( '~(<a\s[^>]+>.*?</a>)~s', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$output = '';
		foreach ( $parts as $i => $part ) {
			// Odd indexes are the captured <a>…</a> groups — pass through unchanged
			$output .= ( $i % 2 === 1 ) ? $part : nl2br( esc_html( $part ) );
		}
		return $output;
	}

	/**
	 * Get real client IP (respects reverse proxy headers if allowed).
	 */
	private static function get_client_ip() {
		// Only trust forwarded header if explicitly enabled (admin can set trusted_proxy)
		$settings = self::get_settings();
		if ( ! empty( $settings['trusted_proxy'] ) ) {
			foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP' ) as $h ) {
				if ( ! empty( $_SERVER[ $h ] ) ) {
					$ips = explode( ',', $_SERVER[ $h ] );
					$ip  = trim( $ips[0] );
					if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
						return $ip;
					}
				}
			}
		}
		return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
	}

	// -------------------------------------------------------------------------
	// Settings
	// -------------------------------------------------------------------------

	public static function get_settings() {
		$defaults = array(
			'api_key'           => '',
			'public_read'       => true,
			'auto_approve'      => false,
			'trust_auto_approve' => true,
			'trusted_proxy'     => false,
		);
		$saved = get_option( self::OPTION_KEY, array() );
		return array_merge( $defaults, is_array( $saved ) ? $saved : array() );
	}

	public static function save_settings( array $data ) {
		$settings = array(
			'api_key'            => sanitize_text_field( wp_unslash( $data['api_key'] ?? '' ) ),
			'public_read'        => ! empty( $data['public_read'] ),
			'auto_approve'       => ! empty( $data['auto_approve'] ),
			'trust_auto_approve' => ! empty( $data['trust_auto_approve'] ),
			'trusted_proxy'      => ! empty( $data['trusted_proxy'] ),
		);
		update_option( self::OPTION_KEY, $settings );
	}

	/**
	 * Generate a random API key.
	 */
	public static function generate_api_key() {
		return bin2hex( random_bytes( 32 ) );
	}
}
