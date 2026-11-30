<?php
/**
 * Rights, promo campaign and as-run log tests. Run from the plugin folder:
 *   php tests/rights-campaigns-test.php
 * No WordPress or database needed.
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_title( $s ) { return strtolower( preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) $s ) ); }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-export.php';
require __DIR__ . '/../includes/class-telemetry-rights.php';
require __DIR__ . '/../includes/class-telemetry-asrun.php';
require __DIR__ . '/../includes/class-telemetry-campaigns.php';

$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }
$TZ = new DateTimeZone( 'America/Chicago' );
function at( $s ) { return ( new DateTime( $s, new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp(); }
function prog( $title, $mins, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => 'https://cdn.example.com/' . rawurlencode( $title ) . '.m3u8' ], $extra ); }
function channel( $over = [] ) {
    return array_merge( [ 'key' => '', 'start_date' => '2026-11-02', 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => 4,
        'broll_enable' => 'no', 'interstitials_enable' => 'yes', 'promo_interval' => 30, 'commercial_interval' => 0,
        'programs' => [ prog( 'Show A', 50 ), prog( 'Show B', 40 ), prog( 'Show C', 25 ) ], 'broll' => [],
        'interstitials' => [ prog( 'House promo', 0.5, [ 'category' => 'promo' ] ) ], 'custom_days' => [], 'campaigns' => [] ], $over );
}
function promos_of( array $events ) { return array_values( array_filter( $events, function ( $e ) { return ( $e['category'] ?? '' ) === 'promo'; } ) ); }
function camp( $id, $from, $to, $share = 100, $extra = [] ) {
    return array_merge( [ 'id' => $id, 'start_ts' => at( $from ), 'end_ts' => at( $to ), 'hour_from' => 0, 'hour_to' => 0, 'share' => $share,
        'promos' => [ prog( "$id promo 1", 1 / 3, [ 'category' => 'promo' ] ), prog( "$id promo 2", 0.25, [ 'category' => 'promo' ] ) ] ], $extra );
}

/* ---------------------------------------------------------------- campaigns */
$from = at( '2026-11-09 00:00' ); $to = at( '2026-11-12 00:00' );
$base = Telemetry_Scheduler::build_window( channel(), $from, $to )['events'];
$n_base = count( promos_of( $base ) );
t( $n_base > 20, 'the plain channel has promo slots', (string) $n_base );
t( ! array_filter( $base, function ( $e ) { return ! empty( $e['campaign'] ); } ), 'no campaign, no campaign promos' );

// A campaign covering the middle day at 100%.
$ch = channel( [ 'campaigns' => [ camp( 'c1', '2026-11-10 00:00', '2026-11-11 00:00' ) ] ] );
$ev = Telemetry_Scheduler::build_window( $ch, $from, $to )['events'];
$pr = promos_of( $ev );
$in  = array_filter( $pr, function ( $e ) { return $e['start_ts'] >= at( '2026-11-10 00:00' ) && $e['start_ts'] < at( '2026-11-11 00:00' ); } );
$out = array_filter( $pr, function ( $e ) { return $e['start_ts'] < at( '2026-11-10 00:00' ) || $e['start_ts'] >= at( '2026-11-11 00:00' ); } );
t( $in && ! array_filter( $in, function ( $e ) { return ( $e['campaign'] ?? '' ) !== 'c1'; } ), 'inside its dates a 100% campaign takes every promo slot' );
t( $out && ! array_filter( $out, function ( $e ) { return ! empty( $e['campaign'] ); } ), 'outside its dates the Breaks list is used' );
$titles = array_values( array_unique( array_map( function ( $e ) { return $e['title']; }, $in ) ) );
t( count( $titles ) === 2, 'a campaign rotates through its promos', implode( ',', $titles ) );
$gaps = 0; for ( $i = 1; $i < count( $ev ); $i++ ) if ( $ev[ $i ]['start_ts'] !== $ev[ $i - 1 ]['end_ts'] ) $gaps++;
t( $gaps === 0, 'the timeline stays continuous with campaign promos of other lengths', (string) $gaps );
t( ! array_filter( $in, function ( $e ) { return $e['duration'] !== ( strpos( $e['title'], 'promo 1' ) ? 20 : 15 ); } ), 'campaign promos air at their own length' );

