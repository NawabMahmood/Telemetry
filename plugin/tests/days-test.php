<?php
/**
 * Custom day tests. Run from the plugin folder:  php tests/days-test.php
 * No WordPress needed: channels carry their own `custom_days`, so nothing is read
 * from a database.
 */
if ( PHP_SAPI !== 'cli' ) exit;

define( 'ABSPATH', __DIR__ . '/' );
define( 'TELEMETRY_VERSION', 'test' );
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-mediatailor.php';

$failures = 0; $passes = 0;
function check( $cond, $label ) {
    global $failures, $passes;
    if ( $cond ) { $passes++; return; }
    $failures++; echo "FAIL: $label\n";
}
$TZ = new DateTimeZone( 'America/Chicago' );
function at( $s ) { return ( new DateTime( $s, new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp(); }
function prog( $title, $mins, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => "https://x/$title.m3u8" ], $extra ); }
function day_item( $title, $hhmm, $mins, $extra = [] ) {
    list( $h, $m ) = array_map( 'intval', explode( ':', $hhmm ) );
    return array_merge( prog( $title, $mins ), [ 'start' => $h * 3600 + $m * 60 ], $extra );
}
function channel( $over = [] ) {
    return array_merge( [
        'key' => '', 'start_date' => '2026-11-02', 'start_time' => '23:00:00',   // so a regular program runs across midnight
        'days' => 1, 'block_duration_hours' => 24,
        'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15,
        'programs' => [], 'broll' => [], 'interstitials' => [], 'custom_days' => [],
    ], $over );
}
function contiguous( array $events ) {
    for ( $i = 1; $i < count( $events ); $i++ ) {
        if ( $events[ $i ]['start_ts'] !== $events[ $i - 1 ]['end_ts'] ) return 'hole/overlap before "' . $events[ $i ]['title'] . '" at ' . date( 'c', $events[ $i ]['start_ts'] );
    }
    foreach ( $events as $e ) if ( $e['end_ts'] - $e['start_ts'] !== $e['duration'] || $e['duration'] <= 0 ) return 'bad duration on ' . $e['title'];
    return true;
}
function strip( array $events ) { return array_map( function ( $e ) { return [ $e['start_ts'], $e['end_ts'], $e['title'], $e['kind'], (bool) $e['truncated'] ]; }, $events ); }
function between( array $events, $s, $e ) { return array_values( array_filter( $events, function ( $x ) use ( $s, $e ) { return $x['start_ts'] >= $s && $x['start_ts'] < $e; } ) ); }
function titles( array $events ) { return array_column( $events, 'title' ); }

$D  = '2026-11-26';
list( $D0, $DEND ) = Telemetry_Scheduler::day_bounds( $D, $TZ );

// 1. Day bounds, including both daylight-saving changes.
check( $DEND - $D0 === 86400, '1 normal day is 24h' );
list( $f0, $f1 ) = Telemetry_Scheduler::day_bounds( '2026-11-01', $TZ );
check( $f1 - $f0 === 25 * 3600, '1 fall-back day is 25h' );
list( $s0, $s1 ) = Telemetry_Scheduler::day_bounds( '2026-03-08', $TZ );
check( $s1 - $s0 === 23 * 3600, '1 spring-forward day is 23h' );
check( Telemetry_Scheduler::shift_date( '2026-03-01', -2 ) === '2026-02-27', '1 shift_date across a month' );

// The regular schedule: one 90-minute program after another, from Nov 2.
$regular = [ prog( 'Reg A', 90 ), prog( 'Reg B', 60 ), prog( 'Reg C', 45 ) ];

