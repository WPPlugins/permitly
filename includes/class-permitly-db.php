<?php
/**
 * Database tables and data access.
 *
 * Tables (all private, admin-only):
 *   permitly_youth  one consent record per child (minimal data: registration ID and initials)
 *   permitly_links  which children are tagged in which image
 *   permitly_log    audit trail
 *   permitly_history every version of every consent record, never edited (evidence of what a parent agreed to)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_DB {

	const USES = array( 'website', 'social', 'email', 'print', 'video' );

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'permitly_' . $name;
	}

	public static function activate() {
		self::migrate_prefix(); // Before install(), so a reactivated old site keeps its tables instead of getting new empty ones.
		self::install();
		Permitly_Settings::ensure_defaults();
		Permitly_Cron::schedule();
		Permitly_Usage::rebuild();
		Permitly_Status::refresh_all();
		permitly_log( 'plugin_activated', 'plugin', 0, 'Mode: ' . Permitly_Settings::get( 'mode' ) . ', scope: ' . Permitly_Settings::get( 'scope' ) );
	}

	/**
	 * 0.7.27 renamed every stored name from the old cg_ prefix to permitly_ (WordPress.org asks for a prefix of four or
	 * more characters). A site that ran 0.7.26 or earlier keeps all of its data: tables, options, transients, post and
	 * user meta, scheduled events and the quote shortcode in content are carried over once, then a flag stops the check.
	 */
	/** Stored names used before 0.7.27 (options, transients, post and user meta, cron hooks). Only these are renamed. */
	const OLD_NAMES = array(
		'_cg_batch_at', '_cg_batch_user', '_cg_demo', '_cg_elementor_before', '_cg_event', '_cg_event_how', '_cg_filehash',
		'_cg_license', '_cg_location', '_cg_minor', '_cg_offsite', '_cg_page_reviewed', '_cg_parents', '_cg_people',
		'_cg_people_m', '_cg_program', '_cg_ref', '_cg_review_first', '_cg_skip', '_cg_sorted', '_cg_source',
		'_cg_standin', '_cg_standins', '_cg_status', '_cg_taken', '_cg_test', 'cg_0710_swept', 'cg_ack', 'cg_admin_tabs',
		'cg_after_head', 'cg_anchor', 'cg_audit', 'cg_breaker_hold', 'cg_breaker_snapshot', 'cg_cap_over_since',
		'cg_cleared', 'cg_confirm', 'cg_consent_term_fields', 'cg_db_upgrading', 'cg_db_version', 'cg_decide_order',
		'cg_demo', 'cg_dims', 'cg_dir', 'cg_embeds_hidden', 'cg_embeds_ok', 'cg_embeds_scan', 'cg_err', 'cg_ev_attend',
		'cg_ev_done', 'cg_ev_who', 'cg_event', 'cg_event_attend_mail', 'cg_export', 'cg_fail', 'cg_for', 'cg_form',
		'cg_form_applied', 'cg_form_before', 'cg_form_data', 'cg_form_fields', 'cg_form_langs', 'cg_form_missing',
		'cg_form_override', 'cg_form_save_failed', 'cg_frame_kid_html', 'cg_frame_kids', 'cg_guardian_email',
		'cg_guardian_name', 'cg_head', 'cg_hub', 'cg_hub_after', 'cg_hub_sync', 'cg_import', 'cg_initials',
		'cg_is_tracked', 'cg_lang', 'cg_lang_ai', 'cg_lang_edit', 'cg_lang_en_changed', 'cg_lang_overrides',
		'cg_lang_reviewed', 'cg_lang_src', 'cg_langs', 'cg_lapse_flags', 'cg_last_check', 'cg_legal_hold', 'cg_lib',
		'cg_license', 'cg_lists_rev', 'cg_live_roster', 'cg_location', 'cg_log', 'cg_mem', 'cg_meta', 'cg_minor', 'cg_msg',
		'cg_nightly_check', 'cg_offsite', 'cg_offsite_present', 'cg_open', 'cg_page_is_private', 'cg_parents', 'cg_people',
		'cg_people_cron', 'cg_people_quota', 'cg_photo_events', 'cg_photo_events_daily', 'cg_photo_events_db', 'cg_post',
		'cg_preview', 'cg_private_check_lock', 'cg_private_confirmed', 'cg_private_dir_auto', 'cg_private_dir_name',
		'cg_private_exposure', 'cg_private_folder_seen', 'cg_private_missing', 'cg_private_open_dirs', 'cg_program',
		'cg_program_sig', 'cg_proxy_headers_seen', 'cg_proxy_notice_done', 'cg_purge_all', 'cg_purge_post',
		'cg_qr_sign_accent', 'cg_qr_sign_color', 'cg_qr_sign_logo', 'cg_qr_sign_lowc', 'cg_qsort', 'cg_quote',
		'cg_ref_cam', 'cg_ref_do', 'cg_ref_done', 'cg_ref_kept', 'cg_ref_manage', 'cg_ref_photo', 'cg_refphoto',
		'cg_refphoto_allow_local_file', 'cg_refphoto_img', 'cg_refphoto_lost', 'cg_refphoto_made', 'cg_refphoto_move_lock',
		'cg_refphoto_move_wait', 'cg_refphoto_old_dirs', 'cg_refphoto_pending', 'cg_refphoto_pending_lock',
		'cg_refphoto_pending_retried', 'cg_refphoto_stuck', 'cg_reg_id', 'cg_registry_adds', 'cg_registry_notice',
		'cg_registry_signed_extra', 'cg_registry_tools', 'cg_renew', 'cg_renew_daily', 'cg_renew_mail_failed',
		'cg_renew_sent', 'cg_review_card_extra', 'cg_review_card_select', 'cg_review_groups', 'cg_review_query_args',
		'cg_review_toolbar', 'cg_revocation_card', 'cg_revocation_summary', 'cg_revocations_extra', 'cg_sample_csv',
		'cg_sent', 'cg_settings', 'cg_settings_after', 'cg_settings_cards', 'cg_settings_form', 'cg_settings_form_cards',
		'cg_size', 'cg_sort_cursor', 'cg_source', 'cg_standin_for', 'cg_status', 'cg_status_changed', 'cg_swap_ui',
		'cg_tasks', 'cg_terms_ack', 'cg_test', 'cg_test_nonce', 'cg_translate', 'cg_translate_auto',
		'cg_translate_identity', 'cg_translate_quota', 'cg_translate_quota_checked', 'cg_translate_run',
		'cg_translate_step', 'cg_type', 'cg_unconfirmed', 'cg_uninstall_cleanup', 'cg_unm', 'cg_unmatched',
		'cg_unmatched_budget', 'cg_unmatched_mark_budget', 'cg_unmatched_marks', 'cg_url_map', 'cg_usage_global',
		'cg_usage_index', 'cg_uses_withdrawn', 'cg_web_root', 'cg_write', 'cg_x7q', 'cg_year', 'cg_youth',
		'cg_youth_deleted', 'cg_youth_locked', 'cg_youth_merged', 'cg_youth_present', 'cg_youth_revoked', 'cg_youth_saved',
		'cg_youth_tools', 'cgp_active', 'cgp_backfill', 'cgp_db', 'cgp_standin',
	);

	/** Old name prefixes followed by an id or a key (one option or transient per item). */
	const OLD_PREFIXES = array(
		'cg_evm_', 'cg_flood_', 'cg_forms_h_', 'cg_link_', 'cg_link_confirm_', 'cg_mailhold_', 'cg_mailsending_',
		'cg_notice_', 'cg_pend_', 'cg_pending_', 'cg_qs_undo_', 'cg_refkept_', 'cg_renew_', 'cg_savefail_', 'cg_test_',
		'cg_use_', 'cgp_',
	);

	/** Old table names, without the site prefix. */
	const OLD_TABLES = array( 'cg_youth', 'cg_links', 'cg_tasks', 'cg_log', 'cg_history', 'cg_events', 'cg_event_youth', 'cg_refphoto', 'cg_refphoto_views' );

	/** True for a stored name Permitly used before 0.7.27. */
	public static function is_old_name( $name ) {
		$name = (string) $name;
		if ( in_array( $name, self::OLD_NAMES, true ) ) {
			return true;
		}
		foreach ( self::OLD_PREFIXES as $p ) {
			if ( 0 === strpos( $name, $p ) && strlen( $name ) > strlen( $p ) ) {
				return true;
			}
		}
		return false;
	}

	/** The 0.7.27 name for an old one: cgp_x becomes permitly_pro_x, cg_x becomes permitly_x (a leading _ is kept). */
	public static function new_name( $name ) {
		return (string) preg_replace( array( '/^(_?)cgp_/', '/^(_?)cg_/' ), array( '$1permitly_pro_', '$1permitly_' ), (string) $name );
	}

	/** Copies a table under a new name with every row, and drops the old one only when both hold the same rows. */
	private static function copy_table( $old, $new ) {
		global $wpdb;
		$c = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $old ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( empty( $c[1] ) ) {
			return;
		}
		$sql = preg_replace( '/^CREATE TABLE `?' . preg_quote( $old, '/' ) . '`?/', 'CREATE TABLE `' . $new . '`', (string) $c[1], 1, $n );
		if ( 1 !== $n || false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the table's own definition, renamed.
			return;
		}
		$cols = array_map( 'esc_sql', (array) $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $new ), 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $cols ) {
			return;
		}
		$list = '`' . implode( '`, `', $cols ) . '`';
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i ( $list ) SELECT $list FROM %i", $new, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column names read from the table itself.
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new ) ) === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $old ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}

	public static function migrate_prefix() {
		global $wpdb;
		if ( get_option( 'permitly_prefix_migrated' ) ) {
			return;
		}
		$old_version = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'cg_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $old_version ) {
			add_option( 'permitly_prefix_migrated', 1, '', false );
			return;
		}
		// Tables: only Permitly's own, and never over a table that already has the new name.
		foreach ( self::OLD_TABLES as $t ) {
			$old = $wpdb->prefix . $t;
			$new = $wpdb->prefix . self::new_name( $t );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) && ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i RENAME TO %i', $old, $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					self::copy_table( $old, $new ); // A database that cannot rename tables: copy, then drop the old one.
				}
			}
		}
		// Options and transients: each candidate is checked against Permitly's own names before it is renamed.
		$rows = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'cg' ) . '%', $wpdb->esc_like( '_transient_' ) . '%cg%', $wpdb->esc_like( '_site_transient_' ) . '%cg%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as $name ) {
			if ( ! preg_match( '/^(_site_transient_timeout_|_site_transient_|_transient_timeout_|_transient_)?(.+)$/', $name, $m ) || ! self::is_old_name( $m[2] ) ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( "UPDATE IGNORE {$wpdb->options} SET option_name = %s WHERE option_name = %s", $m[1] . self::new_name( $m[2] ), $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		// Post meta and user meta (_cg_status becomes _permitly_status).
		foreach ( array( $wpdb->postmeta, $wpdb->usermeta ) as $table ) {
			$keys = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s', $table, $wpdb->esc_like( 'cg' ) . '%', $wpdb->esc_like( '_cg' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $keys as $k ) {
				if ( self::is_old_name( $k ) ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_key = %s WHERE meta_key = %s', $table, self::new_name( $k ), $k ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
		}
		// The quote shortcode in content.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content = REPLACE( REPLACE( post_content, %s, %s ), %s, %s ) WHERE post_content LIKE %s", '[cg_quote', '[permitly_quote', '[/cg_quote]', '[/permitly_quote]', '%' . $wpdb->esc_like( '[cg_quote' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Scheduled events keep their times and arguments under the new hook names.
		$cron = _get_cron_array();
		if ( is_array( $cron ) ) {
			$moved = false;
			foreach ( $cron as $ts => $hooks ) {
				if ( ! is_array( $hooks ) ) {
					continue;
				}
				foreach ( $hooks as $hook => $events ) {
					if ( self::is_old_name( $hook ) ) {
						$new                 = self::new_name( $hook );
						$cron[ $ts ][ $new ] = isset( $cron[ $ts ][ $new ] ) ? $cron[ $ts ][ $new ] + $events : $events;
						unset( $cron[ $ts ][ $hook ] );
						$moved = true;
					}
				}
			}
			if ( $moved ) {
				_set_cron_array( $cron );
			}
		}
		wp_cache_flush();
		add_option( 'permitly_prefix_migrated', 1, '', false );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'permitly_db_version' ) !== PERMITLY_DB_VERSION ) {
			self::install();
			Permitly_Settings::ensure_defaults();
		}
	}

	/**
	 * One-time clean-up when the table version changes from an earlier one ($from). Nothing after 0.7.9 was
	 * released. From a table version below 5 (before 0.7.13): records with the 0.7.10 status "unconfirmed" count as
	 * the parent's choices (active, or declined with no uses), and every earlier "Check this" mark is cleared,
	 * because each came from a signal 0.7.13 dropped (the fill timer, or the old trap name a browser could fill).
	 * On every upgrade, safe to repeat: held confirmation emails from before 0.7.13 (no change stored with them) are
	 * discarded, and held emails without their record in the name (0.7.13 and before) get it. Logged once. Plain
	 * SQL that MySQL and SQLite both run. Returns how many records and held emails changed.
	 */
	public static function upgrade_records( $from = '' ) {
		global $wpdb;
		$n = 0;
		$c = 0;
		if ( '' === (string) $from || version_compare( (string) $from, '5', '<' ) ) {
			$t = self::t( 'youth' );
			$n = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = CASE WHEN uses <> '' THEN 'active' ELSE 'declined' END WHERE status = 'unconfirmed'", $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$c = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET check_reason = '' WHERE check_reason <> ''", $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		list( $gone, $moved ) = self::name_held_rows();
		self::drop_0711_leftovers();
		if ( $n || $c || $gone || $moved ) {
			permitly_log( 'records_upgraded', 'plugin', 0, sprintf( 'Upgrade: %d consent form(s) saved by 0.7.10 as waiting for the parent now count as the parent\'s choices; %d "Check this" mark(s) from earlier signals were cleared; %d held confirmation email(s) from before 0.7.13 were discarded; %d held email(s) were renamed with their record.', $n, $c, $gone, $moved ) );
		}
		return $n + $c + $gone + $moved;
	}

	/**
	 * Held emails named before 0.7.14 (permitly_mailhold_<random>): a confirmation without its change stored is discarded;
	 * any other gets its record in the name (permitly_mailhold_<record>_<random>). Rows already named are not touched, so
	 * running it again changes nothing. Held rows are not autoloaded, so alloptions is never reloaded. Returns
	 * array( discarded, renamed ).
	 */
	private static function name_held_rows() {
		global $wpdb;
		$gone  = 0;
		$moved = 0;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'permitly_mailhold_' ) . '%' ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( preg_match( '/^permitly_mailhold_\d+_/', $name ) ) {
				continue;
			}
			$m = maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! is_array( $m ) || ( 'confirm' === ( $m['kind'] ?? '' ) && empty( $m['pending'] ) ) ) {
				$gone += (int) $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$moved += (int) $wpdb->update( $wpdb->options, array( 'option_name' => 'permitly_mailhold_' . (int) ( $m['youth'] ?? 0 ) . '_' . substr( $name, strlen( 'permitly_mailhold_' ) ) ), array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			wp_cache_delete( $name, 'options' );
		}
		return array( $gone, $moved );
	}

	/**
	 * 0.7.11 limited forms per internet address and could show administrators a proxy notice; 0.7.12 removed both
	 * (forms are never refused). 0.7.13 kept a one-time sweep note that 0.7.14 removed. Their stored values go.
	 * This is the only code that still names them.
	 */
	private static function drop_0711_leftovers() {
		delete_option( 'permitly_0710_swept' );
		delete_option( 'permitly_proxy_headers_seen' );
		delete_option( 'permitly_proxy_notice_done' );
		$s = get_option( Permitly_Settings::OPTION );
		if ( is_array( $s ) && array_key_exists( 'form_limit', $s ) ) {
			unset( $s['form_limit'] );
			update_option( Permitly_Settings::OPTION, $s );
		}
	}

	const LOCK = 'permitly_db_upgrading'; // A short lock (expires after 60 seconds) so only one request installs or upgrades.

	/**
	 * Take the install lock: one row added with add_option(), which only one request can do. A lock older than
	 * 60 seconds (a request that died) is taken over. True when this request holds it.
	 */
	public static function lock() {
		global $wpdb;
		// A direct INSERT IGNORE (INSERT OR IGNORE on SQLite): exactly one request can add the row. Not add_option(),
		// which on MySQL uses ON DUPLICATE KEY UPDATE and can report success to two requests at once.
		$take = function () use ( $wpdb ) {
			return 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, (string) ( time() + 60 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		if ( $take() ) {
			wp_cache_delete( self::LOCK, 'options' );
			return true;
		}
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( null === $until ) {
			// No row after all (it was released a moment ago, or only a stale cached copy said otherwise): clear the
			// cached value and try once more.
			wp_cache_delete( self::LOCK, 'options' );
			if ( $take() ) {
				return true;
			}
			$until = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$until = (int) $until;
		if ( $until && $until < time() ) {
			// Expired: take it over, only if nobody else did first (the old value must still be there).
			return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) ( time() + 60 ), self::LOCK, (string) $until ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return false;
	}

	public static function unlock() {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( self::LOCK, 'options' );
	}

	/**
	 * Create or update the tables, then run the one-time upgrade for the version they change from. The tables are
	 * always brought up to date first (dbDelta is safe to repeat), so a request that saves a form never runs against
	 * old tables. Only the upgrade and the version write are under the short lock, so simultaneous first requests
	 * after a deploy run those once: a request that finds the lock taken skips them (the one holding it finishes
	 * the job). Returns true when this request ran the upgrade.
	 */
	public static function install() {
		if ( ! self::lock() ) {
			self::create_tables();
			return false;
		}
		try {
			global $wpdb;
			// Read from the database, not the cache: another request may have just finished the upgrade.
			$from = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'permitly_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( PERMITLY_DB_VERSION === $from ) {
				wp_cache_delete( 'alloptions', 'options' );
				return false;
			}
			self::create_tables();
			self::upgrade_records( $from );
			update_option( 'permitly_db_version', PERMITLY_DB_VERSION );
		} finally {
			self::unlock();
		}
		return true;
	}

	private static $repaired = false;

	/**
	 * A record insert or update failed: bring the tables up to date once per request (a missing column after an
	 * update whose upgrade has not finished), so the caller can retry once.
	 */
	private static function repair_once() {
		if ( self::$repaired ) {
			return false;
		}
		self::$repaired = true;
		self::create_tables();
		permitly_log( 'tables_repaired', 'plugin', 0, 'A record could not be saved; the database tables were brought up to date and the save was tried again.' );
		return true;
	}

	/** The database error from the last failed save_youth(), for the log (never shown to parents). */
	public static $last_error = '';

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		dbDelta(
			'CREATE TABLE ' . self::t( 'youth' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reg_id varchar(64) NOT NULL DEFAULT '',
			initials varchar(12) NOT NULL DEFAULT '',
			program varchar(120) NOT NULL DEFAULT '',
			location varchar(120) NOT NULL DEFAULT '',
			program_year varchar(20) NOT NULL DEFAULT '',
			uses varchar(120) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'active',
			guardian_name varchar(120) NOT NULL DEFAULT '',
			guardian_email varchar(190) NOT NULL DEFAULT '',
			form_version varchar(20) NOT NULL DEFAULT '',
			source varchar(20) NOT NULL DEFAULT 'staff',
			signed_at datetime NULL DEFAULT NULL,
			revoked_at datetime NULL DEFAULT NULL,
			left_on date NULL DEFAULT NULL,
			match_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hub_id bigint(20) unsigned NOT NULL DEFAULT 0,
			check_reason varchar(190) NOT NULL DEFAULT '',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY reg_id (reg_id),
			KEY hub_id (hub_id),
			KEY program (program),
			KEY status (status)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::t( 'links' ) . " (
			attachment_id bigint(20) unsigned NOT NULL,
			youth_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (attachment_id,youth_id),
			KEY youth_id (youth_id)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::t( 'log' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(60) NOT NULL DEFAULT '',
			object_type varchar(30) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			details text NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at)
		) $c;"
		);

		dbDelta(
			'CREATE TABLE ' . self::t( 'history' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			youth_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(30) NOT NULL DEFAULT '',
			snapshot longtext NULL,
			PRIMARY KEY  (id),
			KEY youth_id (youth_id)
		) $c;"
		);

	}

	/* ---------- consent history (append only) ---------- */

	public static function history_add( $youth_id, $event, $extra = array() ) {
		global $wpdb;
		$y = self::get_youth( $youth_id, true );
		if ( ! $y ) {
			return;
		}
		$snap = array(
			'status'         => $y->status,
			'uses'           => $y->uses_list,
			'program'        => $y->program,
			'location'       => $y->location,
			'program_year'   => $y->program_year,
			'guardian_name'  => $y->guardian_name,
			'guardian_email' => $y->guardian_email,
			'form_version'   => $y->form_version,
			'source'         => $y->source,
			'signed_at'      => $y->signed_at,
			'revoked_at'     => $y->revoked_at,
		) + (array) $extra;
		$wpdb->insert(
			self::t( 'history' ),
			array(
				'youth_id'   => (int) $youth_id,
				'created_at' => current_time( 'mysql' ),
				'user_id'    => get_current_user_id(),
				'event'      => substr( (string) $event, 0, 30 ),
				'snapshot'   => wp_json_encode( $snap ),
			)
		);
	}

	public static function history( $youth_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE youth_id = %d ORDER BY id ASC', self::t( 'history' ), $youth_id ) );
		foreach ( (array) $rows as $r ) {
			$r->data = json_decode( (string) $r->snapshot, true );
		}
		return (array) $rows;
	}

	/* ---------- audit log ---------- */

	public static function log( $action, $object_type = '', $object_id = 0, $details = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::t( 'log' ),
			array(
				'created_at'  => current_time( 'mysql' ),
				'user_id'     => get_current_user_id(),
				'action'      => substr( (string) $action, 0, 60 ),
				'object_type' => substr( (string) $object_type, 0, 30 ),
				'object_id'   => (int) $object_id,
				'details'     => (string) $details,
			)
		);
	}

	/** Log rows older than $before_id, newest first (for exports in batches). */
	public static function log_before( $before_id, $limit = 1000 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id < %d ORDER BY id DESC LIMIT %d', self::t( 'log' ), $before_id, $limit ) );
	}

	/** Every log line about one object, oldest first. */
	public static function log_for( $type, $id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE object_type = %s AND object_id = %d ORDER BY id ASC', self::t( 'log' ), $type, $id ) );
	}

	public static function recent_log( $limit = 50 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', self::t( 'log' ), $limit ) );
	}

	/* ---------- youth records ---------- */

	public static function clean_uses( $uses ) {
		if ( is_string( $uses ) ) {
			$uses = array_filter( array_map( 'trim', explode( ',', $uses ) ) );
		}
		$uses = array_map( 'sanitize_key', (array) $uses );
		return array_values( array_intersect( self::USES, $uses ) );
	}

	public static function get_youth( $id, $fresh = false ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::t( 'youth' ), $id ) );
		return $row ? self::hydrate( $row ) : null;
	}

	/** The newest record with this registration ID, or null. IDs are matched ignoring case and spaces at the ends. */
	public static function find_by_reg_id( $reg_id ) {
		$all = self::all_by_reg_id( $reg_id );
		return $all ? $all[0] : null;
	}

	/** Every record with this registration ID, newest first. */
	public static function all_by_reg_id( $reg_id ) {
		$reg_id = trim( sanitize_text_field( (string) $reg_id ) );
		if ( '' === $reg_id ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE LOWER(reg_id) = LOWER(%s) ORDER BY id DESC', self::t( 'youth' ), $reg_id ) );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	/**
	 * The record a parent's form may update: same registration ID AND the same parent email on file.
	 * Records without a parent email (roster imports) are never matched from the public form; the
	 * submission is saved separately and staff link it (see possible_match()).
	 */
	public static function match_for_parent( $reg_id, $email ) {
		foreach ( self::all_by_reg_id( $reg_id ) as $y ) {
			if ( '' !== (string) $y->guardian_email && 0 === strcasecmp( $y->guardian_email, $email ) ) {
				return $y;
			}
		}
		return null;
	}

	/** A record staff should probably link a new form submission to: same registration ID, no parent email yet. */
	public static function possible_match( $reg_id, $exclude = 0 ) {
		foreach ( self::all_by_reg_id( $reg_id ) as $y ) {
			if ( (int) $y->id !== (int) $exclude ) {
				return $y;
			}
		}
		return null;
	}

	/** Records waiting for staff to link them to an existing child. */
	public static function needs_match() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE match_id > 0 ORDER BY id DESC', self::t( 'youth' ) ) );
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public static function hydrate( $row ) {
		$row->uses_list = self::clean_uses( $row->uses );
		return $row;
	}

	public static function all_youth( $args = array() ) {
		global $wpdb;
		list( $where, $vals ) = self::youth_where( $args );
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 0;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$sql    = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY program ASC, initials ASC, id ASC' . ( $limit ? ' LIMIT ' . $limit . ' OFFSET ' . $offset : '' );
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::t( 'youth' ) ), $vals ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql only holds fixed fragments, integers and placeholders.
		return array_map( array( __CLASS__, 'hydrate' ), (array) $rows );
	}

	public static function count_youth( $args = array() ) {
		global $wpdb;
		list( $where, $vals ) = self::youth_where( $args );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . implode( ' AND ', $where ), array_merge( array( self::t( 'youth' ) ), $vals ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function youth_where( $args ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['program'] ) ) {
			$where[] = 'program = %s';
			$vals[]  = $args['program'];
		}
		if ( ! empty( $args['status'] ) ) {
			$where[] = 'status = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '(reg_id LIKE %s OR initials LIKE %s OR program LIKE %s OR location LIKE %s OR guardian_email LIKE %s OR guardian_name LIKE %s)';
			array_push( $vals, $like, $like, $like, $like, $like, $like );
		}
		if ( ! empty( $args['source'] ) ) {
			$where[] = 'source = %s';
			$vals[]  = $args['source'];
		}
		if ( ! empty( $args['check'] ) ) {
			$where[] = "check_reason <> ''"; // Needs a check: the form may have been automated.
		}
		return array( $where, $vals );
	}

	public static function programs() {
		global $wpdb;
		$from_records = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT program FROM %i WHERE program <> '' ORDER BY program", self::t( 'youth' ) ) );
		$from_setting = Permitly_Settings::list_setting( 'programs' );
		$all          = array_unique( array_merge( $from_setting, $from_records ) );
		sort( $all );
		return array_values( array_filter( $all ) );
	}

	/**
	 * How a child is named in staff tagging lists, so a stray or junk record is easy to tell apart: initials, program
	 * and location, the registration ID if given, and the parent's name. Plain text; escape it when printing. The
	 * parent's name is shown only to Registry staff (Permitly_Admin::CAP), like all child data. A record whose form may have
	 * been automated ends with "Check": it stays selectable, but staff should look at it first.
	 */
	public static function kid_label( $k ) {
		$where = trim( implode( ', ', array_filter( array( (string) $k->program, (string) ( $k->location ?? '' ) ) ) ) );
		$parts = array( (string) $k->initials );
		if ( '' !== $where ) {
			$parts[] = $where;
		}
		if ( '' !== (string) $k->reg_id ) {
			$parts[] = 'ID ' . $k->reg_id;
		}
		if ( '' !== (string) ( $k->guardian_name ?? '' ) && current_user_can( Permitly_Admin::CAP ) ) {
			$parts[] = 'Parent: ' . $k->guardian_name;
		}
		if ( '' !== (string) ( $k->check_reason ?? '' ) ) {
			$parts[] = 'Check';
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Create a record, or update one. On update only the fields actually passed are changed, so fixing a
	 * typo never erases the parent's name, email, form version or source.
	 *
	 * Rules that protect families:
	 * - Active to Declined, or Active to no uses, is a revocation (the law treats it as one).
	 * - A Revoked record only goes back to Active with an administrator's written reason ('unrevoke_reason').
	 * - Every change is kept in the history table.
	 */
	public static function save_youth( $data, $id = 0 ) {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$fields = array(
			'reg_id'         => function ( $v ) { return sanitize_text_field( $v ); },
			'initials'       => function ( $v ) { return strtoupper( substr( preg_replace( '/[^A-Za-z.\- ]/', '', (string) $v ), 0, 12 ) ); },
			'program'        => function ( $v ) { return sanitize_text_field( $v ); },
			'location'       => function ( $v ) { return sanitize_text_field( $v ); },
			'program_year'   => function ( $v ) { return sanitize_text_field( $v ); },
			'uses'           => function ( $v ) { return implode( ',', self::clean_uses( $v ) ); },
			'status'         => function ( $v ) { $v = strtolower( trim( (string) $v ) ); return in_array( $v, array( 'active', 'declined', 'revoked' ), true ) ? $v : 'active'; },
			'guardian_name'  => function ( $v ) { return sanitize_text_field( $v ); },
			'guardian_email' => function ( $v ) { return sanitize_email( $v ); },
			'form_version'   => function ( $v ) { return sanitize_text_field( $v ); },
			'source'         => function ( $v ) { return sanitize_key( $v ); },
			'match_id'       => function ( $v ) { return absint( $v ); },
			'hub_id'         => function ( $v ) { return absint( $v ); },
			'check_reason'   => function ( $v ) { return substr( sanitize_text_field( (string) $v ), 0, 190 ); }, // "Check this: may be automated".
			'revoked_at'     => function ( $v ) { return $v ? gmdate( 'Y-m-d H:i:s', strtotime( (string) $v ) ) : null; },
			'left_on'        => function ( $v ) { return $v ? gmdate( 'Y-m-d', strtotime( (string) $v ) ) : null; },
			'signed_at'      => function ( $v ) { return $v ? gmdate( 'Y-m-d H:i:s', strtotime( (string) $v ) ) : null; },
		);
		$row = array();
		foreach ( $fields as $k => $clean ) {
			if ( array_key_exists( $k, $data ) ) {
				$row[ $k ] = $clean( $data[ $k ] );
			}
		}
		$row['updated_at'] = $now;

		if ( $id ) {
			$before = self::get_youth( $id );
			if ( ! $before ) {
				return 0;
			}
			$status = $row['status'] ?? $before->status;
			$uses   = isset( $row['uses'] ) ? self::clean_uses( $row['uses'] ) : $before->uses_list;
			// Taking back consent that was given is a revocation, however it is entered.
			if ( 'active' === $before->status && $before->uses_list && ( 'declined' === $status || ( 'active' === $status && ! $uses ) ) ) {
				$status = 'revoked';
			}
			// Undoing a revocation needs an administrator and a reason.
			if ( 'revoked' === $before->status && 'revoked' !== $status ) {
				$reason = trim( sanitize_text_field( $data['unrevoke_reason'] ?? '' ) );
				$synced = ! empty( $data['_hub_sync'] ); // The main site already required an administrator and a reason.
				if ( $synced ) {
					$reason = $reason ? $reason : 'Undone on the main site';
				}
				if ( '' === $reason || ( ! $synced && ! current_user_can( 'manage_options' ) ) ) {
					$status = 'revoked';
				} else {
					$row['revoked_at'] = null;
					permitly_log( 'youth_unrevoked', 'youth', $id, $before->initials . ': ' . $reason );
				}
			}
			$row['status'] = $status;
			if ( 'revoked' === $status && 'revoked' !== $before->status ) {
				$row['revoked_at'] = empty( $row['revoked_at'] ) ? $now : $row['revoked_at']; // A new revocation gets today's date (or the main site's date).
			}
			$ok = $wpdb->update( self::t( 'youth' ), $row, array( 'id' => $id ) );
			if ( false === $ok && self::repair_once() ) {
				$ok = $wpdb->update( self::t( 'youth' ), $row, array( 'id' => $id ) );
			}
			if ( false === $ok ) {
				self::$last_error = (string) $wpdb->last_error;
				return 0; // Nothing saved: no history, no log of a change, nothing for the caller to send.
			}
			$after = self::get_youth( $id );
			permitly_log( 'youth_updated', 'youth', $id, $after->initials . ' ' . $after->program . ' | uses: ' . ( $after->uses ?: 'none' ) . ' | status: ' . $after->status );
			self::history_add( $id, 'updated', isset( $data['history_note'] ) ? array( 'note' => sanitize_text_field( $data['history_note'] ) ) : array() );
			// Photos first, so the checklist and alerts describe what the site is doing now.
			Permitly_Status::refresh_for_youth( $id );
			if ( 'revoked' === $after->status && 'revoked' !== $before->status ) {
				self::fire( 'permitly_youth_revoked', $id );
			} elseif ( 'active' === $after->status && 'active' === $before->status ) {
				$removed = array_values( array_diff( $before->uses_list, $after->uses_list ) );
				if ( $removed ) {
					self::fire( 'permitly_uses_withdrawn', $id, $removed );
				}
			}
		} else {
			$row += array(
				'reg_id'         => '',
				'initials'       => '',
				'program'        => '',
				'location'       => '',
				'program_year'   => gmdate( 'Y' ),
				'uses'           => '',
				'status'         => 'active',
				'guardian_name'  => '',
				'guardian_email' => '',
				'form_version'   => Permitly_Settings::get( 'form_version' ),
				'source'         => 'staff',
			);
			$row['created_at'] = $now;
			if ( ! array_key_exists( 'signed_at', $row ) ) {
				$row['signed_at'] = ( 'active' === $row['status'] ) ? $now : null;
			}
			if ( 'revoked' === $row['status'] && empty( $row['revoked_at'] ) ) {
				$row['revoked_at'] = $now;
			}
			$ok = $wpdb->insert( self::t( 'youth' ), $row );
			if ( false === $ok && self::repair_once() ) {
				$ok = $wpdb->insert( self::t( 'youth' ), $row ); // Tried once more, after the tables were updated.
			}
			if ( false === $ok ) {
				self::$last_error = (string) $wpdb->last_error;
				return 0;
			}
			$id = (int) $wpdb->insert_id;
			permitly_log( 'youth_created', 'youth', $id, $row['initials'] . ' ' . $row['program'] . ' | uses: ' . ( $row['uses'] ?: 'none' ) . ' | via ' . $row['source'] );
			self::history_add( $id, 'created', isset( $data['history_note'] ) ? array( 'note' => sanitize_text_field( $data['history_note'] ) ) : array() );
		}
		Permitly_Status::refresh_for_youth( $id );
		do_action( 'permitly_youth_saved', $id );
		return $id;
	}

	/**
	 * Revocation: record it with today's date, recompute every linked image (the site hides them at once
	 * in enforce mode) and open a dated checklist item for every logged off-site placement.
	 */
	public static function revoke_youth( $id, $note = '' ) {
		$y = self::get_youth( $id );
		if ( ! $y || 'revoked' === $y->status ) {
			return false;
		}
		$ok = self::save_youth(
			array(
				'status'       => 'revoked',
				'history_note' => $note ? $note : 'Revocation recorded',
			),
			$id
		);
		if ( ! $ok ) {
			self::log_save_failed( $id, 'A revocation' );
			return false;
		}
		permitly_log( 'youth_revoked', 'youth', $id, $y->initials . ' ' . $y->program . ( $note ? ' | ' . $note : '' ) );
		return true;
	}

	/**
	 * Delete a record for good (a family's deletion request, a duplicate, retention). Its photo links go too,
	 * so those photos go back to Needs review. The audit log keeps a line without personal details.
	 */
	/** When a parent can no longer revoke: one year after the child left the program. Null if not set. */
	public static function revoke_until( $y ) {
		return ! empty( $y->left_on ) ? gmdate( 'Y-m-d', strtotime( $y->left_on . ' +1 year' ) ) : null;
	}

	/** The revocation arrived on an earlier day than it was entered: date it from when it was received. */
	public static function set_revoked_at( $id, $when ) {
		global $wpdb;
		$wpdb->update( self::t( 'youth' ), array( 'revoked_at' => $when ), array( 'id' => (int) $id ) );
	}

	public static function delete_youth( $id, $why = '', $only_marked = false ) {
		global $wpdb;
		$y = self::get_youth( $id );
		if ( ! $y ) {
			return false;
		}
		$imgs = self::attachments_for_youth( $id );
		if ( $only_marked ) {
			// "Remove all": the record row goes first, in one statement that only matches while it is still marked,
			// so a record cleared ("Looks right", a parent's link) after the last check is never deleted.
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id = %d AND check_reason <> ''", self::t( 'youth' ), (int) $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false;
			}
		}
		$wpdb->delete( self::t( 'links' ), array( 'youth_id' => $id ) );
		$wpdb->delete( self::t( 'history' ), array( 'youth_id' => $id ) );
		$wpdb->delete( self::t( 'youth' ), array( 'id' => $id ) );
		$wpdb->update( self::t( 'youth' ), array( 'match_id' => 0 ), array( 'match_id' => $id ) );
		self::$link_cache = array();
		foreach ( $imgs as $aid ) {
			Permitly_Status::refresh( $aid );
		}
		do_action( 'permitly_youth_saved', $id );
		do_action( 'permitly_youth_deleted', (int) $id );
		permitly_log( 'youth_deleted', 'youth', $id, 'Record #' . (int) $id . ' deleted' . ( $why ? ' (' . sanitize_text_field( $why ) . ')' : '' ) . '. ' . count( $imgs ) . ' photo link(s) removed.' );
		return true;
	}

	/** While a merge saves, the revocation and withdrawn-uses actions wait until the photos have moved over. */
	private static $defer    = false;
	private static $deferred = array();

	private static function fire( $action, ...$args ) {
		if ( self::$defer ) {
			self::$deferred[] = array_merge( array( $action ), $args );
			return;
		}
		do_action( $action, ...$args );
	}

	/**
	 * Merge record $from into $into: the photos tagged to $from move to $into. When $from is the newer
	 * parent submission, its choices and parent details become $into's (a "no" to everything after
	 * a "yes" becomes a revocation). $from is then deleted.
	 *
	 * The choices are saved first. If that save fails, nothing else changes: no photo or history moves, nothing
	 * is deleted, merge_failed is logged (record numbers and the database message only) and it returns false. Only
	 * after a successful save do the photos and history move, permitly_youth_merged fire and $from go. A revocation or
	 * withdrawn use that the save records is acted on after the photos moved, so its checklist covers them too.
	 */
	public static function merge_youth( $from, $into ) {
		global $wpdb;
		$a = self::get_youth( $from );
		$b = self::get_youth( $into );
		if ( ! $a || ! $b || $a->id === $b->id ) {
			return false;
		}
		$newer = 'form' === $a->source && strtotime( (string) $a->signed_at ) >= strtotime( (string) $b->signed_at );
		$data  = array( 'history_note' => 'Merged record #' . $a->id . ' into this one' );
		if ( $newer ) {
			$data += array(
				'uses'           => $a->uses_list,
				'status'         => $a->status,
				'guardian_name'  => $a->guardian_name,
				'guardian_email' => $a->guardian_email,
				'form_version'   => $a->form_version,
				'source'         => $a->source,
				'signed_at'      => $a->signed_at,
			);
		} elseif ( '' === (string) $b->guardian_email && $a->guardian_email ) {
			$data += array(
				'guardian_name'  => $a->guardian_name,
				'guardian_email' => $a->guardian_email,
			);
		}
		$data['match_id'] = 0;
		// 1. Save the merged choices first. Nothing else happens unless this worked.
		self::$defer    = true;
		self::$deferred = array();
		try {
			$saved = self::save_youth( $data, $b->id );
		} finally {
			self::$defer = false;
		}
		if ( ! $saved ) {
			self::$deferred = array();
			permitly_log( 'merge_failed', 'youth', (int) $b->id, 'Record #' . (int) $a->id . ' could not be merged into #' . (int) $b->id . ': the merged choices could not be saved, so nothing was changed. Database error: ' . self::error_text( self::$last_error ) );
			return false;
		}
		// 2. Move the photos and the history (the evidence), then let other parts follow, then delete $from.
		foreach ( self::attachments_for_youth( $a->id ) as $aid ) {
			$wpdb->replace( self::t( 'links' ), array( 'attachment_id' => $aid, 'youth_id' => $b->id ) );
		}
		$wpdb->delete( self::t( 'links' ), array( 'youth_id' => $a->id ) );
		self::$link_cache = array();
		$wpdb->update( self::t( 'history' ), array( 'youth_id' => $b->id ), array( 'youth_id' => $a->id ) );
		Permitly_Status::refresh_for_youth( $b->id );
		$later          = self::$deferred;
		self::$deferred = array();
		foreach ( $later as $call ) {
			do_action( ...$call );
		}
		do_action( 'permitly_youth_merged', (int) $a->id, (int) $b->id );
		$wpdb->delete( self::t( 'youth' ), array( 'id' => $a->id ) );
		permitly_log( 'youth_merged', 'youth', $b->id, 'Record #' . $a->id . ' merged into #' . $b->id . ( $newer ? ' (newer parent choices applied)' : '' ) );
		return true;
	}

	/**
	 * A database message, as plain text, without the query or backtrace some drivers add (the query holds child
	 * and parent data), with quoted values hidden except the plugin's own table and column names. For the log.
	 */
	public static function error_text( $raw ) {
		$t = trim( preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $raw ), ENT_QUOTES ) ) );
		if ( preg_match( '/(SQLSTATE\[[^\]]*\]:.*?)(?: Backtrace:|$)/', $t, $m ) ) {
			$t = $m[1];
		}
		$t = preg_replace( '/MySQL query:.*$/', '', $t );
		$t = preg_replace_callback(
			"/'([^']*)'/",
			function ( $m ) {
				return preg_match( '/^(?:[a-z_]+\.)?[a-z_]+$/', $m[1] ) && ( false !== strpos( $m[1], 'permitly_' ) || in_array( $m[1], array( 'field list', 'check_reason', 'reg_id', 'initials', 'program', 'location', 'program_year', 'uses', 'status', 'guardian_name', 'guardian_email', 'form_version', 'source', 'match_id', 'hub_id', 'revoked_at', 'left_on', 'signed_at', 'created_at', 'updated_at', 'id', 'event_id', 'youth_id', 'added_at' ), true ) ) ? $m[0] : "'?'";
			},
			$t
		);
		$t = substr( trim( $t ), 0, 300 );
		return '' !== $t ? $t : 'none reported';
	}

	/** A staff action's save failed: logged as save_failed with the record number and the database message only. */
	public static function log_save_failed( $id, $what ) {
		permitly_log( 'save_failed', 'youth', (int) $id, $what . ' could not be saved; nothing was changed. Database error: ' . self::error_text( self::$last_error ) );
	}

	/* ---------- photo <-> child links ---------- */

	public static function set_links( $attachment_id, $youth_ids ) {
		global $wpdb;
		unset( self::$link_cache[ (int) $attachment_id ] );
		$youth_ids = array_unique( array_filter( array_map( 'absint', (array) $youth_ids ) ) );
		$wpdb->delete( self::t( 'links' ), array( 'attachment_id' => $attachment_id ) );
		foreach ( $youth_ids as $yid ) {
			$wpdb->insert(
				self::t( 'links' ),
				array(
					'attachment_id' => $attachment_id,
					'youth_id'      => $yid,
				)
			);
		}
	}

	/** Links preloaded for a batch of images (status recompute on big libraries). */
	private static $link_cache = array();
	private static $youth_cache = null;

	/** Load every consent record once (status recompute of a big library). Cleared with forget_links(). */
	public static function prime_youth() {
		global $wpdb;
		self::$youth_cache = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', self::t( 'youth' ) ) ) as $r ) {
			self::$youth_cache[ (int) $r->id ] = self::hydrate( $r );
		}
	}

	public static function prime_links( $attachment_ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', (array) $attachment_ids ) );
		if ( ! $ids ) {
			return;
		}
		foreach ( $ids as $aid ) {
			self::$link_cache[ $aid ] = array();
		}
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT attachment_id, youth_id FROM %i WHERE attachment_id IN ($ph)", array_merge( array( self::t( 'links' ) ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $r ) {
			self::$link_cache[ (int) $r->attachment_id ][] = (int) $r->youth_id;
		}
	}

	public static function forget_links() {
		self::$link_cache  = array();
		self::$youth_cache = null;
	}

	public static function youth_for_attachment( $attachment_id ) {
		global $wpdb;
		if ( isset( self::$link_cache[ (int) $attachment_id ] ) ) {
			return self::$link_cache[ (int) $attachment_id ];
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT youth_id FROM %i WHERE attachment_id = %d', self::t( 'links' ), $attachment_id ) );
		return array_map( 'intval', (array) $ids );
	}

	/** Remove every child link from an image (deleted, or its file was replaced). */
	public static function clear_links( $attachment_id ) {
		global $wpdb;
		$wpdb->delete( self::t( 'links' ), array( 'attachment_id' => (int) $attachment_id ) );
		unset( self::$link_cache[ (int) $attachment_id ] );
	}

	public static function attachments_for_youth( $youth_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT attachment_id FROM %i WHERE youth_id = %d', self::t( 'links' ), $youth_id ) );
		return array_map( 'intval', (array) $ids );
	}

	public static function youth_by_ids( $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', (array) $ids ) );
		if ( ! $ids ) {
			return array();
		}
		if ( null !== self::$youth_cache ) {
			return array_intersect_key( self::$youth_cache, array_flip( $ids ) );
		}
		$ph   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ($ph)", array_merge( array( self::t( 'youth' ) ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ph is only %d placeholders.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r->id ] = self::hydrate( $r );
		}
		return $out;
	}


}
