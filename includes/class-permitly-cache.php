<?php
/**
 * Page caches and CDNs. When an image's status changes, or the plugin's mode, scope or hide level
 * changes, the cached copies of affected pages are purged so visitors see the change right away.
 * Supports WordPress core, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache,
 * WP Fastest Cache, SiteGround, Breeze (Cloudways), Nginx Helper, Kinsta, WP Engine and Cloudflare (plugin).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Cache {

	private static $attachments = array();
	private static $all         = false;

	public static function init() {
		add_action( 'permitly_status_changed', array( __CLASS__, 'queue' ), 10, 1 );
		add_action( 'update_option_' . Permitly_Settings::OPTION, array( __CLASS__, 'settings_changed' ), 10, 2 );
		add_action( 'update_option_permitly_breaker_hold', array( __CLASS__, 'queue_all' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 5 );
	}

	public static function queue( $attachment_id ) {
		self::$attachments[ (int) $attachment_id ] = true;
	}

	public static function queue_all() {
		self::$all = true;
	}

	public static function settings_changed( $old, $new ) {
		foreach ( array( 'mode', 'scope', 'hide_level', 'placeholder_id', 'placeholder_text' ) as $k ) {
			if ( ( $old[ $k ] ?? null ) !== ( $new[ $k ] ?? null ) ) {
				self::$all = true;
				return;
			}
		}
	}

	/** Purge once at the end of the request, whatever changed during it. */
	public static function flush() {
		if ( ! self::$all && ! self::$attachments ) {
			return;
		}
		if ( ! Permitly_Settings::is_on() ) {
			self::$attachments = array();
			self::$all         = false;
			return;
		}
		$posts = array();
		if ( ! self::$all ) {
			foreach ( array_keys( self::$attachments ) as $aid ) {
				if ( Permitly_Usage::places_using( $aid ) ) {
					self::$all = true; // Menus, widgets and templates show on every page.
					break;
				}
				foreach ( Permitly_Usage::posts_using( $aid ) as $pid ) {
					$posts[ (int) $pid ] = true;
				}
			}
		}
		if ( self::$all || count( $posts ) > 50 ) {
			self::purge_all();
		} else {
			foreach ( array_keys( $posts ) as $pid ) {
				self::purge_post( $pid );
			}
		}
		self::$attachments = array();
		self::$all         = false;
	}

	public static function purge_post( $pid ) {
		clean_post_cache( $pid );
		$url = get_permalink( $pid );
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $pid );
		}
		do_action( 'litespeed_purge_post', $pid );
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $pid );
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			wpsc_delete_post_cache( $pid );
		}
		if ( $url ) {
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
				sg_cachepress_purge_cache( $url );
			}
			do_action( 'rt_nginx_helper_purge_url', $url );
			do_action( 'breeze_clear_varnish' );
		}
		if ( class_exists( 'WpFastestCache' ) && isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'singleDeleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->singleDeleteCache( false, $pid );
		}
		do_action( 'permitly_purge_post', $pid, $url );
	}

	public static function purge_all() {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'posts' );
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		do_action( 'litespeed_purge_all' );
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			sg_cachepress_purge_everything();
		}
		do_action( 'breeze_clear_all_cache' );
		do_action( 'rt_nginx_helper_purge_all' );
		if ( isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->deleteCache( true );
		}
		if ( class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
			WpeCommon::purge_varnish_cache();
		}
		if ( class_exists( '\\Kinsta\\Cache' ) ) {
			do_action( 'kinsta_cache_purge_all' );
		}
		if ( class_exists( '\\CF\\WordPress\\Hooks' ) ) {
			do_action( 'cloudflare_purge_everything' );
		}
		do_action( 'permitly_purge_all' );
		permitly_log( 'cache_purged', 'plugin', 0, 'Page caches purged so visitors see the change.' );
	}
}
