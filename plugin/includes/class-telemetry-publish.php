<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Publish to an endpoint (optional): sends the channel's MediaTailor plan to an HTTPS
 * address you run yourself, for example an API in your own AWS account that keeps the
 * MediaTailor channel fed, so nobody has to run the setup script by hand.
 *
 * Off for a channel until an endpoint address is saved for it. Nothing else changes.
 *
 * The request:
 *   POST <endpoint>/v1/schedule
 *   x-telemetry-key: <key>
 *   content-type: application/json
 *   {"plan": <the plan, exactly as Export > MediaTailor plan (JSON) gives it>,
 *    "channel": "<Channel name in AWS>", "dry_run": true|false, "block_hours": <block length>}
 *
 * The answer is JSON. 200 with "dry_run": true is a check that changed nothing, 202 means
 * the schedule was accepted, and a 4xx with "ok": false and "errors": [...] is a refusal
 * that changed nothing. See docs/MediaTailor-Guide.md.
 *
 * The address and key are kept in their own option, apart from the MediaTailor settings.
 * Those settings are written into the plan, the script and the channel backup, and a key
 * must never travel in any of them.
 */
class Telemetry_Publish {

    const OPTION   = 'telemetry_publish';
    const PATH     = '/v1/schedule';
    const TIMEOUT  = 40;    // seconds: the endpoint may measure every video before it answers
    const KEY_MAX  = 512;
    const SHOW_MAX = 12;    // problems listed before "and N more"
    const TEXT_MAX = 300;   // characters kept of each line the endpoint sends back

    /* ------------------------------------------------------------------ *
     * Settings
     * ------------------------------------------------------------------ */

    public static function get_settings( $channel_key ) {
        $all = get_option( self::OPTION, [] );
        $s   = is_array( $all[ $channel_key ] ?? null ) ? $all[ $channel_key ] : [];
        $endpoint = self::clean_endpoint( $s['endpoint'] ?? '' );
        return [ 'endpoint' => is_string( $endpoint ) ? $endpoint : '', 'key' => self::clean_key( $s['key'] ?? '' ) ];
    }

    /**
     * Saves the address and key for one channel and returns a note for the user, or ''.
     *   - An empty key keeps the saved one, so the key never has to be shown again.
     *   - An empty address turns publishing off and forgets the key.
     *   - A key belongs to one address: a different server needs its key typed again.
     *   - An address that can't be used keeps the one in use.
     */
    public static function save_settings( $channel_key, array $raw ) {
        $old      = self::get_settings( $channel_key );
        $endpoint = self::clean_endpoint( $raw['endpoint'] ?? '' );
        $key      = self::clean_key( $raw['key'] ?? '' );
        $note     = '';
        if ( $endpoint === null ) {
            $endpoint = $old['endpoint'];
            $note     = 'The publish endpoint must be a web address that starts with https://, so ' . ( $old['endpoint'] !== '' ? 'the previous one was kept.' : 'it was left empty.' );
        }
        if ( $key === '' ) {
            $key = $old['key'];
            if ( $key !== '' && $endpoint !== '' && self::host( $endpoint ) !== self::host( $old['endpoint'] ) ) {
                $key  = '';
                $note = 'The publish endpoint moved to a different server, so its key was forgotten. Type the key for the new address.';
            }
        }
        if ( $endpoint === '' ) $key = '';
        $all = get_option( self::OPTION, [] );
        if ( ! is_array( $all ) ) $all = [];
        if ( $endpoint === '' ) unset( $all[ $channel_key ] );
        else $all[ $channel_key ] = [ 'endpoint' => $endpoint, 'key' => $key ];
        update_option( self::OPTION, $all, false );
        return $note;
    }

    /** Forgets a channel's address and key (the channel was deleted). */
    public static function forget( $channel_key ) {
        $all = get_option( self::OPTION, [] );
        if ( is_array( $all ) && isset( $all[ $channel_key ] ) ) { unset( $all[ $channel_key ] ); update_option( self::OPTION, $all, false ); }
    }

    /** What the screens may show. The key itself never leaves this class except in the request header. */
    public static function status( $channel_key ) {
        $s = self::get_settings( $channel_key );
        return [ 'endpoint' => $s['endpoint'], 'host' => self::host( $s['endpoint'] ), 'has_key' => $s['key'] !== '', 'ready' => $s['endpoint'] !== '' && $s['key'] !== '' ];
    }

