<?php
/**
 * Publish-to-an-endpoint tests. Run from the plugin folder:  php tests/publish-test.php
 * No WordPress, database or network: options are an array, and a stand-in records the
 * one request Telemetry would make and answers the way an endpoint would.
 */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function wp_date( $f, $ts = null, $tz = null ) { $d = new DateTime( '@' . ( $ts ?? time() ) ); $d->setTimezone( $tz ?: wp_timezone() ); return $d->format( $f ); }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
class WP_Error { private $m; public function __construct( $c = '', $m = '' ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? intval( $r['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
/** The real network call. No test may reach it: every send below passes its own stand-in. */
function wp_remote_request( $url, $args = [] ) { $GLOBALS['real_calls'][] = $url; return new WP_Error( 'x', 'the tests must not use the network' ); }
$GLOBALS['real_calls'] = [];
class Telemetry_Preflight { public static function probe( $url, $expected = 0 ) { return [ 'status' => 'ok', 'message' => 'Plays.' ]; } }
class Telemetry_Admin { const TEMPLATE_OPTION = 'telemetry_day_templates'; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-mediatailor.php';
require __DIR__ . '/../includes/class-telemetry-ops.php';
require __DIR__ . '/../includes/class-telemetry-publish.php';

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }
function item( $title, $mins, $url, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => $url ], $extra ); }

/** A stand-in endpoint: records each request and gives the next queued answer. */
class Fake_Endpoint {
    public $calls = [];
    public $next;
    public function __invoke( $url, $args ) { $this->calls[] = [ 'url' => $url, 'args' => $args ]; return $this->next; }
    public function last() { return end( $this->calls ); }
}
function answer( $code, $body ) { return [ 'response' => [ 'code' => $code ], 'body' => is_string( $body ) ? $body : json_encode( $body ), 'headers' => [] ]; }

$KEY     = 'k-SECRET-9f3c71d2a4';
$now     = ( new DateTime( '2026-11-01 12:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$channel = [
    'key' => 'demo', 'id' => 'demo.tv', 'name' => 'Demo', 'start_date' => '2026-11-02', 'start_time' => '00:00:00', 'days' => 1, 'block_duration_hours' => 4,
    'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 0, 'commercial_interval' => 0, 'custom_days' => [],
    'programs' => [ item( 'Morning Show', 30, 'https://cdn.example.com/shows/morning/index.m3u8' ), item( "Kids' Hour", 30, 'https://cdn.example.com/shows/kids.m3u8' ) ],
    'broll' => [ item( 'Loop', 5, 'https://cdn.example.com/slate/loop.m3u8', [ 'category' => 'broll' ] ) ],
    'interstitials' => [], 'fixed' => [],
];

/* ---- off until an endpoint is saved ---- */
$st = Telemetry_Publish::status( 'demo' );
t( $st['endpoint'] === '' && ! $st['has_key'] && ! $st['ready'], 'publishing to an endpoint is off for a channel until an address is saved' );
$ep = new Fake_Endpoint();
$r  = Telemetry_Publish::send_channel( $channel, true, $now, $ep );
t( ! $r['ok'] && count( $ep->calls ) === 0 && strpos( $r['lines'][0], 'Settings' ) !== false, 'with nothing set up, nothing is sent and the answer says where to set it up', json_encode( $r ) );

/* ---- the address ---- */
$ce = function ( $u ) { return Telemetry_Publish::clean_endpoint( $u ); };
t( $ce( '' ) === '' && $ce( '   ' ) === '', 'an empty address means off' );
t( $ce( 'https://abc123.execute-api.us-east-1.amazonaws.com' ) === 'https://abc123.execute-api.us-east-1.amazonaws.com', 'an https address is kept as typed' );
t( $ce( ' https://API.Example.com/ ' ) === 'https://api.example.com' && $ce( 'https://api.example.com/v1/schedule' ) === 'https://api.example.com' && $ce( 'https://api.example.com/prod/v1/schedule/' ) === 'https://api.example.com/prod', 'spaces, a trailing slash and a pasted /v1/schedule are removed; a stage path stays', json_encode( [ $ce( ' https://API.Example.com/ ' ), $ce( 'https://api.example.com/v1/schedule' ), $ce( 'https://api.example.com/prod/v1/schedule/' ) ] ) );
t( $ce( 'https://api.example.com:8443/x?key=abc#frag' ) === 'https://api.example.com:8443/x', 'a port is kept; a query and a fragment are dropped' );
t( $ce( 'http://api.example.com' ) === null && $ce( 'ftp://api.example.com' ) === null && $ce( 'javascript:alert(1)' ) === null && $ce( 'api.example.com' ) === null, 'anything but https is refused' );
t( $ce( 'http://127.0.0.1:8080' ) === 'http://127.0.0.1:8080' && $ce( 'http://localhost:3000/dev' ) === 'http://localhost:3000/dev', 'plain http is allowed only for this computer, for testing' );
t( $ce( 'https://user:pass@api.example.com' ) === null && $ce( "https://api.example.com/a\nb" ) === null && $ce( 'https://api.example.com/a b' ) === null && $ce( 'https://exa_mple.com' ) === null && $ce( 'https://api.example.com/<x>' ) === null, 'a login in the address, line breaks, spaces and odd characters are refused' );

/* ---- the key ---- */
t( Telemetry_Publish::clean_key( "  ab c\r\nX-Evil: 1\t" ) === 'abcX-Evil:1', 'a key keeps visible characters only, so it cannot add a header line' );
t( strlen( Telemetry_Publish::clean_key( str_repeat( 'k', 5000 ) ) ) === Telemetry_Publish::KEY_MAX, 'a key is capped in length' );

/* ---- saving ---- */
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://api.example.com/', 'key' => " $KEY \n" ] );
$s    = Telemetry_Publish::get_settings( 'demo' );
t( $note === '' && $s['endpoint'] === 'https://api.example.com' && $s['key'] === $KEY && Telemetry_Publish::status( 'demo' )['ready'], 'an address and key are saved for the channel' );
t( ! in_array( $KEY, Telemetry_Publish::status( 'demo' ), true ) && strpos( json_encode( Telemetry_Publish::status( 'demo' ) ), $KEY ) === false, 'what the screens are given never includes the key' );
t( Telemetry_Publish::status( 'other' )['endpoint'] === '', 'another channel is not affected' );
Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://api.example.com', 'key' => '' ] );
t( Telemetry_Publish::get_settings( 'demo' )['key'] === $KEY, 'saving with the key box empty keeps the saved key' );
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://api.example.com/prod', 'key' => '' ] );
t( $note === '' && Telemetry_Publish::get_settings( 'demo' )['key'] === $KEY && Telemetry_Publish::get_settings( 'demo' )['endpoint'] === 'https://api.example.com/prod', 'a new path on the same server keeps the key' );
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'http://api.example.com', 'key' => '' ] );
t( strpos( $note, 'https://' ) !== false && Telemetry_Publish::get_settings( 'demo' )['endpoint'] === 'https://api.example.com/prod' && Telemetry_Publish::get_settings( 'demo' )['key'] === $KEY, 'an address that cannot be used keeps the one in use, with a note', $note );
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://elsewhere.example.net', 'key' => '' ] );
t( strpos( $note, 'different server' ) !== false && Telemetry_Publish::get_settings( 'demo' )['key'] === '' && ! Telemetry_Publish::status( 'demo' )['ready'], 'a different server with no key typed forgets the old key, so it is never sent somewhere new', $note );
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://elsewhere.example.net', 'key' => 'new-key' ] );
t( $note === '' && Telemetry_Publish::get_settings( 'demo' )['key'] === 'new-key', 'a different server with its key typed is saved' );
Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => '', 'key' => 'ignored' ] );
t( Telemetry_Publish::get_settings( 'demo' ) === [ 'endpoint' => '', 'key' => '' ] && ! isset( $GLOBALS['opts'][ Telemetry_Publish::OPTION ]['demo'] ), 'emptying the address turns publishing off and forgets the key' );
$note = Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'not an address', 'key' => $KEY ] );
t( strpos( $note, 'left empty' ) !== false && ! Telemetry_Publish::status( 'demo' )['ready'], 'a bad first address saves nothing', $note );

