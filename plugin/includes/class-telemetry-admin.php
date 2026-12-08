<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Admin — the admin screens (controller) and their form saves.
 *
 * Channel data is read only through Telemetry_Scheduler::load_channels() /
 * load_channel(), and schedules are built here and handed to the views, which only
 * render. Every handler checks the capability itself as well as its nonce.
 */
class Telemetry_Admin {

    const CAP           = 'manage_options';
    const VERIFY_OPTION = 'telemetry_library_verify_report';
    const TEMPLATE_OPTION = 'telemetry_day_templates';   // [channel_key => [id => {name, items}]]: named day layouts

    /** The database error from the last failed save, for the notice. */
    private $last_db_error = '';
    const MAX_DAYS      = 366;
    const MAX_BLOCK_HRS = 168;
    const THEME_META    = 'telemetry_theme';           // user meta: light | dark (no value = match system)
    const THEMES        = [ 'system', 'light', 'dark' ];
    const SKIN_META     = 'telemetry_skin';            // user meta: one of skins(), 'standard', or no value for the default
    const DEFAULT_SKIN  = 'streamingidiot';            // the look a person gets until they choose another
    const SCREEN_ID     = 'toplevel_page_xmltv-generator';

    /** The current user's color theme: light, dark, or system (the default). */
    public static function theme_pref( $user_id = 0 ) {
        $v = get_user_meta( $user_id ?: get_current_user_id(), self::THEME_META, true );
        return in_array( $v, self::THEMES, true ) ? $v : 'system';
    }

