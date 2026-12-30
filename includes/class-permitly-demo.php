<?php
/**
 * Demo data: AI-generated example photos (no real children), fake consent records and
 * password-protected, noindex test pages. Everything it creates is marked _permitly_demo so it can be found later.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Permitly_Demo {

	const PASSWORD = 'permitly';

	public static function exists() {
		return (bool) get_option( 'permitly_demo' );
	}

	/** Remove everything the demo created: its pages, its example photos and its fake consent records. */
	public static function remove() {
		global $wpdb;
		$posts = get_posts(
			array(
				'post_type'      => array( 'page', 'attachment' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => '_permitly_demo', // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		foreach ( $posts as $pid ) {
			if ( 'attachment' === get_post_type( $pid ) ) {
				wp_delete_attachment( $pid, true );
			} else {
				wp_delete_post( $pid, true );
			}
		}
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Permitly_DB::t( 'youth' ) ) ) ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE source = 'demo'", Permitly_DB::t( 'youth' ) ) ) as $yid ) {
				Permitly_DB::delete_youth( (int) $yid, 'demo removed' );
			}
		}
		delete_option( 'permitly_demo' );
		return count( $posts );
	}

	public static function create() {
		if ( self::exists() ) {
			return get_option( 'permitly_demo' );
		}
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		$names = array( 'camp-tie-dye', 'teen-lifeguard', 'youth-basketball', 'preschool-art', 'swim-lessons', 'stock-family', 'coach-meeting', 'unknown-kid' );
		$img   = array();
		foreach ( $names as $n ) {
			$src = PERMITLY_DIR . 'assets/demo/' . $n . '.jpg';
			if ( ! file_exists( $src ) ) {
				continue;
			}
			$tmp = wp_tempnam( $n . '.jpg' );
			copy( $src, $tmp );
			$id = media_handle_sideload(
				array(
					'name'     => 'permitly-demo-' . $n . '.jpg',
					'tmp_name' => $tmp,
				),
				0,
				'Demo: ' . str_replace( '-', ' ', $n )
			);
			if ( is_wp_error( $id ) ) {
				continue;
			}
			update_post_meta( $id, '_permitly_demo', '1' );
			$img[ $n ] = (int) $id;
		}

		$k        = array();
		$kids     = array(
			'AB' => array( 'A.B.', 'D-1001', 'Summer Day Camp', 'Location 1', array( 'website', 'social' ), 'active' ),
			'CD' => array( 'C.D.', 'D-1002', 'Summer Day Camp', 'Location 1', array( 'website' ), 'active' ),
			'EF' => array( 'E.F.', 'D-1003', 'Swim Lessons', 'Location 2', array(), 'declined' ),
			'GH' => array( 'G.H.', 'D-1004', 'Youth Sports', 'Location 3', array( 'website', 'social', 'email' ), 'active' ),
			'IJ' => array( 'I.J.', 'D-1005', 'Swim Lessons', 'Location 2', array( 'social' ), 'active' ),
		);
		foreach ( $kids as $key => $d ) {
			$k[ $key ] = Permitly_DB::save_youth(
				array(
					'initials' => $d[0],
					'reg_id'   => $d[1],
					'program'  => $d[2],
					'location' => $d[3],
					'uses'     => $d[4],
					'status'   => $d[5],
					'source'   => 'demo',
				)
			);
		}

		$tag = function ( $n, $source, $minor, $kid_keys, $program, $offsite = array() ) use ( $img, $k ) {
			if ( empty( $img[ $n ] ) ) {
				return;
			}
			$id = $img[ $n ];
			update_post_meta( $id, '_permitly_source', $source );
			if ( null !== $minor ) {
				update_post_meta( $id, '_permitly_minor', $minor );
			}
			update_post_meta( $id, '_permitly_program', $program );
			update_post_meta( $id, '_permitly_offsite', $offsite );
			$ids = array();
			foreach ( $kid_keys as $kk ) {
				$ids[] = $k[ $kk ];
			}
			Permitly_DB::set_links( $id, $ids );
			Permitly_Status::refresh( $id );
		};
		$tag( 'camp-tie-dye', 'program', 'yes', array( 'AB', 'CD' ), 'Summer Day Camp', array( 'social' ) );
		$tag( 'teen-lifeguard', 'program', 'yes', array( 'EF' ), 'Swim Lessons' );
		$tag( 'youth-basketball', 'program', 'yes', array( 'GH' ), 'Youth Sports', array( 'social', 'email', 'print' ) );
		$tag( 'swim-lessons', 'program', 'yes', array( 'IJ' ), 'Swim Lessons' );
		$tag( 'stock-family', 'stock', null, array(), '' );
		$tag( 'coach-meeting', 'program', 'adults', array(), 'Youth Sports' );
		$tag( 'unknown-kid', 'program', 'yes', array(), 'Summer Day Camp' );
		if ( ! empty( $img['preschool-art'] ) ) {
			Permitly_Status::refresh( $img['preschool-art'] ); // Left unreviewed on purpose.
		}

		$html = '<p>This is a Permitly test page with AI-generated example photos (no real children). Images that are not cleared for the website are swapped for a placeholder when enforcement is on.</p>';
		foreach ( $names as $n ) {
			if ( empty( $img[ $n ] ) ) {
				continue;
			}
			$id    = $img[ $n ];
			$html .= '<figure class="permitly-demo-fig">' . wp_get_attachment_image( $id, 'large', false, array( 'class' => 'wp-image-' . $id ) ) . '<figcaption>' . esc_html( str_replace( '-', ' ', $n ) ) . '</figcaption></figure>' . "\n";
		}
		$page = wp_insert_post(
			array(
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'post_title'    => 'Permitly Demo: Program Page',
				'post_name'     => 'permitly-demo',
				'post_content'  => $html,
				'post_password' => self::PASSWORD,
			)
		);
		$form = ! permitly_pro_active() ? 0 : wp_insert_post(
			array(
				'post_type'     => 'page',
				'post_status'   => 'publish',
				'post_title'    => 'Permitly Demo: Parent Consent Form',
				'post_name'     => 'permitly-demo-form',
				'post_content'  => '[permitly_form]',
				'post_password' => self::PASSWORD,
			)
		);
		foreach ( array_filter( array( $page, $form ) ) as $p ) {
			update_post_meta( $p, '_permitly_test', '1' );
			update_post_meta( $p, '_permitly_demo', '1' );
		}
		if ( ! empty( $img['teen-lifeguard'] ) ) {
			set_post_thumbnail( $page, $img['teen-lifeguard'] );
		}

		Permitly_DB::revoke_youth( $k['GH'] );
		Permitly_Cron::run( true );

		$demo = array(
			'images' => $img,
			'kids'   => $k,
			'page'   => $page,
			'form'   => $form,
		);
		update_option( 'permitly_demo', $demo, false );
		permitly_log( 'demo_created', 'plugin', 0, count( $img ) . ' mock photos, ' . count( $k ) . ' fake children, ' . ( $form ? '2' : '1' ) . ' password-protected test page(s)' );
		return $demo;
	}
}