/* ---- the key stays out of everything that is exported ---- */
Telemetry_Publish::save_settings( 'demo', [ 'endpoint' => 'https://api.example.com', 'key' => $KEY ] );
$mt   = Telemetry_MediaTailor::save_settings( 'demo', [ 'channel_name' => 'demo-test-channel' ] );
$plan = Telemetry_MediaTailor::build_plan( $channel, $mt, $now );
t( empty( $plan['errors'] ) && count( $plan['programs'] ) > 0, 'the sample channel gives a plan with programs', json_encode( $plan['errors'] ) );
t( strpos( Telemetry_MediaTailor::render_json( $plan ), $KEY ) === false && strpos( Telemetry_MediaTailor::render_json( $plan ), 'api.example.com' ) === false, 'the plan (JSON) holds neither the key nor the address' );
t( strpos( Telemetry_MediaTailor::render_script( $plan ), $KEY ) === false, 'the script does not hold the key' );
t( strpos( json_encode( $GLOBALS['opts'][ Telemetry_MediaTailor::OPTION ] ), $KEY ) === false, 'the MediaTailor settings do not hold the key' );
t( strpos( json_encode( Telemetry_Ops::backup_of( 'demo', $channel ) ), $KEY ) === false && strpos( json_encode( Telemetry_Ops::backup_of( 'demo', $channel ) ), 'api.example.com' ) === false, 'a channel backup holds neither the key nor the address' );

