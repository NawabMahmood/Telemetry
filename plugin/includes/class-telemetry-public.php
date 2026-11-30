<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Telemetry_Public — what visitors can see, through two shortcodes:
 *
 *   [telemetry_guide channel="key"]    what's on now and next, and the day's schedule
 *   [telemetry_player channel="key"]   the channel's stream, with the current program under it
 *
 * Both show a channel only when its "Show this channel on the public site" setting is on
 * (Telemetry_Ops::rules()['public']); otherwise visitors get nothing and an administrator
 * gets a note saying why. Only titles, times, descriptions and categories are shown: no
 * stream URLs of individual videos, and never the feed token.
 */
class Telemetry_Public {

    private static $styled = false;

    public static function init() {
        add_shortcode( 'telemetry_guide', [ __CLASS__, 'guide_shortcode' ] );
        add_shortcode( 'telemetry_player', [ __CLASS__, 'player_shortcode' ] );
        add_action( 'wp_ajax_telemetry_now', [ __CLASS__, 'handle_now' ] );
        add_action( 'wp_ajax_nopriv_telemetry_now', [ __CLASS__, 'handle_now' ] );
    }

    /** The channel if it exists and is public, else null. */
    private static function public_channel( $key ) {
        $key = sanitize_title( (string) $key );
        if ( $key === '' || ! Telemetry_Ops::rules( $key )['public'] ) return null;
        return Telemetry_Scheduler::load_channel( $key );
    }

    /** Nothing for visitors; for an administrator, why nothing shows. */
    private static function unavailable( $key ) {
        if ( ! current_user_can( 'manage_options' ) ) return '';
        return '<p class="telemetry-note"><em>' . esc_html( sprintf( 'Telemetry: the channel "%s" doesn\'t exist or isn\'t public, so visitors see nothing here. Turn on "Show this channel on the public site" in its Channel settings. (Only administrators see this note.)', (string) $key ) ) . '</em></p>';
    }

    /** What a visitor sees for one event: no URLs. */
    private static function shown( array $e ) {
        return [
            'title'    => (string) ( $e['title'] ?? '' ),
            'sub'      => (string) ( $e['sub_title'] ?? '' ),
            'desc'     => (string) ( $e['desc'] ?? '' ),
            'category' => (string) ( $e['category'] ?? '' ),
            'start'    => intval( $e['start_ts'] ),
            'end'      => intval( $e['end_ts'] ),
            'live'     => ! empty( $e['is_live'] ) || strtolower( (string) ( $e['category'] ?? '' ) ) === 'live',
            'new'      => ! empty( $e['is_new'] ),
        ];
    }

    /** Programs only: off-air time, B-roll fill, ads and promos aren't guide entries. */
    public static function is_program( array $e ) {
        return ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_PROGRAM && strtolower( (string) ( $e['category'] ?? '' ) ) !== 'broll';
    }

    /** {state, now, next} for a channel, programs only. */
    public static function now_next( array $channel, $now = null ) {
        $now    = $now ?? time();
        $events = array_values( array_filter( Telemetry_Scheduler::build_window( $channel, $now, $now + 86400 )['events'], [ __CLASS__, 'is_program' ] ) );
        $cur = null; $next = null;
        foreach ( $events as $e ) {
            if ( $e['start_ts'] <= $now && $now < $e['end_ts'] ) { $cur = self::shown( $e ); continue; }
            if ( $e['start_ts'] > $now ) { $next = self::shown( $e ); break; }
        }
        return [ 'now' => $cur, 'next' => $next ];
    }

