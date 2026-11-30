<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Suggestions: which library assets to add next.
 *
 * Given what is already in a schedule, the item just added and the time left to
 * fill, every library asset gets a score from four things:
 *   - series: the next episode after the last item, then other episodes of that series;
 *   - title: words it shares with the last item's title (or with what was typed);
 *   - metadata: same category, rating and year as the last item;
 *   - time: how well its length fits the time left, with an exact fit ranked highest.
 *     Once less than two hours are left, assets are suggested on their fit alone.
 * Assets whose rights have ended or not begun are left out, and ones already in the
 * schedule rank lower. Each suggestion carries its reasons in plain words.
 */
class Telemetry_Suggest {

    const LIMIT = 6;
    const TIGHT = 7200;   // with more time than this left, "it fits" alone is no reason to suggest something
    const STOP  = [ 'the', 'and', 'for', 'with', 'from', 'that', 'this', 'part', 'episode', 'season', 'show', 'new', 'live' ];

    private static function fold( $s ) { return Telemetry_Rights::fold( $s ); }

    /** The words of a title that say something, lower-cased. */
    public static function words( $title ) {
        $w = preg_split( '/[^\p{L}\p{N}]+/u', self::fold( $title ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        $w = array_filter( $w, function ( $x ) { return ( function_exists( 'mb_strlen' ) ? mb_strlen( $x ) : strlen( $x ) ) >= 3 && ! in_array( $x, self::STOP, true ) && ! ctype_digit( $x ); } );
        return array_values( array_unique( $w ) );
    }

    private static function tc( $s ) {
        $s = max( 0, intval( $s ) ); $h = intdiv( $s, 3600 ); $m = intdiv( $s % 3600, 60 ); $x = $s % 60;
        return $h ? sprintf( '%d:%02d:%02d', $h, $m, $x ) : sprintf( '%d:%02d', $m, $x );
    }

    /**
     * $ctx: remaining (seconds left to fill; 0 or less = unknown or none), last (the item
     * just added or the one before the gap: title, series, episode_num, category, rating,
     * date), used (items already scheduled: each {title, url}), q (text being typed),
     * list (main | broll | interstitial: which kinds of asset make sense).
     * Returns up to LIMIT of {id, item, score, reasons: [text], fit: text, fits: bool}.
     */
    public static function rank( array $library, array $ctx, $now = null ) {
        $now       = $now ?? time();
        $remaining = intval( $ctx['remaining'] ?? 0 );
        $last      = is_array( $ctx['last'] ?? null ) ? $ctx['last'] : [];
        $list      = (string) ( $ctx['list'] ?? 'main' );
        // A schedule row is a copy that may not carry everything (the Day editor keeps no
        // series, for one): fill in what the matching library asset knows.
        if ( ( $last['title'] ?? '' ) !== '' || ( $last['url'] ?? '' ) !== '' ) {
            $key = Telemetry_Rights::key_of( $last ); $tkey = self::fold( $last['title'] ?? '' ); $match = null;
            foreach ( $library as $a ) {
                if ( ! is_array( $a ) ) continue;
                if ( Telemetry_Rights::key_of( $a ) === $key ) { $match = $a; break; }
                if ( $match === null && $tkey !== '' && self::fold( $a['title'] ?? '' ) === $tkey ) $match = $a;
            }
            if ( $match ) foreach ( [ 'series', 'episode_num', 'category', 'rating', 'date' ] as $k ) if ( ( $last[ $k ] ?? '' ) === '' ) $last[ $k ] = (string) ( $match[ $k ] ?? '' );
        }
        $q_words   = self::words( $ctx['q'] ?? '' );
        $l_words   = self::words( $last['title'] ?? '' );
        $l_series  = self::fold( $last['series'] ?? '' );
        $l_cat     = strtolower( (string) ( $last['category'] ?? '' ) );
        $used      = [];
        foreach ( (array) ( $ctx['used'] ?? [] ) as $u ) if ( is_array( $u ) ) $used[ Telemetry_Rights::key_of( $u ) ] = true;

        // Episodes of the last item's series in order, to find the one that follows it.
        $next_ep = null;
        if ( $l_series !== '' ) {
            $eps = [];
            foreach ( $library as $id => $a ) if ( is_array( $a ) && intval( $a['duration'] ?? 0 ) > 0 && self::fold( $a['series'] ?? '' ) === $l_series ) $eps[ $id ] = (string) ( $a['episode_num'] ?? '' );
            uasort( $eps, 'strnatcasecmp' );
            $ids = array_keys( $eps );
            foreach ( $ids as $i => $id ) {
                $a = $library[ $id ];
                $same = ( ( $last['episode_num'] ?? '' ) !== '' && strcasecmp( (string) $a['episode_num'], (string) $last['episode_num'] ) === 0 ) || self::fold( $a['title'] ?? '' ) === self::fold( $last['title'] ?? '' );
                if ( $same ) { $next_ep = $ids[ $i + 1 ] ?? null; break; }
            }
        }

        $out = [];
        foreach ( $library as $id => $a ) {
            if ( ! is_array( $a ) ) continue;
            $dur = intval( $a['duration'] ?? 0 );
            if ( $dur <= 0 || trim( (string) ( $a['title'] ?? '' ) ) === '' ) continue;
            $cat = strtolower( (string) ( $a['category'] ?? 'feature' ) );
            // Each list takes its own kinds: programs in the sequence, loops in B-roll, promos and ads in breaks.
            $kind = $cat === 'broll' ? 'broll' : ( in_array( $cat, [ 'promo', 'commercial' ], true ) ? 'interstitial' : 'main' );
            if ( $kind !== $list ) continue;
            $rights = Telemetry_Rights::status( $a, $now );
            if ( in_array( $rights['state'], [ 'expired', 'not_yet' ], true ) ) continue;
            if ( self::fold( $a['title'] ) === self::fold( $last['title'] ?? '' ) && (string) ( $a['url'] ?? '' ) === (string) ( $last['url'] ?? "\0" ) ) continue;   // the item just added

            $score = 0; $reasons = [];
            $a_series = self::fold( $a['series'] ?? '' );
            if ( $next_ep !== null && (string) $id === (string) $next_ep ) {
                $score += 100;
                $reasons[] = 'Next episode of ' . $a['series'] . ( ( $a['episode_num'] ?? '' ) !== '' ? ' (' . $a['episode_num'] . ')' : '' );
            } elseif ( $l_series !== '' && $a_series === $l_series ) {
                $score += 35;
                $reasons[] = 'Also from ' . $a['series'];
            }
            $a_words = self::words( $a['title'] . ' ' . ( $a['series'] ?? '' ) );
            if ( $q_words ) {
                $hit = 0;
                foreach ( $q_words as $w ) foreach ( $a_words as $aw ) if ( strpos( $aw, $w ) === 0 ) { $hit++; break; }
                if ( $hit ) { $score += 45 * $hit / count( $q_words ); $reasons[] = 'Matches what you typed'; }
            }
            if ( $l_words && $a_words && ! ( $l_series !== '' && $a_series === $l_series ) ) {
                $shared = array_intersect( $l_words, $a_words );
                if ( $shared ) {
                    $score += 30 * count( $shared ) / count( array_unique( array_merge( $l_words, $a_words ) ) ) + 6;
                    $reasons[] = 'Similar title ("' . implode( '", "', array_slice( array_values( $shared ), 0, 2 ) ) . '")';
                }
            }
            $meta = [];
            if ( $l_cat !== '' && $cat === $l_cat && $list === 'main' && $cat !== 'feature' ) { $score += 8; $meta[] = 'category'; }
            if ( ( $last['rating'] ?? '' ) !== '' && ( $a['rating'] ?? '' ) === $last['rating'] ) { $score += 6; $meta[] = 'rating'; }
            if ( ( $last['date'] ?? '' ) !== '' && ( $a['date'] ?? '' ) === $last['date'] ) { $score += 3; $meta[] = 'year'; }
            if ( $meta ) $reasons[] = 'Same ' . implode( ' and ', $meta );

            $fit = ''; $fits = true;
            if ( $remaining > 0 ) {
                $left = $remaining - $dur;
                if ( abs( $left ) <= 30 ) { $score += 60; $fit = 'Fills the ' . self::tc( $remaining ) . ' left'; }
                elseif ( $left > 0 ) { $score += 30 * $dur / $remaining; if ( $remaining <= self::TIGHT ) $fit = 'Fits, leaving ' . self::tc( $left ); }
                else { $fits = false; $score -= 45 + min( 40, -$left / 60 ); $fit = 'Runs ' . self::tc( -$left ) . ' past the time left'; }
            }
            if ( isset( $used[ Telemetry_Rights::key_of( $a ) ] ) ) { $score -= 45; $reasons[] = 'Already in this schedule'; }
            if ( $rights['state'] === 'soon' ) $reasons[] = $rights['label'];
            if ( ! empty( $a['is_new'] ) ) $score += 2;

            $out[] = [ 'id' => (string) $id, 'item' => $a, 'score' => round( $score, 2 ), 'reasons' => $reasons, 'fit' => $fit, 'fits' => $fits ];
        }
        // Something has to recommend an asset: a link to the last item, a match, or a fit.
        $out = array_values( array_filter( $out, function ( $s ) use ( $remaining ) {
            $linked = (bool) array_filter( $s['reasons'], function ( $r ) { return $r !== 'Already in this schedule' && strpos( $r, 'Rights' ) !== 0 && strpos( $r, 'runs' ) === false; } );
            return $s['score'] > 0 && ( $linked || ( $remaining > 0 && $remaining <= self::TIGHT && $s['fits'] ) );
        } ) );
        // With time to fill, anything that fits comes before anything that runs over.
        usort( $out, function ( $x, $y ) { return (int) $y['fits'] <=> (int) $x['fits'] ?: $y['score'] <=> $x['score'] ?: strnatcasecmp( $x['item']['title'], $y['item']['title'] ); } );
        return array_slice( $out, 0, self::LIMIT );
    }

    /** AJAX: suggestions for the Schedule screen and the Day editor. */
    public static function handle_ajax() {
        check_ajax_referer( 'telemetry_library_search', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $raw = json_decode( wp_unslash( $_POST['context'] ?? '' ), true );
        if ( ! is_array( $raw ) ) wp_send_json_error( 'Bad request', 400 );
        $clean = function ( $it ) {
            $o = [];
            foreach ( [ 'title', 'series', 'episode_num', 'category', 'rating', 'date', 'url' ] as $k ) $o[ $k ] = mb_substr( sanitize_text_field( (string) ( is_array( $it ) ? ( $it[ $k ] ?? '' ) : '' ) ), 0, 500 );
            return $o;
        };
        $ctx = [
            'remaining' => max( 0, min( 7 * 86400, intval( $raw['remaining'] ?? 0 ) ) ),
            'last'      => $clean( $raw['last'] ?? [] ),
            'used'      => array_map( $clean, array_slice( (array) ( $raw['used'] ?? [] ), 0, 2000 ) ),
            'q'         => mb_substr( sanitize_text_field( (string) ( $raw['q'] ?? '' ) ), 0, 200 ),
            'list'      => in_array( $raw['list'] ?? 'main', [ 'main', 'broll', 'interstitial' ], true ) ? $raw['list'] : 'main',
        ];
        // Switched off on the Settings screen: answer with nothing, and the blocks stay hidden.
        $rows = class_exists( 'Telemetry_Settings' ) && ! Telemetry_Settings::get( 'suggestions' ) ? [] : self::rank( (array) get_option( 'xmltv_program_library', [] ), $ctx );
        wp_send_json_success( [ 'suggestions' => $rows, 'remaining' => $ctx['remaining'] ] );
    }
}
