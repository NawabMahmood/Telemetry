<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Preflight — checks that a stream URL will actually play, and how long it is.
 *
 * For HLS (.m3u8) it downloads the playlist, confirms it really is HLS, follows a
 * master playlist to every rendition, adds up each one's segment lengths and keeps
 * the shortest (the length MediaTailor plays), so the scheduled duration can be
 * compared with the real one. For MP4 / MOV files it
 * reads the length from the file's header (the "moov" box) with a few small ranged
 * requests, never downloading the video itself. Other files are only checked for
 * an answer and a media content type.
 *
 * Result: [ status => ok|warn|error, message, code, media_duration (seconds|null), kind ]
 */
class Telemetry_Preflight {

    const TOLERANCE_SECS = 2;
    const MAX_BYTES      = 1048576; // playlists only; never downloads video
    const CHUNK          = 65536;   // bytes per ranged read of an MP4 / MOV header
    const MAX_HOPS       = 12;      // ranged reads allowed while looking for the header

    /** Why the last mp4_duration() returned null: format|range|fragment|corrupt. */
    public static $mp4_why = '';

    /** The renditions of the master playlist being probed, e.g. ['1920x1080', '1280x720']. */
    private static $renditions = [];

    public static function probe( $url, $expected_secs = 0 ) {
        self::$renditions = [];
        $url = trim( (string) $url );
        if ( ! preg_match( '#^https?://#i', $url ) ) {
            return self::result( 'error', 'Not a web address. Stream URLs must start with http:// or https://.' );
        }
        $path = (string) parse_url( $url, PHP_URL_PATH );
        return stripos( $path, '.m3u8' ) !== false ? self::probe_hls( $url, intval( $expected_secs ) ) : self::probe_file( $url, intval( $expected_secs ) );
    }

