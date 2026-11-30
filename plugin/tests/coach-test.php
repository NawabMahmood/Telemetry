<?php
/** Next-step tips tests. Run from the plugin folder:  php tests/coach-test.php */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
define( 'ARRAY_A', 'ARRAY_A' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
$GLOBALS['opts'] = []; $GLOBALS['meta'] = []; $GLOBALS['channels'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function get_transient( $k ) { return false; } function set_transient( $k, $v, $t = 0 ) { return true; }
function get_current_user_id() { return 1; }
function get_user_meta( $u, $k, $single = false ) { return $GLOBALS['meta'][ $k ] ?? ''; }
function update_user_meta( $u, $k, $v ) { $GLOBALS['meta'][ $k ] = $v; return true; }
function current_user_can( $c ) { return true; }
function admin_url( $p = '' ) { return 'http://x/wp-admin/' . $p; }
function add_query_arg( $a, $b = null, $c = null ) { if ( is_array( $a ) ) { $url = $b; $args = $a; } else { $url = $c; $args = [ $a => $b ]; } foreach ( $args as $k => $v ) $url .= ( strpos( $url, '?' ) === false ? '?' : '&' ) . $k . '=' . rawurlencode( $v ); return $url; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); } function esc_url( $s ) { return $s; }
function wp_create_nonce( $a ) { return 'n'; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-rights.php';
require __DIR__ . '/../includes/class-telemetry-coach.php';
// Stand-ins for the parts of the plugin the steps read.
class Telemetry_Ops { public static $check = null; public static function last_check( $k ) { return self::$check; } }
class Telemetry_Campaigns { public static $all = []; public static function all() { return self::$all; } public static function for_channel( $k, $tz = null ) { return []; } }

$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }
function prog( $title, $mins, $x = [] ) { return array_merge( [ 'title' => $title, 'duration' => $mins * 60, 'category' => 'feature', 'url' => "https://cdn.example.com/$title.m3u8" ], $x ); }
// A stand-in database: the scheduler reads channel and program rows from it.
class Fake_DB {
    public $prefix = 'wp_'; public $channels = []; public $programs = []; public $days = [];
    public function get_results( $sql, $o = null ) { return strpos( $sql, 'telemetry_channels' ) !== false ? $this->channels : ( strpos( $sql, 'telemetry_programs' ) !== false ? $this->programs : [] ); }
    public function get_row( $sql, $o = null ) { return null; }
    public function get_col( $sql ) { return strpos( $sql, 'telemetry_days' ) !== false ? $this->days : []; }
    public function get_var( $sql ) { return null; }
    public function prepare( $sql, ...$a ) { return $sql; }
    public function suppress_errors( $on = true ) { return false; }
}
$wpdb = new Fake_DB();
$now  = ( new DateTime( '2026-11-25 12:00', new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp();
$row  = function ( $over = [] ) { return array_merge( [ 'channel_key' => 'demo', 'channel_id' => 'demo.tv', 'channel_name' => 'Demo TV', 'start_date' => '2026-11-20', 'start_time' => '00:00:00', 'days' => 7,
    'block_duration_hours' => 4, 'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15 ], $over ); };
$item = function ( $list, $title, $mins, $cat = 'feature' ) { return [ 'channel_key' => 'demo', 'list_type' => $list, 'sort_order' => 0, 'duration' => $mins * 60, 'title' => $title, 'url' => "https://cdn.example.com/$title.m3u8", 'category' => $cat ]; };
$next = function () use ( $now ) { foreach ( Telemetry_Coach::steps( 'demo', $now ) as $s ) if ( ! $s['done'] && ! $s['skipped'] ) return $s; return null; };
$step = function ( $id ) use ( $now ) { foreach ( Telemetry_Coach::steps( 'demo', $now ) as $s ) if ( $s['id'] === $id ) return $s; return null; };

// The steps follow the data.
t( $next()['id'] === 'channel', 'nothing yet: create a channel' );
$wpdb->channels = [ $row() ];
t( $next()['id'] === 'library', 'a channel but an empty library: add videos' );
$GLOBALS['opts']['xmltv_program_library'] = [ 'p' => [ 'title' => 'A promo', 'duration' => 30, 'category' => 'promo' ] ];
t( $next()['id'] === 'library', 'a library of promos only still needs programs' );
$GLOBALS['opts']['xmltv_program_library']['a'] = [ 'title' => 'Show A', 'duration' => 3000, 'category' => 'feature', 'url' => 'https://cdn.example.com/a.m3u8' ];
t( $next()['id'] === 'sequence', 'videos but an empty sequence: build the sequence' );
$wpdb->programs = [ $item( 'main', 'Show A', 50 ) ];
$g = $next();
t( $g['id'] === 'gaps' && preg_match( '/About \d+h \d+m of the next 24 hours on Demo TV is off air/', $g['text'] ), 'a part-filled block: fill the gaps, with how much is off air', $g['text'] );
$wpdb->channels = [ $row( [ 'broll_enable' => 'yes' ] ) ]; $wpdb->programs[] = $item( 'broll', 'Loop', 5, 'broll' );
t( $step( 'gaps' )['done'] && $next()['id'] === 'links', 'B-roll fill covers the gaps: check the links next' );
$wpdb->channels = [ $row() ]; $wpdb->programs = [ $item( 'main', 'Show A', 120 ), $item( 'main', 'Show B', 120 ) ];
t( $step( 'gaps' )['done'], 'a sequence that fills the block exactly needs no fill' );
Telemetry_Ops::$check = [ 'errors' => 2, 'warnings' => 0 ];
$l = $next();
t( $l['id'] === 'links' && $l['title'] === 'Fix 2 video links that failed' && $l['label'] === 'See the broken links', 'failed links change the step to fixing them', $l['title'] );
Telemetry_Ops::$check = [ 'errors' => 0, 'warnings' => 1 ];
t( $next()['id'] === 'grid', 'a clean check: look at the guide' );

// Looking and skipping.
Telemetry_Coach::mark_seen( 'grid' );
t( $next()['id'] === 'publish', 'visiting the guide ticks it off' );
$GLOBALS['meta'][ Telemetry_Coach::META ]['skipped'][] = 'publish';
$n = $next();
t( $n['id'] === 'day' && $n['optional'] && $step( 'publish' )['skipped'], 'a skipped step is passed over; the extras come after setup' );
$wpdb->days = [ '2026-12-25' ];
t( $next()['id'] === 'rights', 'a custom day ticks off the Day editor' );
$GLOBALS['opts']['xmltv_program_library']['a']['rights_runs'] = 3;
t( $next()['id'] === 'campaign', 'an asset with rights ticks off rights' );
Telemetry_Campaigns::$all = [ 'c1' => [ 'name' => 'x' ] ];
t( $next()['id'] === 'asrun', 'a campaign ticks off campaigns' );
Telemetry_Coach::mark_seen( 'asrun' );
t( $next() === null && Telemetry_Coach::render( 'workspace', 'demo' ) === '', 'everything done: no popup at all' );

// Going backwards: data that disappears reopens its step, even past a skipped one.
$wpdb->programs = [];
t( $next()['id'] === 'sequence', 'emptying the sequence brings its step back' );

// Rendering.
$html = Telemetry_Coach::render( 'workspace', 'demo' );
t( strpos( $html, 'Put programs in the sequence' ) !== false && strpos( $html, 'Show me where' ) !== false && strpos( $html, 'data-step="sequence"' ) !== false, 'on the screen the step is about, the button points at the control' );
$html = Telemetry_Coach::render( 'library', 'demo' );
t( strpos( $html, '>Build the sequence<' ) !== false && strpos( $html, 'data-target' ) === false, 'elsewhere, the button goes to that screen' );
t( preg_match( '/Next step · \d of 7/u', $html ) === 1 && strpos( $html, 'tm-coach-bar' ) !== false, 'the card shows progress through the seven setup steps' );
$GLOBALS['meta'][ Telemetry_Coach::META ]['off'] = true;
t( Telemetry_Coach::render( 'workspace', 'demo' ) === '', 'turned off: no popup' );
$GLOBALS['meta'] = [];
$GLOBALS['opts']['xmltv_program_library']['x'] = [ 'title' => '<script>alert(1)</script>', 'duration' => 60 ];
$wpdb->channels = [ $row( [ 'channel_name' => '<b>Evil</b> & Co' ] ) ]; $wpdb->programs = [ $item( 'main', 'Show A', 50 ) ];
$html = Telemetry_Coach::render( 'workspace', 'demo' );
t( strpos( $html, '<b>Evil' ) === false && strpos( $html, '&lt;b&gt;Evil&lt;/b&gt; &amp; Co' ) !== false, 'a channel name is escaped in the card' );
t( Telemetry_Coach::state()['seen'] === [] && Telemetry_Coach::state()['off'] === false, 'a fresh user starts with tips on' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