// 2. A custom day replaces its date; other days are untouched.
$base = channel( [ 'programs' => $regular ] );
$ch   = channel( [ 'programs' => $regular, 'custom_days' => [ $D => [ day_item( 'Movie', '08:00', 120 ), day_item( 'Special', '20:00', 60 ) ] ] ] );
$w    = Telemetry_Scheduler::build_window( $ch, $D0 - 86400, $DEND + 86400 );
$wb   = Telemetry_Scheduler::build_window( $base, $D0 - 86400, $DEND + 86400 );
check( contiguous( $w['events'] ) === true, '2 contiguous: ' . contiguous( $w['events'] ) );
$day = between( $w['events'], $D0, $DEND );
$custom = array_values( array_filter( $day, function ( $e ) { return $e['kind'] !== 'gap'; } ) );
check( titles( $custom ) === [ 'Movie', 'Special' ], '2 the day airs only its own items: ' . implode( ',', titles( $custom ) ) );
check( $custom[0]['start_ts'] === at( "$D 08:00" ) && $custom[0]['duration'] === 7200 && $custom[0]['custom_day'] === $D, '2 Movie at 08:00 for 2h, marked as custom' );
check( $custom[1]['start_ts'] === at( "$D 20:00" ), '2 Special at 20:00' );
check( strip( between( $w['events'], $D0 - 86400, $D0 - 3 * 3600 ) ) === strip( between( $wb['events'], $D0 - 86400, $D0 - 3 * 3600 ) ), '2 the day before is unchanged' );
$gaps = array_values( array_filter( $day, function ( $e ) { return $e['kind'] === 'gap'; } ) );
check( count( $gaps ) >= 2 && end( $gaps )['end_ts'] === $DEND, '2 empty time is off air, up to midnight' );

// 3. Carry-in: a regular program playing at midnight finishes when nothing is pinned before it ends.
$carry_reg = between( $wb['events'], $D0 - 3 * 3600, $D0 );
$straddle  = null;
foreach ( $wb['events'] as $e ) if ( $e['start_ts'] < $D0 && $e['end_ts'] > $D0 ) $straddle = $e;
check( $straddle !== null, '3 the regular schedule has a program across midnight (test setup)' );
$c = null;
foreach ( $w['events'] as $e ) if ( $e['start_ts'] < $D0 && $e['end_ts'] > $D0 ) $c = $e;
check( $c && $c['title'] === $straddle['title'] && $c['end_ts'] === $straddle['end_ts'] && ! $c['truncated'], '3 carry-in plays to its end' );
// ...and is cut when an item is pinned before its end.
$ch0 = channel( [ 'programs' => $regular, 'custom_days' => [ $D => [ day_item( 'Midnight Movie', '00:00', 100 ) ] ] ] );
$w0  = Telemetry_Scheduler::build_window( $ch0, $D0 - 7200, $D0 + 7200 );
$c0  = null;
foreach ( $w0['events'] as $e ) if ( $e['start_ts'] < $D0 && $e['end_ts'] >= $D0 ) $c0 = $e;
check( $c0 && $c0['end_ts'] === $D0 && $c0['truncated'], '3 carry-in cut by an item at 00:00' );
check( contiguous( $w0['events'] ) === true, '3 contiguous after cutting the carry-in' );
// B-roll playing at midnight stops at midnight.
$chb = channel( [ 'programs' => [ prog( 'Short', 30 ) ], 'block_duration_hours' => 24, 'broll_enable' => 'yes', 'broll' => [ prog( 'Loop', 50, [ 'category' => 'broll' ] ) ],
    'custom_days' => [ $D => [ day_item( 'Late', '02:00', 30 ) ] ] ] );
$wbb = Telemetry_Scheduler::build_window( $chb, $D0 - 7200, $D0 + 4 * 3600 );
$cb  = null;
foreach ( $wbb['events'] as $e ) if ( $e['start_ts'] < $D0 && $e['end_ts'] >= $D0 ) $cb = $e;
check( $cb && $cb['kind'] === 'broll' && $cb['end_ts'] === $D0, '3 B-roll carry-in stops at midnight' );
check( contiguous( $wbb['events'] ) === true, '3 contiguous with B-roll carry-in' );

// 4. Overlaps: an item that runs into the next one is cut; one hidden completely is left out.
$cho = channel( [ 'custom_days' => [ $D => [ day_item( 'Long', '10:00', 120 ), day_item( 'Interrupt', '11:00', 30 ), day_item( 'Hidden', '15:00', 10 ), day_item( 'Same', '15:00', 20 ) ] ] ] );
$lay = Telemetry_Scheduler::day_layout( $cho['custom_days'][ $D ], $D0, 86400 );
check( array_column( array_column( $lay, 'item' ), 'title' ) === [ 'Long', 'Interrupt', 'Same' ], '4 layout order, hidden item left out' );
check( $lay[0]['end_ts'] === at( "$D 11:00" ) && $lay[0]['truncated'] && $lay[0]['cut_by'] === 1, '4 Long cut at 11:00 by Interrupt' );
$wo = Telemetry_Scheduler::build_window( $cho, $D0, $DEND );
check( contiguous( $wo['events'] ) === true, '4 contiguous with overlaps' );

