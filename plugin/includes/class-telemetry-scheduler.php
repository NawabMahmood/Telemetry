<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Scheduler
 *
 * The single scheduling engine. Every consumer — the XMLTV / CSV / M3U8 / JSON
 * exports, the EPG grid, and the workspace live preview — calls build(), so
 * they can no longer disagree with each other.
 *
 * Scheduling rules
 * ----------------
 * 1. Time is cut into blocks of `block_duration_hours`, starting at
 *    start_date + start_time (site timezone). Each block plays the Primary
 *    Sequence from the top.
 * 2. Straight after each sequence program, a due commercial and then a due promo
 *    play. "Due" is measured in program time played since the last one. B-roll
 *    placed in the sequence (category "broll") is filler: it neither counts toward
 *    a break nor triggers one, so a slot runs program → ads → B-roll. An ad or promo
 *    placed in the sequence (category "commercial" / "promo") airs as a break, resets
 *    its counter, and replaces the automatic break that would have gone there.
 * 3. A locked item starts at a fixed offset from its block's start:
 *    (locked time − anchor time), wrapping past midnight. With a 24-hour block
 *    that is simply the same wall-clock time every day.
 *      - Content before it ends early → the gap is filled with B-roll (if
 *        enabled) or left as an explicit off-air gap.
 *      - Content before it runs long → that content is cut at the locked time,
 *        the same way MediaTailor handles absolute program start times.
 * 4. After the sequence, the rest of the block is filled with B-roll (if
 *    enabled) or an off-air gap. If the sequence overran the block, the next
 *    block starts when the content ends and a warning is recorded.
 * 5. The timeline has no holes: every second between the start and the end is
 *    covered by exactly one event. Off-air time is an event with kind "gap".
 * 6. The Fixed Daily Events list is a template list for the workspace and does
 *    not air by itself; "Add to Playout" places a locked copy in the sequence.
 * 7. A custom day (the Day editor) replaces one date with a hand-built layout.
 *    build_window() splices it into the timeline; see "Custom days" below.
 */
class Telemetry_Scheduler {

    const KIND_PROGRAM      = 'program';
    const KIND_INTERSTITIAL = 'interstitial';
    const KIND_BROLL        = 'broll';
    const KIND_GAP          = 'gap';

    const MIN_BLOCK_SECS = 1800;
    const MAX_EVENTS     = 200000;
    const MIN_YEAR       = 2000;   // start dates before this are treated as invalid
    const MAX_CHECKPOINTS = 8;

    /* ------------------------------------------------------------------ *
     * Loading
     * ------------------------------------------------------------------ */

    /** Converts a telemetry_programs DB row into the item shape used everywhere. */
    public static function row_to_item( array $pr ) {
        return [
            'duration'    => intval( $pr['duration'] ),
            'title'       => (string) $pr['title'],
            'desc'        => (string) ( $pr['description'] ?? '' ),
            'url'         => (string) ( $pr['url'] ?? '' ),
            'url_status'  => (string) ( $pr['url_status'] ?? '' ),
            'vod_source'  => (string) ( $pr['vod_source'] ?? '' ),
            'category'    => (string) ( $pr['category'] ?? 'feature' ),
            'sub_title'   => (string) ( $pr['sub_title'] ?? '' ),
            'episode_num' => (string) ( $pr['episode_num'] ?? '' ),
            'icon_url'    => (string) ( $pr['icon_url'] ?? '' ),
            'rating'      => (string) ( $pr['rating'] ?? '' ),
            'date'        => (string) ( $pr['release_year'] ?? '' ),
            'is_new'      => ! empty( $pr['is_new'] ) ? '1' : '',
            'is_live'     => ! empty( $pr['is_live'] ) ? '1' : '',
            'time'        => (string) ( $pr['target_time'] ?? '00:00:00' ),
            'locked'      => ! empty( $pr['is_locked'] ) ? 'true' : 'false',
            'series'      => (string) ( $pr['series'] ?? '' ),
        ];
    }

    /** Builds the channel array from a telemetry_channels row plus its program rows. */
    public static function channel_from_rows( array $row, array $program_rows ) {
        $channel = [
            'key'                  => (string) ( $row['channel_key'] ?? '' ),
            'id'                   => (string) ( $row['channel_id'] ?? '' ),
            'name'                 => (string) ( $row['channel_name'] ?? '' ),
            'start_date'           => (string) ( $row['start_date'] ?? '' ),
            'start_time'           => (string) ( $row['start_time'] ?? '00:00:00' ),
            'days'                 => intval( $row['days'] ?? 7 ),
            'block_duration_hours' => floatval( $row['block_duration_hours'] ?? 4 ),
            'broll_enable'         => (string) ( $row['broll_enable'] ?? 'no' ),
            'interstitials_enable' => (string) ( $row['interstitials_enable'] ?? 'no' ),
            'promo_interval'       => intval( $row['promo_interval'] ?? 30 ),
            'commercial_interval'  => intval( $row['commercial_interval'] ?? 15 ),
            'programs'             => [],
            'broll'                => [],
            'interstitials'        => [],
            'fixed'                => [],
        ];
        $map = [ 'main' => 'programs', 'broll' => 'broll', 'interstitial' => 'interstitials', 'fixed' => 'fixed' ];
        foreach ( $program_rows as $pr ) {
            $list = $map[ $pr['list_type'] ?? '' ] ?? null;
            if ( $list ) $channel[ $list ][] = self::row_to_item( $pr );
        }
        // Promo campaigns that apply to this channel (see Telemetry_Campaigns).
        $channel['campaigns'] = class_exists( 'Telemetry_Campaigns' ) && $channel['key'] !== '' ? Telemetry_Campaigns::for_channel( $channel['key'] ) : [];
        return $channel;
    }

