<?php
/**
 * MediaTailor export tests. Run from the plugin folder:  php tests/mediatailor-test.php
 * Builds plans from a sample channel, then runs the generated bash script
 * against tests/fake-aws.py (a stand-in for the AWS CLI) to check every call.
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

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }
function item( $title, $mins, $url, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => $url ], $extra ); }

$channel = [
    'key' => 'demo', 'id' => 'demo.tv', 'name' => 'Demo', 'start_date' => '2026-11-02', 'start_time' => '00:00:00', 'days' => 1, 'block_duration_hours' => 4,
    'broll_enable' => 'no', 'interstitials_enable' => 'yes', 'promo_interval' => 0, 'commercial_interval' => 20,
    'programs' => [
        item( 'Morning Show', 30, 'https://cdn.example.com/shows/morning/index.m3u8?token=a1' ),
        item( "Kids' Hour", 30, 'https://cdn.example.com/shows/kids.m3u8' ),
        item( 'News', 30, 'https://other.example.net:8443/news/master.m3u8', [ 'locked' => 'true', 'time' => '01:30:00' ] ),
        item( 'Clip', 10, 'https://cdn.example.com/clip.mp4' ),
    ],
    'broll' => [ item( 'Loop', 5, 'https://cdn.example.com/slate/loop.m3u8', [ 'category' => 'broll' ] ) ],
    'interstitials' => [ item( 'Ad 1', 0.5, 'https://ads.example.com/ad1.m3u8', [ 'category' => 'commercial' ] ) ],
    'fixed' => [],
];
$now  = ( new DateTime( '2026-11-01 12:00:00', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
$set  = Telemetry_MediaTailor::sanitize( Telemetry_MediaTailor::defaults( 'demo' ), 'demo' );
$plan = Telemetry_MediaTailor::build_plan( $channel, $set, $now );

// --- plan --------------------------------------------------------------
t( empty( $plan['errors'] ), 'no errors', json_encode( $plan['errors'] ) );
$names = array_column( $plan['source_locations'], 'name' );
sort( $names );
t( $names === [ 'tm-ads-example-com', 'tm-cdn-example-com', 'tm-other-example-net-8443' ], 'one source location per host', json_encode( $names ) );
$bases = array_column( $plan['source_locations'], 'base_url', 'name' );
t( $bases['tm-other-example-net-8443'] === 'https://other.example.net:8443', 'port kept in base URL' );
$paths = array_column( $plan['vod_sources'], 'path' );
t( in_array( '/shows/morning/index.m3u8?token=a1', $paths, true ), 'path keeps query string', json_encode( $paths ) );
t( count( $plan['vod_sources'] ) === count( array_unique( array_column( $plan['vod_sources'], 'url' ) ) ), 'each URL one VOD source' );
t( $plan['channel']['playback_mode'] === 'LINEAR' && $plan['channel']['filler_slate']['VodSourceName'] === array_values( array_filter( $plan['vod_sources'], function ( $v ) { return $v['path'] === '/slate/loop.m3u8'; } ) )[0]['name'], 'LINEAR with B-roll slate' );
t( $plan['channel']['outputs'][0]['SourceGroup'] === 'hls' && $plan['channel']['outputs'][0]['HlsPlaylistSettings']['ManifestWindowSeconds'] === 60, 'outputs' );

$titles = array_column( $plan['programs'], 'title' );
// An ad directly before an HLS item becomes that item's pre-roll; an ad followed by
// a gap or a non-HLS item has nothing to attach to, so it airs as its own program.
$long = $channel; $long['days'] = 5;
$win_from  = max( $now, strtotime( '2026-11-02 00:00:00 America/Chicago' ) );   // the schedule hasn't started yet at $now
$ev_future = array_values( array_filter( Telemetry_Scheduler::build( $long )['events'], function ( $e ) use ( $win_from ) { return $e['start_ts'] >= $win_from && $e['start_ts'] < $win_from + 48 * 3600; } ) );
$expect_ad_programs = 0; $expect_breaks = 0;
foreach ( $ev_future as $i => $e ) {
    if ( $e['title'] !== 'Ad 1' ) continue;
    $n = $ev_future[ $i + 1 ] ?? null;
    if ( $n && $n['kind'] !== 'gap' && Telemetry_MediaTailor::is_hls( Telemetry_MediaTailor::item_url( $n ) ) ) $expect_breaks++; else $expect_ad_programs++;
}
t( $expect_breaks > 0 && $expect_ad_programs > 0, 'fixture covers both ad cases' );
t( count( array_keys( $titles, 'Ad 1', true ) ) === $expect_ad_programs, 'ads before gaps air as programs', json_encode( $titles ) );
t( array_sum( array_map( function ( $p ) { return count( $p['ad_breaks'] ); }, $plan['programs'] ) ) === $expect_breaks, 'ads before HLS items become pre-rolls' );
t( ! in_array( 'Clip', $titles, true ) && strpos( implode( ' ', $plan['warnings'] ), '"Clip" isn\'t an HLS playlist' ) !== false, 'mp4 skipped with warning' );
$withAd = array_values( array_filter( $plan['programs'], function ( $p ) { return ! empty( $p['ad_breaks'] ); } ) );
t( count( $withAd ) > 0, 'some programs carry ad breaks' );
$schedule = Telemetry_Scheduler::build( $long );
$ad_ev = null; foreach ( $schedule['events'] as $e ) { if ( $e['title'] === 'Ad 1' && $e['start_ts'] >= $now ) { $ad_ev = $e; break; } }
$first_with_ad = $withAd[0];
t( $first_with_ad['start_ms'] === $ad_ev['start_ts'] * 1000, 'program with pre-roll starts when the ad starts' );
t( $first_with_ad['ad_breaks'][0]['OffsetMillis'] === 0 && $first_with_ad['ad_breaks'][0]['MessageType'] === 'SPLICE_INSERT', 'pre-roll at offset 0' );
$news = array_values( array_filter( $plan['programs'], function ( $p ) { return $p['title'] === 'News'; } ) );
t( $news && $news[0]['start_iso'] === '2026-11-02T07:30:00Z', 'locked News at 01:30 Chicago = 07:30Z', $news ? $news[0]['start_iso'] : 'none' );
// Programs never overlap and stay in time order.
$ok = true; $prev_end = 0;
foreach ( $plan['programs'] as $pr ) { if ( $pr['start_ms'] < $prev_end ) $ok = false; $prev_end = $pr['start_ms'] + $pr['duration_ms']; }
t( $ok, 'programs in order without overlap' );
t( count( array_unique( array_column( $plan['programs'], 'name' ) ) ) === count( $plan['programs'] ), 'program names unique' );
foreach ( array_merge( array_column( $plan['programs'], 'name' ), array_column( $plan['vod_sources'], 'name' ), $names ) as $n ) {
    if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $n ) ) { t( false, 'resource name valid', $n ); break; }
}
t( true, 'resource names valid' );

// Quota.
$small = Telemetry_MediaTailor::build_plan( $channel, array_merge( $set, [ 'max_programs' => 3 ] ), $now );
t( count( $small['programs'] ) === 3 && strpos( implode( ' ', $small['warnings'] ), 'holds 3 by default' ) !== false, 'program cap with warning' );

// Errors.
$no_slate = $channel; $no_slate['broll'] = [];
t( strpos( implode( ' ', Telemetry_MediaTailor::build_plan( $no_slate, $set, $now )['errors'] ), 'filler slate' ) !== false, 'missing slate is an error' );
$custom = Telemetry_MediaTailor::build_plan( $no_slate, array_merge( $set, [ 'slate_url' => 'https://cdn.example.com/brand/slate.m3u8' ] ), $now );
t( empty( $custom['errors'] ), 'custom slate URL works' );
// Rolling: the channel keeps going after the workspace's "days to generate".
$later = Telemetry_MediaTailor::build_plan( $channel, $set, $now + 86400 * 30 );
t( empty( $later['errors'] ) && count( $later['programs'] ) > 0, 'export keeps rolling past the last generated day', json_encode( $later['errors'] ) );
$lw = $later['window'];
t( strtotime( $lw['from'] ) >= $now + 86400 * 30 && strtotime( end( $later['programs'] )['start_iso'] ) < $now + 86400 * 30 + 48 * 3600, 'window is now .. now + 48 hours', json_encode( $lw ) );
// Same slot, same name: a later export lines up with programs already sent.
$early = array_column( $plan['programs'], 'name' );
$overlap = Telemetry_MediaTailor::build_plan( $channel, $set, $now + 6 * 3600 );
$common = array_intersect( $early, array_column( $overlap['programs'], 'name' ) );
t( count( $common ) > 10, 'overlapping exports produce identical program names', count( $common ) );
$ahead = Telemetry_MediaTailor::build_plan( $channel, $set, $now - 86400 * 10 );
t( empty( $ahead['errors'] ) && $ahead['window']['from'] === '2026-11-02T06:00:00Z', 'a schedule that starts later exports its first 48 hours', json_encode( $ahead['window'] ) );
$empty = $channel; $empty['programs'] = []; $empty['broll_enable'] = 'no';
t( strpos( implode( ' ', Telemetry_MediaTailor::build_plan( $empty, $set, $now )['errors'] ), 'Nothing is scheduled' ) !== false || strpos( implode( ' ', Telemetry_MediaTailor::build_plan( $empty, $set, $now )['errors'] ), 'nothing to send' ) !== false, 'empty schedule is an error' );
$h = Telemetry_MediaTailor::build_plan( $channel, array_merge( $set, [ 'horizon_hours' => 12 ] ), $now + 86400 * 30 );
t( strtotime( end( $h['programs'] )['start_iso'] ) < $now + 86400 * 30 + 12 * 3600, 'schedule-ahead setting honoured' );

// Permanent link token.
$tok = Telemetry_MediaTailor::get_token( 'demo' );
t( strlen( $tok ) === 40 && Telemetry_MediaTailor::get_token( 'demo' ) === $tok, 'token stable' );
t( Telemetry_MediaTailor::token_matches( 'demo', $tok ) && ! Telemetry_MediaTailor::token_matches( 'demo', 'x' ) && ! Telemetry_MediaTailor::token_matches( 'other', $tok ), 'token checks' );
$tok2 = Telemetry_MediaTailor::get_token( 'demo', true );
t( $tok2 !== $tok && ! Telemetry_MediaTailor::token_matches( 'demo', $tok ), 'regenerating revokes the old link' );

// Settings.
$saved = Telemetry_MediaTailor::save_settings( 'demo', [ 'channel_name' => 'My Channel!', 'region' => 'EU-WEST-1', 'tier' => 'nope', 'manifest_window' => 5 ] );
t( $saved['channel_name'] === 'My-Channel' && $saved['region'] === 'eu-west-1' && $saved['tier'] === 'BASIC' && $saved['manifest_window'] === 30, 'settings sanitized', json_encode( $saved ) );

// --- script --------------------------------------------------------------
$dir = sys_get_temp_dir() . '/tm-mt-' . getmypid();
@mkdir( "$dir/bin", 0777, true );
copy( __DIR__ . '/fake-aws.py', "$dir/bin/aws" );
chmod( "$dir/bin/aws", 0755 );
file_put_contents( "$dir/run.sh", Telemetry_MediaTailor::render_script( $plan ) );
exec( 'bash -n ' . escapeshellarg( "$dir/run.sh" ) . ' 2>&1', $o, $rc );
t( $rc === 0, 'script parses', implode( "\n", $o ) );

function run_script( $dir, $env, $args = '' ) {
    @unlink( "$dir/log" );
    $cmd = 'cd ' . escapeshellarg( $dir ) . ' && env PATH=' . escapeshellarg( "$dir/bin:" . getenv( 'PATH' ) ) . ' FAKE_AWS_LOG=' . escapeshellarg( "$dir/log" ) . ' ' . $env . ' bash run.sh ' . $args . ' 2>&1';
    exec( $cmd, $out, $rc );
    $calls = file_exists( "$dir/log" ) ? array_map( function ( $l ) { return json_decode( $l, true ); }, file( "$dir/log", FILE_IGNORE_NEW_LINES ) ) : [];
    return [ $rc, implode( "\n", $out ), $calls ];
}
$cmd_of = function ( $c ) { $a = $c['args']; if ( $a[0] !== 'mediatailor' ) return $a[0]; return $a[1] === '--region' ? $a[3] : $a[1]; };

// Fresh account; this plan is already in the past when the script runs, so its programs are skipped.
$past = $channel; $past['start_date'] = gmdate( 'Y-m-d', time() - 10 * 86400 );
$pplan = Telemetry_MediaTailor::build_plan( $past, $set, time() - 11 * 86400 );
file_put_contents( "$dir/run.sh", Telemetry_MediaTailor::render_script( $pplan ) );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh' );
t( $rc === 0, 'fresh run succeeds', $out );
$cmds = array_count_values( array_map( $cmd_of, $calls ) );
t( ( $cmds['create-source-location'] ?? 0 ) === count( $pplan['source_locations'] ), 'creates source locations', json_encode( $cmds ) );
t( ( $cmds['create-vod-source'] ?? 0 ) === count( $pplan['vod_sources'] ), 'creates VOD sources' );
t( ( $cmds['create-channel'] ?? 0 ) === 1, 'creates channel' );
t( ( $cmds['create-program'] ?? 0 ) === 0 && strpos( $out, 'skipped ' . count( $pplan['programs'] ) . ' that start in under 15 minutes' ) !== false, 'programs in the past are skipped at run time', $out );
t( ! isset( $cmds['start-channel'] ) && strpos( $out, 'Start it with' ) !== false, 'does not start the channel by default' );
foreach ( $calls as $c ) {
    if ( $cmd_of( $c ) === 'create-channel' ) {
        $a = $c['args'];
        t( in_array( 'LINEAR', $a, true ) && $c['json']['--filler-slate']['SourceLocationName'] === $pplan['channel']['filler_slate']['SourceLocationName'], 'create-channel args', json_encode( $a ) );
    }
}

t( ! isset( $cmds['put-channel-policy'] ) && strpos( $out, 'no policy yet' ) !== false && strpos( $out, '--public' ) !== false, 'without --public no policy is set and the run says how to allow playback', $out );

// --public sets a policy that lets anyone fetch the manifest, once.
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh', '--public' );
$puts = array_values( array_filter( $calls, function ( $c ) use ( $cmd_of ) { return $cmd_of( $c ) === 'put-channel-policy'; } ) );
t( $rc === 0 && count( $puts ) === 1, '--public sets the channel policy once', $out );
$pol = $puts[0]['json']['--policy'] ?? [];
t( ( $pol['Statement'][0]['Action'] ?? '' ) === 'mediatailor:GetManifest' && ( $pol['Statement'][0]['Principal'] ?? '' ) === '*' && ( $pol['Statement'][0]['Effect'] ?? '' ) === 'Allow'
    && ( $pol['Statement'][0]['Resource'] ?? '' ) === 'arn:aws:mediatailor:us-east-1:123456789012:channel/demo', 'the policy allows GetManifest on this channel only', json_encode( $pol ) );
t( strpos( $out, 'anyone with the playback URL can watch' ) !== false, '--public says what it did', $out );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh FAKE_AWS_POLICY=' . escapeshellarg( '{"Statement":[]}' ), '--public' );
t( $rc === 0 && ! in_array( 'put-channel-policy', array_map( $cmd_of, $calls ), true ) && strpos( $out, 'left as it is' ) !== false && strpos( $out, 'no policy yet' ) === false, 'an existing policy is never replaced', $out );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh', '--dry-run --public' );
t( $rc === 0 && ! $calls && strpos( $out, 'put-channel-policy' ) !== false, '--dry-run --public only prints', $out );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh', '--help' );
t( $rc === 0 && strpos( $out, '--public' ) !== false && strpos( $out, 'set -euo' ) === false, '--help lists every option', $out );

// Same plan exported for a schedule in the future relative to the real clock.
$future_now = time() + 3600;
$fch = $channel; $fch['start_date'] = gmdate( 'Y-m-d', $future_now + 86400 );
$fplan = Telemetry_MediaTailor::build_plan( $fch, $set, $future_now );
file_put_contents( "$dir/run.sh", Telemetry_MediaTailor::render_script( $fplan ) );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh', '--start' );
t( $rc === 0, 'future run succeeds', $out );
$progs = array_values( array_filter( $calls, function ( $c ) use ( $cmd_of ) { return $cmd_of( $c ) === 'create-program'; } ) );
t( count( $progs ) === count( $fplan['programs'] ), 'one create-program per planned program', count( $progs ) . ' vs ' . count( $fplan['programs'] ) );
$p0 = $progs[0]; $tr = $p0['json']['--schedule-configuration']['Transition'];
t( $tr['Type'] === 'ABSOLUTE' && $tr['ScheduledStartTimeMillis'] === $fplan['programs'][0]['start_ms'], 'absolute start time passed through' );
$ad_calls = array_filter( $progs, function ( $c ) { return isset( $c['json']['--ad-breaks'] ); } );
t( count( $ad_calls ) === count( array_filter( $fplan['programs'], function ( $p ) { return ! empty( $p['ad_breaks'] ); } ) ), 'ad breaks passed only where planned' );
$kid = array_values( array_filter( $progs, function ( $c ) { return strpos( implode( ' ', $c['args'] ), 'kids-hour-' ) !== false; } ) );
t( ! empty( $kid ), "apostrophe title survives shell quoting" );
t( isset( array_count_values( array_map( $cmd_of, $calls ) )['start-channel'] ), '--start starts the channel' );
t( strpos( $out, 'Playback URL: https://' ) !== false, 'prints playback URL' );

// Re-run against an account where everything exists: nothing is recreated; --prune removes strays.
$in_window_ts = gmdate( 'Ymd\THis', intdiv( $fplan['programs'][3]['start_ms'], 1000 ) + 60 );
$beyond_ts    = gmdate( 'Ymd\THis', intdiv( end( $fplan['programs'] )['start_ms'], 1000 ) + 86400 );
$existing = [ 'currently-on-air', $fplan['programs'][0]['name'], 'renamed-show-' . $in_window_ts, 'manual-program', 'later-show-' . $beyond_ts ];
// The state file remembers an aired program and an upcoming one from earlier runs.
$aired = 'old-show-' . gmdate( 'Ymd\THis', time() - 86400 );
$soon_ok = $fplan['programs'][0]['name'];
file_put_contents( "$dir/.telemetry-" . $fplan['channel']['name'] . '-programs', "$aired\n$soon_ok\n" );
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=existing FAKE_AWS_PROGRAMS=' . escapeshellarg( implode( ',', $existing ) ) . ' FAKE_AWS_CONFLICT=' . escapeshellarg( $fplan['programs'][1]['name'] ), '--prune' );
$cmds = array_count_values( array_map( $cmd_of, $calls ) );
t( $rc === 0, 'idempotent run succeeds', $out );
t( ! isset( $cmds['create-source-location'] ) && ! isset( $cmds['create-vod-source'] ) && ! isset( $cmds['create-channel'] ), 'existing resources reused', json_encode( $cmds ) );
t( ( $cmds['create-program'] ?? 0 ) === count( $fplan['programs'] ) - 1, 'existing program not recreated' );
t( strpos( $out, 'already there 2' ) !== false, 'conflict counted as already there', $out );
$deleted = array_values( array_map( function ( $c ) { return $c['args'][ array_search( '--program-name', $c['args'], true ) + 1 ]; }, array_filter( $calls, function ( $c ) use ( $cmd_of ) { return $cmd_of( $c ) === 'delete-program'; } ) ) );
t( $deleted === [ $aired, 'renamed-show-' . $in_window_ts ], 'removes the aired program, then prunes only the stray Telemetry program inside the window', json_encode( $deleted ) );
$state = file( "$dir/.telemetry-" . $fplan['channel']['name'] . '-programs', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
t( ! in_array( $aired, $state, true ) && in_array( $soon_ok, $state, true ) && count( $state ) === count( $fplan['programs'] ), 'state file drops aired programs and remembers every planned one', count( $state ) . ' vs ' . count( $fplan['programs'] ) );

// Dry run makes no calls.
list( $rc, $out, $calls ) = run_script( $dir, 'FAKE_AWS_MODE=fresh', '--dry-run' );
t( $rc === 0 && empty( $calls ) && substr_count( $out, 'aws mediatailor create-program' ) === count( $fplan['programs'] ), 'dry run prints commands only', count( $calls ) . ' calls' );

// Error plan exits non-zero with the message.
file_put_contents( "$dir/run.sh", Telemetry_MediaTailor::render_script( Telemetry_MediaTailor::build_plan( $no_slate, $set, $now ) ) );
list( $rc, $out ) = run_script( $dir, '' );
t( $rc === 1 && strpos( $out, 'filler slate' ) !== false, 'error plan explains and stops', $out );

exec( 'rm -rf ' . escapeshellarg( $dir ) );

// Daylight saving: an 18:00 Chicago lock is sent to MediaTailor at 18:00 local on both sides of Nov 1.
$dst = [
    'key' => 'dst', 'id' => 'dst.tv', 'name' => 'DST', 'start_date' => '2026-10-30', 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => 24,
    'broll_enable' => 'yes', 'interstitials_enable' => 'no', 'promo_interval' => 0, 'commercial_interval' => 0,
    'programs' => [ item( 'Show', 60, 'https://cdn.example.com/show.m3u8' ), item( 'Evening News', 30, 'https://cdn.example.com/news.m3u8', [ 'locked' => 'true', 'time' => '18:00:00' ] ) ],
    'broll' => [ item( 'Loop', 15, 'https://cdn.example.com/loop.m3u8' ) ], 'interstitials' => [],
];
$s = Telemetry_MediaTailor::sanitize( array_merge( Telemetry_MediaTailor::defaults( 'dst' ), [ 'horizon_hours' => 96, 'max_programs' => 10000 ] ), 'dst' );
$plan = Telemetry_MediaTailor::build_plan( $dst, $s, ( new DateTime( '2026-10-31 12:00:00', new DateTimeZone( 'America/Chicago' ) ) )->getTimestamp() );
$news_starts = [];
foreach ( $plan['programs'] as $pr ) if ( $pr['title'] === 'Evening News' ) $news_starts[] = $pr['start_iso'];
t( $news_starts === [ '2026-10-31T23:00:00Z', '2026-11-02T00:00:00Z', '2026-11-03T00:00:00Z', '2026-11-04T00:00:00Z' ], 'DST: news at 18:00 local in MediaTailor', implode( ', ', $news_starts ) );

// One run at a time: a run that finds another one's lock skips without touching AWS.
$ldir = sys_get_temp_dir() . '/tm-mt-lock-' . getmypid();
@mkdir( "$ldir/bin", 0777, true );
copy( __DIR__ . '/fake-aws.py', "$ldir/bin/aws" ); chmod( "$ldir/bin/aws", 0755 );
file_put_contents( "$ldir/run.sh", Telemetry_MediaTailor::render_script( $plan ) );
$lock = "$ldir/.telemetry-" . $plan['channel']['name'] . '-programs.lock';
@mkdir( $lock );
list( $rc, $out, $calls ) = run_script( $ldir, 'FAKE_AWS_MODE=fresh' );
t( $rc === 0 && strpos( $out, 'still going' ) !== false && count( array_filter( $calls, function ( $c ) use ( $cmd_of ) { return strpos( $cmd_of( $c ), 'create' ) === 0; } ) ) === 0, 'locked run skips', $out );
rmdir( $lock );
list( $rc, $out ) = run_script( $ldir, 'FAKE_AWS_MODE=fresh' );
t( $rc === 0 && ! is_dir( $lock ), 'lock released after a run', $out );
t( Telemetry_MediaTailor::sanitize( array_merge( $set, [ 'max_programs' => 100000 ] ), 'demo' )['max_programs'] === Telemetry_MediaTailor::MAX_PROGRAMS, 'program limit capped' );

// A channel that started years ago still exports the next hours (it used to hit the event cap).
$aged = $channel; $aged['start_date'] = '2023-06-01'; $aged['days'] = 7;
$aged['programs'] = array_map( function ( $i ) { return item( "Short $i", 5, "https://cdn.example.com/s$i.m3u8" ); }, range( 1, 40 ) );
$aplan = Telemetry_MediaTailor::build_plan( $aged, $set, $now );
t( empty( $aplan['errors'] ) && count( $aplan['programs'] ) > 100, 'three-year-old channel still exports upcoming programs', json_encode( $aplan['errors'] ) );
t( intdiv( $aplan['programs'][0]['start_ms'], 1000 ) >= $now, 'aged channel: first program is not in the past' );

// ---- Filler slate without a scheme, and two servers whose names collide ----
$bad = Telemetry_MediaTailor::build_plan( $channel, array_merge( $set, [ 'slate_url' => 'cdn.example.com/slate.m3u8' ] ), $now );
t( $bad['channel'] === null && count( array_filter( $bad['errors'], function ( $e ) { return strpos( $e, 'full web address' ) !== false; } ) ) === 1, 'a slate URL without http(s):// is an error, not a broken source location', json_encode( $bad['errors'] ) );
$two = $channel;
$two['programs'] = [ item( 'Secure', 30, 'https://cdn.example.com/a.m3u8' ), item( 'Plain', 30, 'http://cdn.example.com/b.m3u8' ), item( 'Dash', 30, 'https://cdn-example.com/c.m3u8' ) ];
$tp  = Telemetry_MediaTailor::build_plan( $two, array_merge( $set, [ 'slate_url' => 'https://cdn.example.com/slate.m3u8' ] ), $now );
$sls = array_column( $tp['source_locations'], 'base_url', 'name' );
t( count( array_unique( $sls ) ) === count( $sls ) && ! array_diff( [ 'https://cdn.example.com', 'http://cdn.example.com', 'https://cdn-example.com' ], $sls ), 'servers whose names collide get separate source locations', json_encode( $sls ) );
$ok = true;
foreach ( $tp['vod_sources'] as $v ) { if ( strpos( $v['url'], $sls[ $v['source_location'] ] . '/' ) !== 0 ) $ok = false; }
t( $ok, 'every VOD source points at the source location of its own server' );
t( ( $sls['tm-cdn-example-com'] ?? '' ) === 'https://cdn.example.com', 'the first server keeps its plain name (existing AWS resources are reused)' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
