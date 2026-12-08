<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The "make it easy" features: the first-channel wizard, adding videos by pasting
 * links, building a block automatically, the sample channel, search, the publish
 * check and the Home screen. Each one is a thin layer over what the other classes
 * already do, so nothing here stores schedule data in a new place.
 */
class Telemetry_Easy {

    const NONCE         = 'telemetry_easy';
    const SAMPLE_KEY    = 'sample-channel';
    const SAMPLE_PREFIX = 'sample_';
    const PASTE_MAX     = 60;     // links per paste
    const PASTE_SECONDS = 45;     // time spent measuring them

    private static $notices = [];
    public static function note( $class, $html ) { self::$notices[] = [ $class, $html ]; }
    public static function take_notices() { $n = self::$notices; self::$notices = []; return $n; }

    /** The channel a screen is showing: the one in the address, or the first channel when none is named. */
    public static function current_channel() {
        $key = isset( $_REQUEST['channel'] ) ? sanitize_title( wp_unslash( $_REQUEST['channel'] ) ) : '';
        if ( $key !== '' && Telemetry_Scheduler::load_channel( $key ) ) return $key;
        $all = Telemetry_Scheduler::load_channels();
        return $all ? (string) array_key_first( $all ) : '';
    }

    /* ------------------------------------------------------------ paste links */

    /** "Big Show - Episode 2" from ".../big_show-episode%202/index.m3u8". */
    public static function title_from_url( $url ) {
        $path  = rawurldecode( (string) parse_url( $url, PHP_URL_PATH ) );
        $parts = array_values( array_filter( explode( '/', $path ), 'strlen' ) );
        $name  = $parts ? end( $parts ) : '';
        $stem  = preg_replace( '/\.[A-Za-z0-9]{2,5}$/', '', $name );
        // "index", "master" and "playlist" say nothing: use the folder above instead.
        if ( in_array( strtolower( $stem ), [ 'index', 'master', 'playlist', 'main', 'stream', 'manifest', 'video', 'hls', 'out', 'output' ], true ) && count( $parts ) > 1 ) $stem = $parts[ count( $parts ) - 2 ];
        $t = trim( preg_replace( '/\s+/', ' ', str_replace( [ '_', '-', '.', '+' ], ' ', $stem ) ) );
        if ( $t === '' ) $t = (string) parse_url( $url, PHP_URL_HOST );
        return function_exists( 'mb_convert_case' ) ? mb_convert_case( $t, MB_CASE_TITLE, 'UTF-8' ) : ucwords( strtolower( $t ) );
    }

