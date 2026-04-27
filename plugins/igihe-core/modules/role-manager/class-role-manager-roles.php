<?php
/**
 * Role Manager - Roles Page
 *
 * @package Igihe_Core_V3
 * @subpackage Modules
 */

namespace Igihe_Core_V3\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Role_Manager_Roles {

	const CUSTOM_ROLES_OPTION = 'igihe_role_manager_custom_roles';

	public static function init() {
		add_action( 'admin_post_igihe_role_manager_create_role', array( __CLASS__, 'handle_create_role' ) );
		add_action( 'admin_post_igihe_role_manager_update_role', array( __CLASS__, 'handle_update_role' ) );
		add_action( 'admin_post_igihe_role_manager_delete_role', array( __CLASS__, 'handle_delete_role' ) );
	}

	public static function render_page() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'igihe-core' ) );
		}

		$roles = wp_roles()->roles;
		$roles = is_array( $roles ) ? $roles : array();
		$custom_roles = self::get_custom_roles();
		$role_counts = count_users();
		$role_counts = isset( $role_counts['avail_roles'] ) ? $role_counts['avail_roles'] : array();
		$log_entries = Role_Manager_Audit::get_log( 10 );
		$backups = Role_Manager_Audit::get_backups();
		$pending_roles = Role_Manager_Rules::get_pending_review_roles();

		$eligible_roles = array_filter( $roles, function( $role ) {
			$caps = isset( $role['capabilities'] ) ? (array) $role['capabilities'] : array();
			return ! empty( $caps['edit_posts'] ) || ! empty( $caps['edit_others_posts'] );
		} );

		$selected = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		if ( ! $selected || ! isset( $roles[ $selected ] ) ) {
			$keys = array_keys( $roles );
			$selected = $keys ? $keys[0] : '';
		}

		$clone_default = isset( $_GET['clone'] ) ? sanitize_key( wp_unslash( $_GET['clone'] ) ) : '';
		if ( $clone_default && ! isset( $roles[ $clone_default ] ) ) {
			$clone_default = '';
		}

		$selected_data = $selected && isset( $roles[ $selected ] ) ? $roles[ $selected ] : array();
		$selected_name = isset( $selected_data['name'] ) ? $selected_data['name'] : '';
		$selected_type = self::get_role_type( $selected, $custom_roles );
		$selected_count = isset( $role_counts[ $selected ] ) ? (int) $role_counts[ $selected ] : 0;
		$selected_can_edit = $selected && 'core' !== $selected_type;
		$selected_can_delete = $selected && self::can_delete_role( $selected, $custom_roles, $role_counts );

		uasort( $roles, function( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );

		?>
		<div class="wrap rm-wrap">
			<h1>Role Manager</h1>
			<p class="description">Create and manage custom user roles. Core roles are read-only for safety.</p>

			<div class="rm-grid">
				<div class="rm-card">
					<h2>Existing Roles</h2>
					<table class="widefat striped rm-table">
						<thead>
							<tr>
								<th>Name</th>
								<th>Slug</th>
								<th>Users</th>
								<th>Type</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
						<?php if ( empty( $roles ) ) : ?>
							<tr>
								<td colspan="5">No roles found.</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $roles as $slug => $data ) : ?>
								<?php
								$type = self::get_role_type( $slug, $custom_roles );
								$count = isset( $role_counts[ $slug ] ) ? (int) $role_counts[ $slug ] : 0;
								?>
								<tr>
									<td><?php echo esc_html( $data['name'] ); ?></td>
									<td><code><?php echo esc_html( $slug ); ?></code></td>
									<td><?php echo esc_html( (string) $count ); ?></td>
									<td><?php echo esc_html( ucfirst( $type ) ); ?></td>
									<td class="rm-actions">
										<a href="<?php echo esc_url( add_query_arg( array( 'page' => Role_Manager::MENU_ROLES, 'role' => $slug ), admin_url( 'admin.php' ) ) ); ?>">Edit</a>
										<span class="rm-sep">|</span>
										<a href="<?php echo esc_url( add_query_arg( array( 'page' => Role_Manager::MENU_ROLES, 'clone' => $slug ), admin_url( 'admin.php' ) ) ); ?>">Clone</a>
										<?php if ( self::can_delete_role( $slug, $custom_roles, $role_counts ) ) : ?>
											<span class="rm-sep">|</span>
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=igihe_role_manager_delete_role&role=' . $slug ), 'igihe_role_manager_delete_role' ) ); ?>" class="rm-danger" data-confirm="<?php esc_attr_e( 'Delete this role? This cannot be undone.', 'igihe-core' ); ?>">Delete</a>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
						</tbody>
					</table>
				</div>

				<div class="rm-card">
					<h2>Create Role</h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_role_manager_create_role' ); ?>
						<input type="hidden" name="action" value="igihe_role_manager_create_role">

						<table class="form-table">
							<tr>
								<th scope="row"><label for="rm_role_name">Role Name</label></th>
								<td><input name="role_name" id="rm_role_name" type="text" class="regular-text" required></td>
							</tr>
							<tr>
								<th scope="row"><label for="rm_role_slug">Role Slug</label></th>
								<td>
									<input name="role_slug" id="rm_role_slug" type="text" class="regular-text" placeholder="e.g. content_editor">
									<p class="description">Leave blank to auto-generate from the role name.</p>
								</td>
							</tr>
							<tr>
								<th scope="row"><label for="rm_role_clone">Clone Capabilities From</label></th>
								<td>
									<select name="clone_role" id="rm_role_clone">
										<option value="">None (minimal)</option>
										<?php foreach ( $roles as $slug => $data ) : ?>
											<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $clone_default, $slug ); ?>>
												<?php echo esc_html( $data['name'] ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="description">Cloning is the safest way to start from an existing role.</p>
								</td>
							</tr>
						</table>

						<p>
							<button type="submit" class="button button-primary">Create Role</button>
						</p>
					</form>
				</div>
			</div>

			<div class="rm-grid rm-grid-secondary">
				<div class="rm-card">
					<h2>Additional User Rules</h2>
					<p class="description">For selected roles, publishing a post will be converted to “Pending Review”. Editors can review and publish.</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'igihe_role_manager_save_rules' ); ?>
						<input type="hidden" name="action" value="igihe_role_manager_save_rules">

						<div class="rm-rule-list">
							<?php foreach ( $eligible_roles as $slug => $data ) : ?>
								<label class="rm-rule-item">
									<input type="checkbox" name="pending_review_roles[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $pending_roles, true ) ); ?>>
									<span><?php echo esc_html( $data['name'] ); ?></span>
									<code><?php echo esc_html( $slug ); ?></code>
								</label>
							<?php endforeach; ?>
						</div>

						<p class="description">Applies to the “Posts” post type only.</p>

						<p>
							<button type="submit" class="button button-primary">Save Rules</button>
						</p>
					</form>
				</div>

				<div class="rm-card">
					<h2>Restore Points</h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rm-inline-form rm-backup-form">
						<?php wp_nonce_field( 'igihe_role_manager_create_backup' ); ?>
						<input type="hidden" name="action" value="igihe_role_manager_create_backup">
						<input type="text" name="backup_label" class="regular-text" placeholder="Optional label">
						<button type="submit" class="button">Create Restore Point</button>
					</form>

					<table class="widefat striped rm-table">
						<thead>
							<tr>
								<th>Created</th>
								<th>Label</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $backups ) ) : ?>
								<tr>
									<td colspan="3">No restore points yet.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( array_reverse( $backups ) as $backup ) : ?>
									<tr>
										<td><?php echo esc_html( $backup['created'] ); ?></td>
										<td><?php echo esc_html( $backup['label'] ? $backup['label'] : '—' ); ?></td>
										<td>
											<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
											      data-confirm="<?php esc_attr_e( 'Restore this snapshot? This will update role capabilities and dashboard settings.', 'igihe-core' ); ?>">
												<?php wp_nonce_field( 'igihe_role_manager_restore_backup' ); ?>
												<input type="hidden" name="action" value="igihe_role_manager_restore_backup">
												<input type="hidden" name="backup_id" value="<?php echo esc_attr( $backup['id'] ); ?>">
												<button type="submit" class="button">Restore</button>
											</form>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>

				<div class="rm-card">
					<h2>Recent Changes</h2>
					<table class="widefat striped rm-table">
						<thead>
							<tr>
								<th>Time</th>
								<th>User</th>
								<th>Action</th>
								<th>Details</th>
							</tr>
						</thead>
						<tbody>
							<?php if ( empty( $log_entries ) ) : ?>
								<tr>
									<td colspan="4">No activity yet.</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $log_entries as $entry ) : ?>
									<tr>
										<td><?php echo esc_html( $entry['time'] ); ?></td>
										<td><?php echo esc_html( $entry['user'] ); ?></td>
										<td><?php echo esc_html( $entry['action'] ); ?></td>
										<td><?php echo esc_html( $entry['message'] ); ?></td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<?php if ( $selected ) : ?>
				<div class="rm-card rm-full">
					<h2>Role Details</h2>
					<p>
						<strong>Name:</strong> <?php echo esc_html( $selected_name ); ?><br>
						<strong>Slug:</strong> <code><?php echo esc_html( $selected ); ?></code><br>
						<strong>Type:</strong> <?php echo esc_html( ucfirst( $selected_type ) ); ?><br>
						<strong>Users:</strong> <?php echo esc_html( (string) $selected_count ); ?>
					</p>

					<?php if ( $selected_can_edit ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="rm-inline-form">
							<?php wp_nonce_field( 'igihe_role_manager_update_role' ); ?>
							<input type="hidden" name="action" value="igihe_role_manager_update_role">
							<input type="hidden" name="role_slug" value="<?php echo esc_attr( $selected ); ?>">
							<table class="form-table">
								<tr>
									<th scope="row"><label for="rm_role_name_edit">Display Name</label></th>
									<td><input name="role_name" id="rm_role_name_edit" type="text" class="regular-text" value="<?php echo esc_attr( $selected_name ); ?>" required></td>
								</tr>
							</table>
							<p>
								<button type="submit" class="button">Update Role</button>
							</p>
						</form>
					<?php else : ?>
						<p class="description">Core roles are locked. Clone to customize.</p>
					<?php endif; ?>

					<?php if ( $selected_can_delete ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
						      data-confirm="<?php esc_attr_e( 'Delete this role? This cannot be undone.', 'igihe-core' ); ?>">
							<?php wp_nonce_field( 'igihe_role_manager_delete_role' ); ?>
							<input type="hidden" name="action" value="igihe_role_manager_delete_role">
							<input type="hidden" name="role_slug" value="<?php echo esc_attr( $selected ); ?>">
							<p>
								<button type="submit" class="button button-secondary rm-danger">Delete Role</button>
							</p>
						</form>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function handle_create_role() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_create_role' );

		$name = isset( $_POST['role_name'] ) ? sanitize_text_field( wp_unslash( $_POST['role_name'] ) ) : '';
		$slug = isset( $_POST['role_slug'] ) ? sanitize_key( wp_unslash( $_POST['role_slug'] ) ) : '';
		$clone = isset( $_POST['clone_role'] ) ? sanitize_key( wp_unslash( $_POST['clone_role'] ) ) : '';

		if ( ! $name ) {
			self::redirect_with_error( 'missing_role' );
		}

		if ( ! $slug ) {
			$slug = sanitize_key( $name );
		}

		if ( ! $slug || self::is_core_role( $slug ) ) {
			self::redirect_with_error( 'invalid_role' );
		}

		if ( get_role( $slug ) ) {
			self::redirect_with_error( 'role_exists' );
		}

		$capabilities = array();
		if ( $clone && get_role( $clone ) ) {
			$capabilities = get_role( $clone )->capabilities;
		}

		$created = add_role( $slug, $name, $capabilities );
		if ( null === $created ) {
			self::redirect_with_error( 'invalid_role' );
		}

		self::mark_custom_role( $slug );

		Role_Manager_Audit::log( 'role_created', sprintf( 'Role created: %s (%s)', $name, $slug ) );
		self::redirect_with_notice( 'role_created', $slug );
	}

	public static function handle_update_role() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_update_role' );

		$slug = isset( $_POST['role_slug'] ) ? sanitize_key( wp_unslash( $_POST['role_slug'] ) ) : '';
		$name = isset( $_POST['role_name'] ) ? sanitize_text_field( wp_unslash( $_POST['role_name'] ) ) : '';

		if ( ! $slug || ! $name ) {
			self::redirect_with_error( 'missing_role' );
		}

		if ( self::is_core_role( $slug ) ) {
			self::redirect_with_error( 'core_role_readonly', $slug );
		}

		$wp_roles = wp_roles();
		if ( ! isset( $wp_roles->roles[ $slug ] ) ) {
			self::redirect_with_error( 'invalid_role' );
		}

		$wp_roles->roles[ $slug ]['name'] = $name;
		$wp_roles->role_names[ $slug ] = $name;
		update_option( $wp_roles->role_key, $wp_roles->roles );

		Role_Manager_Audit::log( 'role_updated', sprintf( 'Role updated: %s (%s)', $name, $slug ) );
		self::redirect_with_notice( 'role_updated', $slug );
	}

	public static function handle_delete_role() {
		if ( ! Role_Manager::current_user_can_manage() ) {
			self::redirect_with_error( 'unauthorized' );
		}

		check_admin_referer( 'igihe_role_manager_delete_role' );

		$slug = isset( $_REQUEST['role_slug'] ) ? sanitize_key( wp_unslash( $_REQUEST['role_slug'] ) ) : '';
		if ( ! $slug && isset( $_REQUEST['role'] ) ) {
			$slug = sanitize_key( wp_unslash( $_REQUEST['role'] ) );
		}

		if ( ! $slug ) {
			self::redirect_with_error( 'missing_role' );
		}

		$custom_roles = self::get_custom_roles();
		if ( ! in_array( $slug, $custom_roles, true ) ) {
			self::redirect_with_error( 'role_not_managed', $slug );
		}

		$role_counts = count_users();
		$role_counts = isset( $role_counts['avail_roles'] ) ? $role_counts['avail_roles'] : array();
		if ( isset( $role_counts[ $slug ] ) && $role_counts[ $slug ] > 0 ) {
			self::redirect_with_error( 'role_has_users', $slug );
		}

		remove_role( $slug );
		self::unmark_custom_role( $slug );

		Role_Manager_Audit::log( 'role_deleted', sprintf( 'Role deleted: %s', $slug ) );
		self::redirect_with_notice( 'role_deleted' );
	}

	private static function redirect_with_notice( $notice, $role = '' ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_ROLES );
		$url = add_query_arg( 'rm_notice', $notice, $url );
		if ( $role ) {
			$url = add_query_arg( 'role', $role, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function redirect_with_error( $error, $role = '' ) {
		$url = admin_url( 'admin.php?page=' . Role_Manager::MENU_ROLES );
		$url = add_query_arg( 'rm_error', $error, $url );
		if ( $role ) {
			$url = add_query_arg( 'role', $role, $url );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function get_custom_roles() {
		$roles = get_option( self::CUSTOM_ROLES_OPTION, array() );
		return is_array( $roles ) ? array_values( array_unique( array_map( 'sanitize_key', $roles ) ) ) : array();
	}

	private static function mark_custom_role( $slug ) {
		$roles = self::get_custom_roles();
		if ( ! in_array( $slug, $roles, true ) ) {
			$roles[] = $slug;
			update_option( self::CUSTOM_ROLES_OPTION, $roles );
		}
	}

	private static function unmark_custom_role( $slug ) {
		$roles = self::get_custom_roles();
		$roles = array_values( array_diff( $roles, array( $slug ) ) );
		update_option( self::CUSTOM_ROLES_OPTION, $roles );
	}

	private static function get_role_type( $slug, $custom_roles ) {
		if ( self::is_core_role( $slug ) ) {
			return 'core';
		}
		if ( in_array( $slug, $custom_roles, true ) ) {
			return 'managed';
		}
		return 'external';
	}

	private static function is_core_role( $slug ) {
		return in_array( $slug, self::get_core_roles(), true );
	}

	public static function get_core_roles() {
		return array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );
	}

	private static function can_delete_role( $slug, $custom_roles, $role_counts ) {
		if ( ! in_array( $slug, $custom_roles, true ) ) {
			return false;
		}
		if ( isset( $role_counts[ $slug ] ) && $role_counts[ $slug ] > 0 ) {
			return false;
		}
		return true;
	}
}
