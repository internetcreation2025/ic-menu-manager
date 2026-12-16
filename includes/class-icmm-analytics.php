<?php
/**
 * Google Analytics summary for the branded dashboard (v1.6.0).
 *
 * WordPress asks Google's Analytics Data API for the last 28 days directly,
 * signed in as a service account (a robot Google login given Viewer access
 * to the GA4 property). No libraries: the sign-in token is a JWT signed with
 * openssl, and both calls use wp_remote_post. Results are cached so the
 * dashboard stays fast and Google is asked a few times a day at most.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ICMM_Analytics {

	const OPTION    = 'icmm_analytics';
	const CACHE     = 'icmm_ga_summary';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;
	const FAIL_TTL  = 15 * MINUTE_IN_SECONDS;

	/** Saved settings: GA4 property ID and the service account key (JSON text). */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), array( 'property_id' => '', 'key' => '' ) );
	}

	public static function configured() {
		$s = self::get();
		return '' !== $s['property_id'] && '' !== $s['key'];
	}

	/** The service account's email, to show which key is saved (the key itself is never shown). */
	public static function key_email() {
		$key = json_decode( self::get()['key'], true );
		return is_array( $key ) && ! empty( $key['client_email'] ) ? $key['client_email'] : '';
	}

	/**
	 * Saves the settings. An empty key box keeps the saved key; $remove_key deletes it.
	 * Returns an error message for a key that isn't a service account key, or ''.
	 */
	public static function save( $property_id, $key_text, $remove_key ) {
		$s                = self::get();
		$s['property_id'] = preg_replace( '/\D/', '', (string) $property_id );
		$error            = '';
		$key_text         = trim( (string) $key_text );
		if ( $remove_key ) {
			$s['key'] = '';
		} elseif ( '' !== $key_text ) {
			$key = json_decode( $key_text, true );
			if ( ! is_array( $key ) || empty( $key['client_email'] ) || empty( $key['private_key'] ) || ( isset( $key['type'] ) && 'service_account' !== $key['type'] ) ) {
				$error = __( 'That doesn’t look like a service account key. Paste the whole text of the JSON file Google gave you.', 'ic-menu-manager' );
			} else {
				// Keep only what's needed to sign in.
				$s['key'] = wp_json_encode(
					array(
						'client_email' => $key['client_email'],
						'private_key'  => $key['private_key'],
						'token_uri'    => ! empty( $key['token_uri'] ) ? $key['token_uri'] : 'https://oauth2.googleapis.com/token',
					)
				);
			}
		}
		update_option( self::OPTION, $s, false );
		delete_transient( self::CACHE );
		return $error;
	}

	/** Link to the property's reports in Google Analytics. */
	public static function report_url() {
		$id = self::get()['property_id'];
		return 'https://analytics.google.com/analytics/web/#/p' . rawurlencode( $id ) . '/reports/intelligenthome';
	}

	/**
	 * The 28-day summary, from the cache or from Google.
	 *
	 * @return array|WP_Error { visitors, visitors_before, views, views_before, pages: [ { title, path, views } ] }
	 */
	public static function summary( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return $cached['ok'] ? $cached['data'] : new WP_Error( 'icmm_ga', $cached['data'] );
			}
		}
		$result = self::fetch();
		if ( is_wp_error( $result ) ) {
			set_transient( self::CACHE, array( 'ok' => false, 'data' => $result->get_error_message() ), self::FAIL_TTL );
		} else {
			set_transient( self::CACHE, array( 'ok' => true, 'data' => $result ), self::CACHE_TTL );
		}
		return $result;
	}

	/* ---- Google ---- */

	private static function fetch() {
		$s = self::get();
		if ( '' === $s['property_id'] || '' === $s['key'] ) {
			return new WP_Error( 'icmm_ga', __( 'Analytics isn’t set up.', 'ic-menu-manager' ) );
		}
		$token = self::access_token( json_decode( $s['key'], true ) );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$current  = array( 'startDate' => '28daysAgo', 'endDate' => 'yesterday', 'name' => 'current' );
		$previous = array( 'startDate' => '56daysAgo', 'endDate' => '29daysAgo', 'name' => 'previous' );
		$body     = array(
			'requests' => array(
				array(
					'dateRanges' => array( $current, $previous ),
					'metrics'    => array( array( 'name' => 'activeUsers' ), array( 'name' => 'screenPageViews' ) ),
				),
				array(
					'dateRanges' => array( $current ),
					'dimensions' => array( array( 'name' => 'pagePath' ), array( 'name' => 'pageTitle' ) ),
					'metrics'    => array( array( 'name' => 'screenPageViews' ) ),
					'orderBys'   => array( array( 'metric' => array( 'metricName' => 'screenPageViews' ), 'desc' => true ) ),
					'limit'      => 50,
				),
			),
		);
		$data = self::post(
			'https://analyticsdata.googleapis.com/v1beta/properties/' . rawurlencode( $s['property_id'] ) . ':batchRunReports',
			array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			wp_json_encode( $body )
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( empty( $data['reports'] ) || count( $data['reports'] ) < 2 ) {
			return new WP_Error( 'icmm_ga', __( 'Google sent back an unexpected answer.', 'ic-menu-manager' ) );
		}
		return self::shape( $data['reports'][0], $data['reports'][1] );
	}

	/** Turns Google's two reports into the figures the card shows. */
	private static function shape( $totals, $pages ) {
		$out = array( 'visitors' => 0, 'visitors_before' => 0, 'views' => 0, 'views_before' => 0, 'pages' => array() );

		// With two date ranges Google adds a dateRange dimension: "current" or "previous".
		foreach ( (array) ( isset( $totals['rows'] ) ? $totals['rows'] : array() ) as $row ) {
			$range  = isset( $row['dimensionValues'][0]['value'] ) ? $row['dimensionValues'][0]['value'] : 'current';
			$suffix = 'previous' === $range ? '_before' : '';
			$out[ 'visitors' . $suffix ] = (int) $row['metricValues'][0]['value'];
			$out[ 'views' . $suffix ]    = (int) $row['metricValues'][1]['value'];
		}

		// One path can have several titles (renamed pages): add them up, keep the busiest title.
		$by_path  = array();
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		foreach ( (array) ( isset( $pages['rows'] ) ? $pages['rows'] : array() ) as $row ) {
			$path  = (string) $row['dimensionValues'][0]['value'];
			$title = (string) $row['dimensionValues'][1]['value'];
			$views = (int) $row['metricValues'][0]['value'];
			if ( ! isset( $by_path[ $path ] ) ) {
				$by_path[ $path ] = array( 'path' => $path, 'title' => $title, 'views' => 0, 'top' => 0 );
			}
			$by_path[ $path ]['views'] += $views;
			if ( $views > $by_path[ $path ]['top'] ) {
				$by_path[ $path ]['top']   = $views;
				$by_path[ $path ]['title'] = $title;
			}
		}
		usort(
			$by_path,
			function ( $a, $b ) {
				return $b['views'] - $a['views'];
			}
		);
		foreach ( array_slice( $by_path, 0, 5 ) as $p ) {
			$out['pages'][] = array( 'path' => $p['path'], 'title' => self::clean_title( $p['title'], $p['path'], $site ), 'views' => $p['views'] );
		}
		return $out;
	}

	/** "Back pain | Yeates Physiotherapy" → "Back pain"; the home page is called "Home page". */
	private static function clean_title( $title, $path, $site ) {
		if ( '/' === $path ) {
			return __( 'Home page', 'ic-menu-manager' );
		}
		$parts = preg_split( '/\s[|–—-]\s/u', $title );
		$first = trim( (string) $parts[0] );
		if ( '' === $first || ( $site && 0 === strcasecmp( $first, $site ) ) ) {
			// No useful title: make one from the address, e.g. /our-team/jane-smith/ → "Jane smith".
			$slug = basename( strtok( $path, '?' ) );
			return '' === $slug ? $path : ucfirst( str_replace( array( '-', '_' ), ' ', $slug ) );
		}
		return $first;
	}

	/** Signs in as the service account and returns a short-lived access token. */
	private static function access_token( $key ) {
		if ( ! is_array( $key ) || empty( $key['client_email'] ) || empty( $key['private_key'] ) ) {
			return new WP_Error( 'icmm_ga', __( 'The saved key is incomplete. Paste it again on the Analytics tab.', 'ic-menu-manager' ) );
		}
		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'icmm_ga', __( 'This server can’t sign in to Google (the PHP OpenSSL extension is missing).', 'ic-menu-manager' ) );
		}
		$now    = time();
		$aud    = ! empty( $key['token_uri'] ) ? $key['token_uri'] : 'https://oauth2.googleapis.com/token';
		$header = self::b64( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = self::b64(
			wp_json_encode(
				array(
					'iss'   => $key['client_email'],
					'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
					'aud'   => $aud,
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$signature = '';
		$pkey      = openssl_pkey_get_private( $key['private_key'] );
		if ( ! $pkey || ! openssl_sign( $header . '.' . $claims, $signature, $pkey, OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'icmm_ga', __( 'The saved key couldn’t be read. Paste it again on the Analytics tab.', 'ic-menu-manager' ) );
		}
		$data = self::post(
			$aud,
			array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
			array(
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion'  => $header . '.' . $claims . '.' . self::b64( $signature ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return empty( $data['access_token'] ) ? new WP_Error( 'icmm_ga', __( 'Google didn’t send a sign-in token.', 'ic-menu-manager' ) ) : $data['access_token'];
	}

	/** POSTs to Google and returns the decoded JSON, or a WP_Error with Google's own reason. */
	private static function post( $url, $headers, $body ) {
		$res = wp_remote_post( $url, array( 'timeout' => 8, 'headers' => $headers, 'body' => $body ) );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: the network error */
			return new WP_Error( 'icmm_ga', sprintf( __( 'Couldn’t reach Google: %s', 'ic-menu-manager' ), $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 ) {
			$reason = '';
			if ( isset( $data['error']['message'] ) ) {
				$reason = $data['error']['message'];
			} elseif ( isset( $data['error_description'] ) ) {
				$reason = $data['error_description'];
			} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
				$reason = $data['error'];
			}
			/* translators: 1: HTTP status code, 2: Google's reason */
			return new WP_Error( 'icmm_ga', trim( sprintf( __( 'Google said no (%1$d). %2$s', 'ic-menu-manager' ), $code, $reason ) ) );
		}
		return is_array( $data ) ? $data : array();
	}

	private static function b64( $raw ) {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/* ---- Dashboard card ---- */

	/** Prints the "Website visitors" card. Nothing when analytics isn't set up. */
	public static function render_card( $show_reason ) {
		if ( ! self::configured() ) {
			return;
		}
		$sum = self::summary();
		echo '<section class="icmm-bd-card icmm-bd-ga"><div class="icmm-bd-card-body">';
		echo '<h2>' . esc_html__( 'Website visitors', 'ic-menu-manager' ) . '</h2>';
		if ( is_wp_error( $sum ) ) {
			echo '<p class="icmm-bd-ga-off">' . esc_html__( 'Visitor numbers aren’t available right now.', 'ic-menu-manager' ) . '</p>';
			if ( $show_reason ) {
				echo '<p class="icmm-bd-ga-reason">' . esc_html( $sum->get_error_message() ) . '</p>';
			}
			echo '</div></section>';
			return;
		}
		echo '<p class="icmm-bd-ga-period">' . esc_html__( 'Last 28 days, compared with the 28 days before', 'ic-menu-manager' ) . '</p>';
		echo '<div class="icmm-bd-ga-stats">';
		self::stat( __( 'Visitors', 'ic-menu-manager' ), $sum['visitors'], $sum['visitors_before'] );
		self::stat( __( 'Page views', 'ic-menu-manager' ), $sum['views'], $sum['views_before'] );
		echo '</div>';
		if ( $sum['pages'] ) {
			echo '<h3>' . esc_html__( 'Most visited pages', 'ic-menu-manager' ) . '</h3><ol class="icmm-bd-ga-pages">';
			foreach ( $sum['pages'] as $p ) {
				echo '<li><span class="icmm-bd-ga-page" title="' . esc_attr( $p['path'] ) . '">' . esc_html( $p['title'] ) . '</span>';
				echo '<span class="icmm-bd-ga-views">' . esc_html( number_format_i18n( $p['views'] ) ) . '</span></li>';
			}
			echo '</ol>';
		}
		echo '<p class="icmm-bd-ga-foot">' . esc_html__( 'Counts visitors who accepted cookies.', 'ic-menu-manager' ) . ' ';
		echo '<a href="' . esc_url( self::report_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open Google Analytics', 'ic-menu-manager' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'ic-menu-manager' ) . '</span></a></p>';
		echo '</div></section>';
	}

	/** One big number with its change against the period before. */
	private static function stat( $label, $now, $before ) {
		echo '<div class="icmm-bd-ga-stat"><span class="icmm-bd-ga-label">' . esc_html( $label ) . '</span>';
		echo '<span class="icmm-bd-ga-num">' . esc_html( number_format_i18n( $now ) ) . '</span>';
		if ( $before > 0 ) {
			$pct = (int) round( ( $now - $before ) / $before * 100 );
			if ( $pct > 0 ) {
				$dir  = 'up';
				$text = '↑ ' . $pct . '%';
				/* translators: %d: percentage */
				$said = sprintf( __( '%d%% more than the 28 days before', 'ic-menu-manager' ), $pct );
			} elseif ( $pct < 0 ) {
				$dir  = 'down';
				$text = '↓ ' . abs( $pct ) . '%';
				/* translators: %d: percentage */
				$said = sprintf( __( '%d%% fewer than the 28 days before', 'ic-menu-manager' ), abs( $pct ) );
			} else {
				$dir  = 'same';
				$text = __( 'No change', 'ic-menu-manager' );
				$said = __( 'the same as the 28 days before', 'ic-menu-manager' );
			}
			/* translators: %s: number from the previous 28 days */
			$title = sprintf( __( '%s in the 28 days before', 'ic-menu-manager' ), number_format_i18n( $before ) );
			echo '<span class="icmm-bd-ga-change is-' . esc_attr( $dir ) . '" title="' . esc_attr( $title ) . '">';
			echo '<span aria-hidden="true">' . esc_html( $text ) . '</span><span class="screen-reader-text">' . esc_html( $said ) . '</span></span>';
		}
		echo '</div>';
	}
}
