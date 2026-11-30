<?php
/**
 * Feed output tests. Run from the plugin folder:  php tests/export-test.php
 * Checks the XMLTV guide, the CSV rundown's rows and the printable schedule.
 */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function add_action() {}
function home_url( $p = '' ) { return 'https://mysite.test' . $p; }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-mediatailor.php';
require __DIR__ . '/../includes/class-telemetry-export.php';

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }

$TZ      = new DateTimeZone( 'America/Chicago' );
$channel = [
    'key' => 'demo', 'id' => 'demo.tv', 'name' => 'Demo & Friends', 'start_date' => '2026-11-02', 'start_time' => '09:00:00', 'days' => 1, 'block_duration_hours' => 4,
    'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15, 'custom_days' => [],
    'programs' => [
        [ 'title' => 'Rivers <of> the "World"', 'duration' => 3600, 'category' => 'documentary', 'url' => 'https://cdn.test/r.m3u8', 'desc' => "A & B\x0B", 'sub_title' => 'The Nile', 'episode_num' => 'S2E5',
          'rating' => 'TV-PG', 'date' => '2019', 'icon_url' => 'https://cdn.test/r.jpg?a=1&b=2', 'is_new' => '1', 'is_live' => '' ],
        [ 'title' => 'City News', 'duration' => 1800, 'category' => 'feature', 'url' => 'https://cdn.test/n.m3u8', 'episode_num' => 'Part 3', 'rating' => 'PG-13', 'date' => 'unknown', 'icon_url' => '/wp-content/n.jpg', 'is_live' => '1' ],
        [ 'title' => 'Plain', 'duration' => 600, 'category' => 'feature', 'url' => 'https://cdn.test/p.m3u8' ],
    ],
    'broll' => [], 'interstitials' => [],
];
$from   = ( new DateTime( '2026-11-02 09:00:00', $TZ ) )->getTimestamp();
$events = Telemetry_Scheduler::build_window( $channel, $from, $from + 4 * 3600, [ 'tz' => $TZ ] )['events'];

// ---- XMLTV ----
$xml = Telemetry_Export::build_xmltv( $events, $channel );
if ( class_exists( 'DOMDocument' ) ) {
    $doc = new DOMDocument();
    t( @$doc->loadXML( $xml ) === true, 'XMLTV is well-formed XML' );
    $progs = $doc->getElementsByTagName( 'programme' );
    t( $progs->length === 3, 'one programme per item; the off-air gap is left out', (string) $progs->length );
    $names = function ( $node ) { $o = []; foreach ( $node->childNodes as $c ) if ( $c->nodeType === XML_ELEMENT_NODE ) $o[] = $c->nodeName . ( $c->hasAttribute( 'system' ) ? ':' . $c->getAttribute( 'system' ) : '' ); return $o; };
    t( $names( $progs->item( 0 ) ) === [ 'title', 'sub-title', 'desc', 'date', 'category', 'length', 'icon', 'episode-num:xmltv_ns', 'episode-num:onscreen', 'new', 'rating:VCHIP' ], 'every stored field is written, in the order the XMLTV DTD requires', json_encode( $names( $progs->item( 0 ) ) ) );
    $text = function ( $node, $tag, $i = 0 ) { $n = $node->getElementsByTagName( $tag )->item( $i ); return $n ? $n->textContent : null; };
    $p0 = $progs->item( 0 );
    t( $text( $p0, 'title' ) === 'Rivers <of> the "World"' && $text( $p0, 'sub-title' ) === 'The Nile', 'title and episode name survive escaping' );
    t( $text( $p0, 'desc' ) === 'A & B', 'a control character XML does not allow is removed from the text' );
    t( $text( $p0, 'date' ) === '2019' && $text( $p0, 'length' ) === '3600' && $p0->getElementsByTagName( 'length' )->item( 0 )->getAttribute( 'units' ) === 'seconds', 'year and length' );
    t( $text( $p0, 'episode-num', 0 ) === '1.4.' && $text( $p0, 'episode-num', 1 ) === 'S2E5', 'S2E5 is written as xmltv_ns 1.4. and as on-screen text' );
    t( $p0->getElementsByTagName( 'icon' )->item( 0 )->getAttribute( 'src' ) === 'https://cdn.test/r.jpg?a=1&b=2', 'thumbnail URL with & in it' );
    t( $text( $p0, 'value' ) === 'TV-PG', 'rating value' );
    $p1 = $progs->item( 1 );
    t( $names( $p1 ) === [ 'title', 'category', 'category', 'length', 'icon', 'episode-num:onscreen', 'rating:MPAA' ], 'second programme: only what it has', json_encode( $names( $p1 ) ) );
    t( $text( $p1, 'category', 1 ) === 'Live', 'a live item gets the Live category' );
    t( $p1->getElementsByTagName( 'icon' )->item( 0 )->getAttribute( 'src' ) === 'https://mysite.test/wp-content/n.jpg', 'a site-relative thumbnail is made absolute' );
    t( $p1->getElementsByTagName( 'date' )->length === 0 && $p1->getElementsByTagName( 'new' )->length === 0, 'no <date> for a value that is not a year, no <new> unless flagged' );
    t( $names( $progs->item( 2 ) ) === [ 'title', 'category', 'length' ], 'an item with no extra details writes only title, category and length' );
    t( $progs->item( 0 )->getAttribute( 'start' ) === '20261102150000 +0000' && $progs->item( 0 )->getAttribute( 'channel' ) === 'demo.tv', 'start time (UTC) and channel id' );
    t( $doc->getElementsByTagName( 'display-name' )->item( 0 )->textContent === 'Demo & Friends', 'channel name is escaped' );
} else {
    echo "(DOMDocument not available: XMLTV structure checks skipped)\n";
}
t( strpos( $xml, "\x0B" ) === false, 'no raw control characters in the XML' );

