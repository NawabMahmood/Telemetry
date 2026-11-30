<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Promo campaigns: "run these promos, on these channels, between these dates".
 *
 * A campaign doesn't add breaks. It takes a share of the automatic promo slots the
 * channel already has (Gaps and breaks > promo interval) while it is running; the
 * other slots keep rotating through the Breaks list. The scheduler does the placing
 * (Telemetry_Scheduler::campaign_pick); this class stores campaigns and reports on them.
 */
class Telemetry_Campaigns {

    const OPTION = 'telemetry_campaigns';
    const NONCE  = 'telemetry_campaigns';
    const SHARES = [ 100 => 'Every promo slot', 75 => '3 of every 4', 50 => 'Every second slot', 25 => '1 of every 4', 10 => '1 of every 10' ];

    private static $cache = null;

    public static function all() {
        if ( self::$cache === null ) {
            $c = get_option( self::OPTION, [] );
            self::$cache = is_array( $c ) ? $c : [];
        }
        return self::$cache;
    }

    private static function save( array $all ) {
        self::$cache = $all;
        update_option( self::OPTION, $all, false );
    }

    /** For tests and for code that changes the option directly. */
    public static function forget() { self::$cache = null; }

    private static function local_ts( $text, DateTimeZone $tz ) {
        try { return ( new DateTime( (string) $text, $tz ) )->getTimestamp(); } catch ( Exception $e ) { return 0; }
    }

    /**
     * Campaigns in the form the scheduler reads, for one channel: only those that are
     * switched on, apply to the channel and have at least one usable promo.
     * Promos are read from the library each time, so editing a promo there carries through.
     */
    public static function for_channel( $key, ?DateTimeZone $tz = null ) {
        $all = self::all();
        if ( ! $all ) return [];
        $tz      = $tz ?: Telemetry_Scheduler::site_timezone();
        $library = (array) get_option( 'xmltv_program_library', [] );
        $out     = [];
        foreach ( $all as $id => $c ) {
            if ( empty( $c['enabled'] ) ) continue;
            if ( ! empty( $c['channels'] ) && ! in_array( $key, (array) $c['channels'], true ) ) continue;
            $promos = [];
            foreach ( (array) ( $c['promos'] ?? [] ) as $pid ) {
                $a = $library[ $pid ] ?? null;
                if ( ! is_array( $a ) || intval( $a['duration'] ?? 0 ) <= 0 ) continue;
                $promos[] = [ 'title' => (string) $a['title'], 'desc' => (string) ( $a['desc'] ?? '' ), 'duration' => intval( $a['duration'] ), 'url' => (string) ( $a['url'] ?? '' ),
                    'vod_source' => (string) ( $a['vod_source'] ?? '' ), 'category' => 'promo', 'icon_url' => (string) ( $a['icon_url'] ?? '' ) ];
            }
            $start = self::local_ts( $c['start'] ?? '', $tz ); $end = self::local_ts( $c['end'] ?? '', $tz );
            if ( ! $promos || ! $start || $end <= $start ) continue;
            $out[] = [ 'id' => (string) $id, 'start_ts' => $start, 'end_ts' => $end, 'hour_from' => intval( $c['hour_from'] ?? 0 ), 'hour_to' => intval( $c['hour_to'] ?? 0 ),
                'share' => intval( $c['share'] ?? 100 ), 'promos' => $promos ];
        }
        return $out;
    }

    /** scheduled | running | ended | paused | broken (no usable promo). */
    public static function state( array $c, $now = null, ?array $library = null ) {
        $now = $now ?? time();
        $tz  = Telemetry_Scheduler::site_timezone();
        $library = $library ?? (array) get_option( 'xmltv_program_library', [] );
        $usable = 0;
        foreach ( (array) ( $c['promos'] ?? [] ) as $pid ) if ( isset( $library[ $pid ] ) && intval( $library[ $pid ]['duration'] ?? 0 ) > 0 ) $usable++;
        if ( ! $usable ) return 'broken';
        if ( empty( $c['enabled'] ) ) return 'paused';
        $s = self::local_ts( $c['start'] ?? '', $tz ); $e = self::local_ts( $c['end'] ?? '', $tz );
        if ( $now >= $e ) return 'ended';
        return $now < $s ? 'scheduled' : 'running';
    }

