<?php
/**
 * Admin Branding (v1.4.0): per-site logo, colours, branded login page,
 * branded sidebar / admin bar / footer, and the data the branded dashboard uses.
 *
 * Off by default. Nothing here runs until option icmm_branding exists with
 * enabled = true, so sites updating from v1.3.0 look exactly the same.
 * Inside wp-admin it only applies to users whose group has "Use the branded
 * look" ticked; ICMM_SAFE_MODE turns everything off.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ICMM_Branding {

	const OPTION = 'icmm_branding';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function hooks() {
		// Login page: branded for everyone once switched on (nobody is signed in yet).
		add_filter( 'login_body_class', array( $this, 'login_body_class' ) );
		add_action( 'login_enqueue_scripts', array( $this, 'login_assets' ) );
		add_action( 'login_header', array( $this, 'login_hero' ) );
		add_action( 'login_footer', array( $this, 'login_support' ) );
		add_filter( 'login_headerurl', array( $this, 'login_logo_url' ) );
		add_filter( 'login_headertext', array( $this, 'login_logo_text' ) );
		add_filter( 'login_site_html_link', array( $this, 'login_back_link' ) );

		// Inside wp-admin: only for users in a group with the branded look.
		add_filter( 'admin_body_class', array( $this, 'admin_body_class' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 1000 );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ), 99 );
		add_filter( 'update_footer', array( $this, 'footer_version' ), 99 );
	}

	/* ---------------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'enabled'         => false,
			'logo_light_id'   => 0,
			'logo_dark_id'    => 0,
			'colour_main'     => '#1e293b',
			'colour_accent'   => '#2271b1',
			'login_photo_id'  => 0,
			'login_label'     => '',
			'login_headline'  => '',
			'login_back_link' => true,
			'site_photo_id'   => 0,
			'site_url'        => '',
			'support_heading' => '',
			'support_phone'   => '',
			'support_email'   => '',
			'support_text'    => '',
		);
	}

	/** Saved settings merged over the defaults. No option saved = branding off. */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return self::normalise( is_array( $saved ) ? $saved : array() );
	}

	public static function save( $raw ) {
		update_option( self::OPTION, self::normalise( $raw ), false );
	}

	/** Clean every value so only safe, expected data is ever stored or printed. */
	public static function normalise( $raw ) {
		$d   = self::defaults();
		$out = array();

		$out['enabled']         = ! empty( $raw['enabled'] );
		$out['login_back_link'] = array_key_exists( 'login_back_link', $raw ) ? ! empty( $raw['login_back_link'] ) : $d['login_back_link'];

		foreach ( array( 'logo_light_id', 'logo_dark_id', 'login_photo_id', 'site_photo_id' ) as $key ) {
			$id          = isset( $raw[ $key ] ) ? absint( $raw[ $key ] ) : 0;
			$out[ $key ] = ( $id && wp_attachment_is_image( $id ) ) ? $id : 0;
		}

		foreach ( array( 'colour_main', 'colour_accent' ) as $key ) {
			$hex         = isset( $raw[ $key ] ) ? sanitize_hex_color( $raw[ $key ] ) : '';
			$out[ $key ] = $hex ? strtolower( $hex ) : $d[ $key ];
		}

		$text = array(
			'login_label'     => 40,
			'login_headline'  => 120,
			'support_heading' => 60,
			'support_phone'   => 40,
			'support_text'    => 200,
		);
		foreach ( $text as $key => $max ) {
			$val         = isset( $raw[ $key ] ) ? sanitize_text_field( $raw[ $key ] ) : '';
			$out[ $key ] = mb_substr( $val, 0, $max );
		}

		$email                = isset( $raw['support_email'] ) ? sanitize_email( $raw['support_email'] ) : '';
		$out['support_email'] = is_email( $email ) ? $email : '';

		$url             = isset( $raw['site_url'] ) ? esc_url_raw( trim( (string) $raw['site_url'] ), array( 'http', 'https' ) ) : '';
		$out['site_url'] = $url;

		return $out;
	}

	/** Branding switched on for this site (and not in safe mode). */
	public static function enabled() {
		if ( defined( 'ICMM_SAFE_MODE' ) && ICMM_SAFE_MODE ) {
			return false;
		}
		$s = self::get();
		return $s['enabled'];
	}

	/** The current user gets the branded admin: switched on + their group has it ticked. */
	public static function applies_to_current_user() {
		if ( ! self::enabled() || ! is_user_logged_in() ) {
			return false;
		}
		$group = ICMM_Restrictions::instance()->current_group();
		return $group && ! empty( $group['branded'] );
	}

	/** The public website address: the setting, else the WordPress home URL. */
	public static function website_url() {
		$s = self::get();
		return $s['site_url'] ? $s['site_url'] : home_url( '/' );
	}

	/** "philipyeates.co.uk" from a full URL, for display. */
	public static function website_host() {
		$host = wp_parse_url( self::website_url(), PHP_URL_HOST );
		return $host ? preg_replace( '/^www\./i', '', $host ) : '';
	}

	public static function image_url( $id, $size = 'full' ) {
		$url = $id ? wp_get_attachment_image_url( $id, $size ) : '';
		return $url ? $url : '';
	}

	/* ---------------------------------------------------------------------
	 * Colours
	 * ------------------------------------------------------------------- */

	private static function rgb( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	private static function hex( $rgb ) {
		return sprintf( '#%02x%02x%02x', max( 0, min( 255, round( $rgb[0] ) ) ), max( 0, min( 255, round( $rgb[1] ) ) ), max( 0, min( 255, round( $rgb[2] ) ) ) );
	}

	/** Blend $hex towards $with by $amount (0 = unchanged, 1 = $with). */
	private static function mix( $hex, $with, $amount ) {
		$a = self::rgb( $hex );
		$b = self::rgb( $with );
		return self::hex(
			array(
				$a[0] + ( $b[0] - $a[0] ) * $amount,
				$a[1] + ( $b[1] - $a[1] ) * $amount,
				$a[2] + ( $b[2] - $a[2] ) * $amount,
			)
		);
	}

	private static function luminance( $hex ) {
		$out = array();
		foreach ( self::rgb( $hex ) as $c ) {
			$c     = $c / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}

	public static function contrast( $a, $b ) {
		$l1 = self::luminance( $a );
		$l2 = self::luminance( $b );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	/** White text if it's readable on $bg (WCAG AA, 4.5:1), otherwise near-black. */
	private static function text_on( $bg ) {
		return self::contrast( $bg, '#ffffff' ) >= 4.5 ? '#ffffff' : '#1d2327';
	}

	/** Every colour the stylesheets need, worked out from the two chosen colours. */
	public static function palette( $s = null ) {
		$s      = $s ? $s : self::get();
		$main   = $s['colour_main'];
		$accent = $s['colour_accent'];

		$on_main   = self::text_on( $main );
		$on_accent = self::text_on( $accent );
		$muted_rgb = '#ffffff' === $on_main ? '255,255,255' : '29,35,39';

		// Links on white need 4.5:1 too: darken the accent until they do.
		$link = $accent;
		for ( $i = 0; $i < 10 && self::contrast( $link, '#ffffff' ) < 4.5; $i++ ) {
			$link = self::mix( $link, '#000000', 0.12 );
		}

		return array(
			'main'          => $main,
			'main-hover'    => self::mix( $main, $on_main, 0.1 ),
			'main-deep'     => self::mix( $main, '#000000', 0.22 ),
			'on-main'       => $on_main,
			'on-main-muted' => 'rgba(' . $muted_rgb . ',.78)',
			'on-main-faint' => 'rgba(' . $muted_rgb . ',.16)',
			'accent'        => $accent,
			'accent-dark'   => self::mix( $accent, '#000000', 0.18 ),
			'accent-soft'   => self::mix( $accent, '#ffffff', 0.88 ),
			'accent-faint'  => self::mix( $accent, '#ffffff', 0.93 ),
			'accent-stroke' => self::mix( $accent, '#ffffff', 0.6 ),
			'accent-rgb'    => implode( ',', self::rgb( $accent ) ),
			'on-accent'     => $on_accent,
			'link'          => $link,
			'page'          => self::mix( $accent, '#ffffff', 0.96 ),
			// A pale main colour would give an invisible border: use WordPress grey then.
			'line'          => self::contrast( $main, '#ffffff' ) >= 3 ? self::mix( $main, '#ffffff', 0.86 ) : '#dcdcde',
		);
	}

	/** A CSS url() value made safe for use inside a custom property. */
	private static function css_url( $url ) {
		$url = str_replace( array( '"', '\\', "\n", "\r", '<', '>' ), '', esc_url_raw( $url ) );
		return $url ? 'url("' . $url . '")' : 'none';
	}

	/** :root custom properties for the colours (and logos / photo). */
	private static function css_vars( $selector ) {
		$s    = self::get();
		$vars = array();
		foreach ( self::palette( $s ) as $key => $val ) {
			$vars[] = '--icmm-' . $key . ':' . $val;
		}
		$vars[] = '--icmm-logo-dark:' . self::css_url( self::image_url( $s['logo_dark_id'], 'medium_large' ) );
		$vars[] = '--icmm-logo-light:' . self::css_url( self::image_url( $s['logo_light_id'], 'medium_large' ) );
		$vars[] = '--icmm-login-photo:' . self::css_url( self::image_url( $s['login_photo_id'], 'large' ) );
		return $selector . '{' . implode( ';', $vars ) . '}';
	}

	/* ---------------------------------------------------------------------
	 * Login page
	 * ------------------------------------------------------------------- */

	/** The small re-login pop-up inside wp-admin keeps the plain look. */
	private function login_branded() {
		return self::enabled() && empty( $GLOBALS['interim_login'] );
	}

	public function login_body_class( $classes ) {
		if ( $this->login_branded() ) {
			$classes[] = 'icmm-login';
			$s         = self::get();
			if ( ! $s['logo_light_id'] ) {
				$classes[] = 'icmm-login-no-logo';
			}
		}
		return $classes;
	}

	public function login_assets() {
		if ( ! $this->login_branded() ) {
			return;
		}
		wp_enqueue_style( 'icmm-login', ICMM_URL . 'assets/branding-login.css', array( 'login' ), ICMM_VERSION );
		wp_add_inline_style( 'icmm-login', self::css_vars( 'body.icmm-login' ) );
	}

	/** Photo panel with the logo, label and headline (left half on desktop). */
	public function login_hero() {
		if ( ! $this->login_branded() ) {
			return;
		}
		$s    = self::get();
		$logo = self::image_url( $s['logo_dark_id'], 'medium_large' );

		echo '<aside class="icmm-login-hero" aria-label="' . esc_attr( get_bloginfo( 'name' ) ) . '">';
		echo '<div class="icmm-login-hero-inner">';
		if ( $logo ) {
			echo '<img class="icmm-login-hero-logo" src="' . esc_url( $logo ) . '" alt="' . esc_attr( get_bloginfo( 'name' ) ) . '">';
		} else {
			echo '<p class="icmm-login-hero-name">' . esc_html( get_bloginfo( 'name' ) ) . '</p>';
		}
		if ( $s['login_label'] || $s['login_headline'] ) {
			echo '<div class="icmm-login-hero-text">';
			if ( $s['login_label'] ) {
				echo '<p class="icmm-login-hero-label">' . esc_html( $s['login_label'] ) . '</p>';
			}
			if ( $s['login_headline'] ) {
				echo '<p class="icmm-login-hero-headline">' . esc_html( $s['login_headline'] ) . '</p>';
			}
			echo '</div>';
		}
		echo '</div>';
		echo '</aside>';
	}

	public function login_support() {
		if ( ! $this->login_branded() ) {
			return;
		}
		$line = $this->support_line();
		if ( $line ) {
			echo '<p class="icmm-login-support">' . esc_html__( 'Trouble signing in?', 'ic-menu-manager' ) . ' ' . $line . '</p>'; // Escaped in support_line().
		}
	}

	public function login_logo_url( $url ) {
		return $this->login_branded() ? self::website_url() : $url;
	}

	public function login_logo_text( $text ) {
		return $this->login_branded() ? get_bloginfo( 'name' ) : $text;
	}

	/** "Back to philipyeates.co.uk", pointing at the real public site. */
	public function login_back_link( $html ) {
		if ( ! $this->login_branded() ) {
			return $html;
		}
		$s = self::get();
		if ( ! $s['login_back_link'] ) {
			return '';
		}
		$host = self::website_host();
		/* translators: %s: website address, e.g. example.co.uk */
		$label = $host ? sprintf( __( 'Back to %s', 'ic-menu-manager' ), $host ) : __( 'Back to the website', 'ic-menu-manager' );
		return '<a href="' . esc_url( self::website_url() ) . '">' . esc_html( '← ' . $label ) . '</a>';
	}

	/* ---------------------------------------------------------------------
	 * wp-admin
	 * ------------------------------------------------------------------- */

	public function admin_body_class( $classes ) {
		if ( self::applies_to_current_user() ) {
			$classes .= ' icmm-branded';
			$s        = self::get();
			if ( $s['logo_dark_id'] ) {
				$classes .= ' icmm-has-logo';
			}
		}
		return $classes;
	}

	public function admin_assets() {
		if ( ! self::applies_to_current_user() ) {
			return;
		}
		wp_enqueue_style( 'icmm-branding', ICMM_URL . 'assets/branding.css', array( 'dashicons' ), ICMM_VERSION );
		wp_add_inline_style( 'icmm-branding', self::css_vars( 'body.icmm-branded' ) );
	}

	/** "View the website" in the top bar, pointing at the real public site. */
	public function admin_bar( $wp_admin_bar ) {
		if ( ! is_admin() || ! self::applies_to_current_user() ) {
			return;
		}
		$wp_admin_bar->add_node(
			array(
				'id'     => 'icmm-view-site',
				'parent' => 'top-secondary',
				'title'  => '<span class="ab-label">' . esc_html__( 'View the website', 'ic-menu-manager' ) . '</span>',
				'href'   => self::website_url(),
				'meta'   => array(
					'target' => '_blank',
					'rel'    => 'noopener',
				),
			)
		);
	}

	public function footer_text( $text ) {
		if ( ! self::applies_to_current_user() ) {
			return $text;
		}
		$out  = '<span class="icmm-footer">';
		$out .= esc_html__( 'Website by Internet Creation', 'ic-menu-manager' );
		$line = $this->support_line();
		if ( $line ) {
			$out .= ' <span aria-hidden="true">·</span> ' . esc_html__( 'Need a hand?', 'ic-menu-manager' ) . ' ' . $line;
		}
		$out .= '</span>';
		return $out;
	}

	public function footer_version( $text ) {
		return self::applies_to_current_user() ? '' : $text;
	}

	/** "01383 000000 · help@example.com" as safe links, or '' if neither is set. */
	public function support_line() {
		$s     = self::get();
		$parts = array();
		if ( $s['support_phone'] ) {
			$tel     = preg_replace( '/[^0-9+]/', '', $s['support_phone'] );
			$parts[] = '<a href="' . esc_attr( 'tel:' . $tel ) . '">' . esc_html( $s['support_phone'] ) . '</a>';
		}
		if ( $s['support_email'] ) {
			$parts[] = '<a href="' . esc_attr( 'mailto:' . antispambot( $s['support_email'] ) ) . '">' . esc_html( antispambot( $s['support_email'] ) ) . '</a>';
		}
		return implode( ' <span aria-hidden="true">·</span> ', $parts );
	}
}
