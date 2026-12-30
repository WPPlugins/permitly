<?php
/**
 * Get help: the support report and the ways to reach support.
 *
 * The report lists only technical details about the site (versions, theme, plugins, Permitly settings and counts).
 * It never includes names, photos, consent records or anything else about children or parents.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Help {

	const SLUG     = 'permitly-help';
	const EMAIL    = 'hello@ostaraventures.co';
	const MANUAL   = 'https://permitlyplugin.com/manual/';
	const PROMISE  = 'We aim to reply within 2 business days.';

	/** Plugins known to cache pages, which can delay what visitors see after a change. */
	const CACHE_PLUGINS = array( 'wp-rocket', 'w3-total-cache', 'litespeed-cache', 'wp-super-cache', 'breeze', 'autoptimize', 'sg-cachepress', 'wp-fastest-cache', 'cloudflare', 'hummingbird-performance', 'wp-optimize', 'cache-enabler', 'nitropack', 'swift-performance-lite', 'comet-cache' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 99 );
		add_action( 'admin_menu', array( __CLASS__, 'tidy_menu' ), 9999 );
		add_filter( 'permitly_admin_tabs', array( __CLASS__, 'tab' ), 99 );
	}

	public static function menu() {
		add_submenu_page( 'permitly', 'Get help', 'Get help', Permitly_Admin::CAP, self::SLUG, array( __CLASS__, 'page' ) );
	}

	/** One help entry in the menu: the Freemius Contact Us page stays reachable from Get help, not listed twice. */
	public static function tidy_menu() {
		remove_submenu_page( 'permitly', 'permitly-contact' );
	}

	public static function tab( $tabs ) {
		$tabs[ self::SLUG ] = 'Get help';
		return $tabs;
	}

	/** The Freemius in-plugin contact page, when this site can use it. */
	public static function contact_url() {
		if ( function_exists( 'permitly_fs' ) ) {
			$fs = permitly_fs();
			if ( method_exists( $fs, 'is_registered' ) && $fs->is_registered() && method_exists( $fs, 'contact_url' ) ) {
				return (string) $fs->contact_url();
			}
		}
		return '';
	}

	/** Plain-text support report. Technical details only. */
	public static function report() {
		global $wp_version, $wpdb;
		$theme   = wp_get_theme();
		$lines   = array();
		$plan    = class_exists( 'Permitly_Pro_Plan' ) ? Permitly_Pro_Plan::status() : null;
		$pro     = function_exists( 'permitly_pro_active' ) && permitly_pro_active();
		$lines[] = 'Permitly support report';
		$lines[] = 'Generated: ' . gmdate( 'Y-m-d H:i' ) . ' UTC';
		$lines[] = '';
		$lines[] = 'Permitly: ' . PERMITLY_VERSION . ( $pro ? ' Pro' : ' (free)' ) . ( $plan ? ', ' . $plan['plan'] . ' plan, ' . $plan['count'] . ' children in registry' . ( $plan['cap'] ? ' of ' . $plan['cap'] : '' ) . ( $plan['paused'] ? ', PRO TOOLS PAUSED' : ( $plan['over'] ? ', over plan (grace period)' : '' ) ) : '' );
		$lines[] = 'Mode: ' . Permitly_Settings::get( 'mode' ) . ', scope: ' . Permitly_Settings::get( 'scope' );
		$next    = wp_next_scheduled( Permitly_Cron::HOOK );
		$lines[] = 'Nightly check: ' . ( $next ? 'scheduled for ' . gmdate( 'Y-m-d H:i', $next ) . ' UTC' : 'NOT SCHEDULED' );
		$lines[] = 'Live images on the site: ' . count( Permitly_Usage::index() ) . ' in pages and posts, ' . count( Permitly_Usage::global_index() ) . ' in site-wide places';
		$lines[] = '';
		$lines[] = 'Site: ' . home_url();
		$lines[] = 'WordPress: ' . $wp_version . ( is_multisite() ? ' (multisite)' : '' ) . ', language ' . get_locale();
		$lines[] = 'PHP: ' . PHP_VERSION . ', memory limit ' . ini_get( 'memory_limit' ) . ', database ' . ( method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : 'unknown' );
		$lines[] = 'Server: ' . ( isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown' );
		$lines[] = 'Theme: ' . $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) . ( $theme->parent() ? ' (child of ' . $theme->parent()->get( 'Name' ) . ')' : '' );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$cache  = array();
		$list   = array();
		foreach ( $active as $file ) {
			if ( empty( $all[ $file ] ) ) {
				continue;
			}
			$list[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			if ( in_array( dirname( $file ), self::CACHE_PLUGINS, true ) ) {
				$cache[] = $all[ $file ]['Name'];
			}
		}
		$lines[] = 'Page caching plugins: ' . ( $cache ? implode( ', ', $cache ) : 'none detected' );
		$lines[] = 'Active plugins (' . count( $list ) . '): ' . implode( '; ', $list );
		return implode( "\n", $lines );
	}

	public static function page() {
		Permitly_Admin::head( 'Get help', 'Most answers are in the user manual. If you still need us, send the support report below so we can help on the first reply.' );
		$report  = self::report();
		$contact = self::contact_url();
		$mail    = 'mailto:' . self::EMAIL . '?subject=' . rawurlencode( 'Permitly support: ' . wp_parse_url( home_url(), PHP_URL_HOST ) );

		echo '<div class="permitly-card"><h2>1. Check the manual</h2><p>Step-by-step answers for setup, tagging, the consent form, revocations and plans.</p><a class="button permitly-btn" href="' . esc_url( self::MANUAL ) . '" target="_blank" rel="noopener">Open the user manual</a></div>';

		echo '<div class="permitly-card"><h2>2. Copy your support report</h2><p>It lists your versions, theme, plugins and Permitly settings. <b>It never includes names, photos or consent records.</b></p>';
		echo '<textarea id="permitly-report" class="permitly-report" rows="12" readonly>' . esc_textarea( $report ) . '</textarea>';
		echo '<p><button type="button" class="button permitly-btn" id="permitly-copy-report">Copy report</button> <span id="permitly-copy-done" class="permitly-help" role="status" aria-live="polite"></span></p></div>';

		echo '<div class="permitly-card"><h2>3. Contact support</h2><p>Tell us what you expected, what happened instead, and paste the report. ' . esc_html( self::PROMISE ) . '</p><p>';
		if ( $contact ) {
			echo '<a class="button permitly-btn" href="' . esc_url( $contact ) . '">Contact support</a> ';
		}
		echo '<a class="button' . ( $contact ? '' : ' permitly-btn' ) . '" href="' . esc_url( $mail ) . '">Email ' . esc_html( self::EMAIL ) . '</a></p></div>';
		Permitly_Admin::foot();
	}

	/** Copy-report button on the Get help page, added with wp_add_inline_script(). */
	public static function copy_script() {
		return "( function () {\n\tvar b = document.getElementById( 'permitly-copy-report' ), t = document.getElementById( 'permitly-report' ), d = document.getElementById( 'permitly-copy-done' );\n\tif ( ! b || ! t ) { return; }\n\tb.addEventListener( 'click', function () {\n\t\tvar done = function () { d.textContent = 'Copied. Paste it into your message.'; };\n\t\tif ( navigator.clipboard && window.isSecureContext ) {\n\t\t\tnavigator.clipboard.writeText( t.value ).then( done, function () { t.select(); document.execCommand( 'copy' ); done(); } );\n\t\t} else {\n\t\t\tt.select(); document.execCommand( 'copy' ); done();\n\t\t}\n\t} );\n} )();";
	}
}
