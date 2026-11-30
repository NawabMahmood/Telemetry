<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Export — serves the channel feeds.
 *
 * Every feed URL carries the channel's feed token (Telemetry_MediaTailor::get_token),
 * so EPG apps, IPTV players and cron jobs can read it without logging in. A logged-in
 * administrator can also open any feed without the token. "Create new links" in the
 * workspace rotates the token, which stops every old link for that channel.
 *
 * Guide feeds (XMLTV, M3U8, CSV, printable) cover a rolling window: from the start of
 * today (site time) for the channel's "Days in guide". MediaTailor covers the next
 * "Schedule ahead" hours. Both come from Telemetry_Scheduler::build_window().
 */
class Telemetry_Export {

    const GUIDE_TYPES = [ 'xmltv', 'm3u8', 'csv', 'human', 'ics' ];
    const MT_TYPES    = [ 'mediatailor', 'mediatailor-json' ];

    public function __construct() {
        add_action( 'wp_ajax_telemetry_export', [ $this, 'handle_export' ] );
        add_action( 'wp_ajax_nopriv_telemetry_export', [ $this, 'handle_export' ] );
        add_action( 'admin_post_export_library_csv', [ $this, 'export_library_csv' ] );
    }

    /** Permanent feed link for a channel (contains the channel's secret token). */
    public static function feed_url( $channel_key, $type, $date = null ) {
        $args = [
            'action'  => 'telemetry_export',
            'type'    => $type,
            'channel' => rawurlencode( $channel_key ),
            'token'   => Telemetry_MediaTailor::get_token( $channel_key ),
        ];
        // A guide feed for one date only (the Day editor's "This day" exports).
        if ( $date !== null && in_array( $type, self::GUIDE_TYPES, true ) ) $args['date'] = $date;
        return add_query_arg( $args, admin_url( 'admin-ajax.php' ) );
    }

    /**
     * The escape character for fputcsv / fgetcsv: none, so quotes are doubled the way
     * spreadsheets expect (RFC 4180). PHP's default backslash wrote \" for a title such
     * as C:\"x", which spreadsheets read as a broken row. PHP before 7.4 needs a character.
     */
    public static function csv_escape() {
        return PHP_VERSION_ID >= 70400 ? '' : '\\';
    }

    /** Keeps spreadsheet apps from running a cell as a formula. */
    public static function csv_cell( $v ) {
        if ( is_string( $v ) && $v !== '' && strpos( "=+-@\t\r", $v[0] ) !== false ) return "'" . $v;
        return $v;
    }

    public function export_library_csv() {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized', 403 );
        check_admin_referer( 'telemetry_export_library' );
        if ( ob_get_level() ) @ob_clean();

        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="global-asset-library.csv"' );

        $output = fopen( 'php://output', 'w' );
        // The first five columns are unchanged from earlier versions; the rest follow
        // Telemetry_Admin::LIBRARY_CSV, so an exported library imports back complete.
        fputcsv( $output, [ 'Title', 'Duration (Sec)', 'Category', 'URL', 'Description', 'VOD source', 'Episode name', 'Season/episode', 'Rating', 'Year', 'Thumbnail URL', 'New', 'Live', 'Series', 'Rights start', 'Rights end', 'Max runs' ], ',', '"', self::csv_escape() );

        $library = get_option( 'xmltv_program_library', [] );
        foreach ( (array) $library as $asset ) {
            if ( ! is_array( $asset ) ) continue;
            $cells = [];
            foreach ( Telemetry_Admin::LIBRARY_CSV as $field ) {
                if ( $field === 'duration' ) $cells[] = intval( $asset['duration'] ?? 0 );
                elseif ( $field === 'category' ) $cells[] = (string) ( $asset['category'] ?? 'feature' );
                elseif ( $field === 'is_new' || $field === 'is_live' ) $cells[] = ! empty( $asset[ $field ] ) ? 'yes' : '';
                elseif ( $field === 'rights_runs' ) $cells[] = intval( $asset['rights_runs'] ?? 0 ) ?: '';
                else $cells[] = (string) ( $asset[ $field ] ?? '' );
            }
            fputcsv( $output, array_map( [ __CLASS__, 'csv_cell' ], $cells ), ',', '"', self::csv_escape() );
        }
        fclose( $output );
        exit;
    }

