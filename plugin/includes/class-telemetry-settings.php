<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * App-wide options shown on the Settings screen (stored together in one option).
 * Per-user choices (theme, tips) and per-channel settings live where they always
 * did; the Settings screen only gathers them in one place.
 */
class Telemetry_Settings {

    const OPTION = 'telemetry_settings';

    public static function defaults() {
        return [
            'suggestions'      => true,   // the Suggestions block and the Day editor's Suggested tab
            'plain_words'      => false,  // everyday words in place of broadcast terms
            'rights_soon_days' => 14,     // "rights end soon" warning
            'asrun_keep_days'  => 400,    // how long the as-run record is kept
            'asrun_tolerance'  => 300,    // default "match starts within" when importing a playout log (seconds)
        ];
    }

    public static function clean( array $in ) {
        $d = self::defaults();
        $tol = intval( $in['asrun_tolerance'] ?? $d['asrun_tolerance'] );
        return [
            'suggestions'      => ! empty( $in['suggestions'] ) && $in['suggestions'] !== 'no',
            'plain_words'      => ! empty( $in['plain_words'] ) && $in['plain_words'] !== 'no',
            'rights_soon_days' => max( 1, min( 180, intval( $in['rights_soon_days'] ?? $d['rights_soon_days'] ) ) ),
            'asrun_keep_days'  => max( 30, min( 3650, intval( $in['asrun_keep_days'] ?? $d['asrun_keep_days'] ) ) ),
            'asrun_tolerance'  => in_array( $tol, [ 60, 300, 900, 1800 ], true ) ? $tol : $d['asrun_tolerance'],
        ];
    }

    public static function all() {
        $s = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
        return self::clean( array_merge( self::defaults(), is_array( $s ) ? $s : [] ) );
    }

    public static function get( $key ) {
        $all = self::all();
        return $all[ $key ] ?? null;
    }

    public static function save( array $in ) {
        $clean = self::clean( $in );
        update_option( self::OPTION, $clean, false );
        return $clean;
    }

    /** True in the desktop app, where Telemetry owns the time zone; on a website WordPress does. */
    public static function owns_timezone() { return defined( 'TELEMETRY_DESKTOP' ) && TELEMETRY_DESKTOP; }

    /** The time zone chosen on the Settings screen, or '' when following the computer (desktop app). */
    public static function chosen_timezone() { return self::owns_timezone() ? (string) get_option( 'timezone_string', '' ) : ''; }

    /** Sets the time zone (desktop app only). Returns false for a name PHP doesn't know. */
    public static function set_timezone( $name ) {
        $name = trim( (string) $name );
        if ( ! self::owns_timezone() ) return false;
        if ( $name === '' ) { update_option( 'timezone_string', '' ); return true; }   // follow the computer
        if ( ! in_array( $name, timezone_identifiers_list(), true ) ) return false;
        update_option( 'timezone_string', $name );
        return true;
    }
}