    /** Loads one channel (settings + all lists) from the database. Null if missing. */
    public static function load_channel( $channel_key ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}telemetry_channels WHERE channel_key = %s", $channel_key ), ARRAY_A );
        if ( empty( $row ) ) return null;
        $programs = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}telemetry_programs WHERE channel_key = %s ORDER BY list_type ASC, sort_order ASC", $channel_key ), ARRAY_A );
        return self::attach_series( self::channel_from_rows( $row, $programs ?: [] ) );
    }

    /* ------------------------------------------------------------------ *
     * Series
     *
     * A sequence row with a `series` name is a slot, not a fixed video: each time the
     * sequence reaches it, it plays the next episode of that series and then wraps
     * round. The episodes are the library assets with the same series name, in
     * season/episode order. The count starts at the channel's anchor time, so, like
     * everything else, which episode airs at a given moment never depends on when
     * the schedule is built.
     * ------------------------------------------------------------------ */

    /** Series name → the key episodes are grouped under. */
    public static function series_key( $name ) {
        return strtolower( trim( preg_replace( '/\s+/', ' ', (string) $name ) ) );
    }

    /** [series key => episodes in airing order] from a list of library assets. */
    public static function series_from_library( $library ) {
        $out = [];
        foreach ( is_array( $library ) ? $library : [] as $id => $a ) {
            if ( ! is_array( $a ) ) continue;
            $key = self::series_key( $a['series'] ?? '' );
            if ( $key === '' || intval( $a['duration'] ?? 0 ) <= 0 ) continue;
            $out[ $key ][] = $a;
        }
        foreach ( $out as $key => $eps ) {
            usort( $eps, function ( $x, $y ) {
                return strnatcasecmp( (string) ( $x['episode_num'] ?? '' ), (string) ( $y['episode_num'] ?? '' ) ) ?: strnatcasecmp( (string) ( $x['title'] ?? '' ), (string) ( $y['title'] ?? '' ) );
            } );
            $out[ $key ] = $eps;
        }
        ksort( $out );
        return $out;
    }

    /**
     * Gives a channel the episodes its series slots need (`$channel['series']`), read
     * from the library unless $library is passed. A channel with no slots is unchanged.
     */
    public static function attach_series( array $channel, $library = null ) {
        $want = [];
        foreach ( ( $channel['programs'] ?? [] ) as $p ) {
            $k = self::series_key( $p['series'] ?? '' );
            if ( $k !== '' ) $want[ $k ] = true;
        }
        if ( ! $want ) return $channel;
        if ( $library === null ) $library = function_exists( 'get_option' ) ? get_option( 'xmltv_program_library', [] ) : [];
        $channel['series'] = array_intersect_key( self::series_from_library( $library ), $want );
        return $channel;
    }

    /**
     * Loads every channel (settings + all lists), keyed by channel_key, in two queries.
     * This and load_channel() are the only places channel data is read from the database.
     */
    public static function load_channels() {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}telemetry_channels ORDER BY id ASC", ARRAY_A );
        if ( empty( $rows ) ) return [];
        $by_key = [];
        $programs = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}telemetry_programs ORDER BY channel_key ASC, list_type ASC, sort_order ASC", ARRAY_A ) ?: [];
        foreach ( $programs as $pr ) $by_key[ $pr['channel_key'] ][] = $pr;
        $channels = [];
        $library = null;   // read once, and only if a channel has a series slot
        foreach ( $rows as $row ) {
            $ch = self::channel_from_rows( $row, $by_key[ $row['channel_key'] ] ?? [] );
            foreach ( $ch['programs'] as $p ) {
                if ( ( $p['series'] ?? '' ) === '' ) continue;
                if ( $library === null ) $library = function_exists( 'get_option' ) ? get_option( 'xmltv_program_library', [] ) : [];
                $ch = self::attach_series( $ch, $library );
                break;
            }
            $channels[ $row['channel_key'] ] = $ch;
        }
        return $channels;
    }

    /* ------------------------------------------------------------------ *
     * Input parsing (workspace form → items)
     * ------------------------------------------------------------------ */

    /** "HH:MM:SS", "MM:SS" or a bare number of seconds → seconds. */
    public static function parse_duration( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' ) return 0;
        if ( strpos( $value, ':' ) !== false ) {
            $p = array_map( 'intval', explode( ':', $value ) );
            if ( count( $p ) >= 3 ) return max( 0, $p[0] * 3600 + $p[1] * 60 + $p[2] );
            return max( 0, $p[0] * 60 + $p[1] );
        }
        return max( 0, intval( $value ) );
    }

    /** "HH:MM[:SS]" → seconds after midnight (0–86399). */
    public static function parse_clock( $value ) {
        $p = array_map( 'intval', explode( ':', trim( (string) $value ) ) );
        $secs = ( $p[0] ?? 0 ) * 3600 + ( $p[1] ?? 0 ) * 60 + ( $p[2] ?? 0 );
        return ( ( $secs % 86400 ) + 86400 ) % 86400;
    }

    /**
     * Cleans a stream or image address: a web address (http/https) or a site-relative
     * path, else ''. Spaces and non-ASCII characters are percent-encoded, not dropped:
     * dropping them turned "My Show/été.m3u8" into a different address that doesn't exist.
     */
    public static function clean_url( $v ) {
        $v = trim( (string) $v );
        $v = preg_replace_callback( '/[^\x21-\x7E]/', function ( $m ) { return rawurlencode( $m[0] ); }, $v );
        $v = trim( (string) filter_var( (string) $v, FILTER_SANITIZE_URL ) );
        return preg_match( '#^(https?://|/(?!/))#i', $v ) ? $v : '';
    }

    /** Normalises one list of rows posted by the workspace into clean items. */
    public static function normalize_input( $raw, $has_time = false ) {
        $out = [];
        if ( ! is_array( $raw ) ) return $out;
        $text = function ( $v ) { return trim( wp_strip_all_tags( (string) $v ) ); };
        // Web addresses (http/https) or site-relative paths only: a javascript: or data:
        // URL would run script when someone previews the row in wp-admin.
        $link = function ( $v ) { return self::clean_url( $v ); };

        foreach ( $raw as $prog ) {
            if ( ! is_array( $prog ) ) continue;
            $seconds = self::parse_duration( $prog['duration'] ?? '' );
            $title   = $text( $prog['title'] ?? '' );
            if ( $seconds <= 0 || $title === '' ) continue;

            $item = [
                'duration'    => $seconds,
                'title'       => $title,
                'desc'        => $text( $prog['desc'] ?? '' ),
                'url'         => $link( $prog['url'] ?? '' ),
                'url_status'  => $text( $prog['url_status'] ?? '' ),
                'vod_source'  => $text( $prog['vod_source'] ?? '' ),
                'category'    => $text( $prog['category'] ?? 'feature' ) ?: 'feature',
                'sub_title'   => $text( $prog['sub_title'] ?? '' ),
                'episode_num' => $text( $prog['episode_num'] ?? '' ),
                'icon_url'    => $link( $prog['icon_url'] ?? '' ),
                'rating'      => $text( $prog['rating'] ?? '' ),
                'date'        => $text( $prog['date'] ?? '' ),
                'is_new'      => ! empty( $prog['is_new'] ) ? '1' : '',
                'is_live'     => ! empty( $prog['is_live'] ) ? '1' : '',
            ];
            if ( $text( $prog['series'] ?? '' ) !== '' ) $item['series'] = $text( $prog['series'] );   // a series slot: see attach_series()
            if ( $has_time ) {
                $secs           = self::parse_clock( $prog['time'] ?? '00:00:00' );
                $item['time']   = sprintf( '%02d:%02d:%02d', intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ), $secs % 60 );
                $item['locked'] = ( ( $prog['locked'] ?? 'false' ) === 'true' || ( $prog['locked'] ?? '' ) === true ) ? 'true' : 'false';
            }
            $out[] = $item;
        }
        return $out;
    }

    /* ------------------------------------------------------------------ *
     * Building the timeline
     * ------------------------------------------------------------------ */

    public static function site_timezone() {
        if ( function_exists( 'wp_timezone' ) ) return wp_timezone();
        return new DateTimeZone( 'UTC' );
    }

    /**
     * Adds $secs of WALL-CLOCK time to $ts in $tz.
     *
     * Block lengths and locked offsets are wall-clock amounts, so an 18:00 lock
     * stays at 18:00 across daylight-saving changes (the changeover day simply
     * has a 23- or 25-hour block). Where the target wall time doesn't exist
     * (spring forward), it lands at the same elapsed time instead; where it
     * exists twice (fall back), the occurrence after $ts is used.
     */
    public static function wall_add( $ts, $secs, DateTimeZone $tz ) {
        $secs = intval( $secs );
        if ( $secs <= 0 ) return $ts + max( 0, $secs );
        $d     = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
        $total = intval( $d->format( 'G' ) ) * 3600 + intval( $d->format( 'i' ) ) * 60 + intval( $d->format( 's' ) ) + $secs;
        $days  = intdiv( $total, 86400 );
        $tod   = $total % 86400;
        if ( $days > 0 ) $d->modify( "+{$days} days" );
        $d->setTime( intdiv( $tod, 3600 ), intdiv( $tod % 3600, 60 ), $tod % 60 );
        $r = $d->getTimestamp();
        // Ambiguous wall time resolved to the earlier occurrence, or a gap pushed
        // it backwards: fall back to elapsed time, which is the right occurrence.
        if ( $r <= $ts ) $r = $ts + $secs;
        return $r;
    }

    /**
     * Builds the timeline for a channel.
     *
     * Options:
     *   tz           DateTimeZone  Defaults to the site timezone.
     *   max_blocks   int|null      Stop after this many blocks (ignores `days`). Used by the live preview.
     *   window_start int|null      Only return events that overlap [window_start, window_end).
     *   window_end   int|null
     *   from         int|null      Rolling mode: events that end at or before `from` are
     *                              dropped as the build runs, so memory stays flat however
     *                              old the channel is. The timeline is still computed from
     *                              the start date, so results match a full build exactly.
     *   until        int|null      Rolling mode: build up to this time instead of `days`.
     *                              The last event is not cut at `until`.
     *   resume       array|null    A `checkpoint` from an earlier build of the same channel
     *                              (same signature()); the build continues from it instead
     *                              of replaying from the start date.
     *
     * Returns:
     *   events       list of events (the item fields plus kind, start_ts, end_ts,
     *                duration, block, source_index, truncated)
     *   warnings     list of human-readable strings
     *   start_ts     schedule start
     *   end_ts       schedule end
     *   first_block  summary of block 0 for the workspace (anchor_secs, target_secs,
     *                run_secs, rows[source_index] => start, gap_before, truncated, cuts_previous)
     *   checkpoint   (rolling mode) state at the last block start at or before `from`,
     *                to pass back as `resume`; null if none
     */
    public static function build( array $channel, array $opts = [] ) {
        $tz = $opts['tz'] ?? self::site_timezone();

        $start_date = ! empty( $channel['start_date'] ) ? $channel['start_date'] : ( new DateTime( 'now', $tz ) )->format( 'Y-m-d' );
        $start_time = ! empty( $channel['start_time'] ) ? $channel['start_time'] : '00:00:00';
        try {
            $start_dt = new DateTime( "$start_date $start_time", $tz );
        } catch ( Exception $e ) {
            $start_dt = new DateTime( 'today', $tz );
        }
        // A zero or ancient date (older versions could store 0000-00-00) would make every
        // rolling build replay thousands of years. Treat it as missing.
        $bad_start = intval( $start_dt->format( 'Y' ) ) < self::MIN_YEAR;
        if ( $bad_start ) $start_dt = new DateTime( 'today ' . $start_dt->format( 'H:i:s' ), $tz );
        $start_ts    = $start_dt->getTimestamp();
        $anchor_secs = self::parse_clock( $start_dt->format( 'H:i:s' ) );

        $max_blocks = isset( $opts['max_blocks'] ) ? max( 1, intval( $opts['max_blocks'] ) ) : null;
        $from       = isset( $opts['from'] ) ? intval( $opts['from'] ) : null;
        $until      = isset( $opts['until'] ) ? intval( $opts['until'] ) : null;
        $rolling    = $until !== null && $max_blocks === null;
        if ( $rolling ) {
            $end_ts = $until;
        } elseif ( $max_blocks === null ) {
            $days   = max( 1, intval( $channel['days'] ?? 7 ) );
            $end_dt = clone $start_dt;
            $end_dt->modify( "+{$days} days" );
            $end_ts = $end_dt->getTimestamp();
        } else {
            $end_ts = PHP_INT_MAX;
        }

        $block_secs = max( self::MIN_BLOCK_SECS, (int) round( floatval( $channel['block_duration_hours'] ?? 4 ) * 3600 ) );

        // Keep the original index so the workspace can map events back to rows.
        $main = [];
        foreach ( ( $channel['programs'] ?? [] ) as $i => $p ) {
            if ( intval( $p['duration'] ?? 0 ) > 0 ) $main[] = [ $i, $p ];
        }
        $broll = array_values( array_filter( $channel['broll'] ?? [], function ( $p ) { return intval( $p['duration'] ?? 0 ) > 0; } ) );

        $broll_on = ( $channel['broll_enable'] ?? 'no' ) === 'yes' && ! empty( $broll );

        $campaigns  = array_values( $channel['campaigns'] ?? [] );
        $inter_on   = ( $channel['interstitials_enable'] ?? 'no' ) === 'yes' && ( ! empty( $channel['interstitials'] ) || $campaigns );
        $promo_pool = [];
        $comm_pool  = [];
        foreach ( ( $channel['interstitials'] ?? [] ) as $in ) {
            if ( intval( $in['duration'] ?? 0 ) <= 0 ) continue;
            if ( strtolower( $in['category'] ?? 'promo' ) === 'commercial' ) $comm_pool[] = $in; else $promo_pool[] = $in;
        }
        if ( empty( $promo_pool ) && empty( $comm_pool ) && ! $campaigns ) $inter_on = false;
        $promo_every = max( 0, intval( $channel['promo_interval'] ?? 30 ) ) * 60;
        $comm_every  = max( 0, intval( $channel['commercial_interval'] ?? 15 ) ) * 60;

        $state = [
            'events'   => [],
            'warnings' => [],
            'broll_i'  => 0,
        ];
        $since_promo = 0;
        $since_comm  = 0;
        $promo_i     = 0;
        $comm_i      = 0;
        $series      = is_array( $channel['series'] ?? null ) ? $channel['series'] : [];
        $series_i    = [];   // series key => how many of its episodes have aired since the anchor

        $first_block = [
            'start_ts'    => $start_ts,
            'anchor_secs' => $anchor_secs,
            'target_secs' => $block_secs,
            'run_secs'    => 0,
            'fill'        => $broll_on ? 'broll' : 'gap',
            'rows'        => [],
        ];

        $cursor     = $start_ts;
        $block      = 0;
        $checkpoint = null;

        if ( $bad_start ) {
            $state['warnings'][] = 'The start date isn\'t valid, so today is used instead. Set a start date in the channel\'s Schedule settings.';
        }
        if ( empty( $main ) ) {
            $state['warnings'][] = 'The Primary Sequence is empty, so the channel is all ' . ( $broll_on ? 'B-roll' : 'off-air' ) . '.';
        }

        // Continue from a saved checkpoint of this same channel instead of replaying
        // every block since the start date.
        $sig    = $rolling ? self::signature( $channel, $tz ) : null;   // computed once, not per block
        $resume = $opts['resume'] ?? null;
        if ( $rolling && is_array( $resume ) && ( $resume['sig'] ?? '' ) === $sig
            && isset( $resume['cursor'] ) && intval( $resume['cursor'] ) <= ( $from ?? $end_ts ) ) {
            $cursor            = intval( $resume['cursor'] );
            $block             = intval( $resume['block'] );
            $since_promo       = intval( $resume['since_promo'] );
            $since_comm        = intval( $resume['since_comm'] );
            $promo_i           = intval( $resume['promo_i'] );
            $comm_i            = intval( $resume['comm_i'] );
            $state['broll_i']  = intval( $resume['broll_i'] );
            $series_i          = is_array( $resume['series_i'] ?? null ) ? $resume['series_i'] : [];
            $state['events']   = (array) $resume['events'];
            $state['warnings'] = array_values( array_unique( array_merge( $state['warnings'], (array) $resume['warnings'] ) ) );
        }

        while ( $cursor < $end_ts && ( $max_blocks === null || $block < $max_blocks ) ) {
            if ( count( $state['events'] ) > self::MAX_EVENTS ) {
                $state['warnings'][] = 'Schedule stopped early: too many events.';
                break;
            }
            $block_start = $cursor;

            // Rolling mode: forget events that ended before the window, and remember
            // where this block started so later builds can resume from here.
            if ( $from !== null && $block_start <= $from ) {
                $keep_after = min( $block_start, $from );
                $state['events'] = array_values( array_filter( $state['events'], function ( $e ) use ( $keep_after ) { return $e['end_ts'] > $keep_after; } ) );
                if ( $rolling && $block > 0 ) {
                    $checkpoint = [
                        'sig' => $sig, 'cursor' => $block_start, 'block' => $block,
                        'since_promo' => $since_promo, 'since_comm' => $since_comm, 'promo_i' => $promo_i, 'comm_i' => $comm_i,
                        'broll_i' => $state['broll_i'], 'series_i' => $series_i, 'events' => $state['events'], 'warnings' => $state['warnings'],
                    ];
                }
            }
            $block_end   = self::wall_add( $block_start, $block_secs, $tz );
            if ( $block === 0 ) $first_block['target_secs'] = $block_end - $block_start;

            foreach ( $main as $mi => $pair ) {
                list( $src_i, $prog ) = $pair;
                // A series slot plays the next episode of its series (see attach_series()). With
                // no episodes in the library, the row plays as an ordinary item.
                $skey = self::series_key( $prog['series'] ?? '' );
                if ( $skey !== '' ) {
                    if ( ! empty( $series[ $skey ] ) ) {
                        $n  = $series_i[ $skey ] ?? 0;
                        $ep = $series[ $skey ][ $n % count( $series[ $skey ] ) ];
                        $series_i[ $skey ] = $n + 1;
                        foreach ( [ 'title', 'desc', 'url', 'vod_source', 'sub_title', 'episode_num', 'icon_url', 'rating', 'date', 'is_new', 'is_live' ] as $f ) $prog[ $f ] = (string) ( $ep[ $f ] ?? '' );
                        $prog['duration'] = intval( $ep['duration'] );
                    } elseif ( $block === 0 ) {
                        $state['warnings'][] = sprintf( 'The series "%s" has no episodes in the library, so "%s" plays as an ordinary item.', $prog['series'], $prog['title'] );
                    }
                }
                $dur = intval( $prog['duration'] );
                $cat = strtolower( (string) ( $prog['category'] ?? '' ) );
                // B-roll placed in the sequence (for example by "Fill to the hour") is filler:
                // it never counts toward a break and never triggers one.
                $is_filler = $cat === 'broll';
                // An ad or promo placed in the sequence IS the break: it airs as one, resets
                // its own counter, and stops an automatic break being added in front of it.
                $is_break  = $cat === 'commercial' || $cat === 'promo';
                $next_cat  = isset( $main[ $mi + 1 ] ) ? strtolower( (string) ( $main[ $mi + 1 ][1]['category'] ?? '' ) ) : '';
                $next_is_break = $next_cat === 'commercial' || $next_cat === 'promo';

                $gap_before    = 0;
                $cuts_previous = false;
                if ( ( $prog['locked'] ?? 'false' ) === 'true' ) {
                    $offset = ( self::parse_clock( $prog['time'] ?? '00:00:00' ) - $anchor_secs + 86400 ) % 86400;
                    $target = self::wall_add( $block_start, $offset, $tz );
                    if ( $offset >= $block_secs && $block === 0 ) {
                        $state['warnings'][] = sprintf( '"%s" is locked to %s, which is outside the %s block that starts at %s.', $prog['title'], substr( $prog['time'], 0, 8 ), self::fmt( $block_secs ), $start_dt->format( 'H:i:s' ) );
                    }
                    if ( $target > $cursor ) {
                        $gap_before = $target - $cursor;
                        self::fill( $state, $broll_on ? $broll : [], $cursor, $target, $block );
                        $cursor = $target;
                    } elseif ( $target < $cursor ) {
                        $cuts_previous = true;
                        if ( $block === 0 ) {
                            $state['warnings'][] = sprintf( 'Content before "%s" runs %s past its locked time of %s and will be cut.', $prog['title'], self::fmt( $cursor - $target ), substr( $prog['time'], 0, 8 ) );
                        }
                        self::truncate_to( $state, $target, $first_block );
                        $cursor = $target;
                    }
                }

                if ( $block === 0 ) {
                    $first_block['rows'][ $src_i ] = [
                        'start'         => $cursor - $block_start,
                        'gap_before'    => $gap_before,
                        'truncated'     => false,
                        'cuts_previous' => $cuts_previous,
                    ];
                }

                $cursor   = self::push( $state, $prog, $is_break ? self::KIND_INTERSTITIAL : self::KIND_PROGRAM, $cursor, $dur, $block, $src_i );

                if ( $is_break ) {
                    if ( $cat === 'commercial' ) $since_comm = 0; else $since_promo = 0;
                } elseif ( ! $is_filler ) {
                    // Breaks play straight after a program: a due ad, then a due promo, unless
                    // the sequence already has its own ad or promo rows right here.
                    $since_promo += $dur;
                    $since_comm  += $dur;
                    if ( $inter_on && ! $next_is_break ) {
                        if ( $comm_every > 0 && $since_comm >= $comm_every && ( $comm_pool || $promo_pool ) ) {
                            $pick = ! empty( $comm_pool ) ? $comm_pool[ $comm_i % count( $comm_pool ) ] : $promo_pool[ $comm_i % count( $promo_pool ) ];
                            $cursor = self::push( $state, $pick, self::KIND_INTERSTITIAL, $cursor, intval( $pick['duration'] ), $block );
                            $since_comm = 0; $comm_i++;
                        }
                        if ( $promo_every > 0 && $since_promo >= $promo_every ) {
                            // A running promo campaign takes its share of the promo slots; the rest
                            // rotate through the Breaks list as before.
                            $pick = $campaigns ? self::campaign_pick( $campaigns, $cursor, $promo_i, $tz ) : null;
                            if ( ! $pick && ( $promo_pool || $comm_pool ) ) $pick = ! empty( $promo_pool ) ? $promo_pool[ $promo_i % count( $promo_pool ) ] : $comm_pool[ $promo_i % count( $comm_pool ) ];
                            if ( $pick ) {
                                $cursor = self::push( $state, $pick, self::KIND_INTERSTITIAL, $cursor, intval( $pick['duration'] ), $block );
                                $since_promo = 0;
                            }
                            $promo_i++;
                        }
                    }
                }

                if ( ! $rolling && $cursor >= $end_ts ) break;   // a rolling window finishes the block so later locked items still cut earlier content
            }

            if ( $block === 0 ) $first_block['run_secs'] = $cursor - $block_start;

            if ( ! $rolling && $cursor >= $end_ts ) break;

            if ( $cursor < $block_end ) {
                // A rolling window has no real end, so the block is filled to its own end.
                $fill_to = $rolling ? $block_end : min( $block_end, $end_ts );
                self::fill( $state, $broll_on ? $broll : [], $cursor, $fill_to, $block );
                $cursor = $fill_to;
            } elseif ( $cursor > $block_end && $block === 0 ) {
                $state['warnings'][] = sprintf( 'The sequence runs %s longer than the %s block, so each block starts later than the last.', self::fmt( $cursor - $block_end ), self::fmt( $block_end - $block_start ) );
            }
            $block++;
        }

        // Clip anything that runs past the end of the schedule. A rolling window has no
        // real end, so its last event is kept whole.
        if ( $rolling ) {
            $state['events'] = array_values( array_filter( $state['events'], function ( $e ) use ( $from, $end_ts ) {
                return $e['start_ts'] < $end_ts && ( $from === null || $e['end_ts'] > $from );
            } ) );
        } elseif ( $max_blocks === null ) {
            $kept = [];
            foreach ( $state['events'] as $e ) {
                if ( $e['start_ts'] >= $end_ts ) break;
                if ( $e['end_ts'] > $end_ts ) {
                    $e['end_ts']    = $end_ts;
                    $e['duration']  = $end_ts - $e['start_ts'];
                    $e['truncated'] = true;
                }
                $kept[] = $e;
            }
            $state['events'] = $kept;
        } else {
            $end_ts = $cursor;
        }

        $events = $state['events'];
        if ( isset( $opts['window_start'], $opts['window_end'] ) ) {
            $ws = intval( $opts['window_start'] ); $we = intval( $opts['window_end'] );
            $events = array_values( array_filter( $events, function ( $e ) use ( $ws, $we ) { return $e['end_ts'] > $ws && $e['start_ts'] < $we; } ) );
        }

        return [
            'events'      => $events,
            'warnings'    => array_values( array_unique( $state['warnings'] ) ),
            'start_ts'    => $start_ts,
            'end_ts'      => $end_ts,
            'first_block' => $first_block,
            'checkpoint'  => $checkpoint,
        ];
    }

    /**
     * Identifies everything that shapes a channel's timeline, so a saved checkpoint
     * is only reused while the channel is unchanged.
     */
    public static function signature( array $channel, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: self::site_timezone();
        $keys = [ 'start_date', 'start_time', 'block_duration_hours', 'broll_enable', 'interstitials_enable', 'promo_interval', 'commercial_interval', 'programs', 'broll', 'interstitials', 'series', 'campaigns' ];
        $in = [ 'tz' => $tz->getName(), 'engine' => 6 ];   // raise when the scheduling rules change
        foreach ( $keys as $k ) $in[ $k ] = $channel[ $k ] ?? null;
        return md5( serialize( $in ) );
    }

    /**
     * Builds the events between $from and $until (a rolling window), reusing a saved
     * checkpoint when WordPress transients are available. Every output that shows a
     * live schedule — the feeds, the grid, the on-air status and MediaTailor — uses
     * this, so they all follow the same window rule.
     */
    public static function build_window( array $channel, $from, $until, array $opts = [] ) {
        $tz    = $opts['tz'] ?? self::site_timezone();
        $sig   = self::signature( $channel, $tz );
        $from  = intval( $from );
        $until = intval( $until );

        // Custom days replace the regular timeline for their date. One that starts a day
        // or two before the window can still reach into it (its last item runs past
        // midnight, or the regular schedule resumes after it), so the regular timeline is
        // built from the start of the earliest such day, then each day is spliced in.
        $days       = self::custom_days( $channel, self::shift_date( self::local_date( $from, $tz ), -self::DAY_LOOKBACK ), self::local_date( $until, $tz ) );
        $build_from = $from;
        if ( $days ) $build_from = min( $from, self::day_bounds( array_key_first( $days ), $tz )[0] );

        // One transient per channel holds a few checkpoints for its current content.
        // Different callers start at different times (the guide at midnight, MediaTailor
        // and the on-air readout at "now", the grid at any date), so each picks the
        // latest checkpoint at or before its own start. Custom days don't change the
        // regular timeline underneath, so they don't affect the checkpoints.
        $key  = 'telemetry_ckpt_' . md5( ( $channel['key'] ?? '' ) !== '' ? 'k|' . $channel['key'] : 's|' . $sig );
        $box  = function_exists( 'get_transient' ) ? get_transient( $key ) : false;
        $list = ( is_array( $box ) && ( $box['sig'] ?? '' ) === $sig && is_array( $box['list'] ?? null ) ) ? $box['list'] : [];
        $best = null;
        foreach ( $list as $ck ) {
            if ( intval( $ck['cursor'] ) <= $build_from && ( ! $best || intval( $ck['cursor'] ) > intval( $best['cursor'] ) ) ) $best = $ck;
        }
        if ( $best ) $opts['resume'] = $best;

        $r   = self::build( $channel, array_merge( $opts, [ 'tz' => $tz, 'from' => $build_from, 'until' => $until ] ) );
        $new = $r['checkpoint'];
        if ( $new && function_exists( 'set_transient' ) && ! in_array( intval( $new['cursor'] ), array_map( 'intval', array_column( $list, 'cursor' ) ), true ) ) {
            $list[] = $new;
            // Keep the checkpoints nearest to today; far-past or far-future ones go first.
            $now = time();
            usort( $list, function ( $a, $b ) use ( $now ) { return abs( intval( $a['cursor'] ) - $now ) <=> abs( intval( $b['cursor'] ) - $now ); } );
            $list = array_slice( $list, 0, self::MAX_CHECKPOINTS );
            set_transient( $key, [ 'sig' => $sig, 'list' => $list ], 7 * 86400 );
        }

        // Splice each custom day in, oldest first. The window's last event isn't cut at
        // `until`, so it can run into a custom day that starts after the window (B-roll and
        // off-air time stop at that midnight; an overrunning item is cut by the next day's
        // first item). Those later days are spliced too, or this window would give its last
        // event a different end than a wider window does.
        $events   = $r['events'];
        $spliced  = false;
        $loaded   = self::local_date( $until, $tz );   // custom days are loaded up to this date
        $pending  = $days;
        for ( $pass = 0; $pass < 8; $pass++ ) {
            foreach ( $pending as $date => $items ) {
                $events  = self::splice_day( $events, $date, $items, $channel, $tz, $r['start_ts'] );
                $spliced = true;
            }
            $last_end = $events ? $events[ count( $events ) - 1 ]['end_ts'] : $until;
            $to       = self::local_date( $last_end - 1, $tz );
            if ( $last_end <= $until || $to <= $loaded ) break;
            $pending = self::custom_days( $channel, self::shift_date( $loaded, 1 ), $to );
            $loaded  = $to;
            if ( ! $pending ) break;
        }
        if ( $spliced ) {
            $r['events'] = array_values( array_filter( $events, function ( $e ) use ( $from, $until ) { return $e['end_ts'] > $from && $e['start_ts'] < $until; } ) );
        }
        return $r;
    }

    /* ------------------------------------------------------------------ *
     * Custom days
     *
     * A custom day is a hand-built layout for one date (site time): a list of items,
     * each pinned at `start` seconds after that date's midnight. It replaces the
     * regular timeline for that date in every output. Rules:
     *   - Items play at their pinned times. An item that runs into the next one is cut
     *     there (the same rule as locked items). Empty space is off air; the day editor's
     *     Autofill writes breaks and B-roll into it, so what's saved is what airs.
     *   - Carry-in: a program or break still playing at midnight finishes, unless an item
     *     is pinned before it ends, which cuts it. B-roll or off-air time stops at midnight.
     *   - The day ends at the next midnight, or when its last item ends if that's later.
     *     The regular schedule then resumes at its next event boundary: a regular program
     *     already under way is never joined mid-way; the time until the next one is
     *     filled with B-roll (if enabled) or off air.
     * ------------------------------------------------------------------ */

    const MAX_DAY_ITEMS = 2000;
    const DAY_LOOKBACK  = 2;   // days before a window whose custom layout can still reach into it

    /** [midnight of $date, midnight of the next day] in $tz. */
    public static function day_bounds( $date, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: self::site_timezone();
        $d  = new DateTime( $date . ' 00:00:00', $tz );
        $s  = $d->getTimestamp();
        $d->modify( '+1 day' );
        return [ $s, $d->getTimestamp() ];
    }

    /** The Y-m-d date of $ts in $tz. */
    public static function local_date( $ts, ?DateTimeZone $tz = null ) {
        return ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz ?: self::site_timezone() )->format( 'Y-m-d' );
    }

    /** $date (Y-m-d) moved by $days calendar days. */
    public static function shift_date( $date, $days ) {
        $d = DateTime::createFromFormat( '!Y-m-d', (string) $date, new DateTimeZone( 'UTC' ) );
        if ( ! $d ) return (string) $date;
        $d->modify( ( $days >= 0 ? '+' : '' ) . intval( $days ) . ' days' );
        return $d->format( 'Y-m-d' );
    }

    /**
     * A channel's custom days between two dates (inclusive), as [Y-m-d => items], oldest
     * first. A channel array may carry its own `custom_days` (the tests, the day editor's
     * context); otherwise they are read from the database.
     */
    public static function custom_days( array $channel, $from_date, $to_date ) {
        if ( array_key_exists( 'custom_days', $channel ) ) {
            $out = [];
            foreach ( (array) $channel['custom_days'] as $date => $items ) {
                $date = (string) $date;
                if ( $date >= $from_date && $date <= $to_date && is_array( $items ) ) $out[ $date ] = $items;
            }
            $out = self::with_weekly( $out, (array) ( $channel['weekly'] ?? [] ), $from_date, $to_date );
            ksort( $out );
            return $out;
        }
        return self::load_custom_days( (string) ( $channel['key'] ?? '' ), $from_date, $to_date );
    }

    /* Weekly layouts: a day layout saved for a weekday (0 = Sunday … 6 = Saturday) applies
     * to every date on that weekday that has no layout of its own. They are spliced in
     * exactly like custom days, so every output shows them the same way. */

    const WEEKLY_OPTION = 'telemetry_weekly';   // [channel_key => [weekday => items]]

    /** A channel's weekly layouts, [weekday => items]. */
    public static function weekly_layouts( $channel_key ) {
        $all = function_exists( 'get_option' ) ? get_option( self::WEEKLY_OPTION, [] ) : [];
        $w   = is_array( $all ) && is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
        return array_filter( $w, 'is_array' );
    }

    /** 0 (Sunday) … 6 (Saturday) for a Y-m-d date. */
    public static function weekday_of( $date ) {
        $d = DateTime::createFromFormat( '!Y-m-d', (string) $date, new DateTimeZone( 'UTC' ) );
        return $d ? intval( $d->format( 'w' ) ) : 0;
    }

    /** Adds the weekly layout to each date in the range that has no layout of its own. */
    public static function with_weekly( array $days, array $weekly, $from_date, $to_date ) {
        if ( ! $weekly ) return $days;
        for ( $d = (string) $from_date, $n = 0; $d <= $to_date && $n < 800; $d = self::shift_date( $d, 1 ), $n++ ) {
            if ( isset( $days[ $d ] ) ) continue;
            $w = self::weekday_of( $d );
            if ( isset( $weekly[ $w ] ) && is_array( $weekly[ $w ] ) ) $days[ $d ] = $weekly[ $w ];
        }
        ksort( $days );
        return $days;
    }

    /** Reads custom days from {prefix}telemetry_days, plus weekly layouts unless $with_weekly is false. */
    public static function load_custom_days( $channel_key, $from_date, $to_date, $with_weekly = true ) {
        global $wpdb;
        if ( $channel_key === '' ) return [];
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) return $with_weekly ? self::with_weekly( [], self::weekly_layouts( $channel_key ), $from_date, $to_date ) : [];
        // A feed can be requested before the upgrade that creates the table has run.
        $quiet = $wpdb->suppress_errors( true );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT air_date, items FROM {$wpdb->prefix}telemetry_days WHERE channel_key = %s AND air_date BETWEEN %s AND %s ORDER BY air_date ASC", $channel_key, $from_date, $to_date ), ARRAY_A );
        $wpdb->suppress_errors( $quiet );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $items = json_decode( (string) ( $r['items'] ?? '' ), true );
            if ( is_array( $items ) ) $out[ substr( (string) $r['air_date'], 0, 10 ) ] = $items;
        }
        return $with_weekly ? self::with_weekly( $out, self::weekly_layouts( $channel_key ), $from_date, $to_date ) : $out;
    }

    /**
     * The dates (Y-m-d) between two dates that have a custom day. Doesn't read the items.
     * With $with_weekly, dates covered only by a weekly layout count too.
     */
    public static function custom_day_dates( $channel_key, $from_date, $to_date, $with_weekly = false ) {
        global $wpdb;
        if ( $channel_key === '' || ! isset( $wpdb ) || ! is_object( $wpdb ) ) return [];
        $quiet = $wpdb->suppress_errors( true );
        $col   = $wpdb->get_col( $wpdb->prepare( "SELECT air_date FROM {$wpdb->prefix}telemetry_days WHERE channel_key = %s AND air_date BETWEEN %s AND %s ORDER BY air_date ASC", $channel_key, $from_date, $to_date ) );
        $wpdb->suppress_errors( $quiet );
        $dates = array_map( function ( $d ) { return substr( (string) $d, 0, 10 ); }, (array) $col );
        if ( $with_weekly ) $dates = array_keys( self::with_weekly( array_fill_keys( $dates, [] ), self::weekly_layouts( $channel_key ), $from_date, $to_date ) );
        return $dates;
    }

    /** Kind of a custom-day item, from its category. */
    public static function kind_for_category( $category ) {
        $cat = strtolower( (string) $category );
        if ( $cat === 'broll' ) return self::KIND_BROLL;
        if ( $cat === 'commercial' || $cat === 'promo' ) return self::KIND_INTERSTITIAL;
        return self::KIND_PROGRAM;
    }

    /**
     * Cleans the items posted by the day editor: the same text and URL rules as the
     * workspace (normalize_input), a start within the day, at most MAX_DAY_ITEMS.
     * Returns [items sorted by start, number dropped].
     */
    public static function normalize_day_items( $raw, $day_len ) {
        if ( ! is_array( $raw ) ) return [ [], 0 ];
        $raw     = array_values( $raw );
        $dropped = max( 0, count( $raw ) - self::MAX_DAY_ITEMS );
        $out     = [];
        foreach ( array_slice( $raw, 0, self::MAX_DAY_ITEMS ) as $i => $r ) {
            $norm  = is_array( $r ) ? self::normalize_input( [ $r ], false ) : [];
            $start = ( is_array( $r ) && isset( $r['start'] ) && is_numeric( $r['start'] ) ) ? intval( $r['start'] ) : -1;
            if ( ! $norm || $start < 0 || $start >= $day_len ) { $dropped++; continue; }
            $it            = $norm[0];
            $it['start']   = $start;
            $it['fill']    = ! empty( $r['fill'] ) ? '1' : '';
            $src           = intval( $r['src_dur'] ?? 0 );
            $it['src_dur'] = $src > 0 ? $src : $it['duration'];
            $out[]         = [ $i, $it ];
        }
        usort( $out, function ( $a, $b ) { return ( $a[1]['start'] <=> $b[1]['start'] ) ?: ( $a[0] <=> $b[0] ); } );
        return [ array_column( $out, 1 ), $dropped ];
    }

    /**
     * Positions a day's items: sorted by start (ties keep their order), each cut where
     * the next one starts. Items hidden completely (same start as the next) are left out.
     * Returns [{item, index, start_ts, end_ts, truncated, cut_by}] with times = $d0 + offsets.
     */
    public static function day_layout( array $items, $d0, $day_len = null ) {
        $list = [];
        foreach ( array_values( $items ) as $i => $it ) {
            $dur = intval( $it['duration'] ?? 0 );
            $st  = isset( $it['start'] ) && is_numeric( $it['start'] ) ? intval( $it['start'] ) : -1;
            if ( $dur <= 0 || $st < 0 || ( $day_len !== null && $st >= $day_len ) ) continue;
            $list[] = [ 'i' => $i, 'item' => $it, 'start' => $st, 'dur' => $dur ];
        }
        usort( $list, function ( $a, $b ) { return ( $a['start'] <=> $b['start'] ) ?: ( $a['i'] <=> $b['i'] ); } );
        $out = [];
        $n   = count( $list );
        for ( $k = 0; $k < $n; $k++ ) {
            $s      = $d0 + $list[ $k ]['start'];
            $e      = $s + $list[ $k ]['dur'];
            $cut_by = null;
            if ( $k + 1 < $n && $d0 + $list[ $k + 1 ]['start'] < $e ) {
                $e      = $d0 + $list[ $k + 1 ]['start'];
                $cut_by = $list[ $k + 1 ]['i'];
            }
            if ( $e <= $s ) continue;
            $src   = intval( $list[ $k ]['item']['src_dur'] ?? 0 );
            $out[] = [
                'item'      => $list[ $k ]['item'],
                'index'     => $list[ $k ]['i'],
                'start_ts'  => $s,
                'end_ts'    => $e,
                'truncated' => ( $e - $s ) < $list[ $k ]['dur'] || ( $src > 0 && ( $e - $s ) < $src ),
                'cut_by'    => $cut_by,
            ];
        }
        return $out;
    }

    /** Index of the first event that ends after $t (events are contiguous and sorted). */
    private static function first_ending_after( array $events, $t ) {
        $lo = 0; $hi = count( $events );
        while ( $lo < $hi ) {
            $mid = ( $lo + $hi ) >> 1;
            if ( $events[ $mid ]['end_ts'] > $t ) $hi = $mid; else $lo = $mid + 1;
        }
        return $lo;
    }

    /** An event for a custom day. */
    private static function day_event( array $item, $kind, $s, $e, $truncated, $date, $index = null ) {
        $ev = $item;
        unset( $ev['time'], $ev['locked'], $ev['start'], $ev['fill'], $ev['src_dur'] );
        $ev['kind']          = $kind;
        $ev['start_ts']      = $s;
        $ev['end_ts']        = $e;
        $ev['duration']      = $e - $s;
        $ev['full_duration'] = max( intval( $item['src_dur'] ?? 0 ), intval( $item['duration'] ?? 0 ), $e - $s );
        $ev['block']         = -1;
        $ev['source_index']  = null;
        $ev['truncated']     = (bool) $truncated;
        $ev['custom_day']    = $date;
        $ev['day_index']     = $index;
        return $ev;
    }

    private static function day_gap( $s, $e, $date ) {
        return self::day_event( [ 'title' => 'Off Air', 'desc' => '', 'url' => '', 'vod_source' => '', 'category' => 'gap' ], self::KIND_GAP, $s, $e, false, $date );
    }

    /** Fills [s, e) with the channel's B-roll from the top of the list, or off air. */
    private static function day_fill( array $channel, $s, $e, $date ) {
        $broll = array_values( array_filter( $channel['broll'] ?? [], function ( $p ) { return intval( $p['duration'] ?? 0 ) > 0; } ) );
        if ( ( $channel['broll_enable'] ?? 'no' ) !== 'yes' || empty( $broll ) ) return [ self::day_gap( $s, $e, $date ) ];
        $out = []; $i = 0;
        while ( $s < $e ) {
            $b     = $broll[ $i++ % count( $broll ) ];
            $len   = min( intval( $b['duration'] ), $e - $s );
            $out[] = self::day_event( array_merge( $b, [ 'category' => 'broll' ] ), self::KIND_BROLL, $s, $s + $len, $len < intval( $b['duration'] ), $date );
            $s    += $len;
        }
        return $out;
    }

    /**
     * Splices one custom day into a contiguous, sorted event list (see the rules above).
     * $floor is the channel's start: nothing airs before it.
     */
    public static function splice_day( array $events, $date, array $items, array $channel, ?DateTimeZone $tz = null, $floor = null ) {
        $tz = $tz ?: self::site_timezone();
        list( $d0, $dend ) = self::day_bounds( $date, $tz );
        if ( $floor !== null && $dend <= $floor ) return $events;
        $layout     = self::day_layout( $items, $d0, $dend - $d0 );
        $first      = $layout ? $layout[0]['start_ts'] : null;
        $custom_end = $layout ? max( $dend, $layout[ count( $layout ) - 1 ]['end_ts'] ) : $dend;

        $n     = count( $events );
        $a     = self::first_ending_after( $events, $d0 );
        $carry = ( $a < $n && $events[ $a ]['start_ts'] < $d0 ) ? $events[ $a ] : null;
        $in    = $carry ? $a + 1 : $a;
        $b     = max( $in, self::first_ending_after( $events, $custom_end ) );
        $resume = ( $b < $n && $events[ $b ]['start_ts'] < $custom_end ) ? $events[ $b ] : null;
        $rest  = $resume ? $b + 1 : $b;

        $mid       = [];
        $cursor    = $d0;
        $carry_end = $carry ? $carry['end_ts'] : null;   // where the carry-in ended before this day cut it
        if ( $carry ) {
            $plays = in_array( $carry['kind'], [ self::KIND_PROGRAM, self::KIND_INTERSTITIAL ], true ) && strtolower( (string) ( $carry['category'] ?? '' ) ) !== 'broll';
            $end   = $plays ? min( $carry['end_ts'], $first ?? $custom_end ) : $d0;
            if ( $end < $carry['end_ts'] ) {
                $carry['end_ts']    = $end;
                $carry['duration']  = $end - $carry['start_ts'];
                $carry['truncated'] = $carry['kind'] !== self::KIND_GAP;
            }
            $mid[]  = $carry;
            $cursor = $end;
        }
        foreach ( $layout as $L ) {
            if ( $L['start_ts'] > $cursor ) $mid[] = self::day_gap( $cursor, $L['start_ts'], $date );
            $mid[]  = self::day_event( $L['item'], self::kind_for_category( $L['item']['category'] ?? '' ), $L['start_ts'], $L['end_ts'], $L['truncated'], $date, $L['index'] );
            $cursor = $L['end_ts'];
        }
        if ( $cursor < $custom_end ) $mid[] = self::day_gap( $cursor, $custom_end, $date );
        if ( $resume ) {
            if ( in_array( $resume['kind'], [ self::KIND_GAP, self::KIND_BROLL ], true ) ) {
                // Off-air time or B-roll can simply start late.
                $resume['start_ts']  = $custom_end;
                $resume['duration']  = $resume['end_ts'] - $custom_end;
                $resume['truncated'] = $resume['kind'] === self::KIND_BROLL;
                $mid[] = $resume;
            } else {
                // Never join a program part-way: cover the time until the next one.
                $mid = array_merge( $mid, self::day_fill( $channel, $custom_end, $resume['end_ts'], $date ) );
            }
        } elseif ( $rest < $n && $events[ $rest ]['start_ts'] > $custom_end ) {
            // Only when a carry-in ran past the whole day: cover the time it would have played.
            $mid = array_merge( $mid, self::day_fill( $channel, $custom_end, $events[ $rest ]['start_ts'], $date ) );
        } elseif ( $rest >= $n && $carry_end !== null && $carry_end > $custom_end ) {
            // The same, when that carry-in is the last event of the window being built:
            // without this the timeline had a hole from the end of the day.
            $mid = array_merge( $mid, self::day_fill( $channel, $custom_end, $carry_end, $date ) );
        }

        // Nothing airs before the channel starts.
        if ( $floor !== null && $d0 < $floor ) {
            $kept = [];
            foreach ( $mid as $e ) {
                if ( $e['end_ts'] <= $floor ) continue;
                if ( $e['start_ts'] < $floor ) {
                    if ( $e['kind'] === self::KIND_GAP ) { $e['start_ts'] = $floor; $e['duration'] = $e['end_ts'] - $floor; }
                    else $e = self::day_gap( $floor, $e['end_ts'], $date );
                }
                $kept[] = $e;
            }
            $mid = $kept;
        }

        return array_merge( array_slice( $events, 0, $a ), $mid, array_slice( $events, $rest ) );
    }

    /**
     * What the day editor needs about the regular timeline around $date: the event
     * still playing at midnight (`carry`, with earlier custom days applied) and the
     * regular events from midnight to 12 hours after the day (this day's own layout
     * and later ones ignored). Returns {d0, dend, day_len, carry, carry_end, events, start_ts}.
     */
    public static function day_context( array $channel, $date, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: self::site_timezone();
        list( $d0, $dend ) = self::day_bounds( $date, $tz );
        $ch = $channel;
        $ch['custom_days'] = self::custom_days( $channel, self::shift_date( $date, -( self::DAY_LOOKBACK + 1 ) ), self::shift_date( $date, -1 ) );
        $r = self::build_window( $ch, $d0, $dend + 12 * 3600, [ 'tz' => $tz ] );
        $carry = null; $events = [];
        foreach ( $r['events'] as $e ) {
            if ( $e['start_ts'] < $d0 ) { if ( $e['end_ts'] > $d0 ) $carry = $e; continue; }
            $events[] = $e;
        }
        $carry_end = 0;
        if ( $carry && in_array( $carry['kind'], [ self::KIND_PROGRAM, self::KIND_INTERSTITIAL ], true ) && strtolower( (string) ( $carry['category'] ?? '' ) ) !== 'broll' ) {
            $carry_end = $carry['end_ts'] - $d0;
        }
        return [ 'd0' => $d0, 'dend' => $dend, 'day_len' => $dend - $d0, 'carry' => $carry, 'carry_end' => $carry_end, 'events' => $events, 'start_ts' => $r['start_ts'] ];
    }

    /** First item in $pool, from rotation position $i, no longer than $room. Returns [item, next i] or null. */
    /**
     * The promo a campaign puts in promo slot number $i at time $ts, or null when no
     * campaign takes that slot. Campaigns running at $ts take turns; each one uses
     * only its share of its turns and rotates through its own promos. Depends on
     * nothing but its arguments, so a rebuilt schedule always comes out the same.
     */
    public static function campaign_pick( array $campaigns, $ts, $i, DateTimeZone $tz ) {
        $active = []; $hour = null;
        foreach ( $campaigns as $c ) {
            if ( empty( $c['promos'] ) || $ts < intval( $c['start_ts'] ) || $ts >= intval( $c['end_ts'] ) ) continue;
            $from = intval( $c['hour_from'] ?? 0 ); $to = intval( $c['hour_to'] ?? 0 );
            if ( $from !== $to ) {
                if ( $hour === null ) $hour = intval( ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( 'G' ) );
                $in = $from < $to ? ( $hour >= $from && $hour < $to ) : ( $hour >= $from || $hour < $to );   // a range may wrap past midnight
                if ( ! $in ) continue;
            }
            $active[] = $c;
        }
        if ( ! $active ) return null;
        $n     = count( $active );
        $c     = $active[ $i % $n ];
        $turn  = intdiv( $i, $n );
        $share = max( 1, min( 100, intval( $c['share'] ?? 100 ) ) );
        $taken = intdiv( $turn * $share, 100 );
        if ( intdiv( ( $turn + 1 ) * $share, 100 ) === $taken ) return null;   // not one of this campaign's slots
        $promos = array_values( $c['promos'] );
        $pick   = $promos[ $taken % count( $promos ) ];
        if ( intval( $pick['duration'] ?? 0 ) <= 0 ) return null;
        $pick['category'] = 'promo';
        $pick['campaign'] = (string) ( $c['id'] ?? '' );
        return $pick;
    }

    private static function pick_fitting( array $pool, $i, $room ) {
        $n = count( $pool );
        for ( $j = 0; $j < $n; $j++ ) {
            $cand = $pool[ ( $i + $j ) % $n ];
            if ( intval( $cand['duration'] ) <= $room ) return [ $cand, $i + $j + 1 ];
        }
        return null;
    }

    /**
     * The day editor's Autofill. Removes earlier autofill items, then follows the
     * channel's own policy, the same one the regular schedule uses:
     *   1. Breaks: straight after each program, a due ad, then a due promo ("due" =
     *      enough program time since the last one; B-roll doesn't count; an ad or promo
     *      item resets its counter; a program already followed by one gets none). A break
     *      is only added if it fits before the next item; otherwise it stays due.
     *   2. B-roll: every empty stretch from the end of the carry-in to midnight is filled
     *      with the B-roll list in rotation, the last piece cut to fit.
     * Each added item has fill = '1'. Returns {items, breaks, broll, broll_secs, empty_secs, notes}.
     */
    public static function autofill_day( array $channel, array $items, $day_len, $carry_end = 0, $opts_day_start = 0 ) {
        $keep = array_values( array_filter( $items, function ( $it ) { return empty( $it['fill'] ); } ) );

        $broll = array_values( array_filter( $channel['broll'] ?? [], function ( $p ) { return intval( $p['duration'] ?? 0 ) > 0; } ) );
        $broll_on = ( $channel['broll_enable'] ?? 'no' ) === 'yes' && ! empty( $broll );
        $promo_pool = []; $comm_pool = [];
        foreach ( ( $channel['interstitials'] ?? [] ) as $in ) {
            if ( intval( $in['duration'] ?? 0 ) <= 0 ) continue;
            if ( strtolower( $in['category'] ?? 'promo' ) === 'commercial' ) $comm_pool[] = $in; else $promo_pool[] = $in;
        }
        $campaigns   = array_values( $channel['campaigns'] ?? [] );
        $inter_on    = ( $channel['interstitials_enable'] ?? 'no' ) === 'yes' && ( $promo_pool || $comm_pool || $campaigns );
        $promo_every = max( 0, intval( $channel['promo_interval'] ?? 30 ) ) * 60;
        $comm_every  = max( 0, intval( $channel['commercial_interval'] ?? 15 ) ) * 60;
        $as_fill = function ( array $src, $start, $len, $category = null ) {
            $it = $src;
            unset( $it['time'], $it['locked'] );
            if ( $category !== null ) $it['category'] = $category;
            $it['start']    = $start;
            $it['src_dur']  = intval( $src['duration'] );
            $it['duration'] = $len;
            $it['fill']     = '1';
            return $it;
        };

        // 1. Breaks after programs.
        $added = []; $breaks = 0;
        if ( $inter_on ) {
            $layout = self::day_layout( $keep, 0, $day_len );
            $since_promo = 0; $since_comm = 0; $promo_i = 0; $comm_i = 0;
            $n = count( $layout );
            for ( $k = 0; $k < $n; $k++ ) {
                $L   = $layout[ $k ];
                $cat = strtolower( (string) ( $L['item']['category'] ?? '' ) );
                if ( $cat === 'commercial' ) { $since_comm = 0; continue; }
                if ( $cat === 'promo' ) { $since_promo = 0; continue; }
                if ( $cat === 'broll' ) continue;
                $since_comm  += $L['end_ts'] - $L['start_ts'];
                $since_promo += $L['end_ts'] - $L['start_ts'];
                $next     = $layout[ $k + 1 ] ?? null;
                $next_cat = $next ? strtolower( (string) ( $next['item']['category'] ?? '' ) ) : '';
                if ( $next_cat === 'commercial' || $next_cat === 'promo' ) continue;
                $cursor = $L['end_ts'];
                $limit  = $next ? $next['start_ts'] : $day_len;
                if ( $comm_every > 0 && $since_comm >= $comm_every && ( $comm_pool || $promo_pool ) ) {
                    $pick = self::pick_fitting( $comm_pool ?: $promo_pool, $comm_i, $limit - $cursor );
                    if ( $pick ) {
                        $added[] = $as_fill( $pick[0], $cursor, intval( $pick[0]['duration'] ) );
                        $cursor += intval( $pick[0]['duration'] ); $comm_i = $pick[1]; $since_comm = 0; $breaks++;
                    }
                }
                if ( $promo_every > 0 && $since_promo >= $promo_every ) {
                    $camp = $campaigns && ! empty( $opts_day_start ) ? self::campaign_pick( $campaigns, $opts_day_start + $cursor, $promo_i, self::site_timezone() ) : null;
                    $pick = $camp && intval( $camp['duration'] ) <= $limit - $cursor ? [ $camp, $promo_i + 1 ] : ( ( $promo_pool || $comm_pool ) ? self::pick_fitting( $promo_pool ?: $comm_pool, $promo_i, $limit - $cursor ) : null );
                    if ( $pick ) {
                        $added[] = $as_fill( $pick[0], $cursor, intval( $pick[0]['duration'] ) );
                        $cursor += intval( $pick[0]['duration'] ); $promo_i = $pick[1]; $since_promo = 0; $breaks++;
                    }
                }
            }
        }
        $all = array_merge( $keep, $added );

        // 2. B-roll in every empty stretch, and measure what's left empty.
        $layout = self::day_layout( $all, 0, $day_len );
        $holes  = [];
        $cursor = max( 0, min( $day_len, intval( $carry_end ) ) );
        foreach ( $layout as $L ) {
            if ( $L['start_ts'] > $cursor ) $holes[] = [ $cursor, $L['start_ts'] ];
            $cursor = max( $cursor, $L['end_ts'] );
        }
        if ( $cursor < $day_len ) $holes[] = [ $cursor, $day_len ];
        $pieces = 0; $broll_secs = 0; $empty = 0; $bi = 0; $full = false;
        $room   = self::MAX_DAY_ITEMS - count( $all );
        foreach ( $holes as $h ) {
            if ( ! $broll_on ) { $empty += $h[1] - $h[0]; continue; }
            for ( $t = $h[0]; $t < $h[1]; ) {
                if ( $pieces >= $room ) { $full = true; $empty += $h[1] - $t; break; }
                $b   = $broll[ $bi++ % count( $broll ) ];
                $len = min( intval( $b['duration'] ), $h[1] - $t );
                $all[] = $as_fill( $b, $t, $len, 'broll' );
                $t += $len; $pieces++; $broll_secs += $len;
            }
        }

        $notes = [];
        if ( $full ) $notes[] = sprintf( 'A day can hold at most %d items, so filling stopped there. Longer B-roll clips fill more time per item.', self::MAX_DAY_ITEMS );
        if ( ( $channel['interstitials_enable'] ?? 'no' ) !== 'yes' ) $notes[] = 'Breaks are turned off for this channel (Gaps and breaks on the Schedule screen), so none were added.';
        elseif ( ! $inter_on ) $notes[] = 'The Breaks list is empty, so no breaks were added.';
        if ( ( $channel['broll_enable'] ?? 'no' ) !== 'yes' ) $notes[] = 'Gap filling is set to "Leave off air" for this channel, so empty time stays off air.';
        elseif ( ! $broll_on ) $notes[] = 'The B-roll list is empty, so empty time stays off air.';

        list( $sorted ) = self::normalize_day_items( $all, $day_len );
        return [ 'items' => $sorted, 'breaks' => $breaks, 'broll' => $pieces, 'broll_secs' => $broll_secs, 'empty_secs' => $empty, 'notes' => $notes ];
    }

    /** Forgets a channel's saved checkpoints (used when the channel is deleted). */
    public static function forget_checkpoints( $channel_key ) {
        if ( function_exists( 'delete_transient' ) ) delete_transient( 'telemetry_ckpt_' . md5( 'k|' . $channel_key ) );
    }

    /** Start of today in the site timezone: where the published guide begins. */
    public static function guide_start( $now = null, ?DateTimeZone $tz = null ) {
        $tz = $tz ?: self::site_timezone();
        $d  = ( new DateTime( '@' . ( $now ?? time() ) ) )->setTimezone( $tz );
        $d->setTime( 0, 0, 0 );
        return $d->getTimestamp();
    }

    /**
     * The published guide window: from the start of today for `days` days (site time),
     * or until `days` days after the start date for a channel that hasn't started yet.
     * Returns [from, until].
     */
    public static function guide_window( array $channel, $now = null, ?DateTimeZone $tz = null ) {
        $tz   = $tz ?: self::site_timezone();
        $from = self::guide_start( $now, $tz );
        $days = max( 1, min( 366, intval( $channel['days'] ?? 7 ) ) );
        // A channel that hasn't started yet: still publish its first `days` days.
        $base = $from;
        try {
            $sd = new DateTime( ( $channel['start_date'] ?? '' ) . ' 00:00:00', $tz );
            if ( intval( $sd->format( 'Y' ) ) >= self::MIN_YEAR && $sd->getTimestamp() > $base ) $base = $sd->getTimestamp();
        } catch ( Exception $e ) {}
        $end = ( new DateTime( '@' . $base ) )->setTimezone( $tz );
        $end->modify( "+{$days} days" );
        return [ $from, $end->getTimestamp() ];
    }

    /** Now/next readout for the workspace header. Null if there is no channel. */
    public static function on_air( $channel, $now = null ) {
        if ( empty( $channel ) ) return null;
        $t     = $now ?? time();
        $sched = self::build_window( $channel, $t, $t + 2 * 86400 );
        $ev    = $sched['events'];
        if ( $t < $sched['start_ts'] ) {
            foreach ( $ev as $e ) { if ( $e['kind'] !== self::KIND_GAP ) return [ 'state' => 'before', 'now' => null, 'next' => $e, 'starts' => $sched['start_ts'] ]; }
            return [ 'state' => 'before', 'now' => null, 'next' => null, 'starts' => $sched['start_ts'] ];
        }
        $now_e = null; $next = null;
        foreach ( $ev as $e ) {
            if ( $now_e === null && $e['start_ts'] <= $t && $t < $e['end_ts'] ) { $now_e = $e; continue; }
            if ( $now_e !== null && $e['kind'] !== self::KIND_GAP && $e['start_ts'] >= $now_e['end_ts'] ) { $next = $e; break; }
        }
        if ( $now_e === null ) return [ 'state' => 'after', 'now' => null, 'next' => null, 'starts' => $sched['start_ts'] ];
        return [ 'state' => 'on', 'now' => $now_e, 'next' => $next, 'starts' => $sched['start_ts'] ];
    }

    /** Appends an event and returns the new cursor. */
    private static function push( array &$state, array $item, $kind, $start, $dur, $block, $source_index = null ) {
        $dur = max( 1, intval( $dur ) );
        $ev = $item;
        unset( $ev['time'], $ev['locked'] );
        $ev['kind']         = $kind;
        $ev['start_ts']     = $start;
        $ev['end_ts']       = $start + $dur;
        $ev['duration']     = $dur;
        $ev['full_duration'] = max( $dur, intval( $item['duration'] ?? 0 ) );   // the item's own length, before any cut
        $ev['block']        = $block;
        $ev['source_index'] = $source_index;
        $ev['truncated']    = false;
        $state['events'][]  = $ev;
        return $start + $dur;
    }

    /** Fills [from, to) with rotating B-roll, or a single gap event if there is none. */
    private static function fill( array &$state, array $broll, $from, $to, $block ) {
        if ( $to <= $from ) return;
        if ( empty( $broll ) ) {
            self::push( $state, [ 'title' => 'Off Air', 'desc' => '', 'url' => '', 'vod_source' => '', 'category' => 'gap' ], self::KIND_GAP, $from, $to - $from, $block );
            return;
        }
        $cursor = $from;
        while ( $cursor < $to ) {
            $b      = $broll[ $state['broll_i'] % count( $broll ) ];
            $len    = min( intval( $b['duration'] ), $to - $cursor );
            $cursor = self::push( $state, $b, self::KIND_BROLL, $cursor, $len, $block );
            if ( $len < intval( $b['duration'] ) ) $state['events'][ count( $state['events'] ) - 1 ]['truncated'] = true;
            $state['broll_i']++;
        }
    }

    /** Cuts the timeline back to $ts: later events are dropped, a straddling one is shortened. */
    private static function truncate_to( array &$state, $ts, array &$first_block ) {
        while ( ! empty( $state['events'] ) ) {
            $last = &$state['events'][ count( $state['events'] ) - 1 ];
            if ( $last['start_ts'] >= $ts ) {
                if ( $last['block'] === 0 && $last['source_index'] !== null && isset( $first_block['rows'][ $last['source_index'] ] ) ) {
                    $first_block['rows'][ $last['source_index'] ]['truncated'] = true;
                }
                unset( $last );
                array_pop( $state['events'] );
                continue;
            }
            if ( $last['end_ts'] > $ts ) {
                $last['end_ts']    = $ts;
                $last['duration']  = $ts - $last['start_ts'];
                $last['truncated'] = true;
                if ( $last['block'] === 0 && $last['source_index'] !== null && isset( $first_block['rows'][ $last['source_index'] ] ) ) {
                    $first_block['rows'][ $last['source_index'] ]['truncated'] = true;
                }
            }
            unset( $last );
            break;
        }
    }

    public static function fmt( $secs ) {
        $secs = max( 0, intval( $secs ) );
        return sprintf( '%02d:%02d:%02d', intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ), $secs % 60 );
    }
}
