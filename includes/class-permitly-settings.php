<?php
/**
 * Settings, stored in one option. Safe defaults: watch-only, test pages only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Settings {

	const OPTION = 'permitly_settings';

	public static function defaults() {
		return array(
			// off = plugin does nothing; watch = record and report only; enforce = block and hide.
			'mode'             => 'watch',
			// test = only pages marked "Permitly test page"; site = every page.
			'scope'            => 'test',
			// all = hide everything not Cleared; confirmed = while review is in progress, hide only
			// images confirmed as a problem (Blocked, Out of scope, Revoked) and keep "Needs review" visible.
			'hide_level'       => 'all',
			'breaker_percent'  => 10,
			'alert_email'      => get_option( 'admin_email' ),
			'revocation_email' => get_option( 'admin_email' ),
			'org_name'         => get_bloginfo( 'name' ),
			// Empty on purpose: each organization adds its own. The Dashboard asks for them until they do.
			'programs'         => '',
			'locations'        => '',
			'form_version'     => '2027-1',
			'websites'         => home_url( '/' ),
			'flood_limit'      => 200, // Forms in one clock hour, site-wide, before parent emails are held for staff to check.
			'placeholder_text' => 'Photo unavailable',
			// Optional image shown instead of the gray placeholder. Used only while it is Cleared.
			'placeholder_id'   => 0,
			'delete_data'      => 0,
			// How long consent lasts: none (until revoked), year (the program year), months (since signing).
			'consent_term'     => 'none',
			'consent_months'   => 12,
			'require_form_version' => 0,
			// Pro: email parents before their consent runs out, with a link to renew it for the same child.
			'renew_reminders'  => 1,
			'renew_days'       => 30,
			// Delete records that ended more than this many years ago. 0 = keep forever.
			'retention_years'  => 0,
			// Photos tagged "Kids, not identifiable": 1 = cleared, 0 = still need consent review.
			'not_identifiable_clears' => 1,
		);
	}

	public static function ensure_defaults() {
		$cur = get_option( self::OPTION );
		if ( ! is_array( $cur ) ) {
			add_option( self::OPTION, self::defaults() );
			return;
		}
		update_option( self::OPTION, array_merge( self::defaults(), $cur ) );
	}

	/**
	 * 0.4.1: installs that still have the old sample lists (never edited) start clean instead,
	 * so nobody tags real photos with placeholder programs or "Location 1".
	 */
	public static function migrate() {
		if ( get_option( 'permitly_lists_rev' ) ) {
			return;
		}
		$cur = get_option( self::OPTION );
		if ( is_array( $cur ) ) {
			$old = array(
				'programs'  => "Summer Day Camp\nYouth Sports\nAfter-School\nSwim Lessons",
				'locations' => "Location 1\nLocation 2\nLocation 3",
			);
			$changed = false;
			foreach ( $old as $k => $v ) {
				if ( isset( $cur[ $k ] ) && str_replace( "\r", '', trim( (string) $cur[ $k ] ) ) === $v ) {
					$cur[ $k ] = '';
					$changed   = true;
				}
			}
			if ( $changed ) {
				update_option( self::OPTION, $cur );
			}
		}
		update_option( 'permitly_lists_rev', 1, false );
	}

	/** What is still missing from setup: any of 'programs', 'locations'. */
	public static function setup_missing() {
		$missing = array();
		if ( ! Permitly_DB::programs() ) {
			$missing[] = 'programs';
		}
		if ( ! self::list_setting( 'locations' ) ) {
			$missing[] = 'locations';
		}
		return $missing;
	}

	public static function all() {
		$cur = get_option( self::OPTION );
		return array_merge( self::defaults(), is_array( $cur ) ? $cur : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function list_setting( $key ) {
		return array_values( array_filter( array_map( 'trim', explode( "\n", (string) self::get( $key ) ) ) ) );
	}

	public static function update( $data ) {
		$cur   = self::all();
		$clean = $cur;
		if ( isset( $data['mode'] ) && in_array( $data['mode'], array( 'off', 'watch', 'enforce' ), true ) ) {
			$clean['mode'] = $data['mode'];
		}
		if ( isset( $data['scope'] ) && in_array( $data['scope'], array( 'test', 'site' ), true ) ) {
			$clean['scope'] = $data['scope'];
		}
		if ( isset( $data['hide_level'] ) && in_array( $data['hide_level'], array( 'all', 'confirmed' ), true ) ) {
			$clean['hide_level'] = $data['hide_level'];
		}
		if ( isset( $data['breaker_percent'] ) ) {
			$clean['breaker_percent'] = max( 1, min( 100, (int) $data['breaker_percent'] ) );
		}
		foreach ( array( 'alert_email', 'revocation_email' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$clean[ $k ] = sanitize_email( $data[ $k ] );
			}
		}
		foreach ( array( 'org_name', 'form_version', 'placeholder_text' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$clean[ $k ] = sanitize_text_field( $data[ $k ] );
			}
		}
		foreach ( array( 'programs', 'locations', 'websites' ) as $k ) {
			if ( isset( $data[ $k ] ) ) {
				$clean[ $k ] = sanitize_textarea_field( $data[ $k ] );
			}
		}
		if ( isset( $data['placeholder_id'] ) ) {
			$pid                    = absint( $data['placeholder_id'] );
			$clean['placeholder_id'] = ( $pid && wp_attachment_is_image( $pid ) ) ? $pid : 0;
		}
		if ( isset( $data['consent_term'] ) && in_array( $data['consent_term'], array( 'none', 'year', 'months' ), true ) ) {
			$clean['consent_term'] = $data['consent_term'];
		}
		if ( isset( $data['flood_limit'] ) ) {
			$clean['flood_limit'] = max( 20, min( 100000, (int) $data['flood_limit'] ) );
		}
		if ( isset( $data['retention_years'] ) ) {
			$clean['retention_years'] = max( 0, min( 50, (int) $data['retention_years'] ) );
		}
		if ( isset( $data['consent_months'] ) ) {
			$clean['consent_months'] = max( 1, min( 120, (int) $data['consent_months'] ) );
		}
		if ( isset( $data['renew_days'] ) ) {
			$clean['renew_days'] = max( 7, min( 90, (int) $data['renew_days'] ) );
		}
		if ( isset( $data['renew_fields'] ) ) {
			$clean['renew_reminders'] = empty( $data['renew_reminders'] ) ? 0 : 1;
		}
		if ( isset( $data['permitly_settings_form'] ) ) {
			// Checkboxes: only the full Settings form may turn these off (an absent box means unchecked there).
			$clean['delete_data']          = empty( $data['delete_data'] ) ? 0 : 1;
			$clean['require_form_version'] = empty( $data['require_form_version'] ) ? 0 : 1;
			$clean['not_identifiable_clears'] = empty( $data['not_identifiable_clears'] ) ? 0 : 1;
		}

		update_option( self::OPTION, $clean );
		// Rules that change which photos are cleared: recheck every photo now.
		foreach ( array( 'consent_term', 'consent_months', 'require_form_version', 'not_identifiable_clears' ) as $k ) {
			if ( $cur[ $k ] !== $clean[ $k ] ) {
				Permitly_Status::refresh_all();
				break;
			}
		}
		foreach ( array( 'mode', 'scope', 'hide_level', 'consent_term', 'consent_months', 'require_form_version', 'not_identifiable_clears', 'renew_reminders', 'renew_days' ) as $k ) {
			if ( $cur[ $k ] !== $clean[ $k ] ) {
				permitly_log( 'setting_' . $k, 'settings', 0, $cur[ $k ] . ' -> ' . $clean[ $k ] );
			}
		}
		return $clean;
	}

	public static function set_mode( $mode, $why = '' ) {
		$all  = self::all();
		$prev = $all['mode'];
		if ( $prev === $mode ) {
			return;
		}
		$all['mode'] = $mode;
		update_option( self::OPTION, $all );
		permitly_log( 'setting_mode', 'settings', 0, $prev . ' -> ' . $mode . ( $why ? ' (' . $why . ')' : '' ) );
	}

	/** True when these settings would enforce on every page of the site. */
	public static function is_site_enforce( $s ) {
		return 'enforce' === ( $s['mode'] ?? '' ) && 'site' === ( $s['scope'] ?? '' );
	}

	public static function is_on() {
		return 'off' !== self::get( 'mode' );
	}

	public static function is_enforcing() {
		return 'enforce' === self::get( 'mode' );
	}

	/**
	 * Settings that hold an address on the plugin vendor's own email domain (the support address's domain).
	 * Parent contact and staff alerts must go to the organization, never to the plugin's vendor.
	 * Returns setting key => address.
	 */
	public static function vendor_addresses() {
		$vendor = strtolower( (string) substr( strrchr( Permitly_Help::EMAIL, '@' ), 1 ) );
		$out    = array();
		if ( '' === $vendor ) {
			return $out;
		}
		foreach ( array( 'revocation_email', 'alert_email' ) as $k ) {
			$a = strtolower( trim( (string) self::get( $k ) ) );
			$d = (string) substr( (string) strrchr( $a, '@' ), 1 );
			if ( '' !== $d && ( $d === $vendor || '.' . $vendor === substr( $d, -strlen( '.' . $vendor ) ) ) ) {
				$out[ $k ] = $a;
			}
		}
		return $out;
	}

	/** Inline warning for one email field on the Settings screen, or ''. */
	public static function vendor_warning( $k ) {
		$v = self::vendor_addresses();
		if ( empty( $v[ $k ] ) ) {
			return '';
		}
		return '<span class="permitly-help permitly-warn">This is the plugin vendor\'s address, not your organization\'s. ' . ( 'revocation_email' === $k ? 'Parents see it on the consent form and in every email, and send revocations to it.' : 'Staff alerts would go to the vendor instead of your team.' ) . ' Use an inbox your organization reads.</span>';
	}
}