/* ---- the request ---- */
$ep->next = answer( 200, [ 'ok' => true, 'dry_run' => true, 'summary' => [ 'rows' => 96, 'will_create' => 96, 'will_remove' => 0, 'unchanged' => 0, 'frozen' => 0, 'warnings' => 0 ] ] );
$r    = Telemetry_Publish::send_channel( $channel, true, $now, $ep );
$call = $ep->last();
$a    = $call['args'];
$body = json_decode( $a['body'], true );
t( count( $ep->calls ) === 1 && $call['url'] === 'https://api.example.com/v1/schedule' && $a['method'] === 'POST', 'one POST goes to <address>/v1/schedule', $call['url'] );
t( $a['headers']['x-telemetry-key'] === $KEY && $a['headers']['content-type'] === 'application/json', 'the key goes in the x-telemetry-key header, with a JSON content type' );
t( $a['redirection'] === 0, 'a redirect is never followed, so the key only goes to the address that was typed' );
t( $a['timeout'] === Telemetry_Publish::TIMEOUT && $a['timeout'] >= 30, 'the request waits long enough for an endpoint that checks every video' );
t( is_array( $body ) && $body['channel'] === 'demo-test-channel' && $body['dry_run'] === true && $body['block_hours'] == 4, 'the body names the AWS channel, says it is only a check, and carries the block length', json_encode( array_diff_key( (array) $body, [ 'plan' => 1 ] ) ) );
t( $body['plan'] == json_decode( Telemetry_MediaTailor::render_json( $plan ), true ), 'the plan sent is exactly the plan Export > MediaTailor plan (JSON) gives' );
t( strpos( $a['body'], $KEY ) === false, 'the key is not in the body' );
t( $r['ok'] && $r['dry_run'] && $r['code'] === 200 && strpos( $r['title'], 'nothing was changed' ) !== false && $r['channel'] === 'demo-test-channel' && $r['programs'] === count( $plan['programs'] ), 'a passed check says nothing was changed', json_encode( $r ) );
t( $r['lines'][0] === 'Programs: 96 new, 0 already there, 0 to remove.', 'the summary is put in plain words', json_encode( $r['lines'] ) );
t( ( $GLOBALS['opts'][ Telemetry_Ops::LOG_OPTION ] ?? [] ) === [], 'a check is not written to the activity log' );

