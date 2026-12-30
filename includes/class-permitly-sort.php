<?php
/**
 * Sorting the library so staff only see images that could put a child at risk.
 *
 * Free, no AI, runs for everyone:
 *   - Graphics are sorted automatically: SVG and icon files, very small images, and PNG, GIF or WebP files
 *     named like logos or icons. JPEG photos are never sorted by name, because a photo called "camp-logo"
 *     can still show children.
 *   - Review images opens on "Needs a decision": images on the website that still need an answer.
 *     Images not used on any page sit in "Not on your site" until someone puts them on a page.
 *
 * Automatic answers are marked in _permitly_sorted ('rule' here, 'ai' for the Pro people check) and only ever
 * fill an empty answer: they never overwrite a person's answer or apply to an image with tagged children.
 * Staff can put any of them back with one click.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Sort {

	const NAMES = '/(^|[-_ .])(logo|logos|icon|icons|favicon|badge|emblem|seal|wordmark|qr|qrcode|pattern|texture|sprite|placeholder|arrow|button|divider)([-_ .0-9]|$)/i';
	const TINY  = 120; // Longest side in pixels at or below which an image is treated as an icon.

	const SWEEP = 'permitly_sort_sweep';

	public static function init() {
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'on_upload' ), 99, 2 );
		add_action( self::SWEEP, array( __CLASS__, 'sweep_job' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule_sweep' ) );
	}

	/** The first pass over existing images runs in the background, never while a page is being opened. */
	public static function schedule_sweep() {
		if ( (int) get_option( 'permitly_sort_cursor', 0 ) >= 0 && ! wp_next_scheduled( self::SWEEP ) ) {
			wp_schedule_single_event( time(), self::SWEEP );
		}
	}

	/** One batch of the first pass; schedules the next batch until every image has been looked at. */
	public static function sweep_job() {
		self::sweep();
		if ( (int) get_option( 'permitly_sort_cursor', 0 ) >= 0 ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::SWEEP );
		}
	}

	/** Should this image be sorted as a graphic by the rules? */
	public static function rule_match( $id, $meta = null ) {
		$mime = (string) get_post_mime_type( $id );
		if ( in_array( $mime, array( 'image/svg+xml', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/bmp' ), true ) ) {
			return true;
		}
		if ( 0 !== strpos( $mime, 'image/' ) ) {
			return false;
		}
		$meta = is_array( $meta ) ? $meta : wp_get_attachment_metadata( $id );
		$w    = (int) ( $meta['width'] ?? 0 );
		$h    = (int) ( $meta['height'] ?? 0 );
		if ( $w && $h && max( $w, $h ) <= self::TINY ) {
			return true;
		}
		if ( in_array( $mime, array( 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			$file = wp_basename( (string) get_post_meta( $id, '_wp_attached_file', true ) );
			return (bool) preg_match( self::NAMES, $file );
		}
		return false;
	}

	/** True if nobody has answered for this image yet and no child is tagged. */
	public static function unanswered( $id ) {
		return '' === (string) get_post_meta( $id, '_permitly_source', true ) && ! Permitly_DB::youth_for_attachment( $id );
	}

	/** Record an automatic answer. $how is 'rule' or 'ai'. Never overwrites a person's answer. */
	public static function mark_graphic( $id, $how ) {
		if ( ! permitly_is_tracked( $id ) || ! self::unanswered( $id ) ) {
			return false;
		}
		update_post_meta( $id, '_permitly_source', 'graphic' );
		update_post_meta( $id, '_permitly_sorted', $how );
		Permitly_Status::refresh( $id );
		return true;
	}

	/** Undo an automatic answer, putting the image back in review. Answers people gave are left alone. */
	public static function unsort( $id ) {
		$how = (string) get_post_meta( $id, '_permitly_sorted', true );
		if ( ! in_array( $how, array( 'rule', 'ai' ), true ) || 'graphic' !== get_post_meta( $id, '_permitly_source', true ) ) {
			return false;
		}
		delete_post_meta( $id, '_permitly_source' );
		delete_post_meta( $id, '_permitly_sorted' );
		update_post_meta( $id, '_permitly_people', 'returned' ); // So the people check does not sort it again.
		Permitly_Status::refresh( $id );
		return true;
	}

	/** Who sorted this image automatically: 'rule', 'ai' or ''. Empty once a person changed the answer. */
	public static function sorted_by( $id ) {
		$how = (string) get_post_meta( $id, '_permitly_sorted', true );
		return 'graphic' === get_post_meta( $id, '_permitly_source', true ) ? $how : '';
	}

	public static function on_upload( $meta, $id ) {
		if ( self::rule_match( $id, $meta ) ) {
			self::mark_graphic( $id, 'rule' );
		}
		return $meta;
	}

	/** Sort the existing library a chunk at a time (called when Review images opens). */
	public static function sweep( $limit = 1500 ) {
		global $wpdb;
		$cursor = (int) get_option( 'permitly_sort_cursor', 0 );
		if ( $cursor < 0 ) {
			return 0; // Done.
		}
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE %s AND ID > %d ORDER BY ID ASC LIMIT %d",
				'image/%',
				$cursor,
				$limit
			)
		);
		$n = 0;
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				if ( self::rule_match( (int) $id ) && self::mark_graphic( (int) $id, 'rule' ) ) {
					$n++;
				}
			}
		}
		update_option( 'permitly_sort_cursor', count( $ids ) < $limit ? -1 : (int) end( $ids ), false );
		if ( $n ) {
			permitly_log( 'auto_sorted', 'plugin', 0, $n . ' graphic(s) sorted by rule' );
		}
		return $n;
	}

	/** Every live image (on a page, post or site-wide place), as a set: id => weight. */
	public static function live() {
		$w = array();
		foreach ( Permitly_Usage::index() as $aid => $pids ) {
			$w[ (int) $aid ] = count( (array) $pids );
		}
		foreach ( Permitly_Usage::global_index() as $aid => $places ) {
			$w[ (int) $aid ] = ( $w[ (int) $aid ] ?? 0 ) + 50 * count( (array) $places );
		}
		return $w;
	}

	/**
	 * The review groups, with their images. Returns group => list of ids, each list in review order
	 * (most-used live images first, then newest).
	 *   decide  on the website and still needs an answer
	 *   unused  needs an answer but is not on any page
	 *   auto    sorted as a graphic by the rules
	 *   ai      the Pro people check found no person
	 */
	public static function groups( $ids ) {
		$live = self::live();
		update_meta_cache( 'post', $ids );
		$out = array(
			'decide' => array(),
			'unused' => array(),
			'auto'   => array(),
			'ai'     => array(),
		);
		foreach ( $ids as $id ) {
			$how = self::sorted_by( $id );
			if ( 'rule' === $how ) {
				$out['auto'][] = $id;
			} elseif ( 'ai' === $how ) {
				$out['ai'][] = $id;
			}
			if ( 'review' === Permitly_Status::get( $id ) ) {
				$out[ isset( $live[ $id ] ) ? 'decide' : 'unused' ][] = $id;
			}
		}
		$order = array_flip( $ids );
		usort(
			$out['decide'],
			function ( $a, $b ) use ( $live, $order ) {
				return array( $live[ $b ], -$order[ $b ] ) <=> array( $live[ $a ], -$order[ $a ] );
			}
		);
		$out['decide'] = (array) apply_filters( 'permitly_decide_order', $out['decide'] ); // Pro: flagged images first.
		return $out;
	}
}
