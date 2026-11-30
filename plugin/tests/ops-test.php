<?php
/**
 * Operations tests. Run from the plugin folder:  php tests/ops-test.php
 * Activity log, version history, channel rules, the link check, the health summary
 * and backup files. No WordPress or database: options are an array, and the link
 * checker is a stand-in that answers from a table.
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
/** Stand-in for the real link checker: answers from $GLOBALS['probe']. */
class Telemetry_Preflight {
    public static $calls = [];
    public static function probe( $url, $expected = 0 ) { self::$calls[] = [ $url, $expected ]; return $GLOBALS['probe'][ $url ] ?? [ 'status' => 'ok', 'message' => 'Plays.' ]; }
}
class Telemetry_Admin { const TEMPLATE_OPTION = 'telemetry_day_templates'; }
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-mediatailor.php';
require __DIR__ . '/../includes/class-telemetry-ops.php';

$f = 0; $p = 0;
function t( $cond, $label, $extra = '' ) { global $f, $p; if ( $cond ) { $p++; return; } $f++; echo "FAIL: $label $extra\n"; }
function item( $title, $mins, $url, $extra = [] ) { return array_merge( [ 'title' => $title, 'duration' => (int) round( $mins * 60 ), 'category' => 'feature', 'url' => $url ], $extra ); }

$TZ      = new DateTimeZone( 'America/Chicago' );
$now     = ( new DateTime( '2026-11-10 09:00:00', $TZ ) )->getTimestamp();
$channel = [
    'key' => 'demo', 'id' => 'demo.tv', 'name' => 'Demo', 'start_date' => '2026-11-02', 'start_time' => '00:00:00', 'days' => 7, 'block_duration_hours' => 4,
    'broll_enable' => 'no', 'interstitials_enable' => 'no', 'promo_interval' => 30, 'commercial_interval' => 15, 'custom_days' => [],
    'programs' => [ item( 'Show A', 60, 'https://cdn.test/a.m3u8' ), item( 'Show B', 60, 'https://cdn.test/b.m3u8' ), item( 'No link', 30, '' ), item( 'Show A again', 30, 'https://cdn.test/a.m3u8' ) ],
    'broll' => [ item( 'Loop', 5, 'https://cdn.test/loop.m3u8' ) ], 'interstitials' => [], 'fixed' => [],
];

// ---- Activity log ----
for ( $i = 0; $i < Telemetry_Ops::MAX_LOG + 20; $i++ ) Telemetry_Ops::log( "Action $i", 'demo', 'detail' );
$log = Telemetry_Ops::get_log( 1000 );
t( count( $log ) === Telemetry_Ops::MAX_LOG && $log[0]['action'] === 'Action ' . ( Telemetry_Ops::MAX_LOG + 19 ), 'the log keeps the newest ' . Telemetry_Ops::MAX_LOG . ' entries, newest first' );
t( $log[0]['channel'] === 'demo' && $log[0]['user'] === 'system' && $log[0]['t'] > 0, 'a log entry records the channel, who and when' );

// ---- Version history ----
Telemetry_Ops::remember( 'demo', $channel );
Telemetry_Ops::remember( 'demo', $channel );   // nothing changed: not kept twice
t( count( Telemetry_Ops::versions( 'demo' ) ) === 1, 'saving twice without a change keeps one version' );
for ( $i = 0; $i < 14; $i++ ) { $c = $channel; $c['name'] = "Demo $i"; Telemetry_Ops::remember( 'demo', $c ); }
$vers = Telemetry_Ops::versions( 'demo' );
t( count( $vers ) === Telemetry_Ops::MAX_VERSIONS && $vers[0]['row']['channel_name'] === 'Demo 13', 'history keeps the last ' . Telemetry_Ops::MAX_VERSIONS . ' versions, newest first' );
$v = Telemetry_Ops::version( 'demo', $vers[3]['id'] );
t( $v && $v['row']['channel_name'] === 'Demo 10' && count( $v['lists']['main'] ) === 4 && $v['counts'] === [ 'main' => 4, 'broll' => 1, 'interstitial' => 0, 'fixed' => 0 ], 'a version holds the settings and the four lists as a save writes them' );
t( Telemetry_Ops::version( 'demo', 'nope' ) === null && Telemetry_Ops::versions( 'other' ) === [], 'unknown versions and channels' );

