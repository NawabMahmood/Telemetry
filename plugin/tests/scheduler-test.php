<?php
/**
 * Scheduler tests. Run from the plugin folder:  php tests/scheduler-test.php
 * No WordPress needed; the few WP functions the scheduler touches are stubbed.
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ . '/' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';

$failures = 0; $passes = 0;
function check( $cond, $label ) {
    global $failures, $passes;
    if ( $cond ) { $passes++; return; }
    $failures++; echo "FAIL: $label\n";
}
function prog( $title, $mins, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => "https://x/$title.m3u8" ], $extra ); }
function channel( $over = [] ) {
    return array_merge( [
        'start_date' => '2026-11-02', 'start_time' => '00:00:00', 'days' => 1, 'block_duration_hours' => 4,
        'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15,
        'programs' => [], 'broll' => [], 'interstitials' => [],
    ], $over );
}
function contiguous( $r ) {
    $prev = $r['start_ts'];
    foreach ( $r['events'] as $e ) {
        if ( $e['start_ts'] !== $prev ) return "hole/overlap at {$e['start_ts']} (expected $prev) [{$e['title']}]";
        if ( $e['duration'] <= 0 || $e['end_ts'] - $e['start_ts'] !== $e['duration'] ) return "bad duration on {$e['title']}";
        $prev = $e['end_ts'];
    }
    return $prev === $r['end_ts'] ? true : "ends at $prev, expected {$r['end_ts']}";
}
function kinds( $r ) { return array_column( $r['events'], 'kind' ); }

// 1. B-roll off: explicit gap fills the block, no holes, and the M3U8-relevant content order is unchanged.
$r = Telemetry_Scheduler::build( channel( [ 'programs' => [ prog( 'A', 50 ), prog( 'B', 50 ) ] ] ) );
check( contiguous( $r ) === true, '1 contiguous: ' . contiguous( $r ) );
check( array_slice( kinds( $r ), 0, 3 ) === [ 'program', 'program', 'gap' ], '1 block shape A,B,gap' );
check( $r['events'][2]['duration'] === 140 * 60, '1 gap is 2h20m' );
check( $r['events'][3]['start_ts'] === $r['start_ts'] + 4 * 3600, '1 block 2 starts at 04:00' );
check( count( $r['events'] ) === 18, '1 six blocks x 3 events' );
check( $r['first_block']['run_secs'] === 100 * 60, '1 run time 100m' );

// 2. B-roll on: rotating fill, last piece truncated, rotation continues across blocks.
$r = Telemetry_Scheduler::build( channel( [ 'broll_enable' => 'yes', 'programs' => [ prog( 'A', 198 ) ], 'broll' => [ prog( 'X', 15 ), prog( 'Y', 10 ) ] ] ) );
check( contiguous( $r ) === true, '2 contiguous' );
$block0 = array_values( array_filter( $r['events'], function ( $e ) { return $e['block'] === 0; } ) );
check( array_column( $block0, 'title' ) === [ 'A', 'X', 'Y', 'X', 'Y' ], '2 fill order' );
check( end( $block0 )['duration'] === 2 * 60 && end( $block0 )['truncated'], '2 last fill truncated to 2m' );
$block1 = array_values( array_filter( $r['events'], function ( $e ) { return $e['block'] === 1; } ) );
check( $block1[1]['title'] === 'X', '2 rotation continues in block 1' );
check( ! in_array( 'gap', kinds( $r ), true ), '2 no gaps when B-roll fills' );

// 3. Interstitials play straight after a program: an ad after 15 min of programs, a promo after 30; counted in run time.
$r = Telemetry_Scheduler::build( channel( [ 'interstitials_enable' => 'yes', 'programs' => [ prog( 'A', 20 ), prog( 'B', 20 ), prog( 'C', 20 ) ],
    'interstitials' => [ prog( 'Ad', 1, [ 'category' => 'commercial' ] ), prog( 'Promo', 0.5, [ 'category' => 'promo' ] ) ] ] ), [ 'max_blocks' => 1 ] );
check( array_column( $r['events'], 'title' ) === [ 'A', 'Ad', 'B', 'Ad', 'Promo', 'C', 'Ad', 'Off Air' ], '3 order: ' . implode( ',', array_column( $r['events'], 'title' ) ) );
check( $r['first_block']['run_secs'] === 60 * 60 + 60 + 60 + 30 + 60, '3 run time includes ads' );
check( $r['first_block']['rows'][2]['start'] === 40 * 60 + 150, '3 row C start offset' );

// 3b. B-roll in the sequence is filler: program → ads → B-roll, with no breaks inside the filler.
$r = Telemetry_Scheduler::build( channel( [ 'interstitials_enable' => 'yes', 'promo_interval' => 30, 'commercial_interval' => 15,
    'programs' => [ prog( 'A', 50 ), prog( 'F1', 5, [ 'category' => 'broll' ] ), prog( 'F2', 5, [ 'category' => 'broll' ] ), prog( 'F3', 4, [ 'category' => 'broll' ] ), prog( 'B', 20 ) ],
    'interstitials' => [ prog( 'Ad', 0.5, [ 'category' => 'commercial' ] ), prog( 'Promo', 0.25, [ 'category' => 'promo' ] ) ] ] ), [ 'max_blocks' => 1 ] );
check( array_slice( array_column( $r['events'], 'title' ), 0, 7 ) === [ 'A', 'Ad', 'Promo', 'F1', 'F2', 'F3', 'B' ], '3b order: ' . implode( ',', array_column( $r['events'], 'title' ) ) );
check( $r['first_block']['rows'][4]['start'] === 50 * 60 + 45 + 14 * 60, '3b B starts right after the filler' );

// 3c. Ad / promo rows placed in the sequence are the break: no automatic one on top, aired as interstitials.
$r = Telemetry_Scheduler::build( channel( [ 'interstitials_enable' => 'yes', 'promo_interval' => 30, 'commercial_interval' => 15,
    'programs' => [ prog( 'A', 50 ), prog( 'MyAd', 0.5, [ 'category' => 'commercial' ] ), prog( 'MyPromo', 0.25, [ 'category' => 'promo' ] ), prog( 'F1', 9.25, [ 'category' => 'broll' ] ), prog( 'B', 10 ), prog( 'C', 10 ) ],
    'interstitials' => [ prog( 'Ad', 0.5, [ 'category' => 'commercial' ] ), prog( 'Promo', 0.25, [ 'category' => 'promo' ] ) ] ] ), [ 'max_blocks' => 1 ] );
check( array_slice( array_column( $r['events'], 'title' ), 0, 8 ) === [ 'A', 'MyAd', 'MyPromo', 'F1', 'B', 'C', 'Ad', 'Off Air' ], '3c order: ' . implode( ',', array_column( $r['events'], 'title' ) ) );
check( array_slice( array_column( $r['events'], 'kind' ), 0, 4 ) === [ 'program', 'interstitial', 'interstitial', 'program' ], '3c sequence ads air as interstitials' );
check( $r['first_block']['rows'][4]['start'] === 3600, '3c B starts at the top of the hour' );

// 4. Locked item with early content: gap before it, starts exactly on time.
$r = Telemetry_Scheduler::build( channel( [ 'programs' => [ prog( 'A', 30 ), prog( 'News', 30, [ 'locked' => 'true', 'time' => '01:00:00' ] ), prog( 'B', 30 ) ] ] ), [ 'max_blocks' => 1 ] );
check( contiguous( $r ) === true, '4 contiguous' );
check( array_column( $r['events'], 'title' ) === [ 'A', 'Off Air', 'News', 'B', 'Off Air' ], '4 order' );
check( $r['events'][2]['start_ts'] === $r['start_ts'] + 3600, '4 News at 01:00' );
check( $r['first_block']['rows'][1]['gap_before'] === 1800, '4 gap_before 30m' );

// 5. Locked item with content running long: previous item cut, warning issued.
$r = Telemetry_Scheduler::build( channel( [ 'programs' => [ prog( 'A', 70 ), prog( 'News', 30, [ 'locked' => 'true', 'time' => '01:00:00' ] ) ] ] ), [ 'max_blocks' => 1 ] );
check( contiguous( $r ) === true, '5 contiguous' );
check( $r['events'][0]['duration'] === 3600 && $r['events'][0]['truncated'], '5 A cut to 60m' );
check( $r['events'][1]['start_ts'] === $r['start_ts'] + 3600, '5 News at 01:00' );
check( $r['first_block']['rows'][0]['truncated'] && $r['first_block']['rows'][1]['cuts_previous'], '5 row flags' );
check( count( $r['warnings'] ) === 1, '5 one warning' );

// 6. Locked time relative to the anchor; 24h block = same wall-clock time every day.
$r = Telemetry_Scheduler::build( channel( [ 'start_time' => '06:00:00', 'days' => 3, 'block_duration_hours' => 24,
    'programs' => [ prog( 'A', 60 ), prog( 'Prime', 60, [ 'locked' => 'true', 'time' => '20:00:00' ] ) ] ] ) );
check( contiguous( $r ) === true, '6 contiguous' );
$tz = new DateTimeZone( 'America/Chicago' );
$primes = array_values( array_filter( $r['events'], function ( $e ) { return $e['title'] === 'Prime'; } ) );
check( count( $primes ) === 3, '6 three airings' );
foreach ( $primes as $p ) check( ( new DateTime( '@' . $p['start_ts'] ) )->setTimezone( $tz )->format( 'H:i' ) === '20:00', '6 Prime at 20:00 local' );

// 7. Sequence longer than the block: warning, next block starts when content ends.
$r = Telemetry_Scheduler::build( channel( [ 'programs' => [ prog( 'A', 150 ), prog( 'B', 120 ) ] ] ) );
check( contiguous( $r ) === true, '7 contiguous' );
check( $r['events'][2]['start_ts'] === $r['start_ts'] + 270 * 60, '7 block 2 starts at 04:30' );
check( count( $r['warnings'] ) === 1, '7 overrun warning' );

// 8. Empty sequence → off air all day (no infinite loop, no placeholder program).
$r = Telemetry_Scheduler::build( channel() );
check( contiguous( $r ) === true, '8 contiguous' );
check( array_unique( kinds( $r ) ) === [ 'gap' ], '8 all gap' );

// 9. Window filter (used by the EPG grid).
$r = Telemetry_Scheduler::build( channel( [ 'days' => 2, 'programs' => [ prog( 'A', 60 ) ] ] ), [ 'window_start' => strtotime( '2026-11-03 00:00:00 America/Chicago' ), 'window_end' => strtotime( '2026-11-04 00:00:00 America/Chicago' ) ] );
check( count( $r['events'] ) === 12 && $r['events'][0]['title'] === 'A', '9 window has day 2 only' );

// 10. Input parsing.
check( Telemetry_Scheduler::parse_duration( '01:00:00' ) === 3600, '10 HH:MM:SS' );
check( Telemetry_Scheduler::parse_duration( '05:30' ) === 330, '10 MM:SS' );
check( Telemetry_Scheduler::parse_duration( '90' ) === 90, '10 bare number is seconds' );
check( Telemetry_Scheduler::parse_clock( '7:05' ) === 7 * 3600 + 300, '10 clock' );
$n = Telemetry_Scheduler::normalize_input( [ [ 'title' => ' <b>Hi</b> ', 'duration' => '00:10:00', 'time' => '13:00', 'locked' => 'true' ], [ 'title' => '', 'duration' => '10' ] ], true );
check( count( $n ) === 1 && $n[0]['title'] === 'Hi' && $n[0]['time'] === '13:00:00' && $n[0]['locked'] === 'true', '10 normalize' );

// 11. Fuzz: random channels must always produce a hole-free timeline and honour locks.
mt_srand( 42 );
for ( $t = 0; $t < 400; $t++ ) {
    $progs = [];
    for ( $i = 0, $n = mt_rand( 0, 8 ); $i < $n; $i++ ) {
        $extra = mt_rand( 0, 4 ) === 0 ? [ 'locked' => 'true', 'time' => sprintf( '%02d:%02d:00', mt_rand( 0, 23 ), mt_rand( 0, 59 ) ) ] : [];
        $progs[] = prog( "P$i", mt_rand( 0, 120 ) + mt_rand( 0, 59 ) / 60, $extra );
    }
    $c = channel( [
        'start_time' => sprintf( '%02d:%s:00', mt_rand( 0, 23 ), mt_rand( 0, 1 ) ? '00' : '30' ),
        'days' => mt_rand( 1, 4 ), 'block_duration_hours' => mt_rand( 1, 48 ) / 2,
        'broll_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no', 'interstitials_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no',
        'promo_interval' => mt_rand( 0, 60 ), 'commercial_interval' => mt_rand( 0, 30 ),
        'programs' => $progs,
        'broll' => mt_rand( 0, 1 ) ? [ prog( 'BR1', mt_rand( 1, 30 ) ), prog( 'BR2', mt_rand( 1, 30 ) ) ] : [],
        'interstitials' => [ prog( 'AD', 1, [ 'category' => 'commercial' ] ), prog( 'PR', 0.5, [ 'category' => 'promo' ] ) ],
    ] );
    $r = Telemetry_Scheduler::build( $c );
    $ok = contiguous( $r );
    check( $ok === true, "11 fuzz #$t contiguous: $ok" );
    $p = Telemetry_Scheduler::build( $c, [ 'max_blocks' => 1 ] );
    check( contiguous( $p ) === true, "11 fuzz #$t preview contiguous" );
}

// 12. Daylight saving (America/Chicago): locked items and block edges keep their wall-clock time.
$tzc   = new DateTimeZone( 'America/Chicago' );
$local = function ( $ts, $f = 'Y-m-d H:i' ) use ( $tzc ) { return ( new DateTime( '@' . $ts ) )->setTimezone( $tzc )->format( $f ); };
$locks = function ( $r, $title ) use ( $local ) {
    $out = [];
    foreach ( $r['events'] as $e ) if ( $e['title'] === $title ) $out[] = $local( $e['start_ts'] );
    return $out;
};
$news = function ( $time ) { return prog( 'News', 30, [ 'locked' => 'true', 'time' => $time ] ); };

// 12a. Fall back (Sun Nov 1 2026): 18:00 lock stays at 18:00; the changeover day's block is 25 hours.
$r = Telemetry_Scheduler::build( channel( [ 'start_date' => '2026-10-30', 'days' => 5, 'block_duration_hours' => 24, 'programs' => [ prog( 'A', 60 ), $news( '18:00:00' ) ] ] ) );
check( contiguous( $r ) === true, '12a contiguous: ' . contiguous( $r ) );
check( $locks( $r, 'News' ) === [ '2026-10-30 18:00', '2026-10-31 18:00', '2026-11-01 18:00', '2026-11-02 18:00', '2026-11-03 18:00' ], '12a fall-back locks: ' . implode( ', ', $locks( $r, 'News' ) ) );
$starts = [];
foreach ( $r['events'] as $e ) if ( ! isset( $starts[ $e['block'] ] ) ) $starts[ $e['block'] ] = $e['start_ts'];
check( array_map( $local, $starts ) === [ '2026-10-30 00:00', '2026-10-31 00:00', '2026-11-01 00:00', '2026-11-02 00:00', '2026-11-03 00:00' ], '12a blocks start at local midnight' );
check( $starts[3] - $starts[2] === 25 * 3600, '12a Nov 1 block is 25h' );
check( $local( $r['end_ts'] ) === '2026-11-04 00:00', '12a ends at local midnight' );

// 12b. Spring forward (Sun Mar 14 2027): 23-hour day, lock stays at 18:00.
$r = Telemetry_Scheduler::build( channel( [ 'start_date' => '2027-03-12', 'days' => 4, 'block_duration_hours' => 24, 'broll_enable' => 'yes', 'broll' => [ prog( 'BR', 7 ) ], 'programs' => [ prog( 'A', 60 ), $news( '18:00:00' ) ] ] ) );
check( contiguous( $r ) === true, '12b contiguous: ' . contiguous( $r ) );
check( $locks( $r, 'News' ) === [ '2027-03-12 18:00', '2027-03-13 18:00', '2027-03-14 18:00', '2027-03-15 18:00' ], '12b spring-forward locks: ' . implode( ', ', $locks( $r, 'News' ) ) );
$starts = [];
foreach ( $r['events'] as $e ) if ( ! isset( $starts[ $e['block'] ] ) ) $starts[ $e['block'] ] = $e['start_ts'];
check( $starts[3] - $starts[2] === 23 * 3600, '12b Mar 14 block is 23h' );

// 12c. 4-hour blocks keep the 00/04/08/12/16/20 grid on both sides of each change.
foreach ( [ '2026-10-31', '2027-03-13' ] as $d ) {
    $r = Telemetry_Scheduler::build( channel( [ 'start_date' => $d, 'days' => 2, 'block_duration_hours' => 4, 'programs' => [ prog( 'A', 50 ), $news( '02:30:00' ) ] ] ) );
    check( contiguous( $r ) === true, "12c $d contiguous" );
    $bad = [];
    $seen = [];
    foreach ( $r['events'] as $e ) {
        if ( isset( $seen[ $e['block'] ] ) ) continue;
        $seen[ $e['block'] ] = true;
        $hm = $local( $e['start_ts'], 'H:i' );
        if ( ! in_array( $hm, [ '00:00', '04:00', '08:00', '12:00', '16:00', '20:00' ], true ) ) $bad[] = $local( $e['start_ts'] );
    }
    check( empty( $bad ) && count( $seen ) === 12, "12c $d block grid: " . implode( ', ', $bad ) );
    $wrong = array_filter( $locks( $r, 'News' ), function ( $t ) { return ! in_array( substr( $t, 11 ), [ '02:30', '06:30', '10:30', '14:30', '18:30', '22:30' ], true ); } );
    // 02:30 doesn't exist on Mar 14; it airs at 03:30 CDT, the same elapsed time.
    $wrong = array_diff( $wrong, [ '2027-03-14 03:30' ] );
    check( empty( $wrong ), "12c $d locks on the half hour: " . implode( ', ', $wrong ) );
}

// 12d. A lock inside the repeated hour (01:30 on Nov 1) airs once, at the first 01:30.
$r = Telemetry_Scheduler::build( channel( [ 'start_date' => '2026-10-31', 'days' => 3, 'block_duration_hours' => 24, 'programs' => [ prog( 'A', 30 ), $news( '01:30:00' ) ] ] ) );
check( contiguous( $r ) === true, '12d contiguous' );
check( array_map( function ( $t ) { return substr( $t, 11 ); }, $locks( $r, 'News' ) ) === [ '01:30', '01:30', '01:30' ], '12d 01:30 each day' );

// 12e. wall_add edge cases.
$cdt130 = ( new DateTime( '2026-11-01 01:30:00', $tzc ) )->getTimestamp();   // first 01:30 (CDT)
$cst130 = $cdt130 + 3600;                                                   // second 01:30 (CST)
check( Telemetry_Scheduler::wall_add( $cst130, 600, $tzc ) === $cst130 + 600, '12e second 01:30 + 10m stays after it' );
check( Telemetry_Scheduler::wall_add( $cdt130, 1800, $tzc ) === $cdt130 + 5400, '12e 01:30 CDT + 30m wall = 02:00 CST' );
check( Telemetry_Scheduler::wall_add( $cst130, 0, $tzc ) === $cst130, '12e +0 is a no-op' );
$m14 = ( new DateTime( '2027-03-14 01:30:00', $tzc ) )->getTimestamp();
check( Telemetry_Scheduler::wall_add( $m14, 3600, $tzc ) === $m14 + 3600, '12e spring gap: same elapsed time' );
$utc = new DateTimeZone( 'UTC' );
check( Telemetry_Scheduler::wall_add( 1000, 86400, $utc ) === 87400, '12e UTC is plain addition' );

// 12f. Fuzz across both changes: never a hole or overlap, overruns included.
mt_srand( 20261101 );
for ( $t = 0; $t < 60; $t++ ) {
    $progs = [];
    $n = mt_rand( 1, 6 );
    for ( $i = 0; $i < $n; $i++ ) {
        $progs[] = mt_rand( 0, 3 ) ? prog( "P$i", mt_rand( 5, 200 ) ) : prog( "L$i", mt_rand( 5, 90 ), [ 'locked' => 'true', 'time' => sprintf( '%02d:%02d:00', mt_rand( 0, 23 ), mt_rand( 0, 59 ) ) ] );
    }
    $c = channel( [
        'start_date' => $t % 2 ? '2026-10-30' : '2027-03-12', 'start_time' => sprintf( '%02d:00:00', mt_rand( 0, 23 ) ), 'days' => 4,
        'block_duration_hours' => [ 1, 2, 4, 6, 8, 12, 24 ][ mt_rand( 0, 6 ) ],
        'broll_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no', 'interstitials_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no',
        'programs' => $progs, 'broll' => [ prog( 'BR', mt_rand( 1, 20 ) ) ],
        'interstitials' => [ prog( 'AD', 1, [ 'category' => 'commercial' ] ), prog( 'PR', 0.5, [ 'category' => 'promo' ] ) ],
    ] );
    $ok = contiguous( Telemetry_Scheduler::build( $c ) );
    check( $ok === true, "12f DST fuzz #$t contiguous: $ok" );
}

// 13. Rolling window: the same events as a full build, without keeping the past in memory.
$strip = function ( $evs ) { return array_map( function ( $e ) { unset( $e['block'] ); return $e; }, $evs ); };
for ( $t = 0; $t < 40; $t++ ) {
    mt_srand( 900 + $t );
    $progs = [];
    for ( $i = 0, $n = mt_rand( 1, 8 ); $i < $n; $i++ ) {
        $progs[] = mt_rand( 0, 3 ) ? prog( "P$i", mt_rand( 5, 120 ) ) : prog( "L$i", mt_rand( 5, 60 ), [ 'locked' => 'true', 'time' => sprintf( '%02d:%02d:00', mt_rand( 0, 23 ), mt_rand( 0, 59 ) ) ] );
    }
    $c = channel( [
        'start_date' => '2026-09-01', 'start_time' => sprintf( '%02d:00:00', mt_rand( 0, 23 ) ), 'days' => 120,
        'block_duration_hours' => [ 1, 4, 6, 24 ][ mt_rand( 0, 3 ) ],
        'broll_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no', 'interstitials_enable' => mt_rand( 0, 1 ) ? 'yes' : 'no',
        'promo_interval' => mt_rand( 0, 40 ), 'commercial_interval' => mt_rand( 0, 30 ),
        'programs' => $progs, 'broll' => [ prog( 'BR', mt_rand( 1, 20 ) ), prog( 'BR2', mt_rand( 1, 9 ) ) ],
        'interstitials' => [ prog( 'AD', 1, [ 'category' => 'commercial' ] ), prog( 'PR', 0.5, [ 'category' => 'promo' ] ) ],
    ] );
    $from  = strtotime( '2026-11-20 13:17:00 America/Chicago' );
    $until = $from + 3 * 86400;
    $full  = array_values( array_filter( Telemetry_Scheduler::build( $c )['events'], function ( $e ) use ( $from, $until ) { return $e['end_ts'] > $from && $e['start_ts'] < $until; } ) );
    $roll  = Telemetry_Scheduler::build( $c, [ 'from' => $from, 'until' => $until ] );
    check( $strip( $roll['events'] ) === $strip( $full ), "13a rolling #$t matches full build" );
    // Resuming from the checkpoint gives the same answer later on.
    $later = $from + 86400;
    $a = Telemetry_Scheduler::build( $c, [ 'from' => $later, 'until' => $later + 86400 ] );
    $b = Telemetry_Scheduler::build( $c, [ 'from' => $later, 'until' => $later + 86400, 'resume' => $roll['checkpoint'] ] );
    check( $roll['checkpoint'] === null || $strip( $a['events'] ) === $strip( $b['events'] ), "13b resume #$t matches" );
    // A checkpoint from a different channel is ignored.
    $c2 = $c; $c2['promo_interval']++;
    $x = Telemetry_Scheduler::build( $c2, [ 'from' => $later, 'until' => $later + 86400 ] );
    $y = Telemetry_Scheduler::build( $c2, [ 'from' => $later, 'until' => $later + 86400, 'resume' => $roll['checkpoint'] ] );
    check( $strip( $x['events'] ) === $strip( $y['events'] ), "13c foreign checkpoint ignored #$t" );
}

// 14. An old channel: the window still reaches today, and memory stays small.
$old = channel( [ 'start_date' => '2024-01-01', 'days' => 7, 'interstitials_enable' => 'yes', 'promo_interval' => 10, 'commercial_interval' => 5,
    'programs' => array_map( function ( $i ) { return prog( "S$i", 5 ); }, range( 1, 40 ) ),
    'interstitials' => [ prog( 'AD', 0.5, [ 'category' => 'commercial' ] ), prog( 'PR', 0.25, [ 'category' => 'promo' ] ) ] ] );
$now = strtotime( '2026-11-01 12:00:00 America/Chicago' );
list( $gf, $gu ) = Telemetry_Scheduler::guide_window( $old, $now );
$m0 = memory_get_usage();
$r  = Telemetry_Scheduler::build( $old, [ 'from' => $gf, 'until' => $gu ] );
check( ! empty( $r['events'] ) && $r['events'][0]['start_ts'] <= $gf && end( $r['events'] )['end_ts'] >= $gu, '14a guide covers today + 7 days for a 3-year-old channel' );
check( memory_get_usage() - $m0 < 40 * 1048576, '14b memory stays bounded' );
check( ! in_array( 'Schedule stopped early: too many events.', $r['warnings'], true ), '14c no event cap' );
check( $gf === strtotime( '2026-11-01 00:00:00 America/Chicago' ), '14d guide starts at local midnight' );

// 15. Checkpoints: every caller reuses them, whatever order they run in.
$GLOBALS['tr'] = [];
function get_transient( $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
function set_transient( $k, $v, $e = 0 ) { $GLOBALS['tr'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['tr'][ $k ] ); return true; }
$aged = channel( [ 'key' => 'aged', 'start_date' => '2021-11-01', 'days' => 7, 'block_duration_hours' => 1, 'interstitials_enable' => 'yes', 'promo_interval' => 5, 'commercial_interval' => 3,
    'programs' => array_map( function ( $i ) { return prog( "S$i", 2 ); }, range( 1, 20 ) ),
    'interstitials' => [ prog( 'AD', 0.5, [ 'category' => 'commercial' ] ), prog( 'PR', 0.25, [ 'category' => 'promo' ] ) ] ] );
$now = strtotime( '2026-11-01 15:20:00 America/Chicago' );
$timed = function ( $fn ) { $t = microtime( true ); $r = $fn(); return [ $r, microtime( true ) - $t ]; };
list( $gf, $gu ) = Telemetry_Scheduler::guide_window( $aged, $now );
list( $g1, $cold ) = $timed( function () use ( $aged, $gf, $gu ) { return Telemetry_Scheduler::build_window( $aged, $gf, $gu ); } );
Telemetry_Scheduler::build_window( $aged, $now, $now + 48 * 3600 );                       // MediaTailor / on-air
Telemetry_Scheduler::build_window( $aged, strtotime( '2031-01-01' ), strtotime( '2031-01-02' ) ); // a far-future grid date
list( $g2, $warm ) = $timed( function () use ( $aged, $gf, $gu ) { return Telemetry_Scheduler::build_window( $aged, $gf, $gu ); } );
list( $n2, $warm_now ) = $timed( function () use ( $aged, $now ) { return Telemetry_Scheduler::build_window( $aged, $now + 3600, $now + 7200 ); } );
check( $strip( $g1['events'] ) === $strip( $g2['events'] ), '15a guide identical after other callers' );
check( $warm < $cold / 5, sprintf( '15b guide reuses a checkpoint after other callers (cold %.3fs, warm %.3fs)', $cold, $warm ) );
check( $warm_now < $cold / 5, sprintf( '15c now-window reuses a checkpoint after a future grid date (%.3fs)', $warm_now ) );
$full = Telemetry_Scheduler::build( $aged, [ 'from' => $now + 3600, 'until' => $now + 7200 ] );
check( $strip( $n2['events'] ) === $strip( $full['events'] ), '15d resumed window matches a fresh build' );
$box = reset( $GLOBALS['tr'] );
check( count( $GLOBALS['tr'] ) === 1 && count( $box['list'] ) <= Telemetry_Scheduler::MAX_CHECKPOINTS, '15e one transient per channel, bounded' );
$edited = $aged; $edited['promo_interval'] = 6;
Telemetry_Scheduler::build_window( $edited, $gf, $gu );
check( count( $GLOBALS['tr'] ) === 1 && reset( $GLOBALS['tr'] )['sig'] === Telemetry_Scheduler::signature( $edited ), '15f an edit replaces the old checkpoints' );
Telemetry_Scheduler::forget_checkpoints( 'aged' );
check( count( $GLOBALS['tr'] ) === 0, '15g forget_checkpoints' );

// 16. A zero start date (stored by old versions) is treated as today, quickly, with a warning.
//     "Today" is the real date, so the window is too (a fixed date stops matching once it's past).
$real_now = time();
list( $z, $zt ) = $timed( function () use ( $real_now ) { return Telemetry_Scheduler::build( channel( [ 'start_date' => '0000-00-00', 'programs' => [ prog( 'A', 30 ) ] ] ), [ 'from' => $real_now, 'until' => $real_now + 86400 ] ); } );
check( $zt < 1 && ! empty( $z['events'] ) && strpos( implode( ' ', $z['warnings'] ), "start date isn't valid" ) !== false, sprintf( '16 zero start date handled (%.3fs)', $zt ) );

// 17. A channel that starts in the future still publishes its first `days` days.
$fut = channel( [ 'start_date' => '2026-11-20', 'days' => 7, 'programs' => [ prog( 'A', 30 ) ] ] );
list( $ff, $fu ) = Telemetry_Scheduler::guide_window( $fut, $now );
$fe = Telemetry_Scheduler::build( $fut, [ 'from' => $ff, 'until' => $fu ] )['events'];
check( ! empty( $fe ) && $fe[0]['start_ts'] === strtotime( '2026-11-20 00:00:00 America/Chicago' ) && end( $fe )['end_ts'] >= strtotime( '2026-11-27 00:00:00 America/Chicago' ), '17 future-start channel guide covers start + days' );

// ---- 18. Stream addresses: spaces and non-ASCII are encoded, not dropped ----
check( Telemetry_Scheduler::clean_url( ' https://cdn.test/My Show/ep 1.m3u8 ' ) === 'https://cdn.test/My%20Show/ep%201.m3u8', '18 spaces in a URL are percent-encoded' );
check( Telemetry_Scheduler::clean_url( "https://cdn.test/\u{e9}t\u{e9}.m3u8" ) === 'https://cdn.test/%C3%A9t%C3%A9.m3u8', '18 non-ASCII in a URL is percent-encoded' );
check( Telemetry_Scheduler::clean_url( 'https://cdn.test/a%20b.m3u8?x=1&y=2' ) === 'https://cdn.test/a%20b.m3u8?x=1&y=2', '18 an already-encoded URL is unchanged' );
check( Telemetry_Scheduler::clean_url( 'javascript:alert(1)' ) === '' && Telemetry_Scheduler::clean_url( '//evil.test/x' ) === '' && Telemetry_Scheduler::clean_url( '/wp-content/x.m3u8' ) === '/wp-content/x.m3u8', '18 only http(s) and site paths are kept' );
$nu = Telemetry_Scheduler::normalize_input( [ [ 'title' => 'T', 'duration' => '00:10:00', 'url' => 'https://cdn.test/a b.m3u8' ] ] );
check( $nu[0]['url'] === 'https://cdn.test/a%20b.m3u8', '18 normalize_input uses the same rule' );

// ---- 19. Series slots: the next episode each time the sequence reaches the slot ----
$lib = [
    'x' => [ 'title' => 'Zed E3', 'duration' => 1500, 'series' => 'Zed  Show', 'episode_num' => 'S1E3', 'url' => 'https://x/z3.m3u8' ],
    'y' => [ 'title' => 'Zed E1', 'duration' => 1200, 'series' => 'zed show', 'episode_num' => 'S1E1', 'url' => 'https://x/z1.m3u8' ],
    'z' => [ 'title' => 'Zed E10', 'duration' => 1800, 'series' => 'Zed Show', 'episode_num' => 'S1E10', 'url' => 'https://x/z10.m3u8' ],
    'w' => [ 'title' => 'Other', 'duration' => 600, 'series' => 'Other', 'url' => 'https://x/o.m3u8' ],
    'n' => [ 'title' => 'No length', 'duration' => 0, 'series' => 'Zed Show' ],
];
$sc = Telemetry_Scheduler::attach_series( channel( [ 'block_duration_hours' => 1, 'programs' => [ prog( 'Zed slot', 30, [ 'series' => 'Zed Show' ] ), prog( 'Fixed', 10 ) ] ] ), $lib );
check( array_column( $sc['series']['zed show'], 'title' ) === [ 'Zed E1', 'Zed E3', 'Zed E10' ] && count( $sc['series'] ) === 1, '19 episodes: same series whatever the case or spacing, in season/episode order (E10 after E3), only the series in use' );
$s0  = strtotime( '2026-11-02 00:00:00 America/Chicago' );
$all = Telemetry_Scheduler::build_window( $sc, $s0, $s0 + 5 * 3600 )['events'];
$eps = array_values( array_filter( $all, function ( $e ) { return $e['source_index'] === 0; } ) );
check( array_column( $eps, 'title' ) === [ 'Zed E1', 'Zed E3', 'Zed E10', 'Zed E1', 'Zed E3' ], '19 each block plays the next episode, then wraps round: ' . implode( ', ', array_column( $eps, 'title' ) ) );
check( array_column( $eps, 'duration' ) === [ 1200, 1500, 1800, 1200, 1500 ] && $eps[1]['url'] === 'https://x/z3.m3u8', '19 the slot takes the episode\'s own length and stream' );
check( $eps[1]['start_ts'] === $s0 + 3600 && $all[1]['title'] === 'Fixed' && $all[1]['start_ts'] === $s0 + 1200, '19 the rest of the sequence follows the episode' );
$late = Telemetry_Scheduler::build_window( $sc, $s0 + 3 * 3600 + 60, $s0 + 4 * 3600 )['events'];
check( $late[0]['title'] === 'Zed E1' && $late[0]['start_ts'] === $s0 + 3 * 3600, '19 a later window agrees on which episode is airing' );
check( Telemetry_Scheduler::signature( $sc ) !== Telemetry_Scheduler::signature( Telemetry_Scheduler::attach_series( $sc, array_slice( $lib, 0, 2, true ) ) ), '19 a change to the episodes changes the signature, so old checkpoints are dropped' );
$none = Telemetry_Scheduler::build( Telemetry_Scheduler::attach_series( channel( [ 'programs' => [ prog( 'Lonely', 30, [ 'series' => 'Nothing Here' ] ) ] ] ), $lib ), [ 'max_blocks' => 1 ] );
check( $none['events'][0]['title'] === 'Lonely' && count( array_filter( $none['warnings'], function ( $w ) { return strpos( $w, 'no episodes' ) !== false; } ) ) === 1, '19 a series with no episodes plays the row itself, with a warning' );
$ni = Telemetry_Scheduler::normalize_input( [ [ 'title' => 'S', 'duration' => '00:30:00', 'series' => ' <b>Zed Show</b> ' ], [ 'title' => 'P', 'duration' => '00:30:00' ] ] );
check( $ni[0]['series'] === 'Zed Show' && ! isset( $ni[1]['series'] ), '19 normalize_input keeps a series name and leaves it off other rows' );

echo "$passes passed, $failures failed\n";
exit( $failures ? 1 : 0 );