// 5. Overrun past midnight: the regular schedule resumes at its next event boundary.
foreach ( [ 'no' => 'gap', 'yes' => 'broll' ] as $on => $fill_kind ) {
    $chr = channel( [ 'programs' => $regular, 'broll_enable' => $on, 'broll' => [ prog( 'Filler', 7, [ 'category' => 'broll' ] ) ],
        'custom_days' => [ $D => [ day_item( 'Late Show', '23:00', 130 ) ] ] ] );
    $wr  = Telemetry_Scheduler::build_window( $chr, $DEND - 7200, $DEND + 6 * 3600 );
    check( contiguous( $wr['events'] ) === true, "5[$on] contiguous: " . contiguous( $wr['events'] ) );
    $late = array_values( array_filter( $wr['events'], function ( $e ) { return $e['title'] === 'Late Show'; } ) );
    check( count( $late ) === 1 && $late[0]['end_ts'] === at( "$D 23:00" ) + 130 * 60 && ! $late[0]['truncated'], "5[$on] the last item runs past midnight" );
    $after = between( $wr['events'], $late[0]['end_ts'], $DEND + 6 * 3600 );
    // Resumes at the end of the regular event that was under way at 01:10.
    $under = null;
    foreach ( $wb['events'] as $e ) if ( $e['start_ts'] < $late[0]['end_ts'] && $e['end_ts'] > $late[0]['end_ts'] ) $under = $e;
    $resume_at = $under ? $under['end_ts'] : $late[0]['end_ts'];
    $fills = between( $after, $late[0]['end_ts'], $resume_at );
    check( $fills && count( array_filter( $fills, function ( $e ) use ( $fill_kind ) { return $e['kind'] !== $fill_kind; } ) ) === 0, "5[$on] the time until the next regular program is $fill_kind" );
    $first_reg = between( $after, $resume_at, $resume_at + 1 );
    check( $first_reg && ! isset( $first_reg[0]['custom_day'] ) && in_array( $first_reg[0]['title'], [ 'Reg A', 'Reg B', 'Reg C' ], true ), "5[$on] a regular program starts at the resume point" );
}

// 6. Rolling windows: any window gives exactly the events a wide window gives for the same time.
$chw = channel( [ 'programs' => $regular, 'broll_enable' => 'yes', 'broll' => [ prog( 'Filler', 7, [ 'category' => 'broll' ] ) ],
    'interstitials_enable' => 'yes', 'interstitials' => [ prog( 'Ad', 1, [ 'category' => 'commercial' ] ) ],
    'custom_days' => [
        $D => [ day_item( 'Movie', '08:00', 120 ), day_item( 'Late Show', '23:30', 95 ) ],
        '2026-11-27' => [ day_item( 'Cut Me', '00:30', 60 ), day_item( 'Afternoon', '14:00', 45 ) ],
    ] ] );
$wide = Telemetry_Scheduler::build_window( $chw, $D0 - 3 * 86400, $DEND + 3 * 86400 )['events'];
check( contiguous( $wide ) === true, '6 wide window contiguous: ' . contiguous( $wide ) );
$ok = true; $bad = '';
foreach ( [ -36, -1, 0, 5, 23.75, 24, 24.5, 25.25, 30, 47, 49 ] as $h ) {
    $from = $D0 + (int) ( $h * 3600 ); $until = $from + 6 * 3600;
    $part = Telemetry_Scheduler::build_window( $chw, $from, $until )['events'];
    if ( contiguous( $part ) !== true ) { $ok = false; $bad .= " +{$h}h not contiguous;"; continue; }
    $exp = array_values( array_filter( $wide, function ( $e ) use ( $from, $until ) { return $e['end_ts'] > $from && $e['start_ts'] < $until; } ) );
    if ( strip( $part ) !== strip( $exp ) ) { $ok = false; $bad .= " +{$h}h differs;"; }
}
check( $ok, '6 every window matches the wide window:' . $bad );

