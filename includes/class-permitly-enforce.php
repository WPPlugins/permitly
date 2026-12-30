<?php
/**
 * Front-end enforcement. Only runs on in-scope pages (test pages, or the whole site if chosen).
 *
 * enforce: any image that is not Cleared for the website is swapped for a neutral placeholder
 *          in the page HTML as it is sent. The image file and the page itself are never changed.
 * watch:   nothing changes for visitors. A logged-in editor can select Preview Permitly in the toolbar on any
 *          in-scope page to see outlines on the images that would be hidden.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Enforce {

	private static $hidden    = 0;
	private static $preview   = false;
	private static $other     = 0;
	private static $seen      = array();
	private static $swapped   = 0;
	private static $editor    = false;
	private static $ph        = null;
	private static $level     = 0;

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'preview_style' ) );
		add_action( 'admin_bar_menu', array( __CLASS__, 'toolbar' ), 90 );
		add_action( 'wp', array( __CLASS__, 'headers' ) );
		// Front-end AJAX ("load more", infinite scroll, filters) returns page HTML too.
		add_action( 'admin_init', array( __CLASS__, 'start_ajax' ), 1 );
		// Places outside the page HTML: the REST API, oEmbed and SEO image sitemaps.
		add_filter( 'rest_attachment_query', array( __CLASS__, 'rest_media_query' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'rest_media_item' ), 10, 3 );
		add_filter( 'rest_pre_echo_response', array( __CLASS__, 'rest_output' ), 10, 3 );
		add_filter( 'oembed_response_data', array( __CLASS__, 'oembed' ), 10, 2 );
		add_filter( 'wpseo_sitemap_urlimages', array( __CLASS__, 'sitemap_images' ), 10, 1 );
		add_filter( 'rank_math/sitemap/urlimages', array( __CLASS__, 'sitemap_images' ), 10, 1 );
		add_shortcode( 'permitly_quote', array( __CLASS__, 'quote' ) );
	}

	/**
	 * [permitly_quote child="R-1001" use="website"]What the child said, or their name[/permitly_quote]
	 * Quotes, names and stories are covered by the same consent as photos. The words show only while that
	 * child has active consent for the use (website by default). Otherwise nothing shows; staff see a note.
	 */
	public static function quote( $atts, $content = '' ) {
		$atts = shortcode_atts(
			array(
				'child' => '',
				'use'   => 'website',
			),
			$atts,
			'permitly_quote'
		);
		$pid = is_singular() ? get_queried_object_id() : 0;
		$on  = Permitly_Settings::is_enforcing() && ( $pid ? Permitly_TestPages::in_scope( $pid ) : 'site' === Permitly_Settings::get( 'scope' ) ) && ! ( $pid && Permitly_TestPages::parents_only_ok( $pid ) );
		$ref = trim( (string) $atts['child'] );
		$y   = 0 === strpos( $ref, '#' ) ? Permitly_DB::get_youth( absint( substr( $ref, 1 ) ) ) : Permitly_DB::find_by_reg_id( $ref );
		$use = in_array( $atts['use'], Permitly_DB::USES, true ) ? $atts['use'] : 'website';
		$ok  = $y && 'active' === $y->status && in_array( $use, $y->uses_list, true ) && ! Permitly_Status::expired( $y ) && ! Permitly_Lapse::blocks( $y );
		if ( $ok || ! $on ) {
			return wp_kses_post( do_shortcode( $content ) );
		}
		if ( current_user_can( Permitly_Admin::CAP ) ) { // Names the child and their consent: Registry staff only.
			return wp_kses_post( '<span class="permitly-quote-hidden" style="display:inline-block;padding:2px 8px;border:1px dashed #b42318;border-radius:6px;font-size:15px;color:#b42318">Permitly: quote hidden from visitors (' . esc_html( $y ? 'no ' . $use . ' consent for ' . $y->initials : 'child "' . $ref . '" not found' ) . ')</span>' );
		}
		return '';
	}

	/** Whole-site enforcement for visitors: the condition for everything outside a single page. */
	private static function sitewide_for_visitor() {
		return Permitly_Settings::is_enforcing() && 'site' === Permitly_Settings::get( 'scope' ) && ! current_user_can( 'upload_files' );
	}

	/** True when a request to admin-ajax.php comes from the public site, not from wp-admin. */
	private static function public_ajax() {
		$ref = wp_get_raw_referer();
		return $ref && 0 !== strpos( $ref, admin_url() );
	}

	public static function start_ajax() {
		if ( ! wp_doing_ajax() || ! self::public_ajax() || ! Permitly_Settings::is_enforcing() || 'site' !== Permitly_Settings::get( 'scope' ) ) {
			return;
		}
		self::$editor = false;
		self::buffer();
	}

	/** Our own output buffer, closed again at shutdown (priority 0, before WordPress flushes the rest). */
	private static function buffer() {
		if ( self::$level || ! ob_start( array( __CLASS__, 'filter_html' ) ) ) {
			return;
		}
		self::$level = ob_get_level();
		add_action( 'shutdown', array( __CLASS__, 'close' ), 0 );
	}

	/** Closes the buffer opened by buffer(), and any opened inside it after it, so the filtered page is sent. */
	public static function close() {
		while ( self::$level && ob_get_level() >= self::$level ) {
			if ( ! ob_end_flush() ) {
				break;
			}
		}
		self::$level = 0;
	}

	/** WordPress 6.9+: if the template enhancement buffer was turned off on this site, use our own buffer instead. */
	public static function fallback() {
		if ( ! did_action( 'wp_template_enhancement_output_buffer_started' ) ) {
			remove_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_html' ) );
			self::buffer();
		}
	}

	/** Test pages: noindex at the header level too, and never stored by a page cache. */
	public static function headers() {
		if ( ! is_admin() && is_singular() && Permitly_TestPages::is_test( get_queried_object_id() ) && ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', false );
			nocache_headers();
		}
	}

	public static function start() {
		if ( is_admin() || wp_doing_ajax() ) {
			return;
		}
		// Single pages and posts follow the scope. Everything else (home and blog index, archives,
		// categories, search, shop pages, 404s and feeds) is covered in whole-site scope.
		if ( is_singular() ) {
			$pid = get_queried_object_id();
			if ( ! Permitly_TestPages::in_scope( $pid ) || Permitly_TestPages::parents_only_ok( $pid ) ) {
				return;
			}
		} elseif ( ! Permitly_Settings::is_on() || 'site' !== Permitly_Settings::get( 'scope' ) ) {
			return;
		}
		$preview = self::preview_requested();
		if ( ! Permitly_Settings::is_enforcing() && ! $preview ) {
			return;
		}
		self::$preview = $preview && ! Permitly_Settings::is_enforcing();
		// Pro: people who can manage media see a "Swap photo" button on hidden photos.
		self::$editor = current_user_can( 'upload_files' ) && (bool) apply_filters( 'permitly_swap_ui', false );
		if ( function_exists( 'wp_start_template_enhancement_output_buffer' ) && ! is_feed() ) {
			// WordPress 6.9+: filter the page through the core template enhancement output buffer.
			add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_html' ) );
			add_action( 'wp_before_include_template', array( __CLASS__, 'fallback' ), 1001 );
		} else {
			self::buffer(); // Feeds, and WordPress before 6.9.
		}
	}

	/** The image shown in place of a hidden photo: the chosen placeholder image while it is Cleared, otherwise a neutral gray box. */
	public static function placeholder() {
		if ( null !== self::$ph ) {
			return self::$ph;
		}
		$pid = (int) Permitly_Settings::get( 'placeholder_id' );
		if ( $pid && wp_attachment_is_image( $pid ) && 'cleared' === Permitly_Status::get( $pid ) ) {
			$url = wp_get_attachment_image_url( $pid, 'large' );
			if ( $url ) {
				self::$ph = $url;
				return $url;
			}
		}
		$t        = esc_html( Permitly_Settings::get( 'placeholder_text' ) );
		$svg      = '<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" viewBox="0 0 800 600"><rect width="800" height="600" fill="#eef0ef"/><g fill="none" stroke="#a3acaa" stroke-width="10" stroke-linecap="round" stroke-linejoin="round" transform="translate(340 220)"><rect x="0" y="20" width="120" height="90" rx="14"/><circle cx="60" cy="65" r="24"/><path d="M38 20l10-16h24l10 16"/></g><text x="400" y="390" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="30" fill="#5f6b68">' . $t . '</text></svg>';
		self::$ph = 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- data URI.
		return self::$ph;
	}

	/**
	 * Pro: a cleared stand-in chosen for this hidden photo (this page first, then everywhere).
	 * A stand-in is used only while it is itself Cleared, so a later revocation can never let it through.
	 */
	public static function standin( $id ) {
		$sid = (int) apply_filters( 'permitly_standin_for', 0, $id, (int) get_queried_object_id() );
		if ( ! $sid || $sid === $id || ! wp_attachment_is_image( $sid ) || 'cleared' !== Permitly_Status::get( $sid ) ) {
			return 0;
		}
		return $sid;
	}

	/** Build the stand-in <img>, keeping the original's size class and layout classes. */
	private static function standin_tag( $tag, $id, $sid ) {
		$size = preg_match( '/\bsize-([a-z0-9_-]+)/i', $tag, $sm ) ? $sm[1] : 'large';
		if ( 'full' !== $size && ! has_image_size( $size ) && ! in_array( $size, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
			$size = 'large';
		}
		$class = preg_match( '/\sclass=(["\'])(.*?)\1/i', $tag, $cm ) ? $cm[2] : '';
		$class = trim( preg_replace( '/\bwp-image-\d+\b/', '', $class ) . ' wp-image-' . $sid );
		$attr  = array( 'class' => $class );
		if ( self::$editor ) {
			$attr['data-permitly-standin'] = (string) $id;
		}
		$new = wp_get_attachment_image( $sid, $size, false, $attr );
		if ( ! $new ) {
			return $tag;
		}
		// Keep the layout the page asked for: the original's width and height, when it set them.
		$set = 0;
		foreach ( array( 'width', 'height' ) as $dim ) {
			if ( preg_match( '/\s' . $dim . '=(["\']?)(\d+)\1/i', $tag, $dm ) ) {
				$new = preg_match( '/\s' . $dim . '=/i', $new ) ? preg_replace( '/\s' . $dim . '=(["\']?)\d+\1/i', ' ' . $dim . '="' . $dm[2] . '"', $new, 1 ) : str_replace( '<img', '<img ' . $dim . '="' . $dm[2] . '"', $new );
				$set++;
			}
		}
		if ( 2 === $set ) {
			$new = str_replace( '<img', '<img style="object-fit:cover"', $new );
		}
		return $new;
	}

	/** Find the attachment behind an <img> tag. */
	public static function id_for_tag( $tag ) {
		if ( preg_match( '/wp-image-(\d+)/', $tag, $m ) ) {
			return (int) $m[1];
		}
		if ( preg_match( '/data-(?:id|attachment-id)=["\'](\d+)["\']/', $tag, $m ) ) {
			return (int) $m[1];
		}
		if ( preg_match( '/\ssrc=["\']([^"\']+)["\']/', $tag, $m ) ) {
			return Permitly_Usage::id_for_url( $m[1] );
		}
		return 0;
	}

	/** Is this image allowed on the page? Cleared always is; "Needs review" is too while the site is in transition. */
	public static function allowed( $id ) {
		if ( ! $id || ! permitly_is_tracked( $id ) ) {
			return true;
		}
		$s = Permitly_Status::get( $id );
		if ( 'cleared' === $s || ( 'review' === $s && 'confirmed' === Permitly_Settings::get( 'hide_level' ) ) ) {
			return true;
		}
		// Circuit breaker: images that were newly about to hide for review or scope reasons stay up until
		// an admin confirms. Revoked and Blocked images are always hidden, even while paused.
		if ( in_array( $s, array( 'review', 'scope' ), true ) ) {
			$hold = (array) get_option( 'permitly_breaker_hold', array() );
			return isset( $hold[ (int) $id ] );
		}
		return false;
	}

	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		$html = preg_replace_callback( '/<img\b[^>]*>/i', array( __CLASS__, 'img' ), $html );
		$html = preg_replace_callback( '#<video\b[^>]*>.*?</video>#is', array( __CLASS__, 'video' ), $html );
		$html = preg_replace_callback( '#<iframe\b[^>]*\bsrc=(["\'])([^"\']+)\1[^>]*>\s*</iframe>#is', array( __CLASS__, 'embed' ), $html );
		if ( ! self::$preview ) {
			$html = preg_replace_callback( '/<meta\s+(?:property|name)=["\'](?:og:image|twitter:image)["\'][^>]*>/i', array( __CLASS__, 'meta' ), $html );
		}
		$html = self::other_refs( $html );
		if ( ! self::$preview && false !== strpos( $html, 'data-permitly-ph="1"' ) ) {
			$html = self::drop_captions( $html );
		}
		if ( self::$preview ) {
			$more  = self::$other ? ', plus ' . (int) self::$other . ' background or linked image(s)' : '';
			$more .= self::$swapped ? '. ' . (int) self::$swapped . ' would show a cleared stand-in' : '';
			$bar  = '<div style="position:fixed;left:12px;bottom:12px;right:12px;max-width:520px;z-index:99999;background:#0f1c17;color:#fff;font:600 15px/1.3 sans-serif;padding:10px 14px;border-radius:12px">Permitly preview: ' . (int) self::$hidden . ' image(s) would be hidden' . $more . '</div>';
			$html = str_ireplace( '</body>', $bar . '</body>', $html );
		}
		return $html;
	}

	/** Address of this page with the logged-in preview turned on (it carries the viewer's nonce). */
	public static function preview_url( $url ) {
		return add_query_arg(
			array(
				'permitly_preview' => 1,
				'_permitly_view'   => wp_create_nonce( 'permitly_view' ),
			),
			$url
		);
	}

	/** A staff member opened the preview link: the flag, the capability and their own nonce all check out. */
	public static function preview_requested() {
		if ( ! current_user_can( 'upload_files' ) || ! isset( $_GET['permitly_preview'], $_GET['_permitly_view'] ) ) {
			return false;
		}
		return (bool) wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_permitly_view'] ) ), 'permitly_view' );
	}

	/** Toolbar link on the site, for staff while Permitly only watches: see which images would hide on this page. */
	public static function toolbar( $bar ) {
		if ( is_admin() || ! is_object( $bar ) || ! current_user_can( 'upload_files' ) || Permitly_Settings::is_enforcing() || ! Permitly_Settings::is_on() ) {
			return;
		}
		$here = is_singular() ? (string) get_permalink() : home_url( '/' );
		$bar->add_node(
			array(
				'id'    => 'permitly-preview',
				'title' => self::$preview ? 'Permitly preview: on' : 'Preview Permitly',
				'href'  => self::$preview ? remove_query_arg( array( 'permitly_preview', '_permitly_view' ), $here ) : self::preview_url( $here ),
			)
		);
	}

	/** The dashed outline on images that would hide, on a logged-in preview (Preview Permitly in the toolbar) only. */
	public static function preview_style() {
		if ( ! self::$preview ) {
			return;
		}
		wp_register_style( 'permitly-preview', false, array(), PERMITLY_VERSION );
		wp_enqueue_style( 'permitly-preview' );
		wp_add_inline_style( 'permitly-preview', '.permitly-would-hide{outline:4px dashed #0f1c17!important;outline-offset:-4px;opacity:.55}' );
	}

	public static function img( $m ) {
		$tag = $m[0];
		$id  = self::id_for_tag( $tag );
		if ( self::allowed( $id ) ) {
			return $tag;
		}
		self::$seen[ $id ] = true;
		$status = Permitly_Status::get( $id );
		$sid    = self::standin( $id );
		if ( $sid ) {
			self::$swapped++;
			if ( self::$preview ) {
				return str_replace( '<img', '<img title="' . esc_attr( 'Permitly: ' . Permitly_Status::label( $status ) . ', a cleared stand-in shows instead' ) . '"', $tag );
			}
			return self::standin_tag( $tag, $id, $sid );
		}
		self::$hidden++;
		$mark = self::$editor ? ' data-permitly-id="' . (int) $id . '"' : '';
		if ( self::$preview ) {
			$tag = preg_replace( '/\sclass=(["\'])/', ' class=$1cg-would-hide ', $tag, 1, $n );
			if ( ! $n ) {
				$tag = str_replace( '<img', '<img class="permitly-would-hide"', $tag );
			}
			return str_replace( '<img', '<img' . $mark . ' title="' . esc_attr( 'Permitly: ' . Permitly_Status::label( $status ) ) . '"', $tag );
		}
		$tag = preg_replace( '/\s(?:srcset|sizes|data-src|data-srcset|data-lazy-src|data-lazy-srcset|loading|title|data-image-[a-z-]+|data-orig-[a-z-]+|data-medium-file|data-large-file|data-permalink|data-attachment-id|data-id|aria-describedby)=(["\']).*?\1/i', '', $tag );
		$tag = preg_replace( '/\ssrc=(["\']).*?\1/i', ' src="' . self::placeholder() . '"', $tag );
		$tag = preg_replace( '/\salt=(["\']).*?\1/i', '', $tag );
		// Only staff see why an image is hidden; visitors' HTML never says a family revoked.
		$why = self::$editor ? ' data-cg="' . esc_attr( $status ) . '"' : '';
		$tag = str_replace( '<img', '<img alt="' . esc_attr( Permitly_Settings::get( 'placeholder_text' ) ) . '" data-permitly-ph="1"' . $why . $mark, $tag );
		return $tag;
	}

	/** A video from the Media Library that is not cleared becomes the placeholder image. */
	public static function video( $m ) {
		$tag = $m[0];
		$id  = 0;
		if ( preg_match_all( '/\ssrc=(["\'])([^"\']+)\1/i', $tag, $srcs ) ) {
			foreach ( $srcs[2] as $src ) {
				$id = Permitly_Usage::id_for_url( html_entity_decode( $src ) );
				if ( $id ) {
					break;
				}
			}
		}
		if ( ! $id || self::allowed( $id ) ) {
			return $tag;
		}
		self::$seen[ $id ] = true;
		self::$hidden++;
		if ( self::$preview ) {
			return '<div class="permitly-would-hide" title="' . esc_attr( 'Permitly: ' . Permitly_Status::label( Permitly_Status::get( $id ) ) ) . '">' . $tag . '</div>';
		}
		$w = preg_match( '/\swidth=(["\']?)(\d+)\1/i', $tag, $wm ) ? ' width="' . (int) $wm[2] . '"' : '';
		$h = preg_match( '/\sheight=(["\']?)(\d+)\1/i', $tag, $hm ) ? ' height="' . (int) $hm[2] . '"' : '';
		$why = self::$editor ? ' data-cg="' . esc_attr( Permitly_Status::get( $id ) ) . '" data-permitly-id="' . (int) $id . '"' : '';
		return '<img src="' . self::placeholder() . '" alt="' . esc_attr( Permitly_Settings::get( 'placeholder_text' ) ) . '" data-permitly-ph="1"' . $w . $h . $why . ' style="max-width:100%;height:auto">';
	}

	/** YouTube or Vimeo videos that staff marked Hide (Pro, Cleanup > Embedded videos). */
	public static function embed( $m ) {
		$hide = (array) get_option( 'permitly_embeds_hidden', array() );
		if ( ! $hide || self::$preview ) {
			return $m[0];
		}
		$key = self::embed_key( html_entity_decode( $m[2] ) );
		if ( ! $key || ! isset( $hide[ $key ] ) ) {
			return $m[0];
		}
		self::$hidden++;
		return '<img src="' . self::placeholder() . '" alt="' . esc_attr( Permitly_Settings::get( 'placeholder_text' ) ) . '" data-permitly-ph="1" style="max-width:100%;height:auto;aspect-ratio:16/9;object-fit:cover">';
	}

	/** "youtube:ID" or "vimeo:ID" for any YouTube or Vimeo URL (watch, short, embed, player). */
	public static function embed_key( $url ) {
		if ( preg_match( '#(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,})#', $url, $m ) ) {
			return 'youtube:' . $m[1];
		}
		if ( preg_match( '#vimeo\.com/(?:video/|channels/[^/]+/|groups/[^/]+/videos/)?(\d{5,})#', $url, $m ) ) {
			return 'vimeo:' . $m[1];
		}
		return '';
	}

	/**
	 * Every other reference to a hidden image anywhere in the page: CSS background images
	 * (style attributes and <style> blocks), lightbox and download links, lazy-load data
	 * attributes, sliders and builder JSON. Each one is swapped for the placeholder.
	 * Backgrounds in separate stylesheet files cannot be changed here; the dashboard lists them.
	 */
	private static function other_refs( $html ) {
		$swap = array();
		foreach ( Permitly_Usage::upload_urls( $html ) as $url ) {
			$id = Permitly_Usage::id_for_url( $url );
			if ( self::allowed( $id ) ) {
				continue;
			}
			if ( ! isset( self::$seen[ $id ] ) ) {
				self::$seen[ $id ] = true;
				self::$other++;
			}
			$sid                                     = self::standin( $id );
			$to                                      = $sid ? (string) wp_get_attachment_url( $sid ) : self::placeholder();
			$swap[ $url ]                            = $to;
			$swap[ str_replace( '/', '\\/', $url ) ] = str_replace( '/', '\\/', $to );
		}
		if ( ! $swap || self::$preview ) {
			return $html;
		}
		uksort(
			$swap,
			function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);
		return strtr( $html, $swap );
	}

	/** A caption next to a hidden photo often names the child: remove captions in the same figure. */
	private static function drop_captions( $html ) {
		$cb = function ( $m ) {
			if ( false === strpos( $m[0], 'data-permitly-ph="1"' ) ) {
				return $m[0];
			}
			$out = preg_replace( '#<figcaption\b[^>]*>.*?</figcaption>#is', '', $m[0] );
			return preg_replace( '#<(p|div|dd)\b[^>]*class=(["\'])[^"\']*\b(?:wp-caption-text|gallery-caption)\b[^"\']*\2[^>]*>.*?</\1>#is', '', $out );
		};
		// Innermost <figure> (block editor) and classic .wp-caption / gallery items.
		$html = preg_replace_callback( '#<figure\b[^>]*>(?:(?!</?figure\b).)*</figure>#is', $cb, $html );
		$html = preg_replace_callback( '#<div\b[^>]*class=(["\'])[^"\']*\bwp-caption\b[^"\']*\1[^>]*>.*?</div>#is', $cb, $html );
		$html = preg_replace_callback( '#<dl\b[^>]*class=(["\'])[^"\']*\bgallery-item\b[^"\']*\1[^>]*>.*?</dl>#is', $cb, $html );
		return $html;
	}

	/* ---------- outside the page: REST API, oEmbed, sitemaps ---------- */

	/** Attachment ids a visitor must not see. */
	public static function hidden_ids() {
		static $ids = null;
		if ( null !== $ids ) {
			return $ids;
		}
		global $wpdb;
		$hide = array( 'blocked', 'scope', 'revoked' );
		if ( 'confirmed' !== Permitly_Settings::get( 'hide_level' ) ) {
			$hide[] = 'review';
		}
		$in  = implode( ',', array_fill( 0, count( $hide ), '%s' ) );
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_permitly_status' AND meta_value IN ($in)", $hide ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a list of %s placeholders.
		$ids = array_values( array_diff( $ids, array_keys( (array) get_option( 'permitly_breaker_hold', array() ) ) ) );
		return $ids;
	}

	/** /wp/v2/media lists: leave hidden images out. */
	public static function rest_media_query( $args, $request ) {
		if ( self::sitewide_for_visitor() ) {
			$hidden = self::hidden_ids();
			if ( $hidden ) {
				$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $hidden );
			}
		}
		return $args;
	}

	/** /wp/v2/media/123 for a hidden image: not found, the same as a missing image. */
	public static function rest_media_item( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || 'GET' !== $request->get_method() || ! preg_match( '#^/wp/v2/media/(\d+)$#', $request->get_route(), $m ) ) {
			return $response;
		}
		$id = (int) $m[1];
		if ( self::sitewide_for_visitor() && permitly_is_tracked( $id ) && ! self::allowed( $id ) ) {
			return new WP_Error( 'rest_post_invalid_id', 'Invalid post ID.', array( 'status' => 404 ) );
		}
		return $response;
	}

	/** Every other REST response (posts, pages, builders): swap hidden image tags and URLs inside it. */
	public static function rest_output( $result, $server, $request ) {
		if ( ! self::sitewide_for_visitor() || ! is_array( $result ) ) {
			return $result;
		}
		self::$editor  = false;
		self::$preview = false;
		array_walk_recursive(
			$result,
			function ( &$v ) {
				if ( is_string( $v ) && ( false !== strpos( $v, 'wp-image-' ) || Permitly_Usage::upload_urls( $v ) ) ) {
					$v = self::filter_html( $v );
				}
			}
		);
		return $result;
	}

	/** oEmbed cards for a page: drop a hidden thumbnail. */
	public static function oembed( $data, $post ) {
		if ( self::sitewide_for_visitor() && ! empty( $data['thumbnail_url'] ) && ! self::allowed( Permitly_Usage::id_for_url( $data['thumbnail_url'] ) ) ) {
			unset( $data['thumbnail_url'], $data['thumbnail_width'], $data['thumbnail_height'] );
		}
		return $data;
	}

	/** Yoast and Rank Math image sitemaps: leave hidden images out so search engines stop indexing them. */
	public static function sitemap_images( $images ) {
		if ( ! Permitly_Settings::is_enforcing() || 'site' !== Permitly_Settings::get( 'scope' ) || ! is_array( $images ) ) {
			return $images;
		}
		return array_values(
			array_filter(
				$images,
				function ( $img ) {
					$src = is_array( $img ) ? ( $img['src'] ?? '' ) : '';
					return ! $src || self::allowed( Permitly_Usage::id_for_url( $src ) );
				}
			)
		);
	}

	public static function meta( $m ) {
		if ( preg_match( '/content=["\']([^"\']+)["\']/', $m[0], $c ) ) {
			$id = Permitly_Usage::id_for_url( $c[1] );
			if ( ! self::allowed( $id ) ) {
				return '';
			}
		}
		return $m[0];
	}
}