// ---- CSV rundown ----
$rows = Telemetry_Export::csv_rows( $events, $TZ );
t( array_slice( $rows[0], 0, 7 ) === [ 'Start Date (UTC)', 'Start Time (UTC)', 'Duration (Sec)', 'Title', 'Category', 'Kind', 'URL/Source' ], 'the first seven CSV columns are unchanged' );
t( array_slice( $rows[0], 7 ) === [ 'Start Date (site time)', 'Start Time (site time)', 'End Time (site time)', 'Time Zone' ], 'site-time columns are added after them' );
t( array_slice( $rows[1], 0, 3 ) === [ '2026-11-02', '15:00:00', 3600 ] && array_slice( $rows[1], 7 ) === [ '2026-11-02', '09:00:00', '10:00:00', 'CST' ], 'a 9:00 AM Chicago start is 15:00 UTC and 09:00 site time', json_encode( $rows[1] ) );
$late = [ [ 'kind' => 'program', 'title' => 'Late', 'category' => 'feature', 'duration' => 3600, 'start_ts' => ( new DateTime( '2026-07-04 23:30:00', $TZ ) )->getTimestamp(), 'end_ts' => ( new DateTime( '2026-07-05 00:30:00', $TZ ) )->getTimestamp() ] ];
$lr   = Telemetry_Export::csv_rows( $late, $TZ )[1];
t( $lr[0] === '2026-07-05' && $lr[7] === '2026-07-04' && $lr[10] === 'CDT', 'the site-time date can differ from the UTC date; summer time is labelled CDT', json_encode( $lr ) );

// ---- Printable schedule ----
$html = Telemetry_Export::build_human( $events, $channel, 'Monday, November 2, 2026', $TZ );
t( strpos( $html, 'Mon, Nov 2 · 9:00:00 AM' ) !== false, 'printable schedule shows site time' );
t( strpos( $html, 'CST · Mon 15:00:00 UTC' ) !== false, 'with UTC beside it in small print' );
t( strpos( $html, 'times in CST (site time)' ) !== false, 'and says which time zone it uses' );
t( strpos( $html, 'Rivers &lt;of&gt; the &quot;World&quot;' ) !== false, 'titles are escaped in the printable schedule' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