    private static function probe_hls( $url, $expected ) {
        $res = self::fetch( $url );
        if ( is_string( $res ) ) return self::result( 'error', $res );
        if ( $res['code'] >= 400 ) return self::result( 'error', self::http_message( $res['code'] ), $res['code'] );

        $body = ltrim( $res['body'], "\xEF\xBB\xBF \t\r\n" );
        if ( strpos( $body, '#EXTM3U' ) !== 0 ) {
            return self::result( 'error', "This address doesn't return an HLS playlist.", $res['code'], null, 'other' );
        }

        $kind = 'hls';
        $note = '';
        if ( strpos( $body, '#EXT-X-STREAM-INF' ) !== false ) {
            // Master playlist: measure EVERY rendition and use the shortest. The renditions
            // of one asset can differ by a few seconds (uneven segmenting), and MediaTailor's
            // reported length matches the shortest one, so that is the length that airs.
            $kind = 'hls-master';
            $variants = [];
            $lines = preg_split( '/\r\n|\r|\n/', $body );
            foreach ( $lines as $i => $line ) {
                if ( strpos( $line, '#EXT-X-STREAM-INF' ) === 0 ) {
                    // What each rendition is: its picture size, or its bitrate when there's no picture.
                    if ( preg_match( '/RESOLUTION=(\d+x\d+)/i', $line, $rm ) ) self::$renditions[] = strtolower( $rm[1] );
                    elseif ( preg_match( '/[:,]BANDWIDTH=(\d+)/i', $line, $rm ) ) self::$renditions[] = round( intval( $rm[1] ) / 1000 ) . 'k audio';
                    for ( $j = $i + 1; $j < count( $lines ); $j++ ) {
                        $cand = trim( $lines[ $j ] );
                        if ( $cand !== '' && $cand[0] !== '#' ) { $variants[] = $cand; break; }
                    }
                }
            }
            if ( ! $variants ) return self::result( 'error', 'The master playlist lists no renditions.', $res['code'], null, $kind );
            $sums = [];
            $fail = '';
            foreach ( $variants as $v ) {
                $vres = self::fetch( self::resolve( $url, $v ) );
                if ( is_string( $vres ) ) { $fail = $vres; continue; }
                if ( $vres['code'] >= 400 ) { $fail = self::http_message( $vres['code'] ); continue; }
                $vb = ltrim( $vres['body'], "\xEF\xBB\xBF \t\r\n" );
                if ( ! preg_match_all( '/#EXTINF:\s*([\d.]+)/', $vb, $mm ) || empty( $mm[1] ) ) continue;
                $sums[] = array_sum( array_map( 'floatval', $mm[1] ) );
                $body   = $vb;   // any readable rendition serves the live-stream check below
            }
            if ( ! $sums ) {
                return self::result( 'error', 'The playlist loads, but none of its renditions can be read' . ( $fail !== '' ? ': ' . $fail : '.' ), $res['code'], null, $kind );
            }
            $media = (int) round( min( $sums ) );
            $note  = sprintf( ' (%d rendition%s', count( $variants ), count( $variants ) === 1 ? '' : 's' );
            if ( max( $sums ) - min( $sums ) >= 1 ) $note .= ', shortest ' . self::fmt( min( $sums ) ) . ', longest ' . self::fmt( max( $sums ) );
            if ( count( $sums ) < count( $variants ) ) $note .= sprintf( ', %d unreadable', count( $variants ) - count( $sums ) );
            $note .= ')';
        } else {
            if ( ! preg_match_all( '/#EXTINF:\s*([\d.]+)/', $body, $m ) || empty( $m[1] ) ) {
                return self::result( 'error', 'The playlist has no video segments.', $res['code'], null, $kind );
            }
            $media = (int) round( array_sum( array_map( 'floatval', $m[1] ) ) );
        }

        if ( strpos( $body, '#EXT-X-ENDLIST' ) === false ) {
            // Only the first MAX_BYTES of a playlist are read. A longer one arrives without
            // its end marker, which is not the same thing as a live stream.
            if ( strlen( $body ) >= self::MAX_BYTES - 16 ) {
                return self::result( 'warn', 'Plays, but the playlist is too long to measure here (over 1 MB), so its length wasn\'t checked.' . $note, $res['code'], null, $kind );
            }
            return self::result( 'warn', 'This is a live stream, so its length can\'t be checked.' . $note, $res['code'], null, $kind );
        }
        if ( $expected > 0 && abs( $media - $expected ) > self::TOLERANCE_SECS ) {
            $diff = $media - $expected;
            $msg  = sprintf( 'The video is %s, but the schedule says %s (%s %s).', self::fmt( $media ), self::fmt( $expected ), self::fmt( abs( $diff ) ), $diff > 0 ? 'longer' : 'shorter' );
            return self::result( 'warn', $msg . $note, $res['code'], $media, $kind );
        }
        $msg = $expected > 0 ? 'Plays. Length ' . self::fmt( $media ) . ' matches the schedule.' : 'Plays. Length ' . self::fmt( $media ) . '.';
        return self::result( 'ok', $msg . $note, $res['code'], $media, $kind );
    }

    private static function probe_file( $url, $expected = 0 ) {
        // A small ranged GET both proves the file answers and gives the start of an
        // MP4 / MOV header. (Many CDNs refuse HEAD, so it isn't used.)
        $res = self::fetch( $url, 'GET', [ 'Range' => 'bytes=0-' . ( self::CHUNK - 1 ) ], self::CHUNK );
        if ( is_string( $res ) ) return self::result( 'error', $res );
        if ( $res['code'] >= 400 ) return self::result( 'error', self::http_message( $res['code'] ), $res['code'] );

        $type = strtolower( trim( explode( ';', (string) $res['type'] )[0] ) );
        if ( $type !== '' && ! preg_match( '#^(video|audio)/|octet-stream|mpegurl|dash\+xml|quicktime#', $type ) ) {
            return self::result( 'warn', "The server says this is {$type}, not video.", $res['code'], null, 'file' );
        }

        $media = self::mp4_duration( $url, $res );
        if ( $media === null ) {
            $why = [
                'format'   => 'only HLS playlists and MP4 / MOV files can be measured.',
                'range'    => 'the server doesn\'t allow reading part of the file, and the length is stored after the video data.',
                'fragment' => 'it\'s a streaming (fragmented) MP4, which doesn\'t store its total length.',
                'corrupt'  => 'its MP4 header couldn\'t be found or read.',
            ][ self::$mp4_why ] ?? 'its MP4 header couldn\'t be read.';
            return self::result( 'ok', 'Reachable. Its length can\'t be read: ' . $why, $res['code'], null, 'file' );
        }
        if ( $expected > 0 && abs( $media - $expected ) > self::TOLERANCE_SECS ) {
            $diff = $media - $expected;
            return self::result( 'warn', sprintf( 'The video is %s, but the schedule says %s (%s %s).', self::fmt( $media ), self::fmt( $expected ), self::fmt( abs( $diff ) ), $diff > 0 ? 'longer' : 'shorter' ), $res['code'], $media, 'file' );
        }
        $msg = $expected > 0 ? 'Plays. Length ' . self::fmt( $media ) . ' matches the schedule.' : 'Plays. Length ' . self::fmt( $media ) . '.';
        return self::result( 'ok', $msg, $res['code'], $media, 'file' );
    }

