<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Ops — the parts that keep a channel running rather than schedule it:
 *
 *   - activity log        who changed what, and when
 *   - version history     the last saves of each channel, with restore
 *   - per-channel rules   the repeat warning, the public guide switch, the playback URL
 *   - nightly link check  every video in the next 48 hours, probed by WP-Cron
 *   - MediaTailor pulse   when the scheduled job last fetched its script
 *   - Health screen       all of the above for every channel (view=health)
 *   - backup and restore  one channel as a JSON file
 *
 * Everything is stored in options (none autoloaded); uninstall.php removes them.
 */
class Telemetry_Ops {

    const LOG_OPTION     = 'telemetry_log';        // newest first: [{t, user, action, channel, detail}]
    const HISTORY_OPTION = 'telemetry_history';    // [channel_key => [{id, t, user, row, lists, counts}]], newest first
    const RULES_OPTION   = 'telemetry_rules';      // [channel_key => {repeat_hours, public, playback_url}]
    const HEALTH_OPTION  = 'telemetry_health';     // [channel_key => last link check]
    const FETCH_OPTION   = 'telemetry_mt_fetch';   // [channel_key => {time, programs, to, errors}]
    const CRON_HOOK      = 'telemetry_nightly';
    const MAX_LOG        = 300;
    const MAX_VERSIONS   = 10;
    const CHECK_HOURS    = 48;
    const CHECK_MAX_URLS = 150;   // per channel per run
    const CHECK_SECONDS  = 150;   // time budget per run, all channels together

    /* ------------------------------------------------------------------ *
     * Activity log
     * ------------------------------------------------------------------ */

    public static function log( $action, $channel_key = '', $detail = '' ) {
        $log = get_option( self::LOG_OPTION, [] );
        if ( ! is_array( $log ) ) $log = [];
        array_unshift( $log, [ 't' => time(), 'user' => self::user_name(), 'action' => (string) $action, 'channel' => (string) $channel_key, 'detail' => (string) $detail ] );
        update_option( self::LOG_OPTION, array_slice( $log, 0, self::MAX_LOG ), false );
    }

    public static function get_log( $limit = 100 ) {
        $log = get_option( self::LOG_OPTION, [] );
        return array_slice( is_array( $log ) ? $log : [], 0, $limit );
    }

    private static function user_name() {
        if ( function_exists( 'wp_get_current_user' ) ) {
            $u = wp_get_current_user();
            if ( $u && ! empty( $u->user_login ) ) return (string) $u->user_login;
        }
        return ( defined( 'DOING_CRON' ) && DOING_CRON ) ? 'scheduled check' : 'system';
    }

    /* ------------------------------------------------------------------ *
     * Version history
     * ------------------------------------------------------------------ */

    /** The settings and lists of a loaded channel, in the shape a save writes. */
    public static function snapshot_of( array $channel ) {
        return [
            'row' => [
                'channel_id'           => (string) ( $channel['id'] ?? '' ),
                'channel_name'         => (string) ( $channel['name'] ?? '' ),
                'start_date'           => (string) ( $channel['start_date'] ?? '' ),
                'start_time'           => (string) ( $channel['start_time'] ?? '00:00:00' ),
                'days'                 => intval( $channel['days'] ?? 7 ),
                'block_duration_hours' => floatval( $channel['block_duration_hours'] ?? 4 ),
                'broll_enable'         => (string) ( $channel['broll_enable'] ?? 'no' ),
                'interstitials_enable' => (string) ( $channel['interstitials_enable'] ?? 'no' ),
                'promo_interval'       => intval( $channel['promo_interval'] ?? 30 ),
                'commercial_interval'  => intval( $channel['commercial_interval'] ?? 15 ),
            ],
            'lists' => [
                'main'         => array_values( $channel['programs'] ?? [] ),
                'broll'        => array_values( $channel['broll'] ?? [] ),
                'interstitial' => array_values( $channel['interstitials'] ?? [] ),
                'fixed'        => array_values( $channel['fixed'] ?? [] ),
            ],
        ];
    }