    /**
     * admin_body_class: tm-theme-{light|dark|system} on Telemetry screens, so the
     * stylesheet picks the theme before anything paints (no flash of the wrong one).
     */
    public function body_class( $classes ) {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== self::SCREEN_ID ) return $classes;
        $skin = self::skin_pref();
        return $classes . ' tm-theme-' . self::theme_pref() . ( $skin !== '' ? ' tm-skin-' . $skin : '' ) . ( Telemetry_Settings::get( 'plain_words' ) ? ' tm-plain' : '' ) . ' ';
    }

    /* ------------------------------------------------------------------ *
     * Settings screen (view=settings)
     * ------------------------------------------------------------------ */

    /** Messages from a save, shown when the page prints (the save itself runs earlier). */
    private $settings_notices = [];

    /**
     * Saves the Settings screen. Hooked to admin_init so it runs before the page is
     * printed: a new theme or time zone then applies to this very page load.
     */
    public function process_settings_saves() {
        if ( ( $_GET['page'] ?? '' ) !== 'xmltv-generator' || ( $_GET['view'] ?? '' ) !== 'settings' ) return;
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_settings_nonce'] ) ) return;
        if ( ! current_user_can( self::CAP ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_settings_nonce'] ) ), 'telemetry_settings' ) ) {
            $this->settings_notices[] = [ 'error', 'Nothing was saved because this page had been open too long. Reload it and try again.' ];
            return;
        }
        $uid = get_current_user_id();

        if ( isset( $_POST['telemetry_save_app'] ) ) {
            // Appearance (per user)
            $theme = sanitize_key( wp_unslash( $_POST['tm_mode'] ?? 'system' ) );
            if ( in_array( $theme, self::THEMES, true ) ) { if ( $theme === 'system' ) delete_user_meta( $uid, self::THEME_META ); else update_user_meta( $uid, self::THEME_META, $theme ); }
            $skin = sanitize_key( wp_unslash( $_POST['tm_skin'] ?? 'standard' ) );
            update_user_meta( $uid, self::SKIN_META, isset( self::skins()[ $skin ] ) ? $skin : 'standard' );
            // Guidance (tips per user, suggestions for everyone)
            $coach = Telemetry_Coach::state();
            $coach['off'] = empty( $_POST['tm_tips'] );
            update_user_meta( $uid, Telemetry_Coach::META, $coach );
            // General
            $in = wp_unslash( $_POST['s'] ?? [] );
            $in = is_array( $in ) ? $in : [];
            $in['suggestions'] = ! empty( $_POST['s']['suggestions'] );
            $in['plain_words'] = ! empty( $_POST['s']['plain_words'] );
            Telemetry_Settings::save( $in );
            $msg = 'Settings saved.';
            if ( Telemetry_Settings::owns_timezone() && isset( $_POST['tm_timezone'] ) ) {
                $tz  = sanitize_text_field( wp_unslash( $_POST['tm_timezone'] ) );
                $was = wp_timezone()->getName();
                if ( $tz !== Telemetry_Settings::chosen_timezone() ) {
                    if ( ! Telemetry_Settings::set_timezone( $tz ) ) $this->settings_notices[] = [ 'warning', 'That time zone wasn\'t recognized, so it was left as ' . esc_html( $was ) . '.' ];
                    elseif ( wp_timezone()->getName() !== $was ) $msg .= ' The time zone is now ' . str_replace( '_', ' ', wp_timezone()->getName() ) . ': every schedule keeps its clock times and moves to the new zone.';
                }
            }
            Telemetry_Ops::log( 'Changed the settings' );
            $this->settings_notices[] = [ 'success', esc_html( $msg ) ];
        } elseif ( isset( $_POST['telemetry_restart_tips'] ) ) {
            update_user_meta( $uid, Telemetry_Coach::META, [ 'off' => false, 'skipped' => [], 'seen' => [] ] );
            $this->settings_notices[] = [ 'success', 'The next-step tips start over from the first step.' ];
        } elseif ( isset( $_POST['telemetry_save_channel_settings'] ) ) {
            $key = sanitize_title( wp_unslash( $_POST['channel'] ?? '' ) );
            $old = Telemetry_Scheduler::load_channel( $key );
            if ( ! $old ) { $this->settings_notices[] = [ 'error', 'That channel no longer exists.' ]; return; }
            $date = self::valid_date( sanitize_text_field( wp_unslash( $_POST['xmltv_start_date'] ?? '' ) ) );
            $time = self::valid_time( sanitize_text_field( wp_unslash( $_POST['xmltv_start_time'] ?? '' ) ) );
            if ( $date === null ) $this->settings_notices[] = [ 'warning', 'The start date wasn\'t a valid date, so the previous one was kept.' ];
            if ( $time === null ) $this->settings_notices[] = [ 'warning', 'The start time wasn\'t a valid time, so the previous one was kept.' ];
            $name = self::fit( sanitize_text_field( wp_unslash( $_POST['xmltv_channel_name'] ?? '' ) ), 255 );
            $id   = self::fit( sanitize_text_field( wp_unslash( $_POST['xmltv_channel_id'] ?? '' ) ), 100 );
            $yes_no = function ( $k ) { return ( wp_unslash( $_POST[ $k ] ?? 'no' ) === 'yes' ) ? 'yes' : 'no'; };
            $row = [
                'channel_id'           => $id !== '' ? $id : (string) $old['id'],
                'channel_name'         => $name !== '' ? $name : (string) $old['name'],
                'start_date'           => $date ?? ( $old['start_date'] ?: wp_date( 'Y-m-d' ) ),
                'start_time'           => $time ?? ( $old['start_time'] ?: '00:00:00' ),
                'days'                 => max( 1, min( self::MAX_DAYS, intval( $_POST['xmltv_days'] ?? 7 ) ) ),
                'block_duration_hours' => max( 0.5, min( self::MAX_BLOCK_HRS, floatval( $_POST['xmltv_block_duration_hours'] ?? 4 ) ) ),
                'broll_enable'         => $yes_no( 'xmltv_broll_enable' ),
                'interstitials_enable' => $yes_no( 'xmltv_interstitials_enable' ),
                'promo_interval'       => max( 0, min( 1440, intval( $_POST['xmltv_promo_interval'] ?? 30 ) ) ),
                'commercial_interval'  => max( 0, min( 1440, intval( $_POST['xmltv_commercial_interval'] ?? 15 ) ) ),
            ];
            // The lists (sequence, breaks, B-roll, fixed events) are edited on the Schedule screen and pass through untouched.
            if ( ! $this->save_channel( $key, $row, Telemetry_Ops::snapshot_of( $old )['lists'] ) ) {
                $this->settings_notices[] = [ 'error', 'Nothing was saved: the database reported an error (' . esc_html( $this->last_db_error ) . ').' ];
                return;
            }
            Telemetry_Ops::remember( $key, $old );   // so History on the Schedule screen can undo it
            $rules = wp_unslash( $_POST['rules'] ?? [] );
            $keep  = Telemetry_Ops::rules( $key );
            if ( Telemetry_Settings::owns_timezone() ) $rules['public'] = $keep['public'] ? 'yes' : 'no';   // not shown in the desktop app
            Telemetry_Ops::save_rules( $key, is_array( $rules ) ? $rules : [] );
            if ( isset( $_POST['mt'] ) && is_array( $_POST['mt'] ) ) {
                $mt_in  = wp_unslash( $_POST['mt'] );
                $mt_old = Telemetry_MediaTailor::get_settings( $key );
                // An unusable region or name keeps the one in use (a wrong one would create a second channel in AWS).
                if ( ! preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', strtolower( trim( (string) ( $mt_in['region'] ?? '' ) ) ) ) ) { $mt_in['region'] = $mt_old['region']; $this->settings_notices[] = [ 'warning', 'The AWS region wasn\'t one like us-east-1, so ' . esc_html( $mt_old['region'] ) . ' was kept.' ]; }
                if ( Telemetry_MediaTailor::name( (string) ( $mt_in['channel_name'] ?? '' ) ) === '' ) $mt_in['channel_name'] = $mt_old['channel_name'];
                Telemetry_MediaTailor::save_settings( $key, array_merge( $mt_old, $mt_in ) );
            }
            if ( isset( $_POST['pub'] ) && is_array( $_POST['pub'] ) ) {
                $pub_note = Telemetry_Publish::save_settings( $key, wp_unslash( $_POST['pub'] ) );   // the key is kept apart from the MediaTailor settings
                if ( $pub_note !== '' ) $this->settings_notices[] = [ 'warning', esc_html( $pub_note ) ];
            }
            Telemetry_Ops::log( 'Changed the channel settings', $key );
            $this->settings_notices[] = [ 'success', 'Saved the settings for ' . esc_html( $row['channel_name'] ) . '. Its sequence and lists are unchanged.' ];
            $channel = Telemetry_Scheduler::load_channel( $key );
            if ( $channel ) {
                list( $f, $u ) = Telemetry_Scheduler::guide_window( $channel );
                foreach ( array_slice( Telemetry_Scheduler::build_window( $channel, $f, $u )['warnings'], 0, 3 ) as $w ) $this->settings_notices[] = [ 'warning', '<strong>Schedule:</strong> ' . esc_html( $w ) ];
            }
        }
    }

    private function render_settings_view() {
        foreach ( $this->settings_notices as $n ) self::notice( $n[0], $n[1] );
        $channels = Telemetry_Scheduler::load_channels();
        $key      = isset( $_REQUEST['channel'] ) ? sanitize_title( wp_unslash( $_REQUEST['channel'] ) ) : '';
        if ( ! isset( $channels[ $key ] ) ) $key = $channels ? array_key_first( $channels ) : '';
        $channel  = $key !== '' ? $channels[ $key ] : null;
        $rules    = $key !== '' ? Telemetry_Ops::rules( $key ) : [];
        $mt       = $key !== '' ? Telemetry_MediaTailor::get_settings( $key ) : [];
        $pub      = $key !== '' ? Telemetry_Publish::status( $key ) : [];   // never the key itself
        $settings = Telemetry_Settings::all();
        $mode     = self::theme_pref();
        $skin     = self::skin_pref();
        $skins    = self::skins();
        $tips_on  = ! Telemetry_Coach::state()['off'];
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-settings.php';
    }

    /** The themes carried over from StreamScope: name => {label, scheme, swatch}. */
    public static function skins() {
        static $skins = null;
        if ( $skins === null ) {
            $f = TELEMETRY_PLUGIN_DIR . 'includes/skins.php';
            // Telemetry's own theme first, then the ones carried over from StreamScope.
            $skins = [ 'streamingidiot' => [ 'label' => 'Streaming Idiot', 'scheme' => '', 'swatch' => [ '#0e1030', '#191d4a', '#fb923c' ] ] ]
                + ( is_readable( $f ) ? (array) include $f : [] );
        }
        return $skins;
    }

    /** The user's theme: a key of skins(), or '' for Standard. */
    public static function skin_pref( $user_id = 0 ) {
        $v = (string) get_user_meta( $user_id ?: get_current_user_id(), self::SKIN_META, true );
        if ( $v === 'standard' ) return '';                                  // chosen on purpose
        if ( isset( self::skins()[ $v ] ) ) return $v;
        return isset( self::skins()[ self::DEFAULT_SKIN ] ) ? self::DEFAULT_SKIN : '';   // nothing chosen yet
    }

    /** AJAX: saves the top-bar theme choice for the current user. Nonce `telemetry_theme`. */
    public function handle_set_theme() {
        check_ajax_referer( 'telemetry_theme', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );
        if ( isset( $_POST['skin'] ) ) {   // a StreamScope theme, or "standard" to go back
            $skin = sanitize_key( wp_unslash( $_POST['skin'] ) );
            if ( $skin === 'standard' || $skin === '' ) update_user_meta( get_current_user_id(), self::SKIN_META, 'standard' );
            elseif ( isset( self::skins()[ $skin ] ) ) update_user_meta( get_current_user_id(), self::SKIN_META, $skin );
            else wp_send_json_error( 'Unknown theme', 400 );
            wp_send_json_success( [ 'skin' => $skin ] );
        }
        $theme = sanitize_key( wp_unslash( $_POST['theme'] ?? '' ) );
        if ( ! in_array( $theme, self::THEMES, true ) ) wp_send_json_error( 'Unknown theme', 400 );
        // "Match system" is the default, so it's stored as no value at all.
        if ( $theme === 'system' ) delete_user_meta( get_current_user_id(), self::THEME_META );
        else update_user_meta( get_current_user_id(), self::THEME_META, $theme );
        wp_send_json_success( [ 'theme' => $theme ] );
    }

    public function register_menus() {
        add_menu_page( 'Telemetry', 'Telemetry', self::CAP, 'xmltv-generator', [ $this, 'render_main_page' ], 'dashicons-video-alt3', 80 );
    }

    public function enqueue_assets( $hook_suffix ) {
        if ( $hook_suffix !== self::SCREEN_ID ) return;

        wp_dequeue_script( 'wp-components' );
        wp_dequeue_style( 'wp-components' );
        wp_dequeue_script( 'wp-editor' );
        wp_dequeue_script( 'wp-a11y' );

        // Version each asset by its file time so browsers and caches pick up every update.
        $ver = function ( $rel ) {
            $f = TELEMETRY_PLUGIN_DIR . $rel;
            return TELEMETRY_VERSION . '.' . ( file_exists( $f ) ? filemtime( $f ) : '0' );
        };

        // Third-party libraries ship with the plugin (no CDN, no Google Fonts).
        wp_enqueue_style( 'telemetry-select2', TELEMETRY_PLUGIN_URL . 'assets/vendor/select2/select2.min.css', [], '4.1.0' );
        wp_enqueue_script( 'telemetry-select2', TELEMETRY_PLUGIN_URL . 'assets/vendor/select2/select2.min.js', [ 'jquery-core' ], '4.1.0', true );
        wp_enqueue_script( 'telemetry-hls', TELEMETRY_PLUGIN_URL . 'assets/vendor/hls/hls.min.js', [], $ver( 'assets/vendor/hls/hls.min.js' ), true );

        wp_enqueue_style( 'telemetry-admin-css', TELEMETRY_PLUGIN_URL . 'assets/css/telemetry-admin.css', [], $ver( 'assets/css/telemetry-admin.css' ) );
        wp_enqueue_style( 'telemetry-skins-css', TELEMETRY_PLUGIN_URL . 'assets/css/telemetry-skins.css', [ 'telemetry-admin-css' ], $ver( 'assets/css/telemetry-skins.css' ) );
        wp_enqueue_style( 'telemetry-skin-si-css', TELEMETRY_PLUGIN_URL . 'assets/css/telemetry-skin-si.css', [ 'telemetry-skins-css' ], $ver( 'assets/css/telemetry-skin-si.css' ) );

        wp_register_script( 'telemetry-engine-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-engine.js', [ 'jquery-core', 'telemetry-select2' ], $ver( 'assets/js/telemetry-engine.js' ), true );
        wp_localize_script( 'telemetry-engine-js', 'telemetryData', [
            'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
            'probeNonce'   => wp_create_nonce( 'telemetry_probe_nonce' ),
            'previewNonce' => wp_create_nonce( 'telemetry_preview_nonce' ),
            'libraryNonce' => wp_create_nonce( 'telemetry_library_search' ),
            'verifyNonce'  => wp_create_nonce( 'telemetry_library_verify' ),
        ] );
        wp_enqueue_script( 'telemetry-engine-js' );

        wp_enqueue_script( 'telemetry-preflight-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-preflight.js', [ 'telemetry-engine-js' ], $ver( 'assets/js/telemetry-preflight.js' ), true );
        wp_enqueue_script( 'telemetry-theme-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-theme.js', [], $ver( 'assets/js/telemetry-theme.js' ), true );
        wp_enqueue_script( 'telemetry-coach-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-coach.js', [], $ver( 'assets/js/telemetry-coach.js' ), true );
        wp_enqueue_script( 'telemetry-easy-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-easy.js', [ 'telemetry-engine-js' ], $ver( 'assets/js/telemetry-easy.js' ), true );
        wp_localize_script( 'telemetry-easy-js', 'telemetryEasy', [ 'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( Telemetry_Easy::NONCE ), 'channel' => Telemetry_Easy::current_channel() ] );
        wp_localize_script( 'telemetry-theme-js', 'telemetryTheme', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'telemetry_theme' ),
        ] );
        if ( in_array( $_GET['view'] ?? '', [ '', 'workspace' ], true ) ) {
            wp_enqueue_script( 'telemetry-suggest-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-suggest.js', [ 'telemetry-engine-js' ], $ver( 'assets/js/telemetry-suggest.js' ), true );
        }
        if ( ( $_GET['view'] ?? '' ) === 'library' ) {
            wp_enqueue_script( 'telemetry-library-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-library.js', [ 'telemetry-engine-js' ], $ver( 'assets/js/telemetry-library.js' ), true );
        }
        if ( ( $_GET['view'] ?? '' ) === 'day' ) {
            wp_enqueue_script( 'telemetry-day-js', TELEMETRY_PLUGIN_URL . 'assets/js/telemetry-day.js', [ 'telemetry-engine-js' ], $ver( 'assets/js/telemetry-day.js' ), true );
            wp_localize_script( 'telemetry-day-js', 'telemetryDay', [
                'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
                'libraryNonce' => wp_create_nonce( 'telemetry_library_search' ),
                'dayNonce'     => wp_create_nonce( 'telemetry_day_ajax' ),
            ] );
        }
    }

    public function render_main_page() {
        if ( ! current_user_can( self::CAP ) ) wp_die( 'You do not have permission to use Telemetry.', 403 );
        $view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'workspace';
        foreach ( Telemetry_Easy::take_notices() as $n ) self::notice( $n[0], $n[1] );   // from the wizard, sample and paste-links posts

        if ( $view === 'grid' ) {
            $this->render_grid_view();
        } elseif ( $view === 'library' ) {
            $this->process_library_saves();
            $this->render_library_view();
        } elseif ( $view === 'manual' ) {
            require_once TELEMETRY_PLUGIN_DIR . 'views/admin-manual.php';
        } elseif ( $view === 'health' ) {
            Telemetry_Ops::process_health_posts();
            Telemetry_Ops::render_health_view();
        } elseif ( $view === 'home' ) {
            Telemetry_Easy::render_home();
        } elseif ( $view === 'settings' ) {
            $this->render_settings_view();
        } elseif ( $view === 'asrun' ) {
            Telemetry_AsRun::process_posts();
            Telemetry_AsRun::render_view();
        } elseif ( $view === 'campaigns' ) {
            Telemetry_Campaigns::process_posts();
            Telemetry_Campaigns::render_view();
        } elseif ( $view === 'day' ) {
            $this->process_day_saves();
            $this->render_day_view();
        } else {
            $this->process_workspace_saves();
            $this->render_workspace_view();
        }
    }

    /** The channel the request is about: ?channel= if it exists, else the first one, else null. */
    private static function active_key( array $channels ) {
        $k = isset( $_GET['channel'] ) ? sanitize_title( wp_unslash( $_GET['channel'] ) ) : '';
        return isset( $channels[ $k ] ) ? $k : array_key_first( $channels );
    }

    private static function base_url() {
        return remove_query_arg( [ 'xmltv_action', 'asset', '_wpnonce', 'delete_ch', 'view', 'block_slot', 'telemetry_export', 'type', 'channel', 'date', 'zoom', 'slot', 'epg_date' ] );
    }

    private function render_workspace_view() {
        $channels = Telemetry_Scheduler::load_channels();
        $base_url = self::base_url();

        // First run: no channels yet, so show only the "create your first channel" screen.
        if ( empty( $channels ) ) {
            require_once TELEMETRY_PLUGIN_DIR . 'views/admin-welcome.php';
            return;
        }

        $saved_presets = get_option( 'xmltv_saved_presets', [] );
        $active_ch_key = self::active_key( $channels );
        $active_data   = $channels[ $active_ch_key ];

        $channel_id           = $active_data['id'] !== '' ? $active_data['id'] : 'my.channel.tv';
        $channel_name         = $active_data['name'] !== '' ? $active_data['name'] : 'My Custom Channel';
        $start_date           = $active_data['start_date'] ?: wp_date( 'Y-m-d' );
        $selected_start_time  = $active_data['start_time'] ?: '00:00:00';
        $days                 = $active_data['days'] ?: 7;
        $block_duration_hours = max( 0.5, floatval( $active_data['block_duration_hours'] ?: 4 ) );
        $broll_enable         = $active_data['broll_enable'];
        $interstitials_enable = $active_data['interstitials_enable'];
        $promo_interval       = intval( $active_data['promo_interval'] );
        $commercial_interval  = intval( $active_data['commercial_interval'] );

        $programs              = $active_data['programs'];
        $broll_programs        = $active_data['broll'];
        $interstitial_programs = $active_data['interstitials'];
        $fixed_programs        = $active_data['fixed'];

        // Feed links carry the channel's token, so they work in EPG apps and cron jobs.
        $xmltv_url   = Telemetry_Export::feed_url( $active_ch_key, 'xmltv' );
        $csv_url     = Telemetry_Export::feed_url( $active_ch_key, 'csv' );
        $m3u8_url    = Telemetry_Export::feed_url( $active_ch_key, 'm3u8' );
        $human_url   = Telemetry_Export::feed_url( $active_ch_key, 'human' );
        $ics_url     = Telemetry_Export::feed_url( $active_ch_key, 'ics' );
        $mt_url      = Telemetry_Export::feed_url( $active_ch_key, 'mediatailor' );
        $mt_json_url = Telemetry_Export::feed_url( $active_ch_key, 'mediatailor-json' );
        $mt_feed_url = $mt_url;

        $mt_settings = Telemetry_MediaTailor::get_settings( $active_ch_key );
        $mt_plan     = Telemetry_MediaTailor::build_plan( $active_data, $mt_settings );
        $onair       = Telemetry_Scheduler::on_air( $active_data );
        list( $guide_from, $guide_until ) = Telemetry_Scheduler::guide_window( $active_data );

        $rules    = Telemetry_Ops::rules( $active_ch_key );
        $versions = Telemetry_Ops::versions( $active_ch_key );

        // Series names in the library, for the rows' Series field.
        $series_names = [];
        foreach ( (array) get_option( 'xmltv_program_library', [] ) as $a ) {
            $n = is_array( $a ) ? trim( (string) ( $a['series'] ?? '' ) ) : '';
            if ( $n !== '' ) $series_names[ Telemetry_Scheduler::series_key( $n ) ] = $n;
        }
        natcasesort( $series_names );

        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-workspace.php';
    }

    /** Parses a Y-m-d date; null if it isn't a real date. */
    private static function valid_date( $v ) {
        $d = DateTime::createFromFormat( '!Y-m-d', (string) $v );
        $ok = $d && $d->format( 'Y-m-d' ) === $v && intval( $d->format( 'Y' ) ) >= Telemetry_Scheduler::MIN_YEAR && intval( $d->format( 'Y' ) ) <= 2100;
        return $ok ? $v : null;
    }

    /** Parses HH:MM[:SS]; returns HH:MM:SS or null. */
    private static function valid_time( $v ) {
        if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim( (string) $v ), $m ) ) return null;
        $h = intval( $m[1] ); $i = intval( $m[2] ); $s = intval( $m[3] ?? 0 );
        return ( $h < 24 && $i < 60 && $s < 60 ) ? sprintf( '%02d:%02d:%02d', $h, $i, $s ) : null;
    }

    public static function notice( $class, $html ) {
        echo '<div class="notice notice-' . esc_attr( $class ) . '"><p>' . $html . '</p></div>';
    }

    /**
     * True (after printing a notice) when a POST arrived with no fields at all: PHP drops
     * the whole body when it is larger than post_max_size, which otherwise looks like a
     * save that silently did nothing.
     */
    private static function post_was_dropped() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! empty( $_POST ) || ! empty( $_FILES ) ) return false;
        if ( intval( $_SERVER['CONTENT_LENGTH'] ?? 0 ) <= 0 ) return false;
        self::notice( 'error', 'Nothing was saved: the request was larger than this server accepts (PHP post_max_size is ' . esc_html( (string) ini_get( 'post_max_size' ) ) . '). Ask your host to raise it, or split the change into smaller saves.' );
        return true;
    }

    private function process_workspace_saves() {
        if ( self::post_was_dropped() ) return;
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['xmltv_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['xmltv_nonce'] ) ), 'xmltv_page_action' ) ) {
            self::notice( 'error', 'Nothing was saved because this page had been open too long. Reload it and try again.' );
            return;
        }
        if ( ! current_user_can( self::CAP ) ) return;

        global $wpdb;
        $channels      = Telemetry_Scheduler::load_channels();
        $active_ch_key = self::active_key( $channels );
        $saved_presets = get_option( 'xmltv_saved_presets', [] );

        // Creating a channel works even when there are none yet (first run).
        if ( isset( $_POST['telemetry_new_channel'] ) ) {
            $new_name = sanitize_text_field( wp_unslash( $_POST['new_channel_name'] ?? '' ) );
            $new_key  = sanitize_title( $new_name );
            // channel_key is varchar(100). A longer key was cut by the database (or refused),
            // and the channel then couldn't be opened under the key used in its links.
            if ( strlen( $new_key ) > 100 ) $new_key = sanitize_title( 'channel-' . substr( md5( $new_name ), 0, 12 ) );
            if ( $new_key === '' ) { self::notice( 'error', 'Give the channel a name with at least one letter or number.' ); return; }
            if ( isset( $channels[ $new_key ] ) ) { self::notice( 'warning', 'A channel with that name already exists.' ); return; }
            $ok = $wpdb->insert( "{$wpdb->prefix}telemetry_channels", [
                'channel_key' => $new_key, 'channel_id' => $new_key . '.tv', 'channel_name' => self::fit( $new_name, 255 ),
                'start_date' => wp_date( 'Y-m-d' ), 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => 4,
                'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15,
            ] );
            if ( $ok ) {
                $_GET['channel'] = $new_key;   // open the new channel
                Telemetry_Ops::log( 'Created the channel', $new_key, $new_name );
                self::notice( 'success', 'New channel created!' );
            } else {
                self::notice( 'error', 'The channel could not be created: ' . esc_html( $wpdb->last_error ) );
            }
            return;
        }

        if ( $active_ch_key === null ) return;   // everything below needs a channel

        $json_payload = [];
        if ( ! empty( $_POST['telemetry_json_payload'] ) ) {
            $decoded = json_decode( wp_unslash( $_POST['telemetry_json_payload'] ), true );
            if ( ! is_array( $decoded ) ) {
                // The lists arrive only in this field. Carrying on without them would save
                // four empty lists over the channel's schedule.
                self::notice( 'error', 'Nothing was saved: the schedule didn\'t arrive complete. Your previous schedule is unchanged. Reload the page and try again.' );
                return;
            }
            $json_payload = $decoded;
        }
        $prog_data         = $json_payload['programs'] ?? wp_unslash( $_POST['xmltv_programs'] ?? [] );
        $broll_data        = $json_payload['broll'] ?? wp_unslash( $_POST['xmltv_broll_programs'] ?? [] );
        $interstitial_data = $json_payload['interstitials'] ?? wp_unslash( $_POST['xmltv_interstitial_programs'] ?? [] );
        $fixed_data        = $json_payload['fixed'] ?? wp_unslash( $_POST['xmltv_fixed_programs'] ?? [] );

        if ( isset( $_POST['telemetry_delete_channel'] ) ) {
            if ( count( $channels ) < 2 ) { self::notice( 'warning', 'The last channel can\'t be deleted.' ); return; }
            $wpdb->query( 'START TRANSACTION' );
            $a = $wpdb->delete( "{$wpdb->prefix}telemetry_programs", [ 'channel_key' => $active_ch_key ] );
            $b = $wpdb->delete( "{$wpdb->prefix}telemetry_channels", [ 'channel_key' => $active_ch_key ] );
            $c = $wpdb->delete( "{$wpdb->prefix}telemetry_days", [ 'channel_key' => $active_ch_key ] );
            if ( $a === false || $b === false || $c === false ) {
                $err = $wpdb->last_error;   // read before ROLLBACK, which clears it
                $wpdb->query( 'ROLLBACK' );
                self::notice( 'error', 'The channel could not be deleted: ' . esc_html( $err ) );
                return;
            }
            $wpdb->query( 'COMMIT' );
            // Forget the channel's feed secret, MediaTailor settings and checkpoints, so a
            // new channel with the same name doesn't revive old links.
            foreach ( [ Telemetry_MediaTailor::TOKEN_OPTION, Telemetry_MediaTailor::OPTION ] as $opt ) {
                $all = get_option( $opt, [] );
                if ( is_array( $all ) && isset( $all[ $active_ch_key ] ) ) { unset( $all[ $active_ch_key ] ); update_option( $opt, $all, false ); }
            }
            Telemetry_Scheduler::forget_checkpoints( $active_ch_key );
            Telemetry_Publish::forget( $active_ch_key );
            // ...and everything else kept under its key.
            foreach ( [ Telemetry_Ops::RULES_OPTION, Telemetry_Ops::HISTORY_OPTION, Telemetry_Ops::HEALTH_OPTION, Telemetry_Ops::FETCH_OPTION, Telemetry_Scheduler::WEEKLY_OPTION, self::TEMPLATE_OPTION ] as $opt ) {
                $all = get_option( $opt, [] );
                if ( is_array( $all ) && isset( $all[ $active_ch_key ] ) ) { unset( $all[ $active_ch_key ] ); update_option( $opt, $all, false ); }
            }
            Telemetry_Ops::log( 'Deleted the channel', $active_ch_key, (string) ( $channels[ $active_ch_key ]['name'] ?? '' ) );
            unset( $_GET['channel'] );
            self::notice( 'success', 'Channel deleted from database.' );
        } elseif ( isset( $_POST['xmltv_save_preset'] ) ) {
            $preset_name = sanitize_text_field( wp_unslash( $_POST['xmltv_preset_name'] ?? '' ) );
            if ( $preset_name === '' ) { self::notice( 'warning', 'Give the preset a name. Nothing was saved.' ); return; }
            $preset_id   = sanitize_title( $preset_name ) . '_' . time();
            $replaced    = false;
            foreach ( $saved_presets as $pid => $p ) {   // saving under a name that exists updates that preset
                if ( self::fold( $p['name'] ?? '' ) === self::fold( $preset_name ) ) { $preset_id = $pid; $replaced = true; break; }
            }
            $saved_presets[ $preset_id ] = [ 'name' => $preset_name, 'programs' => Telemetry_Scheduler::normalize_input( $prog_data, true ) ];
            update_option( 'xmltv_saved_presets', $saved_presets, false );
            Telemetry_Ops::log( 'Saved a preset', $active_ch_key, $preset_name );
            self::notice( 'success', $replaced ? 'Updated the preset "' . esc_html( $preset_name ) . '".' : 'Preset saved successfully!' );
        } elseif ( isset( $_POST['xmltv_load_preset'] ) && ! empty( $_POST['xmltv_preset_select'] ) ) {
            $preset_id = sanitize_text_field( wp_unslash( $_POST['xmltv_preset_select'] ) );
            if ( isset( $saved_presets[ $preset_id ] ) ) {
                Telemetry_Ops::remember( $active_ch_key, $channels[ $active_ch_key ], 'before loading a preset' );
                $ok = $this->replace_lists( $active_ch_key, [ 'main' => $saved_presets[ $preset_id ]['programs'] ] );
                if ( $ok ) Telemetry_Ops::log( 'Replaced the sequence with a preset', $active_ch_key, (string) ( $saved_presets[ $preset_id ]['name'] ?? '' ) );
                self::notice( $ok ? 'success' : 'error', $ok ? 'Preset loaded successfully!' : 'The preset could not be loaded; nothing was changed.' );
            }
        } elseif ( isset( $_POST['xmltv_delete_preset'] ) && ! empty( $_POST['xmltv_preset_select'] ) ) {
            $preset_id = sanitize_text_field( wp_unslash( $_POST['xmltv_preset_select'] ) );
            if ( isset( $saved_presets[ $preset_id ] ) ) {
                unset( $saved_presets[ $preset_id ] );
                update_option( 'xmltv_saved_presets', $saved_presets, false );
                self::notice( 'success', 'Preset deleted.' );
            }
        } elseif ( isset( $_POST['telemetry_mt_new_link'] ) ) {
            Telemetry_MediaTailor::get_token( $active_ch_key, true );
            Telemetry_Ops::log( 'Created new feed links', $active_ch_key );
            self::notice( 'success', 'New feed links created. The old XMLTV, M3U8, CSV, printable and MediaTailor links no longer work; update any EPG app or scheduled job that uses them.' );
        } elseif ( isset( $_POST['telemetry_restore_version'] ) ) {
            $v = Telemetry_Ops::version( $active_ch_key, sanitize_text_field( wp_unslash( $_POST['telemetry_restore_version'] ) ) );
            if ( ! $v ) { self::notice( 'error', 'That version is no longer kept, so nothing was changed.' ); return; }
            Telemetry_Ops::remember( $active_ch_key, $channels[ $active_ch_key ], 'before restoring a version' );   // restoring can be undone too
            if ( ! $this->save_channel( $active_ch_key, $v['row'], $v['lists'] ) ) {
                self::notice( 'error', 'The version could not be restored: the database reported an error (' . esc_html( $this->last_db_error ) . '). Nothing was changed.' );
                return;
            }
            Telemetry_Ops::log( 'Restored the version from ' . wp_date( 'M j, g:i A', $v['t'] ), $active_ch_key );
            self::notice( 'success', esc_html( sprintf( 'Restored the channel as it was before the save on %s. Custom days, feed links and MediaTailor settings aren\'t part of a version and are unchanged.', wp_date( 'M j \a\t g:i A', $v['t'] ) ) ) );
        } elseif ( isset( $_POST['xmltv_save_settings'] ) ) {
            $old  = $channels[ $active_ch_key ];
            $date = self::valid_date( sanitize_text_field( wp_unslash( $_POST['xmltv_start_date'] ?? '' ) ) );
            $time = self::valid_time( sanitize_text_field( wp_unslash( $_POST['xmltv_start_time'] ?? '' ) ) );
            if ( $date === null ) self::notice( 'warning', 'The start date wasn\'t a valid date, so the previous one was kept.' );
            if ( $time === null ) self::notice( 'warning', 'The start time wasn\'t a valid time, so the previous one was kept.' );
            $yes_no = function ( $k ) { return ( wp_unslash( $_POST[ $k ] ?? 'no' ) === 'yes' ) ? 'yes' : 'no'; };

            $row = [
                'channel_id'           => self::fit( sanitize_text_field( wp_unslash( $_POST['xmltv_channel_id'] ?? '' ) ), 100 ),
                'channel_name'         => self::fit( sanitize_text_field( wp_unslash( $_POST['xmltv_channel_name'] ?? '' ) ), 255 ),
                'start_date'           => $date ?? ( $old['start_date'] ?: wp_date( 'Y-m-d' ) ),
                'start_time'           => $time ?? ( $old['start_time'] ?: '00:00:00' ),
                'days'                 => max( 1, min( self::MAX_DAYS, intval( $_POST['xmltv_days'] ?? 7 ) ) ),
                'block_duration_hours' => max( 0.5, min( self::MAX_BLOCK_HRS, floatval( $_POST['xmltv_block_duration_hours'] ?? 4 ) ) ),
                'broll_enable'         => $yes_no( 'xmltv_broll_enable' ),
                'interstitials_enable' => $yes_no( 'xmltv_interstitials_enable' ),
                'promo_interval'       => max( 0, min( 1440, intval( $_POST['xmltv_promo_interval'] ?? 30 ) ) ),
                'commercial_interval'  => max( 0, min( 1440, intval( $_POST['xmltv_commercial_interval'] ?? 15 ) ) ),
            ];
            $lists = [
                'main'         => Telemetry_Scheduler::normalize_input( $prog_data, true ),
                'broll'        => Telemetry_Scheduler::normalize_input( $broll_data, false ),
                'interstitial' => Telemetry_Scheduler::normalize_input( $interstitial_data, false ),
                'fixed'        => Telemetry_Scheduler::normalize_input( $fixed_data, true ),
            ];

            if ( ! $this->save_channel( $active_ch_key, $row, $lists ) ) {
                self::notice( 'error', 'Nothing was saved: the database reported an error (' . esc_html( $this->last_db_error ) . '). Your previous schedule is unchanged.' );
                return;
            }
            Telemetry_Ops::remember( $active_ch_key, $old );   // the channel as it was, for History
            Telemetry_Ops::log( 'Saved the channel', $active_ch_key, sprintf( '%d in the sequence, %d breaks, %d B-roll, %d fixed', count( $lists['main'] ), count( $lists['interstitial'] ), count( $lists['broll'] ), count( $lists['fixed'] ) ) );
            if ( isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ) {
                Telemetry_Ops::save_rules( $active_ch_key, wp_unslash( $_POST['rules'] ) );
            }
            if ( isset( $_POST['mt'] ) && is_array( $_POST['mt'] ) ) {
                Telemetry_MediaTailor::save_settings( $active_ch_key, wp_unslash( $_POST['mt'] ) );
            }

            self::notice( 'success', 'Channel configuration saved.' );
            $channel = Telemetry_Scheduler::load_channel( $active_ch_key );
            if ( $channel ) {
                list( $f, $u ) = Telemetry_Scheduler::guide_window( $channel );
                foreach ( Telemetry_Scheduler::build_window( $channel, $f, $u )['warnings'] as $w ) {
                    self::notice( 'warning', '<strong>Schedule:</strong> ' . esc_html( $w ) );
                }
                $rights = Telemetry_Rights::check_channel( $channel );
                foreach ( array_slice( $rights, 0, 3 ) as $r ) self::notice( 'warning', '<strong>Rights:</strong> ' . esc_html( $r['message'] ) );
                if ( count( $rights ) > 3 ) self::notice( 'warning', '<strong>Rights:</strong> ' . ( count( $rights ) - 3 ) . ' more. The Health screen lists the first for each channel; the Library shows every asset\'s rights.' );
            }
        }
    }

    /**
     * Saves the channel row and all four lists in one transaction, so a feed or a
     * MediaTailor run never sees a half-written schedule. Returns false (and changes
     * nothing) if any write fails.
     */
    private function save_channel( $key, array $row, array $lists ) {
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        $ok = $wpdb->update( "{$wpdb->prefix}telemetry_channels", $row, [ 'channel_key' => $key ] ) !== false
            && $this->write_lists( $key, $lists );
        $this->last_db_error = $wpdb->last_error;   // read before COMMIT/ROLLBACK, which clear it
        $wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
        return $ok;
    }

    /** Replaces only the given lists of a channel, in one transaction. */
    private function replace_lists( $key, array $lists ) {
        global $wpdb;
        $wpdb->query( 'START TRANSACTION' );
        $ok = $this->write_lists( $key, $lists );
        $wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
        return $ok;
    }

    private function write_lists( $key, array $lists ) {
        global $wpdb;
        foreach ( $lists as $type => $items ) {
            if ( $wpdb->delete( "{$wpdb->prefix}telemetry_programs", [ 'channel_key' => $key, 'list_type' => $type ] ) === false ) return false;
            if ( ! self::insert_list_to_db( $key, $type, $items ) ) return false;
        }
        return true;
    }

    private function process_library_saves() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_library_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_library_nonce'] ) ), 'telemetry_save_library' ) ) return;
        if ( ! current_user_can( self::CAP ) ) return;

        $library = get_option( 'xmltv_program_library', [] );
        if ( ! is_array( $library ) ) $library = [];
        $post   = wp_unslash( $_POST ); // WordPress adds slashes to request data
        $action = $post['library_action'] ?? '';

        if ( $action === 'save_asset' ) {
            // Add a new asset, or replace the one being edited (asset_id names an existing asset).
            $asset_id = sanitize_text_field( $post['asset_id'] ?? '' );
            $editing  = $asset_id !== '' && isset( $library[ $asset_id ] );
            if ( ! $editing ) $asset_id = 'asset_' . self::new_id();
            $asset = self::library_asset( $post, [ 'is_new' => isset( $post['is_new'] ) ? '1' : '', 'is_live' => isset( $post['is_live'] ) ? '1' : '' ] );
            if ( $asset['title'] === '' || $asset['duration'] <= 0 ) {
                self::notice( 'error', 'Nothing was saved: an asset needs a title and a duration (for example 00:30:00, or 1800 for seconds).' );
                return;
            }
            $library[ $asset_id ] = $asset;
            update_option( 'xmltv_program_library', $library, false );
            Telemetry_Ops::log( $editing ? 'Edited a library asset' : 'Added a library asset', '', $asset['title'] );
            self::notice( 'success', $editing
                ? 'Saved the changes to "' . esc_html( $asset['title'] ) . '". Channels that already use it keep their own copy.'
                : 'Added "' . esc_html( $asset['title'] ) . '" to the library.' );
        } elseif ( $action === 'delete_asset' && ! empty( $post['del_asset_id'] ) ) {
            $del_id = sanitize_text_field( $post['del_asset_id'] );
            if ( isset( $library[ $del_id ] ) ) {
                Telemetry_Ops::log( 'Deleted a library asset', '', (string) ( $library[ $del_id ]['title'] ?? '' ) );
                unset( $library[ $del_id ] );
                update_option( 'xmltv_program_library', $library, false );
                self::notice( 'success', 'Asset removed from library.' );
            }
        } elseif ( $action === 'bulk_edit' ) {
            // Change many assets at once: the ticked ones, or every asset the current search finds.
            $what = sanitize_key( $post['bulk_what'] ?? '' );
            $ids  = array_map( 'strval', (array) ( $post['ids'] ?? [] ) );
            if ( ( $post['bulk_scope'] ?? 'selected' ) === 'all' ) {
                $q   = sanitize_text_field( $post['bulk_search'] ?? '' );
                $ids = array_map( 'strval', array_keys( $q === '' ? $library : self::search_library( $library, $q ) ) );
            }
            $ids = array_values( array_filter( $ids, function ( $id ) use ( $library ) { return isset( $library[ $id ] ) && is_array( $library[ $id ] ); } ) );
            if ( ! $ids ) { self::notice( 'warning', 'Tick at least one asset first, or choose "every asset in this list". Nothing was changed.' ); return; }
            $value = sanitize_text_field( $post['bulk_value'] ?? '' );
            $find  = trim( (string) ( $post['bulk_find'] ?? '' ) );
            $with  = trim( (string) ( $post['bulk_replace'] ?? '' ) );
            $n = 0;
            if ( $what === 'delete' ) {
                foreach ( $ids as $id ) { unset( $library[ $id ] ); $n++; }
                $done = 'Deleted %d %s from the library. Channels that use them keep their own copies.';
            } elseif ( in_array( $what, [ 'category', 'rating', 'series' ], true ) ) {
                if ( $what === 'category' && $value === '' ) { self::notice( 'warning', 'Choose the category to set. Nothing was changed.' ); return; }
                foreach ( $ids as $id ) { if ( (string) ( $library[ $id ][ $what ] ?? '' ) !== $value ) { $library[ $id ][ $what ] = $value; $n++; } }
                $done = 'Set the ' . $what . ( $value === '' ? ' to none' : ' to "' . esc_html( $value ) . '"' ) . ' on %d %s.';
            } elseif ( $what === 'url' ) {
                if ( $find === '' ) { self::notice( 'warning', 'Type the text to find in the addresses. Nothing was changed.' ); return; }
                foreach ( $ids as $id ) {
                    foreach ( [ 'url', 'icon_url' ] as $k ) {
                        $old_u = (string) ( $library[ $id ][ $k ] ?? '' );
                        if ( $old_u === '' || strpos( $old_u, $find ) === false ) continue;
                        $new_u = esc_url_raw( str_replace( $find, $with, $old_u ), [ 'http', 'https' ] );
                        if ( $new_u === '' ) continue;   // the replacement must still be a web address
                        $library[ $id ][ $k ] = $new_u;
                        if ( $k === 'url' ) $n++;
                    }
                }
                $done = 'Replaced "' . esc_html( $find ) . '" with "' . esc_html( $with ) . '" in the stream address of %d %s (and in their thumbnail addresses).';
            } else {
                self::notice( 'warning', 'Choose what to change. Nothing was changed.' );
                return;
            }
            update_option( 'xmltv_program_library', $library, false );
            Telemetry_Ops::log( 'Bulk-edited the library', '', $what . ', ' . $n . ' assets' );
            self::notice( 'success', sprintf( $done, $n, $n === 1 ? 'asset' : 'assets' ) . ( $what !== 'delete' && $n < count( $ids ) ? ' The other ' . ( count( $ids ) - $n ) . ' didn\'t need changing.' : '' ) );
        } elseif ( $action === 'wipe_library' ) {
            update_option( 'xmltv_program_library', [], false );
            Telemetry_Ops::log( 'Emptied the library', '', count( $library ) . ' assets' );
            self::notice( 'error', '<strong>Warning:</strong> Entire global asset library database has been wiped clean.' );
        } elseif ( $action === 'import_csv' ) {
            $tmp = $_FILES['telemetry_csv_file']['tmp_name'] ?? '';
            if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) { self::notice( 'error', 'Choose a CSV file to import.' ); return; }
            $file = fopen( $tmp, 'r' );
            if ( ! $file ) { self::notice( 'error', 'The file could not be read.' ); return; }
            // The first row is normally a header. When it names its columns, follow those names,
            // so a spreadsheet with the columns in another order (or only some of them) imports
            // correctly. A file with no header at all is read in the export's column order.
            $first = fgetcsv( $file, 0, ',', '"', Telemetry_Export::csv_escape() );
            $map   = is_array( $first ) ? self::csv_header_map( $first ) : null;
            $rows  = [];
            if ( is_array( $first ) && $map === null && self::csv_row_is_data( $first ) ) $rows[] = $first;
            if ( $map === null ) $map = self::LIBRARY_CSV;
            $imported_count = 0; $no_title = 0; $no_duration = 0; $bad_url = 0;
            while ( true ) {
                $row = $rows ? array_shift( $rows ) : fgetcsv( $file, 0, ',', '"', Telemetry_Export::csv_escape() );
                if ( $row === false || $row === null ) break;
                if ( count( $row ) === 1 && trim( (string) $row[0] ) === '' ) continue;   // blank line
                if ( count( array_filter( $row, function ( $c ) { return trim( (string) $c ) !== ''; } ) ) < 2 ) { $no_title++; continue; }   // a lone word isn't an asset
                // The library export puts ' in front of cells a spreadsheet would run as a
                // formula; take it off again so an exported library imports unchanged.
                foreach ( $row as $ci => $cell ) {
                    if ( is_string( $cell ) && strlen( $cell ) > 1 && $cell[0] === "'" && strpos( "=+-@\t\r", $cell[1] ) !== false ) $row[ $ci ] = substr( $cell, 1 );
                }
                $in = [];
                foreach ( $map as $ci => $field ) { if ( $field !== '' ) $in[ $field ] = $row[ $ci ] ?? ''; }
                $asset = self::library_asset( $in, [ 'is_new' => self::truthy( $in['is_new'] ?? '' ) ? '1' : '', 'is_live' => self::truthy( $in['is_live'] ?? '' ) ? '1' : '' ] );
                if ( $asset['title'] === '' ) { $no_title++; continue; }
                if ( $asset['duration'] <= 0 ) { $asset['duration'] = 1800; $no_duration++; }
                if ( $asset['url'] === '' && trim( (string) ( $in['url'] ?? '' ) ) !== '' ) $bad_url++;
                $library[ 'import_' . self::new_id() ] = $asset;
                $imported_count++;
            }
            fclose( $file );
            if ( $imported_count === 0 ) {
                self::notice( 'warning', 'Nothing was imported. The file needs a Title column and at least a duration or stream URL beside it.' );
                return;
            }
            update_option( 'xmltv_program_library', $library, false );
            Telemetry_Ops::log( 'Imported library assets from a CSV', '', $imported_count . ' assets' );
            $notes = [];
            if ( $no_title )    $notes[] = $no_title . ( $no_title === 1 ? ' row was' : ' rows were' ) . ' skipped for having no title or nothing but a title';
            if ( $no_duration ) $notes[] = $no_duration . ' had no usable duration and ' . ( $no_duration === 1 ? 'was' : 'were' ) . ' set to 30 minutes';
            if ( $bad_url )     $notes[] = $bad_url . ' had a stream URL that isn\'t a web address, so it was left blank';
            self::notice( $notes ? 'warning' : 'success', 'Imported ' . intval( $imported_count ) . ( $imported_count === 1 ? ' asset' : ' assets' ) . ' from the CSV.' . ( $notes ? ' ' . ucfirst( implode( '; ', $notes ) ) . '.' : '' ) );
        }
    }

    /** The library CSV's columns, in order: what the export writes and the import reads. */
    const LIBRARY_CSV = [ 'title', 'duration', 'category', 'url', 'desc', 'vod_source', 'sub_title', 'episode_num', 'rating', 'date', 'icon_url', 'is_new', 'is_live', 'series', 'rights_start', 'rights_end', 'rights_runs' ];

    /** A yes/no cell from a CSV: 1, yes, true, y or x (any case) is yes. */
    private static function truthy( $v ) {
        return in_array( strtolower( trim( (string) $v ) ), [ '1', 'yes', 'true', 'y', 'x' ], true );
    }

    /**
     * One clean library asset from submitted or imported fields (already unslashed).
     * Duration takes HH:MM:SS, MM:SS or a number of seconds. $flags carries is_new and
     * is_live, which a form and a CSV express differently.
     */
    private static function library_asset( array $in, array $flags ) {
        $category = sanitize_text_field( $in['category'] ?? '' );
        return Telemetry_Rights::clean( $in ) + [
            'title'       => sanitize_text_field( $in['title'] ?? '' ),
            'desc'        => sanitize_textarea_field( $in['desc'] ?? '' ),
            'duration'    => Telemetry_Scheduler::parse_duration( $in['duration'] ?? '' ),
            'url'         => esc_url_raw( trim( (string) ( $in['url'] ?? '' ) ), [ 'http', 'https' ] ),
            'vod_source'  => sanitize_text_field( $in['vod_source'] ?? '' ),
            'category'    => $category !== '' ? $category : 'feature',
            'sub_title'   => sanitize_text_field( $in['sub_title'] ?? '' ),
            'episode_num' => sanitize_text_field( $in['episode_num'] ?? '' ),
            'icon_url'    => esc_url_raw( trim( (string) ( $in['icon_url'] ?? '' ) ), [ 'http', 'https' ] ),
            'rating'      => sanitize_text_field( $in['rating'] ?? '' ),
            'date'        => sanitize_text_field( $in['date'] ?? '' ),
            'series'      => sanitize_text_field( $in['series'] ?? '' ),
            'is_new'      => ! empty( $flags['is_new'] ) ? '1' : '',
            'is_live'     => ! empty( $flags['is_live'] ) ? '1' : '',
        ];
    }

    /** Collision-free asset id (the old time()+rand ids overwrote assets on big imports). */
    private static function new_id() {
        return function_exists( 'wp_generate_uuid4' ) ? str_replace( '-', '', wp_generate_uuid4() ) : bin2hex( random_bytes( 16 ) );
    }

    private function render_library_view() {
        $raw_library = get_option( 'xmltv_program_library', [] );
        if ( ! is_array( $raw_library ) ) $raw_library = [];
        $search_query = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $library      = $search_query === '' ? $raw_library : self::search_library( $raw_library, $search_query );

        // Sorting (?sort=title|category|duration|series&dir=asc|desc) and page size (?per=15|50|100).
        $sort = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : '';
        $dir  = ( isset( $_GET['dir'] ) && $_GET['dir'] === 'desc' ) ? 'desc' : 'asc';
        if ( in_array( $sort, [ 'title', 'category', 'duration', 'series' ], true ) ) {
            uasort( $library, function ( $a, $b ) use ( $sort, $dir ) {
                $x = $a[ $sort ] ?? ''; $y = $b[ $sort ] ?? '';
                $c = $sort === 'duration' ? intval( $x ) <=> intval( $y ) : strnatcasecmp( self::fold( $x ), self::fold( $y ) );
                if ( $c === 0 ) $c = strnatcasecmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
                return $dir === 'desc' ? -$c : $c;
            } );
        } else {
            $sort = '';
        }
        $per            = isset( $_GET['per'] ) ? intval( $_GET['per'] ) : 15;
        $items_per_page = in_array( $per, [ 15, 50, 100 ], true ) ? $per : 15;
        $total_items    = count( $library );
        $total_pages    = (int) ceil( $total_items / $items_per_page );
        $current_page   = isset( $_GET['paged'] ) ? max( 1, intval( $_GET['paged'] ) ) : 1;
        if ( $current_page > $total_pages && $total_pages > 0 ) $current_page = $total_pages;

        $offset        = ( $current_page - 1 ) * $items_per_page;
        $paged_library = array_slice( $library, $offset, $items_per_page, true );
        $export_url    = wp_nonce_url( admin_url( 'admin-post.php?action=export_library_csv' ), 'telemetry_export_library' );
        $verify_report = get_option( self::VERIFY_OPTION, null );

        // ?edit=<id> opens that asset in the form on the right.
        $edit_id    = isset( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : '';
        $edit_asset = ( $edit_id !== '' && isset( $raw_library[ $edit_id ] ) && is_array( $raw_library[ $edit_id ] ) ) ? $raw_library[ $edit_id ] : null;
        if ( ! $edit_asset ) $edit_id = '';

        $base_url = remove_query_arg( [ 's', 'paged', 'edit' ] );
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-library.php';
    }

    /** Column headings a library CSV may use, mapped to asset fields. Null when the row isn't a header. */
    private static function csv_header_map( array $header ) {
        $names = [
            'title' => 'title', 'name' => 'title', 'program' => 'title',
            'duration' => 'duration', 'duration (sec)' => 'duration', 'duration (seconds)' => 'duration', 'length' => 'duration', 'runtime' => 'duration',
            'category' => 'category', 'type' => 'category',
            'url' => 'url', 'stream url' => 'url', 'stream' => 'url', 'link' => 'url',
            'description' => 'desc', 'desc' => 'desc', 'synopsis' => 'desc',
            'vod source' => 'vod_source', 'vod_source' => 'vod_source',
            'episode name' => 'sub_title', 'sub_title' => 'sub_title', 'subtitle' => 'sub_title', 'episode title' => 'sub_title',
            'season/episode' => 'episode_num', 'episode_num' => 'episode_num', 'episode' => 'episode_num',
            'rating' => 'rating', 'year' => 'date', 'date' => 'date',
            'thumbnail url' => 'icon_url', 'icon_url' => 'icon_url', 'thumbnail' => 'icon_url', 'image' => 'icon_url',
            'new' => 'is_new', 'is_new' => 'is_new', 'live' => 'is_live', 'is_live' => 'is_live',
            'series' => 'series', 'show' => 'series',
            'rights start' => 'rights_start', 'rights_start' => 'rights_start', 'licence start' => 'rights_start', 'license start' => 'rights_start',
            'rights end' => 'rights_end', 'rights_end' => 'rights_end', 'licence end' => 'rights_end', 'license end' => 'rights_end', 'expires' => 'rights_end',
            'max runs' => 'rights_runs', 'rights_runs' => 'rights_runs', 'runs' => 'rights_runs', 'plays allowed' => 'rights_runs',
        ];
        $map = []; $known = 0;
        foreach ( $header as $ci => $cell ) {
            $k = self::fold( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $cell ) ) );
            $f = $names[ $k ] ?? '';
            if ( $f !== '' && in_array( $f, $map, true ) ) $f = '';   // a repeated heading: keep the first
            if ( $f !== '' ) $known++;
            $map[ $ci ] = $f;
        }
        return ( in_array( 'title', $map, true ) && $known >= 2 ) ? $map : null;
    }

    /** True when an unrecognised first row looks like an asset (title, then a duration) rather than headings. */
    private static function csv_row_is_data( array $row ) {
        return count( $row ) >= 2 && trim( (string) $row[0] ) !== '' && Telemetry_Scheduler::parse_duration( $row[1] ) > 0;
    }

    /** Lower-case for comparing, including accented and non-Latin letters where the server can. */
    private static function fold( $s ) {
        $s = (string) $s;
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
    }

    private static function search_library( array $library, $q ) {
        $q = self::fold( $q );
        return array_filter( $library, function ( $asset ) use ( $q ) {
            foreach ( [ 'title', 'desc', 'category', 'series', 'sub_title' ] as $f ) {
                if ( strpos( self::fold( $asset[ $f ] ?? '' ), $q ) !== false ) return true;
            }
            return false;
        } );
    }

    /** AJAX: one page of library search results for the workspace's "find an asset" boxes. */
    public function handle_library_search() {
        check_ajax_referer( 'telemetry_library_search', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );
        $library = get_option( 'xmltv_program_library', [] );
        if ( ! is_array( $library ) ) $library = [];
        $q    = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
        $page = isset( $_POST['page'] ) ? max( 1, intval( $_POST['page'] ) ) : 1;
        $fq   = self::fold( $q );
        $hits = $q === '' ? $library : array_filter( $library, function ( $a ) use ( $fq ) { return strpos( self::fold( $a['title'] ?? '' ), $fq ) !== false; } );
        $per  = 25;
        $out  = [];
        foreach ( array_slice( $hits, ( $page - 1 ) * $per, $per, true ) as $id => $item ) {
            $out[] = [ 'id' => (string) $id, 'item' => $item ];
        }
        wp_send_json_success( [ 'results' => $out, 'more' => count( $hits ) > $page * $per ] );
    }

    /** The address pre-flight checks for a library asset: its stream URL, else its VOD source. */
    private static function asset_link( array $asset ) {
        foreach ( [ 'url', 'vod_source' ] as $k ) {
            $u = trim( (string) ( $asset[ $k ] ?? '' ) );
            if ( preg_match( '#^https?://#i', $u ) ) return $u;
        }
        return '';
    }

    /**
     * AJAX: the library assets to verify, as [{id, title, url, duration}]. Assets with
     * no web address come back with url ''. The browser then checks each URL through
     * telemetry_probe_url (four at a time) and sends the results to
     * handle_library_verify_apply.
     */
    public function handle_library_verify_targets() {
        check_ajax_referer( 'telemetry_library_verify', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );
        $library = get_option( 'xmltv_program_library', [] );
        $out = [];
        foreach ( is_array( $library ) ? $library : [] as $id => $a ) {
            if ( ! is_array( $a ) ) continue;
            $out[] = [ 'id' => (string) $id, 'title' => (string) ( $a['title'] ?? '' ), 'url' => self::asset_link( $a ), 'duration' => intval( $a['duration'] ?? 0 ) ];
        }
        wp_send_json_success( $out );
    }

    /**
     * AJAX: applies a verification run. Body: results = JSON
     * [{id, url, status: ok|warn|error|nourl, media (seconds|null), message}].
     * Every measured length that differs from the stored duration is written in one
     * update of the library option (so parallel checks can't overwrite each other),
     * but only while the asset still has the address that was checked. Saves and
     * returns the report shown in the library's right-hand column.
     */
    public function handle_library_verify_apply() {
        check_ajax_referer( 'telemetry_library_verify', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );
        $results = json_decode( wp_unslash( $_POST['results'] ?? '' ), true );
        if ( ! is_array( $results ) ) wp_send_json_error( 'Bad results', 400 );

        $library = get_option( 'xmltv_program_library', [] );
        if ( ! is_array( $library ) ) $library = [];
        $report = [ 'time' => time(), 'total' => 0, 'verified' => 0, 'updated' => 0, 'correct' => 0, 'unmeasured' => 0, 'failed' => 0, 'nourl' => 0, 'changes' => [], 'problems' => [] ];
        $changed = false;
        foreach ( $results as $r ) {
            $id = (string) ( $r['id'] ?? '' );
            if ( ! isset( $library[ $id ] ) || ! is_array( $library[ $id ] ) ) continue;
            $a     = &$library[ $id ];
            $title = (string) ( $a['title'] ?? 'Untitled' );
            $report['total']++;
            $status = (string) ( $r['status'] ?? '' );
            $media  = isset( $r['media'] ) && is_numeric( $r['media'] ) ? intval( $r['media'] ) : null;
            if ( $status === 'nourl' ) { $report['nourl']++; unset( $a ); continue; }
            if ( $status === 'error' ) {
                $report['failed']++;
                $report['problems'][] = [ 'title' => $title, 'message' => sanitize_text_field( (string) ( $r['message'] ?? '' ) ) ];
                unset( $a ); continue;
            }
            if ( $media === null || $media <= 0 ) {
                $report['unmeasured']++;
                $report['problems'][] = [ 'title' => $title, 'message' => sanitize_text_field( (string) ( $r['message'] ?? 'Its length can\'t be read.' ) ) ];
                unset( $a ); continue;
            }
            $report['verified']++;
            $old = intval( $a['duration'] ?? 0 );
            if ( $old === $media ) { $report['correct']++; unset( $a ); continue; }
            if ( self::asset_link( $a ) !== (string) ( $r['url'] ?? '' ) ) {   // edited while the check ran
                $report['problems'][] = [ 'title' => $title, 'message' => 'Its address changed while it was being checked, so it was left as is.' ];
                $report['verified']--; $report['unmeasured']++;
                unset( $a ); continue;
            }
            $a['duration'] = $media;
            $report['updated']++;
            $report['changes'][] = [ 'title' => $title, 'from' => $old, 'to' => $media ];
            $changed = true;
            unset( $a );
        }
        if ( $changed ) update_option( 'xmltv_program_library', $library, false );
        // Keep the report small enough to store: the first 200 changes and problems.
        $report['changes']  = array_slice( $report['changes'], 0, 200 );
        $report['problems'] = array_slice( $report['problems'], 0, 200 );
        update_option( self::VERIFY_OPTION, $report, false );
        wp_send_json_success( $report );
    }

    /** $v cut to at most $max characters: the width of the column it is stored in. */
    private static function fit( $v, $max ) {
        $v = (string) $v;
        return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
    }

    /**
     * Inserts one list's rows. Returns false as soon as an insert fails. Text is cut to
     * its column's width first: one over-long title or category otherwise made the
     * database refuse the row, which rolled back the whole save.
     */
    public static function insert_list_to_db( $channel_key, $list_type, $programs ) {
        global $wpdb;
        if ( empty( $programs ) || ! is_array( $programs ) ) return true;

        $sort_order = 0;
        foreach ( $programs as $p ) {
            $ok = $wpdb->insert( "{$wpdb->prefix}telemetry_programs", [
                'channel_key'  => $channel_key,
                'list_type'    => $list_type,
                'sort_order'   => $sort_order++,
                'duration'     => intval( $p['duration'] ?? 0 ),
                'title'        => self::fit( $p['title'] ?? 'Untitled', 255 ),
                'description'  => $p['desc'] ?? '',
                'url'          => $p['url'] ?? '',
                'url_status'   => self::fit( $p['url_status'] ?? '', 50 ),
                'vod_source'   => self::fit( $p['vod_source'] ?? '', 255 ),
                'category'     => self::fit( $p['category'] ?? 'feature', 50 ),
                'sub_title'    => self::fit( $p['sub_title'] ?? '', 255 ),
                'episode_num'  => self::fit( $p['episode_num'] ?? '', 50 ),
                'icon_url'     => $p['icon_url'] ?? '',
                'rating'       => self::fit( $p['rating'] ?? '', 20 ),
                'release_year' => self::fit( $p['date'] ?? '', 10 ),
                'is_new'       => empty( $p['is_new'] ) ? 0 : 1,
                'is_live'      => empty( $p['is_live'] ) ? 0 : 1,
                'target_time'  => $p['time'] ?? '00:00:00',
                'is_locked'    => ( isset( $p['locked'] ) && $p['locked'] === 'true' ) ? 1 : 0,
                'series'       => self::fit( $p['series'] ?? '', 255 ),
            ] );
            if ( $ok === false ) return false;
        }
        return true;
    }

    /** Guide grid: builds each channel's schedule for the requested window and renders it. */
    private function render_grid_view() {
        $channels = Telemetry_Scheduler::load_channels();
        $tz_obj   = Telemetry_Scheduler::site_timezone();

        $active_date = isset( $_GET['epg_date'] ) ? sanitize_text_field( wp_unslash( $_GET['epg_date'] ) ) : wp_date( 'Y-m-d' );
        try {
            $day_start = new DateTime( $active_date . ' 00:00:00', $tz_obj );
        } catch ( Exception $e ) {
            $day_start = new DateTime( 'today', $tz_obj );
        }
        $active_date = $day_start->format( 'Y-m-d' );

        $windows = [ 'all' => [ 0, 24, 'Full day' ] ];
        foreach ( [ 0, 4, 8, 12, 16, 20 ] as $h ) {
            $windows[ $h . '-' . ( $h + 4 ) ] = [ $h, $h + 4, ( new DateTime( '@' . ( $h * 3600 ) ) )->format( 'ga' ) . '–' . ( new DateTime( '@' . ( ( $h + 4 ) % 24 * 3600 ) ) )->format( 'ga' ) ];
        }
        $slot_in     = isset( $_GET['slot'] ) ? sanitize_text_field( wp_unslash( $_GET['slot'] ) ) : 'all';
        $active_slot = isset( $windows[ $slot_in ] ) ? $slot_in : 'all';
        list( $from_h, $to_h ) = $windows[ $active_slot ];

        // Window edges are wall-clock times, so a daylight-saving day shows all 23 or 25 hours.
        $win_start = ( clone $day_start )->setTime( $from_h, 0 )->getTimestamp();
        $win_end   = $to_h >= 24 ? ( clone $day_start )->modify( '+1 day' )->getTimestamp() : ( clone $day_start )->setTime( $to_h, 0 )->getTimestamp();

        $schedules  = [];
        $custom_day = [];
        foreach ( $channels as $key => $ch ) {
            $schedules[ $key ]  = Telemetry_Scheduler::build_window( $ch, $win_start, $win_end, [ 'tz' => $tz_obj ] );
            $custom_day[ $key ] = in_array( $active_date, Telemetry_Scheduler::custom_day_dates( $key, $active_date, $active_date, true ), true );
        }
        // Zoom, in pixels per minute (the Day editor's four levels). Kept in the links.
        $zoom = isset( $_GET['zoom'] ) ? (float) sanitize_text_field( wp_unslash( $_GET['zoom'] ) ) : 3.0;
        if ( ! in_array( $zoom, [ 1.5, 3.0, 6.0, 12.0 ], true ) ) $zoom = 3.0;
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-grid.php';
    }

    /* ------------------------------------------------------------------ *
     * Day editor (view=day): a hand-built layout for one date
     * ------------------------------------------------------------------ */

    /** Save or revert one custom day. Nonce `telemetry_day_save` in `telemetry_day_nonce`. */
    private function process_day_saves() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_day_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_day_nonce'] ) ), 'telemetry_day_save' ) ) {
            self::notice( 'error', 'Nothing was saved because this page had been open too long. Reload it and try again.' );
            return;
        }
        if ( ! current_user_can( self::CAP ) ) return;

        global $wpdb;
        $channels = Telemetry_Scheduler::load_channels();
        $key      = self::active_key( $channels );
        if ( $key === null ) return;
        $date = self::valid_date( sanitize_text_field( wp_unslash( $_POST['telemetry_day_date'] ?? '' ) ) );
        if ( $date === null ) { self::notice( 'error', 'That date isn\'t valid, so nothing was saved.' ); return; }
        list( $d0, $dend ) = Telemetry_Scheduler::day_bounds( $date );
        $label = wp_date( 'l, F j', $d0 );
        $table = "{$wpdb->prefix}telemetry_days";

        if ( isset( $_POST['telemetry_day_revert'] ) ) {
            if ( $wpdb->delete( $table, [ 'channel_key' => $key, 'air_date' => $date ] ) === false ) {
                self::notice( 'error', 'The custom layout could not be removed: ' . esc_html( $wpdb->last_error ) );
            } else {
                Telemetry_Ops::log( 'Removed a custom day', $key, $date );
                self::notice( 'success', esc_html( $label ) . ' follows the regular schedule again.' );
            }
            return;
        }
        $weekday      = Telemetry_Scheduler::weekday_of( $date );
        $weekday_name = wp_date( 'l', $d0 );

        if ( isset( $_POST['telemetry_day_clear_weekly'] ) ) {
            $all = get_option( Telemetry_Scheduler::WEEKLY_OPTION, [] );
            if ( is_array( $all ) && isset( $all[ $key ][ $weekday ] ) ) {
                unset( $all[ $key ][ $weekday ] );
                if ( empty( $all[ $key ] ) ) unset( $all[ $key ] );
                update_option( Telemetry_Scheduler::WEEKLY_OPTION, $all, false );
            }
            Telemetry_Ops::log( 'Removed a weekly layout', $key, $weekday_name );
            self::notice( 'success', esc_html( sprintf( 'The weekly %s layout is removed. %ss follow the regular schedule again, except dates with a layout of their own.', $weekday_name, $weekday_name ) ) );
            return;
        }
        if ( isset( $_POST['telemetry_day_delete_template'] ) ) {
            $tid = sanitize_text_field( wp_unslash( $_POST['telemetry_day_template_id'] ?? '' ) );
            $all = get_option( self::TEMPLATE_OPTION, [] );
            if ( is_array( $all ) && isset( $all[ $key ][ $tid ] ) ) {
                $name = (string) ( $all[ $key ][ $tid ]['name'] ?? '' );
                unset( $all[ $key ][ $tid ] );
                update_option( self::TEMPLATE_OPTION, $all, false );
                self::notice( 'success', esc_html( sprintf( 'Deleted the template "%s". Days made from it are unchanged.', $name ) ) );
            }
            return;
        }
        $save_weekly   = isset( $_POST['telemetry_day_save_weekly'] );
        $save_template = isset( $_POST['telemetry_day_save_template'] );
        if ( $save_weekly || $save_template ) {
            $raw = json_decode( wp_unslash( $_POST['telemetry_day_payload'] ?? '' ), true );
            if ( ! is_array( $raw ) ) { self::notice( 'error', 'Nothing was saved: the day\'s layout didn\'t arrive. Try again.' ); return; }
            // A layout reused on other dates is kept to 24 hours of starts; a 25-hour day's last hour isn't.
            list( $items ) = Telemetry_Scheduler::normalize_day_items( $raw, min( $dend - $d0, 86400 ) );
            if ( ! $items ) { self::notice( 'error', 'Nothing was saved: the layout is empty.' ); return; }
            if ( $save_weekly ) {
                $all = get_option( Telemetry_Scheduler::WEEKLY_OPTION, [] );
                if ( ! is_array( $all ) ) $all = [];
                $all[ $key ][ $weekday ] = $items;
                update_option( Telemetry_Scheduler::WEEKLY_OPTION, $all, false );
                // This date follows the weekly layout from now on, so its own copy goes.
                $wpdb->delete( $table, [ 'channel_key' => $key, 'air_date' => $date ] );
                Telemetry_Ops::log( 'Saved a weekly layout', $key, $weekday_name );
                self::notice( 'success', esc_html( sprintf( 'Saved as the layout for every %s. Dates with a layout of their own keep it.', $weekday_name ) ) );
            } else {
                $name = sanitize_text_field( wp_unslash( $_POST['telemetry_day_template_name'] ?? '' ) );
                if ( $name === '' ) { self::notice( 'warning', 'Give the template a name. Nothing was saved.' ); return; }
                $all = get_option( self::TEMPLATE_OPTION, [] );
                if ( ! is_array( $all ) ) $all = [];
                $all[ $key ][ 'tpl_' . self::new_id() ] = [ 'name' => self::fit( $name, 80 ), 'items' => $items ];
                update_option( self::TEMPLATE_OPTION, $all, false );
                self::notice( 'success', esc_html( sprintf( 'Saved the template "%s". Load it on any date from the Day editor\'s More menu. This date itself wasn\'t saved.', $name ) ) );
            }
            return;
        }
        if ( ! isset( $_POST['telemetry_day_save'] ) ) return;

        $start = Telemetry_Scheduler::day_context( $channels[ $key ], $date )['start_ts'];
        if ( $dend <= $start ) {
            self::notice( 'error', esc_html( sprintf( 'Nothing was saved: this channel starts on %s, so %s can\'t have a layout yet.', wp_date( 'F j, Y', $start ), $label ) ) );
            return;
        }
        $raw = json_decode( wp_unslash( $_POST['telemetry_day_payload'] ?? '' ), true );
        if ( ! is_array( $raw ) ) { self::notice( 'error', 'Nothing was saved: the day\'s layout didn\'t arrive. Try again.' ); return; }
        list( $items, $dropped ) = Telemetry_Scheduler::normalize_day_items( $raw, $dend - $d0 );

        // One row per channel and date, so a save is a single write.
        $row = [ 'items' => wp_json_encode( $items ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ];
        $id  = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE channel_key = %s AND air_date = %s", $key, $date ) );
        $ok  = $id
            ? $wpdb->update( $table, $row, [ 'id' => intval( $id ) ] ) !== false
            : $wpdb->insert( $table, array_merge( [ 'channel_key' => $key, 'air_date' => $date ], $row ) ) !== false;
        if ( ! $ok ) {
            self::notice( 'error', 'Nothing was saved: the database reported an error (' . esc_html( $wpdb->last_error ) . ').' );
            return;
        }
        Telemetry_Ops::log( 'Saved a custom day', $key, $date . ', ' . count( $items ) . ( count( $items ) === 1 ? ' item' : ' items' ) );
        self::notice( 'success', esc_html( sprintf( 'Saved %s. The guide feeds and the guide grid use this layout now; MediaTailor picks it up on its next run.', $label ) ) );
        if ( $dropped ) {
            self::notice( 'warning', esc_html( sprintf( '%d %s left out because %s no title, no length, or a start time outside the day.', $dropped, $dropped === 1 ? 'item was' : 'items were', $dropped === 1 ? 'it had' : 'they had' ) ) );
        }
    }

    /** One item, reduced to what the day editor's finder and timeline need. */
    private static function day_item_fields( array $it ) {
        $out = [];
        foreach ( [ 'title', 'desc', 'url', 'vod_source', 'category', 'sub_title', 'episode_num', 'icon_url', 'rating', 'date', 'is_new', 'is_live' ] as $k ) {
            $out[ $k ] = (string) ( $it[ $k ] ?? '' );
        }
        $out['category'] = $out['category'] !== '' ? $out['category'] : 'feature';
        $out['duration'] = intval( $it['duration'] ?? 0 );
        return $out;
    }

    private function render_day_view() {
        $channels = Telemetry_Scheduler::load_channels();
        $base_url = self::base_url();
        if ( empty( $channels ) ) {
            require_once TELEMETRY_PLUGIN_DIR . 'views/admin-welcome.php';
            return;
        }
        $active_ch_key = self::active_key( $channels );
        $channel       = $channels[ $active_ch_key ];
        $tz_obj        = Telemetry_Scheduler::site_timezone();
        $today         = wp_date( 'Y-m-d' );
        $date          = self::valid_date( isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '' ) ?? $today;
        list( $d0, $dend ) = Telemetry_Scheduler::day_bounds( $date, $tz_obj );
        $day_len  = $dend - $d0;
        $tail     = 12 * 3600;
        $ctx      = Telemetry_Scheduler::day_context( $channel, $date, $tz_obj );
        $saved    = Telemetry_Scheduler::load_custom_days( $active_ch_key, $date, $date, false );   // this date's own layout only
        $has_custom   = isset( $saved[ $date ] );
        $weekly       = Telemetry_Scheduler::weekly_layouts( $active_ch_key );
        $weekday      = Telemetry_Scheduler::weekday_of( $date );
        $has_weekly   = isset( $weekly[ $weekday ] );
        $weekday_name = wp_date( 'l', Telemetry_Scheduler::day_bounds( $date, $tz_obj )[0], $tz_obj );
        $templates    = [];
        $tpl_all      = get_option( self::TEMPLATE_OPTION, [] );
        foreach ( is_array( $tpl_all[ $active_ch_key ] ?? null ) ? $tpl_all[ $active_ch_key ] : [] as $tid => $tpl ) {
            if ( is_array( $tpl ) && is_array( $tpl['items'] ?? null ) ) $templates[] = [ 'id' => (string) $tid, 'name' => (string) ( $tpl['name'] ?? '' ), 'items' => array_values( $tpl['items'] ) ];
        }
        $prev_day     = Telemetry_Scheduler::shift_date( $date, -1 );
        $next_day     = Telemetry_Scheduler::shift_date( $date, 1 );
        $near         = Telemetry_Scheduler::custom_day_dates( $active_ch_key, $prev_day, $next_day, true );
        $custom_dates = Telemetry_Scheduler::custom_day_dates( $active_ch_key, $today, Telemetry_Scheduler::shift_date( $today, 400 ) );
        $before_start = $dend <= $ctx['start_ts'];
        $day_start    = new DateTime( '@' . $d0 );
        $day_start->setTimezone( $tz_obj );

        // Events as offsets from this midnight. Breaks the engine added and B-roll are
        // marked as fill, so a copied day can be autofilled again.
        $rel = function ( array $e ) use ( $d0 ) {
            return array_merge( self::day_item_fields( $e ), [
                'start'      => $e['start_ts'] - $d0,
                'end'        => $e['end_ts'] - $d0,
                'duration'   => intval( $e['duration'] ),
                'kind'       => (string) $e['kind'],
                'src_dur'    => intval( $e['full_duration'] ?? $e['duration'] ),
                'fill'       => ( $e['kind'] === Telemetry_Scheduler::KIND_BROLL || ( $e['kind'] === Telemetry_Scheduler::KIND_INTERSTITIAL && $e['source_index'] === null && ! isset( $e['day_index'] ) ) ) ? '1' : '',
                'truncated'  => ! empty( $e['truncated'] ),
                'custom_day' => (string) ( $e['custom_day'] ?? '' ),
            ] );
        };

        // Hour marks and UTC offsets, so the browser labels times in site time,
        // including the 23- and 25-hour days.
        $marks = [];
        for ( $t = 0; $t <= $day_len + $tail; $t += 3600 ) $marks[] = [ $t, wp_date( 'g A', $d0 + $t, $tz_obj ) ];
        $offsets = [];
        $trans   = $tz_obj->getTransitions( $d0, $dend + $tail );
        foreach ( is_array( $trans ) ? $trans : [] as $tr ) $offsets[] = [ max( 0, intval( $tr['ts'] ) - $d0 ), intval( $tr['offset'] ) ];
        if ( ! $offsets ) $offsets[] = [ 0, $tz_obj->getOffset( new DateTime( '@' . $d0 ) ) ];

        $lists = [];
        foreach ( [ 'programs', 'interstitials', 'broll', 'fixed' ] as $l ) {
            $lists[ $l ] = array_map( function ( $it ) use ( $l ) {
                $f = self::day_item_fields( $it );
                if ( $l === 'fixed' ) $f['time'] = (string) ( $it['time'] ?? '' );
                return $f;
            }, $channel[ $l ] );
        }

        // Export menu: the channel's feeds, plus guide feeds for just this date.
        $feeds = [];
        foreach ( [ 'xmltv', 'csv', 'm3u8', 'human', 'ics', 'mediatailor', 'mediatailor-json' ] as $t ) $feeds[ $t ] = Telemetry_Export::feed_url( $active_ch_key, $t );
        $day_feeds = [];
        foreach ( [ 'csv', 'human', 'xmltv', 'm3u8' ] as $t ) $day_feeds[ $t ] = Telemetry_Export::feed_url( $active_ch_key, $t, $date );   // m3u8: the preview player
        list( $guide_from, $guide_until ) = Telemetry_Scheduler::guide_window( $channel );
        $in_guide = $d0 < $guide_until && $dend > $guide_from;   // is this date in the channel feeds?

        $now = time();
        $day_data = [
            'channel'    => [ 'key' => $active_ch_key, 'name' => $channel['name'] ],
            'date'       => $date,
            'dayLen'     => $day_len,
            'tail'       => $tail,
            'now'        => ( $now >= $d0 && $now < $dend + $tail ) ? $now - $d0 : null,
            'hasCustom'  => $has_custom,
            // No layout of its own: the weekly layout for this weekday, if there is one.
            'items'      => $has_custom ? array_values( $saved[ $date ] ) : ( $has_weekly ? array_values( $weekly[ $weekday ] ) : [] ),
            'weekly'     => [ 'has' => $has_weekly, 'active' => $has_weekly && ! $has_custom, 'weekday' => $weekday_name ],
            'templates'  => $templates,
            'carry'      => $ctx['carry'] ? array_merge( $rel( $ctx['carry'] ), [ 'from' => wp_date( 'M j, g:i A', $ctx['carry']['start_ts'], $tz_obj ) ] ) : null,
            'regular'    => array_map( $rel, $ctx['events'] ),
            'floor'      => max( 0, $ctx['start_ts'] - $d0 ),
            'beforeStart'=> $before_start,
            'nextCustom' => in_array( $next_day, $near, true ),
            'marks'      => $marks,
            'offsets'    => $offsets,
            'policy'     => [
                'broll'      => $channel['broll_enable'] === 'yes',
                'brollCount' => count( $channel['broll'] ),
                'breaks'     => $channel['interstitials_enable'] === 'yes',
                'breakCount' => count( $channel['interstitials'] ),
                'adEvery'    => intval( $channel['commercial_interval'] ),
                'promoEvery' => intval( $channel['promo_interval'] ),
                'repeatHours'=> Telemetry_Ops::rules( $active_ch_key )['repeat_hours'],
            ],
            'lists'      => $lists,
            'maxItems'   => Telemetry_Scheduler::MAX_DAY_ITEMS,
        ];

        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-day.php';
    }

    /**
     * AJAX: the day editor's Autofill. Request: nonce (`telemetry_day_ajax`), channel,
     * date, items (JSON). Uses the saved channel's policy and lists, and works out the
     * carry-in itself. Returns autofill_day()'s result.
     */
    public function handle_day_autofill() {
        check_ajax_referer( 'telemetry_day_ajax', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );
        $channel = Telemetry_Scheduler::load_channel( sanitize_title( wp_unslash( $_POST['channel'] ?? '' ) ) );
        if ( ! $channel ) wp_send_json_error( 'Channel not found', 404 );
        $date = self::valid_date( sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) );
        if ( $date === null ) wp_send_json_error( 'Bad date', 400 );
        $raw = json_decode( wp_unslash( $_POST['items'] ?? '' ), true );
        if ( ! is_array( $raw ) ) wp_send_json_error( 'Bad items', 400 );

        $ctx = Telemetry_Scheduler::day_context( $channel, $date );
        list( $items ) = Telemetry_Scheduler::normalize_day_items( $raw, $ctx['day_len'] );
        // Nothing airs before the channel starts, so don't fill before then either.
        $from = max( $ctx['carry_end'], $ctx['start_ts'] - $ctx['d0'] );
        wp_send_json_success( Telemetry_Scheduler::autofill_day( $channel, $items, $ctx['day_len'], $from, $ctx['d0'] ) );
    }

    /**
     * AJAX: builds the first block of the schedule from the workspace's unsaved
     * state, using the same engine as the exports, so the workspace shows exactly
     * what will air.
     */
    public function handle_schedule_preview() {
        check_ajax_referer( 'telemetry_preview_nonce', 'nonce' );
        if ( ! current_user_can( self::CAP ) ) wp_send_json_error( 'Unauthorized', 403 );

        $payload  = json_decode( wp_unslash( $_POST['payload'] ?? '' ), true );
        if ( ! is_array( $payload ) ) wp_send_json_error( 'Bad payload', 400 );
        $settings = is_array( $payload['settings'] ?? null ) ? $payload['settings'] : [];

        // Keep row positions intact so results map back onto the workspace rows:
        // rows that would be dropped on save (no title / zero duration) are still
        // sent, but with zero duration, which the scheduler skips.
        $main = [];
        foreach ( (array) ( $payload['programs'] ?? [] ) as $raw ) {
            $norm = Telemetry_Scheduler::normalize_input( [ array_merge( (array) $raw, [ 'title' => ( trim( (string) ( $raw['title'] ?? '' ) ) !== '' ? $raw['title'] : 'Untitled' ) ] ) ], true );
            $main[] = $norm ? $norm[0] : [ 'title' => 'Untitled', 'duration' => 0 ];
        }

        $channel = [
            'start_date'           => self::valid_date( sanitize_text_field( $settings['start_date'] ?? '' ) ) ?? '',
            'start_time'           => self::valid_time( sanitize_text_field( $settings['start_time'] ?? '00:00:00' ) ) ?? '00:00:00',
            'block_duration_hours' => max( 0.5, min( self::MAX_BLOCK_HRS, floatval( $settings['block_duration_hours'] ?? 4 ) ) ),
            'broll_enable'         => ( $settings['broll_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
            'interstitials_enable' => ( $settings['interstitials_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
            'promo_interval'       => max( 0, min( 1440, intval( $settings['promo_interval'] ?? 30 ) ) ),
            'commercial_interval'  => max( 0, min( 1440, intval( $settings['commercial_interval'] ?? 15 ) ) ),
            'programs'             => $main,
            'broll'                => Telemetry_Scheduler::normalize_input( $payload['broll'] ?? [], false ),
            'interstitials'        => Telemetry_Scheduler::normalize_input( $payload['interstitials'] ?? [], false ),
        ];

        $channel = Telemetry_Scheduler::attach_series( $channel );   // series slots play their first episodes in the preview
        $result  = Telemetry_Scheduler::build( $channel, [ 'max_blocks' => 1 ] );
        $fb     = $result['first_block'];

        $events = [];
        foreach ( $result['events'] as $e ) {
            $events[] = [
                'kind'         => $e['kind'],
                'title'        => $e['title'],
                'category'     => (string) ( $e['category'] ?? '' ),
                'offset'       => $e['start_ts'] - $fb['start_ts'],
                'duration'     => $e['duration'],
                'source_index' => $e['source_index'],
                'truncated'    => $e['truncated'],
            ];
        }

        wp_send_json_success( [
            'anchor_secs' => $fb['anchor_secs'],
            'target_secs' => $fb['target_secs'],
            'run_secs'    => $fb['run_secs'],
            'fill'        => $fb['fill'],
            'rows'        => (object) $fb['rows'],
            'events'      => $events,
            'warnings'    => $result['warnings'],
        ] );
    }
}