    /**
     * Reads an MP4 / MOV file's length, in whole seconds, from its "moov" > "mvhd" box.
     * Walks the top-level boxes using their sizes; when the next box is past what has
     * been read (the video data usually comes first), asks for just that part with a
     * ranged request. Returns null when the length can't be read: not MP4/MOV, the
     * server ignores Range, a streaming-only (fragmented) file, or too many hops.
     *
     * @param array $first The response to the first ranged GET (bytes 0…CHUNK-1).
     */
    public static function mp4_duration( $url, array $first ) {
        $buf  = (string) $first['body'];
        $base = 0;                                   // file offset of $buf[0]
        self::$mp4_why = 'format';
        if ( strlen( $buf ) < 16 || ! in_array( substr( $buf, 4, 4 ), [ 'ftyp', 'moov', 'mdat', 'free', 'wide', 'skip', 'pnot' ], true ) ) return null;
        self::$mp4_why = 'corrupt';

        $have = function ( $off, $len ) use ( &$buf, &$base, $url ) {
            if ( $off >= $base && $off + $len <= $base + strlen( $buf ) ) return true;
            $r = self::fetch( $url, 'GET', [ 'Range' => 'bytes=' . $off . '-' . ( $off + self::CHUNK - 1 ) ], self::CHUNK );
            if ( is_string( $r ) || $r['code'] !== 206 ) { self::$mp4_why = 'range'; return false; }   // the server must honour Range here
            $buf  = (string) $r['body'];
            $base = $off;
            return strlen( $buf ) >= $len;
        };
        $u32 = function ( $off ) use ( &$buf, &$base ) { return unpack( 'N', substr( $buf, $off - $base, 4 ) )[1]; };
        $u64 = function ( $off ) use ( &$buf, &$base ) { return unpack( 'J', substr( $buf, $off - $base, 8 ) )[1]; };

        $off = 0;
        for ( $hop = 0; $hop < self::MAX_HOPS; $hop++ ) {
            if ( ! $have( $off, 16 ) ) return null;
            $size = $u32( $off );
            $type = substr( $buf, $off - $base + 4, 4 );
            $hdr  = 8;
            if ( $size === 1 ) { $size = $u64( $off + 8 ); $hdr = 16; }
            elseif ( $size === 0 ) return null;            // runs to the end of the file; nothing after it
            if ( $size < $hdr ) return null;               // corrupt

            if ( $type === 'moov' ) {
                // mvhd is normally the first child; look through the children to be safe.
                $end = $off + $size;
                $c   = $off + $hdr;
                while ( $c + 8 <= $end ) {
                    if ( ! $have( $c, 40 ) ) return null;
                    $csize = $u32( $c );
                    $ctype = substr( $buf, $c - $base + 4, 4 );
                    if ( $ctype === 'mvhd' ) {
                        $version = ord( $buf[ $c - $base + 8 ] );
                        if ( $version === 1 ) { $scale = $u32( $c + 28 ); $dur = $u64( $c + 32 ); }
                        else                  { $scale = $u32( $c + 20 ); $dur = $u32( $c + 24 ); if ( $dur === 0xFFFFFFFF ) return null; }
                        if ( $scale <= 0 || $dur <= 0 ) { self::$mp4_why = 'fragment'; return null; }   // fragmented / unknown length
                        return (int) round( $dur / $scale );
                    }
                    if ( $csize < 8 ) return null;
                    $c += $csize;
                }
                return null;
            }
            $off += $size;
        }
        return null;
    }