    public function handle_export() {
        if ( ob_get_level() ) @ob_clean();
        $channel_key = isset( $_GET['channel'] ) ? sanitize_title( wp_unslash( $_GET['channel'] ) ) : '';
        $type        = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'xmltv';
        $token       = isset( $_GET['token'] ) ? (string) wp_unslash( $_GET['token'] ) : '';

        $allowed = ( $channel_key !== '' && Telemetry_MediaTailor::token_matches( $channel_key, $token ) ) || current_user_can( 'manage_options' );
        if ( ! $allowed ) {
            wp_die( '<h2>Export Failed</h2><p>Unauthorized Feed Access. Use the current link from the channel\'s Export menu.</p>', 'Unauthorized', [ 'response' => 403 ] );
        }
        if ( ! in_array( $type, array_merge( self::GUIDE_TYPES, self::MT_TYPES ), true ) ) wp_die( 'Invalid export type.', '', [ 'response' => 400 ] );
        if ( $channel_key === '' ) wp_die( '<h2>Export Error</h2><p>Channel not found.</p>', '', [ 'response' => 404 ] );

        $channel = Telemetry_Scheduler::load_channel( $channel_key );
        if ( empty( $channel ) ) wp_die( '<h2>Export Failed</h2><p>Channel Schedule Not Found.</p>', '', [ 'response' => 404 ] );

        if ( in_array( $type, self::MT_TYPES, true ) ) {
            $this->output_mediatailor( $channel, $channel_key, $type === 'mediatailor-json' );
        }

        // ?date=Y-m-d: just that day (site time), including what's still playing at
        // midnight and an item that runs past the next one. Otherwise the guide window.
        $date  = isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '';
        $label = '';
        if ( $date !== '' ) {
            $d = DateTime::createFromFormat( '!Y-m-d', $date );
            if ( ! $d || $d->format( 'Y-m-d' ) !== $date || intval( $d->format( 'Y' ) ) < Telemetry_Scheduler::MIN_YEAR || intval( $d->format( 'Y' ) ) > 2100 ) {
                wp_die( 'Invalid date.', '', [ 'response' => 400 ] );
            }
            list( $from, $until ) = Telemetry_Scheduler::day_bounds( $date );
            $label = wp_date( 'l, F j, Y', $from );
        } else {
            list( $from, $until ) = Telemetry_Scheduler::guide_window( $channel );
        }
        $events = Telemetry_Scheduler::build_window( $channel, $from, $until )['events'];
        $suffix = $date !== '' ? '-' . $date : '';

        switch ( $type ) {
            case 'xmltv': $this->output_xmltv( $events, $channel, $suffix ); break;
            case 'm3u8':  $this->output_m3u8( $events, $suffix ); break;
            case 'csv':   $this->output_csv( $events, $suffix ); break;
            case 'human': $this->output_human( $events, $channel, $label ); break;
            case 'ics':
                header( 'Content-Type: text/calendar; charset=utf-8' );
                header( 'Content-Disposition: attachment; filename="schedule' . $suffix . '.ics"' );
                echo self::build_ics( $events, $channel ); exit;
        }
    }

