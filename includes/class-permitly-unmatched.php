<?php
/**
 * Images on in-scope pages that do not match any Media Library item: theme and plugin images, images from other
 * sites, and addresses a CDN rewrote. Permitly cannot check these, so they always show (hiding unknown images would
 * hide logos and theme art). The nightly check (and Run check now) lists them so staff can look at each one.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Unmatched {

	const OPT   = 'permitly_unmatched';       // The last scan (not autoloaded).
	const MARKS = 'permitly_unmatched_marks'; // Entries staff marked "Not a person" or "Reviewed" (not autoloaded).
	const CAP   = 500;                  // Entries stored and listed at most.
	const BENCH = 500;                  // Images found beyond the list that keep their address, ready to move in.
	// Every other image is stored only as a 12-character key per page, so the total stays exact and the option small.

	public static function init() {
		add_action( 'admin_post_permitly_unmatched_mark', array( __CLASS__, 'do_mark' ) );
	}

	/** Published pages this site's scope covers, in a fixed order (the home page first in whole-site scope). */
	public static function pages() {
		$out = array();
		if ( ! Permitly_Settings::is_on() ) {
			return $out;
		}
		$ids = get_posts(
			array(
				'post_type'      => Permitly_Usage::content_types(),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		if ( 'site' === Permitly_Settings::get( 'scope' ) ) {
			$out[0] = home_url( '/' );
		}
		foreach ( $ids as $pid ) {
			if ( Permitly_TestPages::in_scope( $pid ) && ! Permitly_TestPages::parents_only_ok( $pid ) ) { // As Permitly_Enforce::start().
				$out[ (int) $pid ] = get_permalink( $pid );
			}
		}
		return $out;
	}

	/**
	 * Look at in-scope pages as a visitor sees them (theme images included) and list the images that match no Media
	 * Library item. A page that cannot be loaded (password, loopback blocked) is read from its content instead.
	 * Time-boxed: about 12 seconds from Run check now (an admin request) and 20 from the nightly check, checked
	 * before and during each page load. A run that does not reach every page stops where it is, and the next run
	 * continues from there; a page looked at again replaces what was listed for it.
	 *
	 * What is stored, so the total is exact and the option stays small however many images there are:
	 * - items: the listed images (at most CAP), with their address and pages;
	 * - bench: the next images beyond the list (at most BENCH), address only, ready to move in;
	 * - pk:    for each page, a short key (12 hex characters) for every unlisted-or-listed image on it. The total is
	 *          the number of different keys, counted exactly with no limit; about 12 bytes per image.
	 * Free places in the list are filled at once: from the bench, then by looking at the pages that hold images
	 * still without an address.
	 */
	public static function scan( $manual = false ) {
		$pages    = self::pages();
		$budget   = (float) apply_filters( 'permitly_unmatched_budget', $manual ? 12 : 20, $manual );
		$deadline = microtime( true ) + $budget;
		$d        = self::load();
		if ( -1 === (int) $d['cursor'] ) { // A new round over every page.
			$d['seen']   = 0;
			$d['failed'] = 0;
		}
		$marks = self::marks();
		$run   = 0;
		$ended = true;
		foreach ( $pages as $pid => $url ) {
			if ( (int) $pid <= (int) $d['cursor'] && -1 !== (int) $d['cursor'] ) {
				continue;
			}
			$left = $deadline - microtime( true );
			if ( $left < 2 ) {
				$ended = false; // Out of time: the next run continues from this page.
				break;
			}
			list( $html, $loaded ) = self::fetch( (int) $pid, $url, $left );
			$d['failed']          += $loaded ? 0 : ( $pid ? 1 : 0 );
			self::look( $d, (int) $pid, self::in_html( $html, $url ), $marks );
			$d['cursor'] = (int) $pid;
			$d['seen']++;
			$run++;
		}
		if ( $ended ) {
			// Every page looked at: drop pages that left the scope (or were deleted), and entries left on no page.
			$d['pk'] = array_intersect_key( $d['pk'], $pages );
			foreach ( array_keys( $d['items'] ) as $k ) {
				$d['items'][ $k ]['pages'] = array_values( array_intersect( $d['items'][ $k ]['pages'], array_keys( $pages ) ) );
				if ( ! $d['items'][ $k ]['pages'] ) {
					unset( $d['items'][ $k ] );
				}
			}
			$d['cursor'] = -1;
			$d['full']   = current_time( 'mysql' );
		}
		self::settle( $d, max( $deadline, microtime( true ) + 2 ), $pages );
		$d['at']      = current_time( 'mysql' );
		$d['run']     = $run;
		$d['of']      = count( $pages );
		$d['partial'] = ! $ended;
		update_option( self::OPT, $d, false );
		return $d['total'];
	}

	/** The stored scan, in the current shape. Older shapes (0.7.13 and before) start a new round. */
	private static function load() {
		$d = get_option( self::OPT );
		if ( ! is_array( $d ) || ! isset( $d['pk'], $d['cursor'] ) || ! is_array( $d['pk'] ) ) {
			$d = array(
				'items'  => array(),
				'bench'  => array(),
				'pk'     => array(),
				'cursor' => -1,
				'seen'   => 0,
				'failed' => 0,
				'total'  => 0,
			);
		}
		$d['items'] = (array) ( $d['items'] ?? array() );
		$d['bench'] = (array) ( $d['bench'] ?? array() );
		return $d;
	}

	/** A page as a visitor sees it, or its content when it cannot be loaded. Returns array( html, loaded ). */
	private static function fetch( $pid, $url, $left ) {
		$post = $pid ? get_post( $pid ) : null;
		if ( ! $post || '' === (string) $post->post_password ) {
			$r = wp_remote_get(
				$url,
				array(
					'timeout'     => max( 1, min( 6, (int) floor( $left - 1 ) ) ), // Never past the deadline.
					'redirection' => 2,
					'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ),
					'headers'     => array( 'Cache-Control' => 'no-cache' ),
					'user-agent'  => 'Permitly image check; ' . home_url( '/' ),
				)
			);
			if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
				return array( (string) wp_remote_retrieve_body( $r ), true );
			}
		}
		return array( $post ? (string) $post->post_content : '', false );
	}

	/** The short key stored per page for an image (the first 12 characters of its md5). */
	private static function k12( $md5 ) {
		return substr( (string) $md5, 0, 12 );
	}

	/** Record what one page shows now (replacing what it showed before). */
	private static function look( &$d, $pid, $srcs, $marks ) {
		self::forget_page( $d['items'], $pid );
		$keys = array();
		foreach ( $srcs as $src ) {
			$k = md5( $src );
			if ( isset( $marks[ $k ] ) ) {
				continue;
			}
			$keys[ self::k12( $k ) ] = 1;
			if ( isset( $d['items'][ $k ] ) ) {
				if ( count( $d['items'][ $k ]['pages'] ) < 20 && ! in_array( $pid, $d['items'][ $k ]['pages'], true ) ) {
					$d['items'][ $k ]['pages'][] = $pid;
				}
			} elseif ( count( $d['items'] ) < self::CAP ) {
				$d['items'][ $k ] = array(
					'url'   => $src,
					'pages' => array( $pid ),
				);
				unset( $d['bench'][ $k ] );
			} elseif ( ! isset( $d['bench'][ $k ] ) && count( $d['bench'] ) < self::BENCH ) {
				$d['bench'][ $k ] = $src;
			}
		}
		if ( $keys ) {
			$d['pk'][ $pid ] = implode( '', array_keys( $keys ) );
		} else {
			unset( $d['pk'][ $pid ] );
		}
	}

	/** Every different image key across pages: key => true. */
	private static function union( $pk ) {
		$all = array();
		foreach ( (array) $pk as $str ) {
			foreach ( str_split( (string) $str, 12 ) as $k ) {
				$all[ $k ] = true;
			}
		}
		return $all;
	}

	/** Pages (at most 20) that show the image with this short key. */
	private static function pages_for( $pk, $k12 ) {
		$out = array();
		foreach ( (array) $pk as $pid => $str ) {
			$i = strpos( (string) $str, $k12 );
			while ( false !== $i && 0 !== $i % 12 ) {
				$i = strpos( (string) $str, $k12, $i + 1 );
			}
			if ( false !== $i ) {
				$out[] = (int) $pid;
				if ( count( $out ) >= 20 ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Bring the stored scan up to date: drop bench entries no page shows, fill free places in the list from the
	 * bench, then (until $deadline) from the pages that hold images without an address, and count the total.
	 */
	private static function settle( &$d, $deadline, $pages = null ) {
		$all = self::union( $d['pk'] );
		foreach ( array_keys( $d['bench'] ) as $k ) {
			if ( ! isset( $all[ self::k12( $k ) ] ) || isset( $d['items'][ $k ] ) ) {
				unset( $d['bench'][ $k ] );
			}
		}
		foreach ( array_keys( $d['bench'] ) as $k ) {
			if ( count( $d['items'] ) >= self::CAP ) {
				break;
			}
			$d['items'][ $k ] = array(
				'url'   => $d['bench'][ $k ],
				'pages' => self::pages_for( $d['pk'], self::k12( $k ) ),
			);
			unset( $d['bench'][ $k ] );
		}
		if ( count( $d['items'] ) < self::CAP && count( $all ) > count( $d['items'] ) + count( $d['bench'] ) ) {
			self::fill( $d, $all, $deadline, $pages );
		}
		uasort(
			$d['items'],
			function ( $a, $b ) {
				return count( $b['pages'] ) - count( $a['pages'] );
			}
		);
		$d['total']  = count( $all ); // Exact: every different image on the pages looked at.
		$d['capped'] = $d['total'] > count( $d['items'] );
	}

	/** Free places, and nothing on the bench: look at the pages holding images without an address, to fill them now. */
	private static function fill( &$d, $all, $deadline, $pages = null ) {
		$have = array();
		foreach ( array_keys( $d['items'] ) as $k ) {
			$have[ self::k12( $k ) ] = true;
		}
		foreach ( array_keys( $d['bench'] ) as $k ) {
			$have[ self::k12( $k ) ] = true;
		}
		$pages = null === $pages ? self::pages() : $pages;
		$marks = self::marks();
		// Continue after the page the last fill stopped at, then wrap around, so each scan or mark looks at new
		// pages rather than the first ones every time.
		$at    = (int) ( $d['fill_at'] ?? 0 );
		$order = array_keys( $d['pk'] );
		sort( $order );
		$later = array_filter( $order, function ( $p ) use ( $at ) { return $p > $at; } );
		$order = array_merge( $later, array_diff( $order, $later ) );
		foreach ( $order as $pid ) {
			$str = $d['pk'][ $pid ];
			if ( count( $d['items'] ) >= self::CAP || microtime( true ) > $deadline - 1 ) {
				break;
			}
			$d['fill_at'] = (int) $pid;
			$want = array_diff_key( array_flip( str_split( (string) $str, 12 ) ), $have );
			if ( ! $want || ! isset( $pages[ $pid ] ) ) {
				continue;
			}
			list( $html ) = self::fetch( (int) $pid, $pages[ $pid ], $deadline - microtime( true ) );
			foreach ( self::in_html( $html, $pages[ $pid ] ) as $src ) {
				$k = md5( $src );
				$s = self::k12( $k );
				if ( ! isset( $want[ $s ] ) || isset( $marks[ $k ] ) || isset( $have[ $s ] ) ) {
					continue;
				}
				if ( count( $d['items'] ) < self::CAP ) {
					$d['items'][ $k ] = array(
						'url'   => $src,
						'pages' => self::pages_for( $d['pk'], $s ),
					);
				} elseif ( count( $d['bench'] ) < self::BENCH ) {
					$d['bench'][ $k ] = $src;
				}
				$have[ $s ] = true;
			}
		}
	}

	/** A page is being looked at again: take it off every listed entry (it is added back where it still applies). */
	private static function forget_page( &$items, $pid ) {
		foreach ( $items as $k => $it ) {
			$i = array_search( $pid, $it['pages'], true );
			if ( false !== $i ) {
				array_splice( $items[ $k ]['pages'], $i, 1 );
				if ( ! $items[ $k ]['pages'] ) {
					unset( $items[ $k ] );
				}
			}
		}
	}

	/** Image addresses in a page's HTML that match no Media Library item. */
	public static function in_html( $html, $page_url = '' ) {
		$out = array();
		if ( ! is_string( $html ) || ! preg_match_all( '/<img\b[^>]*>/i', $html, $m ) ) {
			return $out;
		}
		$own = wp_parse_url( PERMITLY_URL, PHP_URL_PATH );
		foreach ( $m[0] as $tag ) {
			if ( Permitly_Enforce::id_for_tag( $tag ) ) {
				continue; // A Media Library item: Permitly checks it.
			}
			$src = '';
			foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $a ) {
				if ( preg_match( '/\s' . $a . '=(["\'])(.*?)\1/i', $tag, $sm ) && '' !== trim( $sm[2] ) && 0 !== stripos( trim( $sm[2] ), 'data:' ) ) {
					$src = trim( html_entity_decode( $sm[2], ENT_QUOTES ) );
					break;
				}
			}
			if ( '' === $src || 0 === stripos( $src, 'blob:' ) ) {
				continue;
			}
			if ( preg_match( '/\swidth=["\']?([0-2])["\'\s>]/i', $tag ) && preg_match( '/\sheight=["\']?([0-2])["\'\s>]/i', $tag ) ) {
				continue; // A tracking pixel.
			}
			$src = WP_Http::make_absolute_url( $src, $page_url ? $page_url : home_url( '/' ) );
			$src = preg_replace( '/#.*$/', '', $src );
			$p   = (string) wp_parse_url( $src, PHP_URL_PATH );
			if ( false !== strpos( $p, '/images/core/emoji/' ) || ( $own && 0 === strpos( $p, $own ) ) ) {
				continue; // WordPress emoji, and Permitly's own placeholder.
			}
			if ( Permitly_Usage::id_for_url( $src ) ) {
				continue;
			}
			$out[ $src ] = $src;
		}
		return array_values( $out );
	}

	/** Where an address comes from, in staff's words. */
	public static function kind( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$mine = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$up   = (string) wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		if ( $up && false !== strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), $up ) ) {
			return 'An uploads address with no Media Library item (deleted, or rewritten by a CDN)';
		}
		if ( $host && 0 !== strcasecmp( $host, $mine ) ) {
			return 'From another site (' . $host . ')';
		}
		return 'A theme or plugin image';
	}

	public static function marks() {
		return (array) get_option( self::MARKS, array() );
	}

	/** The last scan (marking keeps it current). Null before the first scan in the current shape. */
	public static function current() {
		$d = get_option( self::OPT );
		if ( ! is_array( $d ) || ! isset( $d['pk'] ) ) {
			return null;
		}
		$d['items'] = (array) $d['items'];
		return $d;
	}

	/**
	 * Staff mark an entry "Not a person" or "Reviewed": it leaves the list, now and in later scans, and the total
	 * goes down by one. Its place is filled at once (from the bench, or by looking at a page, about 5 seconds).
	 */
	public static function mark( $key, $as ) {
		$d = get_option( self::OPT );
		if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $key ) || ! in_array( $as, array( 'person', 'reviewed' ), true ) || ! is_array( $d ) || ! isset( $d['pk'] ) || empty( $d['items'][ $key ] ) ) {
			return false;
		}
		$url           = $d['items'][ $key ]['url'];
		$marks         = self::marks();
		$marks[ $key ] = array(
			'as'  => $as,
			'url' => $url,
			'by'  => get_current_user_id(),
			'at'  => current_time( 'mysql' ),
		);
		update_option( self::MARKS, array_slice( $marks, -2000, null, true ), false );
		unset( $d['items'][ $key ] );
		$s = self::k12( $key );
		foreach ( $d['pk'] as $pid => $str ) {
			$keep = array_diff( str_split( (string) $str, 12 ), array( $s ) );
			if ( $keep ) {
				$d['pk'][ $pid ] = implode( '', $keep );
			} else {
				unset( $d['pk'][ $pid ] );
			}
		}
		self::settle( $d, microtime( true ) + (float) apply_filters( 'permitly_unmatched_mark_budget', 5 ) );
		update_option( self::OPT, $d, false );
		permitly_log( 'unmatched_marked', 'plugin', 0, ( 'person' === $as ? 'Not a person' : 'Reviewed' ) . ': ' . $url );
		return true;
	}

	public static function do_mark() {
		Permitly_Admin::guard( 'unmatched_mark' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$key = isset( $_POST['key'] ) ? sanitize_key( $_POST['key'] ) : '';
		$as  = isset( $_POST['as'] ) ? sanitize_key( $_POST['as'] ) : '';
		$ok  = self::mark( $key, $as );
		wp_safe_redirect( add_query_arg( 'permitly_msg', rawurlencode( $ok ? 'Marked. It is off the list.' : 'That entry is no longer on the list.' ), Permitly_Admin::url( 'permitly' ) ) . '#permitly-unmatched' );
		exit;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Dashboard card, for Registry staff. */
	public static function card() {
		if ( ! current_user_can( Permitly_Admin::CAP ) ) {
			return;
		}
		$d = self::current();
		if ( ! $d || ! $d['total'] ) {
			return;
		}
		$all   = 'all' === Permitly_Admin::arg( 'permitly_unm' );
		$items = $all ? $d['items'] : array_slice( $d['items'], 0, 25, true );
		/* translators: %d: number of images on the site that are not in the Media Library. */
		echo '<div class="permitly-card" id="permitly-unmatched"><h2>' . esc_html( sprintf( _n( '%d image on your pages is not in your Media Library, so Permitly cannot check it', '%d images on your pages are not in your Media Library, so Permitly cannot check them', (int) $d['total'], 'permitly' ), (int) $d['total'] ) ) . '</h2>';
		echo '<p class="permitly-help">Theme images, images from other sites, and addresses a CDN rewrote. They still show to visitors. Look at each one: if it shows a child, upload it to the Media Library and tag it, or take it off the page. Last checked ' . esc_html( mysql2date( 'M j, g:i a', $d['at'] ) ) . ( ! empty( $d['partial'] ) ? '. The check is part way through your pages (' . (int) $d['seen'] . ' of ' . (int) $d['of'] . ' looked at so far); the next check continues where it stopped.' : ', across all ' . (int) $d['of'] . ' page(s) in scope.' ) . ( $d['failed'] ? ' ' . (int) $d['failed'] . ' page(s) could not be loaded, so only their content was read and their theme images are not listed.' : '' ) . '</p>';
		if ( $d['capped'] ) {
			echo '<p class="permitly-warn">The list keeps ' . (int) self::CAP . ' entries; ' . (int) ( $d['total'] - count( $d['items'] ) ) . ' more were found. Mark the ones you have looked at; each place freed goes to the next image found.</p>';
		}
		foreach ( $items as $k => $it ) {
			$pg = array();
			foreach ( array_slice( (array) $it['pages'], 0, 3 ) as $pid ) {
				$pg[] = $pid ? '<a href="' . esc_url( get_permalink( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ? get_the_title( $pid ) : '#' . $pid ) . '</a>' : '<a href="' . esc_url( home_url( '/' ) ) . '">Home page</a>';
			}
			$more = count( (array) $it['pages'] ) - 3;
			echo '<div class="permitly-unm-row"><img src="' . esc_url( $it['url'] ) . '" alt="" loading="lazy" referrerpolicy="no-referrer" width="72" height="72">';
			echo wp_kses( '<div class="permitly-unm-url"><a href="' . esc_url( $it['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $it['url'] ) . '</a><br><span class="permitly-muted">' . esc_html( self::kind( $it['url'] ) ) . '</span><br>On: ' . implode( ', ', $pg ) . ( $more > 0 ? ' and ' . (int) $more . ' more' : '' ) . '</div>', Permitly_Admin::kses_tags() );
			echo '<div class="permitly-unm-act">';
			foreach ( array( 'person' => 'Not a person', 'reviewed' => 'Reviewed' ) as $as => $label ) {
				echo wp_kses( Permitly_Admin::post_form( 'unmatched_mark', '<input type="hidden" name="key" value="' . esc_attr( $k ) . '"><input type="hidden" name="as" value="' . esc_attr( $as ) . '"><button class="button">' . esc_html( $label ) . '</button>', 'permitly-inline-form' ), Permitly_Admin::kses_tags() );
			}
			echo '</div></div>';
		}
		if ( ! $all && count( $d['items'] ) > 25 ) {
			echo '<p><a class="button" href="' . esc_url( Permitly_Admin::url( 'permitly', array( 'permitly_unm' => 'all' ) ) . '#permitly-unmatched' ) . '">Show all ' . (int) count( $d['items'] ) . '</a></p>';
		}
		echo '</div>';
	}
}