$ep->next = answer( 202, [ 'ok' => true, 'version' => 7, 'summary' => [ 'will_create' => 90, 'will_remove' => 2, 'unchanged' => 4, 'frozen' => 2, 'warnings' => 1, 'plan_warnings' => [ 'telemetry: one item has no stream link' ], 'truncated' => [ 'kept' => 380, 'dropped' => 25, 'kept_until' => '2026-11-04T06:00:00Z' ] ] ] );
$r    = Telemetry_Publish::send_channel( $channel, false, $now, $ep );
$body = json_decode( $ep->last()['args']['body'], true );
t( $body['dry_run'] === false, 'Publish sends dry_run false' );
t( $r['ok'] && ! $r['dry_run'] && $r['title'] === 'The endpoint accepted the schedule (version 7)', 'an accepted schedule says so, with its version', $r['title'] );
$all = implode( ' | ', $r['lines'] );
t( strpos( $all, '90 new, 4 already there, 2 to remove' ) !== false && strpos( $all, '2 programs start too soon to change' ) !== false && strpos( $all, 'first 380 programs' ) !== false && strpos( $all, 'The 25 after 2026-11-04T06:00:00Z were left out' ) !== false && strpos( $all, 'Note: telemetry: one item has no stream link' ) !== false && strpos( $all, '1 warning from' ) !== false, 'new, kept, removed, too-soon, left-out and warning counts are all reported', $all );
$log = $GLOBALS['opts'][ Telemetry_Ops::LOG_OPTION ] ?? [];
t( count( $log ) === 1 && $log[0]['action'] === 'Published to MediaTailor' && $log[0]['channel'] === 'demo' && strpos( $log[0]['detail'], 'api.example.com' ) !== false && strpos( $log[0]['detail'], 'demo-test-channel' ) !== false, 'a publish is written to the activity log with the server and the AWS channel', json_encode( $log ) );
t( strpos( json_encode( $log ), $KEY ) === false, 'the activity log never holds the key' );

/* ---- a plan with errors is never sent ---- */
$empty = array_merge( $channel, [ 'programs' => [], 'broll' => [] ] );
$n     = count( $ep->calls );
$r     = Telemetry_Publish::send_channel( $empty, false, $now, $ep );
t( ! $r['ok'] && count( $ep->calls ) === $n && count( $r['errors'] ) > 0 && strpos( $r['title'], 'Nothing was sent' ) === 0, 'a schedule that is not ready for MediaTailor is not sent, and the reasons are shown', json_encode( $r ) );