    /**
     * The address without a trailing slash, query or "/v1/schedule". '' when empty, null when it can't be used.
     * It must be https. Plain http is allowed only for this computer, for testing an endpoint before it is deployed.
     */
    public static function clean_endpoint( $url ) {
        $url = trim( (string) $url );
        if ( $url === '' ) return '';
        if ( preg_match( '/[\x00-\x20\x7F]/', $url ) ) return null;
        $p = parse_url( $url );
        if ( ! is_array( $p ) || empty( $p['scheme'] ) || empty( $p['host'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) return null;
        $scheme = strtolower( $p['scheme'] );
        $host   = strtolower( $p['host'] );
        $local  = in_array( $host, [ 'localhost', '127.0.0.1', '[::1]' ], true );
        if ( $scheme !== 'https' && ! ( $scheme === 'http' && $local ) ) return null;
        if ( ! $local && ! preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host ) ) return null;
        $path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
        if ( substr( $path, -strlen( self::PATH ) ) === self::PATH ) $path = rtrim( substr( $path, 0, -strlen( self::PATH ) ), '/' );
        if ( preg_match( '#[^A-Za-z0-9._~/-]#', $path ) ) return null;
        return $scheme . '://' . $host . ( isset( $p['port'] ) ? ':' . intval( $p['port'] ) : '' ) . $path;
    }

    /** Visible ASCII only, so a key can never break out of its request header. */
    public static function clean_key( $key ) {
        return substr( preg_replace( '/[^\x21-\x7E]/', '', (string) $key ), 0, self::KEY_MAX );
    }

    public static function host( $endpoint ) {
        $h = $endpoint !== '' ? parse_url( (string) $endpoint, PHP_URL_HOST ) : '';
        return is_string( $h ) ? strtolower( $h ) : '';
    }

    /* ------------------------------------------------------------------ *
     * Sending
     * ------------------------------------------------------------------ */

    /** What is posted: the plan as exported, the AWS channel name it is for, and whether this is only a check. */
    public static function body( array $plan, array $channel, array $mt, $dry_run ) {
        return [
            'plan'        => $plan,
            'channel'     => (string) $mt['channel_name'],
            'dry_run'     => (bool) $dry_run,
            'block_hours' => floatval( $channel['block_duration_hours'] ?? 0 ),
        ];
    }

    /** Sends the channel as last saved. Returns what send_channel() returns. */
    public static function send( $channel_key, $dry_run, $now = null, $http = null ) {
        $channel = Telemetry_Scheduler::load_channel( $channel_key );
        if ( ! $channel ) return self::result( false, 0, (bool) $dry_run, 'That channel no longer exists' );
        return self::send_channel( $channel, $dry_run, $now, $http );
    }

    /**
     * Builds the plan for a loaded channel and posts it. Returns
     * {ok, code, dry_run, title, lines[], errors[], more, channel, programs}.
     * $http stands in for wp_remote_request in the tests.
     */
    public static function send_channel( array $channel, $dry_run, $now = null, $http = null ) {
        $dry_run     = (bool) $dry_run;
        $channel_key = (string) ( $channel['key'] ?? '' );
        $s = self::get_settings( $channel_key );
        if ( $s['endpoint'] === '' || $s['key'] === '' ) {
            return self::result( false, 0, $dry_run, 'Publishing to an endpoint isn\'t set up for this channel', [ 'Add the endpoint address and its key under Settings > AWS MediaTailor.' ] );
        }
        $mt   = Telemetry_MediaTailor::get_settings( $channel_key );
        $plan = Telemetry_MediaTailor::build_plan( $channel, $mt, $now );
        // The same rule as the script: a plan with errors is never sent.
        if ( ! empty( $plan['errors'] ) ) {
            return self::result( false, 0, $dry_run, 'Nothing was sent: the schedule isn\'t ready for MediaTailor', [], $plan['errors'] );
        }
        $json = json_encode( self::body( $plan, $channel, $mt, $dry_run ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( $json === false ) return self::result( false, 0, $dry_run, 'Nothing was sent: the schedule could not be written as JSON', [ json_last_error_msg() ] );

        $url  = $s['endpoint'] . self::PATH;
        $args = [
            'method'      => 'POST',
            'timeout'     => self::TIMEOUT,
            'redirection' => 0,   // the key is only ever sent to the address that was typed in
            'user-agent'  => 'Telemetry/' . ( defined( 'TELEMETRY_VERSION' ) ? TELEMETRY_VERSION : '' ),
            'headers'     => [ 'x-telemetry-key' => $s['key'], 'content-type' => 'application/json', 'accept' => 'application/json' ],
            'body'        => $json,
        ];
        $resp = $http ? call_user_func( $http, $url, $args ) : wp_remote_request( $url, $args );
        $r    = self::interpret( $resp, $dry_run );
        $r['channel']  = (string) $mt['channel_name'];
        $r['programs'] = count( $plan['programs'] );
        if ( ! $dry_run && class_exists( 'Telemetry_Ops' ) ) {
            Telemetry_Ops::log( $r['ok'] ? 'Published to MediaTailor' : 'Tried to publish to MediaTailor', $channel_key, $r['title'] . ' (' . self::host( $s['endpoint'] ) . ', channel ' . $mt['channel_name'] . ')' );
        }
        return $r;
    }

    /** Turns the endpoint's answer (or a failed request) into words for the Publish window. */
    public static function interpret( $resp, $dry_run ) {
        $dry_run = (bool) $dry_run;
        $unsure  = $dry_run ? 'A check never changes anything.' : 'It isn\'t known whether the schedule was accepted. Run Check to see what the endpoint has now.';
        if ( is_wp_error( $resp ) ) {
            return self::result( false, 0, $dry_run, 'The endpoint could not be reached', [ self::text( $resp->get_error_message() ), 'Check the endpoint address under Settings > AWS MediaTailor, and this computer\'s internet connection.', $unsure ] );
        }
        $code   = wp_remote_retrieve_response_code( $resp );
        $j      = json_decode( wp_remote_retrieve_body( $resp ), true );
        $j      = is_array( $j ) ? $j : [];
        $errors = self::strings( $j['errors'] ?? [] );
        $said_no = array_key_exists( 'ok', $j ) && $j['ok'] === false;   // an endpoint that follows the contract: a refusal changes nothing
        $nothing = $said_no || $dry_run ? 'Nothing was changed.' : '';

        if ( ( $code === 200 || $code === 202 ) && ! empty( $j['ok'] ) ) {
            $sum     = is_array( $j['summary'] ?? null ) ? $j['summary'] : [];
            $lines   = self::summary_lines( $sum, $j['rows'] ?? [] );
            $checked = ! empty( $j['dry_run'] );
            if ( $dry_run && $checked ) return self::result( true, $code, true, 'The check passed: nothing was changed', $lines );
            if ( $dry_run ) {   // asked for a check, and the endpoint didn't say it was one
                array_unshift( $lines, 'The endpoint did not confirm that this was only a check, so it may have published the schedule.' );
                return self::result( false, $code, true, 'The endpoint answered, but not as a check', $lines );
            }
            if ( $checked ) return self::result( false, $code, false, 'The endpoint only checked the schedule: nothing was published', array_merge( [ 'It is set to check only. Whoever runs the endpoint can turn publishing on.' ], $lines ) );
            $version = isset( $j['version'] ) && is_scalar( $j['version'] ) ? ' (version ' . self::text( $j['version'] ) . ')' : '';
            return self::result( true, $code, false, 'The endpoint accepted the schedule' . $version, $lines );
        }
        if ( $code === 401 || ( $code === 403 && ! $errors ) ) {
            return self::result( false, $code, $dry_run, 'The endpoint refused the key', array_filter( [ 'Check the key under Settings > AWS MediaTailor.', $nothing ] ) );
        }
        if ( $code === 404 && ! $errors ) {
            return self::result( false, $code, $dry_run, 'Nothing answers at that address', array_filter( [ 'Check the endpoint address under Settings > AWS MediaTailor.', $nothing ] ) );
        }
        if ( $code === 413 ) {
            return self::result( false, $code, $dry_run, 'The schedule is too large for the endpoint', array_filter( [ 'Lower Schedule ahead under Settings > AWS MediaTailor and try again.', $nothing ] ) );
        }
        if ( $code === 429 ) {
            return self::result( false, $code, $dry_run, 'The endpoint is busy', array_filter( [ 'Wait a minute and try again.', $nothing ] ) );
        }
        if ( $code >= 300 && $code < 400 ) {
            return self::result( false, $code, $dry_run, 'The endpoint address points somewhere else', array_filter( [ 'Telemetry does not follow a redirect with your key. Enter the final address under Settings > AWS MediaTailor.', $nothing ] ) );
        }
        if ( $code >= 400 && $code < 500 ) {
            if ( ! $errors && isset( $j['message'] ) && is_string( $j['message'] ) ) $errors = [ self::text( $j['message'] ) ];
            return self::result( false, $code, $dry_run, 'The endpoint refused the schedule (HTTP ' . $code . ')', array_filter( [ $nothing ] ), $errors );
        }
        if ( $code >= 500 ) {
            return self::result( false, $code, $dry_run, 'The endpoint had a problem (HTTP ' . $code . ')', [ $unsure ], $errors );
        }
        return self::result( false, $code, $dry_run, 'The address answered, but not like a publishing endpoint (HTTP ' . $code . ')', [ 'Check the endpoint address under Settings > AWS MediaTailor.', $unsure ], $errors );
    }

    /** Plain lines from the optional "summary" and "rows" in a good answer. Every field is optional. */
    public static function summary_lines( array $sum, $rows = [] ) {
        $n     = function ( $k ) use ( $sum ) { return isset( $sum[ $k ] ) && is_numeric( $sum[ $k ] ) ? intval( $sum[ $k ] ) : null; };
        $lines = [];
        $parts = [];
        if ( $n( 'will_create' ) !== null ) $parts[] = $n( 'will_create' ) . ' new';
        if ( $n( 'unchanged' ) !== null )   $parts[] = $n( 'unchanged' ) . ' already there';
        if ( $n( 'will_remove' ) !== null ) $parts[] = $n( 'will_remove' ) . ' to remove';
        if ( $parts ) $lines[] = 'Programs: ' . implode( ', ', $parts ) . '.';
        if ( $n( 'frozen' ) ) $lines[] = $n( 'frozen' ) . ( $n( 'frozen' ) === 1 ? ' program starts' : ' programs start' ) . ' too soon to change and ' . ( $n( 'frozen' ) === 1 ? 'was' : 'were' ) . ' left as ' . ( $n( 'frozen' ) === 1 ? 'it is.' : 'they are.' );
        $t = is_array( $sum['truncated'] ?? null ) ? $sum['truncated'] : [];
        if ( isset( $t['kept'], $t['dropped'] ) && intval( $t['dropped'] ) > 0 ) {
            $lines[] = 'Only the first ' . intval( $t['kept'] ) . ' programs fit the channel\'s limit. The ' . intval( $t['dropped'] ) . ' after ' . ( isset( $t['kept_until'] ) && is_scalar( $t['kept_until'] ) ? self::text( $t['kept_until'] ) : 'that' ) . ' were left out; publish again later to send them.';
        }
        foreach ( array_slice( self::strings( $sum['plan_warnings'] ?? [] ), 0, 3 ) as $w ) $lines[] = 'Note: ' . $w;
        $detail = self::warning_lines( $rows );
        if ( $detail ) $lines = array_merge( $lines, $detail );
        elseif ( $n( 'warnings' ) ) $lines[] = $n( 'warnings' ) . ( $n( 'warnings' ) === 1 ? ' warning' : ' warnings' ) . ' from the endpoint about single programs.';
        return $lines;
    }

    /** The three most common per-program warnings ("rows": [{"warnings": [...]}]), each with how many programs it applies to. */
    public static function warning_lines( $rows ) {
        $count = [];
        foreach ( is_array( $rows ) ? $rows : [] as $row ) {
            foreach ( self::strings( is_array( $row ) ? ( $row['warnings'] ?? [] ) : [] ) as $w ) $count[ $w ] = ( $count[ $w ] ?? 0 ) + 1;
        }
        arsort( $count );
        $lines = [];
        foreach ( array_slice( $count, 0, 3, true ) as $w => $c ) $lines[] = $c . ( $c === 1 ? ' program: ' : ' programs: ' ) . $w;
        if ( count( $count ) > 3 ) $lines[] = 'And ' . ( count( $count ) - 3 ) . ( count( $count ) === 4 ? ' other kind of warning.' : ' other kinds of warning.' );
        return $lines;
    }

    private static function result( $ok, $code, $dry_run, $title, array $lines = [], array $errors = [] ) {
        $errors = self::strings( $errors );
        return [
            'ok'      => (bool) $ok,
            'code'    => intval( $code ),
            'dry_run' => (bool) $dry_run,
            'title'   => (string) $title,
            'lines'   => array_values( array_filter( array_map( 'strval', $lines ), 'strlen' ) ),
            'errors'  => array_slice( $errors, 0, self::SHOW_MAX ),
            'more'    => max( 0, count( $errors ) - self::SHOW_MAX ),
        ];
    }

    /** A list of short plain-text lines from whatever the endpoint sent. */
    private static function strings( $list ) {
        $out = [];
        foreach ( is_array( $list ) ? $list : [ $list ] as $x ) {
            if ( is_scalar( $x ) && trim( (string) $x ) !== '' ) $out[] = self::text( $x );
        }
        return $out;
    }

    private static function text( $s ) {
        $s = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $s ) ) );
        return strlen( $s ) > self::TEXT_MAX ? substr( $s, 0, self::TEXT_MAX - 1 ) . '…' : $s;
    }

    /* ------------------------------------------------------------------ *
     * The Publish window's Check and Publish buttons
     * ------------------------------------------------------------------ */

    public static function handle_ajax() {
        check_ajax_referer( Telemetry_Easy::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        if ( session_status() === PHP_SESSION_ACTIVE ) session_write_close();
        if ( function_exists( 'set_time_limit' ) ) @set_time_limit( self::TIMEOUT + 20 );
        $key = isset( $_POST['channel'] ) ? sanitize_title( wp_unslash( $_POST['channel'] ) ) : '';
        $dry = ! isset( $_POST['dry_run'] ) || (string) wp_unslash( $_POST['dry_run'] ) !== '0';   // anything but an explicit 0 is only a check
        wp_send_json_success( self::send( $key, $dry ) );
    }
}
