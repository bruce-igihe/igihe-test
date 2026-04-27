<?php
/**
 * Role Manager - Additional Rules
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager_Rules {

	const OPTION_KEY = 'igihe_role_manager_rules';

	private static $forced_pending = false;

	public static function init() {
		add_action( 'admin_post_igihe_role_manager_save_rules', array( __CLASS__, 'handle_save_rules' ) );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'force_pending_review' ), 10, 2 );
		add_filter( 'redirect_post_location', array( __CLASS__, 'add_pending_notice' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	public static function get_rules() {
		$raw = get_option( self::OPTION_KEY, null );
		if ( null === $raw ) {
			return array(
				'pending_review_roles' => array( 'author' ),
			);
		}

		$rules = is_array( $raw ) ? $raw : array();
		$roles = array();
		if ( isset( $rules['pending_review_roles'] ) && is_array( $rules['pending_review_roles'] ) ) {
			$roles = array_map( 'sanitize_key', $rules['pending_review_roles'] );
			$roles = array_values( array_unique( array_filter( $roles ) ) );
		}

		return array(
			'pending_review_roles' => $roles,
		);
	}

	public static function get_pending_review_roles() {
		$rules = self::get_rules();
		$roles = isset( $rules['pending_review_roles'] ) ? $rules['pending_review_roles'] : array();
		return is_array( $roles ) ? $roles : array();
	}

	public static function handle_save_rules() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'igihe-core' ) );
		}

		check_admin_referer( 'igihe_role_manager_save_rules' );

		$selected = array();
		if ( isset( $_POST['pending_review_roles'] ) && is_array( $_POST['pending_review_roles'] ) ) {
			$selected = array_map( 'sanitize_key', wp_unslash( $_POST['pending_review_roles'] ) );
		}

		$selected = array_values( array_unique( array_filter( $selected ) ) );

		update_option( self::OPTION_KEY, array(
			'pending_review_roles' => $selected,
		) );

		Role_Manager_Audit::log(
			'rules_updated',
			sprintf( 'Additional user rules updated. Pending review roles: %s', $selected ? implode( ', ', $selected ) : 'none' )
		);

		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_ROLES );
		$url = add_query_arg( 'rm_notice', 'rules_saved', $url );
		wp_safe_redirect( $url );
		exit;
	}

	public static function force_pending_review( $data, $postarr ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return $data;
		}

		$post_type = isset( $data['post_type'] ) ? $data['post_type'] : '';
		if ( 'post' !== $post_type ) {
			return $data;
		}

		$roles = self::get_pending_review_roles();
		if ( empty( $roles ) ) {
			return $data;
		}

		if ( ! is_user_logged_in() ) {
			return $data;
		}

		$user = wp_get_current_user();
		if ( ! $user || empty( $user->roles ) ) {
			return $data;
		}

		$user_roles = array_map( 'sanitize_key', (array) $user->roles );
		$is_restricted = array_intersect( $roles, $user_roles );
		if ( empty( $is_restricted ) ) {
			return $data;
		}

		if ( current_user_can( 'edit_others_posts' ) ) {
			return $data;
		}

		$new_status = isset( $data['post_status'] ) ? $data['post_status'] : '';
		if ( ! in_array( $new_status, array( 'publish', 'future' ), true ) ) {
			return $data;
		}

		$post_id = isset( $postarr['ID'] ) ? absint( $postarr['ID'] ) : 0;
		if ( $post_id ) {
			$old_status = get_post_status( $post_id );
			if ( 'publish' === $old_status ) {
				return $data;
			}
		}

		$data['post_status'] = 'pending';
		self::$forced_pending = true;
		return $data;
	}

	public static function add_pending_notice( $location, $post_id ) {
		if ( self::$forced_pending ) {
			$location = add_query_arg( 'rm_pending_review', 1, $location );
		}
		return $location;
	}

	public static function admin_notice() {
		if ( ! isset( $_GET['rm_pending_review'] ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->base, array( 'post', 'post-new' ), true ) ) {
			return;
		}

		if ( 'post' !== $screen->post_type ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Waiting for review before publishing.', 'igihe-core' )
		);
	}
}