    public static function clean( array $in, array $library, array $channels ) {
        $dt = function ( $v ) {
            $v = str_replace( 'T', ' ', trim( (string) $v ) );
            $d = DateTime::createFromFormat( '!Y-m-d H:i', substr( $v, 0, 16 ) );
            return $d ? $d->format( 'Y-m-d H:i' ) : '';
        };
        $promos = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $in['promos'] ?? [] ) ), function ( $id ) use ( $library ) { return isset( $library[ $id ] ); } ) ) );
        $chs    = array_values( array_filter( array_map( 'sanitize_title', (array) ( $in['channels'] ?? [] ) ), function ( $k ) use ( $channels ) { return isset( $channels[ $k ] ); } ) );
        $share  = intval( $in['share'] ?? 100 );
        return [
            'name'      => mb_substr( sanitize_text_field( $in['name'] ?? '' ), 0, 120 ),
            'promotes'  => mb_substr( sanitize_text_field( $in['promotes'] ?? '' ), 0, 200 ),
            'promos'    => $promos,
            'channels'  => count( $chs ) === count( $channels ) ? [] : $chs,   // empty = every channel
            'start'     => $dt( $in['start'] ?? '' ),
            'end'       => $dt( $in['end'] ?? '' ),
            'hour_from' => max( 0, min( 23, intval( $in['hour_from'] ?? 0 ) ) ),
            'hour_to'   => max( 0, min( 23, intval( $in['hour_to'] ?? 0 ) ) ),
            'share'     => isset( self::SHARES[ $share ] ) ? $share : 100,
            'enabled'   => ! empty( $in['enabled'] ),
        ];
    }

    public static function url( array $args = [] ) {
        return add_query_arg( array_merge( [ 'page' => 'xmltv-generator', 'view' => 'campaigns' ], $args ), admin_url( 'admin.php' ) );
    }

    public static function process_posts() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_campaigns_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_campaigns_nonce'] ) ), self::NONCE ) ) {
            Telemetry_Admin::notice( 'error', 'Nothing was saved because this page had been open too long. Reload it and try again.' );
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) return;
        $all = self::all();

        if ( isset( $_POST['telemetry_campaign_save'] ) ) {
            $id = sanitize_key( wp_unslash( $_POST['campaign_id'] ?? '' ) );
            $c  = self::clean( wp_unslash( $_POST['c'] ?? [] ), (array) get_option( 'xmltv_program_library', [] ), Telemetry_Scheduler::load_channels() );
            $problems = [];
            if ( $c['name'] === '' ) $problems[] = 'give it a name';
            if ( ! $c['promos'] ) $problems[] = 'choose at least one promo';
            if ( $c['start'] === '' || $c['end'] === '' ) $problems[] = 'set when it starts and ends';
            elseif ( $c['end'] <= $c['start'] ) $problems[] = 'make the end later than the start';
            if ( $problems ) { Telemetry_Admin::notice( 'error', 'The campaign wasn\'t saved: ' . esc_html( implode( ', ', $problems ) ) . '.' ); return; }
            $is_new = $id === '' || ! isset( $all[ $id ] );
            if ( $is_new ) $id = 'c' . substr( md5( uniqid( '', true ) ), 0, 10 );
            $all[ $id ] = $c;
            self::save( $all );
            Telemetry_Ops::log( $is_new ? 'Created a promo campaign' : 'Changed a promo campaign', '', $c['name'] );
            Telemetry_Admin::notice( 'success', ( $is_new ? 'Created' : 'Saved' ) . ' the campaign "' . esc_html( $c['name'] ) . '". The guide, the feeds and the next MediaTailor run use it from now on.' );
        } elseif ( isset( $_POST['telemetry_campaign_toggle'] ) ) {
            $id = sanitize_key( wp_unslash( $_POST['telemetry_campaign_toggle'] ) );
            if ( isset( $all[ $id ] ) ) {
                $all[ $id ]['enabled'] = empty( $all[ $id ]['enabled'] );
                self::save( $all );
                Telemetry_Ops::log( $all[ $id ]['enabled'] ? 'Resumed a promo campaign' : 'Paused a promo campaign', '', $all[ $id ]['name'] );
                Telemetry_Admin::notice( 'success', ( $all[ $id ]['enabled'] ? 'Resumed "' : 'Paused "' ) . esc_html( $all[ $id ]['name'] ) . '".' );
            }
        } elseif ( isset( $_POST['telemetry_campaign_delete'] ) ) {
            $id = sanitize_key( wp_unslash( $_POST['telemetry_campaign_delete'] ) );
            if ( isset( $all[ $id ] ) ) {
                $name = $all[ $id ]['name'];
                unset( $all[ $id ] );
                self::save( $all );
                Telemetry_Ops::log( 'Deleted a promo campaign', '', $name );
                Telemetry_Admin::notice( 'success', 'Deleted the campaign "' . esc_html( $name ) . '". Its promo slots go back to the Breaks list.' );
            }
        }
    }

    /**
     * What each campaign will do in the next $days days: plays per campaign, and
     * the next airing of the title or series it promotes.
     * Returns [id => {plays, by_channel: [key => n], next_airing: {ts, channel} | null}].
     */
    public static function outlook( array $channels, $now = null, $days = 7 ) {
        $now = $now ?? time();
        $all = self::all();
        $out = [];
        foreach ( $all as $id => $c ) $out[ $id ] = [ 'plays' => 0, 'by_channel' => [], 'next_airing' => null, 'slots' => 0 ];
        if ( ! $all ) return $out;
        $want = [];
        foreach ( $all as $id => $c ) if ( ( $c['promotes'] ?? '' ) !== '' ) $want[ $id ] = Telemetry_Rights::fold( $c['promotes'] );
        foreach ( $channels as $key => $channel ) {
            $events = Telemetry_Scheduler::build_window( $channel, $now, $now + $days * 86400 )['events'];
            foreach ( $events as $e ) {
                $cid = (string) ( $e['campaign'] ?? '' );
                if ( $cid !== '' && isset( $out[ $cid ] ) && $e['start_ts'] >= $now ) {
                    $out[ $cid ]['plays']++;
                    $out[ $cid ]['by_channel'][ $key ] = ( $out[ $cid ]['by_channel'][ $key ] ?? 0 ) + 1;
                }
                if ( $want && $e['start_ts'] >= $now && ( $e['kind'] ?? '' ) !== Telemetry_Scheduler::KIND_GAP && ( $e['category'] ?? '' ) !== 'promo' ) {
                    $t = Telemetry_Rights::fold( $e['title'] ?? '' ); $s = Telemetry_Rights::fold( $e['series'] ?? '' );
                    foreach ( $want as $id => $w ) {
                        if ( ( $t === $w || ( $s !== '' && $s === $w ) ) && ( $out[ $id ]['next_airing'] === null || $e['start_ts'] < $out[ $id ]['next_airing']['ts'] ) ) {
                            $all_ch = empty( $all[ $id ]['channels'] ) || in_array( $key, $all[ $id ]['channels'], true );
                            if ( $all_ch ) $out[ $id ]['next_airing'] = [ 'ts' => $e['start_ts'], 'channel' => $key ];
                        }
                    }
                }
            }
        }
        return $out;
    }

    public static function render_view() {
        $channels  = Telemetry_Scheduler::load_channels();
        $library   = (array) get_option( 'xmltv_program_library', [] );
        $campaigns = self::all();
        $now       = time();
        $outlook   = self::outlook( $channels, $now );
        $aired     = class_exists( 'Telemetry_AsRun' ) ? Telemetry_AsRun::campaign_counts() : [];
        $edit_id   = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
        $editing   = $campaigns[ $edit_id ] ?? null;
        if ( ! $editing ) $edit_id = '';
        // Promos first in the picker, then everything else: any clip can be used as a promo.
        $promo_assets = []; $other_assets = [];
        foreach ( $library as $id => $a ) {
            if ( ! is_array( $a ) || intval( $a['duration'] ?? 0 ) <= 0 ) continue;
            if ( strtolower( (string) ( $a['category'] ?? '' ) ) === 'promo' ) $promo_assets[ $id ] = $a; else $other_assets[ $id ] = $a;
        }
        $titles = [];
        foreach ( $library as $a ) {
            if ( ! is_array( $a ) || in_array( strtolower( (string) ( $a['category'] ?? '' ) ), [ 'promo', 'commercial', 'broll' ], true ) ) continue;
            if ( ( $a['series'] ?? '' ) !== '' ) $titles[ $a['series'] ] = true;
            if ( ( $a['title'] ?? '' ) !== '' ) $titles[ $a['title'] ] = true;
        }
        $titles = array_keys( $titles );
        natcasesort( $titles );
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-campaigns.php';
    }
}
