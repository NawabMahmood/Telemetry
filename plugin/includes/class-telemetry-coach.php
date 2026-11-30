<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The "next step" popup shown on every Telemetry screen.
 *
 * It works out from the real data (channels, library, sequence, off-air time, link
 * checks) which setup step comes next, says so in one sentence, and offers a button
 * that goes there. Steps tick themselves off as the data changes; a person can also
 * skip one or turn the popup off. Per-user state is kept in user meta.
 */
class Telemetry_Coach {

    const META  = 'telemetry_coach';
    const NONCE = 'telemetry_coach';

    public static function state( $user_id = 0 ) {
        $s = get_user_meta( $user_id ?: get_current_user_id(), self::META, true );
        $s = is_array( $s ) ? $s : [];
        return [ 'off' => ! empty( $s['off'] ), 'skipped' => array_values( array_filter( (array) ( $s['skipped'] ?? [] ), 'is_string' ) ), 'seen' => array_values( array_filter( (array) ( $s['seen'] ?? [] ), 'is_string' ) ) ];
    }

    private static function save( array $s ) { update_user_meta( get_current_user_id(), self::META, $s ); }

    /** Records that the user has been to a screen or used a feature (ticks off the steps that are about looking). */
    public static function mark_seen( $what ) {
        $s = self::state();
        if ( in_array( $what, $s['seen'], true ) ) return;
        $s['seen'][] = $what;
        self::save( $s );
    }

    private static function span( $secs ) {
        $secs = max( 0, intval( $secs ) ); $h = intdiv( $secs, 3600 ); $m = intdiv( $secs % 3600, 60 );
        return $h ? $h . 'h ' . sprintf( '%02d', $m ) . 'm' : max( 1, $m ) . ' min';
    }

