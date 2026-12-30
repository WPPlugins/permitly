<?php
/**
 * Nightly check: rebuild the usage index, recompute every image, and trip the circuit breaker
 * if an unusual share of live images would suddenly be hidden.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Cron {

	const HOOK = 'permitly_nightly_check';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$t = strtotime( 'tomorrow 02:30', current_time( 'timestamp' ) ) - ( (int) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
			wp_schedule_event( $t, 'daily', self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( 'permitly_people_cron' );
		wp_clear_scheduled_hook( 'permitly_renew_daily' );
		wp_clear_scheduled_hook( 'permitly_photo_events_daily' );
		wp_clear_scheduled_hook( 'permitly_sort_sweep' );
		permitly_log( 'plugin_deactivated', 'plugin', 0, 'Site restored to normal; no images or pages were changed.' );
	}

	/** Live images on in-scope pages, as attachment_id => post ids. Site-wide places count in whole-site scope. */
	private static function live_in_scope( $idx ) {
		$site = 'site' === Permitly_Settings::get( 'scope' );
		$out  = array();
		foreach ( $idx as $aid => $pids ) {
			$pids = array_filter(
				$pids,
				function ( $p ) use ( $site ) {
					return $site || Permitly_TestPages::is_test( $p );
				}
			);
			if ( $pids && permitly_is_tracked( $aid ) ) {
				$out[ (int) $aid ] = array_values( $pids );
			}
		}
		if ( $site ) {
			foreach ( array_keys( Permitly_Usage::global_index() ) as $aid ) {
				if ( ! isset( $out[ $aid ] ) ) {
					$out[ (int) $aid ] = array();
				}
			}
		}
		return $out;
	}

	/**
	 * The whole-site picture, whatever the current scope: how many images are live, their statuses,
	 * and what each hide level would hide. Uses the current indexes; call Permitly_Usage::rebuild() first for fresh numbers.
	 */
	/** Settings: delete records that ended (declined, revoked or expired) more than N years ago. Off by default. */
	public static function retention() {
		$years = (int) Permitly_Settings::get( 'retention_years' );
		if ( $years < 1 ) {
			return;
		}
		global $wpdb;
		$cut  = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $years . ' years' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE updated_at < %s AND ( status IN ('declined','revoked') OR ( left_on IS NOT NULL AND left_on < %s ) )", Permitly_DB::t( 'youth' ), $cut, $cut ) );
		$n    = 0;
		foreach ( (array) $rows as $r ) {
			if ( Permitly_DB::delete_youth( (int) $r->id, 'retention: ended more than ' . $years . ' year(s) ago' ) ) {
				$n++;
			}
		}
		if ( $n ) {
			permitly_log( 'retention_run', 'plugin', 0, $n . ' record(s) past the ' . $years . '-year retention period deleted.' );
		}
	}

	/** Admin confirmed the held change: hide the held images now. */
	public static function release_hold() {
		$n = count( (array) get_option( 'permitly_breaker_hold', array() ) );
		update_option( 'permitly_breaker_hold', array(), false );
		permitly_log( 'breaker_released', 'plugin', 0, $n . ' held image(s) released; they are hidden now if not cleared.' );
		return $n;
	}

	public static function site_picture() {
		$statuses = Permitly_Usage::live_statuses();
		$by       = array_fill_keys( Permitly_Status::ALL, 0 );
		foreach ( $statuses as $s ) {
			if ( isset( $by[ $s ] ) ) {
				$by[ $s ]++;
			}
		}
		$problem = $by['blocked'] + $by['scope'] + $by['revoked'];
		// Pages that would change, for each level.
		$pages_all  = array();
		$pages_conf = array();
		foreach ( Permitly_Usage::index() as $aid => $pids ) {
			$s = $statuses[ $aid ] ?? 'cleared';
			if ( 'cleared' === $s ) {
				continue;
			}
			foreach ( $pids as $p ) {
				$pages_all[ $p ] = true;
				if ( 'review' !== $s ) {
					$pages_conf[ $p ] = true;
				}
			}
		}
		$global_hidden = 0;
		foreach ( array_keys( Permitly_Usage::global_index() ) as $aid ) {
			$global_hidden += ( 'cleared' !== ( $statuses[ $aid ] ?? 'cleared' ) ) ? 1 : 0;
		}
		$pages_total = 0;
		foreach ( Permitly_Usage::content_types() as $t ) {
			$c            = wp_count_posts( $t );
			$pages_total += isset( $c->publish ) ? (int) $c->publish : 0;
		}
		return array(
			'live'           => count( $statuses ),
			'by'             => $by,
			'hide_all'       => count( $statuses ) - $by['cleared'],
			'hide_confirmed' => $problem,
			'pages_total'    => $pages_total,
			'pages_all'      => count( $pages_all ),
			'pages_conf'     => count( $pages_conf ),
			'global_hidden'  => $global_hidden,
			'places'         => count( Permitly_Usage::global_index() ),
			'elementor_files' => defined( 'ELEMENTOR_VERSION' ) && 'internal' !== get_option( 'elementor_css_print_method', 'external' ),
		);
	}

	/**
	 * The nightly check. The circuit breaker compares today with the last nightly snapshot (not with a
	 * moment ago), so a bad bulk action or roster import during the day is caught. When it trips it does
	 * NOT switch the site off: Revoked and Blocked images stay hidden, and only the images that newly
	 * went to Needs review or Out of scope are held visible until an admin confirms.
	 */
	public static function run( $manual = false ) {
		Permitly_Lapse::check();
		Permitly_Links::prune();
		$idx    = Permitly_Usage::rebuild();
		$live   = self::live_in_scope( $idx );
		$counts = Permitly_Status::refresh_all();
		$snap   = get_option( 'permitly_breaker_snapshot' );
		$first  = ! is_array( $snap );
		$snap   = is_array( $snap ) ? $snap : array();
		$hold   = (array) get_option( 'permitly_breaker_hold', array() );

		$hidden_now   = 0;
		$newly        = array();
		$now_status   = array();
		foreach ( array_keys( $live ) as $aid ) {
			$s                  = Permitly_Status::get( $aid );
			$now_status[ $aid ] = $s;
			$ok                 = function ( $st ) {
				return 'cleared' === $st || ( 'review' === $st && 'confirmed' === Permitly_Settings::get( 'hide_level' ) );
			};
			$was_allowed        = isset( $snap[ $aid ] ) ? $ok( $snap[ $aid ] ) : true;
			if ( ! Permitly_Enforce::allowed( $aid ) ) {
				$hidden_now++;
			}
			if ( ! $ok( $s ) && ! isset( $hold[ $aid ] ) && ! $first && $was_allowed ) {
				$newly[ $aid ] = $s;
			}
		}
		$total        = count( $live );
		$newly_hidden = count( $newly );
		$percent      = $total ? round( 100 * $newly_hidden / $total, 1 ) : 0;
		$tripped      = false;

		if ( Permitly_Settings::is_enforcing() && $total >= 5 && $percent > (float) Permitly_Settings::get( 'breaker_percent' ) ) {
			$held = array();
			foreach ( $newly as $aid => $s ) {
				if ( in_array( $s, array( 'review', 'scope' ), true ) ) {
					$held[ $aid ] = true;
				}
			}
			if ( $held ) {
				update_option( 'permitly_breaker_hold', $hold + $held, false );
				$tripped = true;
				permitly_log( 'breaker_tripped', 'plugin', 0, "$newly_hidden of $total live images ($percent%) newly not cleared; " . count( $held ) . ' held visible for review. Revoked and Blocked images stay hidden.' );
				$to = Permitly_Settings::get( 'alert_email' );
				if ( $to ) {
					wp_mail(
						$to,
						'Permitly held back a large change on ' . wp_parse_url( home_url(), PHP_URL_HOST ),
						"The nightly check found that $newly_hidden of $total live images ($percent%) would newly be hidden since last night, which is more than your " . Permitly_Settings::get( 'breaker_percent' ) . "% limit. That usually means a bulk action or roster import went wrong.\n\n" . count( $held ) . " image(s) that newly need review or are out of scope stay visible until you confirm. Revoked and Blocked images are still hidden.\n\nReview and confirm on the dashboard:\n" . admin_url( 'admin.php?page=permitly' )
					);
				}
			}
		}
		// Held images that have since been cleared, or turned Revoked/Blocked, leave the hold.
		$hold = (array) get_option( 'permitly_breaker_hold', array() );
		foreach ( array_keys( $hold ) as $aid ) {
			$s = Permitly_Status::get( $aid );
			if ( ! in_array( $s, array( 'review', 'scope' ), true ) ) {
				unset( $hold[ $aid ] );
			}
		}
		update_option( 'permitly_breaker_hold', $hold, false );
		update_option( 'permitly_breaker_snapshot', $now_status, false );
		self::retention();

		$summary = array(
			'time'         => current_time( 'mysql' ),
			'manual'       => (bool) $manual,
			'counts'       => $counts,
			'live'         => $total,
			'hidden_now'   => $hidden_now,
			'newly_hidden' => $newly_hidden,
			'tripped'      => $tripped,
			'site'         => self::site_picture(),
		);
		update_option( 'permitly_last_check', $summary, false );
		permitly_log( $manual ? 'check_run_manual' : 'check_run_nightly', 'plugin', 0, "Live in scope: $total, not cleared: $hidden_now, newly not cleared: $newly_hidden" . ( $tripped ? ' | BREAKER TRIPPED' : '' ) );
		// Last, after the check is saved and logged: images on in-scope pages that are not in the Media Library
		// (listed, never hidden). Time-boxed; pages it does not reach are continued by the next check.
		Permitly_Unmatched::scan( $manual );
		return $summary;
	}
}
