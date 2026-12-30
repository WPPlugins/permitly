<?php
/**
 * Test pages: a checkbox on any page or post. Test pages are always noindex, and in "test" scope
 * they are the only pages Permitly acts on, so the rest of the site is untouched.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_TestPages {

	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'box' ) );
		add_action( 'save_post', array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ) );
		add_action( 'wp_head', array( __CLASS__, 'robots_fallback' ), 1 );
	}

	/** Marked "Parents only" by staff. */
	public static function is_parents_only( $post_id ) {
		return $post_id && '1' === (string) get_post_meta( $post_id, '_permitly_parents', true );
	}

	/** The page is really closed to the public: password, private, or a membership plugin says so. */
	public static function is_closed( $post_id ) {
		$p = get_post( $post_id );
		if ( ! $p ) {
			return false;
		}
		$closed = '' !== (string) $p->post_password || 'private' === $p->post_status;
		return (bool) apply_filters( 'permitly_page_is_private', $closed, $post_id );
	}

	/**
	 * Parents only AND actually closed to the public. Materials shared only with participating families,
	 * not the general public, can show photos the public site cannot (ask your counsel first).
	 */
	public static function parents_only_ok( $post_id ) {
		return self::is_parents_only( $post_id ) && self::is_closed( $post_id );
	}

	public static function is_test( $post_id ) {
		return $post_id && '1' === (string) get_post_meta( $post_id, '_permitly_test', true );
	}

	/** Should Permitly act on this post? */
	public static function in_scope( $post_id ) {
		if ( ! Permitly_Settings::is_on() ) {
			return false;
		}
		return 'site' === Permitly_Settings::get( 'scope' ) || self::is_test( $post_id );
	}

	public static function box() {
		foreach ( array( 'page', 'post' ) as $type ) {
			add_meta_box( 'permitly_test', 'Permitly', array( __CLASS__, 'render' ), $type, 'side', 'default' );
		}
	}

	public static function render( $post ) {
		wp_nonce_field( 'permitly_test_' . $post->ID, 'permitly_test_nonce' );
		echo '<label><input type="checkbox" name="permitly_test" value="1"' . checked( self::is_test( $post->ID ), true, false ) . '> Permitly test page</label>';
		echo '<p class="description">Test pages are hidden from search engines. While the plugin is set to "Test pages only", these are the only pages it acts on.</p>';
		echo '<hr><label><input type="checkbox" name="permitly_parents" value="1"' . checked( self::is_parents_only( $post->ID ), true, false ) . '> Parents only</label>';
		echo '<p class="description">For galleries shared only with enrolled families. Photos are not hidden here, but only while the page is password protected or private (or locked by a membership plugin). Search engines are kept out. Ask your counsel whether this fits your situation.</p>';
		if ( self::is_parents_only( $post->ID ) && ! self::is_closed( $post->ID ) ) {
			echo '<p class="description" style="color:#b42318"><b>This page is public right now</b>, so Permitly protects it like any other page. Add a password or make it private.</p>';
		}
	}

	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['permitly_test_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['permitly_test_nonce'] ) ), 'permitly_test_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$po = ! empty( $_POST['permitly_parents'] );
		if ( $po !== self::is_parents_only( $post_id ) ) {
			update_post_meta( $post_id, '_permitly_parents', $po ? '1' : '0' );
			permitly_log( $po ? 'parents_page_on' : 'parents_page_off', 'post', $post_id, get_the_title( $post_id ) );
		}
		$on = ! empty( $_POST['permitly_test'] );
		if ( $on !== self::is_test( $post_id ) ) {
			update_post_meta( $post_id, '_permitly_test', $on ? '1' : '0' );
			permitly_log( $on ? 'test_page_on' : 'test_page_off', 'post', $post_id, get_the_title( $post_id ) );
		}
	}

	public static function robots( $robots ) {
		if ( is_singular() && ( self::is_test( get_queried_object_id() ) || self::is_parents_only( get_queried_object_id() ) ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['max-image-preview'] );
		}
		return $robots;
	}

	/** For themes or SEO plugins that bypass wp_robots. */
	public static function robots_fallback() {
		if ( is_singular() && self::is_test( get_queried_object_id() ) && ! has_action( 'wp_head', 'wp_robots' ) ) {
			echo "<meta name='robots' content='noindex, nofollow' />\n";
		}
	}
}
