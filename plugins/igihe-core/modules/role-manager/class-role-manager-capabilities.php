<?php
/**
 * Role Manager - Capabilities Page
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager_Capabilities {

	public static function init() {
		add_action( 'admin_post_igihe_role_manager_save_caps', array( __CLASS__, 'handle_save' ) );
	}

	public static function render_page() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$roles = wp_roles()->roles;
		$roles = is_array( $roles ) ? $roles : array();

		$selected = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		if ( ! $selected || ! isset( $roles[ $selected ] ) ) {
			$selected = self::get_default_role( $roles );
		}

		$role_obj = $selected ? get_role( $selected ) : null;
		$current_caps = $role_obj ? array_keys( $role_obj->capabilities ) : array();
		$core_role = $selected ? Role_Manager_Roles::get_core_roles() : array();
		$is_core = $selected && in_array( $selected, $core_role, true );
		$protected_caps = $is_core ? self::get_protected_caps() : array();

		$all_caps = self::get_all_caps( $roles );
		$groups = self::group_caps( $all_caps );

		?>
		<div class="wrap rm-wrap">
			<h1>Role Capabilities</h1>
			<p class="description">Assign capabilities to custom roles. Core roles are read-only for safety.</p>

			<div class="rm-card rm-full">
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="rm-inline-form">
					<input type="hidden" name="page" value="<?php echo esc_attr( Role_Manager::MENU_CAPS ); ?>">
					<label for="rm_role_select"><strong>Select Role</strong></label>
					<select name="role" id="rm_role_select" data-rm-role-select>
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

			<div class="rm-card rm-full">
				<?php if ( ! $selected ) : ?>
					<p>No roles available.</p>
				<?php else : ?>
					<?php if ( $is_core ) : ?>
						<p class="rm-warning">Core roles are locked for built-in capabilities. You can still grant custom capabilities.</p>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_role_manager_save_caps' ); ?>
						<input type="hidden" name="action" value="igihe_role_manager_save_caps">
						<input type="hidden" name="role_slug" value="<?php echo esc_attr( $selected ); ?>">

						<div class="rm-toolbar">
							<label for="rm_cap_search"><strong>Filter capabilities</strong></label>
							<input type="text" id="rm_cap_search" class="regular-text" placeholder="Search capabilities" data-rm-filter="caps">
						</div>

						<?php foreach ( $groups as $group_key => $group ) : ?>
							<?php if ( empty( $group['caps'] ) ) : ?>
								<?php continue; ?>
							<?php endif; ?>
							<div class="rm-cap-group" data-rm-group="<?php echo esc_attr( $group_key ); ?>">
								<div class="rm-cap-header">
									<h3><?php echo esc_html( $group['label'] ); ?></h3>
									<div class="rm-cap-actions">
										<button type="button" class="button button-secondary button-small" data-rm-toggle="on">Enable all</button>
										<button type="button" class="button button-secondary button-small" data-rm-toggle="off">Disable all</button>
									</div>
								</div>
								<div class="rm-cap-grid">
									<?php foreach ( $group['caps'] as $cap ) : ?>
										<?php
										$checked = in_array( $cap, $current_caps, true );
										$risk = self::get_risk_level( $cap );
										$disabled = $is_core && in_array( $cap, $protected_caps, true );
										?>
										<label class="rm-cap-item" data-rm-cap="<?php echo esc_attr( $cap ); ?>"<?php echo $risk ? ' data-risk="' . esc_attr( $risk ) . '"' : ''; ?>>
											<input type="checkbox" name="caps[]" value="<?php echo esc_attr( $cap ); ?>" <?php checked( $checked ); ?> <?php disabled( $disabled ); ?>>
											<span class="rm-cap-name"><?php echo esc_html( self::humanize_cap( $cap ) ); ?></span>
											<span class="rm-cap-key"><code><?php echo esc_html( $cap ); ?></code></span>
											<?php if ( $risk ) : ?>
												<span class="rm-cap-risk rm-risk-<?php echo esc_attr( $risk ); ?>"><?php echo esc_html( ucfirst( $risk ) ); ?> risk</span>
											<?php endif; ?>
										</label>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endforeach; ?>

						<div class="rm-high-risk" data-rm-high-risk>
							<p><strong>High-risk capabilities</strong> require confirmation before saving.</p>
							<label>
								<input type="checkbox" name="confirm_high_risk" value="1">
								I understand the risk of granting high-privilege capabilities.
							</label>
							<label>
								Type <strong>CONFIRM</strong>:
								<input type="text" name="confirm_text" class="regular-text">
							</label>
						</div>

						<p>
							<button type="submit" class="button button-primary">Save Capabilities</button>
						</p>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	public static function handle_save() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_save_caps' );

		$slug = isset( $_POST['role_slug'] ) ? sanitize_key( wp_unslash( $_POST['role_slug'] ) ) : '';
		if ( ! $slug ) {
			self::redirect_with_error( 'missing_role' );
		}

		$role_obj = get_role( $slug );
		if ( ! $role_obj ) {
			self::redirect_with_error( 'invalid_role' );
		}

		$caps = isset( $_POST['caps'] ) ? (array) wp_unslash( $_POST['caps'] ) : array();
		$caps = array_values( array_unique( array_map( 'sanitize_key', $caps ) ) );

		$is_core = in_array( $slug, Role_Manager_Roles::get_core_roles(), true );
		$protected_caps = $is_core ? self::get_protected_caps() : array();
		$effective_caps = $is_core ? array_diff( $caps, $protected_caps ) : $caps;

		$high_risk = array_intersect( $effective_caps, self::get_high_risk_caps() );
		if ( ! empty( $high_risk ) ) {
			$confirm = isset( $_POST['confirm_high_risk'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_high_risk'] ) ) : '';
			$confirm_text = isset( $_POST['confirm_text'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm_text'] ) ) : '';
			if ( '1' !== $confirm || 'CONFIRM' !== strtoupper( trim( $confirm_text ) ) ) {
				self::redirect_with_error( 'high_risk_confirm', $slug );
			}
		}

		$all_caps = self::get_all_caps( wp_roles()->roles );
		$cap_pool = array_unique( array_merge( $all_caps, array_keys( $role_obj->capabilities ) ) );

		$final_caps = $caps;
		if ( $is_core && $protected_caps ) {
			$current_caps = array_keys( $role_obj->capabilities );
			$protected_current = array_intersect( $current_caps, $protected_caps );
			$final_caps = array_values( array_unique( array_merge( $protected_current, $effective_caps ) ) );
		}

		if ( ! self::can_remove_manage_options( $slug, $final_caps ) ) {
			self::redirect_with_error( 'lockout_blocked', $slug );
		}

		foreach ( $cap_pool as $cap ) {
			if ( $is_core && in_array( $cap, $protected_caps, true ) ) {
				$should_have = isset( $role_obj->capabilities[ $cap ] ) && $role_obj->capabilities[ $cap ];
			} else {
				$should_have = in_array( $cap, $final_caps, true );
			}

			if ( $should_have ) {
				$role_obj->add_cap( $cap );
			} else {
				$role_obj->remove_cap( $cap );
			}
		}

		Role_Manager_Audit::log(
			'caps_saved',
			sprintf( 'Capabilities updated for %s. Total caps: %d.', $slug, count( $caps ) ),
			array( 'role' => $slug )
		);

		self::redirect_with_notice( 'caps_saved', $slug );
	}

	private static function redirect_with_notice( $notice, $role ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_CAPS );
		$url = add_query_arg( array( 'rm_notice' => $notice, 'role' => $role ), $url );
		wp_safe_redirect( $url );
		exit;
	}

	private static function redirect_with_error( $error, $role = '' ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_CAPS );
		$args = array( 'rm_error' => $error );
		if ( $role ) {
			$args['role'] = $role;
		}
		$url = add_query_arg( $args, $url );
		wp_safe_redirect( $url );
		exit;
	}

	public static function get_default_role( $roles ) {
		foreach ( $roles as $slug => $data ) {
			if ( ! in_array( $slug, Role_Manager_Roles::get_core_roles(), true ) ) {
				return $slug;
			}
		}
		$keys = array_keys( $roles );
		return $keys ? $keys[0] : '';
	}

	private static function get_all_caps( $roles ) {
		$caps = array();
		$roles = is_array( $roles ) ? $roles : array();
		foreach ( $roles as $role ) {
			if ( isset( $role['capabilities'] ) ) {
				$caps = array_merge( $caps, array_keys( $role['capabilities'] ) );
			}
		}

		$ptype_caps = self::get_caps_from_post_types();
		$tax_caps = self::get_caps_from_taxonomies();
		$caps = array_merge( $caps, $ptype_caps, $tax_caps );

		$core_caps = array(
			'read',
			'edit_posts',
			'edit_others_posts',
			'edit_published_posts',
			'edit_private_posts',
			'publish_posts',
			'delete_posts',
			'delete_others_posts',
			'delete_published_posts',
			'delete_private_posts',
			'read_private_posts',
			'edit_pages',
			'edit_others_pages',
			'edit_published_pages',
			'edit_private_pages',
			'publish_pages',
			'delete_pages',
			'delete_others_pages',
			'delete_published_pages',
			'delete_private_pages',
			'read_private_pages',
			'upload_files',
			'edit_files',
			'moderate_comments',
			'manage_categories',
			'manage_options',
			'manage_links',
			'manage_privacy_options',
			'list_users',
			'create_users',
			'edit_users',
			'delete_users',
			'promote_users',
			'remove_users',
			'install_plugins',
			'activate_plugins',
			'edit_plugins',
			'delete_plugins',
			'update_plugins',
			'install_themes',
			'edit_themes',
			'delete_themes',
			'update_themes',
			'switch_themes',
			'unfiltered_upload',
			'unfiltered_html',
			'export',
			'import',
		);

		$caps = array_unique( array_merge( $caps, $core_caps ) );
		sort( $caps );

		return $caps;
	}

	private static function group_caps( $caps ) {
		$map = array(
			'general' => array(
				'label' => 'General',
				'caps' => array(
				'read',
				),
			),
			'posts' => array(
				'label' => 'Posts',
				'caps' => array(
				'edit_posts',
				'edit_others_posts',
				'edit_published_posts',
				'edit_private_posts',
				'publish_posts',
				'delete_posts',
				'delete_others_posts',
				'delete_published_posts',
				'delete_private_posts',
				'read_private_posts',
				),
			),
			'pages' => array(
				'label' => 'Pages',
				'caps' => array(
				'edit_pages',
				'edit_others_pages',
				'edit_published_pages',
				'edit_private_pages',
				'publish_pages',
				'delete_pages',
				'delete_others_pages',
				'delete_published_pages',
				'delete_private_pages',
				'read_private_pages',
				),
			),
			'media' => array(
				'label' => 'Media',
				'caps' => array(
				'upload_files',
				'edit_files',
				'edit_attachments',
				'delete_attachments',
				'unfiltered_upload',
				),
			),
			'comments' => array(
				'label' => 'Comments',
				'caps' => array(
				'moderate_comments',
				),
			),
			'users' => array(
				'label' => 'Users',
				'caps' => array(
				'list_users',
				'create_users',
				'edit_users',
				'delete_users',
				'promote_users',
				'remove_users',
				),
			),
			'themes_plugins' => array(
				'label' => 'Themes & Plugins',
				'caps' => array(
				'install_plugins',
				'activate_plugins',
				'edit_plugins',
				'delete_plugins',
				'update_plugins',
				'install_themes',
				'edit_themes',
				'delete_themes',
				'update_themes',
				'switch_themes',
				'customize',
				),
			),
			'settings' => array(
				'label' => 'Settings',
				'caps' => array(
				'manage_options',
				'manage_categories',
				'manage_links',
				'manage_privacy_options',
				),
			),
			'tools' => array(
				'label' => 'Tools',
				'caps' => array(
				'export',
				'import',
				),
			),
		);

		$assigned = array();
		$groups = array();
		foreach ( $map as $key => $info ) {
			$group_caps = array_values( array_intersect( $caps, $info['caps'] ) );
			$assigned = array_merge( $assigned, $group_caps );
			$groups[ $key ] = array(
				'label' => $info['label'],
				'caps' => $group_caps,
			);
		}

		$post_types = get_post_types( array( '_builtin' => false ), 'objects' );
		foreach ( $post_types as $post_type ) {
			if ( empty( $post_type->cap ) ) {
				continue;
			}
			$pt_caps = array_values( array_unique( (array) $post_type->cap ) );
			$pt_caps = array_values( array_intersect( $caps, $pt_caps ) );
			$pt_caps = array_values( array_diff( $pt_caps, $assigned ) );
			if ( empty( $pt_caps ) ) {
				continue;
			}
			sort( $pt_caps );
			$label = isset( $post_type->labels->singular_name ) ? $post_type->labels->singular_name : $post_type->label;
			$groups[ 'post_type_' . $post_type->name ] = array(
				'label' => 'Post Type: ' . $label,
				'caps' => $pt_caps,
			);
			$assigned = array_merge( $assigned, $pt_caps );
		}

		$taxonomies = get_taxonomies( array( '_builtin' => false ), 'objects' );
		foreach ( $taxonomies as $taxonomy ) {
			if ( empty( $taxonomy->cap ) ) {
				continue;
			}
			$tax_caps = array_values( array_unique( (array) $taxonomy->cap ) );
			$tax_caps = array_values( array_intersect( $caps, $tax_caps ) );
			$tax_caps = array_values( array_diff( $tax_caps, $assigned ) );
			if ( empty( $tax_caps ) ) {
				continue;
			}
			sort( $tax_caps );
			$label = isset( $taxonomy->labels->singular_name ) ? $taxonomy->labels->singular_name : $taxonomy->label;
			$groups[ 'taxonomy_' . $taxonomy->name ] = array(
				'label' => 'Taxonomy: ' . $label,
				'caps' => $tax_caps,
			);
			$assigned = array_merge( $assigned, $tax_caps );
		}

		$custom = array_values( array_diff( $caps, $assigned ) );
		$groups['custom'] = array(
			'label' => 'Custom',
			'caps' => $custom,
		);

		return $groups;
	}

	private static function humanize_cap( $cap ) {
		$cap = str_replace( '_', ' ', $cap );
		return ucwords( $cap );
	}

	private static function get_risk_level( $cap ) {
		if ( in_array( $cap, self::get_high_risk_caps(), true ) ) {
			return 'high';
		}

		return '';
	}

	private static function get_high_risk_caps() {
		return array(
			'manage_options',
			'edit_users',
			'delete_users',
			'create_users',
			'promote_users',
			'install_plugins',
			'delete_plugins',
			'edit_plugins',
			'update_plugins',
			'install_themes',
			'delete_themes',
			'edit_themes',
			'update_themes',
			'switch_themes',
			'unfiltered_upload',
			'unfiltered_html',
		);
	}

	private static function get_protected_caps() {
		$protected = array();
		$post_types = get_post_types( array( '_builtin' => true ), 'objects' );
		foreach ( $post_types as $post_type ) {
			if ( empty( $post_type->cap ) ) {
				continue;
			}
			foreach ( (array) $post_type->cap as $cap ) {
				if ( $cap ) {
					$protected[] = $cap;
				}
			}
		}

		$taxonomies = get_taxonomies( array( '_builtin' => true ), 'objects' );
		foreach ( $taxonomies as $taxonomy ) {
			if ( empty( $taxonomy->cap ) ) {
				continue;
			}
			foreach ( (array) $taxonomy->cap as $cap ) {
				if ( $cap ) {
					$protected[] = $cap;
				}
			}
		}

		$core_caps = array(
			'read',
			'edit_posts',
			'edit_others_posts',
			'edit_published_posts',
			'edit_private_posts',
			'publish_posts',
			'delete_posts',
			'delete_others_posts',
			'delete_published_posts',
			'delete_private_posts',
			'read_private_posts',
			'edit_pages',
			'edit_others_pages',
			'edit_published_pages',
			'edit_private_pages',
			'publish_pages',
			'delete_pages',
			'delete_others_pages',
			'delete_published_pages',
			'delete_private_pages',
			'read_private_pages',
			'upload_files',
			'edit_files',
			'moderate_comments',
			'manage_categories',
			'manage_options',
			'manage_links',
			'manage_privacy_options',
			'list_users',
			'create_users',
			'edit_users',
			'delete_users',
			'promote_users',
			'remove_users',
			'install_plugins',
			'activate_plugins',
			'edit_plugins',
			'delete_plugins',
			'update_plugins',
			'install_themes',
			'edit_themes',
			'delete_themes',
			'update_themes',
			'switch_themes',
			'unfiltered_upload',
			'unfiltered_html',
			'export',
			'import',
		);

		$protected = array_merge( $protected, $core_caps );
		$protected = array_values( array_unique( array_filter( $protected ) ) );
		sort( $protected );

		return $protected;
	}

	private static function get_caps_from_post_types() {
		$caps = array();
		$post_types = get_post_types( array(), 'objects' );
		foreach ( $post_types as $post_type ) {
			if ( empty( $post_type->cap ) ) {
				continue;
			}
			foreach ( (array) $post_type->cap as $cap ) {
				if ( $cap ) {
					$caps[] = $cap;
				}
			}
		}

		return $caps;
	}

	private static function get_caps_from_taxonomies() {
		$caps = array();
		$taxonomies = get_taxonomies( array(), 'objects' );
		foreach ( $taxonomies as $taxonomy ) {
			if ( empty( $taxonomy->cap ) ) {
				continue;
			}
			foreach ( (array) $taxonomy->cap as $cap ) {
				if ( $cap ) {
					$caps[] = $cap;
				}
			}
		}

		return $caps;
	}

	private static function can_remove_manage_options( $role_slug, $new_caps ) {
		$roles = wp_roles()->roles;
		$roles = is_array( $roles ) ? $roles : array();
		$manage_roles = array();

		foreach ( $roles as $slug => $data ) {
			$caps = isset( $data['capabilities'] ) ? (array) $data['capabilities'] : array();
			if ( $slug === $role_slug ) {
				$has_manage = in_array( 'manage_options', $new_caps, true );
			} else {
				$has_manage = isset( $caps['manage_options'] ) && $caps['manage_options'];
			}

			if ( $has_manage ) {
				$manage_roles[] = $slug;
			}
		}

		if ( empty( $manage_roles ) ) {
			return false;
		}

		$current_user = wp_get_current_user();
		if ( $current_user && in_array( $role_slug, (array) $current_user->roles, true ) ) {
			$still_has = false;
			foreach ( (array) $current_user->roles as $user_role ) {
				if ( $user_role === $role_slug ) {
					$still_has = $still_has || in_array( 'manage_options', $new_caps, true );
				} else {
					$role_obj = get_role( $user_role );
					if ( $role_obj && isset( $role_obj->capabilities['manage_options'] ) && $role_obj->capabilities['manage_options'] ) {
						$still_has = true;
					}
				}
			}

			if ( ! $still_has ) {
				return false;
			}
		}

		return true;
	}
}
