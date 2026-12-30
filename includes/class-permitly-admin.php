<?php
/**
 * wp-admin screens: Dashboard, Review images, Registry, Revocations, Activity, Settings.
 * Every change goes through admin-post with a nonce and a capability check, and is logged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Admin {

	const CAP       = 'edit_others_posts';
	const CAP_ADMIN = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_page_access_denied', array( __CLASS__, 'old_page_redirect' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		foreach ( array( 'save_youth', 'revoke', 'quick_tag', 'settings', 'mode', 'run_check', 'demo', 'confirm_site', 'delete_youth', 'merge_youth', 'keep_separate', 'looks_right', 'remove_flagged', 'send_held', 'discard_held', 'discard_all_held', 'release_hold', 'remove_demo', 'email_revocation', 'terms_ack', 'unsort_all' ) as $a ) {
			add_action( 'admin_post_permitly_' . $a, array( __CLASS__, 'do_' . $a ) );
		}
	}

	/* ---------- plumbing ---------- */

	/** Links saved before the rename (admin.php?page=consent-guard...) go to the same screen under its new name. */
	public static function old_page_redirect() {
		global $plugin_page; // Set by WordPress from the address before this hook runs.
		$page = sanitize_key( (string) $plugin_page );
		if ( 0 !== strpos( $page, 'consent-guard' ) ) {
			return;
		}
		wp_safe_redirect( self::url( 'permitly' . substr( $page, strlen( 'consent-guard' ) ) ) );
		exit;
	}

	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><g transform="rotate(-7 12 12)"><path fill="black" fill-rule="evenodd" d="M4.4 2.2h15.2v18.4H4.4ZM5.8 3.6v12.4h12.4V3.6Z"/></g><path d="M7.4 12.2 10.6 15.4 21.8 2.8" fill="none" stroke="black" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>' ); // phpcs:ignore
		add_menu_page( 'Permitly', 'Permitly', self::CAP, 'permitly', array( __CLASS__, 'page_dashboard' ), $icon );
		add_submenu_page( 'permitly', 'Dashboard', 'Dashboard', self::CAP, 'permitly', array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( 'permitly', 'Review images', 'Review images', self::CAP, 'permitly-review', array( __CLASS__, 'page_review' ) );
		add_submenu_page( 'permitly', 'Registry', 'Registry', self::CAP, 'permitly-registry', array( __CLASS__, 'page_registry' ) );
		add_submenu_page( 'permitly', 'Revocations', 'Revocations', self::CAP, 'permitly-revocations', array( __CLASS__, 'page_revocations' ) );
		add_submenu_page( 'permitly', 'Activity', 'Activity', self::CAP, 'permitly-log', array( __CLASS__, 'page_log' ) );
		add_submenu_page( 'permitly', 'Settings', 'Settings', self::CAP_ADMIN, 'permitly-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function assets( $hook ) {
		$ours = false !== strpos( (string) $hook, 'permitly' );
		if ( $ours || in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'permitly-admin', PERMITLY_URL . 'assets/admin.css', array(), PERMITLY_VERSION );
		}
		if ( false !== strpos( (string) $hook, 'permitly-help' ) ) {
			wp_register_script( 'permitly-help', false, array(), PERMITLY_VERSION, true );
			wp_enqueue_script( 'permitly-help' );
			wp_add_inline_script( 'permitly-help', Permitly_Help::copy_script() );
		}
		if ( 'post.php' === $hook ) {
			wp_register_script( 'permitly-media', false, array(), PERMITLY_VERSION, true );
			wp_enqueue_script( 'permitly-media' );
			wp_add_inline_script( 'permitly-media', Permitly_Media::who_focus_script() );
		}
		if ( false !== strpos( (string) $hook, 'permitly-settings' ) ) {
			wp_enqueue_media();
			wp_enqueue_script( 'permitly-admin', PERMITLY_URL . 'assets/admin.js', array( 'jquery' ), PERMITLY_VERSION, true );
		}
	}

	const VIEW = 'permitly_view';

	/**
	 * Address of a Permitly screen. When it carries view settings (a filter, a page number, a record to open, a
	 * message), it also carries a nonce, and arg() reads those settings only when that nonce checks out.
	 */
	public static function url( $page = 'permitly', $args = array() ) {
		if ( $args ) {
			$args['_permitly_view'] = wp_create_nonce( self::VIEW );
		}
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) );
	}

	/** Hidden nonce field for the screens' GET filter forms (search, program, find a child). */
	public static function view_field() {
		return '<input type="hidden" name="_permitly_view" value="' . esc_attr( wp_create_nonce( self::VIEW ) ) . '">';
	}

	/**
	 * One view setting from the address, sanitized as text, or '' when it is missing or the address does not carry
	 * this user's view nonce (an old or forged link then opens the screen's default view).
	 */
	public static function arg( $key ) {
		static $checked = array();
		$nonce = isset( $_GET['_permitly_view'] ) && is_scalar( $_GET['_permitly_view'] ) ? sanitize_text_field( wp_unslash( $_GET['_permitly_view'] ) ) : '';
		if ( ! isset( $checked[ $nonce ] ) ) {
			$checked[ $nonce ] = '' !== $nonce && (bool) wp_verify_nonce( $nonce, self::VIEW );
		}
		if ( ! $checked[ $nonce ] || ! isset( $_GET[ $key ] ) || ! is_scalar( $_GET[ $key ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
	}

	public static function guard( $action, $cap = self::CAP ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( 'You do not have permission to do that.' );
		}
		check_admin_referer( 'permitly_' . $action );
	}

	public static function back( $page, $msg, $extra = array() ) {
		wp_safe_redirect( self::url( $page, array_merge( array( 'permitly_msg' => rawurlencode( $msg ) ), $extra ) ) );
		exit;
	}

	/**
	 * Tags and attributes the plugin's own admin markup uses. Every admin echo of built HTML goes through
	 * wp_kses() with this list, so nothing outside it can reach the page.
	 */
	public static function kses_tags() {
		static $tags = null;
		if ( null !== $tags ) {
			return $tags;
		}
		$tags   = wp_kses_allowed_html( 'post' );
		$common = array(
			'class'       => true,
			'id'          => true,
			'style'       => true,
			'title'       => true,
			'role'        => true,
			'hidden'      => true,
			'tabindex'    => true,
			'lang'        => true,
			'dir'         => true,
			'data-*'      => true,
			'aria-hidden' => true,
			'aria-label'  => true,
			'aria-live'   => true,
			'aria-pressed' => true,
			'aria-current' => true,
			'aria-describedby' => true,
			'aria-expanded' => true,
			'aria-controls' => true,
		);
		$add = array(
			'form'           => array( 'action' => true, 'method' => true, 'enctype' => true, 'novalidate' => true ),
			'input'          => array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'disabled' => true, 'readonly' => true, 'required' => true, 'placeholder' => true, 'maxlength' => true, 'min' => true, 'max' => true, 'step' => true, 'accept' => true, 'autocomplete' => true, 'form' => true, 'multiple' => true, 'size' => true, 'pattern' => true, 'inputmode' => true, 'onclick' => true, 'onchange' => true ),
			'button'         => array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true, 'form' => true, 'onclick' => true ),
			'select'         => array( 'name' => true, 'required' => true, 'disabled' => true, 'multiple' => true, 'form' => true, 'onchange' => true ),
			'option'         => array( 'value' => true, 'selected' => true, 'disabled' => true, 'label' => true ),
			'optgroup'       => array( 'label' => true, 'disabled' => true ),
			'textarea'       => array( 'name' => true, 'rows' => true, 'cols' => true, 'placeholder' => true, 'readonly' => true, 'required' => true, 'maxlength' => true, 'disabled' => true ),
			'label'          => array( 'for' => true ),
			'fieldset'       => array( 'disabled' => true ),
			'legend'         => array(),
			'details'        => array( 'open' => true ),
			'summary'        => array(),
			'template'       => array(),
			'a'              => array( 'href' => true, 'rel' => true, 'target' => true, 'download' => true, 'onclick' => true ),
			'img'            => array( 'src' => true, 'srcset' => true, 'sizes' => true, 'alt' => true, 'width' => true, 'height' => true, 'loading' => true, 'decoding' => true ),
			'svg'            => array( 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'focusable' => true, 'preserveaspectratio' => true, 'version' => true ),
			'g'              => array( 'transform' => true, 'fill' => true, 'stroke' => true ),
			'path'           => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'opacity' => true, 'fill-rule' => true, 'clip-rule' => true, 'transform' => true ),
			'rect'           => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'cx' => true, 'cy' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linejoin' => true, 'opacity' => true, 'transform' => true ),
			'circle'         => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-dasharray' => true, 'opacity' => true ),
			'line'           => array( 'x1' => true, 'x2' => true, 'y1' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true ),
			'polyline'       => array( 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ),
			'defs'           => array(),
			'lineargradient' => array( 'x1' => true, 'x2' => true, 'y1' => true, 'y2' => true, 'gradientunits' => true ),
			'stop'           => array( 'offset' => true, 'stop-color' => true, 'stop-opacity' => true ),
			'use'            => array( 'href' => true ),
		);
		foreach ( $add as $tag => $attrs ) {
			$tags[ $tag ] = array_merge( isset( $tags[ $tag ] ) ? $tags[ $tag ] : array(), $attrs );
		}
		foreach ( $tags as $tag => $attrs ) {
			$tags[ $tag ] = array_merge( is_array( $attrs ) ? $attrs : array(), $common );
		}
		return $tags;
	}

	public static function post_form( $action, $inner, $class = '' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="' . esc_attr( $class ) . '">'
			. '<input type="hidden" name="action" value="permitly_' . esc_attr( $action ) . '">'
			. wp_nonce_field( 'permitly_' . $action, '_wpnonce', true, false ) . $inner . '</form>';
	}

	public static function notices() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'permitly' ) ) {
			return;
		}
		if ( '' !== self::arg( 'permitly_msg' ) ) {
			echo '<div class="notice notice-success is-dismissible permitly-notice"><p>' . esc_html( self::arg( 'permitly_msg' ) ) . '</p></div>';
		}
		$v = Permitly_Settings::vendor_addresses();
		if ( $v && current_user_can( self::CAP_ADMIN ) ) {
			$names = array(
				'revocation_email' => 'Revocation and questions email (parents see it)',
				'alert_email'      => 'Alert email (staff alerts)',
			);
			$items = array();
			foreach ( $v as $k => $a ) {
				$items[] = esc_html( $names[ $k ] ) . ': <b>' . esc_html( $a ) . '</b>';
			}
			echo wp_kses( '<div class="notice notice-warning permitly-notice permitly-vendor-addr"><p><b>Use your organization\'s email addresses.</b> These settings point to the plugin vendor, not to your team: ' . implode( '; ', $items ) . '. Parents and staff alerts should reach an inbox your organization reads. <a href="' . esc_url( self::url( 'permitly-settings' ) ) . '">Change them in Settings</a>.</p></div>', self::kses_tags() );
		}
	}

	public static function head( $title, $sub = '' ) {
		$mode  = Permitly_Settings::get( 'mode' );
		$scope = Permitly_Settings::get( 'scope' );
		$label = array(
			'off'     => 'Off',
			'watch'   => 'Watch-only',
			'enforce' => 'Enforcing',
		)[ $mode ];
		echo '<div class="wrap permitly-wrap">';
		echo wp_kses( '<div class="permitly-band"><div class="permitly-wm"><svg class="permitly-wm-mark" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><defs><linearGradient id="permitly-wml" x1="0" x2="1" y1="0" y2="1"><stop offset="0" stop-color="#e3eefe"/><stop offset="1" stop-color="#b3d0fb"/></linearGradient><linearGradient id="permitly-wmg" x1="0" x2="1" y1="0" y2="1"><stop offset="0" stop-color="#4d9bff"/><stop offset="1" stop-color="#0070f3"/></linearGradient></defs><g transform="rotate(-7 12 12)"><rect x="4.4" y="2.2" width="15.2" height="18.392" rx=".35" fill="#fff" stroke="#0f1c17" stroke-width="1.1" stroke-linejoin="round"/><rect x="5.768000000000001" y="3.568" width="12.463999999999999" height="12.463999999999999" fill="url(#permitly-wml)"/><circle cx="9.133280000000001" cy="6.93328" r="1.2464" fill="#7fb0f8" opacity=".85"/><path d="M5.768000000000001 13.788479999999998 9.507200000000001 10.4232 12.0 12.292799999999998 14.492799999999999 9.799999999999999 18.232 13.289919999999999V16.032H5.768000000000001Z" fill="#4d9bff" opacity=".45"/></g><path d="M7.4 12.2 10.6 15.4 21.8 2.8" fill="none" stroke="#fff" stroke-width="4.7" stroke-linecap="round" stroke-linejoin="round"/><path d="M7.4 12.2 10.6 15.4 21.8 2.8" fill="none" stroke="url(#permitly-wmg)" stroke-width="2.7" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="permitly-wm-t"><b>Permitly' . ( permitly_pro_active() ? ' <span class="permitly-pro-tag">Pro</span>' : '' ) . '</b><small>by Ostara Ventures</small></span></div>', self::kses_tags() );
		echo '<div class="permitly-mode permitly-mode-' . esc_attr( $mode ) . '"><span class="permitly-dot"></span>' . esc_html( $label ) . '<span class="permitly-sep">·</span>' . ( 'site' === $scope ? 'Whole site' : 'Test pages only' ) . '</div></div>';
		echo '<nav class="permitly-tabs">';
		$tabs = array(
			'permitly'             => 'Dashboard',
			'permitly-review'      => 'Review images',
			'permitly-registry'    => 'Registry',
			'permitly-revocations' => 'Revocations',
			'permitly-log'         => 'Activity',
		);
		if ( current_user_can( self::CAP_ADMIN ) ) {
			$tabs['permitly-settings'] = 'Settings';
		}
		$tabs = (array) apply_filters( 'permitly_admin_tabs', $tabs );
		global $plugin_page;
		$cur = sanitize_key( (string) $plugin_page );
		foreach ( $tabs as $slug => $t ) {
			echo '<a href="' . esc_url( self::url( $slug ) ) . '"' . ( $cur === $slug ? ' aria-current="page"' : '' ) . '>' . esc_html( $t ) . '</a>';
		}
		echo '</nav><h1 class="permitly-h1">' . esc_html( $title ) . '</h1>';
		if ( $sub ) {
			echo '<p class="permitly-sub">' . esc_html( $sub ) . '</p>';
		}
		echo '<hr class="wp-header-end">';
		self::terms_card();
		do_action( 'permitly_after_head', $cur );
	}

	/** The Terms of Service in force. Bump TERMS_VERSION when the terms change, so administrators see them again. */
	const TERMS_URL     = 'https://permitlyplugin.com/terms/';
	const TERMS_VERSION = '2026-11-02.1';

	/** Shown to administrators until they acknowledge the current terms. Records who and when in the Activity log. */
	public static function terms_card() {
		if ( ! current_user_can( self::CAP_ADMIN ) ) {
			return;
		}
		$ack = get_option( 'permitly_terms_ack', array() );
		if ( is_array( $ack ) && ( $ack['version'] ?? '' ) === self::TERMS_VERSION ) {
			return;
		}
		$inner = '<button class="button permitly-btn">I agree</button> <a class="button" href="' . esc_url( self::TERMS_URL ) . '" target="_blank" rel="noopener">Read the terms</a>';
		echo wp_kses( '<div class="permitly-card permitly-callout permitly-terms-card"><h2>Permitly Terms of Service and License</h2><p>By using Permitly, your organization agrees to the <a href="' . esc_url( self::TERMS_URL ) . '" target="_blank" rel="noopener">Permitly Terms of Service and License</a>. Permitly is a tool, not legal advice, and is provided as is; your organization remains responsible for its own legal compliance.</p>' . self::post_form( 'terms_ack', $inner ) . '</div>', self::kses_tags() );
	}

	public static function do_terms_ack() {
		self::guard( 'terms_ack', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$u = wp_get_current_user();
		update_option(
			'permitly_terms_ack',
			array(
				'version' => self::TERMS_VERSION,
				'user'    => (int) $u->ID,
				'name'    => $u->display_name,
				'when'    => current_time( 'mysql' ),
			),
			false
		);
		permitly_log( 'terms_accepted', 'settings', 0, $u->display_name . ' agreed to the Permitly Terms of Service and License (version ' . self::TERMS_VERSION . ') for this site.' );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : self::url() );
		exit;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Small note about what Pro adds, with a plain link. Shown only on Permitly's own screens, where a Pro feature would appear. */
	public static function pro_card( $title, $text ) {
		echo '<div class="permitly-card permitly-pro"><span class="permitly-pro-tag">Pro</span><h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $text ) . '</p><a href="' . esc_url( self::upgrade_url() ) . '">About Permitly Pro</a></div>';
	}

	/** The website's pricing page, where the renewal consent box sits before checkout. */
	public static function upgrade_url() {
		return 'https://permitlyplugin.com/#pricing';
	}

	public static function foot() {
		echo '<p class="permitly-fine">Permitly never deletes, moves or edits an image or a page. It helps manage consent and is not legal advice. <a href="' . esc_url( self::url( 'permitly-help' ) ) . '">Get help</a> &middot; <a href="https://permitlyplugin.com/manual/" target="_blank" rel="noopener">User manual</a> &middot; <a href="' . esc_url( self::TERMS_URL ) . '" target="_blank" rel="noopener">Terms of Service</a></p></div>';
	}

	/* ---------- Dashboard ---------- */

	/** Finish setup: shown on the Dashboard until the organization has added its own programs and locations. */
	public static function setup_card() {
		$missing = Permitly_Settings::setup_missing();
		if ( ! $missing ) {
			return;
		}
		$rows = array(
			'programs'  => array( 'Programs', 'Camps, classes and teams you run, for example Summer Day Camp or Youth Soccer.' ),
			'locations' => array( 'Locations', 'Your branches, schools or sites.' ),
		);
		$tick = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="m8.5 12.5 2.4 2.4 4.8-5.3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
		$todo = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.6" stroke-dasharray="3 3"/></svg>';
		$list = '';
		foreach ( $rows as $k => $r ) {
			$done  = ! in_array( $k, $missing, true );
			$list .= '<li class="' . ( $done ? 'is-done' : 'is-todo' ) . '">' . ( $done ? $tick : $todo ) . '<span><b>' . esc_html( $r[0] ) . '</b><small>' . ( $done ? 'Added' : esc_html( $r[1] ) ) . '</small></span></li>';
		}
		echo wp_kses( '<div class="permitly-card permitly-setup"><h2>Finish setup</h2><p>Add the programs and locations you run. Your team uses them to sort and assign photos, and parents pick from them on the consent form.</p><ul class="permitly-setup-list">' . $list . '</ul>', self::kses_tags() );
		if ( current_user_can( self::CAP_ADMIN ) ) {
			echo '<p><a class="button permitly-btn" href="' . esc_url( self::url( 'permitly-settings' ) . '#permitly-lists' ) . '">' . esc_html( 2 === count( $missing ) ? 'Add programs and locations' : 'Add ' . $missing[0] ) . '</a></p>';
		} else {
			echo '<p class="permitly-help">Ask an administrator to add them under Permitly, Settings.</p>';
		}
		echo '</div>';
	}

	public static function page_dashboard() {
		$counts = Permitly_Status::counts();
		$last   = get_option( 'permitly_last_check' );
		$mode   = Permitly_Settings::get( 'mode' );
		self::head( 'Dashboard', 'Every image starts uncleared until each tagged child has consent for that exact use.' );
		self::setup_card();
		$hold = (array) get_option( 'permitly_breaker_hold', array() );
		if ( $hold ) {
			echo '<div class="permitly-card permitly-callout permitly-warn-card"><h2>A large change is on hold</h2><p>The nightly check found an unusual number of images that newly need review or are out of scope, which usually means a bulk action or import went wrong. <b>' . (int) count( $hold ) . '</b> of them stay visible until you confirm. Revoked and Blocked images are still hidden.</p>';
			echo '<p><a class="button" href="' . esc_url( self::url( 'permitly-review', array( 'held' => 1 ) ) ) . '">Look at the held images</a></p>';
			if ( current_user_can( self::CAP_ADMIN ) ) {
				echo wp_kses( self::post_form( 'release_hold', '<button class="button permitly-btn">The change is right: apply it</button>' ), self::kses_tags() );
			}
			echo '</div>';
		}

		if ( 'enforce' !== $mode ) {
			echo '<div class="permitly-card permitly-callout">' . ( 'off' === $mode ? '<b>Permitly is off.</b> Nothing is checked or hidden.' : '<b>Watch-only.</b> Nothing changes for visitors. Open any in-scope page while logged in and select <b>Preview Permitly</b> in the toolbar to see what would be hidden.' ) . '</div>';
		}

		self::site_card( $last );
		Permitly_Unmatched::card();

		echo '<div class="permitly-tiles">';
		$total = array_sum( $counts );
		echo '<a class="permitly-tile" href="' . esc_url( self::url( 'permitly-review' ) ) . '"><span class="n">' . (int) $total . '</span><span class="l">All images</span></a>';
		foreach ( Permitly_Status::labels() as $k => $l ) {
			echo wp_kses( '<a class="permitly-tile permitly-t-' . esc_attr( $k ) . '" href="' . esc_url( self::url( 'permitly-review', array( 'status' => $k ) ) ) . '"><span class="n">' . (int) $counts[ $k ] . '</span><span class="l">' . Permitly_Status::chip( $k ) . '</span></a>', self::kses_tags() );
		}
		echo '</div>';

		echo '<div class="permitly-grid2">';
		echo '<div class="permitly-card"><h2>Nightly check</h2>';
		if ( $last ) {
			echo '<p>Last run ' . esc_html( mysql2date( 'M j, g:i a', $last['time'] ) ) . ( $last['manual'] ? ' (manual)' : '' ) . '.</p>';
			echo '<ul class="permitly-list"><li><b>' . (int) $last['live'] . '</b> images live on in-scope pages</li><li><b>' . (int) $last['hidden_now'] . '</b> of them not cleared' . ( 'enforce' === $mode ? ' (hidden from visitors)' : ' (would be hidden)' ) . '</li>';
			if ( ! empty( $last['tripped'] ) ) {
				echo '<li class="permitly-warn"><b>Circuit breaker tripped.</b> A large change was held back. See the card above.</li>';
			}
			echo '</ul>';
		} else {
			echo '<p>Not run yet.</p>';
		}
		echo wp_kses( self::post_form( 'run_check', '<button class="button permitly-btn">Run check now</button>' ), self::kses_tags() );
		echo '</div>';

		echo '<div class="permitly-card"><h2>Revocations</h2>';
		$rev = Permitly_DB::all_youth( array( 'status' => 'revoked' ) );
		if ( ! $rev ) {
			echo '<p>No revocations.</p>';
		} else {
			echo '<ul class="permitly-list">';
			foreach ( array_slice( $rev, 0, 6 ) as $y ) {
				$extra = apply_filters( 'permitly_revocation_summary', '', $y );
				echo wp_kses( '<li>' . Permitly_Status::chip( 'revoked' ) . ' <b>' . esc_html( $y->initials ) . '</b> · ' . esc_html( $y->program ) . ( $extra ? ' · ' . esc_html( $extra ) : '' ) . '</li>', self::kses_tags() );
			}
			echo '</ul><a class="button" href="' . esc_url( self::url( 'permitly-revocations' ) ) . '">Open revocations</a>';
		}
		echo '</div></div>';

		echo '<div class="permitly-card"><h2>Recent activity</h2>';
		self::log_table( 8 );
		echo '</div>';
		self::foot();
	}

	/** The size of the job: live images across the whole site, whatever the current scope. */
	private static function site_card( $last ) {
		$site = is_array( $last ) && ! empty( $last['site'] ) ? $last['site'] : null;
		echo '<div class="permitly-card permitly-site">';
		if ( ! $site ) {
			echo '<h2>Your whole site</h2><p>Run a check to see how many images are live across the whole site and how many still need review.</p>';
			echo wp_kses( self::post_form( 'run_check', '<button class="button permitly-btn">Run check now</button>' ), self::kses_tags() );
			echo '</div>';
			return;
		}
		$todo = (int) $site['by']['review'];
		$prob = (int) $site['hide_confirmed'];
		echo '<h2>Your whole site</h2><p class="permitly-big"><b>' . esc_html( number_format_i18n( $site['live'] ) ) . '</b> live images, <b>' . esc_html( number_format_i18n( $todo ) ) . '</b> not reviewed' . ( $prob ? ', <b>' . esc_html( number_format_i18n( $prob ) ) . '</b> confirmed problems' : '' ) . '.</p>';
		$pct = $site['live'] ? (int) round( 100 * $site['by']['cleared'] / $site['live'] ) : 0;
		echo '<div class="permitly-meter" role="img" aria-label="' . esc_attr( $pct . '% cleared' ) . '"><span style="width:' . (int) $pct . '%"></span></div>';
		echo '<p class="permitly-muted">' . (int) $pct . '% cleared · ' . esc_html( number_format_i18n( $site['pages_total'] ) ) . ' published pages and posts' . ( $site['places'] ? ' · ' . (int) $site['places'] . ' ' . esc_html( _n( 'image', 'images', (int) $site['places'], 'permitly' ) ) . ' in site-wide places like menus, widgets and templates' : '' ) . '</p>';
		$deadline = ( new DateTime( '2027-01-01 00:00:00', wp_timezone() ) )->getTimestamp();
		$days     = (int) ceil( ( $deadline - time() ) / DAY_IN_SECONDS );
		if ( $days > 0 && $todo ) {
			echo '<p class="permitly-muted">California organizations: ' . (int) $days . ' days until AB 2007 takes effect on January 1, 2027.</p>';
		}
		if ( ! permitly_pro_active() && $todo > 50 ) {
			echo '<p class="permitly-help">Pro adds bulk tagging, page-by-page review, stock auto-sort, staff batches and progress by location. <a href="' . esc_url( self::upgrade_url() ) . '">See Pro</a></p>';
		}
		echo '</div>';
	}

	/* ---------- Review images ---------- */

	public static function page_review() {
		$status = sanitize_key( self::arg( 'status' ) );
		$paged  = max( 1, absint( self::arg( 'paged' ) ) );
		$batch  = sanitize_key( self::arg( 'batch' ) );
		$args   = array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => array( 'image', 'video' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		if ( '' !== self::arg( 'held' ) ) {
			$args['post__in'] = array_merge( array( 0 ), array_keys( (array) get_option( 'permitly_breaker_hold', array() ) ) );
		}
		if ( $status && in_array( $status, Permitly_Status::ALL, true ) ) {
			$args['meta_query'] = array(
				array(
					'key'   => '_permitly_status',
					'value' => $status,
				),
			);
		}
		$args = (array) apply_filters( 'permitly_review_query_args', $args );
		$ids  = get_posts( $args );
		// Groups: by default only images on the website that still need an answer.
		$view = sanitize_key( self::arg( 'view' ) );
		$view = in_array( $view, array( 'decide', 'unused', 'auto', 'ai', 'all' ), true ) ? $view : ( $status || '' !== self::arg( 'held' ) || $batch || '' !== self::arg( 'permitly_post' ) || '' !== self::arg( 'loc' ) ? 'all' : 'decide' );
		$groups = Permitly_Sort::groups( $ids );
		if ( 'all' === $view ) {
			// Every matching image, live ones first; site-wide places (menus, widgets, templates) first of all.
			$live = Permitly_Sort::live();
			$w    = array();
			foreach ( $ids as $i => $aid ) {
				$w[ $aid ] = array( $live[ $aid ] ?? 0, -$i );
			}
			usort(
				$ids,
				function ( $a, $b ) use ( $w ) {
					return $w[ $b ] <=> $w[ $a ];
				}
			);
		} else {
			$ids = $groups[ $view ];
		}
		if ( 'ai' === $view && '' !== self::arg( 'spot' ) ) {
			shuffle( $ids );
			$ids = array_slice( $ids, 0, 25 );
		}
		$total = count( $ids );
		$per   = 36;
		$pages = max( 1, (int) ceil( count( $ids ) / $per ) );
		$ids   = array_slice( $ids, ( $paged - 1 ) * $per, $per );

		$subs = array(
			'decide' => 'Images on your website that may show people and still need an answer. The ones on the most pages come first.',
			'unused' => 'These need an answer but are not used on any page, so visitors do not see them. If someone adds one to a page, it moves to Needs a decision.',
			'auto'   => 'Sorted automatically as graphics: SVG and icon files, very small images, and PNG, GIF or WebP files named like logos or icons. Photos are never sorted by name. Put back any that are wrong.',
			'ai'     => 'The people check found no person in these, so they no longer need review. Spot-check a few, and put back any that are wrong.',
			'all'    => 'Every image in your media library, live images first.',
		);
		self::head( 'Review images', $subs[ $view ] );
		$tabs = array(
			'decide' => 'Needs a decision',
			'unused' => 'Not on your site',
			'auto'   => 'Graphics, sorted automatically',
		);
		if ( permitly_pro_active() || $groups['ai'] ) {
			$tabs['ai'] = 'No people (AI)';
		}
		echo '<div class="permitly-filters permitly-groups">';
		foreach ( $tabs as $k => $l ) {
			echo '<a href="' . esc_url( self::url( 'permitly-review', array( 'view' => $k ) ) ) . '"' . ( $view === $k && ! $status ? ' aria-current="true"' : '' ) . '>' . esc_html( $l ) . ' <span class="permitly-count">' . esc_html( number_format_i18n( count( $groups[ $k ] ) ) ) . '</span></a>';
		}
		echo '</div><div class="permitly-filters permitly-filters-more"><span class="permitly-muted">By status:</span>';
		foreach ( Permitly_Status::labels() as $k => $l ) {
			echo '<a href="' . esc_url( self::url( 'permitly-review', array( 'status' => $k ) ) ) . '"' . ( $status === $k ? ' aria-current="true"' : '' ) . '>' . esc_html( $l ) . '</a>';
		}
		echo '<a href="' . esc_url( self::url( 'permitly-review', array( 'view' => 'all' ) ) ) . '"' . ( 'all' === $view && ! $status ? ' aria-current="true"' : '' ) . '>All images</a></div>';
		if ( 'ai' === $view && $groups['ai'] ) {
			echo '<div class="permitly-card permitly-spot"><p><b>Spot-check before you rely on it.</b> Look through 25 at random. If any shows a person, select Put back on that image.</p><a class="button permitly-btn" href="' . esc_url( self::url( 'permitly-review', array( 'view' => 'ai', 'spot' => 1 ) ) ) . '">Spot-check 25 at random</a>';
			if ( current_user_can( self::CAP_ADMIN ) ) {
				echo wp_kses( ' ' . self::post_form( 'unsort_all', '<button class="button" onclick="return confirm(\'Put all ' . (int) count( $groups['ai'] ) . ' images the people check sorted back into review?\')">Put all back in review</button>', 'permitly-inline-form' ), self::kses_tags() );
			}
			echo '</div>';
		}
		do_action( 'permitly_review_groups', $view, $groups );

		if ( has_action( 'permitly_review_toolbar' ) ) {
			do_action( 'permitly_review_toolbar', $status );
		} elseif ( count( $ids ) > 12 ) {
			self::pro_card( 'Clean up hundreds of images at once', 'Permitly Pro adds bulk tagging, page-by-page review, stock auto-sort, staff batches and progress by location, so a large library gets done in days, not months.' );
		}
		if ( ! $ids ) {
			echo '<div class="permitly-card"><p>No images here.</p></div>';
		}
		echo '<div class="permitly-review">';
		foreach ( $ids as $id ) {
			$s    = Permitly_Status::get( $id );
			$live = Permitly_Usage::live_label( $id );
			$img  = wp_get_attachment_image( $id, 'medium', false, array( 'loading' => 'lazy' ) );
			echo wp_kses( '<div class="permitly-rcard">' . apply_filters( 'permitly_review_card_select', '', $id ) . '<a class="permitly-thumb" href="' . esc_url( get_edit_post_link( $id ) ) . '">' . $img . '</a>', self::kses_tags() );
			$how  = Permitly_Sort::sorted_by( $id );
			echo wp_kses( '<div class="permitly-rmeta">' . Permitly_Status::chip( $s ) . ( $live ? ' <span class="permitly-live">' . esc_html( $live ) . '</span>' : '' ) . ( $how ? ' <span class="permitly-sorted">' . ( 'ai' === $how ? 'No people (AI)' : 'Graphic (automatic)' ) . '</span>' : '' ) . '</div>', self::kses_tags() );
			echo '<div class="permitly-rtitle">' . esc_html( get_the_title( $id ) ) . '</div>';
			do_action( 'permitly_review_card_extra', $id, $s );
			$btns = '';
			foreach ( array(
				'stock'            => 'Stock',
				'graphic'          => 'No people',
				'adults'           => 'Adults only',
				'not_identifiable' => 'Kids, not identifiable',
			) as $k => $l ) {
				$btns .= '<button name="tag" value="' . esc_attr( $k ) . '" class="button button-small">' . esc_html( $l ) . '</button>';
			}
			$btns .= '<a class="button button-small permitly-btn" href="' . esc_url( get_edit_post_link( $id, 'raw' ) . '#permitly-who' ) . '">Kids identifiable: tag them</a>';
			if ( $how ) {
				$btns = '<button name="tag" value="unsort" class="button button-small permitly-btn">Put back in review</button>' . $btns;
			}
			$back  = '<input type="hidden" name="status" value="' . esc_attr( $status ) . '"><input type="hidden" name="view" value="' . esc_attr( $view ) . '"><input type="hidden" name="paged" value="' . (int) $paged . '">' . ( $batch ? '<input type="hidden" name="batch" value="' . esc_attr( $batch ) . '">' : '' );
			echo wp_kses( self::post_form( 'quick_tag', '<input type="hidden" name="id" value="' . (int) $id . '">' . $back . '<div class="permitly-quick">' . $btns . '</div>' ), self::kses_tags() );
			echo '</div>';
		}
		echo '</div>';
		if ( $pages > 1 ) {
			echo '<div class="permitly-pager">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				echo '<a href="' . esc_url( add_query_arg( 'paged', $i ) ) . '"' . ( $i === $paged ? ' aria-current="true"' : '' ) . '>' . (int) $i . '</a>';
			}
			echo '</div>';
		}
		self::foot();
	}

	/** Put every image the people check sorted back into review (administrators). */
	public static function do_unsort_all() {
		self::guard( 'unsort_all', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_permitly_sorted', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => 'ai', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		$n = 0;
		foreach ( $ids as $id ) {
			$n += Permitly_Sort::unsort( (int) $id ) ? 1 : 0;
		}
		permitly_log( 'ai_sort_undone', 'plugin', 0, $n . ' image(s) put back in review' );
		self::back( 'permitly-review', $n . ' image(s) are back in review.', array( 'view' => 'decide' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_quick_tag() {
		self::guard( 'quick_tag' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$tag = isset( $_POST['tag'] ) ? sanitize_key( $_POST['tag'] ) : '';
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( 'Not allowed.' );
		}
		$old = Permitly_Status::get( $id );
		if ( 'unsort' === $tag ) {
			Permitly_Sort::unsort( $id );
		} elseif ( in_array( $tag, array( 'stock', 'graphic' ), true ) ) {
			update_post_meta( $id, '_permitly_source', $tag );
		} elseif ( in_array( $tag, array( 'adults', 'not_identifiable' ), true ) ) {
			update_post_meta( $id, '_permitly_source', 'program' );
			update_post_meta( $id, '_permitly_minor', $tag );
		}
		if ( 'unsort' !== $tag ) {
			delete_post_meta( $id, '_permitly_sorted' ); // A person answered now.
		}
		$new = Permitly_Status::refresh( $id );
		permitly_log( 'image_tagged', 'attachment', $id, 'Quick: ' . $tag . ' | ' . $old . ' -> ' . $new );
		self::back(
			'permitly-review',
			'"' . get_the_title( $id ) . '" is now ' . Permitly_Status::label( $new ) . '.',
			array(
				'status' => isset( $_POST['status'] ) ? sanitize_key( $_POST['status'] ) : '',
				'view'   => isset( $_POST['view'] ) ? sanitize_key( $_POST['view'] ) : '',
				'paged'  => isset( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 1,
				'batch'  => isset( $_POST['batch'] ) ? sanitize_key( $_POST['batch'] ) : '',
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/* ---------- Registry ---------- */

	public static function page_registry() {
		$edit    = absint( self::arg( 'edit' ) ) ? Permitly_DB::get_youth( absint( self::arg( 'edit' ) ) ) : null;
		$search  = self::arg( 's' );
		$program = self::arg( 'program' );
		$paged   = max( 1, absint( self::arg( 'paged' ) ) );
		$check   = '' !== self::arg( 'check' ); // "Needs a check" filter.
		$per     = 100;
		$filter  = array(
			'search'  => $search,
			'program' => $program,
		);
		if ( $check ) {
			$filter['check'] = 1;
		}
		$flagged = Permitly_DB::count_youth( array( 'check' => 1 ) );
		$total   = Permitly_DB::count_youth( $filter );
		$rows    = Permitly_DB::all_youth( $filter + array( 'limit' => $per, 'offset' => ( $paged - 1 ) * $per ) );
		$admin   = current_user_can( self::CAP_ADMIN );
		self::head( 'Registry', 'One record per child: registration ID, initials, program, and a yes or no for each use. No birthdates or addresses.' );

		echo wp_kses( apply_filters( 'permitly_registry_notice', '' ), self::kses_tags() );
		if ( '' !== self::arg( 'remove_flagged' ) && $admin ) { // Shows a confirmation screen only.
			list( $go, $keep, $total ) = self::flagged_split( self::REMOVE_MAX );
			echo '<div class="permitly-card permitly-callout" id="permitly-remove-flagged"><h2>Remove ' . count( $go ) . ' record(s) marked "Check this"?</h2>';
			if ( $go ) {
				echo '<p>These records were marked "Check this: may be automated" and have nothing that shows a real family: no photo tags, no reference photo, no place on an event roster from staff, no confirmation or renewal from the parent\'s email, and never marked "Looks right". Only the records listed here are deleted, with their history, and each is checked again just before. Forms marked after you opened this screen wait for the next pass. It cannot be undone. Each deletion is logged.</p>';
				if ( $total > count( $go ) ) {
					echo '<p class="permitly-warn">' . (int) $total . ' records can go; this screen lists the first ' . count( $go ) . '. Open it again for the rest.</p>';
				}
				echo '<ul class="permitly-held-list">';
				$ids = '';
				foreach ( $go as $y ) {
					echo '<li><span><b>' . esc_html( $y->initials ) . '</b> · ' . esc_html( $y->program ) . ( $y->reg_id ? ' · ' . esc_html( $y->reg_id ) : '' ) . ' · <span class="permitly-muted">' . esc_html( $y->signed_at ? mysql2date( 'M j, g:i a', $y->signed_at ) : '' ) . '</span></span></li>';
					$ids .= '<input type="hidden" name="ids[]" value="' . (int) $y->id . '">';
				}
				echo wp_kses( '</ul>' . self::post_form( 'remove_flagged', $ids . '<label class="permitly-ack"><input type="checkbox" name="sure" value="1" required> I checked them: delete these ' . count( $go ) . '</label><p><button class="button permitly-danger">Delete ' . count( $go ) . ' record(s)</button> <a class="button" href="' . esc_url( self::url( 'permitly-registry', array( 'check' => 1 ) ) ) . '">Cancel</a></p>' ), self::kses_tags() );
			} else {
				echo '<p>No marked record can be removed all at once right now.</p>';
			}
			if ( $keep ) {
				echo '<h3>Kept for a one-by-one check (' . count( $keep ) . ')</h3><p>These are marked too, but something shows a real family, so they are never removed all at once. Open each one: "Looks right" clears the mark, or delete it on its own.</p><ul class="permitly-held-list">';
				foreach ( array_slice( $keep, 0, self::REMOVE_MAX ) as $k ) {
					echo '<li><span><b>' . esc_html( $k[0]->initials ) . '</b> · ' . esc_html( $k[0]->program ) . ' · <span class="permitly-muted">' . esc_html( $k[1] ) . '</span></span> <a class="button button-small" href="' . esc_url( self::url( 'permitly-registry', array( 'edit' => $k[0]->id ) ) ) . '">Open</a></li>';
				}
				echo '</ul>';
			}
			echo '</div>';
			self::foot();
			return;
		}
		if ( '' !== self::arg( 'discard_held' ) && $admin && class_exists( 'Permitly_Pro_Form' ) ) { // Confirmation screen only.
			$upto = Permitly_Pro_Form::held_max_id(); // Only what this screen counts: emails held after it opened stay.
			$n    = Permitly_Pro_Form::held_count( $upto );
			$busy = Permitly_Pro_Form::sending_count( $upto );
			echo '<div class="permitly-card permitly-callout" id="permitly-discard-held"><h2>Discard ' . (int) $n . ' held email(s)?</h2>';
			if ( $busy ) {
				echo '<p class="permitly-muted">' . (int) $busy . ' more being sent right now. If sending one of them fails, it returns to the list and is discarded with these.</p>';
			}
			echo wp_kses( $n ? '<p>These emails to parents will never be sent. The records stay as they are. Emails held after you opened this screen are not discarded. It cannot be undone, and it is logged.</p>' . self::post_form( 'discard_all_held', '<input type="hidden" name="upto" value="' . (int) $upto . '"><label class="permitly-ack"><input type="checkbox" name="sure" value="1" required> Discard all ' . (int) $n . '</label><p><button class="button permitly-danger">Discard ' . (int) $n . ' email(s)</button> <a class="button" href="' . esc_url( self::url( 'permitly-registry' ) ) . '">Cancel</a></p>' ) : '<p>No emails are held.</p>', self::kses_tags() );
			echo '</div>';
			self::foot();
			return;
		}
		if ( $flagged ) {
			echo '<div class="permitly-card permitly-callout" id="permitly-needs-check"><h2>Needs a check (' . (int) $flagged . ')</h2><p>These forms were saved and count like any other, but something about how they were sent looked automated (a hidden field that only bots fill in). No emails went to the parents. Look at each one: "Looks right" clears the mark and emails the parent their copy.</p><p>'
				. ( $check ? '' : '<a class="button permitly-btn" href="' . esc_url( self::url( 'permitly-registry', array( 'check' => 1 ) ) ) . '">Show them</a> ' )
				. ( $admin ? '<a class="button permitly-danger" href="' . esc_url( self::url( 'permitly-registry', array( 'remove_flagged' => 1 ) ) ) . '">Remove all that can go...</a>' : '' ) . '</p></div>';
		}
		if ( class_exists( 'Permitly_Pro_Form' ) ) {
			Permitly_Pro_Form::recover_sending(); // Emails whose sending was cut off more than 10 minutes ago are back on the list.
			$hn = Permitly_Pro_Form::held_count(); // Counted in SQL: a large flood never loads every email.
			if ( $hn ) {
				$hp    = max( 1, absint( self::arg( 'held_page' ) ) );
				$held  = Permitly_Pro_Form::held( 200, ( $hp - 1 ) * 200 );
				$kinds = array(
					'receipt'    => 'Copy of their choices',
					'confirm'    => 'Confirm a change (a new 7-day link is made when it is sent)',
					'photo_link' => 'Photo link',
					'attend'     => 'Attendance',
				);
				echo '<div class="permitly-card permitly-callout" id="permitly-held"><h2>Held emails (' . (int) $hn . ')</h2><p>Emails to parents that were not sent: during an unusual number of forms, or for a change sent on a form that looked automated. Send them once you have checked the records. Each press sends about 15 seconds\' worth; press again for the rest.</p><p>';
				echo wp_kses( self::post_form( 'send_held', '<button class="button permitly-btn">Send held emails (' . (int) $hn . ')</button>', 'permitly-inline-form' ), self::kses_tags() );
				echo $admin ? ' <a class="button permitly-danger" href="' . esc_url( self::url( 'permitly-registry', array( 'discard_held' => 1 ) ) ) . '">Discard all</a>' : '';
				echo '</p><ul class="permitly-held-list">';
				foreach ( $held as $name => $m ) {
					$y = Permitly_DB::get_youth( (int) $m['youth'] );
					echo wp_kses( '<li><span><b>' . esc_html( $kinds[ $m['kind'] ] ?? $m['kind'] ) . '</b> · ' . esc_html( $y ? $y->initials : 'record #' . (int) $m['youth'] . ' (no longer on file: it will not be sent)' ) . ' · ' . esc_html( $m['to'] ) . ' · <span class="permitly-muted">' . esc_html( 'check' === $m['why'] ? 'form looked automated' : 'unusual number of forms' ) . ', ' . esc_html( mysql2date( 'M j, g:i a', $m['at'] ) ) . '</span></span>'
						. self::post_form( 'discard_held', '<input type="hidden" name="name" value="' . esc_attr( $name ) . '"><button class="button button-small">Discard</button>', 'permitly-inline-form' ) . '</li>', self::kses_tags() );
				}
				echo '</ul>';
				$hpages = (int) ceil( $hn / 200 );
				if ( $hpages > 1 ) {
					echo '<p class="permitly-muted">Page ' . (int) $hp . ' of ' . (int) $hpages . '. ';
					if ( $hp > 1 ) {
						echo '<a class="button" href="' . esc_url( self::url( 'permitly-registry', array( 'held_page' => $hp - 1 ) ) . '#permitly-held' ) . '">Previous</a> ';
					}
					if ( $hp < $hpages ) {
						echo '<a class="button" href="' . esc_url( self::url( 'permitly-registry', array( 'held_page' => $hp + 1 ) ) . '#permitly-held' ) . '">Next</a>';
					}
					echo '</p>';
				}
				echo '</div>';
			}
		}
		$locked = (bool) apply_filters( 'permitly_youth_locked', false, $edit );
		$adds   = (bool) apply_filters( 'permitly_registry_adds', true );

		// Form submissions waiting for staff to link them to a child already on file.
		$waiting = Permitly_DB::needs_match();
		if ( $waiting ) {
			echo '<div class="permitly-card permitly-callout"><h2>Needs matching (' . count( $waiting ) . ')</h2><p>These parent forms use a registration ID that is already on file, but the record has no parent email (or a different one), so they were not applied automatically. Link each one to the right child, or keep it separate.</p>';
			foreach ( $waiting as $w ) {
				$m = Permitly_DB::get_youth( $w->match_id );
				echo '<div class="permitly-match"><div><b>' . esc_html( $w->initials ) . '</b> · ' . esc_html( $w->reg_id ) . ' · ' . esc_html( $w->program ) . '<br><span class="permitly-muted">Form ' . esc_html( $w->signed_at ? mysql2date( 'M j, g:i a', $w->signed_at ) : '' ) . ': ' . esc_html( 'active' === $w->status ? 'yes to ' . implode( ', ', $w->uses_list ) : 'no to everything' ) . ' · ' . esc_html( $w->guardian_email ) . '</span></div>';
				if ( $m ) {
					echo '<div><span class="permitly-muted">On file:</span> <b>' . esc_html( $m->initials ) . '</b> · ' . esc_html( $m->program ) . ' · ' . esc_html( $m->source ) . ' · ' . (int) count( Permitly_DB::attachments_for_youth( $m->id ) ) . ' image(s)</div>';
					echo '<div class="permitly-match-act">' . self::post_form( 'merge_youth', '<input type="hidden" name="from" value="' . (int) $w->id . '"><input type="hidden" name="into" value="' . (int) $m->id . '"><button class="button permitly-btn">Same child: link</button>', 'permitly-inline-form' );
				} else {
					echo '<div class="permitly-match-act">';
				}
				echo wp_kses( ' ' . self::post_form( 'keep_separate', '<input type="hidden" name="id" value="' . (int) $w->id . '"><button class="button">Different child: keep separate</button>', 'permitly-inline-form' ) . '</div></div>', self::kses_tags() );
			}
			echo '</div>';
		}

		// Add or edit.
		$y    = $edit;
		$uses = $y ? $y->uses_list : array();
		$f    = '<input type="hidden" name="id" value="' . ( $y ? (int) $y->id : 0 ) . '"><div class="permitly-form-grid">';
		$f   .= '<label>Initials *<input name="initials" required maxlength="12" value="' . esc_attr( $y->initials ?? '' ) . '"></label>';
		$f   .= '<label>Registration ID<input name="reg_id" maxlength="64" value="' . esc_attr( $y->reg_id ?? '' ) . '"></label>';
		$f   .= '<label>Program<select name="program">';
		$progs = Permitly_DB::programs();
		if ( ! $progs ) {
			$f .= '<option value="">No programs yet</option>';
		}
		foreach ( $progs as $p ) {
			$f .= '<option' . selected( $y->program ?? '', $p, false ) . '>' . esc_html( $p ) . '</option>';
		}
		$f .= '</select>' . ( $progs ? '' : '<span class="permitly-help"><a href="' . esc_url( self::url( 'permitly-settings' ) . '#permitly-lists' ) . '">Add your programs</a></span>' ) . '</label><label>Location<select name="location"><option value="">None</option>';
		foreach ( Permitly_Settings::list_setting( 'locations' ) as $l ) {
			$f .= '<option' . selected( $y->location ?? '', $l, false ) . '>' . esc_html( $l ) . '</option>';
		}
		$f .= '</select></label>';
		$f .= '<label>Program year<input name="program_year" maxlength="20" value="' . esc_attr( $y->program_year ?? gmdate( 'Y' ) ) . '"></label>';
		$f .= '<label>Left the program on<input type="date" name="left_on" value="' . esc_attr( $y->left_on ?? '' ) . '"><span class="permitly-help">Parents can revoke up to one year after this date.</span></label>';
		$f .= '<label>Status<select name="status">';
		foreach ( array(
			'active'   => 'Active consent',
			'declined' => 'Declined',
			'revoked'  => 'Revoked',
		) as $k => $l ) {
			$f .= '<option value="' . $k . '"' . selected( $y->status ?? 'active', $k, false ) . '>' . $l . '</option>';
		}
		$f .= '</select></label></div>';
		if ( $y && 'revoked' === $y->status ) {
			$f .= $admin
				? '<label>Reason for undoing the revocation<input name="unrevoke_reason" maxlength="200" placeholder="For example: entered on the wrong child"><span class="permitly-help">Only needed if you change the status away from Revoked. It is kept in the activity log.</span></label>'
				: '<p class="permitly-help">Only an administrator can undo a revocation.</p>';
		}
		$f .= '<fieldset class="permitly-uses-set"><legend>Consented uses</legend>';
		foreach ( Permitly_DB::USES as $u ) {
			$f .= '<label class="permitly-inline"><input type="checkbox" name="uses[]" value="' . $u . '"' . checked( in_array( $u, $uses, true ), true, false ) . '> ' . ucfirst( $u ) . '</label>';
		}
		$f .= '</fieldset><p><button class="button permitly-btn">' . ( $y ? 'Save changes' : 'Add child' ) . '</button>' . ( $y ? ' <a class="button" href="' . esc_url( self::url( 'permitly-registry' ) ) . '">Cancel</a>' : '' ) . '</p>';
		if ( $locked ) {
			echo '<div class="permitly-card"><h2>' . esc_html( $y->initials ) . '</h2><p>' . esc_html( $y->program . ' · ' . ( 'active' === $y->status ? 'consents to ' . implode( ', ', $y->uses_list ) : $y->status ) ) . '</p><p class="permitly-help">This child comes from the main site\'s registry, so changes are made there.</p>';
		} elseif ( ! $y && ! $adds ) {
			echo '<div class="permitly-card"><p class="permitly-help">Children are added on the main site and copied here.</p>';
		} else {
			echo wp_kses( '<div class="permitly-card"><h2>' . ( $y ? 'Edit ' . esc_html( $y->initials ) : 'Add a child' ) . '</h2>' . self::post_form( 'save_youth', $f ), self::kses_tags() );
		}

		if ( $y ) {
			if ( has_action( 'permitly_youth_tools' ) ) {
				echo '<p class="permitly-youth-tools">';
				do_action( 'permitly_youth_tools', $y );
				echo '</p>';
			}
			// What the parent agreed to, every version, oldest first.
			$hist = Permitly_DB::history( $y->id );
			if ( $hist ) {
				echo '<details class="permitly-history"><summary>Consent history (' . count( $hist ) . ')</summary><ol>';
				foreach ( $hist as $h ) {
					$d = (array) $h->data;
					$u = get_userdata( $h->user_id );
					echo '<li><b>' . esc_html( mysql2date( 'M j, Y g:i a', $h->created_at ) ) . '</b> · ' . esc_html( $h->event ) . ' by ' . esc_html( $u ? $u->display_name : ( 'form' === ( $d['source'] ?? '' ) ? 'parent form' : 'system' ) ) . '<br>'
						. esc_html( ( $d['status'] ?? '' ) . ' · uses: ' . ( ! empty( $d['uses'] ) ? implode( ', ', (array) $d['uses'] ) : 'none' ) . ' · form ' . ( $d['form_version'] ?? '' ) . ( ! empty( $d['guardian_email'] ) ? ' · ' . $d['guardian_email'] : '' ) . ( ! empty( $d['note'] ) ? ' · ' . $d['note'] : '' ) . ( ! empty( $d['notice_hash'] ) ? ' · notice ' . substr( $d['notice_hash'], 0, 10 ) : '' ) ) . '</li>';
				}
				echo '</ol></details>';
			}
			if ( $admin && ! $locked ) {
				echo '<details class="permitly-danger-zone"><summary>Delete this record</summary><p>For a family\'s deletion request or a duplicate. The record, its history and its photo links are removed for good, and its photos go back to Needs review. If it is a duplicate of another child, use Merge instead so the photos follow.</p>';
				echo wp_kses( self::post_form( 'delete_youth', '<input type="hidden" name="id" value="' . (int) $y->id . '"><label>Reason<input name="why" maxlength="120" required placeholder="For example: family asked us to delete it"></label><label class="permitly-choice"><input type="checkbox" name="sure" value="1" required> <b>Delete ' . esc_html( $y->initials ) . ' for good</b></label><button class="button permitly-danger">Delete record</button>' ), self::kses_tags() );
				$others = Permitly_DB::all_by_reg_id( $y->reg_id );
				$others = array_filter(
					$others,
					function ( $o ) use ( $y ) {
						return (int) $o->id !== (int) $y->id;
					}
				);
				if ( $others ) {
					$opts = '';
					foreach ( $others as $o ) {
						$opts .= '<option value="' . (int) $o->id . '">#' . (int) $o->id . ' ' . esc_html( $o->initials . ' · ' . $o->program . ' · ' . $o->source ) . '</option>';
					}
					echo wp_kses( '<p><b>Merge</b> this record into another record with the same registration ID. Photos move with it.</p>' . self::post_form( 'merge_youth', '<input type="hidden" name="from" value="' . (int) $y->id . '"><select name="into">' . $opts . '</select> <button class="button">Merge into</button>' ), self::kses_tags() );
				}
				echo '</details>';
			}
		}
		echo '</div>';

		// Filter.
		echo '<form class="permitly-filterbar" method="get"><input type="hidden" name="page" value="permitly-registry">' . self::view_field() . '<input type="search" name="s" placeholder="Search initials, ID, program" value="' . esc_attr( $search ) . '"><select name="program"><option value="">All programs</option>';
		foreach ( Permitly_DB::programs() as $p ) {
			echo '<option' . selected( $program, $p, false ) . '>' . esc_html( $p ) . '</option>';
		}
		echo '</select><label class="permitly-check-filter"><input type="checkbox" name="check" value="1"' . checked( $check, true, false ) . '> Needs a check (' . (int) $flagged . ')</label><button class="button">Filter</button></form>';

		echo '<div class="permitly-table-wrap"><table class="widefat permitly-table"><thead><tr><th>Child</th><th>Program</th><th>Uses</th><th>Status</th><th>Images</th><th>Signed</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="7">No children yet.</td></tr>';
		}
		$waiting = null; // Confirmation links waiting, read once if a marked record is listed.
		foreach ( $rows as $r ) {
			$n       = count( Permitly_DB::attachments_for_youth( $r->id ) );
			$expired = Permitly_Status::expired( $r );
			$chip    = $expired ? Permitly_Status::chip( 'blocked', 'Expired' ) : ( 'active' === $r->status ? Permitly_Status::chip( 'cleared', 'Active' ) : ( 'revoked' === $r->status ? Permitly_Status::chip( 'revoked' ) : Permitly_Status::chip( 'blocked', 'Declined' ) ) );
			$rev     = ( 'active' !== $r->status || apply_filters( 'permitly_youth_locked', false, $r ) ) ? '' : self::post_form( 'revoke', '<input type="hidden" name="id" value="' . (int) $r->id . '"><button class="button button-small permitly-danger" onclick="return confirm(\'Record a revocation for ' . esc_js( $r->initials ) . '? Their images stop being used.\')">Revoke</button>', 'permitly-inline-form' );
			echo '<tr><td data-l="Child"><b>' . esc_html( $r->initials ) . '</b>' . ( $r->reg_id ? '<br><span class="permitly-muted">' . esc_html( $r->reg_id ) . '</span>' : '' ) . '</td>';
			echo '<td data-l="Program">' . esc_html( $r->program ) . ( $r->location ? '<br><span class="permitly-muted">' . esc_html( $r->location ) . '</span>' : '' ) . '</td>';
			echo '<td data-l="Uses">' . esc_html( $r->uses_list ? implode( ', ', $r->uses_list ) : 'None' ) . '</td>';
			if ( '' !== (string) $r->check_reason ) {
				$held_back = array();
				if ( 'active' !== $r->status && 'revoked' !== $r->status ) {
					$held_back[] = '<b>Said no to every use</b>';
				}
				if ( (int) $r->match_id > 0 ) {
					$held_back[] = '<b>Needs matching</b> with record #' . (int) $r->match_id;
				}
				$waiting = null === $waiting ? self::waiting_links() : $waiting; // One query for the whole list.
				$link_note = isset( $waiting[ (int) $r->id ] ) ? '<br><span class="permitly-held-back">Confirmation link waiting</span>' : '';
				$chip .= '<br>' . Permitly_Status::chip( 'review', 'Check this: may be automated' ) . '<br><span class="permitly-muted">' . esc_html( ucfirst( $r->check_reason ) ) . '</span>'
					. ( $held_back ? '<br><span class="permitly-held-back">' . implode( '; ', $held_back ) . '. No staff alert was sent for it.</span>' : '' )
					. $link_note
					. ( 'active' === $r->status && Permitly_Settings::get( 'renew_reminders' ) && 'none' !== Permitly_Settings::get( 'consent_term' ) && class_exists( 'Permitly_Pro_Renew' ) ? '<br><span class="permitly-held-back">Renewal reminder paused until Looks right</span>' : '' )
					. self::post_form( 'looks_right', '<input type="hidden" name="id" value="' . (int) $r->id . '"><button class="button button-small permitly-btn">Looks right</button>', 'permitly-inline-form' );
			}
			echo wp_kses( '<td data-l="Status">' . $chip . '</td><td data-l="Images">' . (int) $n . '</td>', self::kses_tags() );
			$until = Permitly_DB::revoke_until( $r );
			$win   = $until ? ( strtotime( $until ) >= current_time( 'timestamp' ) ? 'Can revoke until ' . mysql2date( 'M j, Y', $until ) : 'Revocation window ended ' . mysql2date( 'M j, Y', $until ) ) : ''; // phpcs:ignore
			$exp_at  = 'active' === $r->status ? Permitly_Status::expires_at( $r ) : 0;
			$exp_txt = '';
			if ( $exp_at ) {
				$days    = (int) ceil( ( $exp_at - current_time( 'timestamp' ) ) / DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
				$exp_txt = $days <= 0 ? 'Expired ' . gmdate( 'M j, Y', $exp_at ) : ( $days <= (int) Permitly_Settings::get( 'renew_days' ) ? '<b>Expires ' . esc_html( gmdate( 'M j, Y', $exp_at ) ) . '</b>' : 'Expires ' . gmdate( 'M j, Y', $exp_at ) );
				$exp_txt = '<br><span class="permitly-muted">' . ( 0 === strpos( $exp_txt, '<b' ) ? $exp_txt : esc_html( $exp_txt ) ) . '</span>';
			}
			echo wp_kses( '<td data-l="Signed">' . esc_html( $r->signed_at ? mysql2date( 'M j, Y', $r->signed_at ) : '' ) . '<br><span class="permitly-muted">' . esc_html( $r->source ) . '</span>' . $exp_txt . ( $win ? '<br><span class="permitly-muted">' . esc_html( $win ) . '</span>' : '' ) . apply_filters( 'permitly_registry_signed_extra', '', $r ) . '</td>', self::kses_tags() );
			echo wp_kses( '<td class="permitly-actions"><a class="button button-small" href="' . esc_url( self::url( 'permitly-registry', array( 'edit' => $r->id ) ) ) . '">Edit</a> ' . $rev . '</td></tr>', self::kses_tags() );
		}
		echo '</tbody></table></div>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<div class="permitly-pager"><span class="permitly-muted">' . (int) $total . ' records · page ' . (int) $paged . ' of ' . (int) $pages . '</span> ';
			if ( $paged > 1 ) {
				echo '<a class="button" href="' . esc_url( self::url( 'permitly-registry', $filter + array( 'paged' => $paged - 1 ) ) ) . '">Previous</a> ';
			}
			if ( $paged < $pages ) {
				echo '<a class="button" href="' . esc_url( self::url( 'permitly-registry', $filter + array( 'paged' => $paged + 1 ) ) ) . '">Next</a>';
			}
			echo '</div>';
		}

		if ( has_action( 'permitly_registry_tools' ) ) {
			do_action( 'permitly_registry_tools' );
		} else {
			self::pro_card( 'Roster import, export and the parent consent form', 'Permitly Pro adds a standalone parent consent form that fills this registry automatically, roster import from a spreadsheet, and registry and audit exports.' );
		}
		self::foot();
	}

	public static function do_save_youth() {
		self::guard( 'save_youth' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$post = wp_unslash( $_POST );
		if ( empty( $post['initials'] ) ) {
			self::back( 'permitly-registry', 'Initials are required.' );
		}
		// Only the fields this form edits. Parent name, email, form version and source are left as they are.
		$data         = array_intersect_key( $post, array_flip( array( 'initials', 'reg_id', 'program', 'location', 'program_year', 'status', 'left_on', 'unrevoke_reason' ) ) );
		$data['uses'] = (array) ( $post['uses'] ?? array() );
		$before       = $id ? Permitly_DB::get_youth( $id ) : null;
		if ( apply_filters( 'permitly_youth_locked', false, $before ) || ( ! $id && ! apply_filters( 'permitly_registry_adds', true ) ) ) {
			self::back( 'permitly-registry', 'This registry is managed on the main site. Make the change there.' );
		}
		$was          = $id;
		$id           = Permitly_DB::save_youth( $data, $id );
		if ( ! $id ) {
			Permitly_DB::log_save_failed( $was, $was ? 'A staff edit to this record' : 'A new record added by staff' );
			self::back( 'permitly-registry', 'Could not save ' . sanitize_text_field( $post['initials'] ) . '. Nothing was changed. Please try again.', $was ? array( 'edit' => $was ) : array() );
		}
		$after        = Permitly_DB::get_youth( $id );
		$msg          = 'Saved ' . sanitize_text_field( $post['initials'] ) . '.';
		if ( $before && $after && 'revoked' === $before->status && 'revoked' === $after->status && 'revoked' !== ( $data['status'] ?? 'revoked' ) ) {
			$msg .= ' It is still Revoked: undoing a revocation needs an administrator and a reason.';
		} elseif ( $before && $after && 'revoked' === $after->status && 'revoked' !== $before->status && 'revoked' !== ( $data['status'] ?? '' ) ) {
			$msg .= ' Taking back consent that was given counts as a revocation, so the record is now Revoked and the checklist is open.';
		}
		self::back( 'permitly-registry', $msg );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Stop here if the record is managed on another site (shared registry). */
	private static function not_locked( $id ) {
		if ( apply_filters( 'permitly_youth_locked', false, Permitly_DB::get_youth( $id ) ) ) {
			self::back( 'permitly-registry', 'This child is managed on the main site. Make the change there.' );
		}
	}

	public static function do_delete_youth() {
		self::guard( 'delete_youth', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		self::not_locked( $id );
		if ( empty( $_POST['sure'] ) ) {
			self::back( 'permitly-registry', 'Nothing deleted. Tick the box to confirm.', array( 'edit' => $id ) );
		}
		$why = isset( $_POST['why'] ) ? sanitize_text_field( wp_unslash( $_POST['why'] ) ) : '';
		Permitly_DB::delete_youth( $id, $why );
		self::back( 'permitly-registry', 'Record deleted.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_merge_youth() {
		self::guard( 'merge_youth' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$from = isset( $_POST['from'] ) ? absint( $_POST['from'] ) : 0;
		$into = isset( $_POST['into'] ) ? absint( $_POST['into'] ) : 0;
		self::not_locked( $from );
		self::not_locked( $into );
		if ( Permitly_DB::merge_youth( $from, $into ) ) {
			self::back( 'permitly-registry', 'Linked. The photos and the newest choices are now on one record.', array( 'edit' => $into ) );
		}
		self::back( 'permitly-registry', 'The records could not be merged. Nothing was changed. Please try again.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Staff checked a record marked "Check this": the mark goes, and the parent gets the copy of their choices now. */
	public static function do_looks_right() {
		self::guard( 'looks_right' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$y  = Permitly_DB::get_youth( $id );
		if ( ! $y || '' === (string) $y->check_reason ) {
			self::back( 'permitly-registry', 'That record is not marked for a check.' );
		}
		if ( ! Permitly_DB::save_youth( array( 'check_reason' => '', 'history_note' => 'Checked by staff: looks right' ), $id ) ) {
			Permitly_DB::log_save_failed( $id, '"Looks right"' );
			self::back( 'permitly-registry', 'Could not save "Looks right" for ' . $y->initials . '. Nothing was changed and no email was sent. Please try again.', array( 'check' => 1 ) );
		}
		$lang = 'en';
		foreach ( Permitly_DB::history( $id ) as $h ) {
			if ( 'notice' === $h->event && ! empty( $h->data['lang'] ) ) {
				$lang = (string) $h->data['lang'];
			}
		}
		$sent = '';
		if ( class_exists( 'Permitly_Pro_Form' ) ) {
			Permitly_Pro_Form::receipt( $id, $lang, false );
			$sent = ' The parent was emailed their copy.';
			if ( class_exists( 'Permitly_Pro_Refphoto' ) && Permitly_Pro_Refphoto::has( $id ) ) {
				Permitly_Pro_Refphoto::mail_link( $id, $lang );
			}
		}
		permitly_log( 'youth_checked', 'youth', $id, 'Marked "Looks right" by staff (the form had looked automated: ' . $y->check_reason . ').' . $sent );
		self::back( 'permitly-registry', $y->initials . ' looks right: the mark is cleared.' . $sent, array( 'check' => 1 ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	const REMOVE_MAX = 500; // Records one "Remove all" screen lists and posts (ids[] stays well under max_input_vars).

	/**
	 * Why a marked record must not be removed in bulk: anything that shows a real family. Photo tags, a reference
	 * photo, a confirmation or renewal from the parent's email, "Looks right" at any time, a place staff gave it on
	 * an event roster, a confirmation link waiting for the parent, a record managed on the main site, or (on a main
	 * site) any connected site, which may have tagged it in photos this site cannot see. Read fresh from the
	 * database each time. Returns the reasons, or an empty array when it may go.
	 */
	public static function keep_reasons( $y ) {
		return self::keep_reasons_for( array( $y ) )[ (int) $y->id ] ?? array();
	}

	/** How many connected sites share this registry when this site is a main site, else 0. */
	public static function connected_sites() {
		if ( ! class_exists( 'Permitly_Pro_Hub' ) || 'main' !== Permitly_Pro_Hub::role() ) {
			return 0;
		}
		return count( (array) Permitly_Pro_Hub::opt()['sites'] );
	}

	/** Record ids with a confirmation link from their parent's email that is not used or expired: id => true. */
	public static function waiting_links() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Permitly_Links::PREFIX . 'confirm_' ) . '%' ) ) as $v ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$v = maybe_unserialize( $v );
			if ( is_array( $v ) && (int) ( $v['exp'] ?? 0 ) >= time() && ! empty( $v['data']['id'] ) ) {
				$out[ (int) $v['data']['id'] ] = true;
			}
		}
		return $out;
	}

	/**
	 * keep_reasons() for many records at once: one query each for tags, reference photos, staff roster rows,
	 * confirmation links and history notes across all of them, so the "Remove all" screen and pass stay fast at
	 * volume. Returns record id => reasons.
	 */
	public static function keep_reasons_for( $ys ) {
		global $wpdb;
		$why = array();
		$ids = array();
		foreach ( $ys as $y ) {
			$ids[]                 = (int) $y->id;
			$why[ (int) $y->id ] = array();
		}
		if ( ! $ids ) {
			return $why;
		}
		$add = function ( $id, $r ) use ( &$why ) {
			if ( isset( $why[ (int) $id ] ) && ! in_array( $r, $why[ (int) $id ], true ) ) {
				$why[ (int) $id ][] = $r;
			}
		};
		$shared = self::connected_sites();
		$refs   = class_exists( 'Permitly_Refstore' ) && Permitly_Refstore::table_ok();
		$links  = self::waiting_links();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT youth_id FROM ' . Permitly_DB::t( 'links' ) . " WHERE youth_id IN ($in)" ) as $id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- integers only.
				$add( $id, 'tagged in photos' );
			}
			if ( $refs ) {
				foreach ( (array) $wpdb->get_col( 'SELECT youth_id FROM ' . Permitly_Refstore::t( 'refphoto' ) . " WHERE youth_id IN ($in)" ) as $id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
					$add( $id, 'has a reference photo' );
				}
			}
			foreach ( (array) $wpdb->get_results( 'SELECT youth_id, snapshot FROM ' . Permitly_DB::t( 'history' ) . " WHERE youth_id IN ($in) AND ( snapshot LIKE '%onfirmed by the parent%' OR snapshot LIKE '%enewed by the parent%' OR snapshot LIKE '%renewed from the parent%' OR snapshot LIKE '%ooks right%' )" ) as $h ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
				$d    = json_decode( (string) $h->snapshot, true );
				$note = (string) ( is_array( $d ) ? ( $d['note'] ?? '' ) : '' );
				if ( false !== stripos( $note, 'Confirmed by the parent' ) || false !== stripos( $note, 'Renewed by the parent' ) || false !== stripos( $note, 'renewed from the parent' ) ) {
					$add( $h->youth_id, 'the parent confirmed or renewed from their email' );
				}
				if ( false !== stripos( $note, 'looks right' ) ) {
					$add( $h->youth_id, 'marked "Looks right" before' );
				}
			}
			if ( $refs ) {
				foreach ( (array) $wpdb->get_col( 'SELECT DISTINCT youth_id FROM ' . Permitly_Refstore::t( 'event_youth' ) . " WHERE source = 'staff' AND youth_id IN ($in)" ) as $id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
					$add( $id, 'added to an event roster by staff' );
				}
			}
		}
		foreach ( $ys as $y ) {
			if ( isset( $links[ (int) $y->id ] ) ) {
				$add( $y->id, 'the parent has a confirmation link waiting' );
			}
			if ( apply_filters( 'permitly_youth_locked', false, $y ) ) {
				$add( $y->id, 'managed on the main site' );
			}
			if ( $shared ) {
				$add( $y->id, 'shared with ' . $shared . ' connected site(s); check tags there' );
			}
		}
		return $why;
	}

	/**
	 * Records marked "Check this", split into those "Remove all" may delete (oldest first, at most $limit) and those
	 * kept for a one-by-one check. Returns array( removable records by id, array( record, why ), how many could go
	 * in all ).
	 */
	public static function flagged_split( $limit = 0 ) {
		$go    = array();
		$keep  = array();
		$total = 0;
		$all   = Permitly_DB::all_youth( array( 'check' => 1 ) );
		usort(
			$all,
			function ( $a, $b ) {
				return (int) $a->id - (int) $b->id;
			}
		);
		$reasons = self::keep_reasons_for( $all );
		foreach ( $all as $y ) {
			$why = $reasons[ (int) $y->id ];
			if ( $why ) {
				$keep[] = array( $y, implode( '; ', $why ) );
				continue;
			}
			$total++;
			if ( ! $limit || count( $go ) < $limit ) {
				$go[ (int) $y->id ] = $y;
			}
		}
		return array( $go, $keep, $total );
	}

	/**
	 * "Remove all": deletes the records listed on the confirmation screen that may still go now, checking each one
	 * again (still marked, nothing that shows a real family) right before deleting it. Listed records that became
	 * "kept" or were cleared since are skipped and reported. Records marked after the screen opened were not listed,
	 * so they wait for the next pass.
	 */
	public static function do_remove_flagged() {
		self::guard( 'remove_flagged', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		if ( empty( $_POST['sure'] ) ) {
			self::back( 'permitly-registry', 'Nothing deleted. Tick the box to confirm.', array( 'remove_flagged' => 1 ) );
		}
		$posted = array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ) ) ) ), 0, self::REMOVE_MAX );
		global $wpdb;
		$n     = 0;
		$kept  = 0;
		$clear = 0;
		$fresh = array();
		foreach ( $posted as $id ) {
			$y = Permitly_DB::get_youth( $id );
			if ( ! $y || '' === (string) $y->check_reason ) {
				$clear++; // Cleared ("Looks right", a parent's link) or already gone since the screen opened.
				continue;
			}
			$fresh[] = $y;
		}
		$reasons = self::keep_reasons_for( $fresh ); // Everything checked again now, in a few queries.
		foreach ( $fresh as $y ) {
			$id = (int) $y->id;
			// Tags are the one thing staff add every minute: checked once more for this record right before.
			if ( $reasons[ $id ] || $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE youth_id = %d', Permitly_DB::t( 'links' ), $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$kept++; // Tagged, given a photo, confirmed or put on a roster since the screen opened.
				continue;
			}
			// Deleted only while still marked: a record cleared after this check is never deleted.
			if ( Permitly_DB::delete_youth( $id, 'removed by staff: the form looked automated (' . $y->check_reason . ')', true ) ) {
				$n++;
			} else {
				$clear++;
			}
		}
		$skipped = $kept + $clear;
		permitly_log( 'flagged_removed', 'plugin', 0, $n . ' record(s) marked "Check this: may be automated" were deleted by staff (only those listed on the confirmation screen and still removable).' . ( $skipped ? ' ' . $skipped . ' listed record(s) were skipped: ' . $kept . ' now show a real family, ' . $clear . ' were cleared or are gone.' : '' ) );
		$left = (int) self::flagged_split()[2];
		self::back( 'permitly-registry', 'Deleted ' . $n . ' record(s) marked "Check this".' . ( $skipped ? ' Skipped ' . $skipped . ' that changed since you opened the list (' . $kept . ' now kept for a one-by-one check, ' . $clear . ' cleared).' : '' ) . ( $left ? ' ' . $left . ' more can go: open "Remove all that can go" again.' : '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_send_held() {
		self::guard( 'send_held' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$r   = class_exists( 'Permitly_Pro_Form' ) ? Permitly_Pro_Form::send_held() : array( 'sent' => 0, 'failed' => 0, 'dropped' => 0, 'left' => 0 );
		$msg = 'Sent ' . $r['sent'] . ' held email(s).';
		if ( $r['failed'] ) {
			$msg .= ' ' . $r['failed'] . ' could not be sent and are still held.';
		}
		if ( $r['dropped'] ) {
			$msg .= ' ' . $r['dropped'] . ' were for records no longer on file and were dropped.';
		}
		if ( $r['left'] ) {
			$msg .= ' ' . $r['left'] . ' still held: press "Send held emails" again to continue.';
		}
		self::back( 'permitly-registry', $msg );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** "Discard all" held emails: administrators, after a confirmation screen; only those the screen showed. */
	public static function do_discard_all_held() {
		self::guard( 'discard_all_held', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$upto = absint( $_POST['upto'] ?? 0 );
		if ( empty( $_POST['sure'] ) || ! $upto || ! class_exists( 'Permitly_Pro_Form' ) ) {
			self::back( 'permitly-registry', 'Nothing discarded: tick the box to confirm.', array( 'discard_held' => 1 ) );
		}
		$d = Permitly_Pro_Form::discard_all_held( $upto );
		self::back( 'permitly-registry', 'Discarded ' . $d . ' held email(s).' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_discard_held() {
		self::guard( 'discard_held' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$name = isset( $_POST['name'] ) && is_string( $_POST['name'] ) ? preg_replace( '/[^A-Za-z0-9_]/', '', sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the regex keeps letters, digits and _ only (option names are mixed case).
		$ok   = class_exists( 'Permitly_Pro_Form' ) && Permitly_Pro_Form::discard_held( $name );
		self::back( 'permitly-registry', $ok ? 'Discarded that held email.' : 'That email was already sent or discarded.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_keep_separate() {
		self::guard( 'keep_separate' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! Permitly_DB::save_youth( array( 'match_id' => 0, 'history_note' => 'Staff confirmed this is a different child' ), $id ) ) {
			Permitly_DB::log_save_failed( $id, '"Different child"' );
			self::back( 'permitly-registry', 'Could not save "Different child". Nothing was changed. Please try again.' );
		}
		self::back( 'permitly-registry', 'Kept as a separate child.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_remove_demo() {
		self::guard( 'remove_demo', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$n = Permitly_Demo::remove();
		permitly_log( 'demo_removed', 'plugin', 0, $n . ' demo page(s) and image(s) removed.' );
		self::back( 'permitly-settings', 'Demo removed.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_release_hold() {
		self::guard( 'release_hold', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$n = Permitly_Cron::release_hold();
		self::back( 'permitly', $n . ' held image(s) are now handled normally.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** Parents revoke by email. Find the child, record what they asked for and the day the email arrived. */
	private static function email_revocation_card() {
		$q    = self::arg( 'find' );
		$pick = absint( self::arg( 'child' ) ) ? Permitly_DB::get_youth( absint( self::arg( 'child' ) ) ) : null;
		echo '<div class="permitly-card" id="permitly-email-rev"><h2>Log a revocation from an email</h2><p>Revocations come in by email to <b>' . esc_html( Permitly_Settings::get( 'revocation_email' ) ) . '</b>. Find the child, then record what the parent asked for and the day the email arrived.</p>';
		echo '<form method="get" class="permitly-filterbar"><input type="hidden" name="page" value="permitly-revocations">' . self::view_field() . '<input type="search" name="find" placeholder="Initials, registration ID or parent email" value="' . esc_attr( $q ) . '" aria-label="Find a child"><button class="button">Find</button></form>';
		if ( $q && ! $pick ) {
			$found = Permitly_DB::all_youth( array( 'search' => $q, 'limit' => 20 ) );
			if ( ! $found ) {
				echo '<p class="permitly-muted">No match. Try the parent\'s email or the registration ID, or add the child in the Registry first.</p>';
			}
			echo '<ul class="permitly-pick-list">';
			foreach ( $found as $y ) {
				echo '<li><a class="button" href="' . esc_url( self::url( 'permitly-revocations', array( 'find' => $q, 'child' => $y->id ) ) . '#permitly-email-rev' ) . '"><b>' . esc_html( $y->initials ) . '</b> · ' . esc_html( $y->reg_id ) . ' · ' . esc_html( $y->program ) . ' · ' . esc_html( 'active' === $y->status ? 'consents to ' . implode( ', ', $y->uses_list ) : $y->status ) . '</a></li>';
			}
			echo '</ul>';
		}
		if ( $pick ) {
			$until = Permitly_DB::revoke_until( $pick );
			$f     = '<input type="hidden" name="id" value="' . (int) $pick->id . '"><p><b>' . esc_html( $pick->initials ) . '</b> · ' . esc_html( $pick->program ) . ' · ' . esc_html( 'active' === $pick->status ? 'consents to ' . implode( ', ', $pick->uses_list ) : $pick->status ) . '</p>';
			if ( $until && strtotime( $until ) < current_time( 'timestamp' ) ) { // phpcs:ignore
				$f .= '<p class="permitly-warn">This child left more than a year ago (window ended ' . esc_html( mysql2date( 'M j, Y', $until ) ) . '). Recording it is still the safe choice.</p>';
			}
			$f .= '<div class="permitly-form-grid"><label>Email received on<input type="date" name="received" required value="' . esc_attr( current_time( 'Y-m-d' ) ) . '" max="' . esc_attr( current_time( 'Y-m-d' ) ) . '"></label><label>From (parent email)<input type="email" name="from" value="' . esc_attr( $pick->guardian_email ) . '"></label></div>';
			$f .= '<fieldset><legend>What did they ask for?</legend><label class="permitly-choice"><input type="radio" name="scope" value="all" checked> <b>Stop all use</b><span>A full revocation. Their photos are hidden and the checklist opens.</span></label>';
			if ( 'active' === $pick->status && count( $pick->uses_list ) > 1 ) {
				$f .= '<label class="permitly-choice"><input type="radio" name="scope" value="some"> <b>Stop only some uses</b><span>Choose them below. The rest of their consent stays.</span></label><div class="permitly-uses-set">';
				foreach ( $pick->uses_list as $u ) {
					$f .= '<label class="permitly-inline"><input type="checkbox" name="stop[]" value="' . esc_attr( $u ) . '"> ' . esc_html( ucfirst( $u ) ) . '</label>';
				}
				$f .= '</div>';
			}
			$f .= '</fieldset><label>Note (optional)<input name="note" maxlength="200" placeholder="For example: email subject or what they wrote"></label><p><button class="button permitly-btn">Record it</button></p>';
			echo wp_kses( self::post_form( 'email_revocation', $f ), self::kses_tags() );
		}
		echo '</div>';
	}

	public static function do_email_revocation() {
		self::guard( 'email_revocation' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id   = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		self::not_locked( $id );
		$y    = Permitly_DB::get_youth( $id );
		$when = isset( $_POST['received'] ) ? sanitize_text_field( wp_unslash( $_POST['received'] ) ) : '';
		$from = isset( $_POST['from'] ) ? sanitize_email( wp_unslash( $_POST['from'] ) ) : '';
		$note = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
		$stop = isset( $_POST['stop'] ) ? Permitly_DB::clean_uses( array_map( 'sanitize_key', (array) wp_unslash( $_POST['stop'] ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- clean_uses() keeps known use keys only.
		$some = isset( $_POST['scope'] ) && 'some' === $_POST['scope'] && $stop;
		if ( ! $y || ! $when || strtotime( $when ) > current_time( 'timestamp' ) ) { // phpcs:ignore
			self::back( 'permitly-revocations', 'Choose the child and the day the email arrived.' );
		}
		$what = 'Email from ' . ( $from ? $from : 'parent' ) . ' received ' . $when . ( $note ? ': ' . $note : '' );
		if ( $some && array_diff( $y->uses_list, $stop ) ) {
			$ok = Permitly_DB::save_youth(
				array(
					'uses'         => array_values( array_diff( $y->uses_list, $stop ) ),
					'history_note' => 'Withdrew ' . implode( ', ', $stop ) . '. ' . $what,
				),
				$id
			);
			if ( ! $ok ) {
				Permitly_DB::log_save_failed( $id, 'A withdrawal of some uses' );
				self::back( 'permitly-revocations', 'Could not record it for ' . $y->initials . '. Nothing was changed. Please try again.' );
			}
			permitly_log( 'uses_withdrawn_email', 'youth', $id, $y->initials . ': ' . implode( ', ', $stop ) . ' | ' . $what );
			self::back( 'permitly-revocations', 'Recorded. ' . $y->initials . ' no longer consents to ' . implode( ', ', $stop ) . '.' );
		}
		if ( 'revoked' !== $y->status && ! Permitly_DB::revoke_youth( $id, 'Revoked. ' . $what ) ) {
			self::back( 'permitly-revocations', 'Could not record the revocation for ' . $y->initials . '. Nothing was changed. Please try again.' );
		}
		Permitly_DB::set_revoked_at( $id, gmdate( 'Y-m-d H:i:s', min( strtotime( $when . ' ' . current_time( 'H:i:s' ) ), current_time( 'timestamp' ) ) ) );
		self::back( 'permitly-revocations', 'Revocation recorded for ' . $y->initials . ', dated ' . mysql2date( 'M j, Y', $when ) . '.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_revoke() {
		self::guard( 'revoke' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		self::not_locked( $id );
		$y  = Permitly_DB::get_youth( $id );
		if ( $y && Permitly_DB::revoke_youth( $id ) ) {
			self::back( 'permitly-revocations', 'Revocation recorded for ' . $y->initials . '. Their images are revoked on the website; check the list below for other channels.' );
		}
		self::back( 'permitly-registry', $y && 'revoked' !== $y->status ? 'Could not record the revocation for ' . $y->initials . '. Nothing was changed. Please try again.' : 'Nothing to revoke.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/* ---------- Revocations ---------- */

	public static function page_revocations() {
		self::head( 'Revocations', 'After a revocation, stop any new use of that child. The website hides their images at once when enforcing; check off the other channels below so no one reuses them. Items published or printed before the revocation do not have to be pulled.' );
		self::email_revocation_card();
		$rows = Permitly_DB::all_youth( array( 'status' => 'revoked' ) );
		// Pro: children who kept consent but withdrew some uses, with open checklist items.
		$more = array_diff( (array) apply_filters( 'permitly_revocations_extra', array() ), wp_list_pluck( $rows, 'id' ) );
		if ( $more ) {
			$rows = array_merge( $rows, array_values( Permitly_DB::youth_by_ids( $more ) ) );
		}
		if ( ! $rows ) {
			echo '<div class="permitly-card"><p>No revocations. Parents revoke by emailing <b>' . esc_html( Permitly_Settings::get( 'revocation_email' ) ) . '</b>; record it from the Registry.</p></div>';
		}
		foreach ( $rows as $y ) {
			$imgs  = Permitly_DB::attachments_for_youth( $y->id );
			$days  = $y->revoked_at ? (int) floor( ( current_time( 'timestamp' ) - strtotime( $y->revoked_at ) ) / DAY_IN_SECONDS ) : 0; // phpcs:ignore
			echo '<div class="permitly-card permitly-rev"><div class="permitly-rev-top"><div><b>' . esc_html( $y->initials ) . '</b> · ' . esc_html( $y->program ) . ( $y->location ? ' · ' . esc_html( $y->location ) : '' ) . '<br><span class="permitly-muted">' . ( 'revoked' === $y->status ? 'Revoked ' . esc_html( $y->revoked_at ? mysql2date( 'M j, Y g:i a', $y->revoked_at ) : '' ) : 'Some uses withdrawn · still consents to ' . esc_html( implode( ', ', $y->uses_list ) ) ) . ' · ' . (int) count( $imgs ) . ' tagged image(s)</span></div>';
			echo '<div class="permitly-clock">' . ( $days <= 7 ? 'Day ' . (int) $days . ' of 7 (internal target)' : (int) $days . ' days ago' ) . '</div></div>';
			if ( has_action( 'permitly_revocation_card' ) ) {
				do_action( 'permitly_revocation_card', $y );
				if ( has_action( 'permitly_youth_tools' ) ) {
					echo '<p class="permitly-youth-tools">';
					do_action( 'permitly_youth_tools', $y );
					echo '</p>';
				}
			} else {
				echo '<p class="permitly-muted">The website stops showing this child\'s tagged images. Pro adds a dated checklist for every other channel each image was used on, and email alerts.</p>';
			}
			echo '</div>';
		}
		self::foot();
	}

	/* ---------- Activity ---------- */

	private static function log_table( $limit ) {
		$rows = Permitly_DB::recent_log( $limit );
		echo '<div class="permitly-table-wrap"><table class="widefat permitly-table"><thead><tr><th>When</th><th>Who</th><th>What</th><th>Details</th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="4">Nothing yet.</td></tr>';
		}
		foreach ( $rows as $r ) {
			$u = $r->user_id ? get_userdata( $r->user_id ) : null;
			echo '<tr><td data-l="When">' . esc_html( mysql2date( 'M j, g:i a', $r->created_at ) ) . '</td><td data-l="Who">' . esc_html( $u ? $u->display_name : 'System' ) . '</td><td data-l="What">' . esc_html( str_replace( '_', ' ', $r->action ) ) . '</td><td data-l="Details">' . esc_html( $r->details ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function page_log() {
		self::head( 'Activity', 'Every consent change, tag, revocation, check and setting change, newest first.' );
		echo '<div class="permitly-card">';
		self::log_table( 200 );
		echo '</div>';
		self::foot();
	}

	/* ---------- Settings ---------- */

	/**
	 * A screen with no menu entry (registered with an empty parent) gets no browser tab title from WordPress.
	 * Give it one: hidden_page( add_submenu_page( '', ... ), 'Consent evidence report' ).
	 */
	public static function hidden_page( $hook, $title ) {
		if ( $hook ) {
			add_action(
				'load-' . $hook,
				function () use ( $title ) {
					$GLOBALS['title'] = $title; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- read by admin-header.php.
				}
			);
		}
		return $hook;
	}

	public static function page_settings() {
		if ( ! current_user_can( self::CAP_ADMIN ) ) {
			wp_die( 'Not allowed.' );
		}
		$pending = '' !== self::arg( 'confirm' ) ? get_transient( 'permitly_pending_' . get_current_user_id() ) : false;
		if ( is_array( $pending ) ) {
			self::page_confirm( $pending );
			return;
		}
		$s = Permitly_Settings::all();
		self::head( 'Settings' );
		$radio = function ( $name, $opts, $cur ) {
			$h = '';
			foreach ( $opts as $v => $l ) {
				$h .= '<label class="permitly-choice"><input type="radio" name="' . $name . '" value="' . esc_attr( $v ) . '"' . checked( $cur, $v, false ) . '> ' . $l . '</label>';
			}
			return $h;
		};
		$f  = '<div class="permitly-card"><h2>Protection</h2><fieldset><legend>Mode</legend>' . $radio(
			'mode',
			array(
				'off'     => '<b>Off</b><span>Nothing is checked or hidden. Same as pausing.</span>',
				'watch'   => '<b>Watch-only</b><span>Checks and reports. Visitors see no change.</span>',
				'enforce' => '<b>Enforce</b><span>Uncleared images are hidden on in-scope pages and left out of the media picker.</span>',
			),
			$s['mode']
		) . '</fieldset><fieldset><legend>Scope</legend>' . $radio(
			'scope',
			array(
				'test' => '<b>Test pages only</b><span>Acts only on pages marked "Permitly test page".</span>',
				'site' => '<b>Whole site</b><span>Acts on every page and post, plus menus, widgets and templates. Turning this on with Enforce asks you to confirm first.</span>',
			),
			$s['scope']
		) . '</fieldset><fieldset><legend>What to hide</legend>' . $radio( 'hide_level', self::hide_levels(), $s['hide_level'] ) . '</fieldset>';
		$f .= '<label>Circuit breaker (%)<input type="number" min="1" max="100" name="breaker_percent" value="' . (int) $s['breaker_percent'] . '"><span class="permitly-help">If a nightly check would newly hide more than this share of live images, Permitly switches itself to watch-only and emails you.</span></label>';
		$f .= '<label>Alert email<input type="email" name="alert_email" value="' . esc_attr( $s['alert_email'] ) . '">' . Permitly_Settings::vendor_warning( 'alert_email' ) . '</label></div>';
		$f .= '<div class="permitly-card" id="permitly-lists" data-missing="' . esc_attr( implode( ' ', Permitly_Settings::setup_missing() ) ) . '"><h2>Programs and locations</h2><p class="permitly-help">These fill the Program and Location menus everywhere: tagging photos, the registry, bulk actions and the parent consent form.</p>';
		$f .= '<label>Organization name<input name="org_name" value="' . esc_attr( $s['org_name'] ) . '"></label>';
		$f .= '<label>Revocation and questions email<input type="email" name="revocation_email" value="' . esc_attr( $s['revocation_email'] ) . '"><span class="permitly-help">Where parents send revocations and questions. Parents see it on the consent form and in every email.</span>' . Permitly_Settings::vendor_warning( 'revocation_email' ) . '</label>';
		$f .= '<label>Programs (one per line)<textarea name="programs" rows="4" placeholder="Summer Day Camp&#10;Youth Soccer&#10;After-School">' . esc_textarea( $s['programs'] ) . '</textarea><span class="permitly-help">Programs added by a roster import or the consent form appear in the menus automatically.</span></label>';
		$f .= '<label>Locations (one per line)<textarea name="locations" rows="3" placeholder="Downtown&#10;North Campus">' . esc_textarea( $s['locations'] ) . '</textarea></label>';
		$f .= '<label>Placeholder text<input name="placeholder_text" value="' . esc_attr( $s['placeholder_text'] ) . '"><span class="permitly-help">Shown on the gray placeholder and read aloud by screen readers.</span></label>';
		$ph  = (int) $s['placeholder_id'];
		$phi = $ph ? wp_get_attachment_image( $ph, 'medium' ) : '';
		$phw = ( $ph && 'cleared' !== Permitly_Status::get( $ph ) ) ? '<span class="permitly-help permitly-warn">This image is not Cleared, so visitors see the gray placeholder until it is.</span>' : '';
		$f  .= '<div class="permitly-ph-pick"><span class="permitly-ph-label">Placeholder image</span><div class="permitly-ph-row"><div class="permitly-ph-prev" data-permitly-ph-prev>' . ( $phi ? $phi : '<span class="permitly-ph-gray">' . esc_html( $s['placeholder_text'] ) . '</span>' ) . '</div><div class="permitly-ph-btns"><input type="hidden" name="placeholder_id" value="' . $ph . '" data-permitly-ph-input><button type="button" class="button" data-permitly-ph-choose>Choose a cleared image</button><button type="button" class="button-link" data-permitly-ph-clear' . ( $ph ? '' : ' hidden' ) . '>Use the gray placeholder</button></div></div><span class="permitly-help">Optional. For example your logo on a soft background. Only cleared images can be chosen.</span>' . $phw . '</div></div>';
		$f .= '<div class="permitly-card"><h2>How long consent lasts</h2><fieldset><legend class="screen-reader-text">Consent term</legend>' . $radio(
			'consent_term',
			array(
				'none'   => '<b>Until the parent revokes</b><span>Consent never expires on its own.</span>',
				'year'   => '<b>Until the program year ends</b><span>A child whose program year is before this year counts as Blocked until the family signs again. Good for camps and seasons.</span>',
				'months' => '<b>A set number of months after signing</b><span>Choose the number of months below.</span>',
			),
			$s['consent_term']
		) . '</fieldset><label>Months (when using a set number of months)<input type="number" min="1" max="120" name="consent_months" value="' . (int) $s['consent_months'] . '"></label>';
		$f .= '<label class="permitly-choice"><input type="checkbox" name="require_form_version" value="1"' . checked( $s['require_form_version'], 1, false ) . '> <b>Ask families to sign again when the form changes</b><span>Online consent signed on an older form version stops counting once you change the form version. Use this when your counsel updates the wording.</span></label>';
		ob_start();
		do_action( 'permitly_consent_term_fields', $s );
		$f .= ob_get_clean() . '</div>';
		$f .= '<label class="permitly-choice"><input type="checkbox" name="not_identifiable_clears" value="1"' . checked( $s['not_identifiable_clears'], 1, false ) . '> <b>Photos of children no one can identify count as Cleared</b><span>Backs of heads, distant crowds, blurred faces. The law does not clearly exempt them, so this is your counsel\'s call. Turn it off and those photos need a tagged child with consent, like any other.</span></label></div>';
		$f  = preg_replace( '#</div>(<label class="permitly-choice"><input type="checkbox" name="not_identifiable_clears")#', '$1', $f, 1 );
		$f .= '<input type="hidden" name="permitly_settings_form" value="1">';
		// Cards whose fields are saved with Settings (no form of their own) go inside the form.
		ob_start();
		do_action( 'permitly_settings_form_cards', $s );
		$f .= ob_get_clean();
		$f .= '<div class="permitly-card"><h2>Data</h2><label class="permitly-choice"><input type="checkbox" name="delete_data" value="1"' . checked( $s['delete_data'], 1, false ) . '> <b>Delete all consent data when the plugin is deleted</b><span>Off by default, so removing the plugin never loses consent records. Reference photos are always deleted with the plugin, because nothing could protect them once it is gone; events and their rosters go only when this is on.</span></label><label>Delete ended records after (years)<input type="number" min="0" max="50" name="retention_years" value="' . (int) $s['retention_years'] . '"><span class="permitly-help">Records that were declined or revoked, or whose child left the program, are deleted this many years after they ended. 0 keeps them forever. Remember parents can revoke up to one year after leaving, and your counsel may want records kept longer as evidence.</span></label></div>';
		$f .= '<p><button class="button button-primary permitly-btn">Save settings</button></p>';
		echo wp_kses( self::post_form( 'settings', $f ), self::kses_tags() );
		// Cards with their own forms (people check, shared registry, roster import) go after the Settings form,
		// never inside it: browsers drop a form nested in a form and close the outer one early, which left
		// Save settings outside any form and made the inner buttons submit half the settings.
		do_action( 'permitly_settings_cards', $s );
		do_action( 'permitly_settings_after' );

		$demo = get_option( 'permitly_demo' );
		echo '<div class="permitly-card"><h2>Demo pages</h2>';
		if ( $demo ) {
			echo '<p>Demo created. Both pages are password protected (password: <code>' . esc_html( Permitly_Demo::PASSWORD ) . '</code>), hidden from search engines and marked as test pages.</p><ul class="permitly-list">';
			foreach ( array( 'page', 'form' ) as $k ) {
				if ( ! empty( $demo[ $k ] ) && get_post( $demo[ $k ] ) ) {
					echo '<li><a class="permitly-solo" href="' . esc_url( get_permalink( $demo[ $k ] ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $demo[ $k ] ) ) . '</a></li>';
				}
			}
			echo '</ul><p class="permitly-help">Demo items are marked in the Media Library, Registry (source: demo) and Pages.</p>';
			echo wp_kses( self::post_form( 'remove_demo', '<button class="button" onclick="return confirm(\'Remove the demo pages, example photos and fake consent records?\')">Remove the demo</button>' ), self::kses_tags() );
		} else {
			echo '<p>Creates 8 AI-generated example photos (no real children), 5 fake consent records and 2 password-protected, noindex test pages, so you can see every status working.</p>';
			echo wp_kses( self::post_form( 'demo', '<button class="button permitly-btn">Create demo pages</button>' ), self::kses_tags() );
		}
		echo '</div>';
		self::foot();
	}

	public static function hide_levels() {
		return array(
			'all'       => '<b>Everything not cleared</b><span>Hides every image that is not Cleared, including ones nobody has reviewed yet. The strictest choice.</span>',
			'confirmed' => '<b>Only confirmed problems, while review is in progress</b><span>Hides Blocked, Out of scope and Revoked images. Images marked Needs review stay visible until someone reviews them, so the site does not go blank. New images still have to be cleared before they can be added. Unreviewed images may show children without consent: whether that is acceptable is your organization\'s legal decision.</span>',
		);
	}

	/**
	 * Turning on whole-site enforcement never happens in one click: the change is held,
	 * the admin sees exactly what would be hidden, and confirms.
	 */
	private static function needs_confirm( $new ) {
		$cur = Permitly_Settings::all();
		$new = array_merge( $cur, array_intersect_key( (array) $new, $cur ) );
		$was = Permitly_Settings::is_site_enforce( $cur );
		return Permitly_Settings::is_site_enforce( $new ) && ( ! $was || ( 'confirmed' === $cur['hide_level'] && 'all' === $new['hide_level'] ) );
	}

	private static function hold( $data ) {
		// Stored cleaned: every value is plain text (lists keep their line breaks). Permitly_Settings::update() still
		// applies each field's own rules when the change is confirmed.
		set_transient( 'permitly_pending_' . get_current_user_id(), self::clean_deep( $data ), HOUR_IN_SECONDS );
		wp_safe_redirect( self::url( 'permitly-settings', array( 'confirm' => 1 ) ) );
		exit;
	}

	/** Plain-text cleaning for a posted array of any depth: keys with sanitize_key(), values with sanitize_textarea_field(). */
	public static function clean_deep( $v ) {
		if ( is_array( $v ) ) {
			$out = array();
			foreach ( $v as $k => $x ) {
				$out[ is_int( $k ) ? $k : sanitize_key( $k ) ] = self::clean_deep( $x );
			}
			return $out;
		}
		return is_scalar( $v ) ? sanitize_textarea_field( (string) $v ) : '';
	}

	public static function do_settings() {
		self::guard( 'settings', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$data = wp_unslash( $_POST );
		if ( self::needs_confirm( $data ) ) {
			self::hold( $data );
		}
		Permitly_Settings::update( $data );
		self::back( 'permitly-settings', 'Settings saved.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** The confirmation screen for whole-site enforcement. */
	private static function page_confirm( $pending ) {
		Permitly_Usage::rebuild();
		$p    = Permitly_Cron::site_picture();
		$want = in_array( $pending['hide_level'] ?? '', array( 'all', 'confirmed' ), true ) ? $pending['hide_level'] : Permitly_Settings::get( 'hide_level' );
		self::head( 'Turn on for the whole site?', 'Nothing has changed yet. Here is exactly what visitors would stop seeing.' );
		$n = function ( $v ) {
			return esc_html( number_format_i18n( (int) $v ) );
		};
		echo '<div class="permitly-card permitly-confirm">';
		echo wp_kses( '<p class="permitly-big"><b>' . $n( $p['live'] ) . '</b> images are live on this site. <b>' . $n( $p['by']['cleared'] ) . '</b> are cleared.</p>', self::kses_tags() );
		echo wp_kses( '<div class="permitly-impact"><div class="permitly-impact-col"><span class="permitly-impact-n">' . $n( $p['hide_all'] ) . '</span><span>images hidden with <b>Everything not cleared</b>, on ' . $n( $p['pages_all'] ) . ' of ' . $n( $p['pages_total'] ) . ' pages</span></div>', self::kses_tags() );
		echo wp_kses( '<div class="permitly-impact-col"><span class="permitly-impact-n">' . $n( $p['hide_confirmed'] ) . '</span><span>images hidden with <b>Only confirmed problems</b>, on ' . $n( $p['pages_conf'] ) . ' pages</span></div></div>', self::kses_tags() );
		echo wp_kses( '<ul class="permitly-list"><li>' . Permitly_Status::chip( 'review' ) . ' ' . $n( $p['by']['review'] ) . ' not reviewed yet</li><li>' . Permitly_Status::chip( 'blocked' ) . ' ' . $n( $p['by']['blocked'] ) . '</li><li>' . Permitly_Status::chip( 'scope' ) . ' ' . $n( $p['by']['scope'] ) . '</li><li>' . Permitly_Status::chip( 'revoked' ) . ' ' . $n( $p['by']['revoked'] ) . '</li>', self::kses_tags() );
		if ( $p['global_hidden'] ) {
			echo wp_kses( '<li class="permitly-warn">' . $n( $p['global_hidden'] ) . ' of the uncleared images sit in menus, widgets, headers or templates, so they appear on many pages.</li>', self::kses_tags() );
		}
		echo '</ul>';
		if ( $p['elementor_files'] ) {
			echo '<p class="permitly-warn">Elementor is saving its styles as separate files, so background images set in Elementor cannot be swapped. To cover them, set Elementor, Settings, Performance, CSS Print Method to Internal Embedding.</p>';
		}
		$inner  = '<fieldset><legend>What to hide</legend>';
		foreach ( self::hide_levels() as $v => $l ) {
			$inner .= '<label class="permitly-choice"><input type="radio" name="hide_level" value="' . esc_attr( $v ) . '"' . checked( $want, $v, false ) . '> ' . $l . '</label>';
		}
		$inner .= '</fieldset><label class="permitly-choice permitly-ack"><input type="checkbox" name="understand" value="1" required> <b>I understand</b><span>Hidden images are swapped for a placeholder for visitors. No image, page or post is changed, and switching back to Watch-only restores everything at once.</span></label>';
		$inner .= '<p><button class="button button-primary permitly-btn">Turn on for the whole site</button> <a class="button" href="' . esc_url( self::url( 'permitly-settings' ) ) . '">Cancel</a></p>';
		echo wp_kses( self::post_form( 'confirm_site', $inner ), self::kses_tags() );
		echo '</div>';
		self::foot();
	}

	public static function do_confirm_site() {
		self::guard( 'confirm_site', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$key  = 'permitly_pending_' . get_current_user_id();
		$data = get_transient( $key );
		if ( ! is_array( $data ) || empty( $_POST['understand'] ) ) {
			self::back( 'permitly-settings', 'Nothing changed. Confirm the box to turn on whole-site protection.' );
		}
		$data['hide_level'] = isset( $_POST['hide_level'] ) ? sanitize_key( $_POST['hide_level'] ) : 'all';
		delete_transient( $key );
		Permitly_Settings::update( $data );
		$p = Permitly_Cron::site_picture();
		permitly_log( 'whole_site_confirmed', 'settings', 0, 'Hide level: ' . $data['hide_level'] . ' | live ' . $p['live'] . ', hidden ' . ( 'all' === $data['hide_level'] ? $p['hide_all'] : $p['hide_confirmed'] ) );
		Permitly_Cron::run( true );
		self::back( 'permitly', 'Whole-site protection is on.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_demo() {
		self::guard( 'demo', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		Permitly_Demo::create();
		self::back( 'permitly-settings', 'Demo pages created.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_mode() {
		self::guard( 'mode', self::CAP_ADMIN );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$m = isset( $_POST['mode'] ) ? sanitize_key( $_POST['mode'] ) : '';
		if ( in_array( $m, array( 'off', 'watch', 'enforce' ), true ) ) {
			if ( self::needs_confirm( array( 'mode' => $m ) ) ) {
				self::hold( array_merge( Permitly_Settings::all(), array( 'mode' => $m ) ) );
			}
			Permitly_Settings::set_mode( $m, 'dashboard' );
		}
		self::back( 'permitly', 'Mode updated.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public static function do_run_check() {
		self::guard( 'run_check' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() above ran check_admin_referer().
		$r = Permitly_Cron::run( true );
		self::back( 'permitly', 'Check complete: ' . $r['live'] . ' live image(s) in scope, ' . $r['hidden_now'] . ' not cleared.' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}
}
