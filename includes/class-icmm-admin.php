<?php
/**
 * Admin UI: the Menu Manager page (Groups builder + Assignments).
 * Only registered for unrestricted managers; restricted users never see it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ICMM_Admin {

	const SLUG = 'ic-menu-manager';
	const CAP  = 'manage_options';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_icmm_save_group', array( $this, 'handle_save_group' ) );
		add_action( 'admin_post_icmm_delete_group', array( $this, 'handle_delete_group' ) );
		add_action( 'admin_post_icmm_save_roles', array( $this, 'handle_save_roles' ) );
		add_action( 'admin_post_icmm_save_order', array( $this, 'handle_save_order' ) );
		add_action( 'admin_post_icmm_save_user', array( $this, 'handle_save_user' ) );
		add_action( 'admin_post_icmm_bulk_assign', array( $this, 'handle_bulk_assign' ) );
		add_action( 'admin_post_icmm_save_branding', array( $this, 'handle_save_branding' ) );
		add_action( 'admin_post_icmm_save_analytics', array( $this, 'handle_save_analytics' ) );
		add_filter( 'plugin_action_links_' . ICMM_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'manage_users_columns', array( $this, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'users_column_content' ), 10, 3 );
		add_filter( 'bulk_actions-users', array( $this, 'users_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-users', array( $this, 'users_handle_bulk' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'users_bulk_notice' ) );
	}

	private function can_manage() {
		return current_user_can( self::CAP )
			&& '' === ICMM_Restrictions::instance()->effective_group_id( get_current_user_id() );
	}

	public function register_page() {
		if ( ! $this->can_manage() ) {
			return;
		}
		add_menu_page(
			__( 'Menu Manager', 'ic-menu-manager' ),
			__( 'Menu Manager', 'ic-menu-manager' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-menu-alt',
			80
		);
	}

	public function action_links( $links ) {
		if ( $this->can_manage() ) {
			$url = admin_url( 'admin.php?page=' . self::SLUG );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'ic-menu-manager' ) . '</a>' );
		}
		return $links;
	}

	public function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'icmm-admin', ICMM_URL . 'assets/admin.css', array(), ICMM_VERSION );
		$deps = array();
		if ( isset( $_GET['tab'] ) && 'branding' === sanitize_key( $_GET['tab'] ) ) {
			wp_enqueue_media(); // Media Library picker for logos and photos.
			$deps[] = 'media-editor';
		}
		wp_enqueue_script( 'icmm-admin', ICMM_URL . 'assets/admin.js', $deps, ICMM_VERSION, true );
	}

	/* ---------------------------------------------------------------------
	 * Users list column
	 * ------------------------------------------------------------------- */

	public function users_column( $columns ) {
		if ( $this->can_manage() ) {
			$columns['icmm_group'] = __( 'Menu Group', 'ic-menu-manager' );
		}
		return $columns;
	}

	public function users_column_content( $output, $column, $user_id ) {
		if ( 'icmm_group' !== $column || ! $this->can_manage() ) {
			return $output;
		}
		$url = add_query_arg( array( 'page' => self::SLUG, 'tab' => 'assignments' ), admin_url( 'admin.php' ) );

		// Direct per-user assignment wins.
		$direct = ICMM_Groups::user_group( $user_id );
		if ( $direct ) {
			$g = ICMM_Groups::get( $direct );
			if ( $g ) {
				return '<a href="' . esc_url( $url ) . '">' . esc_html( $g['name'] ) . '</a>';
			}
		}

		// Otherwise show the group inherited from the first matching role.
		$user = get_userdata( $user_id );
		if ( $user ) {
			$role_groups = ICMM_Groups::role_groups();
			foreach ( (array) $user->roles as $role ) {
				if ( ! empty( $role_groups[ $role ] ) ) {
					$g = ICMM_Groups::get( $role_groups[ $role ] );
					if ( $g ) {
						return '<a href="' . esc_url( $url ) . '">' . esc_html( $g['name'] ) . '</a> <span class="description">'
							. esc_html__( '(via role)', 'ic-menu-manager' ) . '</span>';
					}
				}
			}
		}

		return '<span class="description">&mdash;</span>';
	}

	/* Adds "Menu Group → <name>" (one per group) and "Menu Group → Remove" to the Users bulk-actions dropdown. */
	public function users_bulk_actions( $actions ) {
		if ( ! $this->can_manage() ) {
			return $actions;
		}
		$groups = ICMM_Groups::all();
		foreach ( $groups as $id => $g ) {
			/* translators: %s: group name */
			$actions[ 'icmm_set_' . $id ] = esc_html( sprintf( __( 'Menu Group → %s', 'ic-menu-manager' ), $g['name'] ) );
		}
		if ( $groups ) {
			$actions['icmm_remove'] = esc_html__( 'Menu Group → Remove', 'ic-menu-manager' );
		}
		return $actions;
	}

	/* WordPress verifies the bulk nonce before this fires; we just apply the change. */
	public function users_handle_bulk( $redirect, $action, $user_ids ) {
		if ( ! $this->can_manage() ) {
			return $redirect;
		}
		$do  = '';
		$gid = '';
		if ( 0 === strpos( $action, 'icmm_set_' ) ) {
			$gid = sanitize_key( substr( $action, strlen( 'icmm_set_' ) ) );
			if ( ! ICMM_Groups::get( $gid ) ) {
				return $redirect;
			}
			$do = 'set';
		} elseif ( 'icmm_remove' === $action ) {
			$do = 'remove';
		} else {
			return $redirect;
		}

		$n = 0;
		foreach ( (array) $user_ids as $uid ) {
			ICMM_Groups::set_user_group( (int) $uid, 'set' === $do ? $gid : '' );
			$n++;
		}
		return add_query_arg( array( 'icmm_bulk' => $n, 'icmm_bulk_do' => $do ), $redirect );
	}

	public function users_bulk_notice() {
		if ( empty( $_GET['icmm_bulk'] ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'users' !== $screen->id ) {
			return;
		}
		$n  = (int) $_GET['icmm_bulk'];
		$do = isset( $_GET['icmm_bulk_do'] ) ? sanitize_key( $_GET['icmm_bulk_do'] ) : 'set';
		$msg = 'remove' === $do
			/* translators: %d: number of users */
			? sprintf( _n( 'Menu Group removed from %d user.', 'Menu Group removed from %d users.', $n, 'ic-menu-manager' ), $n )
			/* translators: %d: number of users */
			: sprintf( _n( 'Menu Group set for %d user.', 'Menu Group set for %d users.', $n, 'ic-menu-manager' ), $n );
		printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $msg ) );
	}

	/* ---------------------------------------------------------------------
	 * Handlers
	 * ------------------------------------------------------------------- */

	private function verify( $action ) {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ic-menu-manager' ) );
		}
		check_admin_referer( $action );
	}

	private function redirect( $args ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_save_group() {
		$this->verify( 'icmm_save_group' );
		$id  = isset( $_POST['group_id'] ) ? sanitize_key( wp_unslash( $_POST['group_id'] ) ) : '';
		$raw = array(
			'name'           => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'block_menu'     => isset( $_POST['block_menu'] ) ? (array) wp_unslash( $_POST['block_menu'] ) : array(),
			'block_submenu'  => isset( $_POST['block_submenu'] ) ? (array) wp_unslash( $_POST['block_submenu'] ) : array(),
			'block_adminbar' => isset( $_POST['block_adminbar'] ) ? (array) wp_unslash( $_POST['block_adminbar'] ) : array(),
			'hide_notices'    => ! empty( $_POST['hide_notices'] ),
			'dashboard'       => ! empty( $_POST['dashboard'] ),
			'dashboard_tiles' => isset( $_POST['dashboard_tiles'] ) ? (array) wp_unslash( $_POST['dashboard_tiles'] ) : array(),
			'branded'         => ! empty( $_POST['branded'] ),
			'tile_text'       => isset( $_POST['tile_text'] ) ? (array) wp_unslash( $_POST['tile_text'] ) : array(),
		);
		if ( '' === trim( $raw['name'] ) ) {
			$this->redirect( array( 'tab' => 'groups', 'action' => 'new', 'icmm_status' => 'noname' ) );
		}
		$id = ICMM_Groups::save( $id, $raw );
		$this->redirect( array( 'tab' => 'groups', 'icmm_status' => 'saved' ) );
	}

	public function handle_delete_group() {
		$this->verify( 'icmm_delete_group' );
		$id = isset( $_POST['group_id'] ) ? sanitize_key( wp_unslash( $_POST['group_id'] ) ) : '';
		if ( $id ) {
			ICMM_Groups::delete( $id );
		}
		$this->redirect( array( 'tab' => 'groups', 'icmm_status' => 'deleted' ) );
	}

	public function handle_save_roles() {
		$this->verify( 'icmm_save_roles' );
		$map = isset( $_POST['role_group'] ) ? (array) wp_unslash( $_POST['role_group'] ) : array();
		foreach ( self::roles() as $role => $label ) {
			$gid = isset( $map[ $role ] ) ? sanitize_key( $map[ $role ] ) : '';
			ICMM_Groups::set_role_group( $role, $gid );
		}
		$this->redirect( array( 'tab' => 'assignments', 'icmm_status' => 'roles' ) );
	}

	public function handle_save_order() {
		$this->verify( 'icmm_save_order' );
		if ( ! empty( $_POST['reset'] ) ) {
			ICMM_Order::clear();
			$this->redirect( array( 'tab' => 'order', 'icmm_status' => 'oreset' ) );
		}
		// Raw slugs (they contain ?, =, . — so no sanitize_key here). ICMM_Order::save
		// whitelists them against the live catalog, so only real menu slugs persist.
		$slugs = isset( $_POST['order'] ) ? (array) wp_unslash( $_POST['order'] ) : array();
		ICMM_Order::save( $slugs );
		$this->redirect( array( 'tab' => 'order', 'icmm_status' => 'order' ) );
	}

	public function handle_save_user() {
		$this->verify( 'icmm_save_user' );
		$user_id = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0;
		$gid     = isset( $_POST['group_id'] ) ? sanitize_key( wp_unslash( $_POST['group_id'] ) ) : '';
		if ( $user_id ) {
			ICMM_Groups::set_user_group( $user_id, $gid );
		}
		$this->redirect( array( 'tab' => 'assignments', 'icmm_status' => 'user' ) );
	}

	public function handle_bulk_assign() {
		$this->verify( 'icmm_bulk_assign' );
		$ids = isset( $_POST['user_ids'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['user_ids'] ) ) : array();
		$gid = isset( $_POST['group_id'] ) ? sanitize_key( wp_unslash( $_POST['group_id'] ) ) : '';
		$count = 0;
		foreach ( $ids as $uid ) {
			if ( $uid ) {
				ICMM_Groups::set_user_group( $uid, $gid );
				$count++;
			}
		}
		$this->redirect( array( 'tab' => 'assignments', 'icmm_status' => ( '' === $gid ? 'bulk_removed' : 'bulk' ), 'n' => $count ) );
	}

	public function handle_save_branding() {
		$this->verify( 'icmm_save_branding' );
		$raw = array();
		foreach ( array_keys( ICMM_Branding::defaults() ) as $key ) {
			$raw[ $key ] = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
		}
		// Tickboxes send nothing when unticked.
		$raw['enabled']         = ! empty( $_POST['enabled'] );
		$raw['login_back_link'] = ! empty( $_POST['login_back_link'] );
		ICMM_Branding::save( $raw );
		$status = 'branding';
		if ( isset( $_POST['site_icon'] ) && ! $this->save_site_icon( absint( wp_unslash( $_POST['site_icon'] ) ) ) ) {
			$status = 'icon_bad';
		}
		$this->redirect( array( 'tab' => 'branding', 'icmm_status' => $status ) );
	}

	/**
	 * Saves the Analytics tab, then tests the connection straight away so the
	 * notice can say whether Google accepted the key.
	 */
	public function handle_save_analytics() {
		$this->verify( 'icmm_save_analytics' );
		$error = ICMM_Analytics::save(
			isset( $_POST['property_id'] ) ? sanitize_text_field( wp_unslash( $_POST['property_id'] ) ) : '',
			isset( $_POST['key'] ) ? wp_unslash( $_POST['key'] ) : '', // JSON; checked and trimmed to 3 fields in save().
			! empty( $_POST['remove_key'] )
		);
		if ( '' !== $error ) {
			set_transient( 'icmm_ga_notice', array( 'error', $error ), 60 );
		} elseif ( ICMM_Analytics::configured() ) {
			$sum = ICMM_Analytics::summary( true );
			if ( is_wp_error( $sum ) ) {
				/* translators: %s: Google's reason */
				set_transient( 'icmm_ga_notice', array( 'error', sprintf( __( 'Saved, but Google refused: %s', 'ic-menu-manager' ), $sum->get_error_message() ) ), 60 );
			} else {
				/* translators: %s: number of visitors */
				set_transient( 'icmm_ga_notice', array( 'success', sprintf( __( 'Connected: %s visitors in the last 28 days.', 'ic-menu-manager' ), number_format_i18n( $sum['visitors'] ) ) ), 60 );
			}
		} else {
			set_transient( 'icmm_ga_notice', array( 'success', __( 'Saved. The dashboard card shows once both the property ID and the key are filled in.', 'ic-menu-manager' ) ), 60 );
		}
		$this->redirect( array( 'tab' => 'analytics' ) );
	}

	/**
	 * Writes WordPress's own Site Icon setting (the same one as Customise →
	 * Site Identity). Only acts when the choice changed. Returns false when
	 * the image is refused (not square or under 512 × 512), keeping the old icon.
	 */
	private function save_site_icon( $id ) {
		if ( (int) get_option( 'site_icon' ) === $id ) {
			return true;
		}
		if ( 0 === $id ) {
			delete_option( 'site_icon' );
			return true;
		}
		$meta = wp_get_attachment_metadata( $id );
		if ( ! wp_attachment_is_image( $id ) || empty( $meta['width'] ) || (int) $meta['width'] !== (int) $meta['height'] || (int) $meta['width'] < 512 ) {
			return false;
		}

		// Make the small sizes browsers ask for (32, 180, 192, 270), as the Customiser does.
		global $wp_site_icon;
		if ( ! $wp_site_icon instanceof WP_Site_Icon ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-icon.php';
			$wp_site_icon = new WP_Site_Icon();
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$file = get_attached_file( $id );
		if ( $file && file_exists( $file ) ) {
			add_filter( 'intermediate_image_sizes_advanced', array( $wp_site_icon, 'additional_sizes' ) );
			$new_meta = wp_generate_attachment_metadata( $id, $file );
			remove_filter( 'intermediate_image_sizes_advanced', array( $wp_site_icon, 'additional_sizes' ) );
			if ( $new_meta && ! is_wp_error( $new_meta ) ) {
				wp_update_attachment_metadata( $id, $new_meta );
			}
		}
		update_option( 'site_icon', $id );
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------- */

	public static function roles() {
		$roles = wp_roles()->get_names();
		$out   = array();
		foreach ( $roles as $key => $name ) {
			$out[ $key ] = translate_user_role( $name );
		}
		return $out;
	}

	/** Human-readable, comma-separated list of a user's WordPress roles. */
	public static function user_roles_label( $user ) {
		$names  = wp_roles()->get_names();
		$labels = array();
		foreach ( (array) $user->roles as $role ) {
			$labels[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
		}
		return $labels ? implode( ', ', $labels ) : '—';
	}

	public function render() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'ic-menu-manager' ) );
		}
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'groups';
		$action = isset( $_GET['action'] ) ? sanitize_key( $_GET['action'] ) : '';

		echo '<div class="wrap icmm-wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Menu Manager', 'ic-menu-manager' ) . '</h1>';
		$this->notices();

		echo '<nav class="nav-tab-wrapper icmm-tabs">';
		$this->tab_link( 'groups', __( 'Groups', 'ic-menu-manager' ), $tab );
		$this->tab_link( 'assignments', __( 'Assignments', 'ic-menu-manager' ), $tab );
		$this->tab_link( 'order', __( 'Menu Order', 'ic-menu-manager' ), $tab );
		$this->tab_link( 'branding', __( 'Branding', 'ic-menu-manager' ), $tab );
		$this->tab_link( 'analytics', __( 'Analytics', 'ic-menu-manager' ), $tab );
		echo '</nav>';

		if ( 'branding' === $tab ) {
			$this->render_branding();
		} elseif ( 'analytics' === $tab ) {
			$this->render_analytics();
		} elseif ( 'assignments' === $tab ) {
			$this->render_assignments();
		} elseif ( 'order' === $tab ) {
			$this->render_order();
		} elseif ( 'new' === $action || 'edit' === $action ) {
			$this->render_builder();
		} else {
			$this->render_group_list();
		}

		echo '</div>';
	}

	private function tab_link( $slug, $label, $current ) {
		$url   = add_query_arg( array( 'page' => self::SLUG, 'tab' => $slug ), admin_url( 'admin.php' ) );
		$class = 'nav-tab' . ( $current === $slug ? ' nav-tab-active' : '' );
		printf( '<a href="%s" class="%s">%s</a>', esc_url( $url ), esc_attr( $class ), esc_html( $label ) );
	}

	private function notices() {
		$status = isset( $_GET['icmm_status'] ) ? sanitize_key( $_GET['icmm_status'] ) : '';
		$map    = array(
			'saved'   => array( 'success', __( 'Group saved.', 'ic-menu-manager' ) ),
			'deleted' => array( 'success', __( 'Group deleted.', 'ic-menu-manager' ) ),
			'roles'   => array( 'success', __( 'Role assignments saved.', 'ic-menu-manager' ) ),
			'user'    => array( 'success', __( 'User assignment saved.', 'ic-menu-manager' ) ),
			'noname'  => array( 'error', __( 'Please give the group a name.', 'ic-menu-manager' ) ),
			'order'   => array( 'success', __( 'Menu order saved.', 'ic-menu-manager' ) ),
			'oreset'  => array( 'success', __( 'Menu order reset to the WordPress default.', 'ic-menu-manager' ) ),
			'branding' => array( 'success', __( 'Branding saved.', 'ic-menu-manager' ) ),
			'icon_bad' => array( 'error', __( 'Branding saved, but the site icon was not changed: it must be a square image at least 512 × 512 pixels.', 'ic-menu-manager' ) ),
		);
		$ga = get_transient( 'icmm_ga_notice' );
		if ( is_array( $ga ) ) {
			delete_transient( 'icmm_ga_notice' );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $ga[0] ), esc_html( $ga[1] ) );
		}
		if ( isset( $map[ $status ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $map[ $status ][0] ), esc_html( $map[ $status ][1] ) );
		} elseif ( 'bulk' === $status || 'bulk_removed' === $status ) {
			$n   = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0;
			$msg = 'bulk_removed' === $status
				/* translators: %d: number of users */
				? sprintf( _n( 'Group removed from %d user.', 'Group removed from %d users.', $n, 'ic-menu-manager' ), $n )
				/* translators: %d: number of users */
				: sprintf( _n( 'Group assigned to %d user.', 'Group assigned to %d users.', $n, 'ic-menu-manager' ), $n );
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $msg ) );
		}
	}

	private function new_url() {
		return add_query_arg( array( 'page' => self::SLUG, 'tab' => 'groups', 'action' => 'new' ), admin_url( 'admin.php' ) );
	}

	private function edit_url( $id ) {
		return add_query_arg( array( 'page' => self::SLUG, 'tab' => 'groups', 'action' => 'edit', 'group' => $id ), admin_url( 'admin.php' ) );
	}

	private function render_group_list() {
		$groups = ICMM_Groups::all();
		echo '<a href="' . esc_url( $this->new_url() ) . '" class="page-title-action">' . esc_html__( 'Add Group', 'ic-menu-manager' ) . '</a>';
		echo '<p class="description">' . esc_html__( 'A group is a block-list: tick the items to hide and block. Assign a group to users or roles on the Assignments tab.', 'ic-menu-manager' ) . '</p>';

		if ( empty( $groups ) ) {
			echo '<p>' . esc_html__( 'No groups yet.', 'ic-menu-manager' ) . '</p>';
			return;
		}

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Group', 'ic-menu-manager' ) . '</th>';
		echo '<th>' . esc_html__( 'Blocked items', 'ic-menu-manager' ) . '</th>';
		echo '<th>' . esc_html__( 'Assigned to', 'ic-menu-manager' ) . '</th>';
		echo '<th>' . esc_html__( 'Actions', 'ic-menu-manager' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $groups as $id => $g ) {
			$blocked = count( (array) $g['block_menu'] )
				+ array_sum( array_map( 'count', (array) $g['block_submenu'] ) )
				+ count( (array) $g['block_adminbar'] );
			$counts  = ICMM_Groups::assignment_count( $id );
			$assigned = sprintf(
				/* translators: 1: user count, 2: role count */
				__( '%1$d users, %2$d roles', 'ic-menu-manager' ),
				$counts['users'],
				$counts['roles']
			);

			echo '<tr>';
			echo '<td><strong><a href="' . esc_url( $this->edit_url( $id ) ) . '">' . esc_html( $g['name'] ) . '</a></strong></td>';
			echo '<td>' . esc_html( (string) $blocked ) . '</td>';
			echo '<td>' . esc_html( $assigned ) . '</td>';
			echo '<td>';
			echo '<a href="' . esc_url( $this->edit_url( $id ) ) . '">' . esc_html__( 'Edit', 'ic-menu-manager' ) . '</a> | ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-inline" onsubmit="return confirm(\'' . esc_js( __( 'Delete this group?', 'ic-menu-manager' ) ) . '\');">';
			wp_nonce_field( 'icmm_delete_group' );
			echo '<input type="hidden" name="action" value="icmm_delete_group">';
			echo '<input type="hidden" name="group_id" value="' . esc_attr( $id ) . '">';
			echo '<button type="submit" class="button-link icmm-delete">' . esc_html__( 'Delete', 'ic-menu-manager' ) . '</button>';
			echo '</form>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function render_builder() {
		$id    = isset( $_GET['group'] ) ? sanitize_key( $_GET['group'] ) : '';
		$group = $id ? ICMM_Groups::get( $id ) : null;
		$group = ICMM_Groups::normalise( $group ? $group : array() );
		$catalog = ICMM_Catalog::get();

		$is_new = ! $id || ! ICMM_Groups::get( $id );
		echo '<h2>' . esc_html( $is_new ? __( 'Add Group', 'ic-menu-manager' ) : __( 'Edit Group', 'ic-menu-manager' ) ) . '</h2>';

		if ( empty( $catalog['menu'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The menu catalog has not been captured yet. Visit any wp-admin page as a full administrator, then reload this page.', 'ic-menu-manager' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-builder">';
		wp_nonce_field( 'icmm_save_group' );
		echo '<input type="hidden" name="action" value="icmm_save_group">';
		echo '<input type="hidden" name="group_id" value="' . esc_attr( $id ) . '">';

		echo '<table class="form-table"><tr>';
		echo '<th scope="row"><label for="icmm-name">' . esc_html__( 'Group name', 'ic-menu-manager' ) . '</label></th>';
		echo '<td><input name="name" id="icmm-name" type="text" class="regular-text" value="' . esc_attr( $group['name'] ) . '" required></td>';
		echo '</tr></table>';

		echo '<div class="icmm-panels">';

		/* Panel A: sidebar */
		echo '<div class="icmm-panel">';
		echo '<h3>' . esc_html__( 'Admin Sidebar', 'ic-menu-manager' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Tick a top-level item to block the whole menu, or tick individual sub-items.', 'ic-menu-manager' ) . '</p>';

		foreach ( (array) $catalog['menu'] as $item ) {
			$slug        = $item['slug'];
			$top_checked = in_array( $slug, (array) $group['block_menu'], true );
			echo '<div class="icmm-menu-block">';
			echo '<label class="icmm-top"><input type="checkbox" class="icmm-top-cb" name="block_menu[]" value="' . esc_attr( $slug ) . '" ' . checked( $top_checked, true, false ) . '> <strong>' . esc_html( $item['title'] ) . '</strong></label>';

			if ( ! empty( $catalog['submenu'][ $slug ] ) ) {
				echo '<div class="icmm-subs">';
				foreach ( $catalog['submenu'][ $slug ] as $sub ) {
					$sub_checked = isset( $group['block_submenu'][ $slug ] ) && in_array( $sub['slug'], (array) $group['block_submenu'][ $slug ], true );
					echo '<label class="icmm-sub"><input type="checkbox" name="block_submenu[' . esc_attr( $slug ) . '][]" value="' . esc_attr( $sub['slug'] ) . '" ' . checked( $sub_checked, true, false ) . ( $top_checked ? ' disabled' : '' ) . '> ' . esc_html( $sub['title'] ) . '</label>';
				}
				echo '</div>';
			}
			echo '</div>';
		}
		echo '</div>';

		/* Panel B: admin bar */
		echo '<div class="icmm-panel">';
		echo '<h3>' . esc_html__( 'Admin Bar (top)', 'ic-menu-manager' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Tick items to remove from the top admin bar.', 'ic-menu-manager' ) . '</p>';
		if ( empty( $catalog['adminbar'] ) ) {
			echo '<p>' . esc_html__( 'No admin-bar items captured yet.', 'ic-menu-manager' ) . '</p>';
		}
		foreach ( (array) $catalog['adminbar'] as $node ) {
			$checked = in_array( $node['id'], (array) $group['block_adminbar'], true );
			echo '<label class="icmm-bar"><input type="checkbox" name="block_adminbar[]" value="' . esc_attr( $node['id'] ) . '" ' . checked( $checked, true, false ) . '> ' . esc_html( $node['title'] ) . ' <code>' . esc_html( $node['id'] ) . '</code></label>';
		}
		echo '</div>';

		/* Panel C: client dashboard */
		echo '<div class="icmm-panel icmm-dash-opts">';
		echo '<h3>' . esc_html__( 'Dashboard', 'ic-menu-manager' ) . '</h3>';
		echo '<label class="icmm-bar"><input type="checkbox" name="hide_notices" value="1" ' . checked( $group['hide_notices'], true, false ) . '> <strong>' . esc_html__( 'Hide admin notices', 'ic-menu-manager' ) . '</strong></label>';
		echo '<p class="description">' . esc_html__( 'Hides the notice banners plugins and WordPress add, on every admin screen for this group. Save messages such as “Post updated” still show.', 'ic-menu-manager' ) . '</p>';
		echo '<label class="icmm-bar"><input type="checkbox" name="dashboard" value="1" class="icmm-dash-toggle" ' . checked( $group['dashboard'], true, false ) . '> <strong>' . esc_html__( 'Use the shortcut dashboard', 'ic-menu-manager' ) . '</strong></label>';
		echo '<p class="description">' . esc_html__( 'Replaces the Dashboard with a greeting and a tile for each section ticked below. Tiles follow the Menu Order.', 'ic-menu-manager' ) . '</p>';
		echo '<label class="icmm-bar"><input type="checkbox" name="branded" value="1" class="icmm-branded-toggle" ' . checked( $group['branded'], true, false ) . '> <strong>' . esc_html__( 'Use the branded look', 'ic-menu-manager' ) . '</strong></label>';
		echo '<p class="description">' . esc_html__( 'Gives this group the logo, colours, footer and branded dashboard set on the Branding tab. Only works once branding is switched on there.', 'ic-menu-manager' ) . '</p>';
		echo '<div class="icmm-tile-opts">';
		echo '<h4>' . esc_html__( 'Dashboard tiles', 'ic-menu-manager' ) . '</h4>';
		foreach ( (array) $catalog['menu'] as $item ) {
			if ( 'index.php' === $item['slug'] || self::SLUG === $item['slug'] ) {
				continue;
			}
			$slug         = $item['slug'];
			$tile_checked = in_array( $slug, $group['dashboard_tiles'], true );
			$text         = isset( $group['tile_text'][ $slug ] ) ? $group['tile_text'][ $slug ] : array( 'label' => '', 'desc' => '' );
			echo '<div class="icmm-tile-row">';
			echo '<label class="icmm-bar"><input type="checkbox" class="icmm-tile-cb" name="dashboard_tiles[]" value="' . esc_attr( $slug ) . '" ' . checked( $tile_checked, true, false ) . '> ' . esc_html( $item['title'] ) . '</label>';
			echo '<div class="icmm-tile-text">';
			echo '<input type="text" name="tile_text[' . esc_attr( $slug ) . '][label]" value="' . esc_attr( $text['label'] ) . '" placeholder="' . esc_attr( $item['title'] ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: menu name */ __( 'Tile name for %s', 'ic-menu-manager' ), $item['title'] ) ) . '" maxlength="60">';
			echo '<input type="text" name="tile_text[' . esc_attr( $slug ) . '][desc]" value="' . esc_attr( $text['desc'] ) . '" placeholder="' . esc_attr__( 'Short description (optional)', 'ic-menu-manager' ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: menu name */ __( 'Tile description for %s', 'ic-menu-manager' ), $item['title'] ) ) . '" maxlength="120">';
			echo '</div>';
			echo '</div>';
		}
		echo '<p class="description">' . esc_html__( 'Sections blocked in the Admin Sidebar panel can’t be shown as tiles.', 'ic-menu-manager' ) . '</p>';
		echo '</div>';
		echo '</div>';

		echo '</div>'; // panels

		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save Group', 'ic-menu-manager' ) . '</button> ';
		echo '<a href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'groups' ), admin_url( 'admin.php' ) ) ) . '" class="button">' . esc_html__( 'Cancel', 'ic-menu-manager' ) . '</a></p>';
		echo '</form>';
	}

	/* ---- Branding tab (v1.4.0) ---- */

	private function render_branding() {
		$s       = ICMM_Branding::get();
		$palette = ICMM_Branding::palette( $s );

		echo '<p class="description icmm-intro">' . esc_html__( 'Give this site’s admin area the client’s own logo and colours, a branded login page and a richer dashboard. These settings belong to this site only.', 'ic-menu-manager' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-branding">';
		wp_nonce_field( 'icmm_save_branding' );
		echo '<input type="hidden" name="action" value="icmm_save_branding">';

		/* Master switch */
		echo '<div class="icmm-card icmm-switch-card' . ( $s['enabled'] ? ' is-on' : '' ) . '">';
		echo '<label class="icmm-switch"><input type="checkbox" name="enabled" value="1" ' . checked( $s['enabled'], true, false ) . '> <span class="icmm-switch-track" aria-hidden="true"></span> <strong>' . esc_html__( 'Brand this site’s admin area', 'ic-menu-manager' ) . '</strong></label>';
		echo '<p class="description">' . esc_html__( 'When this is off, everything below is kept but nothing is applied: the login page and admin look like standard WordPress.', 'ic-menu-manager' ) . '</p>';
		$branded_groups = array();
		foreach ( ICMM_Groups::all() as $gid => $g ) {
			$g = ICMM_Groups::normalise( $g );
			if ( $g['branded'] ) {
				$branded_groups[ $gid ] = $g['name'];
			}
		}
		echo '<p class="icmm-who"><strong>' . esc_html__( 'Who sees it:', 'ic-menu-manager' ) . '</strong> ';
		echo esc_html__( 'the login page is branded for everyone.', 'ic-menu-manager' ) . ' ';
		if ( $branded_groups ) {
			$links = array();
			foreach ( $branded_groups as $gid => $name ) {
				$links[] = '<a href="' . esc_url( $this->edit_url( $gid ) ) . '">' . esc_html( $name ) . '</a>';
			}
			/* translators: %s: list of group names */
			echo wp_kses( sprintf( __( 'Inside the admin: users in %s.', 'ic-menu-manager' ), implode( ', ', $links ) ), array( 'a' => array( 'href' => array() ) ) );
		} else {
			echo esc_html__( 'Inside the admin: nobody yet. Tick “Use the branded look” on a group to choose who gets it.', 'ic-menu-manager' );
		}
		echo '</p>';
		echo '</div>';

		echo '<div class="icmm-brand-grid">';
		echo '<div class="icmm-brand-fields">';

		/* Identity */
		echo '<section class="icmm-card"><h2>' . esc_html__( 'Logo and site icon', 'ic-menu-manager' ) . '</h2>';
		echo '<div class="icmm-media-pair">';
		$this->media_field( 'logo_light_id', $s['logo_light_id'], __( 'For light backgrounds', 'ic-menu-manager' ), __( 'Shown above the sign-in form.', 'ic-menu-manager' ), false );
		$this->media_field( 'logo_dark_id', $s['logo_dark_id'], __( 'For dark backgrounds', 'ic-menu-manager' ), __( 'Shown at the top of the sidebar and on the login photo. Usually a white version.', 'ic-menu-manager' ), true );
		echo '</div>';
		$this->media_field( 'site_icon', (int) get_option( 'site_icon' ), __( 'Site icon', 'ic-menu-manager' ), __( 'The small picture in browser tabs and bookmarks. Square image, at least 512 × 512 pixels. Also used on the public website for normal WordPress sites. It works whether or not branding is switched on.', 'ic-menu-manager' ), false, false, true );
		echo '</section>';

		/* Colours */
		echo '<section class="icmm-card"><h2>' . esc_html__( 'Colours', 'ic-menu-manager' ) . '</h2>';
		echo '<div class="icmm-colours">';
		$this->colour_field( 'colour_main', $s['colour_main'], __( 'Main colour', 'ic-menu-manager' ), __( 'Sidebar, top bar and headings.', 'ic-menu-manager' ) );
		$this->colour_field( 'colour_accent', $s['colour_accent'], __( 'Accent colour', 'ic-menu-manager' ), __( 'Buttons, links and the selected menu item.', 'ic-menu-manager' ) );
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Lighter and darker shades are worked out for you. If white text would be hard to read on a colour, dark text is used instead.', 'ic-menu-manager' ) . '</p>';
		echo '</section>';

		/* Login page */
		echo '<section class="icmm-card"><h2>' . esc_html__( 'Login page', 'ic-menu-manager' ) . '</h2>';
		$this->media_field( 'login_photo_id', $s['login_photo_id'], __( 'Photo', 'ic-menu-manager' ), __( 'Fills the left half of the login page, tinted with the main colour. Landscape, at least 1600 pixels wide.', 'ic-menu-manager' ), false, true );
		$this->text_field( 'login_label', $s['login_label'], __( 'Small label', 'ic-menu-manager' ), __( 'e.g. WEBSITE EDITOR', 'ic-menu-manager' ), 40 );
		$this->text_field( 'login_headline', $s['login_headline'], __( 'Headline', 'ic-menu-manager' ), __( 'e.g. Keep your website up to date, in a few clicks.', 'ic-menu-manager' ), 120 );
		echo '<label class="icmm-check"><input type="checkbox" name="login_back_link" value="1" ' . checked( $s['login_back_link'], true, false ) . '> ' . esc_html__( 'Show the “Back to the website” link', 'ic-menu-manager' ) . '</label>';
		echo '</section>';

		/* Live-site card */
		echo '<section class="icmm-card"><h2>' . esc_html__( 'Live website card', 'ic-menu-manager' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Shown on the branded dashboard, with a button to open the website.', 'ic-menu-manager' ) . '</p>';
		$this->media_field( 'site_photo_id', $s['site_photo_id'], __( 'Photo', 'ic-menu-manager' ), __( 'Can be the same as the login photo.', 'ic-menu-manager' ), false, true );
		echo '<div class="icmm-field"><label for="icmm-site_url">' . esc_html__( 'Website address', 'ic-menu-manager' ) . '</label>';
		echo '<input type="url" id="icmm-site_url" name="site_url" class="regular-text" value="' . esc_attr( $s['site_url'] ) . '" placeholder="' . esc_attr( home_url( '/' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Leave empty to use this WordPress site’s address. Fill it in when the public website lives somewhere else (a headless site).', 'ic-menu-manager' ) . '</p></div>';
		echo '</section>';

		/* Support */
		echo '<section class="icmm-card"><h2>' . esc_html__( 'Support details', 'ic-menu-manager' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Shown in the dashboard “Need a hand?” card, the admin footer and under the sign-in form.', 'ic-menu-manager' ) . '</p>';
		$this->text_field( 'support_heading', $s['support_heading'], __( 'Card heading', 'ic-menu-manager' ), __( 'Need a hand?', 'ic-menu-manager' ), 60 );
		$this->text_field( 'support_text', $s['support_text'], __( 'One line of text', 'ic-menu-manager' ), __( 'e.g. Internet Creation look after this website. Get in touch any time.', 'ic-menu-manager' ), 200 );
		echo '<div class="icmm-field-row">';
		$this->text_field( 'support_phone', $s['support_phone'], __( 'Phone', 'ic-menu-manager' ), '', 40, 'tel' );
		$this->text_field( 'support_email', $s['support_email'], __( 'Email', 'ic-menu-manager' ), '', 100, 'email' );
		echo '</div>';
		echo '</section>';

		echo '</div>'; // fields

		/* Live preview */
		$style = '';
		foreach ( $palette as $key => $val ) {
			$style .= '--icmm-' . $key . ':' . $val . ';';
		}
		echo '<aside class="icmm-card icmm-preview-card"><h2>' . esc_html__( 'Preview', 'ic-menu-manager' ) . '</h2>';
		$icon_url = ICMM_Branding::image_url( (int) get_option( 'site_icon' ), 'thumbnail' );
		echo '<div class="icmm-pv-tabbar" aria-hidden="true"><span class="icmm-pv-tab"><span class="icmm-pv-favicon">';
		echo $icon_url ? '<img src="' . esc_url( $icon_url ) . '" alt="">' : '<span class="dashicons dashicons-wordpress-alt"></span>';
		echo '</span><span class="icmm-pv-tabtitle">' . esc_html( get_bloginfo( 'name' ) ) . '</span></span></div>';
		echo '<div class="icmm-brand-preview" style="' . esc_attr( $style ) . '" aria-hidden="true">';
		echo '<div class="icmm-pv-side"><span class="icmm-pv-logo">' . ( $s['logo_dark_id'] ? '<img src="' . esc_url( ICMM_Branding::image_url( $s['logo_dark_id'], 'medium' ) ) . '" alt="">' : '' ) . '</span>';
		echo '<span class="icmm-pv-item is-active">' . esc_html__( 'Dashboard', 'ic-menu-manager' ) . '</span><span class="icmm-pv-item">' . esc_html__( 'Pages', 'ic-menu-manager' ) . '</span><span class="icmm-pv-item">' . esc_html__( 'Media', 'ic-menu-manager' ) . '</span></div>';
		echo '<div class="icmm-pv-main"><span class="icmm-pv-title">' . esc_html__( 'What would you like to update today?', 'ic-menu-manager' ) . '</span><span class="icmm-pv-tile"></span><span class="icmm-pv-tile"></span><span class="icmm-pv-button">' . esc_html__( 'Save', 'ic-menu-manager' ) . '</span></div>';
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Colours update as you pick them. Save to see the real thing.', 'ic-menu-manager' ) . '</p>';
		echo '</aside>';

		echo '</div>'; // grid

		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save Branding', 'ic-menu-manager' ) . '</button></p>';
		echo '</form>';
	}

	private function render_analytics() {
		$s     = ICMM_Analytics::get();
		$email = ICMM_Analytics::key_email();

		echo '<p class="description icmm-intro">' . esc_html__( 'Show a Google Analytics summary (visitors, page views and the most visited pages over the last 28 days) on the branded dashboard. Only admins see this tab; the key is never shown again after saving.', 'ic-menu-manager' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-analytics">';
		wp_nonce_field( 'icmm_save_analytics' );
		echo '<input type="hidden" name="action" value="icmm_save_analytics">';

		echo '<section class="icmm-card"><h2>' . esc_html__( 'Google Analytics', 'ic-menu-manager' ) . '</h2>';
		echo '<div class="icmm-field"><label for="icmm-property_id">' . esc_html__( 'GA4 property ID', 'ic-menu-manager' ) . '</label>';
		echo '<input type="text" inputmode="numeric" id="icmm-property_id" name="property_id" class="regular-text" value="' . esc_attr( $s['property_id'] ) . '" placeholder="123456789" maxlength="20">';
		echo '<p class="description">' . esc_html__( 'Numbers only. In Google Analytics: Admin → Property details. Not the G-… measurement ID.', 'ic-menu-manager' ) . '</p></div>';

		echo '<div class="icmm-field"><label for="icmm-key">' . esc_html__( 'Service account key', 'ic-menu-manager' ) . '</label>';
		if ( $email ) {
			/* translators: %s: service account email */
			echo '<p class="icmm-key-saved"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html( sprintf( __( 'Key saved for %s', 'ic-menu-manager' ), $email ) ) . '</p>';
		}
		echo '<textarea id="icmm-key" name="key" class="large-text code" rows="5" autocomplete="off" spellcheck="false" placeholder="' . esc_attr( $email ? __( 'Paste a new key here to replace the saved one', 'ic-menu-manager' ) : __( 'Paste the whole text of the JSON key file', 'ic-menu-manager' ) ) . '"></textarea>';
		echo '<p class="description">' . esc_html__( 'Google Cloud → IAM & Admin → Service accounts → Keys → Add key → JSON. Then in Google Analytics → Admin → Property access management, add the service account’s email as a Viewer.', 'ic-menu-manager' ) . '</p>';
		if ( $email ) {
			echo '<label class="icmm-check"><input type="checkbox" name="remove_key" value="1"> ' . esc_html__( 'Remove the saved key (hides the dashboard card)', 'ic-menu-manager' ) . '</label>';
		}
		echo '</div>';
		echo '</section>';

		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save and test', 'ic-menu-manager' ) . '</button></p>';
		echo '</form>';
	}

	/** Media Library picker: hidden ID field, preview, Choose / Remove buttons. */
	private function media_field( $name, $id, $label, $help, $dark = false, $wide = false, $icon = false ) {
		$url = ICMM_Branding::image_url( $id, 'medium' );
		echo '<div class="icmm-media' . ( $dark ? ' is-dark' : '' ) . ( $wide ? ' is-wide' : '' ) . ( $icon ? ' is-icon' : '' ) . '" data-title="' . esc_attr( $label ) . '"' . ( $icon ? ' data-min="512"' : '' ) . '>';
		echo '<span class="icmm-media-label">' . esc_html( $label ) . '</span>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $id ? $id : '' ) . '">';
		echo '<div class="icmm-media-preview">';
		if ( $url ) {
			echo '<img src="' . esc_url( $url ) . '" alt="">';
		} else {
			echo '<span class="icmm-media-empty">' . esc_html__( 'No image chosen', 'ic-menu-manager' ) . '</span>';
		}
		echo '</div>';
		echo '<p class="icmm-media-actions"><button type="button" class="button icmm-media-pick">' . esc_html( $id ? __( 'Change image', 'ic-menu-manager' ) : __( 'Choose image', 'ic-menu-manager' ) ) . '</button> ';
		echo '<button type="button" class="button-link icmm-media-clear"' . ( $id ? '' : ' hidden' ) . '>' . esc_html__( 'Remove', 'ic-menu-manager' ) . '</button></p>';
		echo '<p class="description">' . esc_html( $help ) . '</p>';
		echo '</div>';
	}

	private function colour_field( $name, $value, $label, $help ) {
		echo '<div class="icmm-colour">';
		echo '<label for="icmm-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>';
		echo '<span class="icmm-colour-input"><input type="color" id="icmm-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" data-role="' . esc_attr( $name ) . '"> <code class="icmm-colour-hex">' . esc_html( $value ) . '</code></span>';
		echo '<p class="description">' . esc_html( $help ) . '</p>';
		echo '</div>';
	}

	private function text_field( $name, $value, $label, $placeholder, $max, $type = 'text' ) {
		echo '<div class="icmm-field"><label for="icmm-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>';
		echo '<input type="' . esc_attr( $type ) . '" id="icmm-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '" maxlength="' . (int) $max . '"></div>';
	}

	private function render_order() {
		$catalog = ICMM_Catalog::get();
		$menu    = (array) $catalog['menu'];

		echo '<h2>' . esc_html__( 'Sidebar menu order', 'ic-menu-manager' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Drag the items (or use the ↑ ↓ buttons) to set the order of the top-level wp-admin sidebar. This order applies to everyone on the site. Items hidden by a group simply don\'t appear, and newly-installed plugins are added at the end until you move them.', 'ic-menu-manager' ) . '</p>';

		if ( empty( $menu ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The menu catalog has not been captured yet. Visit any wp-admin page as a full administrator, then reload this page.', 'ic-menu-manager' ) . '</p></div>';
			return;
		}

		// Display order = saved slugs first (still present), then any catalog items
		// not yet in the saved order, so new menus surface at the end.
		$by_slug = array();
		foreach ( $menu as $item ) {
			$by_slug[ $item['slug'] ] = $item;
		}
		$ordered = array();
		foreach ( ICMM_Order::get() as $slug ) {
			if ( isset( $by_slug[ $slug ] ) ) {
				$ordered[] = $by_slug[ $slug ];
				unset( $by_slug[ $slug ] );
			}
		}
		foreach ( $by_slug as $item ) {
			$ordered[] = $item;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-order-form">';
		wp_nonce_field( 'icmm_save_order' );
		echo '<input type="hidden" name="action" value="icmm_save_order">';
		echo '<ul class="icmm-order-list">';
		foreach ( $ordered as $item ) {
			echo '<li class="icmm-order-item" draggable="true" data-slug="' . esc_attr( $item['slug'] ) . '">';
			echo '<span class="dashicons dashicons-menu icmm-order-handle" aria-hidden="true"></span>';
			echo '<span class="icmm-order-title">' . esc_html( $item['title'] ) . '</span>';
			echo '<code class="icmm-order-slug">' . esc_html( $item['slug'] ) . '</code>';
			echo '<span class="icmm-order-moves">';
			echo '<button type="button" class="button icmm-move-up" aria-label="' . esc_attr__( 'Move up', 'ic-menu-manager' ) . '">&uarr;</button> ';
			echo '<button type="button" class="button icmm-move-down" aria-label="' . esc_attr__( 'Move down', 'ic-menu-manager' ) . '">&darr;</button>';
			echo '</span>';
			echo '<input type="hidden" name="order[]" value="' . esc_attr( $item['slug'] ) . '">';
			echo '</li>';
		}
		echo '</ul>';
		echo '<p class="submit">';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Save Order', 'ic-menu-manager' ) . '</button> ';
		echo '<button type="submit" name="reset" value="1" class="button icmm-order-reset">' . esc_html__( 'Reset to default', 'ic-menu-manager' ) . '</button>';
		echo '</p>';
		echo '</form>';
	}

	private function render_assignments() {
		$groups = ICMM_Groups::all();
		if ( empty( $groups ) ) {
			echo '<p>' . esc_html__( 'Create a group first, then assign it here.', 'ic-menu-manager' ) . '</p>';
			return;
		}

		/* Roles */
		echo '<h2>' . esc_html__( 'Roles', 'ic-menu-manager' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'icmm_save_roles' );
		echo '<input type="hidden" name="action" value="icmm_save_roles">';
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>' . esc_html__( 'Role', 'ic-menu-manager' ) . '</th><th>' . esc_html__( 'Group', 'ic-menu-manager' ) . '</th></tr></thead><tbody>';
		$role_groups = ICMM_Groups::role_groups();
		foreach ( self::roles() as $role => $label ) {
			$current = isset( $role_groups[ $role ] ) ? $role_groups[ $role ] : '';
			echo '<tr><td><strong>' . esc_html( $label ) . '</strong>';
			if ( 'administrator' === $role ) {
				echo ' <span class="icmm-warn">' . esc_html__( '— careful: this restricts every administrator, including you.', 'ic-menu-manager' ) . '</span>';
			}
			echo '</td><td>' . $this->group_select( 'role_group[' . esc_attr( $role ) . ']', $current, $groups ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save Role Assignments', 'ic-menu-manager' ) . '</button></p>';
		echo '</form>';

		/* Users with an assignment */
		echo '<h2>' . esc_html__( 'Users', 'ic-menu-manager' ) . '</h2>';
		$assigned = get_users( array( 'meta_key' => ICMM_Groups::USER_META, 'number' => 2000, 'orderby' => 'display_name' ) );
		if ( $assigned ) {
			echo '<table class="wp-list-table widefat fixed striped"><thead><tr><th>' . esc_html__( 'User', 'ic-menu-manager' ) . '</th><th>' . esc_html__( 'Role(s)', 'ic-menu-manager' ) . '</th><th>' . esc_html__( 'Group', 'ic-menu-manager' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $assigned as $u ) {
				$gid = ICMM_Groups::user_group( $u->ID );
				echo '<tr><td><strong>' . esc_html( $u->display_name ) . '</strong> <span class="description">' . esc_html( $u->user_email ) . '</span></td>';
				echo '<td>' . esc_html( self::user_roles_label( $u ) ) . '</td>';
				echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-inline">';
				wp_nonce_field( 'icmm_save_user' );
				echo '<input type="hidden" name="action" value="icmm_save_user">';
				echo '<input type="hidden" name="user_id" value="' . esc_attr( $u->ID ) . '">';
				echo $this->group_select( 'group_id', $gid, $groups );
				echo ' <button type="submit" class="button">' . esc_html__( 'Update', 'ic-menu-manager' ) . '</button>';
				echo '</form></td><td></td></tr>';
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'No users have a group assigned yet.', 'ic-menu-manager' ) . '</p>';
		}

		/* Assign one or more users at once */
		echo '<h3>' . esc_html__( 'Assign users', 'ic-menu-manager' ) . '</h3>';

		// Server-side role filter — narrows a large membership list to the people
		// you actually assign (e.g. just Administrators), so the row cap can't hide
		// them. Reloads the page with ?icmm_role=… and queries only that role.
		$role_filter = isset( $_GET['icmm_role'] ) ? sanitize_key( wp_unslash( $_GET['icmm_role'] ) ) : '';
		$roles       = self::roles();
		if ( ! isset( $roles[ $role_filter ] ) ) {
			$role_filter = '';
		}
		echo '<form method="get" class="icmm-role-filter">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<input type="hidden" name="tab" value="assignments">';
		echo '<label for="icmm-role">' . esc_html__( 'Filter by role:', 'ic-menu-manager' ) . ' </label>';
		echo '<select name="icmm_role" id="icmm-role" onchange="this.form.submit()">';
		echo '<option value="">' . esc_html__( 'All roles', 'ic-menu-manager' ) . '</option>';
		foreach ( $roles as $rk => $rlabel ) {
			echo '<option value="' . esc_attr( $rk ) . '" ' . selected( $role_filter, $rk, false ) . '>' . esc_html( $rlabel ) . '</option>';
		}
		echo '</select> <noscript><button type="submit" class="button">' . esc_html__( 'Filter', 'ic-menu-manager' ) . '</button></noscript>';
		echo '</form>';

		$cap        = 2000;
		$query_args = array( 'orderby' => 'display_name', 'order' => 'ASC', 'number' => $cap + 1 );
		if ( $role_filter ) {
			$query_args['role'] = $role_filter;
		}
		$assign_users = get_users( $query_args );
		$truncated    = count( $assign_users ) > $cap;
		if ( $truncated ) {
			$assign_users = array_slice( $assign_users, 0, $cap );
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="icmm-bulk-assign">';
		wp_nonce_field( 'icmm_bulk_assign' );
		echo '<input type="hidden" name="action" value="icmm_bulk_assign">';
		echo '<p><input type="search" class="icmm-user-filter" placeholder="' . esc_attr__( 'Filter this list by name or role…', 'ic-menu-manager' ) . '" autocomplete="off"></p>';
		echo '<select name="user_ids[]" multiple size="12" class="icmm-user-multiselect" required>';
		foreach ( $assign_users as $u ) {
			echo '<option value="' . esc_attr( $u->ID ) . '">' . esc_html( $u->display_name . ' (' . $u->user_login . ') — ' . self::user_roles_label( $u ) ) . '</option>';
		}
		echo '</select>';
		echo '<p class="description">' . esc_html( sprintf(
			/* translators: %d: number of users shown */
			_n( 'Showing %d user.', 'Showing %d users.', count( $assign_users ), 'ic-menu-manager' ),
			count( $assign_users )
		) );
		if ( $truncated ) {
			echo ' ' . esc_html__( 'List truncated at 2000 — use the role filter above to narrow it.', 'ic-menu-manager' );
		}
		echo '</p>';
		echo '<p class="icmm-bulk-controls"><button type="button" class="button icmm-select-all">' . esc_html__( 'Select all shown', 'ic-menu-manager' ) . '</button> ';
		echo '<button type="button" class="button icmm-select-none">' . esc_html__( 'Clear selection', 'ic-menu-manager' ) . '</button></p>';
		echo '<p>' . esc_html__( 'Assign group:', 'ic-menu-manager' ) . ' ' . $this->group_select( 'group_id', '', $groups );
		echo ' <button type="submit" class="button button-primary">' . esc_html__( 'Assign to selected', 'ic-menu-manager' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Hold Ctrl (Cmd on Mac) to pick several, or drag across names. Choosing “— None —” removes the group from the selected users.', 'ic-menu-manager' ) . '</p>';
		echo '</form>';
	}

	private function group_select( $name, $selected, $groups ) {
		$html  = '<select name="' . esc_attr( $name ) . '">';
		$html .= '<option value="">' . esc_html__( '— None —', 'ic-menu-manager' ) . '</option>';
		foreach ( $groups as $id => $g ) {
			$html .= '<option value="' . esc_attr( $id ) . '" ' . selected( $selected, $id, false ) . '>' . esc_html( $g['name'] ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}
}