    /**
     * One video per line: a link on its own, or "Title | link" (a tab or comma works too).
     * Returns {links: [{title, url}], bad: [line text]}.
     */
    public static function parse_links( $text ) {
        $links = []; $bad = []; $seen = [];
        foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
            $line = trim( $line );
            if ( $line === '' ) continue;
            if ( ! preg_match( '#https?://[^\s|,"<>]+#i', $line, $m ) ) { $bad[] = function_exists( 'mb_substr' ) ? mb_substr( $line, 0, 60 ) : substr( $line, 0, 60 ); continue; }
            $url   = rtrim( $m[0], '.,;)' );
            $title = trim( str_replace( $m[0], '', $line ), " \t|,;\"'" );
            if ( isset( $seen[ $url ] ) ) continue;
            $seen[ $url ] = true;
            $links[] = [ 'title' => $title !== '' ? $title : self::title_from_url( $url ), 'url' => $url ];
        }
        return [ 'links' => $links, 'bad' => $bad ];
    }

    /**
     * Adds pasted links to the library, measuring each video's real length while time
     * allows. $probe (for tests) takes a URL and returns seconds or null.
     * Returns {added, measured, guessed, dupes, bad, skipped, ids}.
     */
    public static function import_links( $text, $category = 'feature', $deadline = null, ?callable $probe = null ) {
        $parsed   = self::parse_links( $text );
        $library  = (array) get_option( 'xmltv_program_library', [] );
        $have     = [];
        foreach ( $library as $a ) if ( is_array( $a ) && ( $a['url'] ?? '' ) !== '' ) $have[ $a['url'] ] = true;
        $deadline = $deadline ?? time() + self::PASTE_SECONDS;
        $probe    = $probe ?: function ( $url ) { $r = Telemetry_Preflight::probe( $url ); return ! empty( $r['media_duration'] ) ? intval( round( $r['media_duration'] ) ) : null; };
        $category = in_array( $category, [ 'feature', 'live', 'promo', 'commercial', 'broll' ], true ) ? $category : 'feature';
        $res = [ 'added' => 0, 'measured' => 0, 'guessed' => 0, 'dupes' => 0, 'bad' => count( $parsed['bad'] ), 'skipped' => 0, 'ids' => [] ];
        foreach ( $parsed['links'] as $i => $l ) {
            if ( $i >= self::PASTE_MAX ) { $res['skipped']++; continue; }
            $url = function_exists( 'esc_url_raw' ) ? esc_url_raw( $l['url'], [ 'http', 'https' ] ) : $l['url'];
            if ( $url === '' ) { $res['bad']++; continue; }
            if ( isset( $have[ $url ] ) ) { $res['dupes']++; continue; }
            $secs = time() < $deadline ? $probe( $url ) : null;
            if ( $secs && $secs > 0 ) $res['measured']++; else { $secs = 1800; $res['guessed']++; }
            $id = 'paste_' . substr( md5( $url . microtime( true ) . $i ), 0, 16 );
            $library[ $id ] = [ 'rights_start' => '', 'rights_end' => '', 'rights_runs' => 0, 'title' => sanitize_text_field( $l['title'] ), 'desc' => '', 'duration' => intval( $secs ), 'url' => $url, 'vod_source' => '',
                'category' => $category, 'sub_title' => '', 'episode_num' => '', 'icon_url' => '', 'rating' => '', 'date' => '', 'series' => '', 'is_new' => '', 'is_live' => '' ];
            $have[ $url ] = true;
            $res['added']++; $res['ids'][] = $id;
        }
        if ( $res['added'] ) update_option( 'xmltv_program_library', $library, false );
        return $res;
    }

    public static function links_message( array $r ) {
        if ( ! $r['added'] ) return 'No videos were added.' . ( $r['dupes'] ? ' ' . $r['dupes'] . ( $r['dupes'] === 1 ? ' link is' : ' links are' ) . ' already in the library.' : '' ) . ( $r['bad'] ? ' ' . $r['bad'] . ( $r['bad'] === 1 ? ' line has' : ' lines have' ) . ' no web link.' : ' Paste one link per line, each starting with http:// or https://.' );
        $m = 'Added ' . $r['added'] . ( $r['added'] === 1 ? ' video' : ' videos' ) . '.';
        if ( $r['measured'] ) $m .= ' ' . ( $r['measured'] === $r['added'] ? 'Every length was measured from the video itself.' : $r['measured'] . ' had their length measured from the video.' );
        if ( $r['guessed'] ) $m .= ' ' . $r['guessed'] . ' could not be measured and ' . ( $r['guessed'] === 1 ? 'was' : 'were' ) . ' set to 30 minutes: correct ' . ( $r['guessed'] === 1 ? 'it' : 'them' ) . ' with Edit, or try Verify all durations.';
        if ( $r['dupes'] ) $m .= ' ' . $r['dupes'] . ' already in the library ' . ( $r['dupes'] === 1 ? 'was' : 'were' ) . ' left out.';
        if ( $r['bad'] ) $m .= ' ' . $r['bad'] . ( $r['bad'] === 1 ? ' line had' : ' lines had' ) . ' no web link.';
        if ( $r['skipped'] ) $m .= ' Only the first ' . self::PASTE_MAX . ' links were taken; paste the other ' . $r['skipped'] . ' next.';
        return $m;
    }

    /* ------------------------------------------------------------ fill it for me */

    /**
     * Chooses programs to fill $remaining seconds: each pick is the best suggestion after
     * the one before, so series run in order and nothing repeats until it has to.
     * Returns the chosen library items, in order.
     */
    public static function fill( array $library, $remaining, array $used = [], array $last = [], $now = null ) {
        $remaining = intval( $remaining );
        $out = []; $guard = 0;
        $shortest = PHP_INT_MAX;
        foreach ( $library as $a ) {
            if ( ! is_array( $a ) || in_array( strtolower( (string) ( $a['category'] ?? '' ) ), [ 'promo', 'commercial', 'broll' ], true ) ) continue;
            $d = intval( $a['duration'] ?? 0 );
            if ( $d > 0 ) $shortest = min( $shortest, $d );
        }
        while ( $remaining >= $shortest && $guard++ < 500 ) {
            // TIGHT keeps "it fits" from counting when there is lots of room; here fitting is the whole point.
            $ranked = Telemetry_Suggest::rank( $library, [ 'remaining' => min( $remaining, Telemetry_Suggest::TIGHT ), 'last' => $last, 'used' => $used, 'list' => 'main' ], $now );
            $pick = null;
            foreach ( $ranked as $r ) { if ( intval( $r['item']['duration'] ) <= $remaining ) { $pick = $r['item']; break; } }
            if ( ! $pick ) {
                // Nothing related fits: take the longest unused asset that does, then the longest used one.
                $best = null; $best_used = null;
                foreach ( $library as $a ) {
                    if ( ! is_array( $a ) || in_array( strtolower( (string) ( $a['category'] ?? '' ) ), [ 'promo', 'commercial', 'broll' ], true ) ) continue;
                    $d = intval( $a['duration'] ?? 0 );
                    if ( $d <= 0 || $d > $remaining || in_array( Telemetry_Rights::status( $a, $now )['state'], [ 'expired', 'not_yet' ], true ) ) continue;
                    $is_used = false;
                    foreach ( $used as $u ) if ( Telemetry_Rights::key_of( $u ) === Telemetry_Rights::key_of( $a ) ) { $is_used = true; break; }
                    if ( $is_used ) { if ( ! $best_used || $d > intval( $best_used['duration'] ) ) $best_used = $a; }
                    elseif ( ! $best || $d > intval( $best['duration'] ) ) $best = $a;
                }
                $pick = $best ?: $best_used;
            }
            if ( ! $pick ) break;
            $out[]      = $pick;
            $used[]     = [ 'title' => $pick['title'], 'url' => $pick['url'] ?? '' ];
            $last       = $pick;
            $remaining -= intval( $pick['duration'] );
        }
        return $out;
    }

    public static function handle_fill() {
        check_ajax_referer( 'telemetry_library_search', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $raw = json_decode( wp_unslash( $_POST['context'] ?? '' ), true );
        if ( ! is_array( $raw ) ) wp_send_json_error( 'Bad request', 400 );
        $clean = function ( $it ) { $o = []; foreach ( [ 'title', 'series', 'episode_num', 'category', 'rating', 'date', 'url' ] as $k ) $o[ $k ] = sanitize_text_field( (string) ( is_array( $it ) ? ( $it[ $k ] ?? '' ) : '' ) ); return $o; };
        $items = self::fill( (array) get_option( 'xmltv_program_library', [] ), max( 0, min( 7 * 86400, intval( $raw['remaining'] ?? 0 ) ) ), array_map( $clean, array_slice( (array) ( $raw['used'] ?? [] ), 0, 2000 ) ), $clean( $raw['last'] ?? [] ) );
        $secs = 0; foreach ( $items as $it ) $secs += intval( $it['duration'] );
        wp_send_json_success( [ 'items' => $items, 'seconds' => $secs ] );
    }

    /* ------------------------------------------------------------ channels: wizard and sample */

    /**
     * Creates a channel. $opts: block_hours, broll (bool), programs / broll_items (library items).
     * Returns the new channel key, or a string starting with "!" that says why not.
     */
    public static function create_channel( $name, array $opts = [] ) {
        global $wpdb;
        $name = sanitize_text_field( (string) $name );
        $key  = sanitize_title( $name );
        if ( strlen( $key ) > 100 ) $key = sanitize_title( 'channel-' . substr( md5( $name ), 0, 12 ) );
        if ( $key === '' ) return '!Give the channel a name with at least one letter or number.';
        if ( Telemetry_Scheduler::load_channel( $key ) ) return '!A channel with that name already exists.';
        $block = max( 0.5, min( 168, floatval( $opts['block_hours'] ?? 4 ) ) );
        $ok = $wpdb->insert( "{$wpdb->prefix}telemetry_channels", [
            'channel_key' => $key, 'channel_id' => $key . '.tv', 'channel_name' => function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 255 ) : substr( $name, 0, 255 ),
            'start_date' => wp_date( 'Y-m-d' ), 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => $block,
            'broll_enable' => ! empty( $opts['broll'] ) ? 'yes' : 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15,
        ] );
        if ( ! $ok ) return '!The channel could not be created: ' . $wpdb->last_error;
        if ( ! empty( $opts['programs'] ) ) Telemetry_Admin::insert_list_to_db( $key, 'main', array_values( $opts['programs'] ) );
        if ( ! empty( $opts['broll_items'] ) ) Telemetry_Admin::insert_list_to_db( $key, 'broll', array_values( $opts['broll_items'] ) );
        Telemetry_Ops::log( 'Created the channel', $key, $name );
        return $key;
    }

    /** Three open films from the Blender Foundation on public test streams, plus a short loop of one of them. */
    public static function sample_assets() {
        $a = function ( $title, $secs, $url, $x = [] ) { return array_merge( [ 'rights_start' => '', 'rights_end' => '', 'rights_runs' => 0, 'title' => $title, 'desc' => 'Sample video. Remove the sample from Settings when you are done exploring.', 'duration' => $secs, 'url' => $url,
            'vod_source' => '', 'category' => 'feature', 'sub_title' => '', 'episode_num' => '', 'icon_url' => '', 'rating' => 'TV-G', 'date' => '', 'series' => '', 'is_new' => '', 'is_live' => '' ], $x ); };
        return [
            self::SAMPLE_PREFIX . 'bunny'  => $a( 'Sample: Big Buck Bunny', 634, 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8', [ 'date' => '2008' ] ),
            self::SAMPLE_PREFIX . 'sintel' => $a( 'Sample: Sintel', 888, 'https://bitdash-a.akamaihd.net/content/sintel/hls/playlist.m3u8', [ 'date' => '2010' ] ),
            self::SAMPLE_PREFIX . 'steel'  => $a( 'Sample: Tears of Steel', 734, 'https://demo.unified-streaming.com/k8s/features/stable/video/tears-of-steel/tears-of-steel.ism/.m3u8', [ 'date' => '2012' ] ),
            self::SAMPLE_PREFIX . 'ep1'    => $a( 'Sample Show: Episode 1', 634, 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8?ep=1', [ 'series' => 'Sample Show', 'episode_num' => 'S1E1' ] ),
            self::SAMPLE_PREFIX . 'ep2'    => $a( 'Sample Show: Episode 2', 634, 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8?ep=2', [ 'series' => 'Sample Show', 'episode_num' => 'S1E2' ] ),
            self::SAMPLE_PREFIX . 'loop'   => $a( 'Sample: Station loop', 634, 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8?loop=1', [ 'category' => 'broll' ] ),
        ];
    }

    public static function has_sample() {
        if ( Telemetry_Scheduler::load_channel( self::SAMPLE_KEY ) ) return true;
        foreach ( array_keys( (array) get_option( 'xmltv_program_library', [] ) ) as $id ) if ( strpos( (string) $id, self::SAMPLE_PREFIX ) === 0 ) return true;
        return false;
    }

    public static function add_sample() {
        $library = (array) get_option( 'xmltv_program_library', [] );
        $assets  = self::sample_assets();
        update_option( 'xmltv_program_library', $assets + $library, false );
        if ( Telemetry_Scheduler::load_channel( self::SAMPLE_KEY ) ) return self::SAMPLE_KEY;
        $seq = [ $assets[ self::SAMPLE_PREFIX . 'ep1' ], $assets[ self::SAMPLE_PREFIX . 'bunny' ], $assets[ self::SAMPLE_PREFIX . 'ep2' ], $assets[ self::SAMPLE_PREFIX . 'sintel' ], $assets[ self::SAMPLE_PREFIX . 'steel' ] ];
        return self::create_channel( 'Sample channel', [ 'block_hours' => 1, 'broll' => true, 'programs' => $seq, 'broll_items' => [ $assets[ self::SAMPLE_PREFIX . 'loop' ] ] ] );
    }

    /** Removes the sample channel and the sample videos. Videos you added yourself are never touched. */
    public static function remove_sample() {
        global $wpdb;
        $library = (array) get_option( 'xmltv_program_library', [] );
        $n = 0;
        foreach ( array_keys( $library ) as $id ) if ( strpos( (string) $id, self::SAMPLE_PREFIX ) === 0 ) { unset( $library[ $id ] ); $n++; }
        update_option( 'xmltv_program_library', $library, false );
        foreach ( [ 'telemetry_programs', 'telemetry_channels', 'telemetry_days' ] as $t ) $wpdb->delete( $wpdb->prefix . $t, [ 'channel_key' => self::SAMPLE_KEY ] );
        Telemetry_Ops::log( 'Removed the sample channel' );
        return $n;
    }

    /** admin_init: the wizard, the sample buttons and the paste box post here before the page prints. */
    public static function process_posts() {
        if ( ( $_GET['page'] ?? '' ) !== 'xmltv-generator' || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_easy_nonce'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_easy_nonce'] ) ), self::NONCE ) ) { self::note( 'error', 'Nothing was done because this page had been open too long. Reload it and try again.' ); return; }

        if ( isset( $_POST['telemetry_sample_add'] ) ) {
            $key = self::add_sample();
            if ( $key[0] === '!' ) { self::note( 'error', esc_html( substr( $key, 1 ) ) ); return; }
            $_GET['channel'] = $key; $_GET['view'] = '';
            self::note( 'success', 'The sample channel is ready: three short films, a two-episode series and a filler loop in a one-hour block. Change anything you like. Remove it any time from <strong>Settings &gt; Data and backups</strong>.' );
        } elseif ( isset( $_POST['telemetry_sample_remove'] ) ) {
            $n = self::remove_sample();
            self::note( 'success', 'Removed the sample channel and its ' . intval( $n ) . ' sample videos. Nothing of yours was touched.' );
        } elseif ( isset( $_POST['telemetry_paste_links'] ) ) {
            $r = self::import_links( wp_unslash( $_POST['links'] ?? '' ), sanitize_key( wp_unslash( $_POST['links_category'] ?? 'feature' ) ) );
            if ( $r['added'] ) Telemetry_Ops::log( 'Added videos from pasted links', '', $r['added'] . ' videos' );
            self::note( $r['added'] ? ( $r['guessed'] || $r['bad'] ? 'warning' : 'success' ) : 'error', esc_html( self::links_message( $r ) ) );
        } elseif ( isset( $_POST['telemetry_wizard'] ) ) {
            $w     = wp_unslash( $_POST['w'] ?? [] );
            $w     = is_array( $w ) ? $w : [];
            $hours = [ '24' => 24, '12' => 12, '6' => 6, '4' => 4, '1' => 1 ][ (string) ( $w['block'] ?? '4' ) ] ?? 4;
            $name  = sanitize_text_field( (string) ( $w['name'] ?? '' ) );
            if ( sanitize_title( $name ) === '' ) { self::note( 'error', 'Give the channel a name with at least one letter or number.' ); return; }
            if ( Telemetry_Scheduler::load_channel( sanitize_title( $name ) ) ) { self::note( 'warning', 'A channel with that name already exists.' ); return; }
            $links = trim( (string) ( $w['links'] ?? '' ) );
            $r     = $links !== '' ? self::import_links( $links ) : null;
            $library = (array) get_option( 'xmltv_program_library', [] );
            $programs = ! empty( $w['build'] ) ? self::fill( $library, $hours * 3600 ) : [];
            $loop = [];
            if ( ( $w['gaps'] ?? 'loop' ) === 'loop' ) foreach ( $library as $a ) if ( is_array( $a ) && strtolower( (string) ( $a['category'] ?? '' ) ) === 'broll' && intval( $a['duration'] ?? 0 ) > 0 ) $loop[] = $a;
            $key = self::create_channel( $name, [ 'block_hours' => $hours, 'broll' => ( $w['gaps'] ?? 'loop' ) === 'loop', 'programs' => $programs, 'broll_items' => $loop ] );
            if ( $key[0] === '!' ) { self::note( 'error', esc_html( substr( $key, 1 ) ) ); return; }
            $_GET['channel'] = $key; $_GET['view'] = '';
            $msg = 'Created <strong>' . esc_html( $name ) . '</strong>, repeating every ' . $hours . ( $hours === 1 ? ' hour' : ' hours' ) . '.';
            if ( $r ) $msg .= ' ' . esc_html( self::links_message( $r ) );
            if ( $programs ) $msg .= ' The first block was filled with ' . count( $programs ) . ( count( $programs ) === 1 ? ' program' : ' programs' ) . ' from the library; rearrange them as you like.';
            elseif ( ! empty( $w['build'] ) ) $msg .= ' There were no videos to fill the block with yet: add some to the Library, then use <em>Fill it for me</em>.';
            if ( ( $w['gaps'] ?? 'loop' ) === 'loop' && ! $loop ) $msg .= ' Gaps are set to play filler, but there is no filler clip yet: add a short loop to the B-roll tab.';
            self::note( 'success', $msg );
        }
    }

    /* ------------------------------------------------------------ search */

    public static function index() {
        $b = admin_url( 'admin.php?page=xmltv-generator' );
        $v = function ( $view, $hash = '' ) use ( $b ) { return ( $view === '' ? $b : add_query_arg( 'view', $view, $b ) ) . $hash; };
        $rows = [
            [ 'Screen', 'Home', $v( 'home' ), 'start overview dashboard status' ],
            [ 'Screen', 'Schedule', $v( '' ), 'sequence lineup programs block breaks b-roll filler fixed events export publish save' ],
            [ 'Screen', 'Day editor', $v( 'day' ), 'custom day holiday special timeline weekly layout template' ],
            [ 'Screen', 'Guide grid', $v( 'grid' ), 'epg program guide week hours' ],
            [ 'Screen', 'Library', $v( 'library' ), 'videos assets catalog import csv spreadsheet durations' ],
            [ 'Screen', 'Promos', $v( 'campaigns' ), 'promo campaign promotion premiere' ],
            [ 'Screen', 'As-run', $v( 'asrun' ), 'aired log record reconcile missed playout report' ],
            [ 'Screen', 'Health', $v( 'health' ), 'links check broken status activity backup restore' ],
            [ 'Screen', 'Settings', $v( 'settings' ), 'options preferences configuration' ],
            [ 'Screen', 'Help', $v( 'manual' ), 'manual guide documentation how to' ],
            [ 'Do', 'Add a video', $v( 'library', '#tm-lib-asset-form' ), 'new asset upload create' ],
            [ 'Do', 'Paste video links', $v( 'library', '#tm-paste' ), 'bulk add urls import many' ],
            [ 'Do', 'Import a spreadsheet of videos', $v( 'library', '#tm-csv' ), 'csv excel bulk' ],
            [ 'Do', 'Check video links', $v( 'health' ), 'verify broken test pre-flight' ],
            [ 'Do', 'Create a promo campaign', $v( 'campaigns', '#tm-camp-form' ), 'promotion' ],
            [ 'Do', 'Import a playout log', $v( 'asrun', '#tm-asrun-file' ), 'as-run reconcile' ],
            [ 'Do', 'Download a channel backup', $v( 'settings', '#set-data' ), 'export save copy' ],
            [ 'Do', 'Restore a backup', $v( 'health', '#tm-backup-file' ), 'import recover' ],
            [ 'Setting', 'Theme and colors', $v( 'settings', '#set-look' ), 'appearance dark light mode skin look' ],
            [ 'Setting', 'Tips and suggestions', $v( 'settings', '#set-help' ), 'next step coach hints plain words language' ],
            [ 'Setting', 'Time zone', $v( 'settings', '#set-general' ), 'clock timezone region' ],
            [ 'Setting', 'Channel name and guide ID', $v( 'settings', '#set-channel' ), 'rename playback url public' ],
            [ 'Setting', 'Start date and block length', $v( 'settings', '#set-schedule' ), 'days in guide repeat hours' ],
            [ 'Setting', 'Gaps and breaks', $v( 'settings', '#set-gaps' ), 'b-roll filler promo ad interval off air' ],
            [ 'Setting', 'AWS MediaTailor', $v( 'settings', '#set-mt' ), 'aws region tier slate broadcast' ],
            [ 'Setting', 'Publish endpoint', $v( 'settings', '#set-mt' ), 'aws mediatailor api key address send push https' ],
            [ 'Setting', 'Sample channel', $v( 'settings', '#set-data' ), 'demo example try remove' ],
            [ 'Help', 'Getting started', $v( 'manual', '#start' ), 'begin first tutorial video' ],
            [ 'Help', 'How the schedule is built', $v( 'manual', '#how' ), 'rules order blocks' ],
            [ 'Help', 'Suggestions', $v( 'manual', '#suggest' ), 'recommend next episode' ],
            [ 'Help', 'Rights', $v( 'manual', '#rights' ), 'licence license window runs expire' ],
            [ 'Help', 'Promo campaigns', $v( 'manual', '#campaigns' ), 'promotion' ],
            [ 'Help', 'As-run record', $v( 'manual', '#asrun' ), 'aired log' ],
            [ 'Help', 'Exports and feed links', $v( 'manual', '#feeds' ), 'xmltv m3u8 csv calendar link' ],
            [ 'Help', 'AWS MediaTailor guide', $v( 'manual', '#mediatailor' ), 'broadcast script publish playback url 403' ],
            [ 'Help', 'Troubleshooting', $v( 'manual', '#trouble' ), 'problem error fix' ],
        ];
        return $rows;
    }

    /** Screens, things to do, settings, help topics, channels, videos and campaigns matching $q. */
    public static function search( $q, $limit = 12 ) {
        $q = Telemetry_Rights::fold( $q );
        if ( $q === '' ) return [];
        $words = array_values( array_filter( preg_split( '/\s+/', $q ), 'strlen' ) );
        $score = function ( $label, $extra ) use ( $words, $q ) {
            $l = Telemetry_Rights::fold( $label ); $x = $l . ' ' . Telemetry_Rights::fold( $extra );
            $s = 0;
            foreach ( $words as $w ) { if ( strpos( $x, $w ) === false ) return 0; $s += strpos( $l, $w ) === 0 ? 5 : ( strpos( $l, $w ) !== false ? 3 : 1 ); }
            return $s + ( $l === $q ? 10 : 0 );
        };
        $out = [];
        foreach ( self::index() as $r ) { $s = $score( $r[1], $r[3] ); if ( $s ) $out[] = [ 'type' => $r[0], 'label' => $r[1], 'url' => $r[2], 's' => $s + 1 ]; }
        $b = admin_url( 'admin.php?page=xmltv-generator' );
        foreach ( Telemetry_Scheduler::load_channels() as $key => $ch ) { $s = $score( $ch['name'], $key . ' channel' ); if ( $s ) $out[] = [ 'type' => 'Channel', 'label' => $ch['name'], 'url' => add_query_arg( 'channel', $key, $b ), 's' => $s + 2 ]; }
        $n = 0;
        foreach ( (array) get_option( 'xmltv_program_library', [] ) as $a ) {
            if ( ! is_array( $a ) ) continue;
            $s = $score( (string) ( $a['title'] ?? '' ), (string) ( $a['series'] ?? '' ) . ' ' . (string) ( $a['sub_title'] ?? '' ) );
            if ( ! $s ) continue;
            $out[] = [ 'type' => 'Video', 'label' => (string) $a['title'], 'url' => add_query_arg( [ 'view' => 'library', 's' => rawurlencode( (string) $a['title'] ) ], $b ), 's' => $s ];
            if ( ++$n >= 40 ) break;
        }
        if ( class_exists( 'Telemetry_Campaigns' ) ) foreach ( Telemetry_Campaigns::all() as $id => $c ) { $s = $score( (string) $c['name'], 'promo campaign ' . (string) ( $c['promotes'] ?? '' ) ); if ( $s ) $out[] = [ 'type' => 'Campaign', 'label' => (string) $c['name'], 'url' => add_query_arg( [ 'view' => 'campaigns', 'edit' => $id ], $b ), 's' => $s ]; }
        usort( $out, function ( $x, $y ) { return $y['s'] <=> $x['s'] ?: strnatcasecmp( $x['label'], $y['label'] ); } );
        return array_map( function ( $r ) { unset( $r['s'] ); return $r; }, array_slice( $out, 0, $limit ) );
    }

    public static function handle_search() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        wp_send_json_success( [ 'results' => self::search( sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ) ) ] );
    }

    /* ------------------------------------------------------------ publish */

    /**
     * Is the saved schedule ready to go out, and where are its links?
     * Returns {name, ok, checks: [{level: ok|warn|error, text, fix: {label, url} | null}], links: [{label, url, hint}]}.
     */
    public static function publish_info( $key, $now = null ) {
        $channel = Telemetry_Scheduler::load_channel( $key );
        if ( ! $channel ) return null;
        $now  = $now ?? time();
        $b    = admin_url( 'admin.php?page=xmltv-generator' );
        $here = add_query_arg( 'channel', $key, $b );
        $c    = [];
        $add  = function ( $level, $text, $label = '', $url = '' ) use ( &$c ) { $c[] = [ 'level' => $level, 'text' => $text, 'fix' => $label !== '' ? [ 'label' => $label, 'url' => $url ] : null ]; };
        if ( ! $channel['programs'] ) {
            $add( 'error', 'The sequence is empty, so nothing would air.', 'Add programs', $here );
        } else {
            $t = Telemetry_Ops::check_targets( $channel, $now );
            $add( 'ok', count( $channel['programs'] ) . ( count( $channel['programs'] ) === 1 ? ' program' : ' programs' ) . ' in the sequence; ' . count( $t['urls'] ) . ( count( $t['urls'] ) === 1 ? ' video airs' : ' videos air' ) . ' in the next 48 hours.' );
            if ( $t['offair_secs'] > 0 ) $add( 'warn', 'Off air for about ' . Telemetry_AsRun::span( $t['offair_secs'] ) . ' of the next 48 hours.', 'Fill the gaps', $here . '#xmltv-panel-breaks' );
            else $add( 'ok', 'Something is scheduled for every minute of the next 48 hours.' );
            if ( $t['no_url'] ) $add( 'error', count( $t['no_url'] ) . ( count( $t['no_url'] ) === 1 ? ' item has' : ' items have' ) . ' no stream link (first: "' . array_key_first( $t['no_url'] ) . '").', 'Open the schedule', $here );
            $chk = Telemetry_Ops::last_check( $key );
            if ( ! $chk ) $add( 'warn', 'The video links have not been checked yet.', 'Check links', add_query_arg( 'view', 'health', $b ) );
            elseif ( ! empty( $chk['errors'] ) ) $add( 'error', intval( $chk['errors'] ) . ( intval( $chk['errors'] ) === 1 ? ' video link failed' : ' video links failed' ) . ' the last check.', 'See which', add_query_arg( 'view', 'health', $b ) );
            else $add( 'ok', 'Every video link passed the last check.' );
            $rights = Telemetry_Rights::check_channel( $channel, $now );
            if ( $rights ) $add( $rights[0]['level'] === 'error' ? 'error' : 'warn', $rights[0]['message'] . ( count( $rights ) > 1 ? ' And ' . ( count( $rights ) - 1 ) . ' more.' : '' ), 'Open the Library', add_query_arg( 'view', 'library', $b ) );
        }
        $links = [
            [ 'label' => 'Guide feed (XMLTV)', 'url' => Telemetry_Export::feed_url( $key, 'xmltv' ), 'hint' => 'Paste into your guide or EPG app.' ],
            [ 'label' => 'Playlist (M3U8)', 'url' => Telemetry_Export::feed_url( $key, 'm3u8' ), 'hint' => 'The scheduled videos in order.' ],
            [ 'label' => 'Printable schedule', 'url' => Telemetry_Export::feed_url( $key, 'human' ), 'hint' => 'A page to read or print.' ],
        ];
        if ( ! Telemetry_Ops::rules( $key )['no_mediatailor'] ) $links[] = [ 'label' => 'MediaTailor script', 'url' => Telemetry_Export::feed_url( $key, 'mediatailor' ), 'hint' => 'Run it where the AWS command line is signed in. See Help.' ];
        // With a publish endpoint saved for the channel, the window can send the schedule itself (Check and Publish).
        $send = null;
        if ( class_exists( 'Telemetry_Publish' ) && ! Telemetry_Ops::rules( $key )['no_mediatailor'] ) {
            $st = Telemetry_Publish::status( $key );
            if ( $st['endpoint'] !== '' ) $send = [ 'host' => $st['host'], 'ready' => $st['ready'], 'channel' => Telemetry_MediaTailor::get_settings( $key )['channel_name'], 'settings' => add_query_arg( [ 'view' => 'settings', 'channel' => $key ], $b ) . '#set-mt' ];
        }
        $errors = count( array_filter( $c, function ( $x ) { return $x['level'] === 'error'; } ) );
        return [ 'send' => $send, 'name' => $channel['name'], 'ok' => $errors === 0, 'errors' => $errors, 'warnings' => count( array_filter( $c, function ( $x ) { return $x['level'] === 'warn'; } ) ), 'checks' => $c, 'links' => $links ];
    }

    public static function handle_publish() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $info = self::publish_info( self::current_channel() );
        if ( ! $info ) wp_send_json_error( 'Channel not found', 404 );
        if ( class_exists( 'Telemetry_Coach' ) ) Telemetry_Coach::mark_seen( 'export' );
        wp_send_json_success( $info );
    }

    /* ------------------------------------------------------------ home */

    public static function render_home() {
        $channels = Telemetry_Scheduler::load_channels();
        $now      = time();
        $cards    = [];
        foreach ( $channels as $key => $ch ) $cards[ $key ] = [ 'channel' => $ch, 'onair' => Telemetry_Scheduler::on_air( $ch, $now ), 'info' => self::publish_info( $key, $now ) ];
        $library  = array_filter( (array) get_option( 'xmltv_program_library', [] ), 'is_array' );
        $log      = Telemetry_Ops::get_log( 6 );
        $steps    = class_exists( 'Telemetry_Coach' ) ? Telemetry_Coach::steps( $channels ? (string) array_key_first( $channels ) : '', $now ) : [];
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-home.php';
    }
}