/* ---- refusals and failures ---- */
$in = function ( $resp, $dry ) { return Telemetry_Publish::interpret( $resp, $dry ); };
$many = []; for ( $i = 1; $i <= 30; $i++ ) $many[] = "row $i: video is shorter than its slot";
$r = $in( answer( 422, [ 'ok' => false, 'errors' => $many ] ), false );
t( ! $r['ok'] && $r['code'] === 422 && count( $r['errors'] ) === Telemetry_Publish::SHOW_MAX && $r['more'] === 30 - Telemetry_Publish::SHOW_MAX && $r['errors'][0] === $many[0] && in_array( 'Nothing was changed.', $r['lines'], true ), 'a refused schedule lists the endpoint\'s reasons, says how many more there are, and that nothing was changed', json_encode( $r ) );
$r = $in( answer( 401, [ 'message' => 'Unauthorized' ] ), true );
t( ! $r['ok'] && $r['title'] === 'The endpoint refused the key' && strpos( $r['lines'][0], 'key' ) !== false, 'a 401 is explained as a wrong key' );
$r = $in( answer( 403, [ 'message' => 'Forbidden' ] ), false );
t( $r['title'] === 'The endpoint refused the key' && ! in_array( 'Nothing was changed.', $r['lines'], true ), 'a bare 403 is explained as a wrong key, without claiming more than is known' );
$r = $in( answer( 403, [ 'ok' => false, 'errors' => [ "channel 'live-one' is not on this intake's allow-list" ] ] ), false );
t( strpos( $r['title'], 'refused the schedule' ) !== false && strpos( $r['errors'][0], 'allow-list' ) !== false && in_array( 'Nothing was changed.', $r['lines'], true ), 'a 403 with the endpoint\'s own reason shows that reason', json_encode( $r ) );
$r = $in( answer( 409, [ 'ok' => false, 'errors' => [ "channel 'demo-test-channel' is STOPPED (must be RUNNING)" ] ] ), false );
t( $r['code'] === 409 && strpos( $r['errors'][0], 'STOPPED' ) !== false, 'a stopped channel is reported in the endpoint\'s words' );
$r = $in( answer( 404, [ 'message' => 'Not Found' ] ), true );
t( $r['title'] === 'Nothing answers at that address', 'a 404 points at the address' );
$r = $in( answer( 429, '' ), true );
t( $r['title'] === 'The endpoint is busy', 'a 429 says to wait' );
$r = $in( answer( 413, '' ), false );
t( strpos( $r['lines'][0], 'Schedule ahead' ) !== false, 'a 413 says how to send less' );
$r = $in( answer( 301, '' ), false );
t( strpos( $r['title'], 'points somewhere else' ) !== false, 'a redirect is reported, not followed' );
$r = $in( answer( 502, '<html>Bad Gateway</html>' ), false );
t( ! $r['ok'] && strpos( $r['lines'][0], 'isn\'t known whether' ) !== false, 'a server error during a publish does not claim to know the outcome', json_encode( $r ) );
$r = $in( answer( 502, '' ), true );
t( $r['lines'][0] === 'A check never changes anything.', 'a server error during a check is harmless, and says so' );
$r = $in( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), false );
t( ! $r['ok'] && $r['code'] === 0 && $r['title'] === 'The endpoint could not be reached' && strpos( $r['lines'][0], 'timed out' ) !== false && strpos( end( $r['lines'] ), 'isn\'t known whether' ) !== false, 'a failed or timed-out publish says the outcome is not known', json_encode( $r ) );
$r = $in( answer( 200, '<html><body>Welcome to nginx</body></html>' ), true );
t( ! $r['ok'] && strpos( $r['title'], 'not like a publishing endpoint' ) !== false, 'a web page at the address is not mistaken for an endpoint' );
$r = $in( answer( 202, [ 'ok' => true, 'version' => 3 ] ), true );
t( ! $r['ok'] && strpos( $r['lines'][0], 'may have published' ) !== false, 'if a check is answered as a publish, the user is told it may have published' );
$r = $in( answer( 200, [ 'ok' => true, 'dry_run' => true ] ), false );
t( ! $r['ok'] && strpos( $r['title'], 'nothing was published' ) !== false, 'if a publish is answered as a check, the user is told nothing was published' );
$r = $in( answer( 422, [ 'ok' => false, 'errors' => [ '<script>alert(1)</script><b>bad</b> row', str_repeat( 'x', 2000 ), [ 'not' => 'text' ], '' ] ] ), true );
t( $r['errors'][0] === 'alert(1)bad row' && strlen( $r['errors'][1] ) <= Telemetry_Publish::TEXT_MAX + 3 && count( $r['errors'] ) === 2, 'text from the endpoint is stripped of tags, cut to length, and anything that is not text is dropped', json_encode( $r['errors'] ) );
$rows = [ [ 'warnings' => [ 'trimmed: plays first 97s of a 1079s video' ] ], [ 'warnings' => [ 'trimmed: plays first 97s of a 1079s video', '<b>new</b> video source' ] ], [ 'warnings' => [] ], 'odd', [ 'warnings' => [ 'c' ] ], [ 'warnings' => [ 'd' ] ], [ 'warnings' => [ 'e' ] ] ];
$r = $in( answer( 200, [ 'ok' => true, 'dry_run' => true, 'summary' => [ 'warnings' => 6 ], 'rows' => $rows ] ), true );
t( $r['ok'] && $r['lines'][0] === '2 programs: trimmed: plays first 97s of a 1079s video' && $r['lines'][1] === '1 program: new video source' && end( $r['lines'] ) === 'And 2 other kinds of warning.' && count( $r['lines'] ) === 4, 'per-program warnings are grouped, the most common first, instead of a bare count', json_encode( $r['lines'] ) );
t( Telemetry_Publish::summary_lines( [] ) === [] && Telemetry_Publish::summary_lines( [ 'will_create' => 'many', 'truncated' => null, 'plan_warnings' => 'x' ] ) === [ 'Note: x' ], 'an endpoint that sends no summary, or an odd one, is fine' );

/* ---- deleting a channel ---- */
Telemetry_Publish::forget( 'demo' );
t( ! Telemetry_Publish::status( 'demo' )['ready'] && ! isset( $GLOBALS['opts'][ Telemetry_Publish::OPTION ]['demo'] ), 'deleting a channel forgets its address and key' );

t( $GLOBALS['real_calls'] === [], 'no test touched the network', json_encode( $GLOBALS['real_calls'] ) );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
