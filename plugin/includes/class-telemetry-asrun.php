<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * As-run: a permanent record of what aired, day by day.
 *
 * Telemetry has no playout server of its own, so the record is built in two steps:
 *   1. Capture. Once a day has ended, its schedule is copied into the as-run table
 *      as "aired as scheduled". Later edits to the schedule don't change it.
 *   2. Reconcile (optional). A log from the playout system (a CSV of what really
 *      played) is matched against the captured day: each scheduled item becomes
 *      aired (with its real start and length) or missed, and anything in the log
 *      that wasn't scheduled is added as unscheduled. Items can also be marked by hand.
 * Run counts for rights and promo campaigns come from this record.
 */
class Telemetry_AsRun {

    const KEEP_DAYS   = 400;
    const CATCHUP     = 7;     // capture any uncaptured day this far back
    const TOLERANCE   = 300;   // seconds a logged start may be from its scheduled start and still match
    const NONCE       = 'telemetry_asrun';

    public static function keep_days() { return class_exists( 'Telemetry_Settings' ) ? intval( Telemetry_Settings::get( 'asrun_keep_days' ) ) : self::KEEP_DAYS; }
    public static function default_tolerance() { return class_exists( 'Telemetry_Settings' ) ? intval( Telemetry_Settings::get( 'asrun_tolerance' ) ) : self::TOLERANCE; }

    public static function table() { global $wpdb; return $wpdb->prefix . 'telemetry_asrun'; }