    /** Returns [code, body, type] or an error message string. */
    private static function fetch( $url, $method = 'GET', $headers = [], $limit = self::MAX_BYTES ) {
        $args = [
            'method'              => $method,
            'timeout'             => 8,
            'redirection'         => 3,
            'limit_response_size' => $limit,
            'headers'             => $headers,
            'user-agent'          => 'Telemetry pre-flight',
        ];
        // wp_safe_remote_request refuses private/internal addresses (SSRF protection);
        // files on this site itself are allowed.
        $own = function_exists( 'home_url' ) && parse_url( $url, PHP_URL_HOST ) === parse_url( home_url(), PHP_URL_HOST );
        $r   = $own ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
        if ( is_wp_error( $r ) ) {
            $msg = $r->get_error_message();
            if ( stripos( $msg, 'ssl' ) !== false || stripos( $msg, 'certificate' ) !== false ) return 'The server\'s security certificate isn\'t valid.';
            if ( stripos( $msg, 'timed out' ) !== false || stripos( $msg, 'timeout' ) !== false ) return 'The server didn\'t answer within 8 seconds.';
            if ( stripos( $msg, 'resolve' ) !== false ) return 'That server name doesn\'t exist.';
            if ( stripos( $msg, 'not allowed' ) !== false || stripos( $msg, 'valid url' ) !== false ) return 'This address can\'t be checked from WordPress (private or blocked address).';
            return 'Couldn\'t connect: ' . $msg;
        }
        return [
            'code' => (int) wp_remote_retrieve_response_code( $r ),
            'body' => (string) wp_remote_retrieve_body( $r ),
            'type' => (string) wp_remote_retrieve_header( $r, 'content-type' ),
        ];
    }

    public static function resolve( $base, $rel ) {
        if ( preg_match( '#^https?://#i', $rel ) ) return $rel;
        $p      = parse_url( $base );
        $origin = $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
        if ( strpos( $rel, '//' ) === 0 ) return $p['scheme'] . ':' . $rel;
        if ( strpos( $rel, '/' ) === 0 ) return $origin . $rel;
        $dir = preg_replace( '#/[^/]*$#', '/', $p['path'] ?? '/' );
        return $origin . $dir . $rel;
    }

    private static function http_message( $code ) {
        $names = [ 401 => 'needs a login', 403 => 'refused access', 404 => 'says the file doesn\'t exist', 410 => 'says the file was removed', 500 => 'had an internal error', 502 => 'had a gateway error', 503 => 'is unavailable', 504 => 'timed out upstream' ];
        return sprintf( 'The server %s (HTTP %d).', $names[ $code ] ?? 'returned an error', $code );
    }

    private static function fmt( $secs ) {
        $secs = max( 0, intval( $secs ) );
        return sprintf( '%02d:%02d:%02d', intdiv( $secs, 3600 ), intdiv( $secs % 3600, 60 ), $secs % 60 );
    }

    private static function result( $status, $message, $code = null, $media = null, $kind = null ) {
        // `renditions`: for an HLS master playlist, its renditions largest first (MediaTailor needs
        // every video in a channel to have the same set); ['single'] for a playlist with one; else [].
        $r = array_values( array_unique( self::$renditions ) );
        usort( $r, function ( $a, $b ) { return intval( explode( 'x', $b )[0] ) * intval( explode( 'x', $b . 'x1' )[1] ) <=> intval( explode( 'x', $a )[0] ) * intval( explode( 'x', $a . 'x1' )[1] ) ?: strcmp( $a, $b ); } );
        if ( ! $r && $kind === 'hls' && $status !== 'error' ) $r = [ 'single' ];
        return [ 'status' => $status, 'message' => $message, 'code' => $code, 'media_duration' => $media, 'kind' => $kind, 'renditions' => $r ];
    }
}
