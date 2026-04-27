<?php
/**
 * Post Migration — User Access Settings
 *
 * Settings registration, rendering, and sanitization for migrated-user access.
 * Business logic (login-time enforcement) lives in includes/class-migrated-user-access.php.
 *
 * @package Igihe_Core_V3
 */

namespace Igihe_Core_V3\Modules;

use Igihe_Core_V3\Includes\Igihe_Core_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Post_Migration_User_Access {

	public static function register_settings() {
		register_setting(
			'igihe_core_user_access',
			Igihe_Core_Settings::OPTION_USER_ACCESS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_user_access_settings' ),
			)
		);

		add_settings_section(
			'igihe_core_user_access',
			'Migrated User Access',
			array( __CLASS__, 'render_user_access_section' ),
			'igihe_core_user_access'
		);

		add_settings_field(
			'default_migrated_password',
			'Global Default Password',
			array( __CLASS__, 'render_field' ),
			'igihe_core_user_access',
			'igihe_core_user_access',
			array(
				'name'        => 'default_migrated_password',
				'type'        => 'password',
				'placeholder' => 'Optional fallback password',
				'description' => 'Fallback password when a role has no specific password set. Role passwords take priority over this.',
			)
		);

		add_settings_field(
			'role_passwords',
			'Role Default Passwords',
			array( __CLASS__, 'render_role_passwords' ),
			'igihe_core_user_access',
			'igihe_core_user_access'
		);

		add_settings_field(
			'require_password_reset',
			'Require Password Reset',
			array( __CLASS__, 'render_checkbox_field' ),
			'igihe_core_user_access',
			'igihe_core_user_access',
			array(
				'name'  => 'require_password_reset',
				'label' => 'Force migrated users to reset their password on first login.',
			)
		);
	}

	public static function render_user_access_section() {
		echo '<p>Configure default passwords for migrated users. Role-specific passwords take priority; if a role has no password set, the global default is used, then plugin fallback.</p>';
	}

	public static function render_field( $args ) {
		$settings    = Igihe_Core_Settings::get_user_access_settings();
		$name        = isset( $args['name'] ) ? $args['name'] : '';
		$value       = isset( $settings[ $name ] ) ? $settings[ $name ] : '';
		$placeholder = isset( $args['placeholder'] ) ? $args['placeholder'] : '';
		$description = isset( $args['description'] ) ? $args['description'] : '';
		$type        = isset( $args['type'] ) ? $args['type'] : 'text';
		$field_name  = Igihe_Core_Settings::OPTION_USER_ACCESS . '[' . esc_attr( $name ) . ']';
		?>
		<div>
			<input
				type="<?php echo esc_attr( $type ); ?>"
				name="<?php echo esc_attr( $field_name ); ?>"
				value="<?php echo esc_attr( $value ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				class="regular-text"
			/>
			<?php if ( $description ) : ?>
				<p class="description" style="margin-top: 5px;">
					<?php echo esc_html( $description ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function render_checkbox_field( $args ) {
		$settings   = Igihe_Core_Settings::get_user_access_settings();
		$name       = isset( $args['name'] ) ? $args['name'] : '';
		$label      = isset( $args['label'] ) ? $args['label'] : '';
		$value      = ! empty( $settings[ $name ] ) ? 1 : 0;
		$field_name = Igihe_Core_Settings::OPTION_USER_ACCESS . '[' . esc_attr( $name ) . ']';

		echo '<label>';
		echo '<input type="checkbox" name="' . esc_attr( $field_name ) . '" value="1" ' . checked( 1, $value, false ) . ' />';
		echo esc_html( $label );
		echo '</label>';
	}

	public static function render_role_passwords() {
		$settings       = Igihe_Core_Settings::get_user_access_settings();
		$role_passwords = isset( $settings['role_passwords'] ) && is_array( $settings['role_passwords'] )
			? $settings['role_passwords']
			: array();
		$roles       = wp_roles() ? wp_roles()->roles : array();
		$role_counts = self::get_migrated_role_counts();

		if ( empty( $roles ) || empty( $role_counts ) ) {
			echo '<p class="description">No migrated user roles found yet.</p>';
			return;
		}

		echo '<div class="igihe-core-role-table-wrap">';
		echo '<table class="widefat striped igihe-core-role-table">';
		echo '<thead><tr><th>Role</th><th>Users</th><th>Default Password</th></tr></thead><tbody>';
		foreach ( $roles as $role_key => $role_data ) {
			if ( empty( $role_counts[ $role_key ] ) ) {
				continue;
			}
			$value = isset( $role_passwords[ $role_key ] ) ? $role_passwords[ $role_key ] : '';
			echo '<tr>';
			echo '<td>' . esc_html( $role_data['name'] ) . ' <code style="margin-left:6px;">' . esc_html( $role_key ) . '</code></td>';
			echo '<td>' . esc_html( (string) $role_counts[ $role_key ] ) . '</td>';
			echo '<td><input type="password" name="' . esc_attr( Igihe_Core_Settings::OPTION_USER_ACCESS ) . '[role_passwords][' . esc_attr( $role_key ) . ']" value="' . esc_attr( $value ) . '" class="regular-text" /></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '</div>';
		echo '<p class="description">Leave blank to use the global default password.</p>';
	}

	public static function sanitize_user_access_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();
		$roles    = wp_roles() ? array_keys( wp_roles()->roles ) : array();

		$role_passwords = array();
		if ( isset( $settings['role_passwords'] ) && is_array( $settings['role_passwords'] ) ) {
			foreach ( $settings['role_passwords'] as $role => $value ) {
				if ( ! in_array( $role, $roles, true ) ) {
					continue;
				}
				$clean = sanitize_text_field( $value );
				if ( $clean !== '' ) {
					$role_passwords[ $role ] = $clean;
				}
			}
		}

		return array(
			'default_migrated_password' => isset( $settings['default_migrated_password'] ) ? sanitize_text_field( $settings['default_migrated_password'] ) : '',
			'role_passwords'            => $role_passwords,
			'require_password_reset'    => ! empty( $settings['require_password_reset'] ) ? 1 : 0,
		);
	}

	private static function get_migrated_role_counts() {
		global $wpdb;

		$cap_key = $wpdb->prefix . 'capabilities';
		$rows    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT caps.meta_value
				 FROM {$wpdb->usermeta} mig
				 INNER JOIN {$wpdb->usermeta} caps ON caps.user_id = mig.user_id
				 WHERE mig.meta_key = %s
				 AND mig.meta_value IN ('1','true')
				 AND caps.meta_key = %s",
				'spip_migrated',
				$cap_key
			)
		);

		$counts = array();
		foreach ( (array) $rows as $meta_value ) {
			$capabilities = maybe_unserialize( $meta_value );
			if ( ! is_array( $capabilities ) ) {
				continue;
			}
			foreach ( $capabilities as $role => $has_cap ) {
				if ( ! $has_cap ) {
					continue;
				}
				if ( ! isset( $counts[ $role ] ) ) {
					$counts[ $role ] = 0;
				}
				$counts[ $role ]++;
			}
		}

		return $counts;
	}
}