    public static function schema( $charset_collate ) {
        return "CREATE TABLE " . self::table() . " (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        channel_key varchar(100) NOT NULL,
        air_date date NOT NULL,
        start_ts bigint(20) NOT NULL DEFAULT 0,
        duration int(11) NOT NULL DEFAULT 0,
        title varchar(255) NOT NULL,
        url text,
        category varchar(50) DEFAULT '',
        kind varchar(30) DEFAULT '',
        campaign varchar(64) DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'aired',
        actual_ts bigint(20) NOT NULL DEFAULT 0,
        actual_duration int(11) NOT NULL DEFAULT 0,
        source varchar(20) NOT NULL DEFAULT 'schedule',
        note varchar(255) DEFAULT '',
        PRIMARY KEY  (id),
        KEY ch_day (channel_key,air_date),
        KEY ch_start (channel_key,start_ts)
    ) $charset_collate;";
    }

    /* ---------------------------------------------------------------- capture */

    public static function captured( $key, $date ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . self::table() . " WHERE channel_key = %s AND air_date = %s", $key, $date ) ) > 0;
    }

    /**
     * Copies one day's schedule into the record. A day that already has a record is
     * left alone unless $force, which replaces it (losing any reconciliation).
     * Returns the number of items recorded, or -1 when the day was left alone.
     */
    public static function capture( $key, array $channel, $date, $force = false ) {
        global $wpdb;
        if ( self::captured( $key, $date ) ) {
            if ( ! $force ) return -1;
            $wpdb->delete( self::table(), [ 'channel_key' => $key, 'air_date' => $date ] );
        }
        $tz = Telemetry_Scheduler::site_timezone();
        list( $from, $to ) = Telemetry_Scheduler::day_bounds( $date, $tz );
        $n = 0;
        foreach ( Telemetry_Scheduler::build_window( $channel, $from, $to )['events'] as $e ) {
            if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) continue;
            if ( $e['start_ts'] < $from || $e['start_ts'] >= $to ) continue;   // an item belongs to the day it starts on
            $ok = $wpdb->insert( self::table(), [
                'channel_key' => $key, 'air_date' => $date, 'start_ts' => intval( $e['start_ts'] ), 'duration' => intval( $e['duration'] ),
                'title' => mb_substr( (string) ( $e['title'] ?? '' ), 0, 255 ), 'url' => (string) ( ( $e['url'] ?? '' ) !== '' ? $e['url'] : ( $e['vod_source'] ?? '' ) ),
                'category' => (string) ( $e['category'] ?? '' ), 'kind' => (string) ( $e['kind'] ?? '' ), 'campaign' => (string) ( $e['campaign'] ?? '' ),
                'status' => 'aired', 'actual_ts' => 0, 'actual_duration' => 0, 'source' => 'schedule', 'note' => '',
            ] );
            if ( $ok !== false ) $n++;
        }
        return $n;
    }

    /** Captures every finished day in the last CATCHUP days that has no record yet. Returns days captured. */
    public static function capture_due( $now = null, $deadline = null ) {
        $now   = $now ?? time();
        $tz    = Telemetry_Scheduler::site_timezone();
        $today = Telemetry_Scheduler::local_date( $now, $tz );
        $done  = 0;
        foreach ( Telemetry_Scheduler::load_channels() as $key => $channel ) {
            for ( $i = 1; $i <= self::CATCHUP; $i++ ) {
                if ( $deadline && time() >= $deadline ) return $done;
                $date = Telemetry_Scheduler::shift_date( $today, -$i );
                if ( ( $channel['start_date'] ?? '' ) !== '' && $date < $channel['start_date'] ) break;   // before the channel existed
                if ( self::captured( $key, $date ) ) continue;
                if ( self::capture( $key, $channel, $date ) > 0 ) $done++;
            }
        }
        return $done;
    }

    public static function prune( $now = null ) {
        global $wpdb;
        $cut = Telemetry_Scheduler::shift_date( Telemetry_Scheduler::local_date( $now ?? time() ), -self::keep_days() );
        $wpdb->query( $wpdb->prepare( "DELETE FROM " . self::table() . " WHERE air_date < %s", $cut ) );
    }

    /* ---------------------------------------------------------------- reading */

    public static function rows( $key, $date ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE channel_key = %s AND air_date = %s ORDER BY start_ts ASC, id ASC", $key, $date ), ARRAY_A ) ?: [];
    }

    public static function summary( array $rows ) {
        $s = [ 'items' => 0, 'aired' => 0, 'missed' => 0, 'unscheduled' => 0, 'off' => 0, 'aired_secs' => 0, 'reconciled' => false ];
        foreach ( $rows as $r ) {
            $s['items']++;
            $st = $r['status'];
            if ( isset( $s[ $st ] ) ) $s[ $st ]++;
            if ( $st !== 'missed' ) $s['aired_secs'] += intval( $r['actual_duration'] ) ?: intval( $r['duration'] );
            if ( $r['note'] !== '' && $st === 'aired' ) $s['off']++;
            if ( $r['source'] !== 'schedule' ) $s['reconciled'] = true;
        }
        return $s;
    }

    /**
     * Runs aired per asset (Telemetry_Rights::key_of), between two timestamps.
     * Missed items don't count.
     */
    public static function counts( $from_ts = 0, $until_ts = 0 ) {
        global $wpdb;
        $sql = "SELECT title, url, COUNT(*) AS n FROM " . self::table() . " WHERE status <> 'missed' AND start_ts >= %d";
        $args = [ intval( $from_ts ) ];
        if ( $until_ts ) { $sql .= " AND start_ts < %d"; $args[] = intval( $until_ts ); }
        $out = [];
        foreach ( $wpdb->get_results( $wpdb->prepare( $sql . " GROUP BY title, url", $args ), ARRAY_A ) ?: [] as $r ) {
            $k = Telemetry_Rights::key_of( $r );
            $out[ $k ] = ( $out[ $k ] ?? 0 ) + intval( $r['n'] );
            $t = 't:' . Telemetry_Rights::fold( $r['title'] );
            if ( $t !== $k ) $out[ $t ] = ( $out[ $t ] ?? 0 ) + intval( $r['n'] );
        }
        return $out;
    }

    /** Plays aired per promo campaign id. */
    public static function campaign_counts() {
        global $wpdb;
        $out = [];
        foreach ( $wpdb->get_results( "SELECT campaign, COUNT(*) AS n FROM " . self::table() . " WHERE campaign <> '' AND status <> 'missed' GROUP BY campaign", ARRAY_A ) ?: [] as $r ) $out[ $r['campaign'] ] = intval( $r['n'] );
        return $out;
    }

    /** Dates with a record for a channel, newest first. */
    public static function dates( $key, $limit = 60 ) {
        global $wpdb;
        return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT air_date FROM " . self::table() . " WHERE channel_key = %s ORDER BY air_date DESC LIMIT %d", $key, intval( $limit ) ) ) ?: [];
    }

    /* ---------------------------------------------------------------- reconcile */

    /**
     * Reads a playout log. Columns are found by their headings: a title, and a start
     * given as one date-and-time column or as separate date and time columns; a
     * duration or an end time is optional. Times are in the site's time zone unless
     * the heading says UTC. Returns {rows: [{start_ts, duration, title}], skipped, error}.
     */
    public static function parse_log( $path, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: Telemetry_Scheduler::site_timezone();
        $fh = @fopen( $path, 'r' );
        if ( ! $fh ) return [ 'rows' => [], 'skipped' => 0, 'error' => 'The file could not be read.' ];
        $esc  = class_exists( 'Telemetry_Export' ) ? Telemetry_Export::csv_escape() : '\\';
        $head = fgetcsv( $fh, 0, ',', '"', $esc );
        if ( ! is_array( $head ) ) { fclose( $fh ); return [ 'rows' => [], 'skipped' => 0, 'error' => 'The file is empty.' ]; }
        $col = []; $utc = [];
        foreach ( $head as $i => $h ) {
            $h = Telemetry_Rights::fold( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) );
            $is_utc = strpos( $h, 'utc' ) !== false || strpos( $h, 'gmt' ) !== false;
            $h = trim( preg_replace( '/\s*\((utc|gmt|sec|secs|seconds|site time|local)\)\s*/', ' ', $h ) );
            $h = trim( str_replace( [ ' utc', ' gmt', '_' ], [ '', '', ' ' ], $h ) );
            $name = null;
            if ( in_array( $h, [ 'title', 'name', 'program', 'programme', 'event', 'clip', 'asset' ], true ) ) $name = 'title';
            elseif ( in_array( $h, [ 'start', 'start datetime', 'start date time', 'datetime', 'date time', 'timestamp', 'aired at', 'actual start', 'air time' ], true ) ) $name = 'start';
            elseif ( in_array( $h, [ 'date', 'start date', 'air date' ], true ) ) $name = 'date';
            elseif ( in_array( $h, [ 'time', 'start time' ], true ) ) $name = 'time';
            elseif ( in_array( $h, [ 'duration', 'length', 'actual duration', 'runtime' ], true ) ) $name = 'duration';
            elseif ( in_array( $h, [ 'end', 'end time', 'end datetime' ], true ) ) $name = 'end';
            if ( $name !== null && ! isset( $col[ $name ] ) ) { $col[ $name ] = $i; $utc[ $name ] = $is_utc; }
        }
        if ( ! isset( $col['title'] ) || ( ! isset( $col['start'] ) && ! ( isset( $col['date'] ) && isset( $col['time'] ) ) ) ) {
            fclose( $fh );
            return [ 'rows' => [], 'skipped' => 0, 'error' => 'The log needs a Title column and a start: either one date-and-time column (Start) or a Date column and a Time column.' ];
        }
        // One log keeps one clock: if any time column says UTC, the start and end are all UTC.
        $any_utc = ! empty( $utc['start'] ) || ! empty( $utc['time'] ) || ! empty( $utc['date'] ) || ! empty( $utc['end'] );
        $zone    = function ( $name ) use ( $any_utc, $tz ) { return $any_utc ? new DateTimeZone( 'UTC' ) : $tz; };
        $parse = function ( $text, DateTimeZone $z ) {
            $text = trim( (string) $text );
            if ( $text === '' ) return null;
            if ( preg_match( '/^\d{10}$/', $text ) ) return intval( $text );   // Unix time
            try { return ( new DateTime( $text, $z ) )->getTimestamp(); } catch ( Exception $e ) { return null; }
        };
        $rows = []; $skipped = 0;
        while ( ( $r = fgetcsv( $fh, 0, ',', '"', $esc ) ) !== false ) {
            if ( count( $r ) === 1 && trim( (string) $r[0] ) === '' ) continue;
            $title = trim( (string) ( $r[ $col['title'] ] ?? '' ) );
            if ( isset( $col['start'] ) ) {
                $start = $parse( $r[ $col['start'] ] ?? '', $zone( 'start' ) );
            } else {
                $d = trim( (string) ( $r[ $col['date'] ] ?? '' ) ); $t = trim( (string) ( $r[ $col['time'] ] ?? '' ) );
                $start = $d !== '' && $t !== '' ? $parse( $d . ' ' . $t, $zone( ! empty( $utc['time'] ) ? 'time' : 'date' ) ) : null;   // a date with no time isn't a start
            }
            if ( $title === '' || $start === null ) { $skipped++; continue; }
            $dur = isset( $col['duration'] ) ? Telemetry_Scheduler::parse_duration( $r[ $col['duration'] ] ?? '' ) : 0;
            if ( $dur <= 0 && isset( $col['end'] ) ) {
                $end_text = trim( (string) ( $r[ $col['end'] ] ?? '' ) );
                $end = $parse( preg_match( '/^\d{1,2}:\d{2}/', $end_text ) ? gmdate( 'Y-m-d', $start + ( new DateTime( '@' . $start ) )->setTimezone( $zone( 'end' ) )->getOffset() ) . ' ' . $end_text : $end_text, $zone( 'end' ) );
                if ( $end !== null && $end <= $start ) $end += 86400;   // ran past midnight
                if ( $end !== null ) $dur = $end - $start;
            }
            $rows[] = [ 'start_ts' => $start, 'duration' => max( 0, intval( $dur ) ), 'title' => $title ];
        }
        fclose( $fh );
        usort( $rows, function ( $a, $b ) { return $a['start_ts'] <=> $b['start_ts']; } );
        return [ 'rows' => $rows, 'skipped' => $skipped, 'error' => $rows ? '' : 'No usable rows were found in the log.' ];
    }

    /**
     * Matches a playout log against the record. Only the part of each day the log
     * covers is judged, so a log for one afternoon doesn't mark the morning missed.
     * Returns {days, aired, missed, unscheduled, off}.
     */
    public static function reconcile( $key, array $channel, array $log, $tolerance = self::TOLERANCE ) {
        global $wpdb;
        $tz  = Telemetry_Scheduler::site_timezone();
        $res = [ 'days' => [], 'aired' => 0, 'missed' => 0, 'unscheduled' => 0, 'off' => 0 ];
        if ( ! $log ) return $res;
        $tolerance = max( 5, min( 3600, intval( $tolerance ) ) );
        $by_day = [];
        foreach ( $log as $l ) $by_day[ Telemetry_Scheduler::local_date( $l['start_ts'], $tz ) ][] = $l;
        foreach ( $by_day as $date => $entries ) {
            if ( ! self::captured( $key, $date ) ) self::capture( $key, $channel, $date );
            $wpdb->delete( self::table(), [ 'channel_key' => $key, 'air_date' => $date, 'status' => 'unscheduled' ] );   // from an earlier import
            $rows  = self::rows( $key, $date );
            $lo    = $entries[0]['start_ts'] - $tolerance;
            $last  = end( $entries );
            $hi    = $last['start_ts'] + max( 1, $last['duration'] ) + $tolerance;
            $taken = [];
            $res['days'][] = $date;
            foreach ( $entries as $l ) {
                $best = null; $best_d = null;
                $want = Telemetry_Rights::fold( $l['title'] );
                foreach ( $rows as $i => $r ) {
                    if ( isset( $taken[ $i ] ) || Telemetry_Rights::fold( $r['title'] ) !== $want ) continue;
                    $d = abs( intval( $r['start_ts'] ) - $l['start_ts'] );
                    if ( $d <= $tolerance && ( $best_d === null || $d < $best_d ) ) { $best = $i; $best_d = $d; }
                }
                if ( $best === null ) {
                    $wpdb->insert( self::table(), [
                        'channel_key' => $key, 'air_date' => $date, 'start_ts' => $l['start_ts'], 'duration' => $l['duration'], 'title' => mb_substr( $l['title'], 0, 255 ), 'url' => '',
                        'category' => '', 'kind' => '', 'campaign' => '', 'status' => 'unscheduled', 'actual_ts' => $l['start_ts'], 'actual_duration' => $l['duration'], 'source' => 'log', 'note' => 'Not in the schedule',
                    ] );
                    $res['unscheduled']++;
                    continue;
                }
                $taken[ $best ] = true;
                $r     = $rows[ $best ];
                $notes = [];
                $late  = $l['start_ts'] - intval( $r['start_ts'] );
                if ( abs( $late ) >= 30 ) $notes[] = 'started ' . self::span( abs( $late ) ) . ( $late > 0 ? ' late' : ' early' );
                $short = $l['duration'] > 0 ? intval( $r['duration'] ) - $l['duration'] : 0;
                if ( abs( $short ) >= 10 ) $notes[] = 'ran ' . self::span( abs( $short ) ) . ( $short > 0 ? ' short' : ' long' );
                $wpdb->update( self::table(), [ 'status' => 'aired', 'actual_ts' => $l['start_ts'], 'actual_duration' => $l['duration'], 'source' => 'log', 'note' => ucfirst( implode( ', ', $notes ) ) ], [ 'id' => $r['id'] ] );
                $res['aired']++;
                if ( $notes ) $res['off']++;
            }
            foreach ( $rows as $i => $r ) {
                if ( isset( $taken[ $i ] ) || $r['source'] === 'manual' ) continue;
                if ( intval( $r['start_ts'] ) < $lo || intval( $r['start_ts'] ) > $hi ) continue;   // outside what the log covers
                $wpdb->update( self::table(), [ 'status' => 'missed', 'actual_ts' => 0, 'actual_duration' => 0, 'source' => 'log', 'note' => 'Not in the playout log' ], [ 'id' => $r['id'] ] );
                $res['missed']++;
            }
        }
        return $res;
    }

    public static function span( $secs ) {
        $secs = intval( $secs );
        if ( $secs < 60 ) return $secs . 's';
        $m = intdiv( $secs, 60 ); $s = $secs % 60;
        return $m < 60 ? $m . 'm' . ( $s ? ' ' . $s . 's' : '' ) : intdiv( $m, 60 ) . 'h ' . ( $m % 60 ) . 'm';
    }

    /** Marks one item aired or missed by hand. */
    public static function set_status( $id, $status ) {
        global $wpdb;
        if ( ! in_array( $status, [ 'aired', 'missed' ], true ) ) return false;
        return $wpdb->update( self::table(), [ 'status' => $status, 'source' => 'manual', 'note' => $status === 'missed' ? 'Marked missed by hand' : 'Marked aired by hand' ], [ 'id' => intval( $id ) ] ) !== false;
    }

    /* ---------------------------------------------------------------- screen */

    public static function url( array $args = [] ) {
        return add_query_arg( array_merge( [ 'page' => 'xmltv-generator', 'view' => 'asrun' ], $args ), admin_url( 'admin.php' ) );
    }

    private static function valid_date( $d ) {
        $t = DateTime::createFromFormat( '!Y-m-d', (string) $d );
        return $t && $t->format( 'Y-m-d' ) === $d ? $d : null;
    }

    public static function process_posts() {
        if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' || ! isset( $_POST['telemetry_asrun_nonce'] ) ) return;
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['telemetry_asrun_nonce'] ) ), self::NONCE ) ) {
            Telemetry_Admin::notice( 'error', 'Nothing was done because this page had been open too long. Reload it and try again.' );
            return;
        }
        if ( ! current_user_can( 'manage_options' ) ) return;
        $key     = sanitize_title( wp_unslash( $_POST['channel'] ?? '' ) );
        $channel = Telemetry_Scheduler::load_channel( $key );
        if ( ! $channel ) { Telemetry_Admin::notice( 'error', 'That channel no longer exists.' ); return; }
        $date  = self::valid_date( sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ) );
        $today = Telemetry_Scheduler::local_date( time() );

        if ( isset( $_POST['telemetry_asrun_capture'] ) && $date ) {
            if ( $date > $today ) { Telemetry_Admin::notice( 'warning', 'That day hasn\'t happened yet, so there is nothing to record.' ); return; }
            $n = self::capture( $key, $channel, $date, true );
            Telemetry_Ops::log( 'Recorded the as-run day from the schedule', $key, $date . ', ' . $n . ' items' );
            Telemetry_Admin::notice( 'success', 'Recorded ' . intval( $n ) . ' items for ' . esc_html( $date ) . ' from the schedule as it stands now.' . ( $date === $today ? ' Today isn\'t over, so record it again tomorrow if the schedule changes.' : '' ) );
        } elseif ( isset( $_POST['telemetry_asrun_mark'] ) ) {
            $status = sanitize_key( wp_unslash( $_POST['telemetry_asrun_mark'] ) );
            $ids    = array_filter( array_map( 'intval', (array) ( $_POST['ids'] ?? [] ) ) );
            if ( isset( $_POST['one'] ) ) $ids = [ intval( $_POST['one'] ) ];
            $n = 0;
            foreach ( $ids as $id ) if ( self::set_status( $id, $status ) ) $n++;
            if ( $n ) { Telemetry_Ops::log( 'Marked as-run items ' . $status, $key, $n . ' items' ); Telemetry_Admin::notice( 'success', 'Marked ' . $n . ( $n === 1 ? ' item ' : ' items ' ) . esc_html( $status ) . '.' ); }
            else Telemetry_Admin::notice( 'warning', 'Tick at least one item first.' );
        } elseif ( isset( $_POST['telemetry_asrun_import'] ) ) {
            $tmp = $_FILES['telemetry_asrun_file']['tmp_name'] ?? '';
            if ( $tmp === '' || ! is_uploaded_file( $tmp ) ) { Telemetry_Admin::notice( 'error', 'Choose a playout log (CSV) to import.' ); return; }
            $log = self::parse_log( $tmp );
            if ( $log['error'] !== '' ) { Telemetry_Admin::notice( 'error', esc_html( $log['error'] ) ); return; }
            $tol = intval( $_POST['tolerance'] ?? self::default_tolerance() );
            $r   = self::reconcile( $key, $channel, $log['rows'], $tol );
            Telemetry_Ops::log( 'Reconciled a playout log', $key, count( $r['days'] ) . ' days, ' . $r['aired'] . ' aired, ' . $r['missed'] . ' missed, ' . $r['unscheduled'] . ' unscheduled' );
            Telemetry_Admin::notice( $r['missed'] || $r['unscheduled'] ? 'warning' : 'success',
                sprintf( 'Reconciled %d log %s across %s: %d aired%s, %d missed, %d not in the schedule.%s',
                    count( $log['rows'] ), count( $log['rows'] ) === 1 ? 'entry' : 'entries', esc_html( count( $r['days'] ) === 1 ? $r['days'][0] : count( $r['days'] ) . ' days (' . min( $r['days'] ) . ' to ' . max( $r['days'] ) . ')' ),
                    $r['aired'], $r['off'] ? ' (' . $r['off'] . ' off their time or length)' : '', $r['missed'], $r['unscheduled'],
                    $log['skipped'] ? ' ' . $log['skipped'] . ' log rows had no title or no readable time and were skipped.' : '' ) );
        }
    }

    /** admin-post: the day's record as a CSV. */
    public static function handle_csv() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized', 403 );
        check_admin_referer( 'telemetry_asrun_csv' );
        $key  = sanitize_title( wp_unslash( $_GET['channel'] ?? '' ) );
        $from = self::valid_date( sanitize_text_field( wp_unslash( $_GET['date'] ?? '' ) ) );
        $to   = self::valid_date( sanitize_text_field( wp_unslash( $_GET['to'] ?? '' ) ) ) ?: $from;
        if ( ! $from || ! Telemetry_Scheduler::load_channel( $key ) ) wp_die( 'Not found.', '', [ 'response' => 404 ] );
        if ( $to < $from ) { $t = $from; $from = $to; $to = $t; }
        $tz  = Telemetry_Scheduler::site_timezone();
        $loc = function ( $ts, $f ) use ( $tz ) { return $ts ? ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( $f ) : ''; };
        if ( ob_get_level() ) @ob_clean();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="as-run-' . Telemetry_MediaTailor::name( $key ) . '-' . $from . ( $to !== $from ? '-to-' . $to : '' ) . '.csv"' );
        $out = fopen( 'php://output', 'w' );
        $esc = Telemetry_Export::csv_escape();
        fputcsv( $out, [ 'Date', 'Scheduled start', 'Scheduled duration (sec)', 'Title', 'Category', 'Status', 'Actual start', 'Actual duration (sec)', 'Note', 'Campaign', 'URL', 'Time zone' ], ',', '"', $esc );
        $names = class_exists( 'Telemetry_Campaigns' ) ? array_map( function ( $c ) { return $c['name']; }, Telemetry_Campaigns::all() ) : [];
        for ( $d = $from, $i = 0; $d <= $to && $i < 400; $d = Telemetry_Scheduler::shift_date( $d, 1 ), $i++ ) {
            foreach ( self::rows( $key, $d ) as $r ) {
                $cells = [ $r['air_date'], $r['status'] === 'unscheduled' ? '' : $loc( $r['start_ts'], 'H:i:s' ), $r['status'] === 'unscheduled' ? '' : $r['duration'], $r['title'], $r['category'], $r['status'],
                    $r['status'] === 'missed' ? '' : $loc( intval( $r['actual_ts'] ) ?: $r['start_ts'], 'H:i:s' ), $r['status'] === 'missed' ? '' : ( intval( $r['actual_duration'] ) ?: $r['duration'] ),
                    $r['note'], $names[ $r['campaign'] ] ?? '', $r['url'], $tz->getName() ];
                foreach ( $cells as $ci => $c ) { $c = (string) $c; if ( $c !== '' && strpos( "=+-@\t\r", $c[0] ) !== false && ! is_numeric( $c ) ) $cells[ $ci ] = "'" . $c; }
                fputcsv( $out, $cells, ',', '"', $esc );
            }
        }
        fclose( $out );
        exit;
    }

    public static function render_view() {
        $channels = Telemetry_Scheduler::load_channels();
        $now      = time();
        $today    = Telemetry_Scheduler::local_date( $now );
        if ( $channels ) self::capture_due( $now, $now + 20 );   // catch up on days that ended while nobody was looking
        $key = isset( $_REQUEST['channel'] ) ? sanitize_title( wp_unslash( $_REQUEST['channel'] ) ) : '';
        if ( ! isset( $channels[ $key ] ) ) $key = $channels ? array_key_first( $channels ) : '';
        $date = self::valid_date( isset( $_REQUEST['date'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['date'] ) ) : '' ) ?: Telemetry_Scheduler::shift_date( $today, -1 );
        $rows    = $key !== '' ? self::rows( $key, $date ) : [];
        $summary = self::summary( $rows );
        $dates   = $key !== '' ? self::dates( $key ) : [];
        $campaign_names = class_exists( 'Telemetry_Campaigns' ) ? array_map( function ( $c ) { return $c['name']; }, Telemetry_Campaigns::all() ) : [];
        require_once TELEMETRY_PLUGIN_DIR . 'views/admin-asrun.php';
    }
}