// Deterministic: a window cut differently gives the same events.
$a = Telemetry_Scheduler::build_window( $ch, at( '2026-11-10 06:00' ), at( '2026-11-10 18:00' ) )['events'];
$b = array_values( array_filter( $ev, function ( $e ) { return $e['end_ts'] > at( '2026-11-10 06:00' ) && $e['start_ts'] < at( '2026-11-10 18:00' ); } ) );
$sig = function ( $l ) { return implode( '|', array_map( function ( $e ) { return $e['start_ts'] . ':' . $e['title']; }, array_filter( $l, function ( $e ) { return ( $e['category'] ?? '' ) === 'promo'; } ) ) ); };
t( $sig( $a ) === $sig( $b ) && $sig( $a ) !== '', 'a narrower window sees the same campaign promos at the same times' );
t( Telemetry_Scheduler::signature( $ch ) !== Telemetry_Scheduler::signature( channel() ), 'a campaign changes the channel signature, so saved checkpoints are not reused' );

// Share.
foreach ( [ 50 => [ 0.4, 0.6 ], 25 => [ 0.18, 0.32 ], 10 => [ 0.05, 0.16 ] ] as $share => $range ) {
    $e2 = promos_of( Telemetry_Scheduler::build_window( channel( [ 'campaigns' => [ camp( 'c1', '2026-11-09 00:00', '2026-11-12 00:00', $share ) ] ] ), $from, $to )['events'] );
    $frac = count( array_filter( $e2, function ( $e ) { return ! empty( $e['campaign'] ); } ) ) / max( 1, count( $e2 ) );
    t( $frac >= $range[0] && $frac <= $range[1], "a $share% campaign takes about that share of slots", (string) round( $frac, 3 ) );
}
// Two campaigns at once take turns.
$e3 = promos_of( Telemetry_Scheduler::build_window( channel( [ 'campaigns' => [ camp( 'c1', '2026-11-09 00:00', '2026-11-12 00:00' ), camp( 'c2', '2026-11-09 00:00', '2026-11-12 00:00' ) ] ] ), $from, $to )['events'] );
$by = array_count_values( array_map( function ( $e ) { return $e['campaign'] ?? 'none'; }, $e3 ) );
t( abs( ( $by['c1'] ?? 0 ) - ( $by['c2'] ?? 0 ) ) <= 1 && empty( $by['none'] ), 'two campaigns running together share the slots evenly', json_encode( $by ) );
// Daypart, including one that wraps midnight.
$e4 = promos_of( Telemetry_Scheduler::build_window( channel( [ 'campaigns' => [ camp( 'c1', '2026-11-09 00:00', '2026-11-12 00:00', 100, [ 'hour_from' => 20, 'hour_to' => 2 ] ) ] ] ), $from, $to )['events'] );
$bad = 0; $hit = 0;
foreach ( $e4 as $e ) { $h = (int) ( new DateTime( '@' . $e['start_ts'] ) )->setTimezone( $TZ )->format( 'G' ); $inside = $h >= 20 || $h < 2; if ( ! empty( $e['campaign'] ) ) { $hit++; if ( ! $inside ) $bad++; } elseif ( $inside ) $bad++; }
t( $hit > 0 && $bad === 0, 'a campaign limited to 8 PM to 2 AM only airs in those hours', "$hit hits, $bad wrong" );
// A channel with no promos of its own still airs campaign promos.
$e5 = promos_of( Telemetry_Scheduler::build_window( channel( [ 'interstitials' => [], 'campaigns' => [ camp( 'c1', '2026-11-09 00:00', '2026-11-12 00:00', 50 ) ] ] ), $from, $to )['events'] );
t( $e5 && ! array_filter( $e5, function ( $e ) { return empty( $e['campaign'] ); } ), 'with an empty Breaks list only the campaign promos air (and nothing crashes)' );
t( Telemetry_Scheduler::campaign_pick( [], time(), 0, $TZ ) === null && Telemetry_Scheduler::campaign_pick( [ camp( 'x', '2026-11-09 00:00', '2026-11-10 00:00', 100, [ 'promos' => [] ] ) ], at( '2026-11-09 12:00' ), 0, $TZ ) === null, 'no campaigns or no promos means no pick' );