// 7. Chained days: the next day's carry-in is this day's last item, cut by its first item.
$cut = array_values( array_filter( $wide, function ( $e ) { return $e['title'] === 'Late Show'; } ) );
check( count( $cut ) === 1 && $cut[0]['end_ts'] === at( '2026-11-27 00:30' ) && $cut[0]['truncated'], '7 Late Show cut at 00:30 by the next custom day' );

// 8. Checkpoints are shared: custom days don't change the signature or the regular timeline.
check( Telemetry_Scheduler::signature( $chw ) === Telemetry_Scheduler::signature( array_merge( $chw, [ 'custom_days' => [] ] ) ), '8 signature ignores custom days' );

// 9. A custom day on a 25-hour day: items can sit in the repeated hour.
$F = '2026-11-01';
$chf = channel( [ 'start_date' => '2026-10-01', 'programs' => $regular, 'custom_days' => [ $F => [ array_merge( prog( 'Repeat Hour', 30 ), [ 'start' => 3600 + 1800 ] ), array_merge( prog( 'Last', 30 ), [ 'start' => 24 * 3600 + 1800 ] ) ] ] ] );
$wf  = Telemetry_Scheduler::build_window( $chf, $f0 - 3600, $f1 + 3600 );
check( contiguous( $wf['events'] ) === true, '9 fall-back day contiguous' );
$last = array_values( array_filter( $wf['events'], function ( $e ) { return $e['title'] === 'Last'; } ) );
check( $last && $last[0]['start_ts'] === $f0 + 24 * 3600 + 1800 && ( new DateTime( '@' . $last[0]['start_ts'] ) )->setTimezone( $TZ )->format( 'H:i' ) === '23:30', '9 elapsed offset 24:30 is 11:30 PM local' );

// 10. Nothing airs before the channel starts.
$chs = channel( [ 'start_date' => $D, 'start_time' => '06:00:00', 'programs' => $regular, 'custom_days' => [ $D => [ day_item( 'Too Early', '02:00', 60 ), day_item( 'On Time', '07:00', 60 ) ] ] ] );
$ws  = Telemetry_Scheduler::build_window( $chs, $D0, $DEND );
check( $ws['events'] && $ws['events'][0]['start_ts'] >= at( "$D 06:00" ), '10 no events before the channel starts' );
check( ! in_array( 'Too Early', titles( $ws['events'] ), true ) && in_array( 'On Time', titles( $ws['events'] ), true ), '10 items before the start are dropped, later ones air' );
check( contiguous( $ws['events'] ) === true, '10 contiguous from the channel start' );

// 11. normalize_day_items: the workspace's cleaning rules plus a start inside the day.
list( $n, $dropped ) = Telemetry_Scheduler::normalize_day_items( [
    [ 'title' => '<b>Bold</b>', 'duration' => 600, 'start' => 3600, 'url' => 'javascript:alert(1)', 'fill' => '1', 'src_dur' => 900 ],
    [ 'title' => 'Late', 'duration' => 60, 'start' => 86400 ],
    [ 'title' => '', 'duration' => 60, 'start' => 0 ],
    [ 'title' => 'First', 'duration' => '00:10:00', 'start' => 0 ],
    'junk',
], 86400 );
check( count( $n ) === 2 && $dropped === 3, '11 bad rows dropped' );
check( $n[0]['title'] === 'First' && $n[0]['duration'] === 600 && $n[0]['src_dur'] === 600, '11 sorted by start, duration parsed, src_dur defaults to duration' );
check( $n[1]['title'] === 'Bold' && $n[1]['url'] === '' && $n[1]['fill'] === '1' && $n[1]['src_dur'] === 900, '11 tags stripped, javascript: URL removed, fill kept' );

// 12. Autofill: breaks after programs by the channel's policy, then B-roll in every hole.
$pol = channel( [ 'broll_enable' => 'yes', 'interstitials_enable' => 'yes', 'commercial_interval' => 15, 'promo_interval' => 30,
    'broll' => [ prog( 'B1', 4, [ 'category' => 'broll' ] ), prog( 'B2', 3, [ 'category' => 'broll' ] ) ],
    'interstitials' => [ prog( 'Ad', 1, [ 'category' => 'commercial' ] ), prog( 'Promo', 0.5, [ 'category' => 'promo' ] ) ] ] );