// ---- Rules ----
t( Telemetry_Ops::rules( 'demo' ) === [ 'repeat_hours' => 0, 'public' => false, 'playback_url' => '', 'no_mediatailor' => false ], 'defaults: no repeat warning, not public, no playback URL' );
$r = Telemetry_Ops::save_rules( 'demo', [ 'repeat_hours' => '999', 'public' => 'yes', 'playback_url' => ' https://x.test/out/v1/ch/index.m3u8 ' ] );
t( $r === [ 'repeat_hours' => 168, 'public' => true, 'playback_url' => 'https://x.test/out/v1/ch/index.m3u8', 'no_mediatailor' => false ] && Telemetry_Ops::rules( 'demo' ) === $r, 'rules are clamped and cleaned, and read back' );
t( Telemetry_Ops::clean_rules( [ 'public' => 'no', 'playback_url' => 'javascript:alert(1)', 'repeat_hours' => -3 ] ) === [ 'repeat_hours' => 0, 'public' => false, 'playback_url' => '', 'no_mediatailor' => false ] && Telemetry_Ops::clean_rules( [ 'no_mediatailor' => 'yes' ] )['no_mediatailor'] === true, 'a playback URL must be http(s); "no" is not public' );

// ---- Link check ----
$tg = Telemetry_Ops::check_targets( $channel, $now );
t( array_keys( $tg['urls'] ) === [ 'https://cdn.test/b.m3u8', 'https://cdn.test/a.m3u8' ] || array_keys( $tg['urls'] ) === [ 'https://cdn.test/a.m3u8', 'https://cdn.test/b.m3u8' ], 'each video is listed once however often it airs', json_encode( array_keys( $tg['urls'] ) ) );
t( array_keys( $tg['no_url'] ) === [ 'No link' ], 'items with no stream URL are listed separately' );
t( $tg['offair_secs'] === 12 * 3600 && $tg['next_gap'] !== null && $tg['next_gap']['secs'] === 3600 && $tg['until'] - $tg['from'] === 48 * 3600, 'off-air time in the next 48 hours (1 hour of each 4-hour block) and the next gap', json_encode( [ $tg['offair_secs'], $tg['next_gap'] ] ) );
$GLOBALS['probe'] = [ 'https://cdn.test/b.m3u8' => [ 'status' => 'error', 'message' => 'The server says the file doesn\'t exist (HTTP 404).' ] ];
$rep = Telemetry_Ops::check_channel( 'demo', $channel );
t( $rep['checked'] === 2 && $rep['total'] === 2 && $rep['errors'] === 2 && $rep['warnings'] === 0 && $rep['stopped'] === '', 'the report counts a dead link and a missing URL as problems', json_encode( $rep ) );
t( array_column( $rep['problems'], 'title' ) === [ 'No link', 'Show B' ] || array_column( $rep['problems'], 'title' ) === [ 'Show B', 'No link' ], 'problems name the items', json_encode( array_column( $rep['problems'], 'title' ) ) );
t( Telemetry_Ops::last_check( 'demo' )['errors'] === 2 && Telemetry_Ops::last_check( 'nobody' ) === null, 'the report is stored per channel' );
Telemetry_Preflight::$calls = [];
$rep2 = Telemetry_Ops::check_channel( 'demo', $channel, time() - 1 );   // no time left
t( $rep2['checked'] === 0 && $rep2['stopped'] === 'time' && Telemetry_Preflight::$calls === [], 'a check with no time left probes nothing and says it stopped' );

