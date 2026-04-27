<?php
/**
 * IGIHE Videos source term meta
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Igihe_Videos_Source_Meta {

	const TYPE_KEY = 'igh_yt_source_type';
	const ID_KEY = 'igh_yt_source_id';
	const LIMIT_KEY = 'igh_yt_source_limit';
	const LAST_SYNC_KEY = 'igh_yt_last_sync';
	const LAST_ERROR_KEY = 'igh_yt_last_error';

	/**
	 * Allow term writes during programmatic sync.
	 *
	 * @var bool
	 */
	private static $allow_writes = false;

	public static function init() {
		add_action( Igihe_Videos::TAXONOMY . '_add_form_fields', array( __CLASS__, 'render_add_fields' ) );
		add_action( Igihe_Videos::TAXONOMY . '_edit_form_fields', array( __CLASS__, 'render_edit_fields' ) );
		add_action( 'created_' . Igihe_Videos::TAXONOMY, array( __CLASS__, 'save_term_meta' ) );
		add_action( 'edited_' . Igihe_Videos::TAXONOMY, array( __CLASS__, 'save_term_meta' ) );
		add_action( 'admin_head-edit-tags.php', array( __CLASS__, 'admin_read_only_css' ) );
		add_filter( 'term_row_actions', array( __CLASS__, 'filter_term_row_actions' ), 10, 2 );
		add_filter( 'pre_insert_term', array( __CLASS__, 'block_term_inserts' ), 10, 3 );
		add_filter( 'pre_update_term', array( __CLASS__, 'block_term_updates' ), 10, 3 );
		add_filter( 'pre_delete_term', array( __CLASS__, 'block_term_deletes' ), 10, 2 );

		register_term_meta( Igihe_Videos::TAXONOMY, self::TYPE_KEY, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => array( __CLASS__, 'sanitize_type' ),
			'auth_callback' => '__return_true',
		) );
		register_term_meta( Igihe_Videos::TAXONOMY, self::ID_KEY, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback' => '__return_true',
		) );
		register_term_meta( Igihe_Videos::TAXONOMY, self::LIMIT_KEY, array(
			'type' => 'integer',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => array( __CLASS__, 'sanitize_limit' ),
			'auth_callback' => '__return_true',
		) );
		register_term_meta( Igihe_Videos::TAXONOMY, self::LAST_SYNC_KEY, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback' => '__return_true',
		) );
		register_term_meta( Igihe_Videos::TAXONOMY, self::LAST_ERROR_KEY, array(
			'type' => 'string',
			'single' => true,
			'show_in_rest' => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback' => '__return_true',
		) );
	}

	public static function render_add_fields() {
		echo '<p><strong>Sources are managed from YouTube Videos settings.</strong></p>';
	}

	public static function render_edit_fields( $term ) {
		$type = get_term_meta( $term->term_id, self::TYPE_KEY, true );
		$type = $type ? $type : 'channel';
		$source_id = get_term_meta( $term->term_id, self::ID_KEY, true );
		$limit = (int) get_term_meta( $term->term_id, self::LIMIT_KEY, true );
		if ( $limit <= 0 ) {
			$limit = 10;
		}
		$last_sync = get_term_meta( $term->term_id, self::LAST_SYNC_KEY, true );
		$last_error = get_term_meta( $term->term_id, self::LAST_ERROR_KEY, true );
		?>
		<tr class="form-field">
			<th scope="row">Source Type</th>
			<td><?php echo esc_html( ucfirst( $type ) ); ?></td>
		</tr>
		<tr class="form-field">
			<th scope="row">Source ID</th>
			<td><?php echo esc_html( $source_id ); ?></td>
		</tr>
		<tr class="form-field">
			<th scope="row">Fetch Limit</th>
			<td>
				<?php echo esc_html( $limit ); ?>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row">Last Sync</th>
			<td>
				<?php echo $last_sync ? esc_html( $last_sync ) : '<em>Never</em>'; ?>
			</td>
		</tr>
		<tr class="form-field">
			<th scope="row">Last Error</th>
			<td>
				<?php echo $last_error ? esc_html( $last_error ) : '<em>None</em>'; ?>
			</td>
		</tr>
		<?php
	}

	public static function save_term_meta( $term_id ) {
		if ( ! self::$allow_writes ) {
			return;
		}
	}

	public static function sanitize_type( $value ) {
		$value = sanitize_key( $value );
		$allowed = array( 'channel', 'playlist', 'manual' );
		return in_array( $value, $allowed, true ) ? $value : 'channel';
	}

	public static function sanitize_limit( $value ) {
		$limit = (int) $value;
		if ( $limit <= 0 ) {
			$limit = 10;
		}
		return min( $limit, 200 );
	}

	public static function allow_term_writes( $allow ) {
		self::$allow_writes = (bool) $allow;
	}

	public static function admin_read_only_css() {
		if ( ! isset( $_GET['taxonomy'] ) || $_GET['taxonomy'] !== Igihe_Videos::TAXONOMY ) {
			return;
		}
		echo '<style>#col-left, .term-add-wrap, .page-title-action, .bulkactions, .tablenav .action, .row-actions .edit, .row-actions .delete { display:none !important; } .check-column, tfoot { display:none !important; } .wp-list-table thead th { border-bottom: 1px solid #c3c4c7; } .wp-list-table tbody td { padding-left: 12px; }</style>';
	}

	public static function filter_term_row_actions( $actions, $term ) {
		if ( $term->taxonomy !== Igihe_Videos::TAXONOMY ) {
			return $actions;
		}
		unset( $actions['edit'], $actions['delete'], $actions['inline hide-if-no-js'] );
		return $actions;
	}

	public static function block_term_inserts( $term, $taxonomy, $args ) {
		if ( $taxonomy !== Igihe_Videos::TAXONOMY || self::$allow_writes ) {
			return $term;
		}
		add_filter( 'redirect_term_location', array( __CLASS__, 'redirect_with_notice' ), 10, 2 );
		return new \WP_Error( 'igh_yt_readonly', 'Sources are managed from YouTube Videos settings.' );
	}

	public static function block_term_updates( $term_id, $taxonomy, $args ) {
		if ( $taxonomy !== Igihe_Videos::TAXONOMY || self::$allow_writes ) {
			return $term_id;
		}
		add_filter( 'redirect_term_location', array( __CLASS__, 'redirect_with_notice' ), 10, 2 );
		return new \WP_Error( 'igh_yt_readonly', 'Sources are managed from YouTube Videos settings.' );
	}

	public static function block_term_deletes( $term_id, $taxonomy ) {
		if ( $taxonomy !== Igihe_Videos::TAXONOMY || self::$allow_writes ) {
			return $term_id;
		}
		add_filter( 'redirect_term_location', array( __CLASS__, 'redirect_with_notice' ), 10, 2 );
		return new \WP_Error( 'igh_yt_readonly', 'Sources are managed from YouTube Videos settings.' );
	}

	public static function redirect_with_notice( $location, $tax ) {
		if ( $tax !== Igihe_Videos::TAXONOMY ) {
			return $location;
		}
		return add_query_arg( 'igh_yt_readonly', 1, $location );
	}
}