$items = [ day_item( 'P1', '08:00', 20 ), day_item( 'P2', '08:30', 20 ), day_item( 'P3', '10:00', 60 ) ];
$af = Telemetry_Scheduler::autofill_day( $pol, $items, 86400, 1800 );
$at = function ( $title ) use ( $af ) { return array_values( array_map( function ( $i ) { return $i['start']; }, array_filter( $af['items'], function ( $i ) use ( $title ) { return $i['title'] === $title; } ) ) ); };
check( $at( 'Ad' ) === [ 8 * 3600 + 1200, 8 * 3600 + 3000, 11 * 3600 ], '12 ads after P1, P2 and P3: ' . json_encode( $at( 'Ad' ) ) );
check( $at( 'Promo' ) === [ 8 * 3600 + 3060, 11 * 3600 + 60 ], '12 promos when 30 min of programs have played: ' . json_encode( $at( 'Promo' ) ) );
check( $af['breaks'] === 5, '12 five breaks' );
$lay = Telemetry_Scheduler::day_layout( $af['items'], 0, 86400 );
check( count( array_filter( $lay, function ( $l ) { return $l['cut_by'] !== null; } ) ) === 0, '12 nothing overlaps' );
check( $lay[0]['start_ts'] === 1800, '12 filling starts after the carry-in' );
$covered = 0; $prev = 1800; $holes = 0;
foreach ( $lay as $l ) { if ( $l['start_ts'] !== $prev ) $holes++; $covered += $l['end_ts'] - $l['start_ts']; $prev = $l['end_ts']; }
check( $holes === 0 && $prev === 86400 && $covered === 86400 - 1800 && $af['empty_secs'] === 0, '12 the whole day is covered, to midnight' );
check( count( array_filter( $af['items'], function ( $i ) { return in_array( $i['title'], [ 'P1', 'P2', 'P3' ], true ) && $i['fill'] === ''; } ) ) === 3, '12 programs kept, not marked as fill' );
$fills = array_filter( $af['items'], function ( $i ) { return $i['fill'] === '1'; } );
check( count( $fills ) === count( $af['items'] ) - 3 && count( array_filter( $fills, function ( $i ) { return in_array( $i['title'], [ 'B1', 'B2' ], true ) && $i['category'] !== 'broll'; } ) ) === 0, '12 every addition is fill; B-roll is categorized as B-roll' );
$cutb = array_values( array_filter( $af['items'], function ( $i ) { return in_array( $i['title'], [ 'B1', 'B2' ], true ) && $i['duration'] < $i['src_dur']; } ) );
check( count( $cutb ) >= 1, '12 B-roll pieces cut to fit keep their full length in src_dur' );
$again = Telemetry_Scheduler::autofill_day( $pol, $af['items'], 86400, 1800 );
check( strip( Telemetry_Scheduler::splice_day( [], $D, $again['items'], $pol, $TZ ) ) === strip( Telemetry_Scheduler::splice_day( [], $D, $af['items'], $pol, $TZ ) ), '12 autofill twice gives the same day' );

// 13. A break that doesn't fit is skipped and stays due; an explicit break suppresses the automatic one.
$af2 = Telemetry_Scheduler::autofill_day( $pol, [ day_item( 'P1', '08:00', 20 ), array_merge( day_item( 'P2', '08:20', 20 ), [ 'start' => 8 * 3600 + 1230 ] ) ], 86400 );
check( $at( 'Ad' ) && array_values( array_map( function ( $i ) { return $i['start']; }, array_filter( $af2['items'], function ( $i ) { return $i['title'] === 'Ad'; } ) ) ) === [ 8 * 3600 + 1230 + 1200 ], '13 no room after P1, so the ad comes after P2' );
$af3 = Telemetry_Scheduler::autofill_day( $pol, [ day_item( 'P1', '08:00', 20 ), day_item( 'My Ad', '08:20', 1, [ 'category' => 'commercial' ] ) ], 86400 );
check( count( array_filter( $af3['items'], function ( $i ) { return $i['title'] === 'Ad'; } ) ) === 0, '13 a program followed by its own ad gets no automatic one' );

