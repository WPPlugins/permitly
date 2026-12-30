<?php

/**
 * Plugin Name:       Permitly
 * Plugin URI:        https://permitlyplugin.com/
 * Description:       Photo and media consent for organizations that feature children. Links every photo and video to the children in it and their parents' consent, and keeps anything without consent off your site. Ready for California AB 2007.
 * Version:           0.7.29
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Ostara Ventures LLC
 * Author URI:        https://ostaraventures.co/about/
 * License:           GPL-2.0-or-later
 * Text Domain:       permitly
 *
 * Permitly never deletes, moves or edits an image, a post or a page.
 * Turning it off (pause switch or deactivation) restores the site exactly as it was.
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( defined( 'PERMITLY_FILE' ) && 'permitly' !== basename( dirname( PERMITLY_FILE ) ) && 'permitly-premium' !== basename( dirname( PERMITLY_FILE ) ) ) {
    // A copy from before the rename (folder consent-guard) is already running. Stay off so the two never clash, and say so.
    add_action( 'admin_notices', function () {
        if ( current_user_can( 'activate_plugins' ) ) {
            echo '<div class="notice notice-warning"><p><b>Permitly:</b> an older copy of Permitly (folder consent-guard) is still active, so this copy is waiting. Deactivate and delete the older copy, and this one takes over with all your consent records.</p></div>';
        }
    } );
    return;
}
if ( function_exists( 'permitly_fs' ) ) {
    // The free and Pro builds share this file. When both are installed, the one being activated takes over.
    permitly_fs()->set_basename( false, __FILE__ );
} else {
    /**
     * DO NOT REMOVE THIS IF, IT IS ESSENTIAL FOR THE
     * `function_exists` CALL ABOVE TO PROPERLY WORK.
     */
    if ( !function_exists( 'permitly_fs' ) ) {
        /** Freemius: licensing, checkout and updates for Pro. */
        function permitly_fs() {
            global $permitly_fs;
            if ( !isset( $permitly_fs ) ) {
                require_once dirname( __FILE__ ) . '/vendor/freemius/start.php';
                $permitly_fs = fs_dynamic_init( array(
                    'id'               => '43317',
                    'slug'             => 'permitly',
                    'premium_slug'     => 'permitly-premium',
                    'type'             => 'plugin',
                    'public_key'       => 'pk_04b0795ee6cad76575bb038ea46d1',
                    'is_premium'       => false,
                    'premium_suffix'   => 'Pro',
                    'has_addons'       => false,
                    'has_paid_plans'   => true,
                    'is_org_compliant' => true,
                    'menu'             => array(
                        'slug'       => 'permitly',
                        'first-path' => 'admin.php?page=permitly',
                        'support'    => false,
                        'contact'    => true,
                        'pricing'    => false,
                    ),
                    'is_live'          => true,
                ) );
            }
            return $permitly_fs;
        }

        permitly_fs();
        // The optional "View Plugins & Themes List" permission starts switched off (WordPress.org guideline 9).
        permitly_fs()->add_filter( 'permission_extensions_default', '__return_false' );
        // Every buy or renew link goes to the website's pricing page, where the buyer must tick the
        // automatic renewal consent box before the checkout opens (California ARL).
        permitly_fs()->add_filter( 'pricing_url', 'permitly_pricing_url' );
        permitly_fs()->add_filter( 'checkout_url', 'permitly_pricing_url' );
        do_action( 'permitly_fs_loaded' );
    }
    if ( !function_exists( 'permitly_pricing_url' ) ) {
        /** The public pricing page, the only place Pro is bought. */
        function permitly_pricing_url() {
            return 'https://permitlyplugin.com/#pricing';
        }

    }
    define( 'PERMITLY_VERSION', '0.7.29' );
    define( 'PERMITLY_DB_VERSION', '6' );
    define( 'PERMITLY_FILE', __FILE__ );
    define( 'PERMITLY_DIR', plugin_dir_path( __FILE__ ) );
    define( 'PERMITLY_URL', plugin_dir_url( __FILE__ ) );
    require_once PERMITLY_DIR . 'includes/class-permitly-db.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-settings.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-status.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-usage.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-media.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-enforce.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-testpages.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-cron.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-admin.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-demo.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-cache.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-sort.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-help.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-lapse.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-links.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-refstore.php';
    require_once PERMITLY_DIR . 'includes/class-permitly-unmatched.php';
    register_activation_hook( __FILE__, array('Permitly_DB', 'activate') );
    register_deactivation_hook( __FILE__, array('Permitly_Cron', 'unschedule') );
    permitly_fs()->add_action( 'after_uninstall', 'permitly_uninstall_cleanup' );
    add_action( 'plugins_loaded', function () {
        Permitly_DB::migrate_prefix();
        Permitly_DB::maybe_upgrade();
        Permitly_Settings::migrate();
        Permitly_Media::init();
        Permitly_Sort::init();
        Permitly_Enforce::init();
        Permitly_TestPages::init();
        Permitly_Cron::init();
        Permitly_Cache::init();
        Permitly_Refstore::init();
        // Photo and roster clean-up runs whether or not Pro is active.
        Permitly_Links::init();
        // Private link pages (photo, renewal, confirmation) are never cached.
        if ( is_admin() ) {
            Permitly_Admin::init();
            Permitly_Help::init();
            Permitly_Lapse::init();
            Permitly_Unmatched::init();
        }
    } );
    /**
     * If the consent form page exists but Pro is not active, show visitors nothing instead of the raw shortcode.
     */
    add_action( 'init', function () {
        if ( !shortcode_exists( 'permitly_form' ) ) {
            $permitly_free_form = function () {
                if ( current_user_can( 'manage_options' ) ) {
                    return '<p><em>The parent consent form needs Permitly Pro with an active license. Only administrators see this note; parents see a short message with your revocation email.</em></p>';
                }
                $rev = Permitly_Settings::get( 'revocation_email' );
                $org = Permitly_Settings::get( 'org_name' );
                return '<p>The online photo and media consent form is not available right now.' . (( $rev ? ' To give, renew, change or revoke your child\'s consent, please email <a href="mailto:' . esc_attr( $rev ) . '">' . esc_html( $rev ) . '</a>' . (( $org ? ' and ' . esc_html( $org ) . ' will take care of it' : '' )) . '.' : '' )) . '</p>';
            };
            add_shortcode( 'permitly_form', $permitly_free_form );
            add_shortcode( 'consent_guard_form', $permitly_free_form );
            // Name before the rename to Permitly; still works.
        }
    }, 99 );
    if ( !function_exists( 'permitly_pro_active' ) ) {
        /** True when Permitly Pro is installed with an active license. */
        function permitly_pro_active() {
            return (bool) apply_filters( 'permitly_pro_active', false );
        }

    }
    if ( !function_exists( 'permitly_is_tracked' ) ) {
        /** Media Permitly tracks consent for: images and videos in the Media Library. */
        function permitly_is_tracked(  $id  ) {
            if ( !$id ) {
                return false;
            }
            $mime = (string) get_post_mime_type( $id );
            return 0 === strpos( $mime, 'image/' ) || 0 === strpos( $mime, 'video/' );
        }

    }
    if ( !function_exists( 'permitly_log' ) ) {
        /** Write one line to the audit log. */
        function permitly_log(
            $action,
            $object_type = '',
            $object_id = 0,
            $details = ''
        ) {
            Permitly_DB::log(
                $action,
                $object_type,
                $object_id,
                $details
            );
        }

    }
    if ( !function_exists( 'permitly_uninstall_cleanup' ) ) {
        /**
         * Runs after the plugin is deleted from the Plugins screen.
         * Consent records are kept unless "Delete all consent data" was turned on in Settings.
         * Images and pages are never touched either way.
         */
        function permitly_uninstall_cleanup() {
            if ( permitly_other_copy_installed() ) {
                return;
                // The free or Pro copy is still installed (even if inactive): it keeps using the same data.
            }
            if ( is_multisite() ) {
                foreach ( get_sites( array(
                    'fields' => 'ids',
                    'number' => 0,
                ) ) as $blog_id ) {
                    switch_to_blog( $blog_id );
                    permitly_uninstall_site();
                    restore_current_blog();
                }
            } else {
                permitly_uninstall_site();
            }
        }

        /**
         * Another copy of Permitly (free or Pro, active or not) still on disk besides the one being deleted. The
         * plugin list is cached for the whole request, and deleting free and Pro together uninstalls them one after
         * the other in one request, so each copy is counted only if its main file still exists. The copy being
         * deleted is still on disk while its uninstall runs, so "another copy" means two or more on disk; the last
         * copy to go always cleans up.
         */
        function permitly_other_copy_installed() {
            if ( !function_exists( 'get_plugins' ) ) {
                require_once ABSPATH . 'wp-admin/includes/plugin.php';
            }
            $on_disk = 0;
            foreach ( get_plugins() as $file => $data ) {
                if ( 'permitly.php' === basename( $file ) && 'permitly' === ($data['TextDomain'] ?? '') || 'consent-guard.php' === basename( $file ) && 'consent-guard' === ($data['TextDomain'] ?? '') ) {
                    // Also a copy from before the rename.
                    $main = trailingslashit( dirname( plugin_dir_path( __FILE__ ) ) ) . $file;
                    // The plugins folder, from this file.
                    clearstatcache( true, $main );
                    $on_disk += ( file_exists( $main ) ? 1 : 0 );
                }
            }
            return $on_disk > 1;
        }

        /** One site's cleanup. Consent data only goes when "Delete all consent data" is on for that site. */
        function permitly_uninstall_site() {
            global $wpdb;
            $settings = get_option( 'permitly_settings' );
            wp_clear_scheduled_hook( 'permitly_nightly_check' );
            wp_clear_scheduled_hook( 'permitly_hub_sync' );
            wp_clear_scheduled_hook( 'permitly_photo_events_daily' );
            wp_clear_scheduled_hook( 'permitly_sort_sweep' );
            // Always safe to remove: caches and temporary values.
            foreach ( array(
                'permitly_usage_index',
                'permitly_usage_global',
                'permitly_url_map',
                'permitly_breaker_snapshot',
                'permitly_breaker_hold',
                'permitly_last_check',
                'permitly_unmatched',
                'permitly_unmatched_marks'
            ) as $o ) {
                delete_option( $o );
            }
            // Held parent emails, the forms-per-hour counters, the flood notes and kept-photo tickets.
            $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'permitly\\_mailhold\\_%' OR option_name LIKE 'permitly\\_mailsending\\_%' OR option_name LIKE 'permitly\\_forms\\_h\\_%' OR option_name LIKE 'permitly\\_flood\\_%' OR option_name LIKE 'permitly\\_refkept\\_%' OR option_name LIKE 'permitly\\_savefail\\_%'" );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_permitly\\_%' OR option_name LIKE '\\_transient\\_timeout\\_permitly\\_%' OR option_name LIKE '\\_transient\\_permitly\\_pro\\_%' OR option_name LIKE '\\_transient\\_timeout\\_permitly\\_pro\\_%'" );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            delete_post_meta_by_key( '_permitly_elementor_before' );
            // Reference photos and their folder always go: without the plugin nothing could protect, expire or delete
            // them. Events and rosters go only with "Delete all consent data". Only files the plugin created are removed.
            if ( !class_exists( 'Permitly_Refstore' ) ) {
                require_once __DIR__ . '/includes/class-permitly-refstore.php';
            }
            Permitly_Refstore::uninstall( is_array( $settings ) && !empty( $settings['delete_data'] ) );
            if ( !is_array( $settings ) || empty( $settings['delete_data'] ) ) {
                return;
            }
            if ( class_exists( 'Permitly_Demo' ) ) {
                Permitly_Demo::remove();
            }
            foreach ( array(
                'youth',
                'links',
                'tasks',
                'log',
                'history'
            ) as $t ) {
                $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'permitly_' . $t ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
            }
            foreach ( array(
                '_permitly_source',
                '_permitly_minor',
                '_permitly_program',
                '_permitly_location',
                '_permitly_license',
                '_permitly_offsite',
                '_permitly_status',
                '_permitly_test',
                '_permitly_batch_user',
                '_permitly_batch_at',
                '_permitly_page_reviewed',
                '_permitly_standin',
                '_permitly_standins',
                '_permitly_filehash',
                '_permitly_demo',
                '_permitly_parents',
                '_permitly_sorted',
                '_permitly_people',
                '_permitly_skip'
            ) as $k ) {
                delete_post_meta_by_key( $k );
            }
            foreach ( array(
                'permitly_settings',
                'permitly_db_version',
                'permitly_db_upgrading',
                'permitly_0710_swept',
                'permitly_demo',
                'permitly_pro_db',
                'permitly_lists_rev',
                'permitly_embeds_hidden',
                'permitly_embeds_ok',
                'permitly_hub',
                'permitly_form_langs',
                'permitly_lang_overrides',
                'permitly_lang_reviewed',
                'permitly_lang_en_changed',
                'permitly_lang_src',
                'permitly_lang_ai',
                'permitly_translate_auto',
                'permitly_terms_ack',
                'permitly_cap_over_since',
                'permitly_sort_cursor',
                'permitly_people',
                'permitly_qr_sign_lowc'
            ) as $o ) {
                delete_option( $o );
            }
            $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'permitly\\_notice\\_%'" );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'permitly\\_link\\_%'" );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }

    }
}