    /**
     * Every step, in order, for the channel that is open.
     * Each: {id, title, text, label, url, screen, target, done, optional}.
     */
    public static function steps( $active_key = '', $now = null ) {
        $now      = $now ?? time();
        $state    = self::state();
        $base     = admin_url( 'admin.php?page=xmltv-generator' );
        $channels = Telemetry_Scheduler::load_channels();
        $key      = isset( $channels[ $active_key ] ) ? $active_key : ( $channels ? array_key_first( $channels ) : '' );
        $channel  = $key !== '' ? $channels[ $key ] : null;
        $name     = $channel ? $channel['name'] : '';
        $ch       = $key !== '' ? [ 'channel' => $key ] : [];
        $library  = array_filter( (array) get_option( 'xmltv_program_library', [] ), 'is_array' );
        $programs = array_filter( $library, function ( $a ) { return ! in_array( strtolower( (string) ( $a['category'] ?? '' ) ), [ 'promo', 'commercial', 'broll' ], true ); } );
        $in_seq   = $channel ? count( $channel['programs'] ) : 0;
        $seen     = function ( $what ) use ( $state ) { return in_array( $what, $state['seen'], true ); };

        $offair = 0;
        if ( $channel && $in_seq ) {
            foreach ( Telemetry_Scheduler::build_window( $channel, $now, $now + 86400 )['events'] as $e ) {
                if ( ( $e['kind'] ?? '' ) === Telemetry_Scheduler::KIND_GAP ) $offair += min( $e['end_ts'], $now + 86400 ) - max( $e['start_ts'], $now );
            }
        }
        $check     = $key !== '' ? Telemetry_Ops::last_check( $key ) : null;
        $bad_links = $check ? intval( $check['errors'] ?? 0 ) : 0;
        $has_rights = (bool) array_filter( $library, [ 'Telemetry_Rights', 'has' ] );
        $today     = Telemetry_Scheduler::local_date( $now );
        $custom    = $key !== '' ? count( Telemetry_Scheduler::custom_day_dates( $key, $today, Telemetry_Scheduler::shift_date( $today, 60 ), true ) ) : 0;

        $steps = [
            [ 'id' => 'channel', 'screen' => 'workspace', 'done' => (bool) $channels, 'url' => $base, 'target' => '#tm-first-channel-name', 'label' => 'Name your channel',
                'title' => 'Create your first channel', 'text' => 'A channel is one TV schedule. Type a name for it and choose Create channel.' ],
            [ 'id' => 'library', 'screen' => 'library', 'done' => count( $programs ) > 0, 'url' => add_query_arg( 'view', 'library', $base ) . '#tm-lib-asset-form', 'target' => '#tm-lib-asset-form', 'label' => 'Add a video',
                'title' => 'Add your videos to the Library', 'text' => 'The Library is your catalog. Each video needs a title, a length and its stream link. You can add them one at a time or import a spreadsheet.' ],
            [ 'id' => 'sequence', 'screen' => 'workspace', 'done' => $in_seq > 0, 'url' => add_query_arg( $ch, $base ), 'target' => '#xmltv-panel-main .xmltv-workspace-toolbar, .xmltv-workspace-toolbar', 'label' => 'Build the sequence',
                'title' => 'Put programs in the sequence', 'text' => 'Search for a video under the list and choose Add to sequence. After the first one, the Suggestions block proposes what to add next. Then Save changes.' ],
            [ 'id' => 'gaps', 'screen' => 'workspace', 'done' => $in_seq > 0 && $offair <= 0, 'url' => add_query_arg( $ch, $base ) . '#xmltv-panel-breaks', 'target' => '#xmltv-panel-breaks', 'panel' => 'xmltv-panel-breaks', 'label' => 'Fill the gaps',
                'title' => 'Fill the empty time', 'text' => ( $offair > 0 ? 'About ' . self::span( $offair ) . ' of the next 24 hours on ' . $name . ' is off air. ' : '' ) . 'Add programs until the block is full, or open Gaps and breaks and turn on B-roll fill so a loop plays in the gaps.' ],
            [ 'id' => 'links', 'screen' => 'health', 'done' => $check && ! $bad_links, 'url' => add_query_arg( 'view', 'health', $base ), 'target' => '[name="telemetry_check_now"]', 'label' => $bad_links ? 'See the broken links' : 'Check the links',
                'title' => $bad_links ? ( $bad_links === 1 ? 'Fix 1 video link that failed' : 'Fix ' . $bad_links . ' video links that failed' ) : 'Check that every video plays',
                'text' => $bad_links ? 'The last check could not play ' . ( $bad_links === 1 ? 'one video' : 'some videos' ) . '. Health lists each one with the reason. Fix the link in the Schedule or Library, then check again.' : 'On the Health screen, Check links now tests every video airing in the next 48 hours, so a broken link shows up before it goes to air.' ],
            [ 'id' => 'grid', 'screen' => 'grid', 'done' => $seen( 'grid' ), 'url' => add_query_arg( 'view', 'grid', $base ), 'target' => '', 'label' => 'Open the guide',
                'title' => 'See your schedule as a guide', 'text' => 'The Guide grid shows what airs when, hour by hour, the way a viewer\'s program guide will.' ],
            [ 'id' => 'publish', 'screen' => 'workspace', 'done' => $seen( 'export' ), 'url' => add_query_arg( $ch, $base ), 'target' => '.tm-topbar details > summary.tm-btn', 'label' => 'Show me Export',
                'title' => 'Publish it', 'text' => 'Open Export at the top of the Schedule screen. Copy the XMLTV link into your guide app, or download the MediaTailor script to broadcast the channel. Help explains both.' ],
            // More to do once the channel is running.
            [ 'id' => 'day', 'optional' => true, 'screen' => 'day', 'done' => $custom > 0 || $seen( 'day' ), 'url' => add_query_arg( array_merge( [ 'view' => 'day' ], $ch ), $base ), 'target' => '', 'label' => 'Open the Day editor',
                'title' => 'Give one day its own lineup', 'text' => 'For a holiday or a special, the Day editor lets you lay out a single date by dragging programs onto a timeline. The regular schedule resumes afterwards.' ],
            [ 'id' => 'rights', 'optional' => true, 'screen' => 'library', 'done' => $has_rights, 'url' => add_query_arg( 'view', 'library', $base ), 'target' => '.tm-lib-edit', 'label' => 'Open the Library',
                'title' => 'Record the rights for licensed titles', 'text' => 'Edit an asset and fill in Rights: the dates it may air and how many runs you bought. Telemetry then warns you before you go outside them.' ],
            [ 'id' => 'campaign', 'optional' => true, 'screen' => 'campaigns', 'done' => class_exists( 'Telemetry_Campaigns' ) && (bool) Telemetry_Campaigns::all(), 'url' => add_query_arg( 'view', 'campaigns', $base ), 'target' => '#tm-camp-form', 'label' => 'Open Promos',
                'title' => 'Promote a show with a campaign', 'text' => 'On the Promos screen, pick promo clips and dates, and Telemetry runs them in the promo breaks, for example the week before a premiere.' ],
            [ 'id' => 'asrun', 'optional' => true, 'screen' => 'asrun', 'done' => $seen( 'asrun' ), 'url' => add_query_arg( array_merge( [ 'view' => 'asrun' ], $ch ), $base ), 'target' => '', 'label' => 'Open As-run',
                'title' => 'Keep a record of what aired', 'text' => 'The As-run screen records each day once it ends. Import your playout system\'s log there to see what was missed or ran late.' ],
        ];
        foreach ( $steps as &$st ) {
            $st['optional'] = ! empty( $st['optional'] );
            $st['skipped']  = ! $st['done'] && in_array( $st['id'], $state['skipped'], true );
        }
        unset( $st );
        return $steps;
    }

