<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Ops::render_health_view(): $channels, $health (keyed by channel,
// from Telemetry_Ops::health_of()), $log (activity, newest first), $next_check, $now.
$ago = function ( $ts ) use ( $now ) {
    $d = max( 0, $now - intval( $ts ) );
    if ( $d < 90 ) return 'just now';
    if ( $d < 5400 ) return round( $d / 60 ) . ' minutes ago';
    if ( $d < 172800 ) return round( $d / 3600 ) . ' hours ago';
    return round( $d / 86400 ) . ' days ago';
};
$span = function ( $s ) {
    $s = max( 0, intval( $s ) ); $h = intdiv( $s, 3600 ); $m = intdiv( $s % 3600, 60 );
    return $h ? $h . 'h ' . sprintf( '%02d', $m ) . 'm' : $m . 'm';
};
$line = function ( $level, $label, $text ) {
    echo '<li class="is-' . esc_attr( $level ) . '"><span class="tm-dot is-' . esc_attr( $level === 'ok' ? 'ok' : ( $level === 'bad' ? 'bad' : 'warn' ) ) . '"></span><strong>' . esc_html( $label ) . '</strong><span>' . $text . '</span></li>';   // $text is escaped by the caller
};
$here = add_query_arg( [ 'page' => 'xmltv-generator', 'view' => 'health' ], admin_url( 'admin.php' ) );
?>
<?php telemetry_app_open( 'health', [ 'title' => 'Health' ] ); ?>
    <div class="tm-toolbar">
        <h1>Health</h1>
        <span class="tm-muted"><?php echo $next_check ? esc_html( 'Links are checked every night. Next check: ' . wp_date( 'M j, g:i A', $next_check ) . '.' ) : 'The nightly link check isn\'t scheduled yet; it is set up the next time an admin page loads.'; ?></span>
    </div>

    <?php if ( empty( $channels ) ) : ?>
        <div class="tm-panel"><div class="tm-empty">There are no channels yet. <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator' ) ); ?>">Create one on the Schedule screen.</a></div></div>
    <?php endif; ?>

    <div class="tm-health">
        <?php foreach ( $channels as $key => $ch ) :
            $h      = $health[ $key ];
            $o      = $h['onair'];
            $ws_url = add_query_arg( [ 'page' => 'xmltv-generator', 'channel' => $key ], admin_url( 'admin.php' ) );
            $c      = $h['check'];
            $f      = $h['mt_fetch'];
            $bad    = ( $c && $c['errors'] ) || $h['no_url'] || ( $o && $o['state'] === 'on' && $o['now'] && $o['now']['kind'] === 'gap' );
            $warn   = ! $bad && ( $h['offair'] > 0 || ( $c && $c['warnings'] ) || ! $c || ( $h['uses_mt'] && $f && $now - $f['time'] > 86400 ) );
            ?>
            <section class="tm-panel tm-health-card" aria-labelledby="tm-h-<?php echo esc_attr( $key ); ?>">
                <header class="tm-health-head">
                    <span class="tm-dot <?php echo $bad ? 'is-bad' : ( $warn ? 'is-warn' : 'is-ok' ); ?>"></span>
                    <h2 id="tm-h-<?php echo esc_attr( $key ); ?>"><a href="<?php echo esc_url( $ws_url ); ?>"><?php echo esc_html( $ch['name'] ); ?></a></h2>
                    <span class="tm-muted"><?php echo esc_html( $ch['id'] ); ?></span>
                </header>
                <ul class="tm-health-list">
                    <?php
                    // On air
                    if ( ! $o || $o['state'] === 'after' ) $line( 'bad', 'On air', 'Nothing is scheduled.' );
                    elseif ( $o['state'] === 'before' ) $line( 'warn', 'On air', esc_html( 'Starts ' . wp_date( 'M j \a\t g:i A', $o['starts'] ) . '.' ) );
                    elseif ( $o['now']['kind'] === 'gap' ) $line( 'bad', 'On air', esc_html( 'Off air until ' . wp_date( 'g:i A', $o['now']['end_ts'] ) . '.' ) );
                    else $line( 'ok', 'On air', esc_html( ( $o['now']['kind'] === 'broll' ? 'B-roll fill' : $o['now']['title'] ) . ', until ' . wp_date( 'g:i A', $o['now']['end_ts'] ) . ( $o['next'] ? '. Next: ' . ( $o['next']['kind'] === 'broll' ? 'B-roll fill' : $o['next']['title'] ) : '' ) ) );

                    // Off-air time in the next 48 hours
                    if ( $h['offair'] > 0 ) $line( 'warn', 'Next 48 hours', esc_html( $span( $h['offair'] ) . ' off air. The next gap starts ' . wp_date( 'D g:i A', $h['next_gap']['at'] ) . ' and lasts ' . $span( $h['next_gap']['secs'] ) . '.' ) );
                    elseif ( ! $h['videos'] && ! $h['no_url'] ) $line( 'warn', 'Next 48 hours', 'Nothing airs in this window.' );
                    else $line( 'ok', 'Next 48 hours', esc_html( 'Something is scheduled for every minute (' . $h['videos'] . ( $h['videos'] === 1 ? ' video' : ' videos' ) . ').' ) );

                    // Link check
                    if ( ! $c ) $line( 'warn', 'Links', 'Not checked yet.' );
                    else $line( $c['errors'] ? 'bad' : ( $c['warnings'] ? 'warn' : 'ok' ), 'Links', esc_html( sprintf( '%d of %d videos checked %s (%s): %d %s, %d %s.', $c['checked'], $c['total'], $ago( $c['time'] ), $c['by'], $c['errors'], $c['errors'] === 1 ? 'problem' : 'problems', $c['warnings'], $c['warnings'] === 1 ? 'warning' : 'warnings' ) ) );

                    // MediaTailor (left out for a channel marked as not using it)
                    if ( ! $h['uses_mt'] ) { /* nothing */ }
                    elseif ( $h['mt']['errors'] ) $line( 'warn', 'MediaTailor', esc_html( $h['mt']['errors'][0] ) );
                    else $line( 'ok', 'MediaTailor', esc_html( $h['mt']['programs'] . ' programs ready to send, through ' . ( $h['mt']['until'] ? wp_date( 'D g:i A', $h['mt']['until'] ) : 'now' ) . '.' ) );
                    if ( ! $h['uses_mt'] ) { /* nothing */ }
                    elseif ( ! $f ) $line( 'warn', 'Scheduled job', 'Its script has never been fetched. If you use the scheduled job, check that it is running.' );
                    else $line( $now - $f['time'] > 86400 ? 'warn' : 'ok', 'Scheduled job', esc_html( 'Last fetched its script ' . $ago( $f['time'] ) . ' (' . $f['programs'] . ' programs' . ( $f['errors'] ? ', but the export had an error' : '' ) . ').' ) );

                    // Rights
                    if ( ! empty( $h['rights'] ) ) {
                        $rerr = count( array_filter( $h['rights'], function ( $p ) { return $p['level'] === 'error'; } ) );
                        $line( $rerr ? 'bad' : 'warn', 'Rights', esc_html( $h['rights'][0]['message'] . ( count( $h['rights'] ) > 1 ? ' And ' . ( count( $h['rights'] ) - 1 ) . ' more.' : '' ) ) );
                    }

                    // Editing
                    $line( 'ok', 'Editing', esc_html( ( $h['last_save'] ? 'Last saved ' . $ago( $h['last_save']['t'] ) . ' by ' . $h['last_save']['user'] . '; ' . $h['versions'] . ( $h['versions'] === 1 ? ' earlier version kept' : ' earlier versions kept' ) : 'No saves recorded yet' ) . '. ' . $h['custom'] . ( $h['custom'] === 1 ? ' custom or weekly day' : ' custom or weekly days' ) . ' in the next two weeks.' ) );
                    ?>
                </ul>

                <?php if ( $c && $c['problems'] ) : ?>
                    <details class="tm-health-problems">
                        <summary><?php echo esc_html( count( $c['problems'] ) . ( count( $c['problems'] ) === 1 ? ' link to look at' : ' links to look at' ) ); ?></summary>
                        <ul>
                            <?php foreach ( $c['problems'] as $p ) : ?>
                                <li class="is-<?php echo $p['level'] === 'error' ? 'bad' : 'warn'; ?>"><strong><?php echo esc_html( $p['title'] ); ?></strong> <span class="tm-muted"><?php echo esc_html( 'airs ' . wp_date( 'D g:i A', $p['at'] ) ); ?></span><br><?php echo esc_html( $p['message'] ); ?><?php if ( $p['url'] !== '' ) : ?><br><span class="tm-lib-url"><?php echo esc_html( $p['url'] ); ?></span><?php endif; ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>

                <footer class="tm-health-foot">
                    <form method="post" action="<?php echo esc_url( $here ); ?>">
                        <?php wp_nonce_field( 'telemetry_health', 'telemetry_health_nonce' ); ?>
                        <button type="submit" name="telemetry_check_now" value="<?php echo esc_attr( $key ); ?>" class="tm-btn" title="Checks every video airing in the next 48 hours. This can take up to a minute."><span class="dashicons dashicons-yes-alt"></span>Check links now</button>
                    </form>
                    <a class="tm-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'action' => 'telemetry_backup', 'channel' => $key ], admin_url( 'admin-post.php' ) ), 'telemetry_backup' ) ); ?>" title="Settings, lists, custom days, weekly layouts and templates, as one file"><span class="dashicons dashicons-download"></span>Download backup</a>
                </footer>
            </section>
        <?php endforeach; ?>
    </div>

    <div class="tm-health-lower">
        <section class="tm-panel">
            <div class="tm-box-head" style="cursor:default"><h3>Activity</h3><span class="tm-help">The last <?php echo esc_html( count( $log ) ); ?> changes</span></div>
            <?php if ( ! $log ) : ?>
                <div class="tm-empty">Nothing has been recorded yet. Saves and other changes appear here.</div>
            <?php else : ?>
                <table class="tm-table">
                    <thead><tr><th style="width:150px">When</th><th style="width:130px">Who</th><th>What</th><th style="width:160px">Channel</th></tr></thead>
                    <tbody>
                        <?php foreach ( $log as $e ) : ?>
                            <tr>
                                <td class="tm-tc"><?php echo esc_html( wp_date( 'M j, g:i A', $e['t'] ) ); ?></td>
                                <td><?php echo esc_html( $e['user'] ); ?></td>
                                <td><?php echo esc_html( $e['action'] ); ?><?php if ( $e['detail'] !== '' ) : ?> <span class="tm-muted"><?php echo esc_html( $e['detail'] ); ?></span><?php endif; ?></td>
                                <td><?php echo esc_html( $e['channel'] !== '' ? ( $channels[ $e['channel'] ]['name'] ?? $e['channel'] ) : '' ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <aside class="tm-inspector" aria-label="Backup">
            <section class="tm-box">
                <div class="tm-box-head" style="cursor:default"><h3>Restore from a backup</h3></div>
                <div class="tm-box-body">
                    <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $here ); ?>">
                        <?php wp_nonce_field( 'telemetry_health', 'telemetry_health_nonce' ); ?>
                        <div class="tm-field"><label for="tm-backup-file">Backup file</label><input type="file" id="tm-backup-file" name="telemetry_backup_file" accept=".json,application/json" required><span class="tm-hint">A file from Download backup, from this site or another. It is added as a new channel; nothing existing is replaced. The library isn't part of a backup: use its CSV export.</span></div>
                        <button type="submit" name="telemetry_restore_backup" value="1" class="tm-btn">Restore as a new channel</button>
                    </form>
                </div>
            </section>
        </aside>
    </div>
<?php telemetry_app_close(); ?>
