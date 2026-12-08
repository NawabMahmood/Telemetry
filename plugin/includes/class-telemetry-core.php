<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-settings.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-scheduler.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-preflight.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-mediatailor.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-admin.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-ops.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-export.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-public.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-rights.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-asrun.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-campaigns.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-suggest.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-coach.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-easy.php';
require_once TELEMETRY_PLUGIN_DIR . 'includes/class-telemetry-publish.php';

class Telemetry_Core {

    public function init() {
        $admin = new Telemetry_Admin();
        $export = new Telemetry_Export();

        add_action( 'admin_menu', [ $admin, 'register_menus' ] );
        add_action( 'admin_enqueue_scripts', [ $admin, 'enqueue_assets' ] );

        // Light / dark theme: the body class picks it, the top-bar switch saves it per user
        add_filter( 'admin_body_class', [ $admin, 'body_class' ] );
        add_action( 'wp_ajax_telemetry_set_theme', [ $admin, 'handle_set_theme' ] );
        
        // Register URL probe AJAX verification endpoint
        add_action( 'wp_ajax_telemetry_probe_url', [ $this, 'handle_url_probe' ] );

        // Live schedule preview for the workspace (uses the same engine as the exports)
        add_action( 'wp_ajax_telemetry_preview_schedule', [ $admin, 'handle_schedule_preview' ] );

        // Library search for the workspace's "find an asset" boxes
        add_action( 'wp_ajax_telemetry_library_search', [ $admin, 'handle_library_search' ] );
        add_action( 'wp_ajax_telemetry_suggest', [ 'Telemetry_Suggest', 'handle_ajax' ] );
        add_action( 'wp_ajax_telemetry_coach', [ 'Telemetry_Coach', 'handle_ajax' ] );
        add_action( 'wp_ajax_telemetry_fill', [ 'Telemetry_Easy', 'handle_fill' ] );
        add_action( 'wp_ajax_telemetry_search', [ 'Telemetry_Easy', 'handle_search' ] );
        add_action( 'wp_ajax_telemetry_publish', [ 'Telemetry_Easy', 'handle_publish' ] );
        add_action( 'wp_ajax_telemetry_publish_send', [ 'Telemetry_Publish', 'handle_ajax' ] );   // Check and Publish, when an endpoint is set
        add_action( 'admin_init', [ 'Telemetry_Easy', 'process_posts' ] );
        add_action( 'admin_init', [ $admin, 'process_settings_saves' ] );   // before the page prints, so a new theme shows at once

        // Library "Verify durations": list the assets, then save the measured lengths
        add_action( 'wp_ajax_telemetry_library_verify_targets', [ $admin, 'handle_library_verify_targets' ] );
        add_action( 'wp_ajax_telemetry_library_verify_apply', [ $admin, 'handle_library_verify_apply' ] );

        // Day editor: Autofill writes breaks and B-roll into a custom day's empty time
        add_action( 'wp_ajax_telemetry_day_autofill', [ $admin, 'handle_day_autofill' ] );

        // Public shortcodes: [telemetry_guide] and [telemetry_player]
        Telemetry_Public::init();

        // Operations: the nightly link check (WP-Cron) and the channel backup download
        add_action( Telemetry_Ops::CRON_HOOK, [ 'Telemetry_Ops', 'run_nightly' ] );
        add_action( 'admin_init', [ 'Telemetry_Ops', 'ensure_cron' ] );
        add_action( 'admin_post_telemetry_backup', [ 'Telemetry_Ops', 'handle_backup_download' ] );
        add_action( 'admin_post_telemetry_asrun_csv', [ 'Telemetry_AsRun', 'handle_csv' ] );
    }

    /** AJAX: checks one stream URL (used by pre-flight and the row "Check" button). */
    public function handle_url_probe() {
        check_ajax_referer( 'telemetry_probe_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized', 403 );
        }
        if ( session_status() === PHP_SESSION_ACTIVE ) session_write_close(); // let parallel checks run

        $url      = isset( $_POST['url'] ) ? trim( wp_unslash( $_POST['url'] ) ) : '';
        $expected = isset( $_POST['expected'] ) ? intval( $_POST['expected'] ) : 0;
        if ( $url === '' ) wp_send_json_error( 'Empty URL', 400 );

        wp_send_json_success( Telemetry_Preflight::probe( $url, $expected ) );
    }
}