    /**
     * Builds an M3U8 from scheduled events. Gaps (no URL) are skipped.
     * Note: this is a "list of programs" playlist for the in-app preview player and
     * simple IPTV apps, not a valid HLS media playlist. MediaTailor is the path for a
     * real linear channel.
     */
    public static function build_m3u8( array $events ) {
        $max_dur = 10;
        foreach ( $events as $e ) { if ( $e['duration'] > $max_dur ) $max_dur = (int) ceil( $e['duration'] ); }

        $out = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:{$max_dur}\n#EXT-X-MEDIA-SEQUENCE:0\n\n";
        foreach ( $events as $e ) {
            if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) continue;
            $url = ! empty( $e['url'] ) ? $e['url'] : ( $e['vod_source'] ?? '' );
            $url = preg_replace( '/[\r\n]+/', '', trim( (string) $url ) );
            if ( $url === '' ) continue;
            $title = preg_replace( '/[\r\n]+/', ' ', (string) $e['title'] );
            $out  .= '#EXTINF:' . number_format( floatval( $e['duration'] ), 3, '.', '' ) . ',' . $title . "\n" . $url . "\n\n";
        }
        return $out . "#EXT-X-ENDLIST\n";
    }

    /** Text for XML: escaped, and without the control characters XML 1.0 doesn't allow. */
    private static function x( $v ) {
        $v = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $v );
        return htmlspecialchars( (string) $v, ENT_XML1 | ENT_QUOTES );
    }

    /** A web address for a feed: http(s) as is, a site path made absolute, anything else ''. */
    private static function absolute_url( $u ) {
        $u = trim( (string) $u );
        if ( preg_match( '#^https?://#i', $u ) ) return $u;
        if ( $u !== '' && $u[0] === '/' && substr( $u, 0, 2 ) !== '//' && function_exists( 'home_url' ) ) return home_url( $u );
        return '';
    }

    /**
     * The XMLTV guide for a list of events. Off-air gaps are left out. Each programme
     * carries everything stored on its item, in the order the XMLTV DTD requires:
     * title, sub-title (episode name), desc, date (year), category, length, icon
     * (thumbnail), episode-num, new, rating. A live item also gets the category "Live";
     * XMLTV has no element of its own for that.
     */
    public static function build_xmltv( array $events, array $channel ) {
        $ch_id   = self::x( ( $channel['id'] ?? '' ) !== '' ? $channel['id'] : 'my.channel.tv' );
        $ch_name = self::x( ( $channel['name'] ?? '' ) !== '' ? $channel['name'] : 'Telemetry Channel' );

        $out  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $out .= '<tv generator-info-name="Telemetry EPG ' . self::x( defined( 'TELEMETRY_VERSION' ) ? TELEMETRY_VERSION : '' ) . '">' . "\n";
        $out .= '  <channel id="' . $ch_id . '"><display-name>' . $ch_name . '</display-name></channel>' . "\n";
        foreach ( $events as $e ) {
            if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) continue;
            $out .= '  <programme start="' . gmdate( 'YmdHis O', $e['start_ts'] ) . '" stop="' . gmdate( 'YmdHis O', $e['end_ts'] ) . '" channel="' . $ch_id . '">' . "\n";
            $out .= '    <title lang="en">' . self::x( $e['title'] ?? '' ) . '</title>' . "\n";
            if ( trim( (string) ( $e['sub_title'] ?? '' ) ) !== '' ) $out .= '    <sub-title lang="en">' . self::x( $e['sub_title'] ) . '</sub-title>' . "\n";
            if ( ! empty( $e['desc'] ) ) $out .= '    <desc lang="en">' . self::x( $e['desc'] ) . '</desc>' . "\n";
            // <date>: a year (or a fuller date), digits only.
            $date = preg_replace( '/\D/', '', (string) ( $e['date'] ?? '' ) );
            if ( in_array( strlen( $date ), [ 4, 6, 8 ], true ) ) $out .= '    <date>' . $date . '</date>' . "\n";
            $cat = (string) ( $e['category'] ?? '' );
            if ( $cat !== '' ) $out .= '    <category lang="en">' . self::x( ucfirst( $cat ) ) . '</category>' . "\n";
            if ( ! empty( $e['is_live'] ) && strtolower( $cat ) !== 'live' ) $out .= '    <category lang="en">Live</category>' . "\n";
            $out .= '    <length units="seconds">' . intval( $e['duration'] ?? ( $e['end_ts'] - $e['start_ts'] ) ) . '</length>' . "\n";
            $icon = self::absolute_url( $e['icon_url'] ?? '' );
            if ( $icon !== '' ) $out .= '    <icon src="' . self::x( $icon ) . '" />' . "\n";
            $ep = trim( (string) ( $e['episode_num'] ?? '' ) );
            if ( $ep !== '' ) {
                // S2E5 also goes out in the zero-based xmltv_ns form (season.episode.part) that guide apps sort by.
                if ( preg_match( '/^S(?:eason)?\s*(\d+)\s*[\s._x-]*E(?:p(?:isode)?)?\s*(\d+)$/i', $ep, $m ) && intval( $m[1] ) > 0 && intval( $m[2] ) > 0 ) {
                    $out .= '    <episode-num system="xmltv_ns">' . ( intval( $m[1] ) - 1 ) . '.' . ( intval( $m[2] ) - 1 ) . '.</episode-num>' . "\n";
                }
                $out .= '    <episode-num system="onscreen">' . self::x( $ep ) . '</episode-num>' . "\n";
            }
            if ( ! empty( $e['is_new'] ) ) $out .= '    <new />' . "\n";
            $rating = trim( (string) ( $e['rating'] ?? '' ) );
            if ( $rating !== '' ) {
                $system = preg_match( '/^TV-/i', $rating ) ? 'VCHIP' : ( in_array( strtoupper( $rating ), [ 'G', 'PG', 'PG-13', 'R', 'NC-17' ], true ) ? 'MPAA' : '' );
                $out   .= '    <rating' . ( $system !== '' ? ' system="' . $system . '"' : '' ) . '><value>' . self::x( $rating ) . '</value></rating>' . "\n";
            }
            $out .= '  </programme>' . "\n";
        }
        return $out . '</tv>';
    }

    /**
     * A calendar file (iCalendar) of the programs in a list of events: one entry per
     * program, in UTC so every calendar app places it correctly. Off-air time, B-roll,
     * ads and promos are left out.
     */
    public static function build_ics( array $events, array $channel ) {
        $esc  = function ( $v ) { return str_replace( [ '\\', ';', ',', "\r\n", "\n", "\r" ], [ '\\\\', '\;', '\\,', '\\n', '\\n', '' ], trim( (string) $v ) ); };
        $name = ( $channel['name'] ?? '' ) !== '' ? $channel['name'] : 'Telemetry Channel';
        $out  = [ 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Telemetry//Schedule//EN', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:' . $esc( $name ) ];
        foreach ( $events as $e ) {
            if ( ( $e['kind'] ?? '' ) !== Telemetry_Scheduler::KIND_PROGRAM || strtolower( (string) ( $e['category'] ?? '' ) ) === 'broll' ) continue;
            $title = (string) ( $e['title'] ?? '' ) . ( trim( (string) ( $e['sub_title'] ?? '' ) ) !== '' ? ': ' . $e['sub_title'] : '' );
            $out[] = 'BEGIN:VEVENT';
            $out[] = 'UID:' . md5( $name . '|' . $e['start_ts'] . '|' . $title ) . '@telemetry';
            $out[] = 'DTSTAMP:' . gmdate( 'Ymd\THis\Z', $e['start_ts'] );
            $out[] = 'DTSTART:' . gmdate( 'Ymd\THis\Z', $e['start_ts'] );
            $out[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', $e['end_ts'] );
            $out[] = 'SUMMARY:' . $esc( $title );
            $out[] = 'LOCATION:' . $esc( $name );
            if ( trim( (string) ( $e['desc'] ?? '' ) ) !== '' ) $out[] = 'DESCRIPTION:' . $esc( $e['desc'] );
            $out[] = 'END:VEVENT';
        }
        $out[] = 'END:VCALENDAR';
        // Lines longer than 75 bytes are folded, without splitting a multi-byte character.
        $folded = [];
        foreach ( $out as $line ) {
            while ( strlen( $line ) > 75 ) {
                $cut = 75;
                while ( $cut > 1 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) $cut--;
                $folded[] = substr( $line, 0, $cut );
                $line     = ' ' . substr( $line, $cut );
            }
            $folded[] = $line;
        }
        return implode( "\r\n", $folded ) . "\r\n";
    }

    private function output_xmltv( $events, $channel, $suffix = '' ) {
        header( 'Content-Type: text/xml; charset=utf-8' );
        header( 'Content-Disposition: inline; filename="epg' . $suffix . '.xml"' );
        echo self::build_xmltv( $events, $channel ); exit;
    }

    private function output_m3u8( $events, $suffix = '' ) {
        header( 'Content-Type: application/vnd.apple.mpegurl' );
        header( 'Content-Disposition: inline; filename="playlist' . $suffix . '.m3u8"' );
        echo self::build_m3u8( $events ); exit;
    }

    /**
     * The CSV rundown as rows (header first). The first seven columns are unchanged from
     * earlier versions (start in UTC); the site-time columns come after them, so a
     * spreadsheet or script that reads columns by position keeps working.
     */
    public static function csv_rows( array $events, ?DateTimeZone $tz = null ) {
        $tz    = $tz ?: Telemetry_Scheduler::site_timezone();
        $local = function ( $ts, $fmt ) use ( $tz ) { return ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( $fmt ); };
        $rows  = [ [ 'Start Date (UTC)', 'Start Time (UTC)', 'Duration (Sec)', 'Title', 'Category', 'Kind', 'URL/Source', 'Start Date (site time)', 'Start Time (site time)', 'End Time (site time)', 'Time Zone' ] ];
        foreach ( $events as $e ) {
            $rows[] = [
                gmdate( 'Y-m-d', $e['start_ts'] ), gmdate( 'H:i:s', $e['start_ts'] ), $e['duration'], $e['title'], $e['category'] ?? '', $e['kind'] ?? '',
                ( ! empty( $e['url'] ) ? $e['url'] : ( $e['vod_source'] ?? '' ) ),
                $local( $e['start_ts'], 'Y-m-d' ), $local( $e['start_ts'], 'H:i:s' ), $local( $e['end_ts'], 'H:i:s' ), $local( $e['start_ts'], 'T' ),
            ];
        }
        return $rows;
    }

    private function output_csv( $events, $suffix = '' ) {
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="rundown' . $suffix . '.csv"' );
        $output = fopen( 'php://output', 'w' );
        foreach ( self::csv_rows( $events ) as $i => $row ) {
            fputcsv( $output, $i === 0 ? $row : array_map( [ __CLASS__, 'csv_cell' ], $row ), ',', '"', self::csv_escape() );
        }
        fclose( $output ); exit;
    }

    private function output_mediatailor( $channel, $channel_key, $as_json ) {
        $plan = Telemetry_MediaTailor::build_plan( $channel, Telemetry_MediaTailor::get_settings( $channel_key ) );
        // The Health screen shows when the scheduled job last fetched this. A logged-in admin
        // downloading it from the Export menu isn't that job, so it isn't counted.
        if ( class_exists( 'Telemetry_Ops' ) && ! current_user_can( 'manage_options' ) ) Telemetry_Ops::note_mt_fetch( $channel_key, $plan );
        $file = Telemetry_MediaTailor::name( 'mediatailor-' . $channel_key );
        if ( $as_json ) {
            header( 'Content-Type: application/json; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $file . '.json"' );
            echo Telemetry_MediaTailor::render_json( $plan );
        } else {
            header( 'Content-Type: text/x-shellscript; charset=utf-8' );
            header( 'Content-Disposition: attachment; filename="' . $file . '.sh"' );
            echo Telemetry_MediaTailor::render_script( $plan );
        }
        exit;
    }

    private function output_human( $events, $channel, $label = '' ) {
        header( 'Content-Type: text/html; charset=utf-8' );
        echo self::build_human( $events, $channel, $label );
        exit;
    }

    /**
     * The printable schedule. Times are in the site's time zone, the same as every
     * screen in wp-admin, with UTC in small print beside them.
     */
    public static function build_human( array $events, array $channel, $label = '', ?DateTimeZone $tz = null ) {
        $tz      = $tz ?: Telemetry_Scheduler::site_timezone();
        $local   = function ( $ts, $fmt ) use ( $tz ) { return ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( $fmt ); };
        $tz_name = $events ? $local( $events[0]['start_ts'], 'T' ) : $tz->getName();
        ob_start();
        $ch_name = htmlspecialchars( ( $channel['name'] ?? '' ) !== '' ? $channel['name'] : 'Telemetry Channel', ENT_QUOTES );

        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $ch_name . ' - Broadcast Schedule</title>';
        echo '<style>
            body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; background: #f1f5f9; padding: 40px; color: #0f172a; }
            .container { max-width: 900px; margin: 0 auto; background: #fff; border-radius: 8px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); overflow: hidden; }
            .header { background: #1e293b; color: #fff; padding: 25px 30px; text-align: center; }
            .event { padding: 18px 30px; border-bottom: 1px solid #e2e8f0; display: flex; gap: 20px; align-items: center; transition: background 0.2s; }
            .event:hover { background: #f8fafc; }
            .event:last-child { border-bottom: none; }
            .time { font-weight: 700; color: #475569; width: 190px; flex-shrink: 0; font-size: 15px; }
            .time small { display: block; font-size: 11px; color: #94a3b8; font-weight: normal; margin-top: 2px; }
            @media print { body { background: #fff; padding: 0; } .container { box-shadow: none; } .event { break-inside: avoid; } }
            .details { flex-grow: 1; }
            .title { font-weight: 700; font-size: 17px; margin-bottom: 6px; color: #0f172a; }
            .cat { display: inline-block; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 700; background: #e0f2fe; color: #0369a1; text-transform: uppercase; letter-spacing: 0.5px; }
            .cat.promo { background: #fdf4ff; color: #a21caf; }
            .cat.commercial { background: #fefce8; color: #a16207; }
            .cat.b-roll, .cat.broll { background: #f1f5f9; color: #64748b; }
            .event.gap { background: #fafafa; color: #94a3b8; }
            .event.gap .title { color: #94a3b8; font-style: italic; }
            .cut { font-size: 11px; color: #b45309; margin-left: 8px; }
        </style>';
        echo '</head><body><div class="container">';
        echo '<div class="header"><h1 style="margin:0; font-size: 26px;">' . $ch_name . '</h1><p style="margin: 8px 0 0 0; color: #94a3b8; font-size: 15px;">' . ( $label !== '' ? htmlspecialchars( $label, ENT_QUOTES ) : 'Generated Broadcast Schedule Overview' ) . ' · times in ' . htmlspecialchars( $tz_name, ENT_QUOTES ) . ' (site time), UTC in small print</p></div>';

        if ( empty( $events ) ) {
            echo '<div style="padding: 40px; text-align: center; color: #64748b; font-size: 16px;">No scheduled events found for this channel.</div>';
        } else {
            foreach ( $events as $e ) {
                $time = $local( $e['start_ts'], 'D, M j · g:i:s A' );
                $utc  = gmdate( 'D H:i:s', $e['start_ts'] );
                $cat = htmlspecialchars( $e['category'] ?? 'feature', ENT_QUOTES );
                $title = htmlspecialchars( $e['title'], ENT_QUOTES );

                $dur_secs = intval( $e['duration'] );
                $h = floor( $dur_secs / 3600 ); $m = floor( ( $dur_secs % 3600 ) / 60 ); $s = $dur_secs % 60;
                $dur_str = sprintf( '%02d:%02d:%02d', $h, $m, $s );

                echo '<div class="event' . ( ( $e['kind'] ?? '' ) === 'gap' ? ' gap' : '' ) . '">';
                echo '<div class="time">' . htmlspecialchars( $time, ENT_QUOTES ) . '<small>' . htmlspecialchars( $local( $e['start_ts'], 'T' ) . ' · ' . $utc, ENT_QUOTES ) . ' UTC</small></div>';
                echo '<div class="details">';
                echo '<div class="title">' . $title . '</div>';
                echo '<div><span class="cat ' . strtolower( $cat ) . '">' . $cat . '</span> <span style="font-size: 13px; color: #64748b; margin-left: 12px; font-weight: 500;">' . $dur_str . '</span>' . ( ! empty( $e['truncated'] ) ? '<span class="cut">cut short</span>' : '' ) . '</div>';
                echo '</div></div>';
            }
        }

        echo '</div></body></html>';
        return ob_get_clean();
    }
}
