<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'telemetry_app_open' ) ) {

    /**
     * Opens the Telemetry application frame: left rail (screens) and top bar.
     *
     * $args:
     *   title     Screen title, shown when there's no channel switcher.
     *   channels  [ key => [ 'name' => … ] ] to show the channel switcher.
     *   active    Active channel key.
     *   base_url  URL used to build channel links.
     *   onair     Now/Next readout from Telemetry_Scheduler::on_air().
     *   actions   HTML for the right side of the top bar (trusted, built by our views).
     *   switch_args  Query args the channel switcher's links keep (default: back to the Schedule screen).
     */
    function telemetry_app_open( $screen, array $args = [] ) {
        $GLOBALS['telemetry_frame'] = [ 'screen' => $screen, 'active' => (string) ( $args['active'] ?? ( isset( $_GET['channel'] ) ? sanitize_title( wp_unslash( $_GET['channel'] ) ) : '' ) ) ];
        $base  = admin_url( 'admin.php?page=xmltv-generator' );
        // Per-channel screens keep the channel that's open.
        $ch    = ! empty( $args['active'] ) ? [ 'channel' => $args['active'] ] : [];
        $views = [
            'home'      => [ 'Home', 'dashicons-admin-home', add_query_arg( 'view', 'home', $base ) ],
            'workspace' => [ 'Schedule', 'dashicons-playlist-video', add_query_arg( $ch, $base ) ],
            'day'       => [ 'Day editor', 'dashicons-calendar-alt', add_query_arg( array_merge( [ 'view' => 'day' ], $ch ), $base ) ],
            'grid'      => [ 'Guide grid', 'dashicons-grid-view', add_query_arg( 'view', 'grid', $base ) ],
            'library'   => [ 'Library', 'dashicons-portfolio', add_query_arg( 'view', 'library', $base ) ],
            'campaigns' => [ 'Promos', 'dashicons-megaphone', add_query_arg( 'view', 'campaigns', $base ) ],
            'asrun'     => [ 'As-run', 'dashicons-yes-alt', add_query_arg( 'view', 'asrun', $base ) ],
            'health'    => [ 'Health', 'dashicons-heart', add_query_arg( 'view', 'health', $base ) ],
            'settings'  => [ 'Settings', 'dashicons-admin-generic', add_query_arg( array_merge( [ 'view' => 'settings' ], $ch ), $base ) ],
            'manual'    => [ 'Help', 'dashicons-editor-help', add_query_arg( 'view', 'manual', $base ) ],
        ];
        ?>
<div class="tm tm-app" data-screen="<?php echo esc_attr( $screen ); ?>">
    <nav class="tm-rail" aria-label="Telemetry">
        <a class="tm-brand" href="<?php echo esc_url( add_query_arg( 'view', 'home', $base ) ); ?>" title="Telemetry home">
            <img class="tm-brand-icon" src="<?php echo esc_url( TELEMETRY_PLUGIN_URL . 'assets/img/telemetry-icon.svg' ); ?>" width="30" height="30" alt="">
            <span class="screen-reader-text">Telemetry</span>
        </a>
        <?php foreach ( $views as $key => $v ) : ?>
            <a class="tm-rail-link" href="<?php echo esc_url( $v[2] ); ?>" <?php echo $screen === $key ? 'aria-current="page"' : ''; ?>>
                <span class="dashicons <?php echo esc_attr( $v[1] ); ?>" aria-hidden="true"></span><span><?php echo esc_html( $v[0] ); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="tm-app-main">
        <header class="tm-topbar">
            <div class="tm-topbar-left">
                <span class="tm-wordmark">Telemetry</span>
                <?php if ( ! empty( $args['channels'] ) ) : ?>
                    <details class="tm-switch">
                        <summary aria-label="Switch channel">
                            <span class="tm-switch-label">Channel</span>
                            <strong><?php echo esc_html( $args['channels'][ $args['active'] ]['name'] ?? 'Choose a channel' ); ?></strong>
                            <span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
                        </summary>
                        <div class="tm-popover tm-switch-menu">
                            <?php foreach ( $args['channels'] as $k => $c ) : ?>
                                <a class="tm-menu-item" href="<?php echo esc_url( add_query_arg( array_merge( [ 'view' => false ], $args['switch_args'] ?? [], [ 'channel' => $k ] ), $args['base_url'] ) ); ?>" <?php echo $k === $args['active'] ? 'aria-current="true"' : ''; ?>><span class="dashicons <?php echo $k === $args['active'] ? 'dashicons-yes' : 'dashicons-video-alt3'; ?>"></span><span><strong><?php echo esc_html( $c['name'] ); ?></strong><span class="tm-muted"><?php echo esc_html( $c['id'] ?? '' ); ?></span></span></a>
                            <?php endforeach; ?>
                            <form method="POST" class="tm-switch-new" action="<?php echo esc_url( $base ); ?>">
                                <?php wp_nonce_field( 'xmltv_page_action', 'xmltv_nonce' ); ?>
                                <label for="tm-new-channel-name">New channel</label>
                                <div class="tm-inline">
                                    <input type="text" id="tm-new-channel-name" name="new_channel_name" placeholder="Channel name" required>
                                    <button type="submit" name="telemetry_new_channel" class="tm-btn is-primary">Create</button>
                                </div>
                            </form>
                        </div>
                    </details>
                <?php elseif ( ! empty( $args['title'] ) ) : ?>
                    <span class="tm-topbar-title"><?php echo esc_html( $args['title'] ); ?></span>
                <?php endif; ?>
                <?php if ( ! empty( $args['onair'] ) ) telemetry_render_onair( $args['onair'] ); ?>
            </div>
            <button type="button" class="tm-theme-toggle tm-search-open" id="tm-search-open" aria-label="Search Telemetry" title="Search (Ctrl+K)"><span class="dashicons dashicons-search" aria-hidden="true"></span></button>
            <details class="tm-menu tm-theme-menu">
                <summary class="tm-theme-toggle" aria-label="Color theme" title="Color theme"><span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span></summary>
                <div class="tm-popover tm-theme-pop"><?php telemetry_render_theme_switch(); telemetry_render_skin_list(); ?></div>
            </details>
            <?php if ( ! empty( $args['actions'] ) ) : ?>
                <div class="tm-topbar-actions"><?php echo $args['actions']; // built by our own views ?></div>
            <?php endif; ?>
        </header>
        <div class="tm-app-body">
        <?php
    }

    function telemetry_app_close() {
        // The "next step" popup: see Telemetry_Coach.
        $f = $GLOBALS['telemetry_frame'] ?? null;
        if ( $f && class_exists( 'Telemetry_Coach' ) ) echo Telemetry_Coach::render( $f['screen'], $f['active'] ); // escaped inside
        echo "</div></div></div>\n";
    }

    /**
     * The top-bar color theme switch: Light, Dark or Match system, as three radio
     * buttons. assets/js/telemetry-theme.js applies a choice at once and saves it
     * per user. "System" shows what the system is set to, using CSS only.
     */
    /**
     * The theme list in the top-bar menu: Standard, then the themes carried over from
     * StreamScope, each with a three-colour swatch. assets/js/telemetry-theme.js applies
     * a choice at once and saves it per user.
     */
    function telemetry_render_skin_list() {
        if ( ! class_exists( 'Telemetry_Admin' ) ) return;
        $skins   = Telemetry_Admin::skins();
        if ( ! $skins ) return;
        $current = Telemetry_Admin::skin_pref();
        // Streaming Idiot (the default) first, then Standard, then the rest.
        $rows    = array_slice( $skins, 0, 1, true ) + [ 'standard' => [ 'label' => 'Standard', 'scheme' => '', 'swatch' => [ '#eef0f8', '#ffffff', '#2f54eb' ] ] ] + array_slice( $skins, 1, null, true );
        ?>
        <fieldset class="tm-skins">
            <legend>Theme</legend>
            <div class="tm-skin-list">
                <?php foreach ( $rows as $key => $s ) : $on = ( $key === 'standard' && $current === '' ) || $key === $current; ?>
                    <label class="tm-skin-opt" title="<?php echo esc_attr( $s['label'] . ( $s['scheme'] !== '' ? ' (' . $s['scheme'] . ')' : '' ) ); ?>">
                        <input type="radio" name="tm-skin" value="<?php echo esc_attr( $key ); ?>" <?php checked( $on ); ?>>
                        <span class="tm-skin-swatch" aria-hidden="true"><?php foreach ( $s['swatch'] as $c ) : ?><i style="background:<?php echo esc_attr( $c ); ?>"></i><?php endforeach; ?></span>
                        <span class="tm-skin-name"><?php echo esc_html( $s['label'] ); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <p class="tm-skin-note">Streaming Idiot and Standard follow the Light, Dark or System switch above. The others set their own colors.</p>
        </fieldset>
        <?php
    }

    function telemetry_render_theme_switch() {
        $current = class_exists( 'Telemetry_Admin' ) ? Telemetry_Admin::theme_pref() : 'system';
        $svg     = function ( $inner ) { return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $inner . '</svg>'; };
        $options = [
            'light'  => [ 'Light', 'Light theme', $svg( '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M4.93 19.07l1.41-1.41M17.66 6.34l1.41-1.41"/>' ) ],
            'dark'   => [ 'Dark', 'Dark theme, easier on the eyes in dim light', $svg( '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/>' ) ],
            'system' => [ 'System', 'Match your device: light or dark, following its setting', $svg( '<rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8M12 17v4"/><circle class="tm-sys-l" cx="12" cy="10" r="2.5" fill="currentColor" stroke="none"/><path class="tm-sys-d" d="M13.6 11.6a3 3 0 1 1-3.2-4.2 2.3 2.3 0 0 0 3.2 4.2z" fill="currentColor" stroke="none"/>' ) ],
        ];
        ?>
        <fieldset class="tm-theme">
            <legend>Color theme</legend>
            <?php foreach ( $options as $value => $o ) : ?>
                <label title="<?php echo esc_attr( $o[1] ); ?>">
                    <input type="radio" name="tm-theme" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?>>
                    <?php echo $o[2]; // static markup above ?>
                    <span class="tm-theme-name"><?php echo esc_html( $o[0] ); ?></span>
                    <?php if ( $value === 'system' ) : ?><span class="screen-reader-text tm-sys-l">(currently light)</span><span class="screen-reader-text tm-sys-d">(currently dark)</span><?php endif; ?>
                </label>
            <?php endforeach; ?>
            <span class="screen-reader-text" id="tm-theme-status" aria-live="polite"></span>
        </fieldset>
        <?php
    }


    /**
     * The Preview player box, first in the right-hand column of the Schedule screen and
     * the Day editor. It starts collapsed, like every box in that column.
     * assets/js/telemetry-engine.js plays the M3U8 feed in $m3u8_url item by item.
     *
     * @param string $m3u8_url Feed link (contains the channel's token).
     * @param string $help     Shown in the box's header.
     * @param string $label    The play button's label.
     */
    function telemetry_render_player_box( $m3u8_url, $help = 'Plays the saved schedule', $label = 'Play saved schedule' ) {
        ?>
        <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-player">
            <div class="tm-box-head xmltv-panel-header"><h3>Preview player</h3><span class="tm-help"><?php echo esc_html( $help ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide" aria-expanded="false"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
            <div class="tm-box-body">
                <video id="telemetry-live-player" controls style="width:100%; aspect-ratio:16/9; background:#000; display:block"></video>
                <button type="button" id="test-playlist-btn" class="tm-btn" data-m3u8-file="<?php echo esc_url( $m3u8_url ); ?>" data-label="<?php echo esc_attr( $label ); ?>" style="width:100%; margin-top:10px; justify-content:center; display:flex; align-items:center; gap:4px">
                    <span class="dashicons dashicons-controls-play"></span> <?php echo esc_html( $label ); ?>
                </button>
                <div id="telemetry-live-meta" style="display:none; margin-top:10px;"></div>
            </div>
        </section>
        <?php
    }

    /**
     * The Day editor's preview player: first box in its right-hand column, collapsed at
     * first. assets/js/telemetry-day.js drives it. It plays what is on the page (unsaved
     * changes included), moves a playhead down the timeline, and can skip to the next or
     * previous item or to a time of day.
     */
    function telemetry_render_day_player_box() {
        ?>
        <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-player">
            <div class="tm-box-head xmltv-panel-header"><h3>Preview player</h3><span class="tm-help" id="tm-dplayer-head">Plays this page</span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide" aria-expanded="false"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
            <div class="tm-box-body">
                <video id="tm-day-video" controls playsinline style="width:100%; aspect-ratio:16/9; background:#000; display:block"></video>
                <div class="tm-dplayer-now" id="tm-dplayer-now" role="status" aria-live="polite">Nothing is playing.</div>
                <div class="tm-dplayer-ctl">
                    <button type="button" class="tm-btn" id="tm-dplayer-prev" title="Previous item (or back to the start of this one)"><span class="dashicons dashicons-controls-skipback"></span>Previous</button>
                    <button type="button" class="tm-btn is-primary" id="tm-dplayer-play"><span class="dashicons dashicons-controls-play"></span><span class="tm-dplayer-play-label">Play</span></button>
                    <button type="button" class="tm-btn" id="tm-dplayer-next" title="Next item">Next<span class="dashicons dashicons-controls-skipforward"></span></button>
                </div>
                <div class="tm-dplayer-goto">
                    <label for="tm-dplayer-time">Skip to</label>
                    <input type="text" id="tm-dplayer-time" class="tm-tc" inputmode="numeric" placeholder="HH:MM" aria-describedby="tm-dplayer-hint">
                    <button type="button" class="tm-btn" id="tm-dplayer-go">Go</button>
                </div>
                <p class="tm-hint" id="tm-dplayer-hint" style="margin:8px 0 0">Plays this page, unsaved changes included. <span class="tm-more" tabindex="0" title="It follows the schedule down the timeline. Play starts at the selected item; with nothing selected, at the current time today or at the day's first item. Items with no stream URL and off-air time are skipped.">How it works</span></p>
            </div>
        </section>
        <?php
    }

    function telemetry_render_onair( $o ) {
        $fmt   = function ( $ts ) { return wp_date( 'g:i A', $ts ); };
        $title = function ( $e ) { return $e['kind'] === 'gap' ? 'Off air' : ( $e['kind'] === 'broll' ? 'B-roll fill' : $e['title'] ); };
        ?>
        <div class="tm-onair" data-state="<?php echo esc_attr( $o['state'] ); ?>" aria-label="On-air status">
            <?php if ( $o['state'] === 'on' && $o['now'] ) : ?>
                <span class="tm-tally <?php echo $o['now']['kind'] === 'gap' ? 'is-off' : 'is-live'; ?>"><?php echo $o['now']['kind'] === 'gap' ? 'Off air' : 'On air'; ?></span>
                <span class="tm-onair-item"><strong><?php echo esc_html( $title( $o['now'] ) ); ?></strong><span>until <?php echo esc_html( $fmt( $o['now']['end_ts'] ) ); ?></span></span>
                <?php if ( $o['next'] ) : ?>
                    <span class="tm-onair-next">Next</span>
                    <span class="tm-onair-item"><strong><?php echo esc_html( $title( $o['next'] ) ); ?></strong><span><?php echo esc_html( $fmt( $o['next']['start_ts'] ) ); ?></span></span>
                <?php endif; ?>
            <?php elseif ( $o['state'] === 'before' ) : ?>
                <span class="tm-tally is-standby">Standby</span>
                <span class="tm-onair-item"><strong>Starts <?php echo esc_html( wp_date( 'M j', $o['starts'] ) . ' at ' . $fmt( $o['starts'] ) ); ?></strong><?php if ( $o['next'] ) : ?><span>with <?php echo esc_html( $title( $o['next'] ) ); ?></span><?php endif; ?></span>
            <?php else : ?>
                <span class="tm-tally is-off">Ended</span>
                <span class="tm-onair-item"><strong>Nothing is on air</strong><span>Add items to the sequence</span></span>
            <?php endif; ?>
        </div>
        <?php
    }
}
