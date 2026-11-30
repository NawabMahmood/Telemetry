<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_AsRun::render_view(): $channels, $key, $date, $today, $rows,
// $summary, $dates (days with a record, newest first), $campaign_names, $now.
$here  = Telemetry_AsRun::url( [ 'channel' => $key, 'date' => $date ] );
$tz    = Telemetry_Scheduler::site_timezone();
$clock = function ( $ts ) use ( $tz ) { return $ts ? ( new DateTime( '@' . intval( $ts ) ) )->setTimezone( $tz )->format( 'g:i:s A' ) : ''; };
$hms   = function ( $s ) { $s = max( 0, intval( $s ) ); return sprintf( '%02d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ); };
$day   = DateTime::createFromFormat( '!Y-m-d', $date );
$cat_labels = [ 'feature' => 'Feature', 'live' => 'Live', 'promo' => 'Promo', 'commercial' => 'Ad', 'broll' => 'B-roll' ];
$status_labels = [ 'aired' => 'Aired', 'missed' => 'Missed', 'unscheduled' => 'Not scheduled' ];
$csv = function ( $from, $to = null ) use ( $key ) {
    return wp_nonce_url( add_query_arg( array_filter( [ 'action' => 'telemetry_asrun_csv', 'channel' => $key, 'date' => $from, 'to' => $to ] ), admin_url( 'admin-post.php' ) ), 'telemetry_asrun_csv' );
};
?>
<?php telemetry_app_open( 'asrun', [ 'title' => 'As-run' ] ); ?>
    <div class="tm-toolbar">
        <h1>As-run <span class="tm-muted" style="font-size:15px;font-weight:400"><?php echo esc_html( $day ? $day->format( 'l, F j, Y' ) : $date ); ?></span></h1>
        <?php if ( $channels ) : ?>
        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="tm-asrun-nav">
            <input type="hidden" name="page" value="xmltv-generator"><input type="hidden" name="view" value="asrun">
            <label class="screen-reader-text" for="tm-asrun-channel">Channel</label>
            <select id="tm-asrun-channel" name="channel" onchange="this.form.submit()">
                <?php foreach ( $channels as $k => $ch ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $k, $key ); ?>><?php echo esc_html( $ch['name'] ); ?></option><?php endforeach; ?>
            </select>
            <a class="tm-btn" href="<?php echo esc_url( Telemetry_AsRun::url( [ 'channel' => $key, 'date' => Telemetry_Scheduler::shift_date( $date, -1 ) ] ) ); ?>" aria-label="Previous day">&lsaquo;</a>
            <label class="screen-reader-text" for="tm-asrun-date">Date</label>
            <input type="date" id="tm-asrun-date" name="date" value="<?php echo esc_attr( $date ); ?>" max="<?php echo esc_attr( $today ); ?>" onchange="this.form.submit()">
            <?php if ( $date < $today ) : ?><a class="tm-btn" href="<?php echo esc_url( Telemetry_AsRun::url( [ 'channel' => $key, 'date' => Telemetry_Scheduler::shift_date( $date, 1 ) ] ) ); ?>" aria-label="Next day">&rsaquo;</a><?php endif; ?>
            <noscript><button type="submit" class="tm-btn">Go</button></noscript>
        </form>
        <?php endif; ?>
    </div>

    <?php if ( empty( $channels ) ) : ?>
        <div class="tm-panel"><div class="tm-empty">There are no channels yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator' ) ); ?>">Create one on the Schedule screen.</a></div></div>
    <?php else : ?>

    <div class="tm-stats">
        <div class="tm-stat"><strong><?php echo intval( $summary['items'] ); ?></strong><span>items</span></div>
        <div class="tm-stat is-ok"><strong><?php echo intval( $summary['aired'] ); ?></strong><span>aired</span></div>
        <div class="tm-stat <?php echo $summary['missed'] ? 'is-bad' : ''; ?>"><strong><?php echo intval( $summary['missed'] ); ?></strong><span>missed</span></div>
        <div class="tm-stat <?php echo $summary['unscheduled'] ? 'is-warn' : ''; ?>"><strong><?php echo intval( $summary['unscheduled'] ); ?></strong><span>not scheduled</span></div>
        <div class="tm-stat <?php echo $summary['off'] ? 'is-warn' : ''; ?>"><strong><?php echo intval( $summary['off'] ); ?></strong><span>off time or length</span></div>
        <div class="tm-stat"><strong><?php echo esc_html( $hms( $summary['aired_secs'] ) ); ?></strong><span>air time</span></div>
        <div class="tm-stat-note"><?php
            if ( ! $rows ) echo '';
            elseif ( $summary['reconciled'] ) echo 'Checked against a playout log or marked by hand.';
            else echo 'Recorded from the schedule. Nothing has confirmed it aired this way: import a playout log to check.';
        ?></div>
    </div>

    <div class="tm-health-lower">
        <section class="tm-panel">
            <?php if ( ! $rows ) : ?>
                <div class="tm-empty">
                    <?php if ( $date > $today ) : ?>That day hasn't happened yet.
                    <?php elseif ( $date === $today ) : ?>Today is recorded after it ends. To keep a record now, use <strong>Record this day from the schedule</strong>.
                    <?php else : ?>Nothing is recorded for this day. Days are recorded automatically once they end, going back <?php echo intval( Telemetry_AsRun::CATCHUP ); ?> days; for an older day, use <strong>Record this day from the schedule</strong>.
                    <?php endif; ?>
                </div>
            <?php else : ?>
            <form method="post" action="<?php echo esc_url( $here ); ?>" id="tm-asrun-form">
                <?php wp_nonce_field( Telemetry_AsRun::NONCE, 'telemetry_asrun_nonce' ); ?>
                <input type="hidden" name="channel" value="<?php echo esc_attr( $key ); ?>"><input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
                <div class="tm-asrun-bar">
                    <label class="tm-asrun-all"><input type="checkbox" id="tm-asrun-all"> Select all</label>
                    <button type="submit" name="telemetry_asrun_mark" value="missed" class="tm-btn is-small">Mark missed</button>
                    <button type="submit" name="telemetry_asrun_mark" value="aired" class="tm-btn is-small">Mark aired</button>
                    <label class="tm-asrun-filter"><input type="checkbox" id="tm-asrun-only"> Show only problems</label>
                </div>
                <table class="tm-table tm-asrun-table">
                    <thead><tr><th style="width:28px"><span class="screen-reader-text">Select</span></th><th style="width:124px">Scheduled</th><th style="width:124px">Actual</th><th>Title</th><th style="width:92px">Type</th><th class="tm-num" style="width:84px">Length</th><th style="width:118px">Status</th><th>Note</th></tr></thead>
                    <tbody>
                        <?php foreach ( $rows as $r ) :
                            $st   = $r['status'];
                            $cat  = strtolower( (string) $r['category'] );
                            $prob = $st !== 'aired' || $r['note'] !== '';
                            $act  = $st === 'missed' ? '' : ( intval( $r['actual_ts'] ) ? $clock( $r['actual_ts'] ) : '' );
                            $len  = $st === 'missed' ? intval( $r['duration'] ) : ( intval( $r['actual_duration'] ) ?: intval( $r['duration'] ) );
                            ?>
                            <tr class="tm-asrun-row is-<?php echo esc_attr( $st ); ?><?php echo $prob ? ' is-problem' : ''; ?>">
                                <td><?php if ( $st !== 'unscheduled' ) : ?><input type="checkbox" name="ids[]" value="<?php echo intval( $r['id'] ); ?>" aria-label="<?php echo esc_attr( 'Select ' . $r['title'] ); ?>"><?php endif; ?></td>
                                <td class="tm-tc"><?php echo esc_html( $st === 'unscheduled' ? '' : $clock( $r['start_ts'] ) ); ?></td>
                                <td class="tm-tc"><?php echo $act !== '' ? esc_html( $act ) : '<span class="tm-muted">' . ( $st === 'missed' ? '' : 'as scheduled' ) . '</span>'; ?></td>
                                <td><strong><?php echo esc_html( $r['title'] ); ?></strong><?php if ( $r['campaign'] !== '' ) : ?> <span class="tm-chip" title="Placed by a promo campaign"><?php echo esc_html( $campaign_names[ $r['campaign'] ] ?? 'Campaign' ); ?></span><?php endif; ?></td>
                                <td><?php if ( $cat !== '' ) : ?><span class="tm-cat-tag" data-cat="<?php echo esc_attr( $cat ); ?>"><?php echo esc_html( $cat_labels[ $cat ] ?? ucfirst( $cat ) ); ?></span><?php endif; ?></td>
                                <td class="tm-num tm-tc"><?php echo esc_html( $hms( $len ) ); ?></td>
                                <td><span class="tm-asrun-status is-<?php echo esc_attr( $st ); ?>"><?php echo esc_html( $status_labels[ $st ] ?? ucfirst( $st ) ); ?></span></td>
                                <td class="tm-muted"><?php echo esc_html( $r['note'] ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
            <?php endif; ?>
        </section>

        <aside class="tm-inspector" aria-label="As-run tools">
            <section class="tm-box">
                <div class="tm-box-head" style="cursor:default"><h3>Check against a playout log</h3></div>
                <div class="tm-box-body">
                    <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $here ); ?>">
                        <?php wp_nonce_field( Telemetry_AsRun::NONCE, 'telemetry_asrun_nonce' ); ?>
                        <input type="hidden" name="channel" value="<?php echo esc_attr( $key ); ?>"><input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
                        <div class="tm-field"><label for="tm-asrun-file">Log file (CSV)</label><input type="file" id="tm-asrun-file" name="telemetry_asrun_file" accept=".csv,text/csv" required></div>
                        <div class="tm-field"><label for="tm-asrun-tol">Match starts within</label>
                            <select id="tm-asrun-tol" name="tolerance"><?php foreach ( [ 60 => '1 minute', 300 => '5 minutes', 900 => '15 minutes', 1800 => '30 minutes' ] as $tv => $tl ) : ?><option value="<?php echo intval( $tv ); ?>" <?php selected( Telemetry_AsRun::default_tolerance(), $tv ); ?>><?php echo esc_html( $tl ); ?></option><?php endforeach; ?></select>
                        </div>
                        <p class="tm-hint">A CSV of what your playout system really played. It needs a <strong>Title</strong> column and a start: one <strong>Start</strong> column with date and time, or <strong>Date</strong> and <strong>Time</strong> columns. <strong>Duration</strong> or <strong>End</strong> is optional. Times are in this site's time zone (<?php echo esc_html( $tz->getName() ); ?>) unless the heading says UTC. The log may cover several days; only the hours it covers are judged.</p>
                        <button type="submit" name="telemetry_asrun_import" value="1" class="tm-btn is-primary">Import and reconcile</button>
                    </form>
                </div>
            </section>
            <section class="tm-box">
                <div class="tm-box-head" style="cursor:default"><h3>This day</h3></div>
                <div class="tm-box-body">
                    <?php if ( $rows ) : ?>
                    <p style="margin-top:0"><a class="tm-btn" href="<?php echo esc_url( $csv( $date ) ); ?>"><span class="dashicons dashicons-download"></span> Download as CSV</a></p>
                    <p><a href="<?php echo esc_url( $csv( Telemetry_Scheduler::shift_date( $date, -29 ), $date ) ); ?>">Download the 30 days ending this day</a></p>
                    <?php endif; ?>
                    <?php if ( $date <= $today ) : ?>
                    <form method="post" action="<?php echo esc_url( $here ); ?>">
                        <?php wp_nonce_field( Telemetry_AsRun::NONCE, 'telemetry_asrun_nonce' ); ?>
                        <input type="hidden" name="channel" value="<?php echo esc_attr( $key ); ?>"><input type="hidden" name="date" value="<?php echo esc_attr( $date ); ?>">
                        <button type="submit" name="telemetry_asrun_capture" value="1" class="tm-btn" <?php if ( $rows ) : ?>data-confirm="Record this day again from the schedule as it stands now? What is recorded for it, including anything matched to a playout log or marked by hand, is replaced." data-confirm-ok="Record again"<?php endif; ?>><?php echo $rows ? 'Record this day again' : 'Record this day from the schedule'; ?></button>
                    </form>
                    <?php endif; ?>
                    <p class="tm-hint" style="margin-bottom:0">Each day is recorded once it ends, as it was scheduled, and kept for <?php echo intval( Telemetry_AsRun::keep_days() ); ?> days. Changing the schedule afterwards doesn't change the record. Run limits in <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator&view=library' ) ); ?>">Library</a> rights and the play counts in <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator&view=campaigns' ) ); ?>">Promos</a> count from here; missed items don't count.</p>
                </div>
            </section>
            <?php if ( $dates ) : ?>
            <section class="tm-box">
                <div class="tm-box-head" style="cursor:default"><h3>Recorded days</h3></div>
                <div class="tm-box-body tm-asrun-days">
                    <?php foreach ( array_slice( $dates, 0, 21 ) as $d ) : $dd = DateTime::createFromFormat( '!Y-m-d', $d ); ?>
                        <a class="<?php echo $d === $date ? 'is-current' : ''; ?>" href="<?php echo esc_url( Telemetry_AsRun::url( [ 'channel' => $key, 'date' => $d ] ) ); ?>"><?php echo esc_html( $dd ? $dd->format( 'D M j' ) : $d ); ?></a>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endif; ?>
        </aside>
    </div>
    <script>
    (function () {
        var all = document.getElementById('tm-asrun-all'), only = document.getElementById('tm-asrun-only'), form = document.getElementById('tm-asrun-form');
        if (!form) return;
        if (all) all.addEventListener('change', function () { form.querySelectorAll('tr:not([hidden]) input[name="ids[]"]').forEach(function (b) { b.checked = all.checked; }); });
        if (only) only.addEventListener('change', function () { form.querySelectorAll('.tm-asrun-row').forEach(function (r) { r.hidden = only.checked && !r.classList.contains('is-problem'); }); });
    })();
    </script>
    <?php endif; ?>
<?php telemetry_app_close(); ?>
