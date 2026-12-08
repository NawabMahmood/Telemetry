<?php
/**
 * Public output tests. Run from the plugin folder:  php tests/public-test.php
 * The [telemetry_guide] and [telemetry_player] shortcodes and the calendar (ICS) feed.
 */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
define( 'TELEMETRY_PLUGIN_URL', 'https://mysite.test/wp-content/plugins/telemetry/' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function wp_date( $f, $ts = null, $tz = null ) { $d = new DateTime( '@' . ( $ts ?? time() ) ); $d->setTimezone( $tz ?: wp_timezone() ); return $d->format( $f ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function add_action() {} function add_shortcode() {}
function __( $s, $d = '' ) { return $s; }
function shortcode_atts( $d, $a ) { return array_merge( $d, array_intersect_key( (array) $a, $d ) ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function wp_rand( $a, $b ) { return 4242; }
function admin_url( $p = '' ) { return 'https://mysite.test/wp-admin/' . $p; }
function home_url( $p = '' ) { return 'https://mysite.test' . $p; }
$GLOBALS['enqueued'] = []; function wp_enqueue_script( $h, $src = '' ) { $GLOBALS['enqueued'][] = $h; }
$GLOBALS['is_admin'] = false; function current_user_can( $c ) { return $GLOBALS['is_admin']; }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
class Telemetry_Preflight { public static function probe() { return [ 'status' => 'ok' ]; } }
class Telemetry_Admin { const TEMPLATE_OPTION = 'telemetry_day_templates'; }
foreach ( [ 'scheduler', 'mediatailor', 'export', 'ops', 'public' ] as $c ) require __DIR__ . "/../includes/class-telemetry-$c.php";

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }

// The shortcodes load the channel from the database; here a stand-in database returns one channel.
class FakeDB {
    public $prefix = 'wp_';
    function prepare( $q, ...$a ) { return $q . '|' . implode( '|', $a ); }
    function get_row( $q, $t = null ) { return strpos( $q, '|demo' ) !== false ? [ 'channel_key' => 'demo', 'channel_id' => 'demo.tv', 'channel_name' => 'Demo <TV>', 'start_date' => wp_date( 'Y-m-d', time() - 3 * 86400 ), 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => 4, 'broll_enable' => 'yes', 'interstitials_enable' => 'yes', 'promo_interval' => 30, 'commercial_interval' => 30 ] : null; }
    function get_results( $q, $t = null ) {
        if ( strpos( $q, 'telemetry_programs' ) === false ) return [];
        $rows = [ [ 'main', 'Morning <b>Show</b>', 5400, 'feature', 'A "great" start & more', 'Pilot' ], [ 'main', 'City News', 3600, 'live', '', '' ], [ 'main', 'Late Film', 4500, 'feature', '', '' ], [ 'interstitial', 'Car ad', 30, 'commercial', '', '' ], [ 'broll', 'Loop', 300, 'broll', '', '' ] ];
        $o = [];
        foreach ( $rows as $i => $r ) $o[] = [ 'channel_key' => 'demo', 'list_type' => $r[0], 'sort_order' => $i, 'title' => $r[1], 'duration' => $r[2], 'category' => $r[3], 'description' => $r[4], 'sub_title' => $r[5], 'url' => 'https://secret-cdn.test/' . $i . '.m3u8', 'is_new' => $i === 0 ? 1 : 0 ];
        return $o;
    }
    function get_col( $q ) { return []; }
    function suppress_errors( $v = true ) { return false; }
}
define( 'ARRAY_A', 'ARRAY_A' );
$wpdb = new FakeDB();

// ---- Not public: nothing for visitors, a note for administrators ----
t( Telemetry_Public::guide_shortcode( [ 'channel' => 'demo' ] ) === '' && Telemetry_Public::player_shortcode( [ 'channel' => 'demo' ] ) === '', 'a channel that is not public shows visitors nothing' );
$GLOBALS['is_admin'] = true;
t( strpos( Telemetry_Public::guide_shortcode( [ 'channel' => 'demo' ] ), 'Only administrators see this note' ) !== false, 'an administrator is told why nothing shows' );
$GLOBALS['is_admin'] = false;
Telemetry_Ops::save_rules( 'demo', [ 'public' => 'yes' ] );
t( Telemetry_Public::guide_shortcode( [ 'channel' => 'nope' ] ) === '', 'an unknown channel shows nothing' );

// ---- Guide ----
$g = Telemetry_Public::guide_shortcode( [ 'channel' => 'demo' ] );
t( strpos( $g, 'class="telemetry-guide"' ) !== false && strpos( $g, 'On now' ) !== false && substr_count( $g, '<li' ) >= 6, 'a public channel shows what is on now and the day\'s programs', (string) substr_count( $g, '<li' ) );
t( strpos( $g, '<b>Show</b>' ) === false && strpos( $g, 'Morning &lt;b&gt;Show&lt;/b&gt;: Pilot' ) !== false && strpos( $g, 'A &quot;great&quot; start &amp; more' ) !== false, 'titles, episode names and descriptions are escaped' );
t( strpos( $g, 'secret-cdn.test' ) === false, 'no stream URLs appear in the guide' );
t( strpos( $g, 'Car ad' ) === false && strpos( $g, 'Loop' ) === false, 'ads and B-roll are not guide entries' );
t( strpos( $g, '>Live</span>' ) !== false && strpos( $g, '>New</span>' ) !== false, 'live and new programs are tagged' );
// Late in the last block of the day nothing is still to come, so there is nothing to offer a link for.
$tm_late = (int) wp_date( 'G' ) >= 20;
t( ( $tm_late || strpos( $g, 'data:text/calendar' ) !== false ) && strpos( Telemetry_Public::guide_shortcode( [ 'channel' => 'demo', 'calendar' => 'no', 'now' => 'no' ] ), 'data:text/calendar' ) === false, 'upcoming programs have an add-to-calendar link, which calendar="no" removes' );
t( strpos( Telemetry_Public::guide_shortcode( [ 'channel' => 'demo', 'now' => 'no' ] ), 'telemetry-onnow' ) === false, 'now="no" leaves out the on-now box' );
$g3 = Telemetry_Public::guide_shortcode( [ 'channel' => 'demo', 'days' => 3 ] );
t( substr_count( $g3, 'class="telemetry-day"' ) === 3 && substr_count( $g3, '<li' ) > substr_count( $g, '<li' ) * 2, 'days="3" shows three days, each under its date' );
t( substr_count( $g . $g3, '<style>' ) === 0 || substr_count( Telemetry_Public::guide_shortcode( [ 'channel' => 'demo' ] ), '<style>' ) === 0, 'the styles are printed once per page' );
$nn = Telemetry_Public::now_next( Telemetry_Scheduler::load_channel( 'demo' ) );
t( $nn['now'] === null || ! isset( $nn['now']['url'] ), 'the on-now data carries no URL' );

// ---- Player ----
t( Telemetry_Public::player_shortcode( [ 'channel' => 'demo' ] ) === '', 'the player shows nothing until the channel has a Playback URL' );
Telemetry_Ops::save_rules( 'demo', [ 'public' => 'yes', 'playback_url' => 'https://x.mediatailor.test/v1/channel/demo/index.m3u8' ] );
$pl = Telemetry_Public::player_shortcode( [ 'channel' => 'demo' ] );
t( strpos( $pl, '<video controls playsinline>' ) !== false && strpos( $pl, 'https:\/\/x.mediatailor.test\/v1\/channel\/demo\/index.m3u8' ) !== false && in_array( 'telemetry-hls', $GLOBALS['enqueued'], true ), 'the player plays the Playback URL and loads the bundled HLS library' );
t( strpos( $pl, 'action=telemetry_now' ) !== false && strpos( $pl, 'secret-cdn.test' ) === false, 'it refreshes what is on from the public endpoint, and shows no item URLs' );

// ---- Calendar (ICS) ----
$TZ = wp_timezone();
$ev = [
    [ 'kind' => 'program', 'category' => 'feature', 'title' => 'Rivers; of, the World', 'sub_title' => 'The Nile', 'desc' => "Line one\nLine two \\ end", 'start_ts' => ( new DateTime( '2026-11-02 09:00:00', $TZ ) )->getTimestamp(), 'end_ts' => ( new DateTime( '2026-11-02 10:00:00', $TZ ) )->getTimestamp() ],
    [ 'kind' => 'gap', 'title' => 'Off Air', 'start_ts' => 1, 'end_ts' => 2 ],
    [ 'kind' => 'broll', 'category' => 'broll', 'title' => 'Loop', 'start_ts' => 1, 'end_ts' => 2 ],
    [ 'kind' => 'interstitial', 'category' => 'commercial', 'title' => 'Ad', 'start_ts' => 1, 'end_ts' => 2 ],
    [ 'kind' => 'program', 'category' => 'feature', 'title' => str_repeat( 'Très long títle ', 12 ), 'start_ts' => 1793631600, 'end_ts' => 1793635200 ],
];
$ics   = Telemetry_Export::build_ics( $ev, [ 'name' => 'Demo, TV' ] );
$lines = explode( "\r\n", $ics );
t( $lines[0] === 'BEGIN:VCALENDAR' && $lines[ count( $lines ) - 2 ] === 'END:VCALENDAR' && substr( $ics, -2 ) === "\r\n" && strpos( str_replace( "\r\n", '', $ics ), "\n" ) === false, 'the calendar uses CRLF line endings throughout' );
t( substr_count( $ics, 'BEGIN:VEVENT' ) === 2, 'one entry per program; off-air time, B-roll and ads are left out' );
t( strpos( $ics, 'DTSTART:20261102T150000Z' ) !== false && strpos( $ics, 'DTEND:20261102T160000Z' ) !== false, 'times are in UTC (9:00 AM Chicago is 15:00Z)' );
t( strpos( $ics, 'SUMMARY:Rivers\; of\, the World: The Nile' ) !== false && strpos( $ics, 'DESCRIPTION:Line one\nLine two \\\\ end' ) !== false && strpos( $ics, 'X-WR-CALNAME:Demo\, TV' ) !== false, 'commas, semicolons, backslashes and line breaks are escaped' );
$ok = true; foreach ( $lines as $l ) { if ( strlen( $l ) > 75 || ! mb_check_encoding( $l, 'UTF-8' ) ) $ok = false; }
t( $ok && strpos( $ics, "\r\n " ) !== false, 'long lines are folded at 75 bytes without splitting an accented character' );
t( in_array( 'ics', Telemetry_Export::GUIDE_TYPES, true ), 'the calendar is one of the channel\'s feed types' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