    /**
     * Keeps the channel as it was before a save, so the save can be undone. Skipped
     * when nothing differs from the newest version already kept.
     */
    public static function remember( $channel_key, array $channel_before, $why = 'save' ) {
        $all  = get_option( self::HISTORY_OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        $list = is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
        $snap = self::snapshot_of( $channel_before );
        $sig  = md5( serialize( $snap ) );
        if ( $list && ( $list[0]['sig'] ?? '' ) === $sig ) return;
        array_unshift( $list, [
            'id' => substr( md5( uniqid( '', true ) ), 0, 12 ), 't' => time(), 'user' => self::user_name(), 'why' => (string) $why, 'sig' => $sig,
            'row' => $snap['row'], 'lists' => $snap['lists'],
            'counts' => array_map( 'count', $snap['lists'] ),
        ] );
        $all[ $channel_key ] = array_slice( $list, 0, self::MAX_VERSIONS );
        update_option( self::HISTORY_OPTION, $all, false );
    }

    public static function versions( $channel_key ) {
        $all = get_option( self::HISTORY_OPTION, [] );
        return is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
    }

    public static function version( $channel_key, $id ) {
        foreach ( self::versions( $channel_key ) as $v ) if ( ( $v['id'] ?? '' ) === $id ) return $v;
        return null;
    }

    /* ------------------------------------------------------------------ *
     * Per-channel rules
     * ------------------------------------------------------------------ */

    public static function rules( $channel_key ) {
        $all = get_option( self::RULES_OPTION, [] );
        $r   = is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
        return self::clean_rules( $r );
    }

    public static function clean_rules( array $r ) {
        $url = trim( (string) ( $r['playback_url'] ?? '' ) );
        return [
            'repeat_hours' => max( 0, min( 168, intval( $r['repeat_hours'] ?? 0 ) ) ),           // 0 = no repeat warning
            'public'       => ! empty( $r['public'] ) && $r['public'] !== 'no',                   // shortcodes may show this channel
            'playback_url' => preg_match( '#^https?://#i', $url ) ? Telemetry_Scheduler::clean_url( $url ) : '',
            'no_mediatailor' => ! empty( $r['no_mediatailor'] ) && $r['no_mediatailor'] !== 'no',   // hides the MediaTailor rows on the Health screen
        ];
    }

    public static function save_rules( $channel_key, array $raw ) {
        $all = get_option( self::RULES_OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        $all[ $channel_key ] = self::clean_rules( $raw );
        update_option( self::RULES_OPTION, $all, false );
        return $all[ $channel_key ];
    }

    /* ------------------------------------------------------------------ *
     * Nightly link check
     * ------------------------------------------------------------------ */

    /** Makes sure the daily check is scheduled (activation, and every admin load). */
    public static function ensure_cron() {
        if ( ! function_exists( 'wp_next_scheduled' ) ) return;
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) wp_schedule_event( time() + 300, 'daily', self::CRON_HOOK );
    }

    public static function clear_cron() {
        if ( function_exists( 'wp_clear_scheduled_hook' ) ) wp_clear_scheduled_hook( self::CRON_HOOK );
    }

    /** WP-Cron: checks every channel within one shared time budget. */
    public static function run_nightly() {
        // Record the days that have ended in the as-run log before the (slow) link checks.
        if ( class_exists( 'Telemetry_AsRun' ) ) {
            Telemetry_AsRun::capture_due( null, time() + 60 );
            Telemetry_AsRun::prune();
        }
        $deadline = time() + self::CHECK_SECONDS;
        foreach ( Telemetry_Scheduler::load_channels() as $key => $channel ) {
            self::check_channel( $key, $channel, $deadline );
            if ( time() >= $deadline ) break;
        }
    }

    /**
     * What a link check looks at: the distinct videos airing in the next CHECK_HOURS,
     * plus the off-air time and the items with no stream URL in that window.
     * Returns {from, until, urls: [url => {title, first_at, expected}], no_url: [...], offair_secs, next_gap}.
     */
    public static function check_targets( array $channel, $now = null ) {
        $now    = $now ?? time();
        $until  = $now + self::CHECK_HOURS * 3600;
        $events = Telemetry_Scheduler::build_window( $channel, $now, $until )['events'];
        $urls = []; $no_url = []; $offair = 0; $next_gap = null;
        foreach ( $events as $e ) {
            $s = max( $e['start_ts'], $now ); $en = min( $e['end_ts'], $until );
            if ( $en <= $s ) continue;
            if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) {
                $offair += $en - $s;
                if ( $next_gap === null ) $next_gap = [ 'at' => $s, 'secs' => $e['end_ts'] - $s ];
                continue;
            }
            $u = Telemetry_MediaTailor::item_url( $e );
            if ( $u === '' ) { $no_url[ (string) $e['title'] ] = $e['start_ts']; continue; }
            if ( ! isset( $urls[ $u ] ) ) $urls[ $u ] = [ 'title' => (string) $e['title'], 'first_at' => $e['start_ts'], 'expected' => empty( $e['truncated'] ) ? intval( $e['full_duration'] ?? $e['duration'] ) : 0 ];
        }
        return [ 'from' => $now, 'until' => $until, 'urls' => $urls, 'no_url' => $no_url, 'offair_secs' => $offair, 'next_gap' => $next_gap ];
    }

