<?php
/**
 * Finds where images are used on the website. Read-only.
 *
 * Pages and posts: content (classic and blocks), featured images, gallery shortcodes,
 * inline CSS background images, any uploads URL, and Elementor layouts.
 * Site-wide places: widgets, menus, theme settings (logo, header, background, site icon),
 * Customizer CSS, block templates and template parts, synced patterns, Elementor templates,
 * and common sliders (MetaSlider, Smart Slider 3, Slider Revolution).
 *
 * Two indexes are kept: posts (attachment => post ids) and global (attachment => place labels).
 * An image in a global place appears on every page that shows that widget, menu or template.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Usage {

	const OPTION        = 'permitly_usage_index';
	const OPTION_GLOBAL = 'permitly_usage_global';

	private static $url_cache = array();

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_action( 'shutdown', array( __CLASS__, 'save_url_map' ) );
	}

	/* ---------- URL to attachment: persistent lookup ---------- */

	const URL_MAP = 'permitly_url_map';
	private static $map       = null;
	private static $map_dirty = false;

	private static function map() {
		if ( null === self::$map ) {
			$m         = get_option( self::URL_MAP );
			self::$map = is_array( $m ) ? $m : array();
		}
		return self::$map;
	}

	public static function save_url_map() {
		if ( self::$map_dirty ) {
			// Keep the lookup small: the most recent 20,000 paths.
			update_option( self::URL_MAP, array_slice( self::$map, -20000, null, true ), false );
		}
	}

	/** Forget lookups (an attachment was added, replaced or deleted). */
	public static function flush_url_map() {
		self::$map       = array();
		self::$url_cache = array();
		delete_option( self::URL_MAP );
	}

	/* ---------- URL to attachment ---------- */

	/** Upload URLs found in any text: src, srcset, href, url(...), JSON-escaped URLs. */
	public static function upload_urls( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return array();
		}
		$path = wp_parse_url( wp_get_upload_dir()['baseurl'], PHP_URL_PATH );
		if ( ! $path ) {
			return array();
		}
		$text = str_replace( '\\/', '/', $text );
		// Any host (CDNs, Jetpack Photon), WebP Converter copies (uploads-webpc/uploads/...),
		// .jpg.webp and .jpg.avif copies, and query strings such as ?resize=.
		$alt  = preg_quote( $path, '#' ) . '(?:-webpc/' . preg_quote( basename( $path ), '#' ) . ')?';
		$re   = '#(?:https?:)?(?://[^\s"\'()<>,]+)?' . $alt . '/[^\s"\'()<>,\\\\]+?\.(?:jpe?g|png|gif|webp|avif|heic|mp4|m4v|mov|webm|ogv)(?:\.(?:webp|avif))?(?:\?[^\s"\'()<>,\\\\]*)?#i';
		if ( ! preg_match_all( $re, $text, $m ) ) {
			return array();
		}
		return array_values( array_unique( $m[0] ) );
	}

	/** Attachment ID for an uploads URL, including resized (-300x200) and -scaled copies. */
	public static function id_for_url( $url ) {
		$base = wp_get_upload_dir()['baseurl'];
		$path = wp_parse_url( $base, PHP_URL_PATH );
		if ( ! $path || false === strpos( (string) $url, $path ) ) {
			return 0;
		}
		// Rebuild the URL on this site's upload address, whatever host served it (CDN, Photon, WebP copies).
		$rel = substr( $url, strpos( $url, $path ) + strlen( $path ) );
		$rel = preg_replace( '#^-webpc/' . preg_quote( basename( $path ), '#' ) . '#', '', $rel );
		$rel = preg_replace( '/[?#].*$/', '', $rel );
		$rel = preg_replace( '/(\.(?:jpe?g|png|gif))\.(?:webp|avif)$/i', '$1', $rel );
		if ( '' === $rel || '/' !== $rel[0] ) {
			return 0;
		}
		$url = $base . $rel;
		if ( isset( self::$url_cache[ $url ] ) ) {
			return self::$url_cache[ $url ];
		}
		$map = self::map();
		if ( isset( $map[ $rel ] ) ) {
			self::$url_cache[ $url ] = (int) $map[ $rel ];
			return self::$url_cache[ $url ];
		}
		$full = preg_replace( '/-\d+x\d+(?=\.[a-z]{3,4}(?:\?|$))/i', '', $url );
		$full = preg_replace( '/-scaled(?=\.[a-z]{3,4}(?:\?|$))/i', '', $full );
		$id   = attachment_url_to_postid( $full );
		if ( ! $id && $full !== $url ) {
			$id = attachment_url_to_postid( $url );
		}
		if ( ! $id ) {
			$scaled = preg_replace( '/(\.[a-z]{3,4})(\?|$)/i', '-scaled$1$2', $full );
			$id     = attachment_url_to_postid( $scaled );
		}
		self::$url_cache[ $url ] = (int) $id;
		self::$map[ $rel ]       = (int) $id;
		self::$map_dirty         = true;
		return (int) $id;
	}

	/* ---------- what one post uses ---------- */

	/** Attachment IDs referenced by one post. */
	public static function ids_in_post( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return array();
		}
		$ids   = self::ids_in_html( $post->post_content );
		$thumb = (int) get_post_meta( $post->ID, '_thumbnail_id', true );
		if ( $thumb ) {
			$ids[] = $thumb;
		}
		$el = get_post_meta( $post->ID, '_elementor_data', true );
		if ( $el && is_string( $el ) ) {
			$ids = array_merge( $ids, self::ids_in_json( $el ) );
		}
		return self::clean( $ids );
	}

	public static function ids_in_html( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return array();
		}
		$ids = array();
		if ( preg_match_all( '/wp-image-(\d+)/', $html, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/<!--\s*wp:(?:image|cover|media-text|gallery|video)\s+\{[^}]*?"(?:id|mediaId)"\s*:\s*(\d+)/', $html, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/\[gallery[^\]]*ids="([\d,\s]+)"/', $html, $m ) ) {
			foreach ( $m[1] as $list ) {
				$ids = array_merge( $ids, explode( ',', $list ) );
			}
		}
		// Any uploads URL: images inserted by URL, srcset, CSS backgrounds, page builders.
		foreach ( self::upload_urls( $html ) as $url ) {
			$ids[] = self::id_for_url( $url );
		}
		return array_map( 'intval', $ids );
	}

	/** Page builder and settings JSON: {"id":123,"url":"..."} pairs plus any uploads URL. */
	public static function ids_in_json( $json ) {
		$ids = array();
		if ( preg_match_all( '/"id"\s*:\s*"?(\d+)"?\s*,\s*"url"/', $json, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		if ( preg_match_all( '/"url"\s*:\s*"[^"]*"\s*,\s*"id"\s*:\s*"?(\d+)/', $json, $m ) ) {
			$ids = array_merge( $ids, $m[1] );
		}
		foreach ( self::upload_urls( $json ) as $url ) {
			$ids[] = self::id_for_url( $url );
		}
		return array_map( 'intval', $ids );
	}

	/** Walk any option value (arrays, objects, serialized) for image references. */
	private static function ids_in_value( $value, $id_keys = array() ) {
		$ids = array();
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $k => $v ) {
				if ( in_array( (string) $k, $id_keys, true ) && ( is_numeric( $v ) || ( is_string( $v ) && preg_match( '/^[\d,\s]+$/', $v ) ) ) ) {
					$ids = array_merge( $ids, array_map( 'intval', explode( ',', (string) $v ) ) );
				} elseif ( in_array( (string) $k, $id_keys, true ) && is_array( $v ) && $v && count( array_filter( $v, 'is_numeric' ) ) === count( $v ) ) {
					$ids = array_merge( $ids, array_map( 'intval', $v ) );
				} else {
					$ids = array_merge( $ids, self::ids_in_value( $v, $id_keys ) );
				}
			}
			return $ids;
		}
		if ( is_string( $value ) && '' !== $value ) {
			$ids = self::ids_in_html( $value );
			if ( false !== strpos( $value, '"id"' ) ) {
				$ids = array_merge( $ids, self::ids_in_json( $value ) );
			}
		}
		return $ids;
	}

	private static function clean( $ids ) {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/* ---------- site-wide places ---------- */

	/** attachment_id => list of place labels, for images outside page content. */
	public static function scan_global() {
		global $wpdb;
		$found = array();
		$add   = function ( $ids, $label ) use ( &$found ) {
			foreach ( self::clean( $ids ) as $aid ) {
				$found[ $aid ][ $label ] = true;
			}
		};
		$img_keys = array( 'attachment_id', 'image_id', 'media_id' );

		// Widgets: image, gallery, text, custom HTML and block widgets.
		$widgets = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'widget_' ) . '%' ) );
		foreach ( (array) $widgets as $opt ) {
			$add( self::ids_in_value( get_option( $opt ), array_merge( $img_keys, array( 'ids' ) ) ), 'Widget: ' . str_replace( array( 'widget_', '_' ), array( '', ' ' ), $opt ) );
		}

		// Theme settings: logo, header image, background image and anything else the theme stores.
		$mods = get_theme_mods();
		if ( is_array( $mods ) ) {
			$add( self::ids_in_value( $mods, array( 'custom_logo', 'attachment_id', 'header_image_data', 'logo', 'image_id' ) ), 'Theme settings' );
		}
		$add( array( (int) get_option( 'site_icon' ) ), 'Site icon' );

		// Menus: menu item images added by themes or menu-image plugins.
		$menu_ids = get_posts(
			array(
				'post_type'      => 'nav_menu_item',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $menu_ids as $mid ) {
			foreach ( (array) get_post_meta( $mid ) as $key => $vals ) {
				if ( '_thumbnail_id' === $key || false !== stripos( $key, 'image' ) || false !== stripos( $key, 'icon' ) ) {
					foreach ( $vals as $v ) {
						$v = maybe_unserialize( $v );
						$add( is_numeric( $v ) ? array( (int) $v ) : self::ids_in_value( $v, $img_keys ), 'Menu' );
					}
				}
			}
		}

		// Site-wide content stored as posts: block templates, template parts, synced patterns,
		// Customizer CSS, Elementor headers, footers and templates, MetaSlider slides.
		$types = array(
			'wp_template'      => 'Block template',
			'wp_template_part' => 'Template part',
			'wp_block'         => 'Synced pattern',
			'custom_css'       => 'Custom CSS',
			'elementor_library' => 'Elementor template',
			'ml-slide'         => 'Slider',
			'ml-slider'        => 'Slider',
		);
		$rows  = get_posts(
			array(
				'post_type'      => array_keys( $types ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		foreach ( $rows as $p ) {
			$label = $types[ $p->post_type ] . ': ' . ( $p->post_title ? $p->post_title : '#' . $p->ID );
			$add( self::ids_in_post( $p ), $label );
		}

		// Slider plugins with their own tables.
		$tables = array(
			$wpdb->prefix . 'revslider_slides'              => array( 'params', 'layers' ),
			$wpdb->prefix . 'revslider_static_slides'       => array( 'params', 'layers' ),
			$wpdb->prefix . 'nextend2_smartslider3_slides'  => array( 'thumbnail', 'params', 'slide' ),
		);
		foreach ( $tables as $table => $cols ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				continue;
			}
			foreach ( $cols as $col ) {
				$vals = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i', $col, $table ) );
				foreach ( (array) $vals as $v ) {
					$add( self::ids_in_value( $v, $img_keys ), 'Slider' );
				}
			}
		}

		$out = array();
		foreach ( $found as $aid => $labels ) {
			if ( permitly_is_tracked( $aid ) ) {
				$out[ $aid ] = array_keys( $labels );
			}
		}
		return $out;
	}

	/* ---------- indexes ---------- */

	public static function index() {
		$idx = get_option( self::OPTION );
		return is_array( $idx ) ? $idx : array();
	}

	public static function global_index() {
		$idx = get_option( self::OPTION_GLOBAL );
		return is_array( $idx ) ? $idx : array();
	}

	/** Post types whose published items are pages people visit. */
	public static function content_types() {
		$types = get_post_types( array( 'public' => true ) );
		unset( $types['attachment'], $types['elementor_library'] );
		return array_values( $types );
	}

	/** Rebuild both indexes from published content. */
	public static function rebuild() {
		$posts = get_posts(
			array(
				'post_type'      => self::content_types(),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$idx = array();
		// In batches, with each batch's posts and meta loaded in two queries.
		foreach ( array_chunk( $posts, 200 ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $pid ) {
				foreach ( self::ids_in_post( $pid ) as $aid ) {
					$idx[ $aid ][] = (int) $pid;
				}
			}
			// Free memory without firing cache-purge hooks.
			wp_cache_delete_multiple( $chunk, 'posts' );
			wp_cache_delete_multiple( $chunk, 'post_meta' );
		}
		update_option( self::OPTION, $idx, false );
		update_option( self::OPTION_GLOBAL, self::scan_global(), false );
		return $idx;
	}

	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || 'attachment' === $post->post_type || ! in_array( $post->post_type, self::content_types(), true ) ) {
			return;
		}
		$idx = self::index();
		foreach ( $idx as $aid => $pids ) {
			$idx[ $aid ] = array_values( array_diff( $pids, array( $post_id ) ) );
			if ( ! $idx[ $aid ] ) {
				unset( $idx[ $aid ] );
			}
		}
		if ( 'publish' === $post->post_status ) {
			foreach ( self::ids_in_post( $post ) as $aid ) {
				$idx[ $aid ][] = (int) $post_id;
			}
		}
		update_option( self::OPTION, $idx, false );
	}

	/** A post or attachment was deleted for good: drop it from both indexes at once. */
	public static function on_delete( $post_id ) {
		$post_id = (int) $post_id;
		$idx     = self::index();
		$changed = isset( $idx[ $post_id ] );
		unset( $idx[ $post_id ] );
		foreach ( $idx as $aid => $pids ) {
			if ( in_array( $post_id, $pids, true ) ) {
				$idx[ $aid ] = array_values( array_diff( $pids, array( $post_id ) ) );
				if ( ! $idx[ $aid ] ) {
					unset( $idx[ $aid ] );
				}
				$changed = true;
			}
		}
		if ( $changed ) {
			update_option( self::OPTION, $idx, false );
		}
		$g = self::global_index();
		if ( isset( $g[ $post_id ] ) ) {
			unset( $g[ $post_id ] );
			update_option( self::OPTION_GLOBAL, $g, false );
		}
	}

	public static function posts_using( $attachment_id ) {
		$idx = self::index();
		return $idx[ (int) $attachment_id ] ?? array();
	}

	/** Site-wide places (widgets, menus, templates...) showing this image. */
	public static function places_using( $attachment_id ) {
		$idx = self::global_index();
		return $idx[ (int) $attachment_id ] ?? array();
	}

	public static function is_live( $attachment_id ) {
		return (bool) self::posts_using( $attachment_id ) || (bool) self::places_using( $attachment_id );
	}

	/** "Live on 3 pages + 1 site-wide place" for lists. */
	public static function live_label( $attachment_id ) {
		$n = count( self::posts_using( $attachment_id ) );
		$g = count( self::places_using( $attachment_id ) );
		if ( ! $n && ! $g ) {
			return '';
		}
		$parts = array();
		if ( $n ) {
			$parts[] = $n . ' page' . ( 1 === $n ? '' : 's' );
		}
		if ( $g ) {
			$parts[] = $g . ' site-wide';
		}
		return 'Live on ' . implode( ' + ', $parts );
	}

	/** Sort weight: site-wide places count as many pages. */
	public static function weight( $attachment_id ) {
		return count( self::posts_using( $attachment_id ) ) + 50 * count( self::places_using( $attachment_id ) );
	}

	/** Every live image with its status, for impact counts. attachment_id => status. */
	public static function live_statuses() {
		$ids = array_unique( array_merge( array_keys( self::index() ), array_keys( self::global_index() ) ) );
		$out = array();
		foreach ( $ids as $aid ) {
			if ( permitly_is_tracked( $aid ) ) {
				$out[ (int) $aid ] = Permitly_Status::get( $aid );
			}
		}
		return $out;
	}
}
Permitly_Usage::init();
