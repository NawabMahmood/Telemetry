<?php
/** Settings tests. Run from the plugin folder:  php tests/settings-test.php */
if ( PHP_SAPI !== 'cli' ) exit;
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['opts'] = [];
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
require __DIR__ . '/../includes/class-telemetry-settings.php';
require __DIR__ . '/../includes/class-telemetry-scheduler.php';
require __DIR__ . '/../includes/class-telemetry-rights.php';
$p = 0; $f = 0;
function t( $ok, $label, $detail = '' ) { global $p, $f; if ( $ok ) { $p++; return; } $f++; echo "FAIL: $label" . ( $detail !== '' ? "\n      $detail" : '' ) . "\n"; }

t( Telemetry_Settings::all() === Telemetry_Settings::defaults(), 'nothing saved gives the defaults' );
$s = Telemetry_Settings::save( [ 'suggestions' => '', 'rights_soon_days' => '9999', 'asrun_keep_days' => '3', 'asrun_tolerance' => '123', 'junk' => 'x' ] );
t( $s === [ 'suggestions' => false, 'plain_words' => false, 'rights_soon_days' => 180, 'asrun_keep_days' => 30, 'asrun_tolerance' => 300 ], 'out-of-range values are brought into range and unknown keys dropped', json_encode( $s ) );
t( Telemetry_Settings::get( 'rights_soon_days' ) === 180 && Telemetry_Settings::get( 'nope' ) === null, 'get()' );
$GLOBALS['opts'][ Telemetry_Settings::OPTION ] = 'broken';
t( Telemetry_Settings::all() === Telemetry_Settings::defaults(), 'a damaged option falls back to the defaults' );
$GLOBALS['opts'][ Telemetry_Settings::OPTION ] = [ 'rights_soon_days' => 30 ];
t( Telemetry_Settings::get( 'asrun_keep_days' ) === 400 && Telemetry_Settings::get( 'suggestions' ) === true, 'settings added later get their defaults' );

// The rights warning follows the setting.
$asset = [ 'title' => 'x', 'rights_end' => '2026-12-20' ];
$now = ( new DateTime( '2026-11-25 12:00', wp_timezone() ) )->getTimestamp();
t( Telemetry_Rights::status( $asset, $now )['state'] === 'soon', 'with a 30-day warning, rights ending in 25 days are flagged' );
Telemetry_Settings::save( [ 'suggestions' => 1, 'rights_soon_days' => 14 ] );
t( Telemetry_Rights::status( $asset, $now )['state'] === 'ok', 'with a 14-day warning they are not' );

// The time zone belongs to WordPress on a website.
t( Telemetry_Settings::owns_timezone() === false && Telemetry_Settings::set_timezone( 'Europe/London' ) === false && ! isset( $GLOBALS['opts']['timezone_string'] ) && Telemetry_Settings::chosen_timezone() === '', 'on a website the time zone is left to WordPress' );
define( 'TELEMETRY_DESKTOP', true );
t( Telemetry_Settings::set_timezone( 'Mars/Olympus' ) === false && ! isset( $GLOBALS['opts']['timezone_string'] ), 'the desktop app refuses a time zone that does not exist' );
t( Telemetry_Settings::set_timezone( 'Europe/London' ) === true && Telemetry_Settings::chosen_timezone() === 'Europe/London', 'the desktop app sets a real one' );
t( Telemetry_Settings::set_timezone( '' ) === true && Telemetry_Settings::chosen_timezone() === '', '...and can go back to following the computer' );
echo "$p passed, $f failed\n";
exit( $f ? 1 : 0 );