    /** Probes one channel's upcoming videos and stores the report. Returns it. */
    public static function check_channel( $channel_key, array $channel, $deadline = null ) {
        $deadline = $deadline ?? ( time() + self::CHECK_SECONDS );
        $t        = self::check_targets( $channel );
        $problems = []; $checked = 0; $stopped = '';
        foreach ( $t['urls'] as $url => $info ) {
            if ( $checked >= self::CHECK_MAX_URLS ) { $stopped = 'limit'; break; }
            if ( time() >= $deadline ) { $stopped = 'time'; break; }
            $r = Telemetry_Preflight::probe( $url, $info['expected'] );
            $checked++;
            if ( ( $r['status'] ?? '' ) !== 'ok' ) {
                $problems[] = [ 'level' => $r['status'] === 'error' ? 'error' : 'warn', 'title' => $info['title'], 'url' => $url, 'at' => $info['first_at'], 'message' => (string) ( $r['message'] ?? '' ) ];
            }
        }
        foreach ( $t['no_url'] as $title => $at ) {
            $problems[] = [ 'level' => 'error', 'title' => $title, 'url' => '', 'at' => $at, 'message' => 'No stream URL.' ];
        }
        usort( $problems, function ( $a, $b ) { return ( $a['level'] === 'error' ? 0 : 1 ) <=> ( $b['level'] === 'error' ? 0 : 1 ) ?: $a['at'] <=> $b['at']; } );
        $report = [
            'time' => time(), 'by' => self::user_name(), 'total' => count( $t['urls'] ), 'checked' => $checked, 'stopped' => $stopped,
            'errors' => count( array_filter( $problems, function ( $p ) { return $p['level'] === 'error'; } ) ),
            'warnings' => count( array_filter( $problems, function ( $p ) { return $p['level'] === 'warn'; } ) ),
            'problems' => array_slice( $problems, 0, 60 ),
        ];
        $all = get_option( self::HEALTH_OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        $all[ $channel_key ] = $report;
        update_option( self::HEALTH_OPTION, $all, false );
        return $report;
    }

    public static function last_check( $channel_key ) {
        $all = get_option( self::HEALTH_OPTION, [] );
        return is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : null;
    }

    /* ------------------------------------------------------------------ *
     * MediaTailor pulse
     * ------------------------------------------------------------------ */

    /** Called when the script or plan is fetched with the channel's token (the scheduled job). */
    public static function note_mt_fetch( $channel_key, array $plan ) {
        $all = get_option( self::FETCH_OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        $all[ $channel_key ] = [ 'time' => time(), 'programs' => count( $plan['programs'] ?? [] ), 'to' => (string) ( $plan['window']['to'] ?? '' ), 'errors' => count( $plan['errors'] ?? [] ) ];
        update_option( self::FETCH_OPTION, $all, false );
    }

    public static function last_mt_fetch( $channel_key ) {
        $all = get_option( self::FETCH_OPTION, [] );
        return is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : null;
    }

    /* ------------------------------------------------------------------ *
     * Health screen data
     * ------------------------------------------------------------------ */

    /** Everything the Health screen shows for one channel. */
    public static function health_of( $channel_key, array $channel, $now = null ) {
        $now     = $now ?? time();
        $targets = self::check_targets( $channel, $now );
        $plan    = Telemetry_MediaTailor::build_plan( $channel, Telemetry_MediaTailor::get_settings( $channel_key ), $now );
        $last    = $plan['programs'] ? end( $plan['programs'] ) : null;
        $today   = Telemetry_Scheduler::local_date( $now );
        $vers    = self::versions( $channel_key );
        return [
            'onair'      => Telemetry_Scheduler::on_air( $channel, $now ),
            'offair'     => $targets['offair_secs'],
            'next_gap'   => $targets['next_gap'],
            'videos'     => count( $targets['urls'] ),
            'no_url'     => count( $targets['no_url'] ),
            'mt'         => [ 'programs' => count( $plan['programs'] ), 'errors' => $plan['errors'], 'until' => $last ? intdiv( $last['start_ms'] + $last['duration_ms'], 1000 ) : null ],
            'mt_fetch'   => self::last_mt_fetch( $channel_key ),
            'check'      => self::last_check( $channel_key ),
            'custom'     => count( Telemetry_Scheduler::custom_day_dates( $channel_key, $today, Telemetry_Scheduler::shift_date( $today, 14 ), true ) ),
            'last_save'  => $vers ? [ 't' => $vers[0]['t'], 'user' => $vers[0]['user'] ] : null,
            'versions'   => count( $vers ),
            'uses_mt'    => ! self::rules( $channel_key )['no_mediatailor'],
            'rights'     => class_exists( 'Telemetry_Rights' ) ? Telemetry_Rights::check_channel( $channel, $now ) : [],
        ];
    }

    /* ------------------------------------------------------------------ *
     * Backup and restore
     * ------------------------------------------------------------------ */

    /** One channel as a plain array: settings, lists, rules, MediaTailor settings, custom days, weekly layouts, templates. */
    public static function backup_of( $channel_key, array $channel ) {
        $snap = self::snapshot_of( $channel );
        $tpl  = get_option( Telemetry_Admin::TEMPLATE_OPTION, [] );
        return [
            'telemetry_backup' => 1,
            'plugin_version'   => defined( 'TELEMETRY_VERSION' ) ? TELEMETRY_VERSION : '',
            'exported_at'      => gmdate( 'c' ),
            'channel_key'      => (string) $channel_key,
            'row'              => $snap['row'],
            'lists'            => $snap['lists'],
            'rules'            => self::rules( $channel_key ),
            'mediatailor'      => Telemetry_MediaTailor::get_settings( $channel_key ),
            'days'             => Telemetry_Scheduler::load_custom_days( $channel_key, '2000-01-01', '2100-12-31', false ),
            'weekly'           => Telemetry_Scheduler::weekly_layouts( $channel_key ),
            'templates'        => is_array( $tpl[ $channel_key ] ?? null ) ? $tpl[ $channel_key ] : [],
        ];
    }

    /**
     * Checks an uploaded backup and returns it cleaned, or a string saying what is wrong.
     * Every list and layout goes through the same cleaning a normal save uses.
     */
    public static function read_backup( $json ) {
        $b = json_decode( (string) $json, true );
        if ( ! is_array( $b ) || empty( $b['telemetry_backup'] ) || ! is_array( $b['row'] ?? null ) || ! is_array( $b['lists'] ?? null ) ) {
            return 'That file isn\'t a Telemetry channel backup.';
        }
        $row  = $b['row'];
        $date = (string) ( $row['start_date'] ?? '' );
        $out  = [
            'row' => [
                'channel_id'           => sanitize_text_field( (string) ( $row['channel_id'] ?? '' ) ),
                'channel_name'         => sanitize_text_field( (string) ( $row['channel_name'] ?? '' ) ),
                'start_date'           => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : wp_date( 'Y-m-d' ),
                'start_time'           => preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', (string) ( $row['start_time'] ?? '' ) ) ? substr( $row['start_time'] . ':00', 0, 8 ) : '00:00:00',
                'days'                 => max( 1, min( 366, intval( $row['days'] ?? 7 ) ) ),
                'block_duration_hours' => max( 0.5, min( 168, floatval( $row['block_duration_hours'] ?? 4 ) ) ),
                'broll_enable'         => ( $row['broll_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
                'interstitials_enable' => ( $row['interstitials_enable'] ?? 'no' ) === 'yes' ? 'yes' : 'no',
                'promo_interval'       => max( 0, min( 1440, intval( $row['promo_interval'] ?? 30 ) ) ),
                'commercial_interval'  => max( 0, min( 1440, intval( $row['commercial_interval'] ?? 15 ) ) ),
            ],
            'lists' => [], 'days' => [], 'weekly' => [], 'templates' => [],
            'rules'       => self::clean_rules( is_array( $b['rules'] ?? null ) ? $b['rules'] : [] ),
            'mediatailor' => is_array( $b['mediatailor'] ?? null ) ? $b['mediatailor'] : [],
        ];
        if ( $out['row']['channel_name'] === '' ) return 'The backup has no channel name.';
        foreach ( [ 'main' => true, 'broll' => false, 'interstitial' => false, 'fixed' => true ] as $type => $has_time ) {
            $out['lists'][ $type ] = Telemetry_Scheduler::normalize_input( $b['lists'][ $type ] ?? [], $has_time );
        }
        foreach ( is_array( $b['days'] ?? null ) ? $b['days'] : [] as $d => $items ) {
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $d ) && is_array( $items ) ) $out['days'][ $d ] = Telemetry_Scheduler::normalize_day_items( $items, 90000 )[0];
        }
        foreach ( is_array( $b['weekly'] ?? null ) ? $b['weekly'] : [] as $w => $items ) {
            if ( is_numeric( $w ) && $w >= 0 && $w <= 6 && is_array( $items ) ) $out['weekly'][ intval( $w ) ] = Telemetry_Scheduler::normalize_day_items( $items, 86400 )[0];
        }
        foreach ( is_array( $b['templates'] ?? null ) ? $b['templates'] : [] as $t ) {
            if ( is_array( $t ) && is_array( $t['items'] ?? null ) ) $out['templates'][] = [ 'name' => sanitize_text_field( (string) ( $t['name'] ?? 'Template' ) ), 'items' => Telemetry_Scheduler::normalize_day_items( $t['items'], 86400 )[0] ];
        }
        return $out;
    }

    /** Creates a new channel from a cleaned backup. Returns its key, or '' if the database refused. */
    public static function restore_backup( array $b ) {
        global $wpdb;
        $base = sanitize_title( $b['row']['channel_name'] );
        if ( $base === '' || strlen( $base ) > 90 ) $base = 'channel-' . substr( md5( $b['row']['channel_name'] ), 0, 12 );
        $existing = Telemetry_Scheduler::load_channels();
        $key = $base; $n = 2;
        while ( isset( $existing[ $key ] ) ) $key = $base . '-' . $n++;
        $name = $key === $base ? $b['row']['channel_name'] : $b['row']['channel_name'] . ' (restored)';

        $wpdb->query( 'START TRANSACTION' );
        $ok = $wpdb->insert( "{$wpdb->prefix}telemetry_channels", array_merge( $b['row'], [ 'channel_key' => $key, 'channel_name' => $name ] ) ) !== false;
        foreach ( $b['lists'] as $type => $items ) $ok = $ok && Telemetry_Admin::insert_list_to_db( $key, $type, $items );
        foreach ( $b['days'] as $d => $items ) {
            $ok = $ok && $wpdb->insert( "{$wpdb->prefix}telemetry_days", [ 'channel_key' => $key, 'air_date' => $d, 'items' => wp_json_encode( $items ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ) !== false;
        }
        $wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
        if ( ! $ok ) return '';

        self::save_rules( $key, $b['rules'] );
        if ( $b['mediatailor'] ) Telemetry_MediaTailor::save_settings( $key, array_merge( $b['mediatailor'], [ 'channel_name' => 'telemetry-' . $key ] ) );   // never the original's AWS channel
        if ( $b['weekly'] ) { $all = get_option( Telemetry_Scheduler::WEEKLY_OPTION, [] ); if ( ! is_array( $all ) ) $all = []; $all[ $key ] = $b['weekly']; update_option( Telemetry_Scheduler::WEEKLY_OPTION, $all, false ); }
        if ( $b['templates'] ) {
            $all = get_option( Telemetry_Admin::TEMPLATE_OPTION, [] ); if ( ! is_array( $all ) ) $all = [];
            foreach ( $b['templates'] as $i => $t ) $all[ $key ][ 'tpl_' . substr( md5( $key . $i . $t['name'] ), 0, 16 ) ] = $t;
            update_option( Telemetry_Admin::TEMPLATE_OPTION, $all, false );
        }
        self::log( 'Restored a channel from a backup file', $key, $name );
        return $key;
    }

    /** admin-post: downloads one channel's backup. Nonce `telemetry_backup`. */
    public static function handle_backup_download() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized', 403 );
        check_admin_referer( 'telemetry_backup' );
        $key     = sanitize_title( wp_unslash( $_GET['channel'] ?? '' ) );
        $channel = Telemetry_Scheduler::load_channel( $key );
        if ( ! $channel ) wp_die( 'Channel not found.', '', [ 'response' => 404 ] );
        if ( ob_get_level() ) @ob_clean();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="telemetry-' . Telemetry_MediaTailor::name( $key ) . '-' . gmdate( 'Ymd' ) . '.json"' );
        echo wp_json_encode( self::backup_of( $key, $channel ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        self::log( 'Downloaded a backup', $key );
        exit;
    }

    /* ------------------------------------------------------------------ *
     * Health screen (view=health)
     * ------------------------------------------------------------------ */

    /** Handles the Health screen's forms: "Check links now" and "Restore from a backup". */
    public static function process_health_posts() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_health_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_health_nonce'] ) ), 'telemetry_health' ) ) {
            Telemetry_Admin::notice( 'error', 'Nothing was done because this page had been open too long. Reload it and try again.' );
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) return;

        if ( isset( $_POST['telemetry_check_now'] ) ) {
            $key     = sanitize_title( wp_unslash( $_POST['telemetry_check_now'] ) );
            $channel = Telemetry_Scheduler::load_channel( $key );
            if ( ! $channel ) return;
            $r = self::check_channel( $key, $channel, time() + 50 );
            self::log( 'Checked the next ' . self::CHECK_HOURS . ' hours of links', $key, $r['errors'] . ' problems, ' . $r['warnings'] . ' warnings' );
            Telemetry_Admin::notice( $r['errors'] ? 'error' : ( $r['warnings'] ? 'warning' : 'success' ), esc_html( sprintf(
                'Checked %d of %d videos airing on %s in the next %d hours: %d %s, %d %s.%s',
                $r['checked'], $r['total'], $channel['name'], self::CHECK_HOURS, $r['errors'], $r['errors'] === 1 ? 'problem' : 'problems', $r['warnings'], $r['warnings'] === 1 ? 'warning' : 'warnings',
                $r['stopped'] ? ' It stopped early to stay within the time a page may take; the nightly check covers more.' : ''
            ) ) );
        } elseif ( isset( $_POST['telemetry_restore_backup'] ) ) {
            $tmp = $_FILES['telemetry_backup_file']['tmp_name'] ?? '';
            if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) { Telemetry_Admin::notice( 'error', 'Choose a backup file first.' ); return; }
            if ( filesize( $tmp ) > 20 * 1024 * 1024 ) { Telemetry_Admin::notice( 'error', 'That file is too large to be a channel backup.' ); return; }
            $b = self::read_backup( file_get_contents( $tmp ) );
            if ( is_string( $b ) ) { Telemetry_Admin::notice( 'error', esc_html( $b ) ); return; }
            $key = self::restore_backup( $b );
            if ( $key === '' ) { Telemetry_Admin::notice( 'error', 'The channel could not be restored: the database refused it. Nothing was changed.' ); return; }
            Telemetry_Admin::notice( 'success', 'Restored as a new channel. <a href="' . esc_url( add_query_arg( [ 'page' => 'xmltv-generator', 'channel' => $key ], admin_url( 'admin.php' ) ) ) . '">Open it</a>. It has new feed links, and its MediaTailor channel name was reset so it can\'t write to the original\'s.' );
        }
    }

    public static function render_health_view() {
        $channels = Telemetry_Scheduler::load_channels();
        $now      = time();
        $health   = [];
        foreach ( $channels as $key => $ch ) $health[ $key ] = self::health_of( $key, $ch, $now );
        $log        = self::get_log( 60 );
        $next_check = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( self::CRON_HOOK ) : false;
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-health.php';
    }
}