    private static function styles() {
        if ( self::$styled ) return '';
        self::$styled = true;
        return '<style>
.telemetry-guide,.telemetry-player{font:inherit;line-height:1.45;margin:1.2em 0}
.telemetry-onnow{display:flex;gap:1.2em;flex-wrap:wrap;padding:.8em 1em;border:1px solid rgba(128,128,128,.35);border-radius:8px;margin-bottom:.8em}
.telemetry-onnow>div{flex:1 1 220px;min-width:0}
.telemetry-label{display:block;font-size:.75em;letter-spacing:.06em;text-transform:uppercase;opacity:.7}
.telemetry-onnow strong{display:block;font-size:1.1em}
.telemetry-list{list-style:none;margin:0;padding:0}
.telemetry-list li{display:grid;grid-template-columns:7.5em minmax(0,1fr);gap:.2em 1em;padding:.55em 0;border-top:1px solid rgba(128,128,128,.25);margin:0}
.telemetry-list li.is-now{font-weight:600}
.telemetry-time{font-variant-numeric:tabular-nums;white-space:nowrap}
.telemetry-meta{font-size:.85em;opacity:.75;font-weight:400}
.telemetry-tag{display:inline-block;font-size:.72em;font-weight:600;padding:0 .45em;border-radius:999px;border:1px solid currentColor;margin-left:.4em;vertical-align:middle}
.telemetry-day{margin:1em 0 .2em;font-size:1em}
.telemetry-player video{display:block;width:100%;aspect-ratio:16/9;background:#000}
.telemetry-player .telemetry-onnow{margin:.6em 0 0}
</style>';
    }

    /** An "add to calendar" link for one program: a small calendar file built into the link itself. */
    private static function calendar_link( array $p, $channel_name ) {
        $ics = Telemetry_Export::build_ics( [ [ 'kind' => 'program', 'category' => $p['category'], 'title' => $p['title'], 'sub_title' => $p['sub'], 'desc' => $p['desc'], 'start_ts' => $p['start'], 'end_ts' => $p['end'] ] ], [ 'name' => $channel_name ] );
        return '<a class="telemetry-cal" href="data:text/calendar;charset=utf-8,' . rawurlencode( $ics ) . '" download="' . esc_attr( sanitize_title( $p['title'] ) ?: 'program' ) . '.ics">' . esc_html( __( 'Add to calendar', 'telemetry' ) ) . '</a>';
    }

    private static function now_box( array $nn, $empty = null ) {
        if ( $empty === null ) $empty = __( 'Nothing is on right now.', 'telemetry' );
        $fmt = function ( $p ) { return wp_date( 'g:i A', $p['start'] ) . ' – ' . wp_date( 'g:i A', $p['end'] ); };
        $h   = '<div class="telemetry-onnow">';
        $h  .= '<div class="telemetry-now"><span class="telemetry-label">' . esc_html( __( 'On now', 'telemetry' ) ) . '</span>' . ( $nn['now'] ? '<strong>' . esc_html( $nn['now']['title'] ) . '</strong><span class="telemetry-meta">' . esc_html( $fmt( $nn['now'] ) ) . '</span>' : '<strong>' . esc_html( $empty ) . '</strong>' ) . '</div>';
        if ( $nn['next'] ) $h .= '<div class="telemetry-next"><span class="telemetry-label">' . esc_html( __( 'Up next', 'telemetry' ) ) . '</span><strong>' . esc_html( $nn['next']['title'] ) . '</strong><span class="telemetry-meta">' . esc_html( $fmt( $nn['next'] ) ) . '</span></div>';
        return $h . '</div>';
    }

    /**
     * [telemetry_guide channel="key" days="1" now="yes" calendar="yes"]
     * The channel's programs from the start of today (site time) for `days` days (1 to 7).
     */
    public static function guide_shortcode( $atts ) {
        $a       = shortcode_atts( [ 'channel' => '', 'days' => 1, 'now' => 'yes', 'calendar' => 'yes' ], $atts, 'telemetry_guide' );
        $channel = self::public_channel( $a['channel'] );
        if ( ! $channel ) return self::unavailable( $a['channel'] );
        $days  = max( 1, min( 7, intval( $a['days'] ) ) );
        $now   = time();
        $from  = Telemetry_Scheduler::guide_start( $now );
        $until = Telemetry_Scheduler::day_bounds( Telemetry_Scheduler::shift_date( Telemetry_Scheduler::local_date( $now ), $days - 1 ) )[1];
        $list  = array_map( [ __CLASS__, 'shown' ], array_values( array_filter( Telemetry_Scheduler::build_window( $channel, $from, $until )['events'], [ __CLASS__, 'is_program' ] ) ) );

        $h = self::styles() . '<div class="telemetry-guide" data-channel="' . esc_attr( $channel['key'] ) . '">';
        if ( $a['now'] !== 'no' ) $h .= self::now_box( self::now_next( $channel, $now ) );
        if ( ! $list ) return $h . '<p>' . esc_html( __( 'Nothing is scheduled.', 'telemetry' ) ) . '</p></div>';
        $day = '';
        foreach ( $list as $p ) {
            if ( $p['end'] <= $from ) continue;
            $d = wp_date( 'Y-m-d', max( $p['start'], $from ) );
            if ( $d !== $day ) {
                if ( $day !== '' ) $h .= '</ul>';
                if ( $days > 1 ) $h .= '<h3 class="telemetry-day">' . esc_html( wp_date( 'l, F j', max( $p['start'], $from ) ) ) . '</h3>';
                $h  .= '<ul class="telemetry-list">';
                $day = $d;
            }
            $is_now = $p['start'] <= $now && $now < $p['end'];
            $h .= '<li' . ( $is_now ? ' class="is-now"' : '' ) . '><span class="telemetry-time">' . esc_html( wp_date( 'g:i A', $p['start'] ) ) . '</span><span>' . esc_html( $p['title'] );
            if ( $p['sub'] !== '' ) $h .= ': ' . esc_html( $p['sub'] );
            if ( $p['live'] ) $h .= '<span class="telemetry-tag">' . esc_html( __( 'Live', 'telemetry' ) ) . '</span>';
            if ( $p['new'] ) $h .= '<span class="telemetry-tag">' . esc_html( __( 'New', 'telemetry' ) ) . '</span>';
            $meta = [];
            if ( $p['desc'] !== '' ) $meta[] = esc_html( $p['desc'] );
            if ( $a['calendar'] !== 'no' && $p['start'] > $now ) $meta[] = self::calendar_link( $p, $channel['name'] );
            if ( $meta ) $h .= '<br><span class="telemetry-meta">' . implode( ' · ', $meta ) . '</span>';
            $h .= '</span></li>';
        }
        $h .= '</ul><p class="telemetry-meta">' . esc_html( sprintf( /* translators: %s: time zone abbreviation, e.g. CST */ __( 'Times are in %s.', 'telemetry' ), wp_date( 'T', $now ) ) ) . '</p></div>';
        return $h;
    }

    /**
     * [telemetry_player channel="key" autoplay="no"]
     * Plays the channel's Playback URL (set in its Channel settings) and shows what's on,
     * refreshed every 30 seconds.
     */
    public static function player_shortcode( $atts ) {
        $a       = shortcode_atts( [ 'channel' => '', 'autoplay' => 'no' ], $atts, 'telemetry_player' );
        $channel = self::public_channel( $a['channel'] );
        if ( ! $channel ) return self::unavailable( $a['channel'] );
        $src = Telemetry_Ops::rules( $channel['key'] )['playback_url'];
        if ( $src === '' ) {
            return current_user_can( 'manage_options' ) ? '<p class="telemetry-note"><em>' . esc_html( 'Telemetry: this channel has no Playback URL yet. Paste the URL the MediaTailor script prints into the channel\'s Channel settings. (Only administrators see this note.)' ) . '</em></p>' : '';
        }
        wp_enqueue_script( 'telemetry-hls', TELEMETRY_PLUGIN_URL . 'assets/vendor/hls/hls.min.js', [], TELEMETRY_VERSION, true );
        $id   = 'telemetry-player-' . wp_rand( 1000, 999999 );
        $data = [ 'id' => $id, 'src' => $src, 'channel' => $channel['key'], 'ajax' => admin_url( 'admin-ajax.php' ), 'autoplay' => $a['autoplay'] === 'yes',
                  'now' => __( 'On now', 'telemetry' ), 'next' => __( 'Up next', 'telemetry' ), 'none' => __( 'Nothing is on right now.', 'telemetry' ) ];
        $js   = '(function(c){function go(){var b=document.getElementById(c.id);if(!b)return;var v=b.querySelector("video"),n=b.querySelector(".telemetry-onnow");'
              . 'if(window.Hls&&window.Hls.isSupported()){var h=new window.Hls();h.loadSource(c.src);h.attachMedia(v);}else{v.src=c.src;}'
              . 'if(c.autoplay){v.muted=true;var p=v.play();if(p&&p.catch)p.catch(function(){});}'
              . 'function t(x){var d=document.createElement("div");d.textContent=x==null?"":String(x);return d.innerHTML;}'
              . 'function tick(){fetch(c.ajax+"?action=telemetry_now&channel="+encodeURIComponent(c.channel)).then(function(r){return r.json();}).then(function(j){if(!j||!j.success)return;var d=j.data,s="";'
              . 's+="<div class=\\"telemetry-now\\"><span class=\\"telemetry-label\\">"+t(c.now)+"</span><strong>"+t(d.now?d.now.title:c.none)+"</strong>"+(d.now?"<span class=\\"telemetry-meta\\">"+t(d.now.range)+"</span>":"")+"</div>";'
              . 'if(d.next)s+="<div class=\\"telemetry-next\\"><span class=\\"telemetry-label\\">"+t(c.next)+"</span><strong>"+t(d.next.title)+"</strong><span class=\\"telemetry-meta\\">"+t(d.next.range)+"</span></div>";n.innerHTML=s;}).catch(function(){});}'
              . 'setInterval(tick,30000);}if(document.readyState==="complete")go();else window.addEventListener("load",go);})(' . wp_json_encode( $data ) . ');';
        return self::styles() . '<div class="telemetry-player" id="' . esc_attr( $id ) . '"><video controls playsinline></video>' . self::now_box( self::now_next( $channel ) ) . '</div><script>' . $js . '</script>';
    }

    /** AJAX (public): what's on now and next on a public channel. */
    public static function handle_now() {
        $channel = self::public_channel( wp_unslash( $_GET['channel'] ?? '' ) );
        if ( ! $channel ) wp_send_json_error( 'Not available', 404 );
        $nn  = self::now_next( $channel );
        $out = [];
        foreach ( [ 'now', 'next' ] as $k ) {
            $out[ $k ] = $nn[ $k ] ? [ 'title' => $nn[ $k ]['title'], 'range' => wp_date( 'g:i A', $nn[ $k ]['start'] ) . ' – ' . wp_date( 'g:i A', $nn[ $k ]['end'] ) ] : null;
        }
        wp_send_json_success( $out );
    }
}
