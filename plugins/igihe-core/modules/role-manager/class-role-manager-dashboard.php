<?php
/**
 * Role Manager - Dashboard Page
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager_Dashboard {

	const OPTION_KEY = 'igihe_role_manager_dashboard';

	public static function init() {
		add_action( 'admin_post_igihe_role_manager_save_dashboard', array( __CLASS__, 'handle_save' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'apply_dashboard_widgets' ), 100 );
		add_action( 'admin_menu', array( __CLASS__, 'apply_menu_visibility' ), 999 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'apply_admin_bar_visibility' ), 999 );
	}

	public static function render_page() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$roles = wp_roles()->roles;
		$roles = is_array( $roles ) ? $roles : array();
		$selected = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		if ( ! $selected || ! isset( $roles[ $selected ] ) ) {
			$selected = Role_Manager_Capabilities::get_default_role( $roles );
		}

		$settings = self::get_settings();
		$role_settings = isset( $settings['roles'][ $selected ] ) ? $settings['roles'][ $selected ] : array();

		$hidden_widgets = isset( $role_settings['hidden_widgets'] ) ? (array) $role_settings['hidden_widgets'] : array();
		$hidden_menus = isset( $role_settings['hidden_menus'] ) ? (array) $role_settings['hidden_menus'] : array();
		$hidden_submenus = isset( $role_settings['hidden_submenus'] ) ? (array) $role_settings['hidden_submenus'] : array();
		$hidden_admin_bar = isset( $role_settings['hidden_admin_bar'] ) ? (array) $role_settings['hidden_admin_bar'] : array();

		$widgets = self::get_dashboard_widgets();
		$menus = self::get_admin_menus();
		$admin_bar_nodes = self::get_admin_bar_nodes();

		?>
		<div class="wrap rm-wrap">
			<h1>Role Dashboards</h1>
			<p class="description">Control dashboard widgets and menu visibility per role. This hides UI items but does not grant permissions.</p>

			<div class="rm-card rm-full">
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="rm-inline-form">
					<input type="hidden" name="page" value="<?php echo esc_attr( Role_Manager::MENU_DASH ); ?>">
					<label for="rm_dash_role"><strong>Select Role</strong></label>
					<select name="role" id="rm_dash_role" data-rm-role-select>
						<?php foreach ( $roles as $slug => $data ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $selected, $slug ); ?>>
								<?php echo esc_html( $data['name'] ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<noscript>
						<button type="submit" class="button">Load</button>
					</noscript>
				</form>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'igihe_role_manager_save_dashboard' ); ?>
				<input type="hidden" name="action" value="igihe_role_manager_save_dashboard">
				<input type="hidden" name="role_slug" value="<?php echo esc_attr( $selected ); ?>">

				<div class="rm-grid">
					<div class="rm-card">
						<h2>Dashboard Widgets</h2>
						<table class="widefat striped rm-table">
							<thead>
								<tr>
									<th>Widget</th>
									<th>Hidden</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $widgets as $id => $title ) : ?>
									<tr>
										<td><?php echo esc_html( $title ); ?></td>
										<td>
											<label>
												<input type="checkbox" name="hidden_widgets[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $hidden_widgets, true ) ); ?>>
												Hide
											</label>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>

					<div class="rm-card">
						<h2>Admin Menu</h2>
						<table class="widefat striped rm-table">
							<thead>
								<tr>
									<th>Menu Item</th>
									<th>Hidden</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $menus as $menu ) : ?>
										<tr>
											<td><strong><?php echo esc_html( $menu['title'] ); ?></strong></td>
											<td>
												<label>
													<input
														type="checkbox"
														name="hidden_menus[]"
														value="<?php echo esc_attr( $menu['slug'] ); ?>"
														data-rm-menu-parent="<?php echo esc_attr( $menu['slug'] ); ?>"
														class="rm-menu-parent-toggle"
														<?php checked( in_array( $menu['slug'], $hidden_menus, true ) ); ?>
													>
													Hide
												</label>
											</td>
										</tr>
									<?php if ( ! empty( $menu['submenus'] ) ) : ?>
										<?php foreach ( $menu['submenus'] as $submenu_slug => $submenu_title ) : ?>
											<?php
											$submenu_hidden = isset( $hidden_submenus[ $menu['slug'] ] ) && in_array( $submenu_slug, (array) $hidden_submenus[ $menu['slug'] ], true );
											?>
											<tr class="rm-submenu">
												<td><?php echo esc_html( $submenu_title ); ?></td>
													<td>
														<label>
															<input
																type="checkbox"
																name="hidden_submenus[<?php echo esc_attr( $menu['slug'] ); ?>][]"
																value="<?php echo esc_attr( $submenu_slug ); ?>"
																data-rm-menu-child="<?php echo esc_attr( $menu['slug'] ); ?>"
																class="rm-menu-child-toggle"
																<?php checked( $submenu_hidden ); ?>
															>
															Hide
														</label>
													</td>
												</tr>
										<?php endforeach; ?>
									<?php endif; ?>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>

				<div class="rm-card rm-full">
					<h2>Admin Bar</h2>
					<div class="rm-cap-grid">
						<?php foreach ( $admin_bar_nodes as $id => $label ) : ?>
							<label class="rm-cap-item">
								<input type="checkbox" name="hidden_admin_bar[]" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $hidden_admin_bar, true ) ); ?>>
								<span class="rm-cap-name"><?php echo esc_html( $label ); ?></span>
								<span class="rm-cap-key"><code><?php echo esc_html( $id ); ?></code></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>

				<p>
					<button type="submit" class="button button-primary">Save Dashboard Settings</button>
				</p>
			</form>
		</div>
		<?php
	}

	public static function handle_save() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_save_dashboard' );

		$slug = isset( $_POST['role_slug'] ) ? sanitize_key( wp_unslash( $_POST['role_slug'] ) ) : '';
		if ( ! $slug ) {
			self::redirect_with_error( 'missing_role' );
		}
		if ( ! get_role( $slug ) ) {
			self::redirect_with_error( 'invalid_role' );
		}

		$hidden_widgets = isset( $_POST['hidden_widgets'] ) ? (array) wp_unslash( $_POST['hidden_widgets'] ) : array();
		$hidden_menus = isset( $_POST['hidden_menus'] ) ? (array) wp_unslash( $_POST['hidden_menus'] ) : array();
		$hidden_submenus = isset( $_POST['hidden_submenus'] ) ? (array) wp_unslash( $_POST['hidden_submenus'] ) : array();
		$hidden_admin_bar = isset( $_POST['hidden_admin_bar'] ) ? (array) wp_unslash( $_POST['hidden_admin_bar'] ) : array();

		$hidden_widgets = array_values( array_unique( array_map( 'sanitize_key', $hidden_widgets ) ) );
		$hidden_menus = array_values( array_unique( array_map( 'sanitize_text_field', $hidden_menus ) ) );
		$hidden_admin_bar = array_values( array_unique( array_map( 'sanitize_key', $hidden_admin_bar ) ) );

		$clean_submenus = array();
		foreach ( $hidden_submenus as $parent => $subs ) {
			$parent = sanitize_text_field( $parent );
			$subs = array_values( array_unique( array_map( 'sanitize_text_field', (array) $subs ) ) );
			if ( $subs ) {
				$clean_submenus[ $parent ] = $subs;
			}
		}

		$settings = self::get_settings();
		if ( ! isset( $settings['roles'] ) || ! is_array( $settings['roles'] ) ) {
			$settings['roles'] = array();
		}

		$settings['roles'][ $slug ] = array(
			'hidden_widgets' => $hidden_widgets,
			'hidden_menus' => $hidden_menus,
			'hidden_submenus' => $clean_submenus,
			'hidden_admin_bar' => $hidden_admin_bar,
		);

		update_option( self::OPTION_KEY, $settings );

		Role_Manager_Audit::log( 'dash_saved', sprintf( 'Dashboard settings updated for %s.', $slug ) );
		self::redirect_with_notice( 'dash_saved', $slug );
	}

	public static function apply_dashboard_widgets() {
		$config = self::get_config_for_current_user();
		if ( empty( $config['hidden_widgets'] ) ) {
			return;
		}

		$contexts = array( 'normal', 'side', 'column3', 'column4' );
		foreach ( $config['hidden_widgets'] as $id ) {
			foreach ( $contexts as $context ) {
				remove_meta_box( $id, 'dashboard', $context );
			}
		}
	}

	public static function apply_menu_visibility() {
		if ( isset( $_GET['page'] ) ) {
			$page = sanitize_key( wp_unslash( $_GET['page'] ) );
			if ( in_array( $page, array( Role_Manager::MENU_ROLES, Role_Manager::MENU_CAPS, Role_Manager::MENU_DASH ), true ) ) {
				return;
			}
		}

		$config = self::get_config_for_current_user();
		if ( empty( $config['hidden_menus'] ) && empty( $config['hidden_submenus'] ) ) {
			return;
		}

		foreach ( $config['hidden_menus'] as $slug ) {
			remove_menu_page( $slug );
		}

		foreach ( $config['hidden_submenus'] as $parent => $subs ) {
			foreach ( (array) $subs as $submenu_slug ) {
				remove_submenu_page( $parent, $submenu_slug );
			}
		}
	}

	public static function apply_admin_bar_visibility( $wp_admin_bar ) {
		if ( ! $wp_admin_bar || ! is_admin_bar_showing() ) {
			return;
		}

		$config = self::get_config_for_current_user();
		if ( empty( $config['hidden_admin_bar'] ) ) {
			return;
		}

		foreach ( $config['hidden_admin_bar'] as $id ) {
			$wp_admin_bar->remove_node( $id );
		}
	}

	private static function get_settings() {
		$settings = get_option( self::OPTION_KEY, array() );
		return is_array( $settings ) ? $settings : array();
	}

	private static function get_config_for_current_user() {
		$user = wp_get_current_user();
		$roles = is_array( $user->roles ) ? $user->roles : array();
		return self::merge_role_configs( $roles );
	}

	private static function merge_role_configs( $roles ) {
		$settings = self::get_settings();
		$merged = array(
			'hidden_widgets' => array(),
			'hidden_menus' => array(),
			'hidden_submenus' => array(),
			'hidden_admin_bar' => array(),
		);

		foreach ( $roles as $role ) {
			if ( ! isset( $settings['roles'][ $role ] ) ) {
				continue;
			}
			$config = $settings['roles'][ $role ];
			$merged['hidden_widgets'] = array_unique( array_merge( $merged['hidden_widgets'], isset( $config['hidden_widgets'] ) ? (array) $config['hidden_widgets'] : array() ) );
			$merged['hidden_menus'] = array_unique( array_merge( $merged['hidden_menus'], isset( $config['hidden_menus'] ) ? (array) $config['hidden_menus'] : array() ) );
			$merged['hidden_admin_bar'] = array_unique( array_merge( $merged['hidden_admin_bar'], isset( $config['hidden_admin_bar'] ) ? (array) $config['hidden_admin_bar'] : array() ) );

			if ( isset( $config['hidden_submenus'] ) && is_array( $config['hidden_submenus'] ) ) {
				foreach ( $config['hidden_submenus'] as $parent => $subs ) {
					if ( ! isset( $merged['hidden_submenus'][ $parent ] ) ) {
						$merged['hidden_submenus'][ $parent ] = array();
					}
					$merged['hidden_submenus'][ $parent ] = array_unique( array_merge( $merged['hidden_submenus'][ $parent ], (array) $subs ) );
				}
			}
		}

		return $merged;
	}

	private static function get_dashboard_widgets() {
		if ( ! function_exists( 'wp_add_dashboard_widget' ) ) {
			require_once ABSPATH . 'wp-admin/includes/dashboard.php';
		}

		global $wp_meta_boxes;
		if ( empty( $wp_meta_boxes['dashboard'] ) && function_exists( 'wp_add_dashboard_widget' ) ) {
			remove_action( 'wp_dashboard_setup', array( __CLASS__, 'apply_dashboard_widgets' ), 100 );
			do_action( 'wp_dashboard_setup' );
			add_action( 'wp_dashboard_setup', array( __CLASS__, 'apply_dashboard_widgets' ), 100 );
		}
		$widgets = array();
		if ( isset( $wp_meta_boxes['dashboard'] ) && is_array( $wp_meta_boxes['dashboard'] ) ) {
			foreach ( $wp_meta_boxes['dashboard'] as $contexts ) {
				foreach ( $contexts as $priorities ) {
					foreach ( $priorities as $id => $box ) {
						if ( isset( $box['title'] ) ) {
							$widgets[ $id ] = wp_strip_all_tags( $box['title'] );
						}
					}
				}
			}
		}

		if ( empty( $widgets ) ) {
			$widgets = array(
				'dashboard_right_now' => 'At a Glance',
				'dashboard_activity' => 'Activity',
				'dashboard_quick_press' => 'Quick Draft',
				'dashboard_primary' => 'WordPress Events and News',
				'dashboard_site_health' => 'Site Health',
			);
		}

		return $widgets;
	}

	private static function get_admin_menus() {
		global $menu, $submenu;
		$menus = array();

		if ( ! is_array( $menu ) ) {
			return $menus;
		}

		foreach ( $menu as $item ) {
			if ( empty( $item[0] ) || empty( $item[2] ) ) {
				continue;
			}
			if ( isset( $item[4] ) && strpos( $item[4], 'wp-menu-separator' ) !== false ) {
				continue;
			}

			$slug = $item[2];
			$title = wp_strip_all_tags( $item[0] );
			$menu_entry = array(
				'slug' => $slug,
				'title' => $title,
				'submenus' => array(),
			);

			if ( isset( $submenu[ $slug ] ) && is_array( $submenu[ $slug ] ) ) {
				foreach ( $submenu[ $slug ] as $sub ) {
					if ( empty( $sub[2] ) || empty( $sub[0] ) ) {
						continue;
					}
					$menu_entry['submenus'][ $sub[2] ] = wp_strip_all_tags( $sub[0] );
				}
			}

			$menus[] = $menu_entry;
		}

		return $menus;
	}

	private static function get_admin_bar_nodes() {
		return array(
			'wp-logo' => 'WordPress Logo',
			'site-name' => 'Site Name',
			'updates' => 'Updates',
			'comments' => 'Comments',
			'new-content' => 'New Content',
			'edit' => 'Edit',
			'customize' => 'Customize',
			'my-account' => 'My Account',
		);
	}

	private static function redirect_with_notice( $notice, $role ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_DASH );
		$url = add_query_arg( array( 'rm_notice' => $notice, 'role' => $role ), $url );
		wp_safe_redirect( $url );
		exit;
	}

	private static function redirect_with_error( $error ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_DASH );
		$url = add_query_arg( 'rm_error', $error, $url );
		wp_safe_redirect( $url );
		exit;
	}
}
