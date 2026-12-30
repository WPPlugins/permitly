<?php
/**
 * The status engine. One rule set, used everywhere.
 *
 *   cleared  no minors, licensed stock, a graphic, or every tagged child consented to this use
 *   review   not reviewed yet, or a minor is present but no child is tagged
 *   blocked  a tagged child has no valid consent (no record or declined)
 *   scope    consent exists, but not for this use
 *   revoked  a parent revoked consent for a tagged child
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Status {

	const ALL = array( 'cleared', 'review', 'blocked', 'scope', 'revoked' );

	public static function labels() {
		return array(
			'cleared' => 'Cleared',
			'review'  => 'Needs review',
			'blocked' => 'Blocked',
			'scope'   => 'Out of scope',
			'revoked' => 'Revoked',
		);
	}

	public static function label( $s ) {
		$l = self::labels();
		return $l[ $s ] ?? $s;
	}

	/** Compute the status of an image for one use (website, social, email, print, video). */
	public static function compute( $attachment_id, $use = 'website' ) {
		// Children tagged on the image always decide, whatever else it is tagged as. Re-tagging a photo
		// as stock or "not identifiable" can never let a revoked or declined child through.
		$ids = Permitly_DB::youth_for_attachment( $attachment_id );
		if ( $ids ) {
			return self::from_children( $ids, $use );
		}
		$source = get_post_meta( $attachment_id, '_permitly_source', true );
		if ( in_array( $source, array( 'stock', 'graphic' ), true ) ) {
			return 'cleared';
		}
		if ( 'program' !== $source ) {
			return 'review';
		}
		$minor = get_post_meta( $attachment_id, '_permitly_minor', true );
		if ( in_array( $minor, array( 'no', 'adults' ), true ) ) {
			return 'cleared';
		}
		if ( 'not_identifiable' === $minor ) {
			// Your counsel decides whether a child no one can identify still needs consent (Settings).
			return Permitly_Settings::get( 'not_identifiable_clears' ) ? 'cleared' : 'review';
		}
		return 'review'; // Identifiable children, but none tagged yet.
	}

	/** Worst status across the tagged children. */
	private static function from_children( $ids, $use ) {
		$youth = Permitly_DB::youth_by_ids( $ids );
		$worst = 'cleared';
		$rank  = array(
			'cleared' => 0,
			'scope'   => 1,
			'blocked' => 2,
			'revoked' => 3,
		);
		foreach ( $ids as $id ) {
			$y = $youth[ $id ] ?? null;
			if ( $y && 'revoked' === $y->status ) {
				$s = 'revoked';
			} elseif ( ! $y || 'declined' === $y->status || self::expired( $y ) || Permitly_Lapse::blocks( $y ) ) {
				$s = 'blocked';
			} elseif ( 'revoked' === $y->status ) {
				$s = 'revoked';
			} elseif ( ! in_array( $use, $y->uses_list, true ) ) {
				$s = 'scope';
			} else {
				$s = 'cleared';
			}
			if ( $rank[ $s ] > $rank[ $worst ] ) {
				$worst = $s;
			}
		}
		return $worst;
	}

	/**
	 * Consent term (Settings): consent can last until the program year ends, for a number of months
	 * after signing, or until the consent form wording changes. Default: no expiry.
	 */
	public static function expired( $y ) {
		if ( 'active' !== $y->status ) {
			return false;
		}
		$at = self::expires_at( $y );
		if ( $at && $at <= current_time( 'timestamp' ) ) { // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			return true;
		}
		if ( Permitly_Settings::get( 'require_form_version' ) && 'form' === $y->source && (string) $y->form_version !== (string) Permitly_Settings::get( 'form_version' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * When this consent runs out under the consent term in Settings, as a site-time timestamp. 0 = no set date.
	 * Program year: the end of that year. Set number of months: that many months after signing.
	 */
	public static function expires_at( $y ) {
		$term = Permitly_Settings::get( 'consent_term' );
		if ( 'year' === $term ) {
			$py = (int) substr( preg_replace( '/[^0-9]/', '', (string) $y->program_year ), 0, 4 );
			return $py ? (int) strtotime( ( $py + 1 ) . '-01-01 00:00:00' ) : 0;
		}
		if ( 'months' === $term && $y->signed_at ) {
			$months = max( 1, (int) Permitly_Settings::get( 'consent_months' ) );
			return (int) strtotime( $y->signed_at . ' +' . $months . ' months' );
		}
		return 0;
	}

	/** Cached website status (what the site enforces). */
	public static function get( $attachment_id ) {
		$s = get_post_meta( $attachment_id, '_permitly_status', true );
		if ( ! $s ) {
			$s = self::refresh( $attachment_id );
		}
		return $s;
	}

	public static function refresh( $attachment_id ) {
		$s   = self::compute( $attachment_id, 'website' );
		$old = get_post_meta( $attachment_id, '_permitly_status', true );
		if ( $old !== $s ) {
			update_post_meta( $attachment_id, '_permitly_status', $s );
			if ( $old ) {
				// Evidence: when each photo stopped (or started) being shown.
				permitly_log( 'image_status', 'attachment', $attachment_id, $old . ' -> ' . $s );
				do_action( 'permitly_status_changed', (int) $attachment_id, $old, $s );
			}
		}
		return $s;
	}

	public static function refresh_for_youth( $youth_id ) {
		foreach ( Permitly_DB::attachments_for_youth( $youth_id ) as $aid ) {
			self::refresh( $aid );
		}
	}

	/** Status for every use, for the detail view. */
	public static function by_use( $attachment_id ) {
		$out = array();
		foreach ( Permitly_DB::USES as $u ) {
			$out[ $u ] = self::compute( $attachment_id, $u );
		}
		return $out;
	}

	public static function chip( $s, $text = '' ) {
		return '<span class="permitly-chip permitly-' . esc_attr( $s ) . '">' . esc_html( $text ? $text : self::label( $s ) ) . '</span>';
	}

	/**
	 * Recompute every image. Returns counts by status. Works in batches of 500 with the links, records
	 * and image data for each batch loaded up front, so a library of tens of thousands of images takes
	 * a handful of queries per batch instead of several per image.
	 */
	public static function refresh_all() {
		global $wpdb;
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- a whole-library refresh can run long.
		}
		$counts = array_fill_keys( self::ALL, 0 );
		$last   = 0;
		Permitly_DB::prime_youth();
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ( post_mime_type LIKE %s OR post_mime_type LIKE %s ) AND ID > %d ORDER BY ID ASC LIMIT 500", 'image/%', 'video/%', $last ) ) );
			if ( ! $ids ) {
				break;
			}
			update_meta_cache( 'post', $ids );
			Permitly_DB::prime_links( $ids );
			foreach ( $ids as $id ) {
				$counts[ self::refresh( $id ) ]++;
			}
			$last = end( $ids );
			wp_cache_delete_multiple( $ids, 'post_meta' );
		} while ( count( $ids ) === 500 );
		Permitly_DB::forget_links();
		return $counts;
	}

	public static function counts() {
		global $wpdb;
		$rows   = $wpdb->get_results(
			"SELECT pm.meta_value s, COUNT(*) n FROM {$wpdb->postmeta} pm
			 JOIN {$wpdb->posts} p ON p.ID = pm.post_id AND p.post_type = 'attachment' AND ( p.post_mime_type LIKE 'image/%' OR p.post_mime_type LIKE 'video/%' )
			 WHERE pm.meta_key = '_permitly_status' GROUP BY pm.meta_value"
		);
		$counts = array_fill_keys( self::ALL, 0 );
		foreach ( (array) $rows as $r ) {
			if ( isset( $counts[ $r->s ] ) ) {
				$counts[ $r->s ] = (int) $r->n;
			}
		}
		return $counts;
	}
}
