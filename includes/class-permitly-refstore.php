<?php
/**
 * Reference photo storage and cleanup (free core).
 *
 * The Pro event photo tools let parents add a reference photo of their child. Everything that keeps those photos
 * safe lives here, outside Pro, so it keeps working when a Pro license lapses or the free version replaces Pro:
 *   - deleting the photo when consent is declined, revoked, runs out or the record is deleted or merged;
 *   - the nightly expiry, retention and leftover clean-up;
 *   - removing the photos and their folder on uninstall (always), and the event tables and rosters (only with
 *     "Delete all consent data").
 * It only ever deletes files it created: names matching cgr-<32 hex>.jpg inside its own permitly-refphotos folder, files
 * still named in its photo table from 0.7.0 (until they are moved), its own probe files, and protection files it wrote
 * itself (they carry a marker line).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Features held for legal review. A build turns the hold on with PERMITLY_LEGAL_HOLD; while it is on, the feature reads as
 * off, its switch is replaced by a short note, and saving cannot turn it on. Feature names: reference_photos, minor_flag.
 */
function permitly_legal_hold( $feature ) {
	return (bool) apply_filters( 'permitly_legal_hold', defined( 'PERMITLY_LEGAL_HOLD' ) && PERMITLY_LEGAL_HOLD, $feature );
}

class Permitly_Refstore {

	const OPT    = 'permitly_photo_events';
	const DB_OPT = 'permitly_photo_events_db';
	const DB_VER = '3'; // 3: remove_req (a removal staff or a parent asked for, still to finish).
	const LEGACY = '/^[a-z0-9]{32}\.jpg$/'; // 0.7.0 names, stored straight in the base folder.
	const CRON   = 'permitly_photo_events_daily';
	const SUB    = 'permitly-refphotos';
	const MARK   = 'permitly-refphotos: written by the plugin';
	const FILE   = '/^cgr-[a-f0-9]{32}\.jpg$/';
	const PROBE  = '/^permitly-probe-[a-f0-9]{12}\.txt$/';
	const EXPO   = 'permitly_private_exposure'; // Last folder check: dir, state, time. Kept until a newer check replaces it.
	const LOCK   = 'permitly_refphoto_move_lock';
	const CHECK  = 'permitly_private_check_lock'; // One folder check at a time, so checks never delete each other's probe files.
	const CONFIRM = 'permitly_private_confirmed'; // An administrator's statement that the host blocks the folder: dir, user, time.
	const PENDING = 'permitly_refphoto_pending';  // Files still to delete: name => every folder it could be in. Changed only under PLOCK.
	const PLOCK   = 'permitly_refphoto_pending_lock';
	const EVM     = 'permitly_evm_';               // Attendance email recovery rows (permitly_evm_<token>) and sent markers (transient permitly_evm_sent_<token>).
	const LOSTC   = 'permitly_refphoto_lost';      // lost(), worked out in the daily run (and after changes), not on every screen.
	const RETIRE_AFTER = 604800;             // A folder missing continuously for 7 days may be retired by an administrator.
	const PUBLIC_NAMES = array( 'public_html', 'httpdocs', 'htdocs', 'wwwroot', 'html', 'public' );
	const WAIT   = 'permitly_refphoto_move_wait';
	const OPEN    = 'permitly_private_open_dirs';  // Folders a check found open: dir => time. Cleared only by blocked or outside.
	const SEEN    = 'permitly_private_folder_seen'; // The folder in use on the last request, to notice any change at once.
	const MISSING = 'permitly_private_missing';    // Folders seen missing: dir => first, last and number of checks in one unbroken streak.
	const STUCK   = 'permitly_refphoto_stuck';     // Photos that could not be deleted from a folder that is present: dir => since, files.
	const MADE    = 'permitly_refphoto_made';      // Photo folders that have existed: one that vanishes is never silently recreated.
	const GAP     = 93600;                   // 26 hours: a longer gap between two "missing" checks breaks the streak.
	const OLD     = 'permitly_refphoto_old_dirs';  // Earlier folders that may still hold photos; swept until empty.

