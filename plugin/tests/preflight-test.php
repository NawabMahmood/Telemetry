<?php
/**
 * Pre-flight link checker tests. Run from the plugin folder:  php tests/preflight-test.php
 * HTTP is faked: each URL maps to a canned response.
 */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );

class WP_Error { private $m; function __construct( $c, $m ) { $this->m = $m; } function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function home_url() { return 'https://mysite.test'; }
$GLOBALS['calls'] = [];

// Minimal MP4 / MOV files, built box by box. The length lives in moov > mvhd.
function box( $type, $payload ) { return pack( 'N', 8 + strlen( $payload ) ) . $type . $payload; }
function mvhd0( $scale, $dur ) { return box( 'mvhd', "\0\0\0\0" . pack( 'NNNN', 0, 0, $scale, $dur ) . str_repeat( "\0", 80 ) ); }
function mvhd1( $scale, $dur ) { return box( 'mvhd', "\1\0\0\0" . pack( 'JJNJ', 0, 0, $scale, $dur ) . str_repeat( "\0", 80 ) ); }
$ftyp = box( 'ftyp', 'isom' . pack( 'N', 512 ) . 'isomiso2avc1mp41' );
$GLOBALS['mp4'] = [
    'front.mp4' => $ftyp . box( 'moov', mvhd0( 1000, 1800500 ) . box( 'trak', str_repeat( "\0", 64 ) ) ) . box( 'mdat', str_repeat( "\0", 1000 ) ),   // 1800.5 s → 1801
    'end.mp4'   => $ftyp . box( 'mdat', str_repeat( "\0", 200000 ) ) . box( 'moov', box( 'udta', str_repeat( "\0", 20 ) ) . mvhd0( 600, 600 * 1500 ) ), // moov after the video, mvhd not first
    'v1.mov'    => box( 'ftyp', 'qt  ' . pack( 'N', 0 ) . 'qt  ' ) . box( 'wide', '' ) . box( 'moov', mvhd1( 90000, 90000 * 7200 ) ),
    'frag.mp4'  => $ftyp . box( 'moov', mvhd0( 1000, 0 ) . box( 'mvex', str_repeat( "\0", 32 ) ) ),
];
// A 5 GB file: the video box uses a 64-bit size, and only the bytes around it exist.
$GLOBALS['big_moov_at'] = strlen( $ftyp ) + 5000000000;
$GLOBALS['big_head']    = $ftyp . pack( 'N', 1 ) . 'mdat' . pack( 'J', 5000000000 );
$GLOBALS['big_moov']    = box( 'moov', mvhd0( 25, 25 * 5400 ) );
function serve_mp4( $name, $args, $honour_range = true ) {
    $type = substr( $name, -4 ) === '.mov' ? 'video/quicktime' : 'video/mp4';
    $range = $honour_range && isset( $args['headers']['Range'] ) && preg_match( '/bytes=(\d+)-(\d+)/', $args['headers']['Range'], $m ) ? [ (int) $m[1], (int) $m[2] ] : null;
    if ( $name === 'big.mp4' ) {
        if ( ! $range ) return [ 'code' => 200, 'body' => $GLOBALS['big_head'], 'type' => $type ];
        $from = $range[0]; $len = $range[1] - $range[0] + 1;
        $body = $from >= $GLOBALS['big_moov_at'] ? substr( $GLOBALS['big_moov'], $from - $GLOBALS['big_moov_at'], $len ) : substr( str_pad( $GLOBALS['big_head'], $len + $from, "\0" ), $from, $len );
        return [ 'code' => 206, 'body' => $body, 'type' => $type ];
    }
    $data = $GLOBALS['mp4'][ $name ];
    if ( ! $range ) return [ 'code' => 200, 'body' => substr( $data, 0, $args['limit_response_size'] ?? strlen( $data ) ), 'type' => $type ];
    return [ 'code' => 206, 'body' => (string) substr( $data, $range[0], $range[1] - $range[0] + 1 ), 'type' => $type ];
}

function fake_http( $url, $args ) {
    $GLOBALS['calls'][] = ( $args['method'] ?? 'GET' ) . ' ' . $url . ( isset( $args['headers']['Range'] ) ? ' [range]' : '' );
    $seg = function ( $secs, $end = true ) { $b = "#EXTM3U\n#EXT-X-TARGETDURATION:10\n"; for ( $t = $secs; $t > 0; $t -= 10 ) $b .= '#EXTINF:' . min( 10, $t ) . ".000,\nseg.ts\n"; return $b . ( $end ? "#EXT-X-ENDLIST\n" : '' ); };
    $r = function ( $code, $body = '', $type = 'application/vnd.apple.mpegurl' ) { return [ 'code' => $code, 'body' => $body, 'type' => $type ]; };
    $method = $args['method'] ?? 'GET';
    if ( preg_match( '#^https://media\.test/(norange-)?([\w.]+)$#', $url, $m ) ) return serve_mp4( $m[2], $args, $m[1] === '' );
    switch ( $url ) {
        case 'https://cdn.test/good.m3u8':          return $r( 200, $seg( 1800 ) );
        case 'https://cdn.test/show/master.m3u8':   return $r( 200, "\xEF\xBB\xBF#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=3000000\n720p/index.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=800000\n/abs/360p.m3u8\n" );
        case 'https://cdn.test/show/720p/index.m3u8': return $r( 200, $seg( 1692 ) );
        case 'https://cdn.test/uneven/master.m3u8':  return $r( 200, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=273000\nuneven-0.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=718000\nuneven-1.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=9236000\nuneven-2.m3u8\n" );
        case 'https://cdn.test/uneven/uneven-0.m3u8': return $r( 200, $seg( 3539 ) );   // first rendition: one segment longer
        case 'https://cdn.test/uneven/uneven-1.m3u8': return $r( 200, $seg( 3535 ) );
        case 'https://cdn.test/uneven/uneven-2.m3u8': return $r( 200, $seg( 3539 ) );
        case 'https://cdn.test/even/master.m3u8':    return $r( 200, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\na.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=2\nb.m3u8\n" );
        case 'https://cdn.test/even/a.m3u8':         return $r( 200, $seg( 600 ) );
        case 'https://cdn.test/even/b.m3u8':         return $r( 200, $seg( 600 ) );
        case 'https://cdn.test/huge.m3u8':          return $r( 200, substr( "#EXTM3U\n" . str_repeat( "#EXTINF:2.0,\nsegment-000000.ts\n", 40000 ), 0, $args['limit_response_size'] ) );   // cut at 1 MB, as WordPress does
        case 'https://cdn.test/rend/master.m3u8':   return $r( 200, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=2800000,RESOLUTION=1280x720\nb.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=96000,CODECS=\"mp4a.40.2\"\nc.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=5000000,RESOLUTION=1920x1080\na.m3u8\n" );
        case 'https://cdn.test/rend/a.m3u8': case 'https://cdn.test/rend/b.m3u8': case 'https://cdn.test/rend/c.m3u8': return $r( 200, $seg( 600 ) );
        case 'https://cdn.test/live.m3u8':          return $r( 200, $seg( 30, false ) );
        case 'https://cdn.test/html.m3u8':          return $r( 200, '<html>Not found</html>', 'text/html' );
        case 'https://cdn.test/empty.m3u8':         return $r( 200, "#EXTM3U\n#EXT-X-ENDLIST\n" );
        case 'https://cdn.test/clip.mp4':           return $method === 'HEAD' ? $r( 405 ) : $r( 206, 'xx', 'video/mp4' );
        case 'https://cdn.test/page.mp4':           return $r( 200, '<html>', 'text/html; charset=utf-8' );
        case 'https://cdn.test/broken-master.m3u8': return $r( 200, "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\nmissing.m3u8\n" );
        case 'https://slow.test/a.m3u8':            return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 8001 milliseconds' );
        case 'https://badcert.test/a.m3u8':         return new WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem: self signed certificate' );
        case 'https://mysite.test/wp-content/x.m3u8': return $r( 200, $seg( 60 ) );
    }
    return $r( 404, 'nope', 'text/html' );
}
function wp_safe_remote_request( $url, $args ) { if ( strpos( $url, 'mysite.test' ) !== false ) return new WP_Error( 'x', 'should not use safe for own site' ); return fake_http( $url, $args ); }
function wp_remote_request( $url, $args ) { if ( strpos( $url, 'mysite.test' ) === false ) return new WP_Error( 'x', 'unsafe request to external host' ); return fake_http( $url, $args ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function wp_remote_retrieve_header( $r, $h ) { return $r['type']; }

require __DIR__ . '/../includes/class-telemetry-preflight.php';

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }
function pr( $url, $exp = 0 ) { $GLOBALS['calls'] = []; return Telemetry_Preflight::probe( $url, $exp ); }

$r = pr( 'https://cdn.test/good.m3u8', 1800 );
t( $r['status'] === 'ok' && $r['media_duration'] === 1800, 'good playlist ok', json_encode( $r ) );
$r = pr( 'https://cdn.test/good.m3u8', 1801 );
t( $r['status'] === 'ok', 'within 2s tolerance' );
$r = pr( 'https://cdn.test/good.m3u8', 1500 );
t( $r['status'] === 'warn' && $r['media_duration'] === 1800 && strpos( $r['message'], '00:05:00 longer' ) !== false, 'longer than scheduled', $r['message'] );

$r = pr( 'https://cdn.test/show/master.m3u8', 1800 );
t( $r['status'] === 'warn' && $r['media_duration'] === 1692 && $r['kind'] === 'hls-master', 'master → readable rendition, shorter', json_encode( $r ) );
t( strpos( $r['message'], '00:01:48 shorter' ) !== false && strpos( $r['message'], '2 renditions' ) !== false && strpos( $r['message'], '1 unreadable' ) !== false, 'master message', $r['message'] );
t( in_array( 'GET https://cdn.test/show/720p/index.m3u8', $GLOBALS['calls'], true ) && in_array( 'GET https://cdn.test/abs/360p.m3u8', $GLOBALS['calls'], true ), 'every variant resolved and fetched', json_encode( $GLOBALS['calls'] ) );

// Renditions of one asset that differ in length: the SHORTEST is the one that airs.
$r = pr( 'https://cdn.test/uneven/master.m3u8', 3539 );
t( $r['status'] === 'warn' && $r['media_duration'] === 3535, 'uneven renditions → shortest wins, 4 s flagged', json_encode( $r ) );
t( strpos( $r['message'], '3 renditions, shortest 00:58:55, longest 00:58:59' ) !== false, 'uneven message names shortest and longest', $r['message'] );
t( count( array_filter( $GLOBALS['calls'], function ( $c ) { return strpos( $c, 'uneven-' ) !== false; } ) ) === 3, 'all three renditions fetched', json_encode( $GLOBALS['calls'] ) );
$r = pr( 'https://cdn.test/uneven/master.m3u8', 3535 );
t( $r['status'] === 'ok' && $r['media_duration'] === 3535, 'scheduled at the shortest → ok', json_encode( $r ) );
$r = pr( 'https://cdn.test/even/master.m3u8', 600 );
t( $r['status'] === 'ok' && $r['media_duration'] === 600 && strpos( $r['message'], 'shortest' ) === false, 'equal renditions: no shortest/longest note', $r['message'] );

t( pr( 'https://cdn.test/live.m3u8', 1800 )['status'] === 'warn', 'live stream warns' );
$r = pr( 'https://cdn.test/html.m3u8' );
t( $r['status'] === 'error' && strpos( $r['message'], "doesn't return an HLS playlist" ) !== false, 'html posing as m3u8' );
t( pr( 'https://cdn.test/empty.m3u8' )['status'] === 'error', 'no segments' );
$r = pr( 'https://cdn.test/missing.m3u8' );
t( $r['status'] === 'error' && $r['code'] === 404 && strpos( $r['message'], 'HTTP 404' ) !== false, '404', $r['message'] );
$r = pr( 'https://cdn.test/broken-master.m3u8' );
t( $r['status'] === 'error' && strpos( $r['message'], 'none of its renditions can be read' ) !== false && strpos( $r['message'], 'HTTP 404' ) !== false, 'broken rendition', $r['message'] );

$r = pr( 'https://cdn.test/clip.mp4' );
t( $r['status'] === 'ok' && $r['media_duration'] === null && $GLOBALS['calls'] === [ 'GET https://cdn.test/clip.mp4 [range]' ], 'one ranged GET, no HEAD', json_encode( $GLOBALS['calls'] ) );
t( strpos( $r['message'], 'only HLS playlists and MP4 / MOV' ) !== false, 'unreadable file says why', $r['message'] );

// MP4 / MOV length from the file header.
$r = pr( 'https://media.test/front.mp4', 1801 );
t( $r['status'] === 'ok' && $r['media_duration'] === 1801 && count( $GLOBALS['calls'] ) === 1, 'moov at the front: one request', json_encode( [ $r, $GLOBALS['calls'] ] ) );
$r = pr( 'https://media.test/end.mp4', 1800 );
t( $r['status'] === 'warn' && $r['media_duration'] === 1500 && strpos( $r['message'], '00:05:00 shorter' ) !== false, 'moov after the video, mvhd not first child', json_encode( $r ) );
t( count( $GLOBALS['calls'] ) === 2 && strpos( $GLOBALS['calls'][1], '[range]' ) !== false, 'jumps over the video with one ranged read', json_encode( $GLOBALS['calls'] ) );
$r = pr( 'https://media.test/v1.mov' );
t( $r['status'] === 'ok' && $r['media_duration'] === 7200 && $r['kind'] === 'file', 'MOV with a version-1 header', json_encode( $r ) );
$r = pr( 'https://media.test/big.mp4', 5400 );
t( $r['status'] === 'ok' && $r['media_duration'] === 5400 && count( $GLOBALS['calls'] ) === 2, '5 GB file with a 64-bit box size', json_encode( [ $r, $GLOBALS['calls'] ] ) );
$r = pr( 'https://media.test/frag.mp4' );
t( $r['media_duration'] === null && strpos( $r['message'], 'fragmented' ) !== false, 'fragmented MP4 has no length', $r['message'] );
$r = pr( 'https://media.test/norange-end.mp4', 1500 );
t( $r['status'] === 'ok' && $r['media_duration'] === null && strpos( $r['message'], "doesn't allow reading part" ) !== false, 'server ignoring Range: reachable, length unknown', json_encode( $r ) );
$r = pr( 'https://media.test/norange-front.mp4', 1801 );
t( $r['media_duration'] === 1801, 'server ignoring Range still works when the header is at the front', json_encode( $r ) );
t( pr( 'https://cdn.test/page.mp4' )['status'] === 'warn', 'non-video content type warns' );

t( strpos( pr( 'https://slow.test/a.m3u8' )['message'], '8 seconds' ) !== false, 'timeout message' );
t( strpos( pr( 'https://badcert.test/a.m3u8' )['message'], 'certificate' ) !== false, 'certificate message' );
t( pr( 'ftp://x/a.m3u8' )['status'] === 'error' && pr( 'just a title' )['status'] === 'error', 'non-http rejected' );
t( pr( 'https://mysite.test/wp-content/x.m3u8', 60 )['status'] === 'ok', 'own site uses wp_remote_request, others the safe variant' );

t( Telemetry_Preflight::resolve( 'https://a.test/x/y/master.m3u8?t=1', 'v/i.m3u8' ) === 'https://a.test/x/y/v/i.m3u8', 'resolve relative' );
t( Telemetry_Preflight::resolve( 'https://a.test:8443/x/m.m3u8', '/abs.m3u8' ) === 'https://a.test:8443/abs.m3u8', 'resolve absolute path with port' );
t( Telemetry_Preflight::resolve( 'https://a.test/x/m.m3u8', '//cdn.b/z.m3u8' ) === 'https://cdn.b/z.m3u8', 'resolve protocol-relative' );

$huge = Telemetry_Preflight::probe( 'https://cdn.test/huge.m3u8', 3600 );
t( $huge['status'] === 'warn' && $huge['media_duration'] === null && strpos( $huge['message'], 'too long to measure' ) !== false && stripos( $huge['message'], 'live' ) === false, 'a playlist over 1 MB is reported as too long to measure, not as a live stream', json_encode( $huge ) );

$mr = Telemetry_Preflight::probe( 'https://cdn.test/rend/master.m3u8', 0 );
t( $mr['renditions'] === [ '1920x1080', '1280x720', '96k audio' ], 'a master playlist reports its renditions, largest first', json_encode( $mr['renditions'] ) );
t( Telemetry_Preflight::probe( 'https://cdn.test/good.m3u8', 0 )['renditions'] === [ 'single' ] && Telemetry_Preflight::probe( 'https://media.test/front.mp4', 0 )['renditions'] === [], 'a single playlist reports "single"; a file reports none' );
echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
