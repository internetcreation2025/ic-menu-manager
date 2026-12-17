<?php
/**
 * Client dashboard (v1.3.0): per group, hide admin notices and replace the
 * default Dashboard with a greeting + shortcut tiles to the main sidebar sections.
 *
 * Tiles are built from the live $menu / $submenu at request time, which the
 * group has already pruned and ICMM_Order has already sorted, so a tile can
 * never point at a blocked page and always follows the site's Menu Order.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ICMM_Dashboard {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hooks() {
		// in_admin_header fires just before admin-header.php prints the notice hooks.
		add_action( 'in_admin_header', array( $this, 'maybe_hide_notices' ), PHP_INT_MAX );
		add_action( 'load-index.php', array( $this, 'maybe_render_dashboard' ) );
	}

	/* ---- Notices ---- */

	public function maybe_hide_notices() {
		$group = ICMM_Restrictions::instance()->current_group();
		if ( ! $group || empty( $group['hide_notices'] ) ) {
			return;
		}
		foreach ( array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' ) as $hook ) {
			remove_all_actions( $hook );
		}
		// Our own "no access" message still matters to the client.
		add_action( 'admin_notices', array( ICMM_Restrictions::instance(), 'blocked_notice' ) );
	}

	/* ---- Dashboard ---- */

	/**
	 * Replace the plain Dashboard (not index.php?page=… plugin screens) with the
	 * tile page, rendered between the standard admin header and footer.
	 */
	public function maybe_render_dashboard() {
		if ( ! empty( $_GET['page'] ) ) {
			return;
		}
		$group = ICMM_Restrictions::instance()->current_group();
		if ( ! $group || empty( $group['dashboard'] ) ) {
			return;
		}

		global $title, $parent_file;
		$title       = __( 'Dashboard', 'ic-menu-manager' );
		$parent_file = 'index.php';

		// Branded look (v1.4.0): its styles come with branding.css.
		$branded = ICMM_Branding::applies_to_current_user();
		if ( ! $branded ) {
			wp_enqueue_style( 'icmm-dashboard', ICMM_URL . 'assets/dashboard.css', array( 'dashicons' ), ICMM_VERSION );
		}

		require_once ABSPATH . 'wp-admin/admin-header.php';
		if ( $branded ) {
			$this->render_branded( $group );
		} else {
			$this->render( $group );
		}
		require_once ABSPATH . 'wp-admin/admin-footer.php';
		exit;
	}

	/** "Good morning, Angela" in the site's time zone. */
	private function greeting() {
		$user = wp_get_current_user();
		$name = $user->first_name ? $user->first_name : $user->display_name;
		$hour = (int) current_time( 'G' );
		if ( $hour < 12 ) {
			$greeting = __( 'Good morning', 'ic-menu-manager' );
		} elseif ( $hour < 18 ) {
			$greeting = __( 'Good afternoon', 'ic-menu-manager' );
		} else {
			$greeting = __( 'Good evening', 'ic-menu-manager' );
		}
		return $greeting . ', ' . $name;
	}

	private function notice_css( $group ) {
		if ( ! empty( $group['hide_notices'] ) ) {
			// Catches notices that JavaScript injects after the page has loaded.
			echo '<style>#wpbody-content .notice:not(.icmm-notice),#wpbody-content .update-nag,#wpbody-content .updated,#wpbody-content .error{display:none!important}</style>';
		}
	}

	private function render( $group ) {
		$tiles = $this->tiles( (array) $group['dashboard_tiles'] );
		$this->notice_css( $group );

		echo '<div class="wrap icmm-dash">';
		echo '<header class="icmm-dash-head">';
		echo '<div class="icmm-dash-intro">';
		echo '<p class="icmm-dash-site">' . esc_html( get_bloginfo( 'name' ) ) . '</p>';
		echo '<h1 class="icmm-dash-title">' . esc_html( $this->greeting() ) . '</h1>';
		echo '</div>';
		echo '<a class="button icmm-dash-view" href="' . esc_url( home_url( '/' ) ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'View website', 'ic-menu-manager' )
			. ' <span class="dashicons dashicons-external" aria-hidden="true"></span></a>';
		echo '</header>';
		echo '<hr class="wp-header-end">';

		if ( empty( $tiles ) ) {
			echo '<div class="icmm-dash-empty"><p>' . esc_html__( 'No shortcuts have been set up yet.', 'ic-menu-manager' ) . '</p></div>';
		} else {
			echo '<nav class="icmm-tiles" aria-label="' . esc_attr__( 'Shortcuts', 'ic-menu-manager' ) . '">';
			foreach ( $tiles as $i => $tile ) {
				echo '<a class="icmm-tile" href="' . esc_url( $tile['url'] ) . '" style="--icmm-i:' . (int) $i . '">';
				echo $this->icon_html( $tile['icon'] ); // Escaped inside icon_html().
				echo '<span class="icmm-tile-label">' . esc_html( $tile['title'] ) . '</span>';
				echo '<span class="dashicons dashicons-arrow-right-alt2 icmm-tile-arrow" aria-hidden="true"></span>';
				echo '</a>';
			}
			echo '</nav>';
		}

		echo '</div>';
	}

	/**
	 * The ticked sections this user can actually see, in live sidebar order.
	 *
	 * @param string[] $wanted Top-level menu slugs ticked for the group.
	 * @return array[] { title, url, icon }
	 */
	private function tiles( $wanted ) {
		global $menu, $submenu;
		$out = array();
		if ( empty( $wanted ) || ! is_array( $menu ) ) {
			return $out;
		}
		foreach ( $menu as $item ) {
			if ( empty( $item[2] ) || ! in_array( $item[2], $wanted, true ) ) {
				continue;
			}
			if ( ! empty( $item[1] ) && ! current_user_can( $item[1] ) ) {
				continue;
			}
			$url = $this->menu_url( $item[2], isset( $submenu[ $item[2] ] ) ? $submenu[ $item[2] ] : array() );
			if ( ! $url ) {
				continue;
			}
			$out[] = array(
				'slug'  => $item[2],
				'title' => $this->clean_title( isset( $item[0] ) ? $item[0] : $item[2] ),
				'url'   => $url,
				'icon'  => isset( $item[6] ) ? (string) $item[6] : '',
			);
		}
		return $out;
	}

	/**
	 * Where the sidebar links a top-level item: its first accessible submenu
	 * item, else itself. Mirrors wp-admin/menu-header.php.
	 */
	private function menu_url( $slug, $subs ) {
		$target = $slug;
		$parent = 'admin.php';
		foreach ( (array) $subs as $sub ) {
			if ( ! empty( $sub[2] ) && ( empty( $sub[1] ) || current_user_can( $sub[1] ) ) ) {
				$target = $sub[2];
				$parent = $slug;
				break;
			}
		}

		if ( preg_match( '#^https?://#i', $target ) ) {
			return $target;
		}

		$file = strtok( $target, '?' );
		$hook = get_plugin_page_hook( $target, $parent );
		if ( $hook || ( 'index.php' !== $target && file_exists( WP_PLUGIN_DIR . '/' . $file ) && ! file_exists( ABSPATH . 'wp-admin/' . $file ) ) ) {
			return admin_url( 'admin.php?page=' . $target );
		}
		return admin_url( $target );
	}

	/** The section's own sidebar icon: a dashicon, an inline SVG or an image URL. */
	private function icon_html( $icon ) {
		if ( 0 === strpos( $icon, 'dashicons-' ) ) {
			return '<span class="icmm-tile-icon"><span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span></span>';
		}
		if ( preg_match( '#^data:image/svg\+xml;base64,[A-Za-z0-9+/=]+$#', $icon ) ) {
			// Used as a mask so every SVG takes the tile's accent colour.
			return '<span class="icmm-tile-icon"><span class="icmm-tile-svg" style="--icmm-svg:url(' . esc_attr( $icon ) . ')" aria-hidden="true"></span></span>';
		}
		if ( preg_match( '#^https?://#i', $icon ) ) {
			return '<span class="icmm-tile-icon"><img src="' . esc_url( $icon ) . '" alt=""></span>';
		}
		return '<span class="icmm-tile-icon"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span></span>';
	}

	/* ---- Branded dashboard (v1.4.0) ---- */

	private function render_branded( $group ) {
		$s         = ICMM_Branding::get();
		$tile_text = (array) $group['tile_text'];
		$tiles     = $this->tiles( (array) $group['dashboard_tiles'] );
		$this->notice_css( $group );

		echo '<div class="wrap icmm-bd">';
		echo '<header class="icmm-bd-head">';
		echo '<p class="icmm-bd-eyebrow">' . esc_html( $this->greeting() ) . '</p>';
		echo '<h1 class="icmm-bd-title">' . esc_html__( 'What would you like to update today?', 'ic-menu-manager' ) . '</h1>';
		echo '<p class="icmm-bd-sub">' . esc_html__( 'Choose an area below to make a change.', 'ic-menu-manager' ) . '</p>';
		echo '</header>';
		echo '<hr class="wp-header-end">';

		echo '<div class="icmm-bd-layout">';

		/* Tiles */
		if ( empty( $tiles ) ) {
			echo '<div class="icmm-bd-empty"><p>' . esc_html__( 'No shortcuts have been set up yet. Use the menu on the left to get around.', 'ic-menu-manager' ) . '</p></div>';
		} else {
			echo '<nav class="icmm-bd-tiles" aria-label="' . esc_attr__( 'Shortcuts', 'ic-menu-manager' ) . '">';
			foreach ( $tiles as $i => $tile ) {
				$text  = isset( $tile_text[ $tile['slug'] ] ) ? $tile_text[ $tile['slug'] ] : array();
				$label = ! empty( $text['label'] ) ? $text['label'] : $tile['title'];
				$count = $this->count_for( $tile['slug'] );
				echo '<a class="icmm-bd-tile" href="' . esc_url( $tile['url'] ) . '" style="--icmm-i:' . (int) $i . '">';
				echo $this->icon_html( $tile['icon'] ); // Escaped inside icon_html().
				echo '<span class="icmm-bd-tile-label">' . esc_html( $label ) . '</span>';
				if ( ! empty( $text['desc'] ) ) {
					echo '<span class="icmm-bd-tile-desc">' . esc_html( $text['desc'] ) . '</span>';
				}
				if ( $count ) {
					echo '<span class="icmm-bd-tile-count">' . esc_html( $count ) . '</span>';
				}
				echo '<span class="dashicons dashicons-arrow-right-alt2 icmm-bd-tile-arrow" aria-hidden="true"></span>';
				echo '</a>';
			}
			echo '</nav>';
		}

		echo '<div class="icmm-bd-side">';

		/* Live website card */
		$photo = ICMM_Branding::image_url( $s['site_photo_id'], 'large' );
		$host  = ICMM_Branding::website_host();
		echo '<section class="icmm-bd-card icmm-bd-live">';
		if ( $photo ) {
			echo '<img class="icmm-bd-live-photo" src="' . esc_url( $photo ) . '" alt="">';
		}
		echo '<div class="icmm-bd-card-body">';
		echo '<h2>' . esc_html__( 'Your website is live', 'ic-menu-manager' ) . '</h2>';
		if ( $host ) {
			echo '<p class="icmm-bd-host"><span class="icmm-bd-dot" aria-hidden="true"></span>' . esc_html( $host ) . '</p>';
		}
		echo '<a class="icmm-bd-button" href="' . esc_url( ICMM_Branding::website_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'View the website', 'ic-menu-manager' ) . ' <span class="dashicons dashicons-external" aria-hidden="true"></span><span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ic-menu-manager' ) . '</span></a>';
		echo '</div></section>';

		/*
		 * Card slot: a site's own plugin can add cards here (for example visitor numbers).
		 * Each callback echoes <section class="icmm-bd-card"><div class="icmm-bd-card-body">…</div></section>.
		 */
		do_action( 'icmm_dashboard_cards', $group );

		/* Recently updated */
		$recent = $this->recent( $tile_text );
		if ( $recent ) {
			echo '<section class="icmm-bd-card icmm-bd-recent"><div class="icmm-bd-card-body">';
			echo '<h2>' . esc_html__( 'Recently updated', 'ic-menu-manager' ) . '</h2><ul>';
			foreach ( $recent as $row ) {
				echo '<li><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['title'] ) . '</a>';
				echo '<span>' . esc_html( $row['type'] . ' · ' . $row['when'] ) . '</span></li>';
			}
			echo '</ul></div></section>';
		}

		/* Support */
		$line = ICMM_Branding::instance()->support_line();
		if ( $line || $s['support_text'] ) {
			$heading = $s['support_heading'] ? $s['support_heading'] : __( 'Need a hand?', 'ic-menu-manager' );
			echo '<section class="icmm-bd-card icmm-bd-support"><div class="icmm-bd-card-body">';
			echo '<h2>' . esc_html( $heading ) . '</h2>';
			if ( $s['support_text'] ) {
				echo '<p>' . esc_html( $s['support_text'] ) . '</p>';
			}
			if ( $line ) {
				echo '<p class="icmm-bd-support-line">' . $line . '</p>'; // Escaped in support_line().
			}
			echo '</div></section>';
		}

		echo '</div>'; // side
		echo '</div>'; // layout
		echo '</div>';
	}

	/** The post type a sidebar slug lists: edit.php → post, edit.php?post_type=x → x. */
	private function post_type_for( $slug ) {
		if ( 'edit.php' === $slug ) {
			return 'post';
		}
		if ( preg_match( '#^edit\.php\?post_type=([a-z0-9_\-]+)$#i', $slug, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * "3 published" for post-type sections, "12 files" for Media, else ''.
	 * Private types (e.g. contact-form enquiries) never appear on the website,
	 * so "published" means nothing for them; they get no count.
	 */
	private function count_for( $slug ) {
		if ( 'upload.php' === $slug ) {
			$n = (int) wp_count_posts( 'attachment' )->inherit;
			/* translators: %s: number of files */
			return sprintf( _n( '%s file', '%s files', $n, 'ic-menu-manager' ), number_format_i18n( $n ) );
		}
		$type = $this->post_type_for( $slug );
		if ( ! $type || ! post_type_exists( $type ) ) {
			return '';
		}
		$object = get_post_type_object( $type );
		if ( ! $object->public && ! $object->publicly_queryable ) {
			return '';
		}
		$n = (int) wp_count_posts( $type )->publish;
		if ( 0 === $n ) {
			return __( 'Nothing published yet', 'ic-menu-manager' );
		}
		/* translators: %s: number of published items */
		return sprintf( _n( '%s published', '%s published', $n, 'ic-menu-manager' ), number_format_i18n( $n ) );
	}

	/**
	 * The last 5 things this user can edit, from post types whose list screen
	 * is in their (already pruned) sidebar, so blocked areas never appear.
	 */
	private function recent( $tile_text ) {
		global $menu, $submenu;
		$slugs = array();
		foreach ( (array) $menu as $item ) {
			if ( ! empty( $item[2] ) ) {
				$slugs[] = $item[2];
			}
		}
		foreach ( (array) $submenu as $subs ) {
			foreach ( (array) $subs as $sub ) {
				if ( ! empty( $sub[2] ) ) {
					$slugs[] = $sub[2];
				}
			}
		}

		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $pt ) {
			if ( 'attachment' === $pt->name ) {
				continue;
			}
			$list = 'post' === $pt->name ? 'edit.php' : 'edit.php?post_type=' . $pt->name;
			if ( ! in_array( $list, $slugs, true ) || ! current_user_can( $pt->cap->edit_posts ) ) {
				continue;
			}
			$types[ $pt->name ] = ! empty( $tile_text[ $list ]['label'] ) ? $tile_text[ $list ]['label'] : $pt->labels->name;
		}
		if ( ! $types ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'           => array_keys( $types ),
				'post_status'         => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'orderby'             => 'modified',
				'order'               => 'DESC',
				'posts_per_page'      => 10,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);

		$out = array();
		foreach ( $posts as $post ) {
			if ( count( $out ) >= 5 ) {
				break;
			}
			$url = get_edit_post_link( $post->ID, 'raw' );
			if ( ! $url || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$title = trim( wp_strip_all_tags( get_the_title( $post ) ) );
			$out[] = array(
				'title' => '' !== $title ? html_entity_decode( $title, ENT_QUOTES ) : __( '(no title)', 'ic-menu-manager' ),
				'url'   => $url,
				'type'  => $types[ $post->post_type ],
				/* translators: %s: time, e.g. 2 hours */
				'when'  => sprintf( __( '%s ago', 'ic-menu-manager' ), human_time_diff( (int) get_post_modified_time( 'U', true, $post ), time() ) ),
			);
		}
		return $out;
	}

	/** Strip WordPress count bubbles / markup from a menu title. */
	private function clean_title( $title ) {
		$title = preg_replace( '/<span[^>]*>.*?<\/span>/is', '', (string) $title );
		$title = wp_strip_all_tags( $title );
		return trim( html_entity_decode( $title, ENT_QUOTES ) );
	}
}