	public static function init() {
		add_action( 'init', array( __CLASS__, 'remember_web_root' ), 1 );
		add_action( 'init', array( __CLASS__, 'watch_folder' ), 2 );
		add_action( 'permitly_youth_saved', array( __CLASS__, 'on_youth_saved' ) );
		add_action( 'permitly_youth_merged', array( __CLASS__, 'on_merged' ), 10, 2 );
		add_action( self::CRON, array( __CLASS__, 'daily' ) );
		// Registered in the free core so a queued attendance email still goes out if the Pro license lapses meanwhile.
		add_action( 'permitly_event_attend_mail', array( __CLASS__, 'attend_mail' ), 10, 4 );
		if ( self::installed() ) {
			self::maybe_install(); // An upgrade (for example 0.7.0 file names) is applied even while Pro is inactive.
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + 900, 'daily', self::CRON );
			}
		}
	}

	/* ---------- settings and tables ---------- */

	public static function defaults() {
		return array(
			'ref_on'   => 0,  // Reference photos on the consent form.
			'ref_days' => 0,  // 0 = keep for the consent term; otherwise delete this many days after it was added.
			'ev_on'    => 0,  // Events, rosters and photo sorting.
			'burst'    => 5,  // Seconds between photos that still count as one burst.
			'dir'      => '', // Absolute folder for reference photos. Empty = chosen automatically.
		);
	}

	public static function opt( $key = null ) {
		$o = get_option( self::OPT, array() );
		$o = array_merge( self::defaults(), is_array( $o ) ? $o : array() );
		if ( permitly_legal_hold( 'reference_photos' ) ) {
			$o['ref_on'] = 0;
		}
		return null === $key ? $o : ( $o[ $key ] ?? null );
	}

	public static function t( $name ) {
		return Permitly_DB::t( $name );
	}

	/** The event photo tables exist (Pro created them at some point). */
	public static function installed() {
		return (bool) get_option( self::DB_OPT );
	}

	public static function maybe_install() {
		$v = (string) get_option( self::DB_OPT );
		if ( self::DB_VER === $v ) {
			return;
		}
		if ( '' === $v ) {
			self::create_tables();
			update_option( self::DB_OPT, '1', false );
		} elseif ( ! get_transient( self::WAIT ) ) {
			self::create_tables(); // dbDelta adds what an older version lacks (3: remove_req). Retried hourly if refused.
		}
		// 0.7.0 file names. The version moves on only when every tracked photo has been moved.
		self::upgrade_files();
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 900, 'daily', self::CRON );
		}
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::t( 'refphoto' ) . " (
			youth_id bigint(20) unsigned NOT NULL,
			file varchar(80) NOT NULL DEFAULT '',
			source varchar(20) NOT NULL DEFAULT '',
			added_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			remove_req datetime DEFAULT NULL,
			PRIMARY KEY  (youth_id)
		) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'refphoto_views' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			youth_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			viewed_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY youth_id (youth_id)
		) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'events' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(160) NOT NULL DEFAULT '',
			program varchar(120) NOT NULL DEFAULT '',
			starts_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			ends_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			token varchar(40) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY token (token),
			KEY starts_at (starts_at)
		) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::t( 'event_youth' ) . " (
			event_id bigint(20) unsigned NOT NULL,
			youth_id bigint(20) unsigned NOT NULL,
			source varchar(20) NOT NULL DEFAULT '',
			added_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (event_id,youth_id),
			KEY youth_id (youth_id)
		) $c;"
		);
	}

	/**
	 * Move 0.7.0 photos, at most one request at a time. If any cannot be moved yet, try again in an hour (or in the
	 * daily run, which passes $now). Until then those files stay tracked under their old names, and delete, the daily
	 * run and uninstall still find them.
	 */
	public static function upgrade_files( $now = false ) {
		global $wpdb;
		if ( self::DB_VER === (string) get_option( self::DB_OPT ) ) {
			return 0;
		}
		if ( ! $now && get_transient( self::WAIT ) ) {
			return -1;
		}
		$tok = self::lock( self::LOCK, 5 * MINUTE_IN_SECONDS );
		if ( ! $tok ) {
			return -1;
		}
		try {
			$left = self::migrate_legacy();
			if ( 0 === $left && ! self::has_remove_req() ) {
				// The table could not be changed (for example, no ALTER privilege): stay on the old version, so the
				// change is tried again within the hour, and never promise a removal that cannot be marked.
				set_transient( self::WAIT, 1, HOUR_IN_SECONDS );
				permitly_log( 'refphoto_schema_pending', 'settings', 0, 'The reference photo table could not be updated (the remove_req column is missing); the site will try again.' );
				$left = -2;
			} elseif ( 0 === $left ) {
				update_option( self::DB_OPT, self::DB_VER, false );
				delete_transient( self::WAIT );
			} else {
				set_transient( self::WAIT, 1, HOUR_IN_SECONDS );
				permitly_log( 'refphoto_move_pending', 'settings', 0, sprintf( '%d reference photo(s) from 0.7.0 could not be moved yet; the site will try again.', $left ) );
			}
		} finally {
			self::unlock( self::LOCK, $tok );
		}
		return $left;
	}

	/** Does the photo table have the remove_req column (version 3)? */
	public static function has_remove_req() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::t( 'refphoto' ), 'remove_req' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A lock two requests cannot both take (one INSERT wins). It holds "time|token"; only the holder of the token can
	 * release it. A lock older than $ttl is treated as abandoned and cleared, and the caller tries again later.
	 */
	private static function lock( $name, $ttl ) {
		global $wpdb;
		$tok = bin2hex( random_bytes( 8 ) );
		$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, time() . '|' . $tok ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $got ) {
			return $tok;
		}
		$val = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$at  = (int) strtok( $val, '|' );
		if ( '' !== $val && $at < time() - $ttl ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $val ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return false;
	}

	/** Release a lock only if it is still ours (a lock cleared as stale may since belong to someone else). */
	private static function unlock( $name, $tok ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s", $name, '%|' . $wpdb->esc_like( (string) $tok ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * 0.7.0 kept photos straight in the base folder under 32-character names. Move each tracked one into the
	 * plugin's own subfolder under an owned name. Only files named in the photo table are touched, and each row is
	 * updated only if it still names the old file. Returns how many tracked 0.7.0 photos are still waiting.
	 */
	private static function migrate_legacy() {
		global $wpdb;
		if ( ! self::table_ok() ) {
			return 0;
		}
		$t    = self::t( 'refphoto' );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT youth_id, file FROM %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$left = 0;
		foreach ( $rows as $r ) {
			if ( ! preg_match( self::LEGACY, (string) $r->file ) ) {
				continue;
			}
			$old = self::legacy_path( $r->file );
			if ( '' === $old || ! is_file( $old ) ) {
				// The file is already gone: drop the row, but only if it still names that file.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE youth_id = %d AND file = %s', $t, $r->youth_id, $r->file ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			$d   = self::dir();
			$new = self::new_name();
			if ( '' === $d || ! @rename( $old, "$d/$new" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				++$left;
				continue;
			}
			$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET file = %s WHERE youth_id = %d AND file = %s', $t, $new, $r->youth_id, $r->file ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $done ) {
				wp_delete_file( "$d/$new" ); // The row changed meanwhile (photo replaced or removed): the moved copy is not needed.
			}
		}
		return $left;
	}

	/** Where a 0.7.0 photo still sits (the base folder), or '' when no folder was ever chosen. */
	private static function legacy_path( $file ) {
		$file = basename( (string) $file );
		$base = self::chosen_base();
		return ( '' !== $base && preg_match( self::LEGACY, $file ) ) ? "$base/$file" : '';
	}

	/* ---------- where photos live ---------- */

	public static function pantheon() {
		return defined( 'PANTHEON_ENVIRONMENT' );
	}

	/** The uploads folder, resolved at runtime. */
	public static function uploads_base() {
		$up = wp_upload_dir( null, false );
		return untrailingslashit( wp_normalize_path( (string) $up['basedir'] ) );
	}

	/** True when a path is inside the uploads folder. Photos are only ever written there. */
	public static function in_uploads( $path ) {
		$path = trailingslashit( untrailingslashit( wp_normalize_path( (string) $path ) ) );
		return '' !== trim( $path, '/' ) && 0 === strpos( $path, trailingslashit( self::uploads_base() ) );
	}

	/** A folder set with PERMITLY_PRIVATE_DIR or in Settings, used only when it is inside uploads. '' otherwise. */
	private static function set_base() {
		$set = ( defined( 'PERMITLY_PRIVATE_DIR' ) && '' !== (string) PERMITLY_PRIVATE_DIR ) ? (string) PERMITLY_PRIVATE_DIR : (string) self::opt( 'dir' );
		$set = untrailingslashit( wp_normalize_path( $set ) );
		return ( '' !== $set && self::in_uploads( $set ) ) ? $set : '';
	}

	/** The folder chosen for this site (before the plugin's own permitly-refphotos subfolder). Always inside uploads. */
	public static function base_dir() {
		$set = self::set_base();
		if ( '' !== $set ) {
			return $set;
		}
		$raw = ( defined( 'PERMITLY_PRIVATE_DIR' ) && '' !== (string) PERMITLY_PRIVATE_DIR ) ? (string) PERMITLY_PRIVATE_DIR : (string) self::opt( 'dir' );
		if ( '' !== $raw && is_dir( untrailingslashit( wp_normalize_path( $raw ) ) . '/' . self::SUB ) ) {
			self::keep_old( untrailingslashit( wp_normalize_path( $raw ) ) . '/' . self::SUB ); // Set outside uploads (before 0.7.27): its photos move in.
		}
		$auto = (string) get_option( 'permitly_private_dir_auto' );
		if ( '' !== $auto && ! self::in_uploads( $auto ) ) {
			if ( is_dir( untrailingslashit( wp_normalize_path( $auto ) ) . '/' . self::SUB ) ) {
				self::keep_old( untrailingslashit( wp_normalize_path( $auto ) ) . '/' . self::SUB );
			}
			$auto = ''; // An older default outside uploads: photos move into the uploads folder (sweep_old()).
		}
		if ( '' === $auto ) {
			if ( ! self::web_root() ) {
				return ''; // WP-CLI or a system cron: the web root is unknown, so the folder is chosen on a later web request.
			}
			$auto = self::pick_default();
			update_option( 'permitly_private_dir_auto', $auto, false ); // Decided once, so photos never end up split across folders.
		}
		return $auto;
	}

	/** The folder already chosen (constant, Settings or the saved default), without choosing one. */
	public static function chosen_base() {
		$set = self::set_base();
		if ( '' !== $set ) {
			return $set;
		}
		$auto = untrailingslashit( wp_normalize_path( (string) get_option( 'permitly_private_dir_auto' ) ) );
		return self::in_uploads( $auto ) ? $auto : '';
	}

	/** The web server's document root: this request's, or the one seen on the last web request. '' if never seen. */
	public static function web_root() {
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			return untrailingslashit( wp_normalize_path( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) );
		}
		return (string) get_option( 'permitly_web_root' );
	}

	/** Note the document root on web requests, so WP-CLI and system cron can judge folders too. */
	public static function remember_web_root() {
		if ( empty( $_SERVER['DOCUMENT_ROOT'] ) || ! self::installed() ) {
			return;
		}
		$r = untrailingslashit( wp_normalize_path( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) ) );
		if ( get_option( 'permitly_web_root' ) !== $r ) {
			update_option( 'permitly_web_root', $r, true );
		}
	}

	/**
	 * Any change of photo folder (Settings, PERMITLY_PRIVATE_DIR, a new default) clears the administrator's confirmation at
	 * once, so switching back to an earlier folder needs a fresh confirmation.
	 */
	public static function watch_folder() {
		if ( ! self::installed() ) {
			return;
		}
		$f    = self::folder();
		$seen = get_option( self::SEEN, null );
		if ( $seen === $f ) {
			return;
		}
		// Compare-and-set straight in the database: of several requests that notice the same change at once, only
		// the one whose write lands does the follow-up work (lost, confirmation, log). However the folder changed
		// (Settings, PERMITLY_PRIVATE_DIR, the saved default), the earlier one is listed for cleanup first.
		global $wpdb;
		// get_col, not get_var: get_var returns null for an empty value, which would look like no row at all (a new
		// site saves an empty folder first), and the claim below would then never land.
		$col = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SEEN ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$raw = $col ? (string) $col[0] : null;
		if ( null === $raw ) {
			$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", self::SEEN, $f ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$seen = null;
		} else {
			$seen = (string) $raw;
			if ( '' !== $seen && $seen !== $f ) {
				// The earlier folder goes on the cleanup list before the change is claimed, so a request that stops
				// right after the claim never leaves it unlisted. Several requests may list it; keep_old() adds it once.
				// It stays listed while it may still hold photos: it has photos in it, or it cannot be looked into and
				// photos are on record or waiting to be deleted.
				clearstatcache( true, $seen );
				$holds = is_dir( $seen ) ? (bool) array_filter( (array) glob( $seen . '/cgr-*.jpg' ), function ( $p ) {
					return 1 === preg_match( self::FILE, basename( $p ) );
				} ) : self::photos_on_record();
				if ( $holds ) {
					self::keep_old( $seen );
				}
			}
			$won  = $seen === $f ? 0 : $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $f, self::SEEN, $seen ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		wp_cache_delete( self::SEEN, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( ! $won ) {
			return; // Another request already handled this change.
		}
		if ( null !== $seen && '' !== $seen ) { // From no folder (a new site) to the first one is not a change.
			permitly_log( 'refphoto_folder_changed', 'settings', 0, 'The reference photo folder changed from ' . $seen . ' to ' . $f . '.' );
		}
		if ( null !== $seen && get_option( self::CONFIRM ) ) {
			self::unconfirm();
			permitly_log( 'refphoto_folder_unconfirmed', 'settings', 0, 'The photo folder changed, so the confirmation that the host blocks it was cleared.' );
		}
		if ( null !== $seen ) {
			self::lost( true ); // The notice shows the new folder's state at once, not a day later.
		}
	}

	private static function dir_name() {
		$name = get_option( 'permitly_private_dir_name' );
		if ( ! $name ) {
			$name = 'permitly-private-' . strtolower( wp_generate_password( 16, false, false ) );
			update_option( 'permitly_private_dir_name', $name, false );
		}
		return $name;
	}

	/**
	 * Default folder, always inside uploads (resolved with wp_upload_dir()):
	 *   - Pantheon: uploads/private, the same path on Dev, Test and Live, so one protected_web_paths entry in
	 *     pantheon.yml covers every environment.
	 *   - Otherwise uploads/permitly-private-<random>, locked against listing and direct access (protect()), with
	 *     random file names. The Settings card checks the lock works on this server.
	 */
	public static function pick_default() {
		$uploads = self::uploads_base();
		return self::pantheon() ? $uploads . '/private' : $uploads . '/' . self::dir_name();
	}

	/**
	 * True when a path is outside the WordPress folder, wp-content, uploads and the web server's document root
	 * (symlinks resolved). When the document root has never been seen (WP-CLI or system cron on a new site), nothing
	 * counts as outside.
	 */
	public static function outside_web( $path ) {
		$web = self::web_root();
		if ( '' === $web ) {
			return false;
		}
		$path  = untrailingslashit( wp_normalize_path( (string) $path ) );
		$forms = array( trailingslashit( $path ) );
		$real  = self::real( $path );
		if ( $real ) {
			$forms[] = trailingslashit( $real );
		}
		$up    = wp_upload_dir( null, false );
		$roots = array( $up['basedir'], dirname( get_theme_root() ), $web ); // uploads, the content folder, the document root.
		foreach ( $roots as $r ) {
			$r  = untrailingslashit( wp_normalize_path( (string) $r ) );
			$rs = array( trailingslashit( $r ) );
			$rr = self::real( $r );
			if ( $rr ) {
				$rs[] = trailingslashit( $rr );
			}
			foreach ( $forms as $f ) {
				foreach ( $rs as $x ) {
					if ( 0 === strpos( $f, $x ) ) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * Inside another public web folder? True when any folder above $path is named like a web root (public_html,
	 * httpdocs, htdocs, wwwroot, html, public) or holds a site's front page (index.php or index.html). This catches
	 * cPanel addon domains, where the folder above WordPress is the main domain's public folder.
	 */
	public static function public_parent( $path ) {
		$forms = array( untrailingslashit( wp_normalize_path( (string) $path ) ) );
		$real  = self::real( $forms[0] );
		if ( $real && $real !== $forms[0] ) {
			$forms[] = untrailingslashit( $real );
		}
		foreach ( $forms as $p ) {
			$p = dirname( $p );
			while ( '' !== $p && '/' !== $p && '.' !== $p && ! preg_match( '#^[A-Za-z]:/?$#', $p ) ) {
				if ( in_array( strtolower( basename( $p ) ), self::PUBLIC_NAMES, true ) ) {
					return true;
				}
				foreach ( array( 'index.php', 'index.html', 'index.htm' ) as $f ) {
					if ( file_exists( "$p/$f" ) ) {
						return true;
					}
				}
				$up = dirname( $p );
				if ( $up === $p ) {
					break;
				}
				$p = $up;
			}
		}
		return false;
	}

	/** Outside every known web folder and not inside another public folder: no web server can serve it. */
	public static function is_outside( $path ) {
		return self::outside_web( $path ) && ! self::public_parent( $path );
	}

	/** realpath() of a path, or of its nearest existing parent with the rest appended. */
	private static function real( $path ) {
		$tail = '';
		$p    = $path;
		while ( '' !== $p && '/' !== $p && ! file_exists( $p ) ) {
			$tail = '/' . basename( $p ) . $tail;
			$p    = dirname( $p );
		}
		$r = realpath( $p );
		return $r ? wp_normalize_path( $r ) . $tail : '';
	}

	/** Where the plugin's photo folder is (or will be), without creating it or choosing one. '' if none chosen yet. */
	public static function folder() {
		$base = self::chosen_base();
		return '' === $base ? '' : $base . '/' . self::SUB;
	}

	/** The plugin's own folder for photos. Created and locked on first use. Empty string if unusable. */
	public static function dir( $create = true ) {
		$base = $create ? self::base_dir() : self::chosen_base();
		if ( '' === $base ) {
			return '';
		}
		$d = $base . '/' . self::SUB;
		clearstatcache( true, $d );
		if ( ! is_dir( $d ) ) {
			if ( ! $create ) {
				return '';
			}
			if ( in_array( $d, (array) get_option( self::MADE, array() ), true ) && self::photos_on_record() ) {
				// This folder existed and has vanished (storage outage, host move) while photos are on record.
				// Recreating it empty would hide that they are missing, so it is left alone: the site keeps
				// checking for it, and an administrator can choose a new folder in Settings.
				self::folder_gone( $d );
				return '';
			}
			if ( ! wp_mkdir_p( $d ) ) {
				return '';
			}
		}
		if ( $create ) {
			self::protect( $d );
		}
		self::note_present( $d ); // Seen present (Settings page, saving a photo): any missing streak ends.
		$made = (array) get_option( self::MADE, array() );
		if ( ! in_array( $d, $made, true ) ) {
			$made[] = $d;
			update_option( self::MADE, $made, false );
		}
		return is_writable( $d ) ? $d : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Block listing and web access where the server honors it (Apache, LiteSpeed, IIS). Each file carries a marker. */
	private static function protect( $d ) {
		$m     = self::MARK;
		$files = array(
			'index.php'  => "<?php\n// $m\n",
			'.htaccess'  => "# $m\nOptions -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- $m -->\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $f => $body ) {
			if ( ! file_exists( "$d/$f" ) ) {
				file_put_contents( "$d/$f", $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	private static function ours( $file ) {
		return is_file( $file ) && false !== strpos( (string) file_get_contents( $file, false, null, 0, 300 ), self::MARK ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public static function new_name() {
		return 'cgr-' . bin2hex( random_bytes( 16 ) ) . '.jpg';
	}

	/** Folders that may hold photos: the current one first, then earlier ones still on the cleanup list. */
	public static function candidates() {
		$c = array_merge( array( self::folder() ), (array) get_option( self::OLD, array() ) );
		return array_values( array_unique( array_filter( array_map( 'strval', $c ) ) ) );
	}

	/** The missing-folder streaks, loaded once per request. Old (0.7.5) entries without a streak are dropped. */
	private static $missing = null;

	private static function missing_map() {
		if ( null === self::$missing ) {
			self::$missing = array();
			foreach ( (array) get_option( self::MISSING, array() ) as $f => $e ) {
				if ( is_array( $e ) && isset( $e['first'], $e['last'], $e['n'] ) && time() - (int) $e['last'] <= self::GAP ) {
					self::$missing[ $f ] = $e; // Older entries have expired: a streak needs checks no more than 26 hours apart.
				}
			}
		}
		return self::$missing;
	}

	private static function save_missing( $m ) {
		self::$missing = $m;
		if ( $m ) {
			update_option( self::MISSING, $m, false );
		} else {
			delete_option( self::MISSING );
		}
	}

	/** The folder was seen present: any missing streak for it ends here. */
	public static function note_present( $folder ) {
		$m = self::missing_map();
		if ( isset( $m[ $folder ] ) ) {
			unset( $m[ $folder ] );
			self::save_missing( $m );
		}
	}

	/** Look at every folder that may hold photos, so a folder that came back ends its missing streak. */
	public static function observe() {
		foreach ( self::candidates() as $c ) {
			clearstatcache( true, $c );
			if ( is_dir( $c ) ) {
				self::note_present( $c );
			}
		}
	}

	/**
	 * Has this folder been missing continuously for over an hour? Only when it was missing at two or more checks at
	 * least an hour apart, with no sighting in between and no gap over 26 hours between checks. Any sighting (here,
	 * in the daily run, a photo lookup or the Settings page) ends the streak, and a stale streak expires. Being gone
	 * never drops records: it only decides how a deletion waits (see remove()).
	 */
	public static function folder_gone( $folder ) {
		clearstatcache( true, $folder );
		if ( is_dir( $folder ) ) {
			self::note_present( $folder );
			return false;
		}
		$m   = self::missing_map();
		$now = time();
		if ( ! isset( $m[ $folder ] ) ) {
			$m[ $folder ] = array( 'first' => $now, 'last' => $now, 'n' => 1 );
			self::save_missing( $m );
			permitly_log( 'refphoto_folder_unreachable', 'settings', 0, 'The reference photo folder ' . $folder . ' cannot be found right now. Photos there are kept on their records; the site keeps checking.' );
			return false;
		}
		if ( $now - (int) $m[ $folder ]['last'] >= 5 * MINUTE_IN_SECONDS ) {
			// Looks within the same few minutes (one request, one daily run) count as one check.
			$m[ $folder ]['last'] = $now;
			$m[ $folder ]['n']    = (int) $m[ $folder ]['n'] + 1;
			self::save_missing( $m );
		}
		return $m[ $folder ]['n'] >= 2 && $now - (int) $m[ $folder ]['first'] >= HOUR_IN_SECONDS;
	}

	/** Full path of a tracked photo: where it is now (current folder, then earlier ones), else where it belongs. */
	public static function path( $file ) {
		$file = is_string( $file ) ? basename( $file ) : '';
		if ( preg_match( self::LEGACY, $file ) ) {
			return self::legacy_path( $file );
		}
		if ( ! preg_match( self::FILE, $file ) ) {
			return '';
		}
		foreach ( self::candidates() as $c ) {
			if ( is_file( "$c/$file" ) ) {
				self::note_present( $c );
				return "$c/$file";
			}
		}
		$f = self::folder(); // Not dir(): a missing or read-only folder must still resolve.
		return '' === $f ? '' : "$f/$file";
	}

	/**
	 * Why the last delete_file() could not finish, per folder: 'stuck' (present, but the file cannot be removed),
	 * 'away' (missing for now) or 'gone' (missing continuously for over an hour). Empty when it finished.
	 */
	public static $blocked = array();

	/**
	 * Delete a tracked photo from the folder that holds it. True when it was deleted, or when every folder that may
	 * hold it was reached and it is in none of them. A read-only folder holding it, or a folder that cannot be reached
	 * while the photo was found nowhere else, means "not deleted yet" (false); $blocked says why.
	 */
	public static function delete_file( $file, $extra = array() ) {
		self::$blocked = array();
		$name = is_string( $file ) ? basename( $file ) : '';
		if ( preg_match( self::LEGACY, $name ) ) {
			$p    = self::legacy_path( $name );
			$cand = '' === $p ? array() : array( dirname( $p ) );
		} elseif ( preg_match( self::FILE, $name ) ) {
			$cand = array_values( array_unique( array_merge( self::candidates(), array_map( 'strval', (array) $extra ) ) ) );
		} else {
			return true; // Not a name the plugin makes: nothing of ours to delete.
		}
		if ( ! $cand ) {
			return false;
		}
		// Each photo has one copy (names are random; moves are renames). Found and deleted in a folder the site can
		// reach: done, whatever other folders are doing. Not found anywhere reachable: any folder that cannot be
		// reached may hold it, so it is not deleted yet.
		$deleted = false;
		$away    = array();
		foreach ( $cand as $c ) {
			clearstatcache( true, $c );
			if ( is_dir( $c ) ) {
				self::note_present( $c );
				$p = "$c/$name";
				if ( ! is_file( $p ) ) {
					continue;
				}
				wp_delete_file( $p );
				clearstatcache( true, $p );
				if ( file_exists( $p ) ) {
					self::$blocked = array( $c => 'stuck' ); // Found, but it cannot be removed.
					self::mark_stuck( $c, $name );
					return false;
				}
				self::unstuck( $name );
				$deleted = true;
			} else {
				$away[] = $c;
			}
		}
		if ( $deleted ) {
			return true;
		}
		foreach ( $away as $c ) {
			self::$blocked[ $c ] = self::folder_gone( $c ) ? 'gone' : 'away';
		}
		return ! self::$blocked;
	}

	/**
	 * A photo that cannot be deleted from a folder that is present (read-only folder or file). Logged once per
	 * folder, not per photo or per day, and shown in the notice until the photos there are gone.
	 */
	private static function mark_stuck( $folder, $name ) {
		$st = (array) get_option( self::STUCK, array() );
		$new = ! isset( $st[ $folder ] );
		if ( $new ) {
			$st[ $folder ] = array( 'since' => time(), 'files' => array() );
		}
		if ( in_array( $name, (array) $st[ $folder ]['files'], true ) ) {
			return;
		}
		$st[ $folder ]['files'][] = $name;
		update_option( self::STUCK, $st, false );
		if ( $new ) {
			permitly_log( 'refphoto_folder_readonly', 'settings', 0, 'Reference photos cannot be deleted from ' . $folder . ' because the site cannot remove files there. They stay on their records until the host makes the folder writable; the daily run then finishes on its own.' );
		}
	}

	/** A stuck photo is gone at last (wherever it ended up); a folder with none left leaves the list, logged once. */
	private static function unstuck( $name ) {
		$st      = (array) get_option( self::STUCK, array() );
		$changed = false;
		foreach ( $st as $folder => $e ) {
			if ( ! in_array( $name, (array) $e['files'], true ) ) {
				continue;
			}
			$changed               = true;
			$st[ $folder ]['files'] = array_values( array_diff( (array) $e['files'], array( $name ) ) );
			if ( ! $st[ $folder ]['files'] ) {
				unset( $st[ $folder ] );
				permitly_log( 'refphoto_folder_writable', 'settings', 0, 'The reference photos waiting in ' . $folder . ' have now been deleted.' );
			}
		}
		if ( $changed ) {
			update_option( self::STUCK, $st, false );
		}
	}

	/** An administrator chose this folder on purpose: it may be created (again). */
	public static function allow_create( $folder ) {
		$made = (array) get_option( self::MADE, array() );
		if ( in_array( $folder, $made, true ) ) {
			update_option( self::MADE, array_values( array_diff( $made, array( $folder ) ) ), false );
		}
	}

	/** Any reference photo on a record, or waiting to be deleted? */
	private static function photos_on_record() {
		global $wpdb;
		if ( self::pending_names() ) {
			return true;
		}
		return self::table_ok() && (bool) $wpdb->get_var( 'SELECT 1 FROM ' . self::t( 'refphoto' ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
	}

	/** Folders where photos cannot be deleted right now: dir => number of photos still waiting there. */
	public static function stuck_counts() {
		$out = array();
		foreach ( (array) get_option( self::STUCK, array() ) as $d => $e ) {
			$n = 0;
			foreach ( (array) ( $e['files'] ?? array() ) as $f ) {
				$n += is_file( "$d/$f" ) ? 1 : 0;
			}
			if ( $n ) {
				$out[ $d ] = $n;
			}
		}
		return $out;
	}

	/**
	 * Records whose photo is in no folder the site can reach, and the folders it cannot find. Worked out in the daily
	 * run and after folder changes ($fresh), and read from that result elsewhere, so admin screens never check
	 * every file.
	 */
	public static function lost( $fresh = false ) {
		if ( ! $fresh ) {
			$c = get_option( self::LOSTC );
			return is_array( $c ) ? $c + array( 'n' => 0, 'folders' => array(), 'files' => array() ) : array( 'n' => 0, 'folders' => array(), 'files' => array() );
		}
		$res = self::lost_now();
		update_option( self::LOSTC, $res + array( 'at' => time() ), false );
		return $res;
	}

	private static function lost_now() {
		global $wpdb;
		$gone = array();
		foreach ( self::candidates() as $c ) {
			clearstatcache( true, $c );
			if ( ! is_dir( $c ) ) {
				$gone[] = $c;
			}
		}
		if ( ! $gone || ! self::table_ok() ) {
			return array( 'n' => 0, 'folders' => $gone, 'files' => array() );
		}
		$files = array();
		foreach ( (array) $wpdb->get_col( 'SELECT file FROM ' . self::t( 'refphoto' ) ) as $f ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			$p = self::path( $f );
			if ( '' === $p || ! is_file( $p ) ) {
				$files[] = $f;
			}
		}
		return array( 'n' => count( $files ), 'folders' => $gone, 'files' => $files );
	}

	/**
	 * The pending-deletes list: name => every folder the file could be in (the folders in use when it was queued,
	 * plus any added later). Read fresh from the database, never from the request cache, because another request
	 * may have changed it.
	 */
	private static function pending_get() {
		wp_cache_delete( self::PENDING, 'options' );
		$raw = get_option( self::PENDING, array() );
		$out = array();
		foreach ( (array) $raw as $k => $v ) {
			if ( is_int( $k ) && is_string( $v ) ) {
				$out[ $v ] = self::candidates(); // 0.7.6 format: a plain list of names.
			} elseif ( is_string( $k ) ) {
				$out[ $k ] = array_values( array_unique( array_map( 'strval', (array) $v ) ) );
			}
		}
		return $out;
	}

	/** Names of the files still waiting to be deleted. */
	public static function pending_names() {
		return array_keys( self::pending_get() );
	}

	/** Change the pending list under its lock, so two requests never lose each other's entries. */
	private static function pending_edit( $fn ) {
		$tok = false;
		for ( $i = 0; $i < 100 && ! $tok; $i++ ) { // Up to about 5 seconds.
			$tok = self::lock( self::PLOCK, MINUTE_IN_SECONDS );
			if ( ! $tok ) {
				usleep( 50000 );
			}
		}
		if ( ! $tok ) {
			return false; // Very unlikely; the caller's record stays as it is and the next run tries again.
		}
		try {
			$list = $fn( self::pending_get() );
			if ( $list ) {
				update_option( self::PENDING, $list, false );
			} else {
				delete_option( self::PENDING );
			}
		} finally {
			self::unlock( self::PLOCK, $tok );
		}
		return true;
	}

	/** Put a file on the pending-deletes list the daily run retries (and uninstall tries once more). */
	private static function queue_delete( $file ) {
		$name = basename( (string) $file );
		$here = self::candidates();
		return self::pending_edit(
			function ( $list ) use ( $name, $here ) {
				$list[ $name ] = array_values( array_unique( array_merge( $list[ $name ] ?? array(), $here ) ) );
				return $list;
			}
		);
	}

	/**
	 * Delete a file that is no longer on any record; if that fails, put it on the list the daily run retries. True
	 * only when the file is deleted or its pending entry is safely written. False means nothing tracks it yet, so
	 * the caller must keep it on its record.
	 */
	public static function discard( $file ) {
		if ( self::delete_file( $file ) ) {
			return true;
		}
		return self::queue_delete( $file ); // The folder's own log entry (read-only, or cannot be found) says why, once.
	}

	/**
	 * Retry the pending list. An entry clears only when its file was found and deleted, or when every folder it
	 * could be in was looked into and it is not there. A folder that cannot be found keeps it pending. Entries added
	 * by another request meanwhile are kept. Returns how many are still waiting.
	 */
	public static function retry_pending() {
		$done = array();
		foreach ( self::pending_get() as $name => $folders ) {
			if ( self::delete_file( $name, $folders ) ) {
				$done[] = $name;
			}
		}
		do_action( 'permitly_refphoto_pending_retried', $done ); // For tests: another request may change the list here.
		$left = 0;
		self::pending_edit(
			function ( $list ) use ( $done, &$left ) {
				foreach ( $done as $name ) {
					unset( $list[ $name ] );
				}
				$left = count( $list );
				return $list;
			}
		);
		return $left;
	}

	/** Earlier folders an administrator may retire: missing continuously for at least 7 days. dir => missing since. */
	public static function retirable() {
		$out = array();
		$m   = self::missing_map();
		foreach ( (array) get_option( self::OLD, array() ) as $o ) {
			clearstatcache( true, $o );
			if ( $o !== self::folder() && ! is_dir( $o ) && isset( $m[ $o ] ) && (int) $m[ $o ]['n'] >= 2 && time() - (int) $m[ $o ]['first'] >= self::RETIRE_AFTER ) {
				$out[ $o ] = (int) $m[ $o ]['first'];
			}
		}
		return $out;
	}

	/**
	 * An administrator retires a folder that has been gone for a long time. The site stops looking for it: photos
	 * waiting to be deleted only there are dropped from the list, and records whose photo was only there lose it.
	 * If the folder ever came back, the site would not delete what is in it, so this is logged in full.
	 */
	public static function retire( $folder, $user_id ) {
		global $wpdb;
		if ( ! isset( self::retirable()[ $folder ] ) ) {
			return false;
		}
		// First the pending list; only once that edit is written does the folder leave the cleanup list, so a refused
		// edit leaves everything as it was. An entry stays only while a folder it could be in holds the file, or is
		// missing without yet being confirmed gone; entries left with only retired or gone folders are cleared.
		$dropped = 0;
		$cands   = array_values( array_diff( self::candidates(), array( $folder ) ) );
		$ok      = self::pending_edit(
			function ( $list ) use ( $folder, $cands, &$dropped ) {
				foreach ( $list as $name => $folders ) {
					$rest = array_values( array_unique( array_merge( array_diff( $folders, array( $folder ) ), $cands ) ) );
					$keep = false;
					foreach ( $rest as $c ) {
						$keep = $keep || is_file( "$c/$name" ) || ( ! is_dir( $c ) && ! self::folder_gone( $c ) );
					}
					if ( $keep ) {
						$list[ $name ] = $rest;
					} else {
						unset( $list[ $name ] );
						++$dropped;
					}
				}
				return $list;
			}
		);
		if ( ! $ok ) {
			return false;
		}
		update_option( self::OLD, array_values( array_diff( (array) get_option( self::OLD, array() ), array( $folder ) ) ), false );
		$first = (int) ( self::missing_map()[ $folder ]['first'] ?? time() );
		$m     = self::missing_map();
		unset( $m[ $folder ] );
		self::save_missing( $m );
		self::allow_create( $folder );
		$rows = 0;
		if ( self::table_ok() ) {
			foreach ( (array) $wpdb->get_results( 'SELECT youth_id, file FROM ' . self::t( 'refphoto' ) ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
				$p = self::path( $r->file );
				if ( preg_match( self::FILE, (string) $r->file ) && ( '' === $p || ! is_file( $p ) ) ) {
					$still_away = false;
					foreach ( self::candidates() as $c ) {
						$still_away = $still_away || ! is_dir( $c );
					}
					if ( ! $still_away ) {
						$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE youth_id = %d AND file = %s', self::t( 'refphoto' ), $r->youth_id, $r->file ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						++$rows;
					}
				}
			}
		}
		$u = get_userdata( (int) $user_id );
		permitly_log( 'refphoto_folder_retired', 'settings', 0, sprintf( '%s retired the reference photo folder %s, missing since %s. %d pending deletion(s) that could no longer be finished (their file could only be in that folder, or in folders that are gone, or was not in any folder the site can reach) and %d record(s) whose photo was only there were let go. If that folder ever comes back, the site will not delete what is in it.', $u ? $u->display_name : 'An administrator', $folder, wp_date( 'Y-m-d', $first ), $dropped, $rows ) );
		self::lost( true );
		return array( 'pending' => $dropped, 'rows' => $rows );
	}

	/** Keep an earlier folder on the cleanup list (it may still hold photos the site cannot reach right now). */
	public static function keep_old( $folder ) {
		$l = (array) get_option( self::OLD, array() );
		if ( '' !== (string) $folder && ! in_array( $folder, $l, true ) ) {
			$l[] = (string) $folder;
			update_option( self::OLD, $l, false );
		}
	}

	/**
	 * Photo files a confirmation is still waiting on: in a confirmation link not yet used or expired, or in a held
	 * confirmation email (also one being sent). file name => true. The daily sweeps never delete these.
	 */
	public static function pending_files() {
		global $wpdb;
		$vals = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s ) AND option_value LIKE %s", $wpdb->esc_like( 'permitly_link_confirm_' ) . '%', $wpdb->esc_like( 'permitly_mailhold_' ) . '%', $wpdb->esc_like( 'permitly_mailsending_' ) . '%', '%' . $wpdb->esc_like( 'cgr-' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out  = array();
		foreach ( $vals as $v ) {
			if ( preg_match_all( '/cgr-[a-f0-9]{32}\.jpg/', (string) $v, $m ) ) {
				foreach ( $m[0] as $f ) {
					$out[ $f ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * Daily: each earlier folder on the cleanup list. Tracked photos move into the current folder when both can be
	 * written (an old copy of a photo already in the current folder is deleted); untracked ones go after 8 days,
	 * unless a confirmation is still waiting on them; once empty, the folder (the plugin's own files only) is
	 * removed and leaves the list. A folder that cannot be found stays on the list, however long it has been
	 * missing, so its photos are still handled if it comes back.
	 */
	public static function sweep_old() {
		global $wpdb;
		$list = (array) get_option( self::OLD, array() );
		if ( ! $list ) {
			return 0;
		}
		$cur  = self::dir();
		$keep = self::table_ok() ? array_flip( (array) $wpdb->get_col( 'SELECT file FROM ' . self::t( 'refphoto' ) ) ) : array(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$keep = $keep + self::pending_files();
		$left = array();
		foreach ( $list as $o ) {
			if ( $o === self::folder() ) {
				continue; // Switched back to it: it is the current folder again.
			}
			if ( ! is_dir( $o ) ) {
				self::folder_gone( $o ); // Keeps its streak up to date; it stays on the list either way.
				$left[] = $o;
				continue;
			}
			self::note_present( $o );
			foreach ( (array) glob( $o . '/cgr-*.jpg' ) as $p ) {
				$f = basename( $p );
				if ( ! preg_match( self::FILE, $f ) ) {
					continue;
				}
				if ( isset( $keep[ $f ] ) ) {
					if ( '' !== $cur && file_exists( "$cur/$f" ) ) {
						wp_delete_file( $p ); // Already in the current folder: the old copy goes.
					} elseif ( '' !== $cur ) {
						@rename( $p, "$cur/$f" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
					}
				} elseif ( filemtime( $p ) < time() - 8 * DAY_IN_SECONDS ) {
					wp_delete_file( $p );
				}
			}
			$rest = array_filter( (array) glob( $o . '/cgr-*.jpg' ), function ( $p ) {
				return 1 === preg_match( self::FILE, basename( $p ) );
			} );
			if ( ! $rest ) {
				self::empty_folder( $o );
			}
			if ( is_dir( $o ) ) {
				$left[] = $o; // Not empty yet, or read-only: try again tomorrow.
			}
		}
		if ( $left ) {
			update_option( self::OLD, array_values( $left ), false );
		} else {
			delete_option( self::OLD );
		}
		return count( $left );
	}

	/** Remove the plugin's own files from a photo folder (owned photos, probes, marked protection files), then the folder if empty. */
	private static function empty_folder( $d ) {
		foreach ( (array) glob( $d . '/cgr-*.jpg' ) as $f ) {
			if ( preg_match( self::FILE, basename( $f ) ) ) {
				wp_delete_file( $f );
			}
		}
		self::clear_probes( $d );
		foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $f ) {
			if ( self::ours( "$d/$f" ) ) {
				wp_delete_file( "$d/$f" );
			}
		}
		@rmdir( $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- only if empty.
	}

	/* ---------- records ---------- */

	public static function table_ok() {
		global $wpdb;
		return self::installed() && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::t( 'refphoto' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function get( $youth_id ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE youth_id = %d', self::t( 'refphoto' ), $youth_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete a child's photo and its record. False when the file could not be deleted yet; with $requested (staff
	 * or a parent asked for it), the record is marked "removal requested": the photo is no longer shown or used,
	 * and the daily run finishes the job.
	 */
	/** How the last remove() ended: 'deleted', 'deferred' (folder gone; deletion pending), 'requested' or 'failed'. */
	public static $outcome = '';

	public static function remove( $youth_id, $why = '', $requested = false ) {
		global $wpdb;
		self::$outcome = '';
		$r = self::get( $youth_id );
		if ( ! $r ) {
			return false;
		}
		$ok = self::remove_now( $r, $why );
		if ( $ok ) {
			return true;
		}
		self::$outcome = ! empty( $r->remove_req ) ? 'requested' : 'failed';
		if ( $requested && empty( $r->remove_req ) && self::has_remove_req() ) {
			$marked = $wpdb->update( self::t( 'refphoto' ), array( 'remove_req' => current_time( 'mysql' ) ), array( 'youth_id' => (int) $youth_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $marked ) {
				self::$outcome = 'requested'; // Only now is "no longer used" true.
				permitly_log( 'refphoto_remove_requested', 'youth', (int) $youth_id, 'Removal of the reference photo was asked for' . ( $why ? ' (' . sanitize_text_field( $why ) . ')' : '' ) . '. It is no longer shown; the daily run finishes deleting it.' );
			}
		}
		return false;
	}

	private static function remove_now( $r, $why ) {
		global $wpdb;
		$youth_id = (int) $r->youth_id;
		if ( ! self::delete_file( $r->file ) ) {
			$why_blocked = array_unique( array_values( self::$blocked ) );
			if ( array( 'gone' ) === $why_blocked && ! is_file( self::path( $r->file ) ) ) {
				// Every folder that could hold it has been missing for over an hour. The record lets go of the photo,
				// but its deletion stays pending: if the folder comes back, the daily run deletes the file there.
				if ( ! self::queue_delete( $r->file ) ) {
					return false; // The pending list could not be written: keep the record; the daily run retries.
				}
				$wpdb->delete( self::t( 'refphoto' ), array( 'youth_id' => (int) $youth_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::$outcome = 'deferred';
				permitly_log( 'refphoto_delete_deferred', 'youth', (int) $youth_id, 'The reference photo\'s folder cannot be found, so the photo could not be deleted yet. It is no longer on the record, and it will be deleted if the folder comes back' . ( $why ? ' (' . sanitize_text_field( $why ) . ')' : '' ) . '.' );
				return true;
			}
			// Read-only, or missing only for now: keep the record; the daily run tries again. The folder's own log
			// entry says why, once, rather than one entry per photo per day.
			return false;
		}
		$wpdb->delete( self::t( 'refphoto' ), array( 'youth_id' => (int) $youth_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		permitly_log( 'refphoto_deleted', 'youth', (int) $youth_id, 'Reference photo deleted' . ( $why ? ' (' . sanitize_text_field( $why ) . ')' : '' ) . '.' );
		self::$outcome = 'deleted';
		return true;
	}

	/* ---------- lifecycle (runs with or without Pro) ---------- */

	/** Any save or delete: photos stay only while the child has current consent. Deleted records leave rosters. */
	public static function on_youth_saved( $id ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		$y = Permitly_DB::get_youth( (int) $id, true );
		if ( ! $y ) {
			$wpdb->delete( self::t( 'event_youth' ), array( 'youth_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( ! self::get( $id ) ) {
			return;
		}
		if ( ! $y ) {
			self::remove( $id, 'record deleted', true ); // Hidden at once if it cannot be deleted yet.
		} elseif ( 'revoked' === $y->status ) {
			self::remove( $id, 'consent revoked', true ); // Hidden at once if it cannot be deleted yet.
		} elseif ( 'active' !== $y->status ) {
			self::remove( $id, 'consent declined', true ); // Hidden at once if it cannot be deleted yet.
		} elseif ( Permitly_Status::expired( $y ) ) {
			self::remove( $id, 'consent ended', true ); // Hidden at once if it cannot be deleted yet.
		}
	}

	/** Two records merged: the surviving record keeps the newer photo and every roster place. */
	public static function on_merged( $from, $into ) {
		global $wpdb;
		if ( ! self::installed() ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (event_id, youth_id, source, added_at) SELECT event_id, %d, source, added_at FROM %i WHERE youth_id = %d', self::t( 'event_youth' ), $into, self::t( 'event_youth' ), $from ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::t( 'event_youth' ), array( 'youth_id' => (int) $from ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$a = self::get( $from );
		if ( ! $a ) {
			return;
		}
		$b = self::get( $into );
		if ( $b && strtotime( $a->added_at ) >= strtotime( $b->added_at ) && ! self::discard( $b->file ) ) {
			$b = null; // The older photo could not be let go safely: keep it, and remove the merged-away one instead.
			self::remove( $from, 'merged into record #' . (int) $into, true );
		} elseif ( ! $b || strtotime( $a->added_at ) >= strtotime( $b->added_at ) ) {
			$wpdb->delete( self::t( 'refphoto' ), array( 'youth_id' => (int) $into ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( self::t( 'refphoto' ), array( 'youth_id' => (int) $into ), array( 'youth_id' => (int) $from ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		} else {
			self::remove( $from, 'merged into record #' . (int) $into, true );
		}
	}

	/** Nightly: consent that ran out, the retention period, leftover photos, old view records. */
	public static function daily() {
		global $wpdb;
		self::attend_recover();
		if ( ! self::table_ok() ) {
			return 0;
		}
		self::upgrade_files( true );
		self::retry_pending();
		self::observe(); // A folder that came back ends its missing streak before anything else looks at it.
		foreach ( (array) get_option( self::STUCK, array() ) as $d => $e ) {
			foreach ( (array) ( $e['files'] ?? array() ) as $f ) {
				if ( is_dir( $d ) && ! is_file( "$d/$f" ) ) {
					self::unstuck( $f ); // Removed or moved some other way (for example by the host).
				}
			}
		}
		self::sweep_old();
		$cur = self::folder();
		if ( '' !== $cur && ! is_dir( $cur ) ) {
			self::folder_gone( $cur ); // Keeps the streak current. Records are never dropped for a missing folder.
		}
		if ( self::opt( 'ref_on' ) ) {
			self::exposure( true ); // Re-check the folder daily, outside any parent's form submission.
		}
		$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . self::t( 'refphoto' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		$days = (int) self::opt( 'ref_days' );
		$gone = 0;
		foreach ( $rows as $r ) {
			$y = Permitly_DB::get_youth( (int) $r->youth_id, true );
			if ( ! empty( $r->remove_req ) ) {
				self::remove( (int) $r->youth_id, 'finishing a removal asked for earlier' ); // Retried until done.
				++$gone;
			} elseif ( ! $y || 'active' !== $y->status || Permitly_Status::expired( $y ) ) {
				self::on_youth_saved( (int) $r->youth_id );
				++$gone;
			} elseif ( $days > 0 && strtotime( $r->added_at ) < current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ) { // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
				self::remove( (int) $r->youth_id, 'retention period of ' . $days . ' days ended' );
				++$gone;
			}
		}
		// Photos that never got a record (a parent who did not confirm by email): gone after 8 days. Only the
		// plugin's own file names, only in its own folder. A photo a confirmation is still waiting on (a held email,
		// or a link not yet clicked or expired) stays, however long it waited.
		$d = self::dir( false );
		if ( '' !== $d ) {
			$keep = array_flip( (array) $wpdb->get_col( 'SELECT file FROM ' . self::t( 'refphoto' ) ) ) + self::pending_files(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			foreach ( (array) glob( $d . '/cgr-*.jpg' ) as $f ) {
				if ( preg_match( self::FILE, basename( $f ) ) && ! isset( $keep[ basename( $f ) ] ) && filemtime( $f ) < time() - 8 * DAY_IN_SECONDS ) {
					wp_delete_file( $f );
				}
			}
		}
		self::lost( true );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE viewed_at < %s', self::t( 'refphoto_views' ), gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - YEAR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DateTime.CurrentTimeTimestamp
		return $gone;
	}

	/**
	 * Uninstall. Always: the reference photos (tracked 0.7.0 names too), the plugin's own folder, probe and protection
	 * files, the photo tables and the folder settings, because nothing could protect, expire or delete those photos
	 * once the plugin is gone. Only with "Delete all consent data" ($all): the events, their rosters, the photo and
	 * event settings and the event tags on images.
	 */
	public static function uninstall( $all = false ) {
		global $wpdb;
		$base = self::chosen_base(); // Never choose (and create) a folder just to uninstall.
		$d    = '' !== $base ? $base . '/' . self::SUB : '';
		$have = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::t( 'refphoto' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $have && '' !== $base ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT file FROM %i', self::t( 'refphoto' ) ) ) as $f ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( preg_match( self::LEGACY, (string) $f ) && is_file( "$base/$f" ) ) {
					wp_delete_file( "$base/$f" );
				}
			}
		}
		self::retry_pending();
		// Anything that could not be deleted (a folder that cannot be found) is recorded, not lost silently.
		$missing = array();
		foreach ( (array) get_option( self::OLD, array() ) as $o ) {
			if ( ! is_dir( $o ) ) {
				$missing[] = $o;
			}
		}
		if ( '' !== $d && ! is_dir( $d ) && self::photos_on_record() ) {
			$missing[] = $d;
		}
		$waiting = self::pending_names();
		if ( $missing || $waiting ) {
			$note = sprintf( 'Uninstall: %d reference photo(s) could not be deleted, and %d folder(s) that may still hold photos could not be found: %s. Delete them by hand if they ever come back.', count( $waiting ), count( $missing ), $missing ? implode( ', ', array_unique( $missing ) ) : 'none' );
			permitly_log( 'refphoto_uninstall_left', 'settings', 0, $note );
		}
		foreach ( (array) get_option( self::OLD, array() ) as $o ) {
			if ( is_dir( $o ) && $o !== $d ) {
				self::empty_folder( $o );
			}
		}
		if ( '' !== $d && is_dir( $d ) ) {
			foreach ( (array) glob( $d . '/cgr-*.jpg' ) as $f ) {
				if ( preg_match( self::FILE, basename( $f ) ) ) {
					wp_delete_file( $f );
				}
			}
			self::clear_probes( $d );
			foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $f ) {
				if ( self::ours( "$d/$f" ) ) {
					wp_delete_file( "$d/$f" );
				}
			}
			@rmdir( $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- only if empty.
			if ( $base === (string) get_option( 'permitly_private_dir_auto' ) && 0 === strpos( basename( $base ), 'permitly-private-' ) ) {
				@rmdir( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- the plugin made it; only if empty.
			}
		}
		self::clear_probes( '' );
		foreach ( array( 'refphoto', 'refphoto_views' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::t( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		foreach ( array( self::DB_OPT, self::EXPO, self::LOCK, self::CHECK, self::CONFIRM, self::PENDING, self::OPEN, self::SEEN, self::MISSING, self::OLD, self::STUCK, self::MADE, self::PLOCK, self::LOSTC, 'permitly_private_dir_name', 'permitly_private_dir_auto', 'permitly_web_root' ) as $o ) {
			delete_option( $o );
		}
		delete_transient( self::EXPO );
		delete_transient( self::WAIT );
		wp_clear_scheduled_hook( self::CRON );
		wp_unschedule_hook( 'permitly_event_attend_mail' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::EVM ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $all ) {
			return;
		}
		foreach ( array( 'events', 'event_youth' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::t( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		delete_option( self::OPT );
		foreach ( array( '_permitly_event', '_permitly_event_how', '_permitly_taken' ) as $k ) {
			delete_post_meta_by_key( $k );
		}
	}

	/** Remove leftover probe files (the plugin's own names only) from the private folder or, with '', from uploads. */
	private static function clear_probes( $d ) {
		if ( '' === $d ) {
			$up = wp_upload_dir( null, false );
			$d  = untrailingslashit( (string) $up['basedir'] );
		}
		foreach ( (array) glob( $d . '/permitly-probe-*.txt' ) as $f ) {
			if ( preg_match( self::PROBE, basename( $f ) ) ) {
				wp_delete_file( $f );
			}
		}
	}

	/* ---------- can the folder be reached from the web? ---------- */

	/** Public address of a folder under the uploads folder, or ''. */
	public static function url_for( $d ) {
		$d    = untrailingslashit( wp_normalize_path( $d ) );
		$up   = wp_upload_dir( null, false );
		$base = untrailingslashit( wp_normalize_path( $up['basedir'] ) );
		if ( 0 === strpos( $d . '/', $base . '/' ) ) {
			return untrailingslashit( $up['baseurl'] ) . substr( $d, strlen( $base ) );
		}
		return '';
	}

	/**
	 * 'outside' (no web server can serve it), 'blocked' (a stranger's request was refused while a public file in
	 * uploads loaded fine), 'open' (a stranger can download from it) or 'unknown' (the site could not test itself,
	 * for example behind a site password or a firewall). Runs on the Settings card, on settings save and in the daily
	 * run, never during a parent's form submission. The answer is stored with its time and kept until a newer check
	 * replaces it, except that "unknown" never replaces "open". Only one check runs at a time.
	 */
	public static function exposure( $fresh = false ) {
		$d = self::dir();
		if ( '' === $d ) {
			return 'unknown';
		}
		if ( self::is_outside( $d ) ) {
			return 'outside';
		}
		$last = self::last( $d );
		if ( ! $fresh && $last && time() - $last['at'] < ( 'unknown' === $last['state'] ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS ) ) {
			return $last['state'];
		}
		$was_open = self::was_open( $d ) || ( $last && 'open' === $last['state'] );
		$tok      = self::lock( self::CHECK, MINUTE_IN_SECONDS );
		if ( ! $tok ) {
			// Another request is checking right now: report what is known, and never let that soften "open".
			return $was_open ? 'open' : ( $last ? $last['state'] : 'unknown' );
		}
		try {
			self::clear_probes( $d );
			self::clear_probes( '' );
			$url = self::url_for( $d );
			$res = '' === $url ? 'unknown' : self::probe( $d, $url );
			$open = (array) get_option( self::OPEN, array() );
			if ( 'blocked' === $res ) {
				unset( $open[ $d ] ); // Only a firm "blocked" (or "outside") ends "open".
			} elseif ( 'open' === $res ) {
				$open[ $d ] = time();
				if ( get_option( self::CONFIRM ) ) {
					self::unconfirm(); // An administrator's earlier confirmation is wrong: the folder serves files.
					permitly_log( 'refphoto_folder_unconfirmed', 'settings', 0, 'A check found the photo folder open, so the confirmation that the host blocks it was cleared.' );
				}
			} elseif ( $was_open ) {
				$res = 'open'; // A failed re-check proves nothing: the folder stays treated as public.
			}
			update_option( self::OPEN, $open, false );
			update_option(
				self::EXPO,
				array(
					'dir'   => $d,
					'state' => $res,
					'at'    => time(),
				),
				false
			);
		} finally {
			self::unlock( self::CHECK, $tok );
		}
		return $res;
	}

	/** Was this folder found open, with no firm "blocked" since? Kept per folder, so it survives folder switches. */
	public static function was_open( $d ) {
		return isset( ( (array) get_option( self::OPEN, array() ) )[ $d ] );
	}

	/** The stored check for this folder: array( dir, state, at ), or null when this folder was never checked. */
	private static function last( $d ) {
		$c = get_option( self::EXPO );
		return ( is_array( $c ) && ( $c['dir'] ?? '' ) === $d && isset( $c['state'], $c['at'] ) ) ? $c : null;
	}

	/** The last answer, without testing again: 'outside', 'blocked', 'open', 'unknown', or 'untested'. Never expires. */
	public static function exposure_cached() {
		$d = self::folder();
		if ( '' === $d ) {
			return 'untested';
		}
		if ( self::is_outside( $d ) ) {
			return 'outside';
		}
		if ( self::was_open( $d ) ) {
			return 'open';
		}
		$c = self::last( $d );
		return $c ? $c['state'] : 'untested';
	}

	/**
	 * May a parent's photo be saved now? Fail closed, from stored answers only (no web requests): yes when the
	 * folder is outside the web or was found blocked; when the site could not test itself, only after an
	 * administrator confirmed the host blocks it; never when it was found open.
	 */
	public static function can_save() {
		$s = self::exposure_cached();
		if ( 'outside' === $s || 'blocked' === $s ) {
			return true;
		}
		return ( 'unknown' === $s || 'untested' === $s ) && null !== self::confirmed();
	}

	/** The administrator's confirmation for the current folder, or null. A confirmation for another folder is cleared. */
	public static function confirmed() {
		$c = get_option( self::CONFIRM );
		if ( ! is_array( $c ) ) {
			return null;
		}
		$d = self::folder();
		if ( '' === $d || ( $c['dir'] ?? '' ) !== $d ) {
			if ( '' !== $d ) {
				delete_option( self::CONFIRM );
			}
			return null;
		}
		return $c;
	}

	public static function confirm( $user_id ) {
		$d = self::dir();
		if ( '' === $d || self::was_open( $d ) || 'open' === self::exposure_cached() ) {
			return false; // Never over a folder that was found open (until a check says blocked).
		}
		update_option(
			self::CONFIRM,
			array(
				'dir'  => $d,
				'user' => (int) $user_id,
				'at'   => time(),
			),
			false
		);
		permitly_log( 'refphoto_folder_confirmed', 'settings', 0, 'An administrator confirmed the host blocks web access to ' . $d . '.' );
		return true;
	}

	public static function unconfirm() {
		delete_option( self::CONFIRM );
	}

	/** Forget every stored check (tests, uninstall). Saving settings never calls this. */
	public static function forget_exposure() {
		delete_option( self::EXPO );
		delete_option( self::OPEN );
		delete_transient( self::EXPO );
	}

	/** Attendance confirmation email (Pro builds it). Registered here so it is never lost to a license change. */
	public static function attend_mail( $event_id, $youth_id, $lang = 'en', $key = '' ) {
		if ( ! (int) $youth_id || ! class_exists( 'Permitly_Pro_Events' ) ) {
			return false;
		}
		$key = (string) $key;
		if ( '' !== $key && get_transient( self::EVM . 'sent_' . $key ) ) {
			delete_option( self::EVM . $key );
			return true; // Already sent at the end of the parent's request: never a second confirmation.
		}
		$ok = Permitly_Pro_Events::attend_mail( (int) $event_id, (int) $youth_id, (string) $lang );
		if ( $ok && '' !== $key ) {
			self::mail_sent( $key );
		}
		return $ok;
	}

	/** An attendance email went out: mark it sent (a fallback for it then skips) and clear its recovery row. */
	public static function mail_sent( $key ) {
		$key = preg_replace( '/[^A-Za-z0-9]/', '', (string) $key );
		if ( '' === $key ) {
			return;
		}
		set_transient( self::EVM . 'sent_' . $key, 1, DAY_IN_SECONDS );
		delete_option( self::EVM . $key );
	}

	/**
	 * Daily: an attendance email whose shutdown send failed and whose fallback was lost (two requests writing the
	 * cron list at once can drop it) is sent now. Only matches from the last day; older rows are dropped and logged.
	 */
	public static function attend_recover() {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::EVM ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sent = 0;
		foreach ( (array) $rows as $name ) {
			$key = substr( $name, strlen( self::EVM ) );
			$r   = get_option( $name );
			if ( ! preg_match( '/^[A-Za-z0-9]{12}$/', $key ) || ! is_array( $r ) ) {
				continue;
			}
			$age = time() - (int) ( $r['at'] ?? 0 );
			if ( empty( $r['y'] ) || get_transient( self::EVM . 'sent_' . $key ) ) {
				delete_option( $name ); // A non-match (nothing to send), or already sent.
			} elseif ( $age > DAY_IN_SECONDS ) {
				delete_option( $name );
				permitly_log( 'event_attend_mail_dropped', 'event', (int) ( $r['e'] ?? 0 ), 'An attendance confirmation email could not be sent within a day and was dropped.' );
			} elseif ( $age >= 15 * MINUTE_IN_SECONDS ) { // Its scheduled fallback (10 minutes) has had its chance.
				$args = array( (int) $r['e'], (int) $r['y'], (string) $r['lang'], $key );
				if ( ! wp_next_scheduled( 'permitly_event_attend_mail', $args ) && self::attend_mail( ...$args ) ) {
					$sent++;
				}
			}
		}
		return $sent;
	}

	private static function probe( $d, $url ) {
		$up      = wp_upload_dir( null, false );
		$secret  = bin2hex( random_bytes( 12 ) );
		$name    = 'permitly-probe-' . bin2hex( random_bytes( 6 ) ) . '.txt';
		$private = "$d/$name";
		$public  = untrailingslashit( $up['basedir'] ) . '/' . $name;
		$wrote = @file_put_contents( $private, $secret ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! $wrote || (string) @file_get_contents( $private ) !== $secret ) { // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			if ( is_file( $private ) ) {
				wp_delete_file( $private );
			}
			return 'unknown'; // Without a probe file in the folder, a 404 would prove nothing.
		}
		$ok_pub = (bool) @file_put_contents( $public, $secret ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$args   = array(
			'timeout'     => 8,
			'sslverify'   => false,
			'redirection' => 0,
			'cookies'     => array(),
		);
		$priv = wp_remote_get( $url . '/' . $name, $args );
		$pub  = $ok_pub ? wp_remote_get( untrailingslashit( $up['baseurl'] ) . '/' . $name, $args ) : null;
		wp_delete_file( $private );
		if ( $ok_pub ) {
			wp_delete_file( $public );
		}
		if ( is_wp_error( $priv ) ) {
			return 'unknown';
		}
		$code = (int) wp_remote_retrieve_response_code( $priv );
		if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $priv ), $secret ) ) {
			return 'open';
		}
		// A refusal only proves something when a stranger can load an ordinary public file from the same site.
		$pub_ok = $pub && ! is_wp_error( $pub ) && 200 === (int) wp_remote_retrieve_response_code( $pub ) && false !== strpos( (string) wp_remote_retrieve_body( $pub ), $secret );
		if ( $pub_ok && in_array( $code, array( 403, 404, 410 ), true ) ) {
			return 'blocked';
		}
		return 'unknown';
	}

	/**
	 * Pantheon's fix. The default Pantheon folder is wp-content/uploads/private on every environment, so the entry is
	 * the same for Dev, Test and Live. For any other folder, set PERMITLY_PRIVATE_DIR to a fixed path and protect that.
	 */
	private static function pantheon_hint( $path ) {
		if ( ! self::pantheon() || '' === $path ) {
			return '';
		}
		$up    = wp_upload_dir( null, false );
		$fixed = untrailingslashit( (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ) ) . '/private';
		$entry = 0 === strpos( trailingslashit( $path ), $fixed . '/' ) ? $fixed : untrailingslashit( $path );
		$h     = '<p>Pantheon: add to <code>pantheon.yml</code> and deploy: <code>protected_web_paths:</code> then <code>  - ' . esc_html( $entry ) . '</code>. This path is the same on Dev, Test and Live.</p>';
		if ( $fixed !== $entry ) {
			$h .= '<p>This folder was chosen by a setting, so its name may differ between environments. Set <code>PERMITLY_PRIVATE_DIR</code> in wp-config.php to the same folder on every environment, then protect that path.</p>';
		}
		return $h;
	}

	/** What to tell an administrator about the folder, with the exact fix when it is open or untested. */
	public static function exposure_message( $state, $d = null ) {
		$d    = null === $d ? self::dir() : $d;
		$url  = self::url_for( $d );
		$path = $url ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		$rule = $path ? '<p>Nginx (most managed hosts): <code>location ^~ ' . esc_html( trailingslashit( $path ) ) . ' { deny all; }</code></p>' : '';
		$pan  = self::pantheon_hint( $path );
		switch ( $state ) {
			case 'outside':
				return '<p><span class="permitly-chip permitly-cleared">Protected</span> Reference photos are kept outside the website\'s public folder, where the web server cannot serve them.</p>';
			case 'blocked':
				return '<p><span class="permitly-chip permitly-cleared">Protected</span> The site checked that the private folder cannot be opened from the web.</p>';
			case 'open':
				return '<div class="permitly-warn"><p><b>Your host serves this folder to the public, so new reference photos are not being saved.</b> Ask your host to block it, or choose a folder outside the public web folder in the field above. Folder: <code>' . esc_html( $d ) . '</code></p>' . $rule . $pan . '</div>';
			default:
				$hint = '' === $url ? ' This folder has no web address the site can work out (for example, it sits inside another site\'s public folder), so it cannot test it.' : '';
				return '<div class="permitly-help"><p><b>The site could not test whether this folder is private</b> (for example, the site is behind a password or a firewall).' . $hint . ' New reference photos are not saved until the folder is confirmed private. Make sure it cannot be opened from the web: <code>' . esc_html( $d ) . '</code></p>' . $rule . $pan . '</div>';
		}
	}
}
