<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Easy::render_home(): $channels, $cards (per channel: channel, onair, info),
// $library, $log, $steps, $now.
$base  = admin_url( 'admin.php?page=xmltv-generator' );
$open  = array_values( array_filter( $steps, function ( $s ) { return ! $s['done'] && ! $s['skipped'] && ! $s['optional']; } ) );
$core  = array_values( array_filter( $steps, function ( $s ) { return ! $s['optional']; } ) );
$done  = count( $core ) - count( $open );
$title = function ( $e ) { return $e['kind'] === 'gap' ? 'Off air' : ( $e['kind'] === 'broll' ? 'B-roll fill' : $e['title'] ); };
$hour  = intval( wp_date( 'G', $now ) );
telemetry_app_open( 'home', [ 'title' => 'Home' ] );
?>
    <div class="tm-toolbar">
        <h1><?php echo esc_html( $hour < 12 ? 'Good morning' : ( $hour < 18 ? 'Good afternoon' : 'Good evening' ) ); ?></h1>
        <span class="tm-muted"><?php echo esc_html( wp_date( 'l, F j · g:i A', $now ) ); ?></span>
    </div>

    <?php if ( ! $channels ) : ?>
        <div class="tm-panel tm-welcome">
            <h2 style="margin-top:0">Welcome to Telemetry</h2>
            <p>Telemetry turns a list of videos into a TV channel schedule: a program guide, feeds for guide apps, and a script that puts it on air with AWS MediaTailor.</p>
            <p style="margin-bottom:0"><a class="tm-btn is-primary" href="<?php echo esc_url( $base ); ?>">Set up your first channel</a></p>
        </div>
    <?php else : ?>

    <?php if ( $open ) : $s = $open[0]; ?>
    <section class="tm-home-next">
        <div>
            <span class="tm-coach-kicker">Next step · <?php echo intval( $done + 1 ); ?> of <?php echo count( $core ); ?></span>
            <h2><?php echo esc_html( $s['title'] ); ?></h2>
            <p><?php echo esc_html( $s['text'] ); ?></p>
        </div>
        <a class="tm-btn is-primary" href="<?php echo esc_url( $s['url'] ); ?>"><?php echo esc_html( $s['label'] ); ?></a>
    </section>
    <?php endif; ?>

    <div class="tm-home-grid">
        <?php foreach ( $cards as $key => $c ) : $o = $c['onair']; $i = $c['info']; $bad = $i ? $i['errors'] : 0; $warn = $i ? $i['warnings'] : 0; ?>
        <section class="tm-box tm-home-card">
            <div class="tm-box-head" style="cursor:default">
                <h3><span class="tm-dot is-<?php echo $bad ? 'bad' : ( $warn ? 'warn' : 'ok' ); ?>" aria-hidden="true"></span> <?php echo esc_html( $c['channel']['name'] ); ?></h3>
                <span class="tm-help"><?php echo esc_html( $bad ? $bad . ( $bad === 1 ? ' problem' : ' problems' ) : ( $warn ? $warn . ( $warn === 1 ? ' thing to look at' : ' things to look at' ) : 'All good' ) ); ?></span>
            </div>
            <div class="tm-box-body">
                <div class="tm-home-air">
                    <?php if ( $o && $o['state'] === 'on' && $o['now'] ) : ?>
                        <span class="tm-tally <?php echo $o['now']['kind'] === 'gap' ? 'is-off' : 'is-live'; ?>"><?php echo $o['now']['kind'] === 'gap' ? 'Off air' : 'On air'; ?></span>
                        <div><strong><?php echo esc_html( $title( $o['now'] ) ); ?></strong><span class="tm-muted">until <?php echo esc_html( wp_date( 'g:i A', $o['now']['end_ts'] ) ); ?></span></div>
                        <?php if ( $o['next'] ) : ?><div class="tm-home-nextup"><span class="tm-muted">Next</span><strong><?php echo esc_html( $title( $o['next'] ) ); ?></strong><span class="tm-muted"><?php echo esc_html( wp_date( 'g:i A', $o['next']['start_ts'] ) ); ?></span></div><?php endif; ?>
                    <?php elseif ( $o && $o['state'] === 'before' ) : ?>
                        <span class="tm-tally is-standby">Standby</span><div><strong>Starts <?php echo esc_html( wp_date( 'D M j, g:i A', $o['starts'] ) ); ?></strong><?php if ( $o['next'] ) : ?><span class="tm-muted">with <?php echo esc_html( $title( $o['next'] ) ); ?></span><?php endif; ?></div>
                    <?php else : ?>
                        <span class="tm-tally">Off air</span><div><strong>Nothing is scheduled</strong><span class="tm-muted">Add programs on the Schedule screen.</span></div>
                    <?php endif; ?>
                </div>
                <?php if ( $i ) : ?>
                <ul class="tm-home-checks">
                    <?php foreach ( $i['checks'] as $ck ) : ?>
                        <li><span class="tm-dot is-<?php echo $ck['level'] === 'error' ? 'bad' : ( $ck['level'] === 'warn' ? 'warn' : 'ok' ); ?>" aria-hidden="true"></span><span><?php echo esc_html( $ck['text'] ); ?><?php if ( $ck['fix'] && $ck['level'] !== 'ok' ) : ?> <a href="<?php echo esc_url( $ck['fix']['url'] ); ?>"><?php echo esc_html( $ck['fix']['label'] ); ?></a><?php endif; ?></span></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
            <footer class="tm-home-foot">
                <a class="tm-btn" href="<?php echo esc_url( add_query_arg( 'channel', $key, $base ) ); ?>"><span class="dashicons dashicons-playlist-video"></span>Schedule</a>
                <a class="tm-btn" href="<?php echo esc_url( add_query_arg( [ 'view' => 'day', 'channel' => $key ], $base ) ); ?>"><span class="dashicons dashicons-calendar-alt"></span>Today</a>
                <a class="tm-btn" href="<?php echo esc_url( add_query_arg( 'view', 'grid', $base ) ); ?>"><span class="dashicons dashicons-grid-view"></span>Guide</a>
                <a class="tm-btn is-accent" href="<?php echo esc_url( add_query_arg( 'channel', $key, $base ) . '#publish' ); ?>"><span class="dashicons dashicons-megaphone"></span>Publish</a>
            </footer>
        </section>
        <?php endforeach; ?>

        <section class="tm-box tm-home-side">
            <div class="tm-box-head" style="cursor:default"><h3>At a glance</h3></div>
            <div class="tm-box-body">
                <div class="tm-home-nums">
                    <a href="<?php echo esc_url( $base ); ?>"><strong><?php echo count( $channels ); ?></strong><span><?php echo count( $channels ) === 1 ? 'channel' : 'channels'; ?></span></a>
                    <a href="<?php echo esc_url( add_query_arg( 'view', 'library', $base ) ); ?>"><strong><?php echo count( $library ); ?></strong><span><?php echo count( $library ) === 1 ? 'video' : 'videos'; ?></span></a>
                    <a href="<?php echo esc_url( add_query_arg( 'view', 'campaigns', $base ) ); ?>"><strong><?php echo class_exists( 'Telemetry_Campaigns' ) ? count( Telemetry_Campaigns::all() ) : 0; ?></strong><span>campaigns</span></a>
                </div>
                <h4 class="tm-home-h">Recent activity</h4>
                <?php if ( ! $log ) : ?><p class="tm-hint">Nothing yet.</p><?php else : ?>
                <ul class="tm-home-log">
                    <?php foreach ( $log as $e ) : ?><li><span class="tm-muted tm-tc"><?php echo esc_html( wp_date( 'M j, g:i A', $e['t'] ) ); ?></span> <?php echo esc_html( $e['action'] ); ?><?php if ( $e['detail'] !== '' ) : ?> <span class="tm-muted"><?php echo esc_html( $e['detail'] ); ?></span><?php endif; ?></li><?php endforeach; ?>
                </ul>
                <p style="margin:8px 0 0"><a href="<?php echo esc_url( add_query_arg( 'view', 'health', $base ) ); ?>">All activity and health</a></p>
                <?php endif; ?>
            </div>
        </section>
    </div>
    <?php endif; ?>
<?php telemetry_app_close(); ?>
