<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Admin::render_grid_view(): $channels, $schedules, $custom_day, $tz_obj,
// $day_start, $active_date, $windows, $active_slot, $win_start, $win_end, $zoom (px per minute).
//
// Laid out like the Day editor: time runs down the page, to scale, with one lane per
// channel, hour lines and guides at :15, :30 and :45. It uses the Day editor's styles.
$win_len = max( 1, $win_end - $win_start );
$zooms   = [ '1.5' => 'Compact', '3' => 'Normal', '6' => 'Detailed', '12' => 'Close-up' ];
$zoom    = isset( $zooms[ (string) $zoom ] ) ? (float) $zoom : 3.0;
$y       = function ( $secs ) use ( $zoom ) { return round( $secs * $zoom / 60, 2 ); };   // seconds → px
$height  = $y( $win_len );

$grid_url = function ( $args ) use ( $active_date, $zoom ) {
    return add_query_arg( array_merge( [ 'page' => 'xmltv-generator', 'view' => 'grid', 'epg_date' => $active_date, 'zoom' => $zoom ], $args ), admin_url( 'admin.php' ) );
};
$prev_day = ( clone $day_start )->modify( '-1 day' )->format( 'Y-m-d' );
$next_day = ( clone $day_start )->modify( '+1 day' )->format( 'Y-m-d' );
$now      = time();
$now_at   = ( $now >= $win_start && $now < $win_end ) ? $now - $win_start : null;

$cat_labels = [ 'feature' => 'Feature', 'promo' => 'Promo', 'commercial' => 'Ad', 'broll' => 'B-roll', 'live' => 'Live', 'gap' => 'Off air' ];
$human      = function ( $s ) {
    $s = max( 0, intval( $s ) );
    $h = intdiv( $s, 3600 ); $m = intdiv( $s % 3600, 60 ); $sec = $s % 60;
    if ( $h ) return $h . 'h ' . sprintf( '%02d', $m ) . 'm';
    if ( $m ) return $m . 'm' . ( $sec ? ' ' . sprintf( '%02d', $sec ) . 's' : '' );
    return $sec . 's';
};
$cols     = max( 1, count( $channels ) );
$template = '64px repeat(' . $cols . ', minmax(190px, 1fr))';
$scroll_to = null;   // where the timeline opens: an hour before now, else just above the first program
if ( $now_at !== null ) $scroll_to = max( 0, $y( $now_at - 3600 ) );
?>
<?php telemetry_app_open( 'grid', [ 'title' => 'Guide grid' ] ); ?>
    <div class="tm-toolbar">
        <h1><?php echo esc_html( wp_date( 'l, F j', $day_start->getTimestamp(), $tz_obj ) ); ?></h1>
        <form method="get" class="tm-daynav">
            <input type="hidden" name="page" value="xmltv-generator">
            <input type="hidden" name="view" value="grid">
                        <input type="hidden" name="zoom" value="<?php echo esc_attr( $zoom ); ?>">
            <a class="tm-btn" href="<?php echo esc_url( $grid_url( [ 'epg_date' => $prev_day ] ) ); ?>" title="Previous day"><span class="dashicons dashicons-arrow-left-alt2"></span><span class="screen-reader-text">Previous day</span></a>
            <label class="screen-reader-text" for="epg_date">Date</label>
            <input type="date" id="epg_date" name="epg_date" value="<?php echo esc_attr( $active_date ); ?>" onchange="this.form.submit()">
            <a class="tm-btn" href="<?php echo esc_url( $grid_url( [ 'epg_date' => $next_day ] ) ); ?>" title="Next day"><span class="dashicons dashicons-arrow-right-alt2"></span><span class="screen-reader-text">Next day</span></a>
            <a class="tm-btn" href="<?php echo esc_url( $grid_url( [ 'epg_date' => wp_date( 'Y-m-d' ) ] ) ); ?>">Today</a>
        </form>