// for_channel(): reads the library, honours channel choice and the on/off switch.
$GLOBALS['opts']['xmltv_program_library'] = [ 'p1' => prog( 'Lib promo', 0.5, [ 'category' => 'promo' ] ), 'p0' => prog( 'Zero', 0 ) ];
$GLOBALS['opts'][ Telemetry_Campaigns::OPTION ] = [
    'a' => [ 'name' => 'A', 'promos' => [ 'p1', 'gone' ], 'channels' => [], 'start' => '2026-11-09 00:00', 'end' => '2026-11-10 00:00', 'hour_from' => 0, 'hour_to' => 0, 'share' => 50, 'enabled' => true ],
    'b' => [ 'name' => 'B', 'promos' => [ 'p1' ], 'channels' => [ 'other' ], 'start' => '2026-11-09 00:00', 'end' => '2026-11-10 00:00', 'share' => 100, 'enabled' => true ],
    'c' => [ 'name' => 'C', 'promos' => [ 'p1' ], 'channels' => [], 'start' => '2026-11-09 00:00', 'end' => '2026-11-10 00:00', 'share' => 100, 'enabled' => false ],
    'd' => [ 'name' => 'D', 'promos' => [ 'p0' ], 'channels' => [], 'start' => '2026-11-09 00:00', 'end' => '2026-11-10 00:00', 'share' => 100, 'enabled' => true ],
];
Telemetry_Campaigns::forget();
$fc = Telemetry_Campaigns::for_channel( 'demo', $TZ );
t( count( $fc ) === 1 && $fc[0]['id'] === 'a' && count( $fc[0]['promos'] ) === 1 && $fc[0]['start_ts'] === at( '2026-11-09 00:00' ), 'for_channel keeps only usable campaigns for that channel', json_encode( array_column( $fc, 'id' ) ) );
t( count( Telemetry_Campaigns::for_channel( 'other', $TZ ) ) === 2, 'a campaign limited to one channel applies there' );
t( Telemetry_Campaigns::state( $GLOBALS['opts'][ Telemetry_Campaigns::OPTION ]['a'], at( '2026-11-09 12:00' ) ) === 'running' && Telemetry_Campaigns::state( $GLOBALS['opts'][ Telemetry_Campaigns::OPTION ]['a'], at( '2026-11-08 12:00' ) ) === 'scheduled'
    && Telemetry_Campaigns::state( $GLOBALS['opts'][ Telemetry_Campaigns::OPTION ]['a'], at( '2026-11-10 00:00' ) ) === 'ended' && Telemetry_Campaigns::state( $GLOBALS['opts'][ Telemetry_Campaigns::OPTION ]['c'], at( '2026-11-09 12:00' ) ) === 'paused'
    && Telemetry_Campaigns::state( $GLOBALS['opts'][ Telemetry_Campaigns::OPTION ]['d'], at( '2026-11-09 12:00' ) ) === 'broken', 'campaign states' );
$cl = Telemetry_Campaigns::clean( [ 'name' => ' <b>X</b> ', 'promos' => [ 'p1', 'nope', 'p1' ], 'channels' => [ 'demo', 'ghost' ], 'start' => '2026-11-09T08:30', 'end' => 'rubbish', 'share' => 33, 'hour_from' => 99, 'enabled' => '1' ], $GLOBALS['opts']['xmltv_program_library'], [ 'demo' => [], 'two' => [] ] );
t( $cl['name'] === 'X' && $cl['promos'] === [ 'p1' ] && $cl['channels'] === [ 'demo' ] && $cl['start'] === '2026-11-09 08:30' && $cl['end'] === '' && $cl['share'] === 100 && $cl['hour_from'] === 23 && $cl['enabled'] === true, 'campaign input is cleaned', json_encode( $cl ) );

