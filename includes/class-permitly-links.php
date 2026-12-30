<?php
/**
 * One-time links emailed to parents (renewal and confirmation links).
 *
 * Kept as options, not transients: on sites with a persistent object cache (Redis on most managed hosts)
 * transients live only in the cache, so any cache flush (a cache plugin purge, a plugin update) silently
 * breaks every link already emailed. Options are always written to the database. Only a hash of the
 * token is stored, so the database alone cannot be used to open a link.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Links {

	const PREFIX = 'permitly_link_';

	/** Query keys that carry a parent's private token. Pages with any of them are never cached. */
	const PRIVATE_KEYS = array( 'permitly_refphoto', 'permitly_refphoto_img', 'permitly_renew', 'permitly_confirm' );

	public static function init() {
		add_action( 'send_headers', array( __CLASS__, 'private_headers' ), 1 );
	}

	/**
	 * Where to send a visitor back to after a form on the site. Private link pages send no Referer (their
	 * Referrer-Policy is no-referrer), and their forms post to the same address, so the posted-to address is the
	 * page to return to.
	 */
	public static function return_url() {
		$ref  = (string) wp_get_raw_referer();
		// REQUEST_URI already holds any subdirectory the site lives in, so it goes after the scheme and host, not
		// after home_url() (which would double it). wp_validate_redirect() below keeps it on this site.
		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$self = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( ( is_ssl() ? 'https' : 'http' ) . '://' . $host . wp_unslash( $_SERVER['REQUEST_URI'] ) ) : ''; // esc_url_raw() keeps percent-encoding that sanitize_text_field() would strip.
		return wp_validate_redirect( '' !== $ref ? $ref : $self, home_url( '/' ) );
	}

	/** A page opened from a private link: no browser, proxy or page-cache plugin may keep a copy. */
	public static function private_headers() {
		$hit = false;
		foreach ( self::PRIVATE_KEYS as $k ) {
			if ( ! empty( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only decides headers.
				$hit = true;
			}
		}
		if ( ! $hit ) {
			return false;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Referrer-Policy: no-referrer' );
		}
		return true;
	}

	private static function key( $kind, $token ) {
		return self::PREFIX . sanitize_key( $kind ) . '_' . substr( hash( 'sha256', (string) $token ), 0, 32 );
	}

	/** Store $data behind a new random token for $life seconds; returns the token. */
	public static function put( $kind, $data, $life ) {
		$token = wp_generate_password( 32, false );
		update_option(
			self::key( $kind, $token ),
			array(
				'data' => $data,
				'exp'  => time() + max( 60, (int) $life ),
			),
			false
		);
		return $token;
	}

	/** The data behind a token, or null if it is unknown, used or expired. */
	public static function get( $kind, $token ) {
		if ( '' === (string) $token ) {
			return null;
		}
		$v = get_option( self::key( $kind, $token ) );
		if ( ! is_array( $v ) || ! isset( $v['data'], $v['exp'] ) ) {
			return null;
		}
		if ( (int) $v['exp'] < time() ) {
			delete_option( self::key( $kind, $token ) );
			return null;
		}
		return $v['data'];
	}

	/** Use up a link. */
	public static function drop( $kind, $token ) {
		delete_option( self::key( $kind, $token ) );
	}

	/** Remove expired links. Run nightly. Returns how many were removed. */
	public static function prune() {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$gone  = 0;
		foreach ( $names as $n ) {
			$v = get_option( $n );
			if ( ! is_array( $v ) || (int) ( $v['exp'] ?? 0 ) < time() ) {
				delete_option( $n );
				++$gone;
			}
		}
		return $gone;
	}
}