<?php
        // Jump to a part of the day (the grid scrolls; these replace the old 4-hour windows).
        $jumps = [];
        foreach ( [ 'Morning' => 6, 'Afternoon' => 12, 'Evening' => 18 ] as $jl => $jh ) {
            $jt = ( clone $day_start )->setTime( $jh, 0 )->getTimestamp() - $win_start;
            if ( $jt >= 0 && $jt < $win_len ) $jumps[ $jl ] = $y( $jt );
        }
        if ( $now_at !== null ) $jumps = [ 'Now' => max( 0, $y( $now_at - 3600 ) ) ] + $jumps;
        ?>
        <?php if ( $jumps && ! empty( $channels ) ) : ?>
            <div class="tm-seg tm-day-zoom" role="group" aria-label="Jump to">
                <?php foreach ( $jumps as $jl => $jpx ) : ?><button type="button" data-grid-jump="<?php echo intval( $jpx ); ?>"><?php echo esc_html( $jl ); ?></button><?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if ( empty( $channels ) ) : ?>
        <div class="tm-panel"><div class="tm-empty">There are no channels yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator' ) ); ?>">Create one on the Schedule screen.</a></div></div>
    <?php else : ?>
        <section class="tm-panel tm-gridv" aria-label="Guide">
            <div class="tm-day-viewbar">
                <nav class="tm-seg" aria-label="Zoom">
                    <?php foreach ( $zooms as $z => $label ) : ?>
                        <a href="<?php echo esc_url( $grid_url( [ 'zoom' => $z ] ) ); ?>" <?php echo (float) $z === $zoom ? 'aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a>
                    <?php endforeach; ?>
                </nav>
                <div class="tm-legend" aria-hidden="true">
                    <?php foreach ( $cat_labels as $k => $label ) : ?>
                        <span><i class="<?php echo $k === 'gap' ? 'is-gap' : ''; ?>" style="--c: var(--tm-cat-<?php echo esc_attr( $k ); ?>); --t: var(--tm-cat-<?php echo esc_attr( $k ); ?>-tint);"></i><?php echo esc_html( $label ); ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="tm-day-scroll tm-gridv-scroll" id="tm-gridv-scroll">
                <div class="tm-gridv-inner" style="min-width: <?php echo intval( 64 + $cols * 190 ); ?>px;">
                    <div class="tm-day-head tm-gridv-head" style="grid-template-columns: <?php echo esc_attr( $template ); ?>;">
                        <span>Time</span>
                        <?php foreach ( $channels as $ch_key => $ch ) :
                            $out_of_range = $win_end <= $schedules[ $ch_key ]['start_ts'];   // the channel hasn't started yet
                            $ws_url       = add_query_arg( [ 'page' => 'xmltv-generator', 'channel' => $ch_key ], admin_url( 'admin.php' ) );
                            $day_url      = add_query_arg( [ 'page' => 'xmltv-generator', 'view' => 'day', 'channel' => $ch_key, 'date' => $active_date ], admin_url( 'admin.php' ) ); ?>
                            <span class="tm-gridv-ch" title="<?php echo esc_attr( $ch['name'] . ' (' . $ch['id'] . ')' ); ?>">
                                <strong><a href="<?php echo esc_url( $ws_url ); ?>" title="Open this channel's schedule"><?php echo esc_html( $ch['name'] ); ?></a></strong>
                                <?php if ( ! empty( $custom_day[ $ch_key ] ) ) : ?><span class="tm-badge-custom">Custom day</span><?php endif; ?>
                                <?php if ( ! $out_of_range ) : ?>
                                    <a class="tm-day-link tm-icon" href="<?php echo esc_url( $day_url ); ?>" title="<?php echo ! empty( $custom_day[ $ch_key ] ) ? 'Edit this day\'s layout' : 'Customize this day'; ?>"><span class="dashicons dashicons-calendar-alt"></span><span class="screen-reader-text"><?php echo ! empty( $custom_day[ $ch_key ] ) ? 'Edit this day\'s layout' : 'Customize this day'; ?></span></a>
                                <?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </div>

                    <div class="tm-day-canvas tm-gridv-canvas" style="grid-template-columns: <?php echo esc_attr( $template ); ?>; height: <?php echo esc_attr( $height ); ?>px;">
                        <?php
                        // Hour lines and labels, and the :15 / :30 / :45 guides. Steps are elapsed
                        // hours labelled in site time, so a 23- or 25-hour day reads correctly.
                        $lines = ''; $marks = ''; $ticks = '';
                        for ( $t = 0; $t < $win_len; $t += 3600 ) {
                            $lines .= '<div class="tm-dline" style="top:' . $y( $t ) . 'px"></div>';
                            $marks .= '<div class="tm-dmark" style="top:' . $y( $t ) . 'px">' . esc_html( wp_date( 'g A', $win_start + $t, $tz_obj ) ) . '</div>';
                            if ( $t > 0 ) $ticks .= '<div class="tm-dtick is-hour" style="top:' . $y( $t ) . 'px"></div>';
                            foreach ( [ 900, 1800, 2700 ] as $q ) {
                                if ( $t + $q >= $win_len ) continue;
                                $half   = $q === 1800;
                                $ticks .= '<div class="tm-dtick ' . ( $half ? 'is-half' : 'is-quarter' ) . '" style="top:' . $y( $t + $q ) . 'px"></div>';
                                if ( $half || $zoom >= 3 ) $marks .= '<div class="tm-dmark is-minor' . ( $half ? ' is-half' : '' ) . '" style="top:' . $y( $t + $q ) . 'px">:' . esc_html( wp_date( 'i', $win_start + $t + $q, $tz_obj ) ) . '</div>';
                            }
                        }
                        ?>
                        <div class="tm-dgrid" aria-hidden="true"><?php echo $lines; // built above from numbers and escaped labels ?></div>
                        <div class="tm-day-gutter" aria-hidden="true"><?php echo $marks; ?></div>

                        <?php foreach ( $channels as $ch_key => $ch ) :
                            $schedule     = $schedules[ $ch_key ];
                            $out_of_range = $win_end <= $schedule['start_ts']; ?>
                            <div class="tm-day-lane tm-gridv-lane" role="list" aria-label="<?php echo esc_attr( $ch['name'] ); ?>">
                                <?php if ( $out_of_range ) : ?>
                                    <div class="tm-gridv-note">Nothing scheduled yet. This channel starts <?php echo esc_html( wp_date( 'M j', $schedule['start_ts'], $tz_obj ) ); ?>.<br><a href="<?php echo esc_url( add_query_arg( [ 'page' => 'xmltv-generator', 'channel' => $ch_key ], admin_url( 'admin.php' ) ) ); ?>">Change its start date</a></div>
                                <?php else :
                                    // Back-to-back B-roll clips are one "fill" as far as a viewer is concerned:
                                    // draw them as a single block and list the clips in the tooltip.
                                    $blocks = [];
                                    foreach ( $schedule['events'] as $ev ) {
                                        $last = count( $blocks ) - 1;
                                        if ( ( $ev['kind'] ?? '' ) === 'broll' && $last >= 0 && ( $blocks[ $last ]['kind'] ?? '' ) === 'broll' && $blocks[ $last ]['end_ts'] === $ev['start_ts'] ) {
                                            $blocks[ $last ]['end_ts']    = $ev['end_ts'];
                                            $blocks[ $last ]['duration'] += $ev['duration'];
                                            $blocks[ $last ]['clips'][]   = $ev['title'];
                                            continue;
                                        }
                                        if ( ( $ev['kind'] ?? '' ) === 'broll' ) $ev['clips'] = [ $ev['title'] ];
                                        $blocks[] = $ev;
                                    }
                                    $lane_day = add_query_arg( [ 'page' => 'xmltv-generator', 'view' => 'day', 'channel' => $ch_key, 'date' => $active_date ], admin_url( 'admin.php' ) );
                                    foreach ( $blocks as $ev ) :
                                        $s = max( $ev['start_ts'], $win_start );
                                        $e = min( $ev['end_ts'], $win_end );
                                        if ( $e <= $s ) continue;
                                        if ( $scroll_to === null && ( $ev['kind'] ?? '' ) !== 'gap' ) $scroll_to = max( 0, $y( $s - $win_start - 1800 ) );
                                        $top   = $y( $s - $win_start );
                                        $h     = $y( $e - $s );
                                        $size  = $h < 16 ? ' is-tiny' : ( $h < 42 ? ' is-short' : '' );
                                        $kind  = $ev['kind'] ?? 'program';
                                        $cat   = $kind === 'gap' ? 'gap' : ( $kind === 'broll' ? 'broll' : strtolower( $ev['category'] ?? 'feature' ) );
                                        if ( ! isset( $cat_labels[ $cat ] ) ) $cat = 'feature';
                                        $start = wp_date( 'g:i A', $ev['start_ts'], $tz_obj );
                                        $range = $start . '–' . wp_date( 'g:i A', $ev['end_ts'], $tz_obj );
                                        $cut   = ! empty( $ev['truncated'] ) && $kind !== 'gap' && $kind !== 'broll';
                                        $clips = $kind === 'broll' ? count( $ev['clips'] ) : 0;
                                        $label = $kind === 'broll' ? 'B-roll fill' : $ev['title'];
                                        $meta  = $human( $ev['duration'] ) . ' · ' . ( $kind === 'broll' ? $clips . ( $clips === 1 ? ' clip' : ' clips' ) : $cat_labels[ $cat ] ) . ( $cut ? ' · cut short' : '' );
                                        $tip   = $label . "\n" . $range . ' (' . Telemetry_Scheduler::fmt( $ev['duration'] ) . ")\n" . ( $kind === 'broll' ? 'Clips: ' . implode( ', ', array_unique( $ev['clips'] ) ) : $cat_labels[ $cat ] ) . ( $cut ? "\nCut short" : '' );
                                        // Clicking a block opens this channel's Day editor at that time.
                                        $open = $lane_day . '#at=' . max( 0, min( 86399, $s - $day_start->getTimestamp() ) );
                                        if ( $kind === 'gap' ) : ?>
                                            <a class="tm-dgap" role="listitem" href="<?php echo esc_url( $open ); ?>" style="top: <?php echo esc_attr( $top ); ?>px; height: <?php echo esc_attr( $h ); ?>px;" title="<?php echo esc_attr( 'Off air' . "\n" . $range . "\nClick to open the Day editor here" ); ?>"><?php if ( $h >= 18 ) : ?><span>Off air · <?php echo esc_html( $human( $e - $s ) ); ?></span><?php endif; ?></a>
                                        <?php else : ?>
                                            <a class="tm-dblk<?php echo esc_attr( $size . ( $kind === 'broll' ? ' is-fill is-group' : '' ) . ( $cut ? ' is-cut' : '' ) ); ?>" role="listitem" href="<?php echo esc_url( $open ); ?>" data-cat="<?php echo esc_attr( $cat ); ?>" style="top: <?php echo esc_attr( $top ); ?>px; height: <?php echo esc_attr( max( 3, $h ) ); ?>px;" title="<?php echo esc_attr( $tip . "\nClick to open the Day editor here" ); ?>">
                                                <span class="tm-dblk-time"><?php echo esc_html( $start ); ?></span>
                                                <span class="tm-dblk-title"><?php echo esc_html( $label ); ?></span>
                                                <span class="tm-dblk-meta"><?php echo esc_html( $meta ); ?></span>
                                            </a>
                                        <?php endif;
                                    endforeach;
                                endif; ?>
                            </div>
                        <?php endforeach; ?>

                        <div class="tm-dticks" aria-hidden="true"><?php echo $ticks; ?></div>
                        <?php if ( $now_at !== null ) : ?>
                            <div class="tm-dnow" style="top: <?php echo esc_attr( $y( $now_at ) ); ?>px;"><span>Now</span></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
        <?php if ( $scroll_to ) : // open at "now" (or the first program), like the Day editor ?>
            <script>(function () { var s = document.getElementById('tm-gridv-scroll'); if (s) s.scrollTop = <?php echo intval( $scroll_to ); ?>; })();</script>
        <?php endif; ?>
        <script>document.querySelectorAll('[data-grid-jump]').forEach(function (b) { b.addEventListener('click', function () { var s = document.getElementById('tm-gridv-scroll'); if (s) s.scrollTo({ top: +b.getAttribute('data-grid-jump'), behavior: 'smooth' }); }); });</script>
    <?php endif; ?>
<?php telemetry_app_close(); ?>