// 14. Autofill follows the channel's switches.
$off = Telemetry_Scheduler::autofill_day( array_merge( $pol, [ 'broll_enable' => 'no', 'interstitials_enable' => 'no' ] ), $items, 86400 );
check( count( $off['items'] ) === 3 && $off['breaks'] === 0 && $off['broll'] === 0, '14 nothing added when both are off' );
check( count( $off['notes'] ) === 2 && $off['empty_secs'] === 86400 - 100 * 60, '14 notes explain why, empty time measured' );

// 15. day_context: the carry-in and the regular day, with this day's layout ignored.
$ctx = Telemetry_Scheduler::day_context( $ch, $D, $TZ );
check( $ctx['carry'] && $ctx['carry']['title'] === $straddle['title'] && $ctx['carry_end'] === $straddle['end_ts'] - $D0, '15 carry-in and where it ends' );
check( ! in_array( 'Movie', titles( $ctx['events'] ), true ) && in_array( 'Reg A', titles( $ctx['events'] ), true ), '15 the regular day, not the custom one' );
check( end( $ctx['events'] )['end_ts'] >= $DEND + 12 * 3600, '15 reaches 12 hours past the day' );

// 16. MediaTailor: a custom day goes into the plan; an item shorter than its video is clipped.
$chm = channel( [ 'key' => 'mt', 'start_date' => '2026-11-01', 'programs' => $regular, 'broll_enable' => 'yes', 'broll' => [ prog( 'Slate', 5, [ 'category' => 'broll' ] ) ],
    'custom_days' => [ $D => [ day_item( 'Parade', '09:00', 180 ), day_item( 'Game', '12:00', 150, [ 'src_dur' => 190 * 60 ] ) ] ] ] );
$set  = Telemetry_MediaTailor::sanitize( Telemetry_MediaTailor::defaults( 'mt' ), 'mt' );
$plan = Telemetry_MediaTailor::build_plan( $chm, $set, at( "$D 08:00" ) );
$byt  = [];
foreach ( $plan['programs'] as $p ) $byt[ $p['title'] ] = $p;
check( empty( $plan['errors'] ), '16 plan has no errors: ' . json_encode( $plan['errors'] ) );
check( isset( $byt['Parade'] ) && $byt['Parade']['start_ms'] === at( "$D 09:00" ) * 1000 && $byt['Parade']['clip_end_ms'] === null, '16 Parade at 09:00, not clipped' );
check( isset( $byt['Game'] ) && $byt['Game']['clip_end_ms'] === 150 * 60 * 1000, '16 Game clipped to its 2h30m slot' );

// ---- 17. One regular event that spans the whole custom day (a block longer than a day) ----
// The off-air fill runs from Nov 2 23:30 to Nov 4 23:00, across all of Nov 3.
$long = channel( [ 'block_duration_hours' => 48, 'programs' => [ prog( 'Only', 30 ) ], 'custom_days' => [ '2026-11-03' => [ day_item( 'Special', '10:00', 60 ) ] ] ] );
$wide = Telemetry_Scheduler::build_window( $long, at( '2026-11-02 00:00' ), at( '2026-11-06 00:00' ), [ 'tz' => $TZ ] )['events'];
check( contiguous( $wide ) === true, '17 wide window is contiguous: ' . contiguous( $wide ) );
foreach ( [ [ '2026-11-03 06:00', '2026-11-04 03:00' ], [ '2026-11-03 12:00', '2026-11-04 12:00' ], [ '2026-11-04 01:00', '2026-11-04 02:00' ] ] as $w ) {
    $sub = Telemetry_Scheduler::build_window( $long, at( $w[0] ), at( $w[1] ), [ 'tz' => $TZ ] )['events'];
    $exp = array_values( array_filter( $wide, function ( $e ) use ( $w ) { return $e['end_ts'] > at( $w[0] ) && $e['start_ts'] < at( $w[1] ); } ) );
    check( strip( $sub ) === strip( $exp ), "17 window {$w[0]} to {$w[1]} matches the wide window (no hole after the day)" );
    check( $sub && end( $sub )['end_ts'] >= at( $w[1] ), "17 window {$w[0]} to {$w[1]} is covered to its end" );
}

