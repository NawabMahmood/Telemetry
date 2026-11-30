<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Rights: when, and how many times, a library asset may air.
 *
 * Each library asset can carry a licence window (rights_start / rights_end, dates in
 * the site's time zone, the end date included) and a maximum number of runs
 * (rights_runs, 0 = no limit). Schedule rows are copies of library assets, so an
 * airing is matched back to its asset by stream URL, or by title when it has none.
 * Nothing here blocks a schedule: it reports what is outside the rights so a person
 * can decide.
 */
class Telemetry_Rights {

    const SOON_DAYS = 14;   // "expires soon" warning

    /** Days before the end of a window when "ends soon" starts showing (Settings screen). */
    public static function soon_days() {
        return class_exists( 'Telemetry_Settings' ) ? intval( Telemetry_Settings::get( 'rights_soon_days' ) ) : self::SOON_DAYS;
    }

    /** The three rights fields, cleaned. */
    public static function clean( array $in ) {
        $date = function ( $v ) {
            $v = trim( (string) $v );
            if ( $v === '' ) return '';
            $d = DateTime::createFromFormat( '!Y-m-d', substr( $v, 0, 10 ) );
            if ( $d && $d->format( 'Y-m-d' ) === substr( $v, 0, 10 ) ) return $d->format( 'Y-m-d' );
            $t = strtotime( $v );   // spreadsheets write dates many ways
            return $t ? gmdate( 'Y-m-d', $t ) : '';
        };
        $start = $date( $in['rights_start'] ?? '' );
        $end   = $date( $in['rights_end'] ?? '' );
        if ( $start !== '' && $end !== '' && $end < $start ) { $t = $start; $start = $end; $end = $t; }
        return [ 'rights_start' => $start, 'rights_end' => $end, 'rights_runs' => max( 0, min( 100000, intval( $in['rights_runs'] ?? 0 ) ) ) ];
    }

    public static function has( array $asset ) {
        return ( $asset['rights_start'] ?? '' ) !== '' || ( $asset['rights_end'] ?? '' ) !== '' || intval( $asset['rights_runs'] ?? 0 ) > 0;
    }

    public static function fold( $s ) {
        $s = trim( (string) $s );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
    }

    /** What identifies an airing's asset: its stream URL, or its title when it has none. */
    public static function key_of( array $item ) {
        $u = trim( (string) ( $item['url'] ?? '' ) );
        if ( $u === '' ) $u = trim( (string) ( $item['vod_source'] ?? '' ) );
        return $u !== '' ? 'u:' . $u : 't:' . self::fold( $item['title'] ?? '' );
    }

    /** Library assets that have rights, keyed by key_of(). */
    public static function index( ?array $library = null ) {
        $library = $library ?? (array) get_option( 'xmltv_program_library', [] );
        $out = [];
        foreach ( $library as $asset ) {
            if ( ! is_array( $asset ) || ! self::has( $asset ) ) continue;
            $out[ self::key_of( $asset ) ] = $asset;
            // A row whose URL was later changed still matches on its title.
            $t = 't:' . self::fold( $asset['title'] ?? '' );
            if ( ! isset( $out[ $t ] ) ) $out[ $t ] = $asset;
        }
        return $out;
    }

    public static function find( array $index, array $item ) {
        return $index[ self::key_of( $item ) ] ?? $index[ 't:' . self::fold( $item['title'] ?? '' ) ] ?? null;
    }

    /** The window as timestamps: [start or null, end (exclusive) or null]. */
    public static function window_ts( array $asset, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: Telemetry_Scheduler::site_timezone();
        $s = ( $asset['rights_start'] ?? '' ) !== '' ? ( new DateTime( $asset['rights_start'] . ' 00:00:00', $tz ) )->getTimestamp() : null;
        $e = ( $asset['rights_end'] ?? '' ) !== '' ? ( new DateTime( $asset['rights_end'] . ' 00:00:00', $tz ) )->modify( '+1 day' )->getTimestamp() : null;
        return [ $s, $e ];
    }

    /**
     * Where an asset stands today. $used = runs so far (aired plus still scheduled), or null if unknown.
     * Returns {state: none|ok|soon|expired|not_yet|runs, label}.
     */
    public static function status( array $asset, $now = null, $used = null, ?DateTimeZone $tz = null ) {
        if ( ! self::has( $asset ) ) return [ 'state' => 'none', 'label' => '' ];
        $now = $now ?? time();
        list( $s, $e ) = self::window_ts( $asset, $tz );
        $max  = intval( $asset['rights_runs'] ?? 0 );
        $runs = $max > 0 && $used !== null ? intval( $used ) . ' of ' . $max . ( $max === 1 ? ' run' : ' runs' ) . ' aired or scheduled' : ( $max > 0 ? 'up to ' . $max . ( $max === 1 ? ' run' : ' runs' ) : '' );
        $fmt  = function ( $d ) { $t = DateTime::createFromFormat( '!Y-m-d', $d ); return $t ? $t->format( 'M j, Y' ) : $d; };
        if ( $e !== null && $now >= $e ) return [ 'state' => 'expired', 'label' => 'Rights ended ' . $fmt( $asset['rights_end'] ) ];
        if ( $max > 0 && $used !== null && $used > $max ) return [ 'state' => 'runs', 'label' => $runs . ': over the limit' ];
        if ( $s !== null && $now < $s ) return [ 'state' => 'not_yet', 'label' => 'Rights start ' . $fmt( $asset['rights_start'] ) . ( $runs ? ' · ' . $runs : '' ) ];
        if ( $max > 0 && $used !== null && $used === $max ) return [ 'state' => 'soon', 'label' => $runs . ': none left' ];
        if ( $e !== null && $e - $now <= self::soon_days() * 86400 ) return [ 'state' => 'soon', 'label' => 'Rights end ' . $fmt( $asset['rights_end'] ) . ( $runs ? ' · ' . $runs : '' ) ];
        $bits = [];
        if ( $e !== null ) $bits[] = 'until ' . $fmt( $asset['rights_end'] );
        if ( $runs ) $bits[] = $runs;
        return [ 'state' => 'ok', 'label' => $bits ? 'Rights ' . implode( ' · ', $bits ) : 'Rights from ' . $fmt( $asset['rights_start'] ) ];
    }

    /**
     * Rights problems in a list of schedule events.
     * $aired = runs already aired per key_of() (from the as-run log), for the run limit.
     * Returns a list of {key, title, level: error|warn, message, at} with the worst first.
     */
    public static function violations( array $events, array $index, array $aired = [], ?DateTimeZone $tz = null ) {
        if ( ! $index ) return [];
        $tz   = $tz ?: Telemetry_Scheduler::site_timezone();
        $per  = [];
        foreach ( $events as $e ) {
            if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) continue;
            $asset = self::find( $index, $e );
            if ( ! $asset ) continue;
            $k = self::key_of( $asset );
            if ( ! isset( $per[ $k ] ) ) $per[ $k ] = [ 'asset' => $asset, 'n' => 0, 'out' => 0, 'first_out' => null, 'over_at' => null ];
            $per[ $k ]['n']++;
            list( $s, $en ) = self::window_ts( $asset, $tz );
            if ( ( $s !== null && $e['start_ts'] < $s ) || ( $en !== null && $e['start_ts'] >= $en ) ) {
                $per[ $k ]['out']++;
                if ( $per[ $k ]['first_out'] === null ) $per[ $k ]['first_out'] = $e['start_ts'];
            }
            $max = intval( $asset['rights_runs'] ?? 0 );
            if ( $max > 0 && $per[ $k ]['over_at'] === null && intval( $aired[ $k ] ?? 0 ) + $per[ $k ]['n'] > $max ) $per[ $k ]['over_at'] = $e['start_ts'];
        }
        $when = function ( $ts ) use ( $tz ) { return ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( 'D M j, g:i A' ); };
        $out = [];
        foreach ( $per as $k => $p ) {
            $title = (string) ( $p['asset']['title'] ?? '' );
            if ( $p['out'] > 0 ) {
                $out[] = [ 'key' => $k, 'title' => $title, 'level' => 'error', 'at' => $p['first_out'],
                    'message' => sprintf( '"%s" is scheduled %s outside its rights window (%s to %s), first on %s.', $title, $p['out'] === 1 ? 'once' : $p['out'] . ' times',
                        ( $p['asset']['rights_start'] ?? '' ) !== '' ? $p['asset']['rights_start'] : 'any date', ( $p['asset']['rights_end'] ?? '' ) !== '' ? $p['asset']['rights_end'] : 'any date', $when( $p['first_out'] ) ) ];
            }
            if ( $p['over_at'] !== null ) {
                $max = intval( $p['asset']['rights_runs'] );
                $out[] = [ 'key' => $k, 'title' => $title, 'level' => 'warn', 'at' => $p['over_at'],
                    'message' => sprintf( '"%s" is allowed %d %s; %d already aired and %d more scheduled. It goes over the limit on %s.', $title, $max, $max === 1 ? 'run' : 'runs', intval( $aired[ $k ] ?? 0 ), $p['n'], $when( $p['over_at'] ) ) ];
            }
        }
        usort( $out, function ( $a, $b ) { return ( $a['level'] === 'error' ? 0 : 1 ) <=> ( $b['level'] === 'error' ? 0 : 1 ) ?: $a['at'] <=> $b['at']; } );
        return $out;
    }

    /**
     * Rights problems for one channel from the start of today through its guide days.
     * Runs aired before today come from the as-run log.
     */
    public static function check_channel( array $channel, $now = null, $days = null ) {
        $index = self::index();
        if ( ! $index ) return [];
        $now  = $now ?? time();
        $tz   = Telemetry_Scheduler::site_timezone();
        list( $from ) = Telemetry_Scheduler::day_bounds( Telemetry_Scheduler::local_date( $now, $tz ), $tz );
        $until  = $from + max( 1, min( 60, intval( $days ?? ( $channel['days'] ?? 7 ) ) ) ) * 86400;
        $events = Telemetry_Scheduler::build_window( $channel, $from, $until )['events'];
        $aired  = class_exists( 'Telemetry_AsRun' ) ? Telemetry_AsRun::counts( 0, $from ) : [];
        return self::violations( $events, $index, $aired, $tz );
    }

    /**
     * Runs used per asset key: aired before today (as-run record) plus scheduled from
     * today through each channel's guide days. Only assets with rights are counted.
     */
    public static function runs_used( $now = null ) {
        $index = self::index();
        if ( ! $index ) return [];
        $now = $now ?? time();
        $tz  = Telemetry_Scheduler::site_timezone();
        list( $from ) = Telemetry_Scheduler::day_bounds( Telemetry_Scheduler::local_date( $now, $tz ), $tz );
        $used = class_exists( 'Telemetry_AsRun' ) ? Telemetry_AsRun::counts( 0, $from ) : [];
        $out  = [];
        foreach ( $index as $k => $asset ) $out[ self::key_of( $asset ) ] = intval( $used[ self::key_of( $asset ) ] ?? 0 );
        foreach ( Telemetry_Scheduler::load_channels() as $channel ) {
            $until = $from + max( 1, min( 60, intval( $channel['days'] ?? 7 ) ) ) * 86400;
            foreach ( Telemetry_Scheduler::build_window( $channel, $from, $until )['events'] as $e ) {
                if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) continue;
                $asset = self::find( $index, $e );
                if ( $asset ) $out[ self::key_of( $asset ) ]++;
            }
        }
        return $out;
    }
}