/* ---------------------------------------------------------------- rights */
$r = Telemetry_Rights::clean( [ 'rights_start' => '2026-12-01', 'rights_end' => '2026-11-01', 'rights_runs' => '-4' ] );
t( $r === [ 'rights_start' => '2026-11-01', 'rights_end' => '2026-12-01', 'rights_runs' => 0 ], 'dates the wrong way round are swapped; runs never negative', json_encode( $r ) );
t( Telemetry_Rights::clean( [ 'rights_end' => 'not a date' ] )['rights_end'] === '' && Telemetry_Rights::clean( [ 'rights_end' => '11/30/2026' ] )['rights_end'] === '2026-11-30', 'unreadable dates are dropped, spreadsheet dates are read' );
t( ! Telemetry_Rights::has( prog( 'x', 1 ) ) && Telemetry_Rights::has( [ 'rights_runs' => 1 ] ), 'has()' );
$asset = prog( 'Show B', 40, [ 'rights_start' => '2026-11-01', 'rights_end' => '2026-11-10', 'rights_runs' => 3 ] );
list( $ws, $we ) = Telemetry_Rights::window_ts( $asset, $TZ );
t( $ws === at( '2026-11-01 00:00' ) && $we === at( '2026-11-11 00:00' ), 'the end date is included' );
$st = function ( $when, $used = null ) use ( $asset, $TZ ) { return Telemetry_Rights::status( $asset, at( $when ), $used, $TZ )['state']; };
t( $st( '2026-10-20 12:00' ) === 'not_yet' && $st( '2026-11-02 12:00', 1 ) === 'soon' && $st( '2026-11-10 23:59' ) === 'soon' && $st( '2026-11-11 00:00' ) === 'expired' && $st( '2026-11-02 12:00', 4 ) === 'runs', 'status over time' );
t( Telemetry_Rights::status( prog( 'Far', 1, [ 'rights_end' => '2027-06-01' ] ), at( '2026-11-02 12:00' ), null, $TZ )['state'] === 'ok' && Telemetry_Rights::status( prog( 'None', 1 ) )['state'] === 'none', 'ok and none' );
$idx = Telemetry_Rights::index( [ 'a' => $asset, 'b' => prog( 'No rights', 10 ), 'c' => prog( 'Titled', 5, [ 'url' => '', 'rights_runs' => 1 ] ) ] );
t( Telemetry_Rights::find( $idx, [ 'title' => 'renamed in the schedule', 'url' => $asset['url'] ] ) !== null && Telemetry_Rights::find( $idx, [ 'title' => 'SHOW b', 'url' => 'https://elsewhere/x.m3u8' ] ) !== null
    && Telemetry_Rights::find( $idx, [ 'title' => 'titled', 'url' => '' ] ) !== null && Telemetry_Rights::find( $idx, [ 'title' => 'No rights', 'url' => 'https://cdn.example.com/No%20rights.m3u8' ] ) === null, 'airings match their asset by URL, else by title' );
$evs = Telemetry_Scheduler::build_window( channel( [ 'interstitials_enable' => 'no' ] ), at( '2026-11-09 00:00' ), at( '2026-11-12 00:00' ) )['events'];
$n_b = count( array_filter( $evs, function ( $e ) { return $e['title'] === 'Show B'; } ) );
$v = Telemetry_Rights::violations( $evs, $idx, [], $TZ );
$outside = array_values( array_filter( $v, function ( $x ) { return $x['level'] === 'error'; } ) );
$over    = array_values( array_filter( $v, function ( $x ) { return $x['level'] === 'warn'; } ) );
$n_out = count( array_filter( $evs, function ( $e ) { return $e['title'] === 'Show B' && $e['start_ts'] >= at( '2026-11-11 00:00' ); } ) );
t( count( $outside ) === 1 && $outside[0]['at'] >= at( '2026-11-11 00:00' ) && strpos( $outside[0]['message'], $n_out . ' times' ) !== false, 'airings after the end date are reported once, with the count and first time', json_encode( $outside ) );
t( count( $over ) === 1 && strpos( $over[0]['message'], 'allowed 3 runs' ) !== false && strpos( $over[0]['message'], "$n_b more scheduled" ) !== false, 'the run limit is reported', json_encode( $over ) );
t( $v[0]['level'] === 'error', 'window problems are listed before run limits' );
$v2 = Telemetry_Rights::violations( array_slice( array_values( array_filter( $evs, function ( $e ) { return $e['title'] === 'Show B'; } ) ), 0, 2 ), $idx, [ Telemetry_Rights::key_of( $asset ) => 1 ], $TZ );
t( ! array_filter( $v2, function ( $x ) { return $x['level'] === 'warn'; } ), '1 aired + 2 scheduled is within 3 runs' );
$v3 = Telemetry_Rights::violations( array_slice( array_values( array_filter( $evs, function ( $e ) { return $e['title'] === 'Show B'; } ) ), 0, 2 ), $idx, [ Telemetry_Rights::key_of( $asset ) => 2 ], $TZ );
t( count( array_filter( $v3, function ( $x ) { return $x['level'] === 'warn'; } ) ) === 1, '2 aired + 2 scheduled is over 3 runs' );
t( Telemetry_Rights::violations( $evs, [], [], $TZ ) === [], 'no rights anywhere, no work' );

