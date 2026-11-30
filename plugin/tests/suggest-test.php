<?php
/**
 * Suggestion tests. Run from the plugin folder:  php tests/suggest-test.php
 * No WordPress needed.
 */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function get_option( $k, $d = false ) { return $d; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-rights.php';
require __DIR__ . '/../includes/class-telemetry-suggest.php';

$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }
function a( $title, $mins, $x = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => 'https://cdn.example.com/' . rawurlencode( $title ) . '.m3u8', 'series' => '', 'episode_num' => '', 'rating' => '', 'date' => '' ], $x ); }
$now = ( new DateTime( '2026-11-25 12:00', new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp();
$lib = [
    'z1' => a( 'Zed E1', 20, [ 'series' => 'Zed Show', 'episode_num' => 'S1E1' ] ),
    'z2' => a( 'Zed E2', 25, [ 'series' => 'Zed Show', 'episode_num' => 'S1E2' ] ),
    'z10' => a( 'Zed E10', 22, [ 'series' => 'Zed Show', 'episode_num' => 'S1E10' ] ),
    'z3' => a( 'Zed E3', 24, [ 'series' => 'Zed Show', 'episode_num' => 'S1E3' ] ),
    'cn' => a( 'City News Tonight', 30, [ 'category' => 'live', 'rating' => 'TV-PG' ] ),
    'cw' => a( 'City Weather Hour', 60, [ 'rating' => 'TV-G' ] ),
    'doc' => a( 'Rivers of the North', 16, [ 'rating' => 'TV-PG', 'date' => '2024' ] ),
    'mov' => a( 'Long Movie', 110 ),
    'exp' => a( 'Expired Film', 16, [ 'rights_end' => '2026-11-01' ] ),
    'fut' => a( 'Not Yet Film', 16, [ 'rights_start' => '2027-01-01' ] ),
    'pr' => a( 'Zed promo', 0.5, [ 'category' => 'promo' ] ),
    'br' => a( 'Zed loop', 5, [ 'category' => 'broll' ] ),
    'zero' => a( 'Zed zero', 0, [ 'series' => 'Zed Show', 'episode_num' => 'S1E4' ] ),
];
$ids = function ( $rows ) { return array_column( $rows, 'id' ); };
$by  = function ( $rows, $id ) { foreach ( $rows as $r ) if ( $r['id'] === $id ) return $r; return null; };

// Series: the next episode comes first, in natural order (E2 after E1, E10 after E3).
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'] ], 'remaining' => 0 ], $now );
t( $ids( $r )[0] === 'z2' && strpos( $by( $r, 'z2' )['reasons'][0], 'Next episode of Zed Show (S1E2)' ) === 0, 'the next episode leads', json_encode( $ids( $r ) ) );
t( in_array( 'z3', $ids( $r ), true ) && in_array( 'Also from Zed Show', $by( $r, 'z3' )['reasons'], true ), 'other episodes of the series follow' );
t( ! in_array( 'z1', $ids( $r ), true ), 'the item just added is not suggested back' );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z3'], 'remaining' => 0 ], $now );
t( $ids( $r )[0] === 'z10', 'episodes are ordered naturally: E10 follows E3', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z10'], 'remaining' => 0 ], $now );
t( ! array_filter( $r, function ( $x ) { return strpos( $x['reasons'][0] ?? '', 'Next episode' ) === 0; } ), 'after the last episode there is no "next episode"' );
t( ! array_intersect( [ 'pr', 'br', 'zero', 'exp', 'fut' ], $ids( Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'remaining' => 960 ], $now ) ) ), 'promos, B-roll, zero-length assets and assets outside their rights are left out of the sequence' );

// Title similarity and metadata.
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['cn'], 'remaining' => 0 ], $now );
t( $ids( $r )[0] === 'cw' && strpos( implode( ' ', $by( $r, 'cw' )['reasons'] ), 'Similar title ("city")' ) !== false, 'a shared title word is found', json_encode( $r ) );
t( $by( $r, 'doc' ) && in_array( 'Same rating', $by( $r, 'doc' )['reasons'], true ), 'the same rating counts' );
t( ! $by( $r, 'mov' ), 'with no time to fill, an unrelated asset is not suggested' );
t( Telemetry_Suggest::words( 'The City: Episode 12 & Über-Show Live' ) === [ 'city', 'über' ], 'title words drop filler, numbers and short words', json_encode( Telemetry_Suggest::words( 'The City: Episode 12 & Über-Show Live' ) ) );

