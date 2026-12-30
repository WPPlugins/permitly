<?php
/**
 * Media Library: consent fields on every image, a status column, and (when enforcing)
 * uncleared images are left out of the media picker for in-scope pages.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Media {

	public static function init() {
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'fields' ), 20, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save' ), 20, 2 );
		add_action(
			'add_attachment',
			function ( $id ) {
				if ( permitly_is_tracked( $id ) ) {
					Permitly_Status::refresh( $id );
				}
				Permitly_Usage::flush_url_map();
			}
		);
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_file_change' ), 10, 2 );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'picker_filter' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'cleared_filter' ), 20 );
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'for_js' ), 10, 2 );
	}

	/** An image was deleted: remove its child links and any stand-in choices that pointed to it. */
	public static function on_delete( $id ) {
		global $wpdb;
		if ( ! permitly_is_tracked( $id ) ) {
			return;
		}
		$had = Permitly_DB::youth_for_attachment( $id );
		Permitly_DB::clear_links( $id );
		$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => '_permitly_standin', 'meta_value' => (string) (int) $id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		Permitly_Usage::flush_url_map();
		if ( $had ) {
			permitly_log( 'image_deleted', 'attachment', $id, '"' . get_the_title( $id ) . '" deleted; ' . count( $had ) . ' child link(s) removed.' );
		}
	}

	/**
	 * The image's file changed (Enable Media Replace, a new upload over the old one, an edit in another tool).
	 * A different photo may show different children, so its review starts over. Regenerating thumbnails
	 * keeps the same original file, so it does not reset anything.
	 */
	public static function on_file_change( $data, $id ) {
		if ( ! permitly_is_tracked( $id ) ) {
			return $data;
		}
		$file = get_attached_file( $id, true );
		if ( ! $file || ! is_readable( $file ) ) {
			return $data;
		}
		// Videos: size plus the first megabyte, so a large file is not read in full on every update.
		$hash = 0 === strpos( (string) get_post_mime_type( $id ), 'video/' ) ? md5( filesize( $file ) . '|' . md5( (string) file_get_contents( $file, false, null, 0, 1048576 ) ) ) : md5_file( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$was  = get_post_meta( $id, '_permitly_filehash', true );
		if ( $was && $hash !== $was ) {
			$had = Permitly_DB::youth_for_attachment( $id );
			$src = get_post_meta( $id, '_permitly_source', true );
			if ( $had || $src ) {
				Permitly_DB::clear_links( $id );
				foreach ( array( '_permitly_source', '_permitly_minor', '_permitly_license' ) as $k ) {
					delete_post_meta( $id, $k );
				}
				permitly_log( 'file_replaced', 'attachment', $id, '"' . get_the_title( $id ) . '": the image file changed, so its review starts over (' . count( $had ) . ' child link(s) removed).' );
			}
			Permitly_Usage::flush_url_map();
		}
		update_post_meta( $id, '_permitly_filehash', $hash );
		Permitly_Status::refresh( $id );
		return $data;
	}

	public static function sources() {
		return array(
			''        => 'Not reviewed',
			'program' => 'Program photo',
			'stock'   => 'Licensed stock',
			'graphic' => 'No people / graphic',
		);
	}

	public static function minors() {
		return array(
			''                 => 'Not answered',
			'yes'              => 'Yes, identifiable kids',
			'not_identifiable' => 'Kids, not identifiable',
			'adults'           => 'Adults only',
			'no'               => 'No people',
		);
	}

	private static function select( $name, $options, $current ) {
		$h = '<select name="' . esc_attr( $name ) . '" class="permitly-select">';
		foreach ( $options as $v => $l ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . selected( (string) $current, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		return $h . '</select>';
	}

	public static function fields( $fields, $post ) {
		if ( ! permitly_is_tracked( $post->ID ) || ! current_user_can( 'upload_files' ) ) {
			return $fields;
		}
		$id      = $post->ID;
		$base    = "attachments[$id]";
		$source  = get_post_meta( $id, '_permitly_source', true );
		$minor   = get_post_meta( $id, '_permitly_minor', true );
		$program = get_post_meta( $id, '_permitly_program', true );
		$loc     = get_post_meta( $id, '_permitly_location', true );
		$license = get_post_meta( $id, '_permitly_license', true );
		$offsite = (array) get_post_meta( $id, '_permitly_offsite', true );
		$linked  = Permitly_DB::youth_for_attachment( $id );
		$status  = Permitly_Status::refresh( $id );

		$progs     = Permitly_DB::programs();
		$programs  = array( '' => $progs ? 'Choose a program' : 'No programs yet (add them in Permitly, Settings)' ) + ( $progs ? array_combine( $progs, $progs ) : array() );
		$locations = Permitly_Settings::list_setting( 'locations' );
		$locations = array( '' => $locations ? 'Choose a location' : 'No locations yet (add them in Permitly, Settings)' ) + ( $locations ? array_combine( $locations, $locations ) : array() );

		// Children (initials, registration IDs, consent): only for staff who can open the Registry.
		$staff = current_user_can( Permitly_Admin::CAP );
		if ( ! $staff ) {
			$kids = array();
		} else {
			// Children: same program first, then anyone already tagged.
			$kids = $program ? Permitly_DB::all_youth( array( 'program' => $program ) ) : Permitly_DB::all_youth();
			$have = wp_list_pluck( $kids, 'id' );
			foreach ( Permitly_DB::youth_by_ids( array_diff( $linked, $have ) ) as $extra ) {
				$kids[] = $extra;
			}
			$kids     = (array) apply_filters( 'permitly_frame_kids', $kids, $id );
			$kid_html = '';
			foreach ( $kids as $k ) {
				$badge     = 'active' === $k->status ? ( $k->uses_list ? '' : ' (no uses)' ) : ' (' . $k->status . ')';
				$kid_html .= '<label class="permitly-kid"><input type="checkbox" name="' . esc_attr( $base ) . '[permitly_youth][]" value="' . (int) $k->id . '"' . checked( in_array( (int) $k->id, $linked, true ), true, false ) . '> '
					. apply_filters( 'permitly_frame_kid_html', '', $k, $id )
					. esc_html( Permitly_DB::kid_label( $k ) . $badge ) . '</label>';
			}
			if ( ! $kid_html ) {
				$kid_html = '<em>No children on file' . ( $program ? ' for this program' : '' ) . '. Add them under Permitly, Registry.</em>';
			}
		}

		$off_html = '';
		foreach ( array( 'social', 'email', 'print', 'video' ) as $ch ) {
			$off_html .= '<label class="permitly-kid"><input type="checkbox" name="' . esc_attr( $base ) . '[permitly_offsite][]" value="' . $ch . '"' . checked( in_array( $ch, $offsite, true ), true, false ) . '> ' . ucfirst( $ch ) . '</label>';
		}

		$by_use = Permitly_Status::by_use( $id );
		$uses   = '';
		foreach ( $by_use as $u => $s ) {
			$uses .= '<span class="permitly-use">' . esc_html( ucfirst( $u ) ) . ' ' . Permitly_Status::chip( $s ) . '</span>';
		}

		$fields['permitly_head'] = array(
			'label' => 'Permitly',
			'input' => 'html',
			'html'  => '<div class="permitly-media-status">' . Permitly_Status::chip( $status ) . ' <span class="permitly-muted">on the website</span></div><div class="permitly-uses">' . $uses . '</div>',
		);
		$fields['permitly_source'] = array(
			'label' => 'Source',
			'input' => 'html',
			'html'  => self::select( $base . '[permitly_source]', self::sources(), $source ),
		);
		$fields['permitly_minor'] = array(
			'label' => 'Shows an identifiable minor?',
			'input' => 'html',
			'html'  => self::select( $base . '[permitly_minor]', self::minors(), $minor ),
		);
		$fields['permitly_program'] = array(
			'label' => 'Program',
			'input' => 'html',
			'html'  => self::select( $base . '[permitly_program]', $programs, $program ),
		);
		$fields['permitly_location'] = array(
			'label' => 'Location',
			'input' => 'html',
			'html'  => self::select( $base . '[permitly_location]', $locations, $loc ),
		);
		$fields['permitly_youth'] = $staff ? array(
			'label' => 'Who is in frame?',
			'input' => 'html',
			'html'  => '<input type="hidden" name="' . esc_attr( $base ) . '[permitly_youth_present]" value="1"><div class="permitly-kids" id="permitly-who" role="group" aria-label="Who is in frame?" tabindex="-1">' . $kid_html . '</div>',
			'helps' => $program ? 'Showing children in ' . $program . '. Save after choosing a program to filter the list.' : 'Choose a program and save to narrow this list.',
		) : array(
			'label' => 'Who is in frame?',
			'input' => 'html',
			'html'  => '<em>' . esc_html( sprintf( '%d tagged. Tagging children is limited to staff who can open the Permitly Registry.', count( $linked ) ) ) . '</em>',
		);
		$fields['permitly_offsite'] = array(
			'label' => 'Also used off-site',
			'input' => 'html',
			'html'  => '<input type="hidden" name="' . esc_attr( $base ) . '[permitly_offsite_present]" value="1"><div class="permitly-kids">' . $off_html . '</div>',
			'helps' => 'Logged so a revocation can list every channel to check.',
		);
		$fields['permitly_license'] = array(
			'label' => 'Stock license link',
			'input' => 'text',
			'value' => $license,
			'helps' => 'Optional, for licensed stock.',
		);
		return $fields;
	}

	/**
	 * Opened from "Kids identifiable: tag them" (#permitly-who): bring the field into view and move keyboard focus to its
	 * first child, so staff land on it rather than on Alt text. Runs on the Edit Media screen only (the media
	 * modal inserts these fields without running scripts).
	 */
	public static function who_focus_script() {
		return '(function(){if(location.hash!=="#permitly-who"){return;}var w=document.getElementById("permitly-who");if(!w){return;}var i=w.querySelector("input[type=checkbox]")||w;w.scrollIntoView({block:"center"});i.focus({preventScroll:true});})();';
	}

	public static function save( $post, $att ) {
		$id = (int) $post['ID'];
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return $post;
		}
		$changed = array();
		if ( isset( $att['permitly_source'] ) && array_key_exists( $att['permitly_source'], self::sources() ) ) {
			$changed['source'] = self::set_meta( $id, '_permitly_source', $att['permitly_source'] );
		}
		if ( isset( $att['permitly_minor'] ) && array_key_exists( $att['permitly_minor'], self::minors() ) ) {
			$changed['minor'] = self::set_meta( $id, '_permitly_minor', $att['permitly_minor'] );
		}
		if ( isset( $att['permitly_program'] ) ) {
			self::set_meta( $id, '_permitly_program', sanitize_text_field( $att['permitly_program'] ) );
		}
		if ( isset( $att['permitly_location'] ) ) {
			self::set_meta( $id, '_permitly_location', sanitize_text_field( $att['permitly_location'] ) );
		}
		if ( isset( $att['permitly_license'] ) ) {
			self::set_meta( $id, '_permitly_license', esc_url_raw( $att['permitly_license'] ) );
		}
		if ( ! empty( $att['permitly_offsite_present'] ) ) {
			$off = array_values( array_intersect( array( 'social', 'email', 'print', 'video' ), array_map( 'sanitize_key', (array) ( $att['permitly_offsite'] ?? array() ) ) ) );
			update_post_meta( $id, '_permitly_offsite', $off );
		}
		if ( ! empty( $att['permitly_youth_present'] ) && current_user_can( Permitly_Admin::CAP ) ) {
			$before = Permitly_DB::youth_for_attachment( $id );
			$after  = array_map( 'absint', (array) ( $att['permitly_youth'] ?? array() ) );
			sort( $before );
			sort( $after );
			if ( $before !== $after ) {
				Permitly_DB::set_links( $id, $after );
				$changed['youth'] = count( $after ) . ' tagged';
			}
		}
		$old = get_post_meta( $id, '_permitly_status', true );
		$new = Permitly_Status::refresh( $id );
		if ( array_filter( $changed ) || $old !== $new ) {
			permitly_log( 'image_tagged', 'attachment', $id, 'Status: ' . ( $old ? $old : 'new' ) . ' -> ' . $new );
		}
		return $post;
	}

	private static function set_meta( $id, $key, $val ) {
		$old = get_post_meta( $id, $key, true );
		if ( (string) $old === (string) $val ) {
			return false;
		}
		update_post_meta( $id, $key, $val );
		return true;
	}

	public static function column( $cols ) {
		$cols['permitly_status'] = 'Consent';
		return $cols;
	}

	public static function column_value( $col, $id ) {
		if ( 'permitly_status' !== $col || ! permitly_is_tracked( $id ) ) {
			return;
		}
		echo wp_kses( Permitly_Status::chip( Permitly_Status::get( $id ) ), Permitly_Admin::kses_tags() );
		$live = Permitly_Usage::live_label( $id );
		if ( $live ) {
			echo '<div class="permitly-muted">' . esc_html( $live ) . '</div>';
		}
	}

	public static function for_js( $resp, $att ) {
		if ( isset( $resp['type'] ) && 'image' === $resp['type'] ) {
			$resp['permitlyStatus'] = Permitly_Status::get( $att->ID );
		}
		return $resp;
	}

	/** When enforcing, the media picker for an in-scope page only offers cleared images. */
	public static function picker_filter( $query ) {
		if ( ! Permitly_Settings::is_enforcing() ) {
			return $query;
		}
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( $_REQUEST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- core verifies this request.
		if ( 'site' !== Permitly_Settings::get( 'scope' ) && ! Permitly_TestPages::is_test( $post_id ) ) {
			return $query;
		}
		$mq   = isset( $query['meta_query'] ) ? (array) $query['meta_query'] : array();
		// Cleared images, plus anything that is not an image (PDFs and so on have no status).
		$mq[] = array(
			'relation' => 'OR',
			array(
				'key'   => '_permitly_status',
				'value' => 'cleared',
			),
			array(
				'key'     => '_permitly_status',
				'compare' => 'NOT EXISTS',
			),
		);
		$query['meta_query'] = $mq;
		return $query;
	}

	/**
	 * Media library opened by Permitly to pick a placeholder or a stand-in: only Cleared images,
	 * best matches first (same program, same location, similar shape). Saving re-checks all of this.
	 */
	public static function cleared_filter( $query ) {
		$q = isset( $_REQUEST['query'] ) ? map_deep( (array) wp_unslash( $_REQUEST['query'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- core checks the request; values are cast below.
		if ( empty( $q['permitly_cleared'] ) || ! current_user_can( 'upload_files' ) ) {
			return $query;
		}
		$ids               = self::cleared_ranked( isset( $q['permitly_for'] ) ? absint( $q['permitly_for'] ) : 0 );
		$query['post__in'] = $ids ? $ids : array( 0 );
		$query['orderby']  = 'post__in';
		unset( $query['meta_query'] );
		return $query;
	}

	/** Cleared images, ranked as stand-ins for $for (0 = newest first). */
	public static function cleared_ranked( $for = 0 ) {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_query'     => array(
					array(
						'key'   => '_permitly_status',
						'value' => 'cleared',
					),
				),
			)
		);
		$ids = array_values( array_diff( array_map( 'intval', $ids ), array( (int) $for ) ) );
		if ( ! $for || count( $ids ) < 2 ) {
			return $ids;
		}
		$prog  = (string) get_post_meta( $for, '_permitly_program', true );
		$loc   = (string) get_post_meta( $for, '_permitly_location', true );
		$ratio = self::ratio( $for );
		$score = array();
		foreach ( $ids as $i => $id ) {
			if ( 0 === $i % 1000 ) {
				update_meta_cache( 'post', array_slice( $ids, $i, 1000 ) );
			}
			$sc = 0;
			if ( $prog && get_post_meta( $id, '_permitly_program', true ) === $prog ) {
				$sc += 4;
			}
			if ( $loc && get_post_meta( $id, '_permitly_location', true ) === $loc ) {
				$sc += 2;
			}
			$r = self::ratio( $id );
			if ( $ratio && $r ) {
				$sc += max( 0, 2 - 4 * abs( log( $r / $ratio ) ) ); // Same shape scores 2, a very different shape 0.
			}
			$score[ $id ] = $sc - $i / 100000; // Ties keep newest first.
		}
		arsort( $score );
		return array_map( 'intval', array_keys( $score ) );
	}

	private static function ratio( $id ) {
		$m = wp_get_attachment_metadata( $id );
		return ( ! empty( $m['width'] ) && ! empty( $m['height'] ) ) ? $m['width'] / $m['height'] : 0;
	}
}
