<?php
/**
 * Safe defaults when Permitly Pro stops running, or a site loses touch with its main site.
 *
 * 1. Shared registry safety: a site that follows a main site's registry (Pro) and has not synced for
 *    2 days warns staff; after 7 days, photos of children from the shared registry count as Blocked
 *    until syncing works again, so a revocation recorded on the main site can never be missed.
 *    This lives in the free core on purpose: it keeps working even if Pro itself has stopped on this site.
 * 2. A clear notice (and one email) when Pro is paused on a site that had it, listing what stopped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Lapse {

	const WARN_DAYS = 2;
	const HIDE_DAYS = 7;
	const FLAGS     = 'permitly_lapse_flags';

	private static $state = null;

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/* ---------- shared registry ---------- */

	/** ok, warn (no sync for 2+ days) or stale (7+ days: shared-registry photos are hidden). */
	public static function hub_state() {
		if ( null !== self::$state ) {
			return self::$state;
		}
		$o = get_option( 'permitly_hub', array() );
		if ( ! is_array( $o ) || 'connected' !== ( $o['role'] ?? '' ) ) {
			return self::$state = 'ok';
		}
		$last = ! empty( $o['last_sync'] ) ? strtotime( (string) $o['last_sync'] ) : 0;
		if ( ! $last ) {
			$last = (int) ( $o['connected_at'] ?? 0 );
		}
		if ( ! $last ) {
			return self::$state = 'ok';
		}
		$days = ( current_time( 'timestamp' ) - $last ) / DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return self::$state = ( $days >= self::HIDE_DAYS ? 'stale' : ( $days >= self::WARN_DAYS ? 'warn' : 'ok' ) );
	}

	public static function hub_stale() {
		return 'stale' === self::hub_state();
	}

	/** True when this child came from a main site's registry that this site has lost touch with. */
	public static function blocks( $y ) {
		return $y && (int) ( $y->hub_id ?? 0 ) > 0 && self::hub_stale();
	}

	public static function reset() {
		self::$state = null;
	}

	/* ---------- Pro paused ---------- */

	/** The Pro version is installed but its license is not active (expired, cancelled or never activated). */
	public static function pro_paused() {
		if ( ! function_exists( 'permitly_fs' ) ) {
			return false;
		}
		$fs = permitly_fs();
		return method_exists( $fs, 'is_premium' ) && $fs->is_premium() && ! $fs->can_use_premium_code();
	}

	/** Renewing is a new purchase, so it goes through the pricing page and its renewal consent box. */
	public static function renew_url() {
		return 'https://permitlyplugin.com/#pricing';
	}

	/** What stops while Pro is paused, in plain words. */
	public static function paused_list() {
		return array( 'the parent consent form', 'renewal reminders to parents', 'the revocation checklist and evidence report', 'roster import, exports and the cleanup tools', 'syncing with your other sites' );
	}

	/* ---------- daily check (from the nightly run) ---------- */

	public static function check() {
		self::reset();
		$flags = (array) get_option( self::FLAGS, array() );
		$was   = $flags;
		$to    = Permitly_Settings::get( 'alert_email' );
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );

		$hub = self::hub_state();
		if ( 'ok' === $hub ) {
			if ( ! empty( $flags['hub'] ) ) {
				permitly_log( 'hub_resumed', 'plugin', 0, 'Syncing with the main site works again. Shared-registry photos follow its consent as usual.' );
			}
			unset( $flags['hub'] );
		} elseif ( ( $flags['hub'] ?? '' ) !== $hub ) {
			$flags['hub'] = $hub;
			if ( 'warn' === $hub ) {
				permitly_log( 'hub_not_syncing', 'plugin', 0, 'No sync with the main site for ' . self::WARN_DAYS . ' days.' );
				if ( $to ) {
					wp_mail( $to, 'Permitly on ' . $host . ' has not synced with your main site', 'This site follows the consent registry on your main site, but it has not been able to sync for ' . self::WARN_DAYS . " days. Until it does, a revocation recorded on the main site will not reach this site.\n\nIf it still can't sync after " . self::HIDE_DAYS . " days, Permitly will hide photos of children from the shared registry on this site until syncing works again.\n\nCommon causes: Permitly Pro is not active on the main site or this site, or the connection key changed.\n\nCheck it here: " . admin_url( 'admin.php?page=permitly-settings' ) );
				}
			} else {
				permitly_log( 'hub_stale_hidden', 'plugin', 0, 'No sync with the main site for ' . self::HIDE_DAYS . ' days: photos of children from the shared registry now count as Blocked until syncing works again.' );
				if ( $to ) {
					wp_mail( $to, 'Permitly is hiding shared-registry photos on ' . $host, 'This site has not synced with your main site for ' . self::HIDE_DAYS . " days, so it can't know about recent revocations. To keep children safe, photos of children from the shared registry now count as Blocked and are hidden from visitors.\n\nThey come back on their own as soon as syncing works again. Nothing was deleted.\n\nCheck it here: " . admin_url( 'admin.php?page=permitly-settings' ) );
				}
			}
		}

		if ( self::pro_paused() ) {
			if ( empty( $flags['pro'] ) ) {
				$flags['pro'] = gmdate( 'Y-m-d' );
				permitly_log( 'pro_paused', 'plugin', 0, 'Permitly Pro is not active on this site. Pro tools are paused; records and protection are unchanged.' );
				if ( $to ) {
					wp_mail( $to, 'Permitly Pro is paused on ' . $host, "Your Permitly Pro license is no longer active on this site, so these are paused:\n\n- " . implode( "\n- ", self::paused_list() ) . "\n\nYour consent records are safe, and your site is still protected: photos without consent stay hidden.\n\nRenew to turn everything back on: " . self::renew_url() );
				}
			}
		} else {
			if ( ! empty( $flags['pro'] ) ) {
				permitly_log( 'pro_resumed', 'plugin', 0, 'Permitly Pro is active again.' );
			}
			unset( $flags['pro'] );
		}

		if ( $flags !== $was ) {
			update_option( self::FLAGS, $flags, false );
		}
	}

	/* ---------- notices ---------- */

	public static function notices() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false === strpos( $id, 'permitly' ) && 'dashboard' !== $id ) {
			return;
		}
		echo wp_kses( self::banners(), Permitly_Admin::kses_tags() );
	}

	public static function banners() {
		$h      = '';
		$hub    = self::hub_state();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$own    = ! $screen || false !== strpos( (string) $screen->id, 'permitly' );
		if ( 'stale' === $hub ) {
			$h .= '<div class="notice notice-error permitly-notice"><p><b>Permitly is hiding photos of children from your shared registry.</b> This site has not synced with your main site for ' . (int) self::HIDE_DAYS . ' days, so it can\'t know about recent revocations. Those photos come back on their own once syncing works again. <a href="' . esc_url( admin_url( 'admin.php?page=permitly-settings' ) ) . '">Check the connection</a></p></div>';
		} elseif ( 'warn' === $hub ) {
			$h .= '<div class="notice notice-warning permitly-notice"><p><b>Permitly has not synced with your main site for ' . (int) self::WARN_DAYS . ' days.</b> Revocations recorded there are not reaching this site. After ' . (int) self::HIDE_DAYS . ' days without a sync, photos of children from the shared registry will be hidden until it works again. <a href="' . esc_url( admin_url( 'admin.php?page=permitly-settings' ) ) . '">Check the connection</a></p></div>';
		}
		if ( $own && self::pro_paused() && current_user_can( 'manage_options' ) ) { // Permitly's own screens only.
			$h .= '<div class="notice notice-warning is-dismissible permitly-notice"><p><b>Permitly Pro is paused on this site.</b> The license has expired or is not active, so these are paused: ' . esc_html( implode( ', ', self::paused_list() ) ) . '. Your records are safe, and photos without consent stay hidden. <a href="' . esc_url( self::renew_url() ) . '">Renew Permitly Pro</a></p></div>';
		}
		return $h;
	}
}