    /** The popup's HTML for a screen; empty when turned off or when nothing is left to suggest. */
    public static function render( $screen, $active_key = '' ) {
        if ( ! function_exists( 'get_current_user_id' ) || ! current_user_can( 'manage_options' ) ) return '';
        if ( in_array( $screen, [ 'grid', 'day', 'asrun' ], true ) ) self::mark_seen( $screen );
        $state = self::state();
        if ( $state['off'] ) return '';
        $steps = self::steps( $active_key );
        $open  = array_values( array_filter( $steps, function ( $s ) { return ! $s['done'] && ! $s['skipped']; } ) );
        if ( ! $open ) return '';
        $cur   = $open[0];
        $core  = array_values( array_filter( $steps, function ( $s ) { return ! $s['optional']; } ) );
        $n_done = count( array_filter( $core, function ( $s ) { return $s['done'] || $s['skipped']; } ) );
        $setup_done = $n_done === count( $core );
        $here  = $cur['screen'] === $screen && $cur['target'] !== '';
        $kicker = $cur['optional'] ? 'Something else to try' : 'Next step · ' . ( $n_done + 1 ) . ' of ' . count( $core );
        ob_start();
        ?>
<aside class="tm-coach<?php echo $cur['optional'] ? ' is-optional' : ''; ?>" id="tm-coach" aria-label="Suggested next step" data-step="<?php echo esc_attr( $cur['id'] ); ?>" data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>" data-screen="<?php echo esc_attr( $screen ); ?>">
    <button type="button" class="tm-coach-pill" id="tm-coach-pill" aria-expanded="false" aria-controls="tm-coach-card" hidden><span class="dashicons dashicons-flag" aria-hidden="true"></span><span><span class="tm-coach-pill-k"><?php echo $cur['optional'] ? 'Try:' : 'Next:'; ?></span> <span id="tm-coach-pill-t"><?php echo esc_html( $cur['title'] ); ?></span></span></button>
    <div class="tm-coach-card" id="tm-coach-card" role="status">
        <header class="tm-coach-head">
            <span class="tm-coach-kicker" id="tm-coach-kicker"><?php echo esc_html( $kicker ); ?></span>
            <button type="button" class="tm-coach-x" data-coach="min" aria-label="Minimize this tip" title="Minimize"><span aria-hidden="true">&ndash;</span></button>
        </header>
        <h2 class="tm-coach-title" id="tm-coach-title"><?php echo esc_html( $cur['title'] ); ?></h2>
        <p class="tm-coach-text" id="tm-coach-text"><?php echo esc_html( $cur['text'] ); ?></p>
        <div class="tm-coach-actions">
            <a class="tm-btn is-primary" id="tm-coach-go" href="<?php echo esc_url( $cur['url'] ); ?>" <?php if ( $here ) : ?>data-target="<?php echo esc_attr( $cur['target'] ); ?>" data-panel="<?php echo esc_attr( $cur['panel'] ?? '' ); ?>"<?php endif; ?>><?php echo esc_html( $here ? 'Show me where' : $cur['label'] ); ?></a>
            <button type="button" class="button-link" id="tm-coach-skip" data-coach="skip" data-id="<?php echo esc_attr( $cur['id'] ); ?>">Skip this step</button>
        </div>
        <?php if ( ! $cur['optional'] ) : ?><div class="tm-coach-bar" aria-hidden="true"><span style="width:<?php echo intval( round( 100 * $n_done / max( 1, count( $core ) ) ) ); ?>%"></span></div><?php endif; ?>
        <details class="tm-coach-all">
            <summary><?php echo esc_html( $setup_done ? 'More you can do' : 'All steps (' . $n_done . ' of ' . count( $core ) . ' done)' ); ?></summary>
            <ol>
                <?php foreach ( $steps as $s ) : if ( $s['optional'] && ! $setup_done ) continue; ?>
                    <li class="<?php echo $s['done'] ? 'is-done' : ( $s['skipped'] ? 'is-skipped' : ( $s['id'] === $cur['id'] ? 'is-current' : '' ) ); ?>">
                        <a href="<?php echo esc_url( $s['url'] ); ?>"><?php echo esc_html( $s['title'] ); ?></a><?php if ( $s['done'] ) : ?><span class="screen-reader-text"> (done)</span><?php elseif ( $s['skipped'] ) : ?> <span class="tm-muted">skipped</span><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
            <p class="tm-coach-foot"><button type="button" class="button-link" data-coach="off">Turn these tips off</button> <span class="tm-muted">You can turn them back on in Help.</span></p>
        </details>
    </div>
</aside>
        <?php
        return ob_get_clean();
    }

