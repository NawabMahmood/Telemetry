<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_MediaTailor — turns a channel's schedule into an AWS Elemental
 * MediaTailor channel-assembly setup.
 *
 * Mapping (from the shared Telemetry_Scheduler timeline):
 *   stream host (https://cdn.example.com)   → Source location
 *   stream path (/show/index.m3u8)          → VOD source (HLS package, source group "hls")
 *   program / promo / B-roll event          → Program with an ABSOLUTE start time,
 *                                             so every item starts exactly when the guide says
 *   commercial event                        → Pre-roll ad break (offset 0) on the item that
 *                                             follows it; the commercial video is the break's slate
 *   off-air gap                             → nothing; MediaTailor plays the filler slate
 *   item cut short                          → ClipRange end offset
 *
 * The channel uses LINEAR playback (required for absolute start times), which
 * in turn requires a filler slate.
 *
 * Output is a bash script for the AWS CLI (so WordPress never stores AWS keys)
 * and the same plan as JSON.
 */
class Telemetry_MediaTailor {

    const OPTION         = 'telemetry_mediatailor';
    const SOURCE_GROUP   = 'hls';
    const LEAD_SECS      = 900;   // MediaTailor needs absolute starts ≥ 15 min ahead on a running channel
    const NAME_MAX       = 64;
    const MAX_PROGRAMS   = 2000;

    /* ------------------------------------------------------------------ *
     * Settings
     * ------------------------------------------------------------------ */

    public static function defaults( $channel_key ) {
        return [
            'channel_name'    => self::name( 'telemetry-' . $channel_key ),
            'region'          => 'us-east-1',
            'tier'            => 'BASIC',
            'slate_url'       => '',      // empty = first HLS item in B-roll
            'manifest_window' => 60,
            'ad_markup'       => 'DATERANGE',
            'max_programs'    => 400,
            'horizon_hours'   => 48,
        ];
    }

    public static function get_settings( $channel_key ) {
        $all = get_option( self::OPTION, [] );
        $s   = is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
        return self::sanitize( array_merge( self::defaults( $channel_key ), $s ), $channel_key );
    }

    public static function save_settings( $channel_key, array $raw ) {
        $all = get_option( self::OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        $all[ $channel_key ] = self::sanitize( array_merge( self::defaults( $channel_key ), $raw ), $channel_key );
        update_option( self::OPTION, $all, false );
        return $all[ $channel_key ];
    }

    public static function sanitize( array $s, $channel_key ) {
        $d = self::defaults( $channel_key );
        $region = strtolower( trim( (string) $s['region'] ) );
        return [
            'channel_name'    => self::name( (string) $s['channel_name'] ) ?: $d['channel_name'],
            'region'          => preg_match( '/^[a-z]{2}(-[a-z]+)+-\d$/', $region ) ? $region : $d['region'],
            'tier'            => in_array( $s['tier'], [ 'BASIC', 'STANDARD' ], true ) ? $s['tier'] : $d['tier'],
            'slate_url'       => trim( (string) filter_var( trim( (string) $s['slate_url'] ), FILTER_SANITIZE_URL ) ),
            'manifest_window' => max( 30, min( 3600, intval( $s['manifest_window'] ) ) ),
            'ad_markup'       => in_array( $s['ad_markup'], [ 'DATERANGE', 'SCTE35_ENHANCED' ], true ) ? $s['ad_markup'] : $d['ad_markup'],
            // Each program takes about 0.35 s to send, so 2000 keeps one run under about
            // 12 minutes, well inside the 6-hour schedule suggested in the workspace.
            'max_programs'    => max( 1, min( self::MAX_PROGRAMS, intval( $s['max_programs'] ) ) ),
            'horizon_hours'   => max( 6, min( 720, intval( $s['horizon_hours'] ) ) ),
        ];
    }

    const TOKEN_OPTION = 'telemetry_mediatailor_tokens';

    /** Secret for the channel's permanent script link (created on first use). */
    public static function get_token( $channel_key, $regenerate = false ) {
        $all = get_option( self::TOKEN_OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        if ( $regenerate || empty( $all[ $channel_key ] ) ) {
            $all[ $channel_key ] = bin2hex( random_bytes( 20 ) );
            update_option( self::TOKEN_OPTION, $all, false );
        }
        return $all[ $channel_key ];
    }

    public static function token_matches( $channel_key, $token ) {
        $all = get_option( self::TOKEN_OPTION, [] );
        return is_string( $token ) && $token !== '' && ! empty( $all[ $channel_key ] ) && hash_equals( (string) $all[ $channel_key ], $token );
    }

    /* ------------------------------------------------------------------ *
     * Plan
     * ------------------------------------------------------------------ */

    /**
     * @param array $channel  Channel from Telemetry_Scheduler::load_channel()
     * @param array $settings From get_settings()
     * @param int   $now      Unix time; only items starting at or after this are exported
     */
    public static function build_plan( array $channel, array $settings, $now = null ) {
        $now = $now ?? time();

        // Window: the next N hours, or the first N hours of a schedule that hasn't started yet.
        // The MediaTailor channel runs continuously, so this uses the same rolling window
        // as the guide feeds (Telemetry_Scheduler::build_window). The timeline is
        // deterministic from the start date, so each export lines up with the programs
        // already sent, and a saved checkpoint keeps the cost flat as the channel ages.
        $start_ts = $now;
        try {
            $start_ts = ( new DateTime( ( $channel['start_date'] ?? '' ) . ' ' . ( $channel['start_time'] ?? '00:00:00' ), Telemetry_Scheduler::site_timezone() ) )->getTimestamp();
        } catch ( Exception $e ) {}
        $now      = max( $now, $start_ts );
        $horizon  = $now + intval( $settings['horizon_hours'] ) * 3600;
        $schedule = Telemetry_Scheduler::build_window( $channel, $now, $horizon );
        $plan = [
            'generated_at'     => gmdate( 'c', $now ),
            'telemetry_channel'=> $channel['key'] ?? '',
            'settings'         => $settings,
            'source_locations' => [],
            'vod_sources'      => [],
            'channel'          => null,
            'programs'         => [],
            'errors'           => [],
            'warnings'         => [],
            'skipped'          => [],
            'window'           => [ 'from' => null, 'to' => null ],
        ];

        // Events still to come, in order.
        $events = array_values( array_filter( $schedule['events'], function ( $e ) use ( $now, $horizon ) { return $e['start_ts'] >= $now && $e['start_ts'] < $horizon; } ) );
        if ( empty( $events ) ) {
            $plan['errors'][] = 'Nothing is scheduled in the next ' . intval( $settings['horizon_hours'] ) . ' hours. Add items to the sequence, then export again.';
            return $plan;
        }

        // Filler slate.
        $slate_url = $settings['slate_url'];
        if ( $slate_url === '' ) {
            foreach ( $channel['broll'] ?? [] as $b ) {
                $u = self::item_url( $b );
                if ( self::is_hls( $u ) ) { $slate_url = $u; break; }
            }
        }
        if ( $slate_url === '' ) {
            $plan['errors'][] = 'MediaTailor needs a filler slate to play during gaps. Add an HLS video to B-roll, or set a slate URL in the MediaTailor settings.';
        } elseif ( self::item_url( [ 'url' => $slate_url ] ) === '' ) {
            // add_vod() needs a scheme and a host; without them the plan named a source location "://".
            $plan['errors'][] = 'The filler slate must be a full web address that starts with http:// or https://.';
        } elseif ( ! self::is_hls( $slate_url ) ) {
            $plan['errors'][] = 'The filler slate must be an HLS playlist (.m3u8).';
        } else {
            $slate = self::add_vod( $plan, $slate_url, 'slate' );
            $plan['channel'] = [
                'name'          => $settings['channel_name'],
                'playback_mode' => 'LINEAR',
                'tier'          => $settings['tier'],
                'filler_slate'  => [ 'SourceLocationName' => $slate['source_location'], 'VodSourceName' => $slate['name'] ],
                'outputs'       => [ [
                    'ManifestName'         => 'index',
                    'SourceGroup'          => self::SOURCE_GROUP,
                    'HlsPlaylistSettings'  => [ 'ManifestWindowSeconds' => $settings['manifest_window'], 'AdMarkupType' => [ $settings['ad_markup'] ] ],
                ] ],
            ];
        }

        // Programs.
        $pending_break = null;   // commercial waiting to attach to the next item
        $used_names    = [];
        $not_hls       = [];
        $count         = count( $events );
        for ( $i = 0; $i < $count; $i++ ) {
            $e    = $events[ $i ];
            $kind = $e['kind'] ?? 'program';
            if ( $kind === Telemetry_Scheduler::KIND_GAP ) { self::flush_break( $plan, $pending_break, $used_names ); continue; }

            $url = self::item_url( $e );
            if ( ! self::is_hls( $url ) ) {
                $not_hls[ $e['title'] ] = $url;
                $plan['skipped'][] = [ 'title' => $e['title'], 'start' => gmdate( 'c', $e['start_ts'] ), 'reason' => $url === '' ? 'no stream URL' : 'not an HLS playlist' ];
                self::flush_break( $plan, $pending_break, $used_names );
                continue;
            }
            $vod = self::add_vod( $plan, $url, $e['title'] );

            $is_ad = $kind === Telemetry_Scheduler::KIND_INTERSTITIAL && strtolower( $e['category'] ?? '' ) === 'commercial';
            $next  = $events[ $i + 1 ] ?? null;
            if ( $is_ad && $pending_break === null && $next && $next['start_ts'] === $e['end_ts'] && ( $next['kind'] ?? '' ) !== Telemetry_Scheduler::KIND_GAP && self::is_hls( self::item_url( $next ) ) ) {
                $pending_break = [ 'event' => $e, 'vod' => $vod ];
                continue;
            }

            $start = $pending_break ? $pending_break['event']['start_ts'] : $e['start_ts'];
            $prog  = [
                'name'                => self::program_name( $e['title'], $start, $used_names ),
                'title'               => $e['title'],
                'kind'                => $kind === Telemetry_Scheduler::KIND_INTERSTITIAL ? 'interstitial' : $kind,
                'start_ms'            => $start * 1000,
                'start_iso'           => gmdate( 'Y-m-d\TH:i:s\Z', $start ),
                'duration_ms'         => intval( $e['duration'] ) * 1000,
                'source_location'     => $vod['source_location'],
                'vod_source'          => $vod['name'],
                'clip_end_ms'         => ! empty( $e['truncated'] ) ? intval( $e['duration'] ) * 1000 : null,
                'ad_breaks'           => [],
            ];
            if ( $pending_break ) {
                $prog['ad_breaks'][] = [
                    'OffsetMillis'       => 0,
                    'MessageType'        => 'SPLICE_INSERT',
                    'Slate'              => [ 'SourceLocationName' => $pending_break['vod']['source_location'], 'VodSourceName' => $pending_break['vod']['name'] ],
                    'SpliceInsertMessage'=> [ 'AvailNum' => 0, 'AvailsExpected' => 0, 'SpliceEventId' => count( $plan['programs'] ) + 1, 'UniqueProgramId' => 0 ],
                ];
                $prog['ad_title']    = $pending_break['event']['title'];
                $prog['duration_ms'] += intval( $pending_break['event']['duration'] ) * 1000;
                $pending_break = null;
            }
            $plan['programs'][] = $prog;
        }
        self::flush_break( $plan, $pending_break, $used_names );

        foreach ( $not_hls as $title => $url ) {
            $plan['warnings'][] = $url === ''
                ? sprintf( '"%s" has no stream URL, so it\'s left out and the filler slate plays instead.', $title )
                : sprintf( '"%s" isn\'t an HLS playlist (.m3u8). MediaTailor only plays HLS or DASH, so the filler slate plays instead.', $title );
        }

        // Program quota.
        $max = intval( $settings['max_programs'] );
        if ( count( $plan['programs'] ) > $max ) {
            $total = count( $plan['programs'] );
            $plan['programs'] = array_slice( $plan['programs'], 0, $max );
            $last_end = end( $plan['programs'] );
            $plan['warnings'][] = sprintf( 'The schedule has %d programs, but a MediaTailor channel holds %d by default. This export stops at %s UTC; the next scheduled run adds the rest.', $total, $max, gmdate( 'M j, H:i', intdiv( $last_end['start_ms'], 1000 ) ) );
        }
        if ( empty( $plan['programs'] ) && empty( $plan['errors'] ) ) {
            $plan['errors'][] = 'None of the upcoming items has an HLS stream URL, so there is nothing to send to MediaTailor.';
        }

        // Drop VOD sources nothing uses (e.g. an ad that fell past the quota).
        $used = [];
        if ( $plan['channel'] ) $used[ $plan['channel']['filler_slate']['VodSourceName'] ] = true;
        foreach ( $plan['programs'] as $p ) {
            $used[ $p['vod_source'] ] = true;
            foreach ( $p['ad_breaks'] as $b ) $used[ $b['Slate']['VodSourceName'] ] = true;
        }
        $plan['vod_sources'] = array_values( array_filter( $plan['vod_sources'], function ( $v ) use ( $used ) { return isset( $used[ $v['name'] ] ); } ) );
        $used_sl = array_flip( array_column( $plan['vod_sources'], 'source_location' ) );
        $plan['source_locations'] = array_values( array_filter( $plan['source_locations'], function ( $s ) use ( $used_sl ) { return isset( $used_sl[ $s['name'] ] ); } ) );

        if ( ! empty( $plan['programs'] ) ) {
            $first = $plan['programs'][0];
            $last  = end( $plan['programs'] );
            $plan['window'] = [ 'from' => $first['start_iso'], 'to' => gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $last['start_ms'] + $last['duration_ms'], 1000 ) ) ];
            if ( intdiv( $first['start_ms'], 1000 ) < $now + self::LEAD_SECS ) {
                $plan['warnings'][] = 'MediaTailor won\'t add programs that start less than 15 minutes from now to a running channel. The script skips any that are too close when you run it.';
            }
        }
        return $plan;
    }

    /** A lone commercial that couldn't become a pre-roll is exported as its own program. */
    private static function flush_break( array &$plan, &$pending, array &$used_names ) {
        if ( ! $pending ) return;
        $e = $pending['event'];
        $plan['programs'][] = [
            'name' => self::program_name( $e['title'], $e['start_ts'], $used_names ), 'title' => $e['title'], 'kind' => 'interstitial',
            'start_ms' => $e['start_ts'] * 1000, 'start_iso' => gmdate( 'Y-m-d\TH:i:s\Z', $e['start_ts'] ), 'duration_ms' => intval( $e['duration'] ) * 1000,
            'source_location' => $pending['vod']['source_location'], 'vod_source' => $pending['vod']['name'],
            'clip_end_ms' => ! empty( $e['truncated'] ) ? intval( $e['duration'] ) * 1000 : null, 'ad_breaks' => [],
        ];
        $pending = null;
    }

    private static function add_vod( array &$plan, $url, $title ) {
        $p    = parse_url( $url );
        $base = strtolower( $p['scheme'] ) . '://' . strtolower( $p['host'] ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
        $path = ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );

        $sl_name = self::name( 'tm-' . preg_replace( '/[^a-z0-9]+/', '-', strtolower( $p['host'] . ( isset( $p['port'] ) ? '-' . $p['port'] : '' ) ) ) );
        // Two servers can share a name (http and https on one host, a.b.com and a-b.com, or
        // long names cut to 64 characters). The second one gets its own source location:
        // sharing the first one's would send its videos to the wrong server.
        if ( isset( $plan['source_locations'][ $sl_name ] ) && $plan['source_locations'][ $sl_name ]['base_url'] !== $base ) {
            $sl_name = self::name( substr( $sl_name, 0, self::NAME_MAX - 9 ) . '-' . substr( md5( $base ), 0, 8 ) );
        }
        if ( ! isset( $plan['source_locations'][ $sl_name ] ) ) $plan['source_locations'][ $sl_name ] = [ 'name' => $sl_name, 'base_url' => $base ];

        $key = $base . $path;
        foreach ( $plan['vod_sources'] as $v ) if ( $v['url'] === $key ) return $v;
        $vod = [
            'name'            => self::name( substr( self::slug( $title ), 0, 44 ) . '-' . substr( md5( $key ), 0, 8 ) ),
            'source_location' => $sl_name,
            'path'            => $path,
            'url'             => $key,
            'title'           => $title,
        ];
        $plan['vod_sources'][] = $vod;
        return $vod;
    }

    private static function program_name( $title, $start, array &$used ) {
        $base = self::name( substr( self::slug( $title ), 0, 36 ) . '-' . gmdate( 'Ymd\THis', $start ) );
        $name = $base; $n = 2;
        while ( isset( $used[ $name ] ) ) $name = self::name( $base . '-' . $n++ );
        $used[ $name ] = true;
        return $name;
    }

    public static function item_url( $item ) {
        $u = trim( (string) ( $item['url'] ?? '' ) );
        if ( $u === '' ) $u = trim( (string) ( $item['vod_source'] ?? '' ) );
        return preg_match( '#^https?://[^/\s]+#i', $u ) ? $u : '';
    }

    public static function is_hls( $url ) {
        return $url !== '' && stripos( (string) parse_url( $url, PHP_URL_PATH ), '.m3u8' ) !== false;
    }

    private static function slug( $s ) {
        $s = strtolower( (string) $s );
        $s = preg_replace( '/[^a-z0-9]+/', '-', $s );
        return trim( $s, '-' ) ?: 'item';
    }

    /** MediaTailor-safe resource name: letters, digits, hyphen, underscore. */
    public static function name( $s ) {
        $s = preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $s );
        return substr( trim( $s, '-' ), 0, self::NAME_MAX );
    }

    /* ------------------------------------------------------------------ *
     * Output
     * ------------------------------------------------------------------ */

    public static function render_json( array $plan ) {
        return json_encode( $plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    private static function sh( $s ) { return "'" . str_replace( "'", "'\\''", (string) $s ) . "'"; }
    private static function js( $v ) { return self::sh( json_encode( $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); }

    public static function render_script( array $plan ) {
        $s   = $plan['settings'];
        $ch  = $plan['channel'];
        $out = [];
        $out[] = '#!/usr/bin/env bash';
        $out[] = '# AWS Elemental MediaTailor setup for "' . str_replace( [ "\n", "\r" ], ' ', $plan['telemetry_channel'] ) . '", generated by Telemetry ' . ( defined( 'TELEMETRY_VERSION' ) ? TELEMETRY_VERSION : '' ) . ' at ' . $plan['generated_at'] . '.';
        $out[] = '#';
        $out[] = '# Creates (or reuses) the source locations, VOD sources and the LINEAR channel,';
        $out[] = '# then adds one program per scheduled item with an absolute start time.';
        if ( ! empty( $plan['programs'] ) ) $out[] = '# Programs: ' . count( $plan['programs'] ) . ', from ' . $plan['window']['from'] . ' to ' . $plan['window']['to'] . '.';
        $out[] = '#';
        $out[] = '# Usage:  bash ' . self::name( 'mediatailor-' . $plan['telemetry_channel'] ) . '.sh [--dry-run] [--prune] [--start] [--public]';
        $out[] = '#   --dry-run  print the AWS commands without running them';
        $out[] = '#   --prune    remove upcoming Telemetry programs that are no longer in the schedule';
        $out[] = '#   --start    start the channel when done (a running channel is billed)';
        $out[] = '#   --public   let anyone with the playback URL watch (sets the channel policy if';
        $out[] = '#              the channel has none; without a policy players get 403 Forbidden)';
        $out[] = '#';
        $out[] = '# Run it again any time (for example from cron) to keep the same channel and';
        $out[] = '# playback URL going: it only adds what is missing and removes programs that';
        $out[] = '# have aired. It remembers what it created in .telemetry-<channel>-programs next';
        $out[] = '# to this script, so always run it from the same folder.';
        $out[] = '# Needs the AWS CLI v2, signed in with permission to use MediaTailor.';
        $out[] = '# Security: this script runs AWS commands with whatever credentials it finds.';
        $out[] = '# Use an IAM user or role that can only manage MediaTailor (mediatailor:*),';
        $out[] = '# and read the script (or run it with --dry-run) before scheduling it.';
        $out[] = '# Set AWS_REGION or AWS_PROFILE to override the defaults below.';
        foreach ( $plan['warnings'] as $w ) $out[] = '# Note: ' . str_replace( [ "\n", "\r" ], ' ', $w );
        $out[] = '';
        $out[] = 'set -euo pipefail';
        $out[] = '';

        if ( ! empty( $plan['errors'] ) ) {
            $out[] = 'cat >&2 <<\'TELEMETRY_EOF\'';
            $out[] = 'This export can\'t be used yet:';
            foreach ( $plan['errors'] as $e ) $out[] = '  - ' . $e;
            $out[] = 'TELEMETRY_EOF';
            $out[] = 'exit 1';
            return implode( "\n", $out ) . "\n";
        }

        $out[] = 'REGION="${AWS_REGION:-' . $s['region'] . '}"';
        $out[] = 'CHANNEL=' . self::sh( $ch['name'] );
        $out[] = 'DRY=0; PRUNE=0; START=0; PUBLIC=0';
        $out[] = 'for arg in "$@"; do';
        $out[] = '  case "$arg" in';
        $out[] = '    --dry-run) DRY=1 ;;';
        $out[] = '    --prune) PRUNE=1 ;;';
        $out[] = '    --start) START=1 ;;';
        $out[] = '    --public) PUBLIC=1 ;;';
        $out[] = '    -h|--help) sed -n "2,/^$/p" "$0"; exit 0 ;;';
        $out[] = '    *) echo "Unknown option: $arg" >&2; exit 2 ;;';
        $out[] = '  esac';
        $out[] = 'done';
        $out[] = 'export AWS_RETRY_MODE=standard AWS_MAX_ATTEMPTS=10';
        $out[] = '';
        $out[] = 'mt() { if [ "$DRY" = 1 ]; then printf "aws mediatailor"; printf " %q" "$@"; printf "\n"; else aws mediatailor --region "$REGION" "$@" > /dev/null; fi; }';
        $out[] = 'has() { [ "$DRY" = 0 ] && aws mediatailor --region "$REGION" "$@" > /dev/null 2>&1; }';
        $out[] = 'step() { printf "\n== %s\n" "$1"; }';
        $out[] = 'NL=$\'\n\'';
        $out[] = 'listed() { case "$NL$2$NL" in *"$NL$1$NL"*) return 0 ;; esac; return 1; }   # is $1 a line of $2';
        $out[] = 'stamp() { date -u -d "@$1" +%Y%m%dT%H%M%S 2> /dev/null || date -u -r "$1" +%Y%m%dT%H%M%S; }   # GNU or BSD date';
        $out[] = 'ts_of() { local t="${1##*-}"; case "$t" in [0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]T[0-9][0-9][0-9][0-9][0-9][0-9]) printf "%s" "$t" ;; esac; }   # start time in a Telemetry program name';
        $out[] = 'STATE="${TELEMETRY_STATE_DIR:-$(cd "$(dirname "$0")" && pwd)}/.telemetry-$CHANNEL-programs"';
        $out[] = 'remember() { [ "$DRY" = 1 ] && return; touch "$STATE"; listed "$1" "$(cat "$STATE")" || printf "%s\n" "$1" >> "$STATE"; }';
        $out[] = '';
        $out[] = '# One run at a time: a scheduled run that starts while another is still going exits.';
        $out[] = 'LOCK="$STATE.lock"';
        $out[] = 'if [ "$DRY" = 0 ]; then';
        $out[] = '  [ -d "$LOCK" ] && [ -n "$(find "$LOCK" -maxdepth 0 -mmin +720 2> /dev/null)" ] && rmdir "$LOCK" 2> /dev/null   # left behind by a crashed run';
        $out[] = '  if ! mkdir "$LOCK" 2> /dev/null; then echo "Another run for $CHANNEL is still going; skipping this one." >&2; exit 0; fi';
        $out[] = '  trap \'rmdir "$LOCK" 2> /dev/null\' EXIT';
        $out[] = 'fi';
        $out[] = '';
        $out[] = 'if [ "$DRY" = 0 ]; then';
        $out[] = '  command -v aws > /dev/null || { echo "The AWS CLI isn\'t installed: https://aws.amazon.com/cli/" >&2; exit 1; }';
        $out[] = '  aws sts get-caller-identity > /dev/null || { echo "The AWS CLI isn\'t signed in. Run: aws configure" >&2; exit 1; }';
        $out[] = 'fi';
        $out[] = '';

        $out[] = 'step "Source locations"';
        foreach ( $plan['source_locations'] as $sl ) {
            $out[] = 'if has describe-source-location --source-location-name ' . self::sh( $sl['name'] ) . '; then echo "  exists  ' . $sl['name'] . '"; else';
            $out[] = '  mt create-source-location --source-location-name ' . self::sh( $sl['name'] ) . ' --http-configuration ' . self::js( [ 'BaseUrl' => $sl['base_url'] ] ) . ' && echo "  created ' . $sl['name'] . '"';
            $out[] = 'fi';
        }
        $out[] = '';

        $out[] = 'step "VOD sources"';
        foreach ( $plan['vod_sources'] as $v ) {
            $out[] = 'if has describe-vod-source --source-location-name ' . self::sh( $v['source_location'] ) . ' --vod-source-name ' . self::sh( $v['name'] ) . '; then echo "  exists  ' . $v['name'] . '"; else';
            $out[] = '  mt create-vod-source --source-location-name ' . self::sh( $v['source_location'] ) . ' --vod-source-name ' . self::sh( $v['name'] ) . ' --http-package-configurations ' . self::js( [ [ 'Path' => $v['path'], 'SourceGroup' => self::SOURCE_GROUP, 'Type' => 'HLS' ] ] ) . ' && echo "  created ' . $v['name'] . '"';
            $out[] = 'fi';
        }
        $out[] = '';

        $out[] = 'step "Channel"';
        $out[] = 'if has describe-channel --channel-name "$CHANNEL"; then';
        $out[] = '  echo "  exists  $CHANNEL"';
        $out[] = 'else';
        $out[] = '  mt create-channel --channel-name "$CHANNEL" --playback-mode LINEAR --tier ' . $ch['tier'] . ' --filler-slate ' . self::js( $ch['filler_slate'] ) . ' --outputs ' . self::js( $ch['outputs'] ) . ' && echo "  created $CHANNEL"';
        $out[] = 'fi';
        $out[] = '';

        $out[] = '# The channel policy decides who may fetch the stream. A new channel has none, and';
        $out[] = '# players then get 403 Forbidden. A policy that is already there is never changed.';
        $out[] = 'policy() { aws mediatailor --region "$REGION" get-channel-policy --channel-name "$CHANNEL" --query "Policy" --output text 2> /dev/null || true; }';
        $out[] = 'has_policy() { local p; p=$(policy); [ -n "$p" ] && [ "$p" != "None" ]; }';
        $out[] = 'if [ "$PUBLIC" = 1 ]; then';
        $out[] = '  step "Public playback"';
        $out[] = '  if [ "$DRY" = 1 ]; then';
        $out[] = '    echo "aws mediatailor put-channel-policy --channel-name $CHANNEL --policy <allow anyone mediatailor:GetManifest on this channel>"';
        $out[] = '  elif has_policy; then';
        $out[] = '    echo "  exists  the channel already has a policy; left as it is"';
        $out[] = '  else';
        $out[] = '    ARN=$(aws mediatailor --region "$REGION" describe-channel --channel-name "$CHANNEL" --query "Arn" --output text)';
        $out[] = '    POLICY=$(printf \'{"Version":"2012-10-17","Statement":[{"Sid":"AllowAnonymous","Effect":"Allow","Principal":"*","Action":"mediatailor:GetManifest","Resource":"%s"}]}\' "$ARN")';
        $out[] = '    mt put-channel-policy --channel-name "$CHANNEL" --policy "$POLICY" && echo "  set     anyone with the playback URL can watch"';
        $out[] = '  fi';
        $out[] = 'fi';
        $out[] = '';

        $out[] = 'step "Removing programs that have aired"';
        $out[] = 'CUTOFF=$(stamp $(( $(date +%s) - 3600 )))   # aired more than an hour ago';
        $out[] = 'REMOVED=0';
        $out[] = 'if [ -s "$STATE" ]; then';
        $out[] = '  KEEP=""';
        $out[] = '  while IFS= read -r name; do';
        $out[] = '    [ -z "$name" ] && continue';
        $out[] = '    ts=$(ts_of "$name")';
        $out[] = '    if [ -n "$ts" ] && [[ "$ts" < "$CUTOFF" ]]; then';
        $out[] = '      if [ "$DRY" = 1 ]; then mt delete-program --channel-name "$CHANNEL" --program-name "$name"; KEEP="$KEEP$name$NL"; continue; fi';
        $out[] = '      if err=$(aws mediatailor --region "$REGION" delete-program --channel-name "$CHANNEL" --program-name "$name" 2>&1 > /dev/null); then REMOVED=$((REMOVED+1));';
        $out[] = '      else case "$err" in *NotFound*) ;; *) echo "  couldn\'t remove $name: $err" >&2; KEEP="$KEEP$name$NL" ;; esac; fi';
        $out[] = '      sleep 0.35';
        $out[] = '    else';
        $out[] = '      KEEP="$KEEP$name$NL"';
        $out[] = '    fi';
        $out[] = '  done < "$STATE"';
        $out[] = '  [ "$DRY" = 1 ] || printf "%s" "$KEEP" > "$STATE"';
        $out[] = 'fi';
        $out[] = 'echo "  removed $REMOVED"';
        $out[] = '';
        $out[] = 'step "Programs"';
        $out[] = 'EXISTING=""';
        $out[] = 'if [ "$DRY" = 0 ]; then';
        $out[] = '  EXISTING=$(aws mediatailor --region "$REGION" get-channel-schedule --channel-name "$CHANNEL" --duration-minutes 43200 --query "ScheduleEntries[?ScheduleEntryType==\'PROGRAM\'].ProgramName" --output text 2> /dev/null | tr \'\t\' \'\n\' || true)';
        $out[] = 'fi';
        $out[] = 'EARLIEST=$(( ($(date +%s) + ' . self::LEAD_SECS . ') * 1000 ))';
        $out[] = 'PLANNED=""; ADDED=0; KEPT=0; SOON=0';
        $out[] = 'program() { # name start_ms schedule_json ad_breaks_json source_location vod_source';
        $out[] = '  local name="$1"';
        $out[] = '  PLANNED="$PLANNED$1$NL"';
        $out[] = '  if listed "$1" "$EXISTING"; then KEPT=$((KEPT+1)); remember "$name"; return; fi';
        $out[] = '  if [ "$2" -lt "$EARLIEST" ]; then SOON=$((SOON+1)); return; fi';
        $out[] = '  set -- "$@" --channel-name "$CHANNEL" --program-name "$1" --source-location-name "$5" --vod-source-name "$6" --schedule-configuration "$3"';
        $out[] = '  local ads="$4"; shift 6';
        $out[] = '  [ "$ads" = "[]" ] || set -- "$@" --ad-breaks "$ads"';
        $out[] = '  if [ "$DRY" = 1 ]; then mt create-program "$@"; ADDED=$((ADDED+1)); return; fi';
        $out[] = '  local err';
        $out[] = '  if err=$(aws mediatailor --region "$REGION" create-program "$@" 2>&1 > /dev/null); then';
        $out[] = '    ADDED=$((ADDED+1)); remember "$name"';
        $out[] = '  else';
        $out[] = '    case "$err" in';
        $out[] = '      *ConflictException*|*"already exists"*) KEPT=$((KEPT+1)); remember "$name" ;;';
        $out[] = '      *[Qq]uota*|*LimitExceeded*) echo "  The channel is full (programs per channel quota). Lower Schedule ahead or the program limit in Telemetry, or ask AWS for a higher quota." >&2; exit 1 ;;';
        $out[] = '      *) echo "  failed  $name: $err" >&2; exit 1 ;;';
        $out[] = '    esac';
        $out[] = '  fi';
        $out[] = '  sleep 0.35   # CreateProgram allows 3 calls a second';
        $out[] = '}';
        foreach ( $plan['programs'] as $p ) {
            $sched = [ 'Transition' => [ 'Type' => 'ABSOLUTE', 'RelativePosition' => 'AFTER_PROGRAM', 'ScheduledStartTimeMillis' => $p['start_ms'] ] ];
            if ( $p['clip_end_ms'] ) $sched['ClipRange'] = [ 'EndOffsetMillis' => $p['clip_end_ms'] ];
            $label = $p['start_iso'] . '  ' . str_replace( [ "\n", "\r" ], ' ', $p['title'] ) . ( ! empty( $p['ad_title'] ) ? '  (after ad: ' . str_replace( [ "\n", "\r" ], ' ', $p['ad_title'] ) . ')' : '' );
            $out[] = '# ' . $label;
            $out[] = 'program ' . self::sh( $p['name'] ) . ' ' . $p['start_ms'] . ' ' . self::js( $sched ) . ' ' . ( $p['ad_breaks'] ? self::js( $p['ad_breaks'] ) : "'[]'" ) . ' ' . self::sh( $p['source_location'] ) . ' ' . self::sh( $p['vod_source'] );
        }
        $out[] = 'echo "  added $ADDED, already there $KEPT, skipped $SOON that start in under 15 minutes"';
        $out[] = '';

        $last_start = end( $plan['programs'] );
        $out[] = 'if [ "$PRUNE" = 1 ] && [ -n "$EXISTING" ]; then';
        $out[] = '  step "Removing upcoming programs that are no longer in the schedule"';
        $out[] = '  FIRST="${EXISTING%%$NL*}"';
        $out[] = '  SOON_STAMP=$(stamp $(( $(date +%s) + ' . self::LEAD_SECS . ' )))';
        $out[] = '  WINDOW_END=' . gmdate( 'Ymd\THis', intdiv( $last_start['start_ms'], 1000 ) ) . '   # last program in this export';
        $out[] = '  while IFS= read -r name; do';
        $out[] = '    [ -z "$name" ] && continue';
        $out[] = '    [ "$name" = "$FIRST" ] && continue   # leave whatever is on air now';
        $out[] = '    ts=$(ts_of "$name"); [ -n "$ts" ] || continue   # not made by Telemetry';
        $out[] = '    [[ "$ts" < "$SOON_STAMP" ]] && continue   # too close to air to replace';
        $out[] = '    [[ "$ts" > "$WINDOW_END" ]] && continue   # beyond this export';
        $out[] = '    if ! listed "$name" "$PLANNED"; then mt delete-program --channel-name "$CHANNEL" --program-name "$name" && echo "  deleted $name"; [ "$DRY" = 1 ] || sleep 0.35; fi';
        $out[] = '  done <<< "$EXISTING"';
        $out[] = 'fi';
        $out[] = '';

        $out[] = 'if [ "$START" = 1 ]; then';
        $out[] = '  step "Starting channel"';
        $out[] = '  mt start-channel --channel-name "$CHANNEL" && echo "  started $CHANNEL"';
        $out[] = 'fi';
        $out[] = '';
        $out[] = 'if [ "$DRY" = 0 ]; then';
        $out[] = '  URL=$(aws mediatailor --region "$REGION" describe-channel --channel-name "$CHANNEL" --query "Outputs[0].PlaybackUrl" --output text)';
        $out[] = '  STATE=$(aws mediatailor --region "$REGION" describe-channel --channel-name "$CHANNEL" --query "ChannelState" --output text)';
        $out[] = '  printf "\nDone. Channel %s is %s.\nPlayback URL: %s\n" "$CHANNEL" "$STATE" "$URL"';
        $out[] = '  [ "$STATE" = "RUNNING" ] || echo "Start it with: aws mediatailor start-channel --region $REGION --channel-name $CHANNEL"';
        $out[] = '  has_policy || echo "The channel has no policy yet, so players get 403 Forbidden. Run this script once with --public to let anyone with the URL watch, or set your own policy in the AWS console."';
        $out[] = 'fi';
        return implode( "\n", $out ) . "\n";
    }
}
