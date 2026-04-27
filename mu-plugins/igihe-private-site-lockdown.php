<?php
/**
 * Plugin Name: IGIHE Private Site Lockdown
 * Description: Requires authentication for all WordPress-routed requests and blocks anonymous API, feed, crawler, and XML-RPC access.
 * Author: OpenAI Codex
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'IGIHE_Private_Site_Lockdown' ) ) {
	final class IGIHE_Private_Site_Lockdown {

		public static function init() {
			add_action( 'init', array( __CLASS__, 'handle_direct_entry_points' ), 0 );
			add_action( 'send_headers', array( __CLASS__, 'send_debug_headers' ), 0 );
			add_action( 'template_redirect', array( __CLASS__, 'guard_frontend_requests' ), 0 );
			add_action( 'do_robots', array( __CLASS__, 'block_robots' ), 0 );

			add_filter( 'rest_authentication_errors', array( __CLASS__, 'block_rest_api' ), 0 );
			add_filter( 'xmlrpc_enabled', array( __CLASS__, 'disable_xmlrpc_for_anonymous' ), 0 );
			add_filter( 'pre_option_blog_public', array( __CLASS__, 'force_noindex_for_anonymous' ), 0 );
			add_filter( 'login_message', array( __CLASS__, 'inject_login_notice' ) );
		}

		public static function handle_direct_entry_points() {
			if ( self::can_bypass_lockdown() ) {
				return;
			}

			if ( self::is_allowed_public_request() ) {
				return;
			}

			if ( self::is_xmlrpc_request() ) {
				self::deny_request( 401, 'Authentication required.' );
			}

			if ( self::is_admin_ajax_request() ) {
				self::deny_ajax_request();
			}
		}

		public static function guard_frontend_requests() {
			if ( self::can_bypass_lockdown() ) {
				return;
			}

			if ( self::is_allowed_public_request() ) {
				return;
			}

			if ( self::is_machine_target() || ! self::is_safe_request_method() ) {
				self::deny_request( 401, 'Authentication required.' );
			}

			self::deny_request( 404, 'Not found.' );
		}

		public static function block_robots() {
			if ( self::can_bypass_lockdown() ) {
				return;
			}

			self::deny_request( 401, 'Authentication required.' );
		}

		public static function block_rest_api( $result ) {
			if ( ! empty( $result ) || self::can_bypass_lockdown() ) {
				return $result;
			}

			return new WP_Error(
				'igihe_private_site_locked',
				'Authentication required.',
				array( 'status' => 401 )
			);
		}

		public static function disable_xmlrpc_for_anonymous( $enabled ) {
			if ( self::can_bypass_lockdown() ) {
				return $enabled;
			}

			return false;
		}

		public static function force_noindex_for_anonymous( $value ) {
			if ( self::can_bypass_lockdown() ) {
				return $value;
			}

			return '0';
		}

		public static function inject_login_notice( $message ) {
			$notice = '<p class="message">This site is private. Sign in to continue.</p>';
			return $notice . $message;
		}

		public static function send_debug_headers() {
			header( 'X-IGIHE-Lockdown: active', true );
			header( 'X-IGIHE-Lockdown-Auth: ' . ( is_user_logged_in() ? 'logged-in' : 'anonymous' ), true );
		}

		private static function can_bypass_lockdown() {
			if ( is_user_logged_in() ) {
				return true;
			}

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				return true;
			}

			if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
				return true;
			}

			return (bool) apply_filters( 'igihe_private_site_lockdown_bypass', false );
		}

		private static function is_allowed_public_request() {
			$script = self::current_script_name();
			if ( in_array( $script, array( 'wp-login.php', 'load-scripts.php', 'load-styles.php' ), true ) ) {
				return true;
			}

			if ( self::is_login_related_ajax_request() ) {
				return true;
			}

			return false;
		}

		private static function is_machine_target() {
			if ( self::is_xmlrpc_request() ) {
				return true;
			}

			if ( self::is_admin_ajax_request() ) {
				return true;
			}

			if ( function_exists( 'is_feed' ) && is_feed() ) {
				return true;
			}

			if ( function_exists( 'is_robots' ) && is_robots() ) {
				return true;
			}

			if ( function_exists( 'is_trackback' ) && is_trackback() ) {
				return true;
			}

			if ( function_exists( 'is_embed' ) && is_embed() ) {
				return true;
			}

			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			if ( '' !== $request_uri && preg_match( '#/(wp-sitemap.*\.xml|sitemap(_index)?\.xml|robots\.txt)(\?.*)?$#i', $request_uri ) ) {
				return true;
			}

			return false;
		}

		private static function is_safe_request_method() {
			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
			return in_array( $method, array( 'GET', 'HEAD' ), true );
		}

		private static function is_admin_ajax_request() {
			return 'admin-ajax.php' === self::current_script_name();
		}

		private static function is_login_related_ajax_request() {
			if ( ! self::is_admin_ajax_request() ) {
				return false;
			}

			$allowed_actions = apply_filters(
				'igihe_private_site_lockdown_allowed_ajax_actions',
				array(
					'heartbeat',
				)
			);

			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
			if ( '' !== $action && in_array( $action, $allowed_actions, true ) ) {
				return true;
			}

			$referer = wp_get_referer();
			if ( empty( $referer ) ) {
				return false;
			}

			$path = wp_parse_url( $referer, PHP_URL_PATH );
			return is_string( $path ) && false !== strpos( $path, 'wp-login.php' );
		}

		private static function is_xmlrpc_request() {
			if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				return true;
			}

			return 'xmlrpc.php' === self::current_script_name();
		}

		private static function current_script_name() {
			$script = isset( $_SERVER['SCRIPT_NAME'] ) ? (string) wp_unslash( $_SERVER['SCRIPT_NAME'] ) : '';
			return '' !== $script ? basename( $script ) : '';
		}

		private static function deny_ajax_request() {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true );

			wp_send_json_error(
				array(
					'message' => 'Authentication required.',
				),
				401
			);
		}

		private static function deny_request( $status_code, $message ) {
			nocache_headers();
			status_header( (int) $status_code );
			header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Pragma: no-cache', true );
			header( 'Content-Type: text/plain; charset=' . get_option( 'blog_charset' ), true );

			echo esc_html( (string) $message );
			exit;
		}
	}

	IGIHE_Private_Site_Lockdown::init();
}