// ---- 18. A window that ends before a custom day still ends its last event at that day's midnight ----
$cut = channel( [ 'programs' => [ prog( 'Only', 30 ) ], 'custom_days' => [ '2026-11-04' => [ day_item( 'Special', '10:00', 60 ) ] ] ] );
$wide = Telemetry_Scheduler::build_window( $cut, at( '2026-11-03 00:00' ), at( '2026-11-05 00:00' ), [ 'tz' => $TZ ] )['events'];
$sub  = Telemetry_Scheduler::build_window( $cut, at( '2026-11-03 12:00' ), at( '2026-11-03 23:45' ), [ 'tz' => $TZ ] )['events'];   // ends in the off-air time after the 23:00 program
$exp  = array_values( array_filter( $wide, function ( $e ) { return $e['end_ts'] > at( '2026-11-03 12:00' ) && $e['start_ts'] < at( '2026-11-03 23:45' ); } ) );
check( strip( $sub ) === strip( $exp ), '18 last event of a window that ends before a custom day matches the wide window' );
check( $sub && end( $sub )['end_ts'] === at( '2026-11-04 00:00' ), '18 off-air time stops at the custom day\'s midnight' );
// ...and an item that runs past midnight into another custom day is cut by that day's first item.
$two = channel( [ 'programs' => [ prog( 'Only', 30 ) ], 'custom_days' => [ '2026-11-03' => [ day_item( 'Late', '22:00', 300 ) ], '2026-11-04' => [ day_item( 'Early', '01:00', 60 ) ] ] ] );
$sub = Telemetry_Scheduler::build_window( $two, at( '2026-11-03 21:00' ), at( '2026-11-03 23:00' ), [ 'tz' => $TZ ] )['events'];
check( $sub && end( $sub )['title'] === 'Late' && end( $sub )['end_ts'] === at( '2026-11-04 01:00' ) && end( $sub )['truncated'] === true, '18 an overrunning item is cut by the next custom day, even when that day is after the window' );

// ---- 19. Weekly layouts: a weekday's layout applies to every such date without its own ----
// 2026-11-03 and 2026-11-10 are Tuesdays (weekday 2).
$wk = channel( [ 'programs' => [ prog( 'Only', 30 ) ], 'weekly' => [ 2 => [ day_item( 'Tuesday Special', '10:00', 60 ) ] ], 'custom_days' => [ '2026-11-10' => [ day_item( 'One-off', '12:00', 30 ) ] ] ] );
check( Telemetry_Scheduler::weekday_of( '2026-11-03' ) === 2 && Telemetry_Scheduler::weekday_of( '2026-11-08' ) === 0, '19 weekday numbers (0 = Sunday)' );
$days = Telemetry_Scheduler::custom_days( $wk, '2026-11-02', '2026-11-11' );
check( array_keys( $days ) === [ '2026-11-03', '2026-11-10' ] && $days['2026-11-03'][0]['title'] === 'Tuesday Special' && $days['2026-11-10'][0]['title'] === 'One-off', '19 the weekly layout fills its weekday; a date with its own layout keeps it' );
$ev = Telemetry_Scheduler::build_window( $wk, at( '2026-11-03 00:00' ), at( '2026-11-05 00:00' ), [ 'tz' => $TZ ] )['events'];
check( contiguous( $ev ) === true, '19 timeline with a weekly layout is contiguous: ' . contiguous( $ev ) );
$tue = between( $ev, at( '2026-11-03 00:00' ), at( '2026-11-04 00:00' ) );
$wed = between( $ev, at( '2026-11-04 00:00' ), at( '2026-11-05 00:00' ) );
check( count( array_filter( $tue, function ( $e ) { return $e['title'] === 'Tuesday Special' && $e['start_ts'] === at( '2026-11-03 10:00' ); } ) ) === 1, '19 Tuesday airs the weekly layout' );
check( ! array_filter( $wed, function ( $e ) { return ( $e['custom_day'] ?? '' ) === '2026-11-04'; } ) && count( array_filter( $wed, function ( $e ) { return $e['title'] === 'Only'; } ) ) === 1, '19 Wednesday follows the regular schedule' );

echo "$passes passed, $failures failed\n";
exit( $failures ? 1 : 0 );