// ---- MediaTailor pulse and health summary ----
t( Telemetry_Ops::last_mt_fetch( 'demo' ) === null, 'no fetch recorded yet' );
Telemetry_Ops::note_mt_fetch( 'demo', [ 'programs' => [ 1, 2, 3 ], 'window' => [ 'to' => '2026-11-12T00:00:00Z' ], 'errors' => [] ] );
$fx = Telemetry_Ops::last_mt_fetch( 'demo' );
t( $fx['programs'] === 3 && $fx['errors'] === 0 && abs( $fx['time'] - time() ) < 5, 'a fetch of the script is recorded with its time and program count' );
$h = Telemetry_Ops::health_of( 'demo', $channel, $now );
t( $h['onair']['state'] === 'on' && $h['onair']['now']['title'] === 'Show B', 'health: what is on air (9:00 is one hour into the 8:00 block)', (string) ( $h['onair']['now']['title'] ?? '' ) );
t( $h['offair'] === 12 * 3600 && $h['videos'] === 2 && $h['no_url'] === 1 && $h['versions'] === Telemetry_Ops::MAX_VERSIONS && $h['last_save']['user'] === 'system', 'health: off-air time, videos, missing URLs and saves' );
t( $h['mt']['programs'] > 0 && $h['mt']['until'] > $now && $h['mt_fetch']['programs'] === 3 && $h['check']['errors'] === 1, 'health: MediaTailor queue, last fetch and last link check' );

// ---- Backup file ----
$GLOBALS['opts'][ Telemetry_Scheduler::WEEKLY_OPTION ] = [ 'demo' => [ 0 => [ [ 'title' => 'Sunday Movie', 'duration' => 7200, 'start' => 72000, 'category' => 'feature', 'url' => 'https://cdn.test/m.m3u8' ] ] ] ];
$GLOBALS['opts'][ Telemetry_Admin::TEMPLATE_OPTION ] = [ 'demo' => [ 'tpl_1' => [ 'name' => 'Holiday', 'items' => [ [ 'title' => 'Special', 'duration' => 3600, 'start' => 36000 ] ] ] ] ];
$bk = Telemetry_Ops::backup_of( 'demo', $channel );
t( $bk['telemetry_backup'] === 1 && $bk['row']['channel_name'] === 'Demo' && count( $bk['lists']['main'] ) === 4 && $bk['rules']['public'] === true && isset( $bk['weekly'][0] ) && isset( $bk['templates']['tpl_1'] ), 'a backup carries settings, lists, rules, weekly layouts and templates' );
$back = Telemetry_Ops::read_backup( json_encode( $bk ) );
t( is_array( $back ) && $back['row']['channel_name'] === 'Demo' && array_column( $back['lists']['main'], 'title' ) === [ 'Show A', 'Show B', 'No link', 'Show A again' ] && $back['weekly'][0][0]['title'] === 'Sunday Movie' && $back['templates'][0]['name'] === 'Holiday', 'a backup reads back complete' );
$evil = $bk; $evil['row']['channel_name'] = '<script>x</script>Name'; $evil['row']['days'] = 99999; $evil['lists']['main'][] = [ 'title' => 'Bad', 'duration' => 600, 'url' => 'javascript:alert(1)' ]; $evil['days'] = [ 'not-a-date' => [], '2026-12-25' => [ [ 'title' => 'Xmas', 'duration' => 3600, 'start' => 0 ], [ 'title' => '', 'duration' => 5, 'start' => 9 ] ] ];
$clean = Telemetry_Ops::read_backup( json_encode( $evil ) );
t( $clean['row']['channel_name'] === 'xName' && $clean['row']['days'] === 366 && end( $clean['lists']['main'] )['url'] === '' && array_keys( $clean['days'] ) === [ '2026-12-25' ] && count( $clean['days']['2026-12-25'] ) === 1, 'a backup is cleaned like any save: tags, limits, URLs, bad dates and bad items', json_encode( [ $clean['row']['channel_name'], $clean['row']['days'] ] ) );
t( is_string( Telemetry_Ops::read_backup( '{"hello":1}' ) ) && is_string( Telemetry_Ops::read_backup( 'not json' ) ), 'a file that is not a backup is refused with a message' );

echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