/* ---------------------------------------------------------------- as-run log */
$dir = sys_get_temp_dir() . '/tm-asrun-' . getmypid(); @mkdir( $dir );
$w = function ( $text ) use ( $dir ) { $f = "$dir/log.csv"; file_put_contents( $f, $text ); return $f; };
$L = Telemetry_AsRun::parse_log( $w( "\xEF\xBB\xBFDate,Time,Title,Duration\n2026-11-09,00:00:00,Show A,00:50:00\n2026-11-09,00:50:30,\"Show, B\",2400\n2026-11-09,,No time,60\n,01:00:00,No date,60\n2026-11-09,02:00:00,,60\n" ), $TZ );
t( $L['error'] === '' && count( $L['rows'] ) === 2 && $L['skipped'] === 3, 'date + time columns; rows without a time, a date or a title are skipped', json_encode( $L ) );
t( $L['rows'][0]['start_ts'] === at( '2026-11-09 00:00:00' ) && $L['rows'][0]['duration'] === 3000 && $L['rows'][1]['title'] === 'Show, B' && $L['rows'][1]['duration'] === 2400, 'times are read in the site time zone; durations as HH:MM:SS or seconds' );
$L = Telemetry_AsRun::parse_log( $w( "Start (UTC),Name,End\n2026-11-09 06:00:00,Show A,2026-11-09 06:50:00\n2026-11-09T07:00:00Z,Show B,\n" ), $TZ );
t( count( $L['rows'] ) === 2 && $L['rows'][0]['start_ts'] === at( '2026-11-09 00:00:00' ) && $L['rows'][0]['duration'] === 3000 && $L['rows'][1]['start_ts'] === at( '2026-11-09 01:00:00' ) && $L['rows'][1]['duration'] === 0, 'a UTC start column with an end time', json_encode( $L['rows'] ) );
$L = Telemetry_AsRun::parse_log( $w( "Start Date (UTC),Start Time (UTC),Duration (Sec),Title,Category\n2026-11-09,06:00:00,3000,Show A,feature\n" ), $TZ );
t( count( $L['rows'] ) === 1 && $L['rows'][0]['start_ts'] === at( '2026-11-09 00:00:00' ), 'Telemetry\'s own CSV rundown can be read back as a log', json_encode( $L ) );
$L = Telemetry_AsRun::parse_log( $w( "Date,Time,Title,End\n2026-11-09,23:30:00,Late Show,00:15:00\n" ), $TZ );
t( count( $L['rows'] ) === 1 && $L['rows'][0]['duration'] === 2700, 'an end time past midnight', json_encode( $L['rows'] ) );
t( Telemetry_AsRun::parse_log( $w( "Foo,Bar\n1,2\n" ), $TZ )['error'] !== '' && Telemetry_AsRun::parse_log( $w( "Title,Start\n" ), $TZ )['error'] !== '' && Telemetry_AsRun::parse_log( "$dir/missing.csv", $TZ )['error'] !== '', 'unusable logs say why' );
t( Telemetry_AsRun::span( 45 ) === '45s' && Telemetry_AsRun::span( 75 ) === '1m 15s' && Telemetry_AsRun::span( 3720 ) === '1h 2m', 'span()' );
@unlink( "$dir/log.csv" ); @rmdir( $dir );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