// Time left.
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [], 'remaining' => 16 * 60 ], $now );
t( $ids( $r )[0] === 'doc' && $by( $r, 'doc' )['fit'] === 'Fills the 16:00 left', 'an exact fit leads when only time is known', json_encode( $ids( $r ) ) );
t( ! array_filter( $r, function ( $x ) { return ! $x['fits']; } ), 'with nothing else to go on, only assets that fit are suggested' );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [], 'remaining' => 3600 ], $now );
t( $ids( $r )[0] === 'cw' && $by( $r, 'cn' )['fit'] === 'Fits, leaving 30:00', 'longer fits rank above shorter ones; the leftover is stated', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'] ], 'remaining' => 21 * 60 ], $now );
$z2 = $by( $r, 'z2' );
t( $z2 && ! $z2['fits'] && $z2['fit'] === 'Runs 4:00 past the time left', 'a next episode that is too long is still shown, marked as running over', json_encode( $z2 ) );
t( $ids( $r )[0] !== 'z2', '...but it no longer leads', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'] ], 'remaining' => 25 * 60 ], $now );
t( $ids( $r )[0] === 'z2' && $by( $r, 'z2' )['fit'] === 'Fills the 25:00 left', 'a next episode that fills the gap exactly is the clear first choice' );

// A row that carries no series (as in the Day editor) is looked up in the library.
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [ 'title' => 'Zed E1', 'url' => $lib['z1']['url'] ], 'remaining' => 0 ], $now );
t( $ids( $r )[0] === 'z2', 'the last item\'s series is found from the library by URL', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [ 'title' => 'zed e1', 'url' => '' ], 'remaining' => 0 ], $now );
t( $ids( $r )[0] === 'z2', '...or by title', json_encode( $ids( $r ) ) );

// Plenty of room: a fit alone is not a reason, and the leftover isn't spelled out.
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [], 'remaining' => 4 * 3600 ], $now );
t( $r === [], 'with four hours free and nothing to relate to, nothing is suggested', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'] ], 'remaining' => 4 * 3600 ], $now );
t( $ids( $r )[0] === 'z2' && $by( $r, 'z2' )['fit'] === '' && ! $by( $r, 'mov' ), 'with four hours free only related assets are suggested', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z10'], 'used' => [ $lib['z1'], $lib['z2'], $lib['z3'], $lib['z10'] ], 'remaining' => 90 * 60 ], $now );
t( strpos( implode( ' ', $r[0]['reasons'] ), 'Already in this schedule' ) === false, 'an episode already scheduled does not lead when something unused fits', json_encode( $ids( $r ) ) );

// Already used, typed text, other lists, limit.
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'], [ 'title' => 'renamed', 'url' => $lib['z3']['url'] ] ], 'remaining' => 0 ], $now );
t( ! $by( $r, 'z3' ) && $by( $r, 'z10' ), 'with no time to fill, an episode already scheduled drops out', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => $lib['z1'], 'used' => [ $lib['z1'], [ 'title' => 'renamed', 'url' => $lib['z3']['url'] ] ], 'remaining' => 3600 ], $now );
t( $by( $r, 'z3' ) && in_array( 'Already in this schedule', $by( $r, 'z3' )['reasons'], true ) && array_search( 'z3', $ids( $r ), true ) > array_search( 'z10', $ids( $r ), true ), 'with time to fill it is offered, says so, and ranks lower', json_encode( $ids( $r ) ) );
$r = Telemetry_Suggest::rank( $lib, [ 'last' => [], 'q' => 'riv', 'remaining' => 0 ], $now );
t( $ids( $r ) === [ 'doc' ] && in_array( 'Matches what you typed', $r[0]['reasons'], true ), 'typed text matches the start of a title word', json_encode( $ids( $r ) ) );
t( $ids( Telemetry_Suggest::rank( $lib, [ 'list' => 'interstitial', 'last' => [], 'remaining' => 60 ], $now ) ) === [ 'pr' ] && $ids( Telemetry_Suggest::rank( $lib, [ 'list' => 'broll', 'last' => [], 'remaining' => 600 ], $now ) ) === [ 'br' ], 'breaks get promos and ads; B-roll gets loops' );
$big = []; for ( $i = 0; $i < 40; $i++ ) $big[ "x$i" ] = a( "Filler $i", 10 + $i );
t( count( Telemetry_Suggest::rank( $big, [ 'last' => [], 'remaining' => 7200 ], $now ) ) === Telemetry_Suggest::LIMIT, 'at most ' . Telemetry_Suggest::LIMIT . ' suggestions' );
t( Telemetry_Suggest::rank( [], [ 'last' => $lib['z1'], 'remaining' => 600 ], $now ) === [] && Telemetry_Suggest::rank( $lib, [], $now ) === [], 'an empty library or no context gives nothing' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
