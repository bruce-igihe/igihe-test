<?php
/**
 * IGIHE theme functions.
 *
 * @package IGIHE_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'after_setup_theme', 'igihe_theme_setup' );
function igihe_theme_setup() {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'html5', array( 'search-form', 'comment-form', 'comment-list', 'gallery', 'caption' ) );
}

add_action( 'wp_enqueue_scripts', 'igihe_theme_enqueue_assets' );
function igihe_theme_enqueue_assets() {
	wp_enqueue_style(
		'igihe-theme-style',
		get_stylesheet_uri(),
		array(),
		wp_get_theme()->get( 'Version' )
	);
}

add_filter( 'body_class', 'igihe_theme_body_classes' );
function igihe_theme_body_classes( $classes ) {
	$classes[] = 'igihe-headless-theme';
	return $classes;
}

function igihe_theme_get_frontend_base_url() {
	$settings = get_option( 'igihe_nextjs_connect_settings', array() );
	$frontend = '';
	if ( is_array( $settings ) ) {
		if ( ! empty( $settings['frontend_base_url'] ) ) {
			$frontend = esc_url_raw( $settings['frontend_base_url'] );
		} elseif ( ! empty( $settings['next_base_url'] ) ) {
			$frontend = esc_url_raw( $settings['next_base_url'] );
		}
	}

	return $frontend;
}