    /** Help screen: a button that turns the tips on or off, or starts them over. */
    public static function help_controls() {
        $s = self::state();
        $attrs = ' data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"';
        return '<p class="tm-coach-help"' . $attrs . '>'
            . ( $s['off'] ? '<button type="button" class="tm-btn" data-coach="on">Turn the next-step tips on</button>' : '<button type="button" class="tm-btn" data-coach="off">Turn the next-step tips off</button>' )
            . ' <button type="button" class="tm-btn" data-coach="reset">Start the tips over</button></p>';
    }

    public static function handle_ajax() {
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );
        $do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
        $id = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
        $s  = self::state();
        if ( $do === 'skip' && $id !== '' ) { if ( ! in_array( $id, $s['skipped'], true ) ) $s['skipped'][] = $id; }
        elseif ( $do === 'seen' && in_array( $id, [ 'export', 'grid', 'day', 'asrun' ], true ) ) { if ( ! in_array( $id, $s['seen'], true ) ) $s['seen'][] = $id; }
        elseif ( $do === 'off' ) $s['off'] = true;
        elseif ( $do === 'on' ) $s['off'] = false;
        elseif ( $do === 'reset' ) $s = [ 'off' => false, 'skipped' => [], 'seen' => [] ];
        else wp_send_json_error( 'Unknown action', 400 );
        self::save( $s );
        wp_send_json_success( [ 'state' => $s ] );
    }
}
