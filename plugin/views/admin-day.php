<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Admin::render_day_view(): $channels, $active_ch_key, $channel, $base_url,
// $tz_obj, $date, $today, $day_start, $prev_day, $next_day, $has_custom, $custom_dates,
// $before_start, $ctx, $feeds, $day_feeds, $in_guide, $guide_from, $guide_until,
// $day_data (handed to assets/js/telemetry-day.js as JSON).
$day_url = function ( $d ) use ( $active_ch_key ) {
    return add_query_arg( [ 'page' => 'xmltv-generator', 'view' => 'day', 'channel' => $active_ch_key, 'date' => $d ], admin_url( 'admin.php' ) );
};
$form_url   = $day_url( $date );
$day_title  = wp_date( 'l, F j', $day_start->getTimestamp(), $tz_obj );
$year       = wp_date( 'Y', $day_start->getTimestamp(), $tz_obj );
$start_date = wp_date( 'Y-m-d', $ctx['start_ts'], $tz_obj );
$ws_url     = add_query_arg( [ 'page' => 'xmltv-generator', 'channel' => $active_ch_key ], admin_url( 'admin.php' ) );

ob_start(); ?>
    <span id="tm-day-state" class="tm-status" data-status="<?php echo $has_custom ? 'custom' : ( $has_weekly ? 'custom' : 'regular' ); ?>" role="status" aria-live="polite"><?php echo $has_custom ? 'Custom day' : ( $has_weekly ? esc_html( 'Weekly ' . $weekday_name . ' layout' ) : 'Regular schedule' ); ?></span>
    <?php if ( ! $before_start ) : ?>
        <button type="button" id="telemetry-preflight-btn" class="tm-btn" title="Check this day's timing and every video before it airs"><span class="dashicons dashicons-yes-alt"></span>Pre-flight</button>
    <?php endif; ?>
    <details class="tm-menu" id="tm-day-export">
        <summary class="tm-btn">Export <span class="dashicons dashicons-arrow-down-alt2"></span></summary>
        <div class="tm-popover tm-day-export">
            <div class="tm-menu-sep is-first"><?php echo esc_html( wp_date( 'l, F j', $day_start->getTimestamp(), $tz_obj ) ); ?> only</div>
            <a class="tm-menu-item" href="<?php echo esc_url( $day_feeds['csv'] ); ?>"><span class="dashicons dashicons-media-spreadsheet"></span><span><strong>Rundown for this day (CSV)</strong><span class="tm-muted">Every item with start times (site time and UTC), for spreadsheets</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $day_feeds['human'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-calendar-alt"></span><span><strong>Printable schedule for this day</strong><span class="tm-muted">A readable page you can print or share</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $day_feeds['xmltv'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-rss"></span><span><strong>XMLTV guide for this day</strong><span class="tm-muted">The program guide for just this date</span></span></a>
            <div class="tm-menu-sep">Channel feeds</div>
            <?php if ( ! $in_guide ) : ?>
                <p class="tm-menu-note"><?php echo esc_html( sprintf( 'These cover %s to %s, so they don\'t include this date. Use the exports above, or raise Days in guide on the Schedule screen.', wp_date( 'M j', $guide_from, $tz_obj ), wp_date( 'M j', $guide_until - 1, $tz_obj ) ) ); ?></p>
            <?php endif; ?>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['xmltv'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-rss"></span><span><strong>XMLTV guide</strong><span class="tm-muted">Program guide feed for EPG apps</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['csv'] ); ?>"><span class="dashicons dashicons-media-spreadsheet"></span><span><strong>CSV rundown</strong><span class="tm-muted">Every item with start times, for spreadsheets</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['m3u8'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-playlist-video"></span><span><strong>M3U8 playlist</strong><span class="tm-muted">A list of the scheduled videos, for simple IPTV apps</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['human'] ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-calendar-alt"></span><span><strong>Printable schedule</strong><span class="tm-muted">Readable page of the full schedule</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['ics'] ); ?>"><span class="dashicons dashicons-calendar"></span><span><strong>Calendar (ICS)</strong><span class="tm-muted">The programs as calendar entries</span></span></a>
            <div class="tm-menu-sep">AWS MediaTailor</div>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['mediatailor'] ); ?>"><span class="dashicons dashicons-cloud-upload"></span><span><strong>MediaTailor setup script</strong><span class="tm-muted">Creates or updates the channel with the AWS CLI</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $feeds['mediatailor-json'] ); ?>"><span class="dashicons dashicons-media-code"></span><span><strong>MediaTailor plan (JSON)</strong><span class="tm-muted">The same setup as data, for your own tooling</span></span></a>
            <div class="tm-menu-foot" id="tm-day-export-note">Exports use the saved layout. These links contain this channel's secret, so share them only with the apps that need them.</div>
        </div>
    </details>
    <?php if ( $has_custom ) : ?>
        <button type="submit" form="tm-day-form" name="telemetry_day_revert" value="1" class="tm-btn" id="tm-day-revert" formnovalidate>Use regular schedule</button>
    <?php endif; ?>
    <?php if ( ! $before_start ) : ?>
        <button type="submit" form="tm-day-form" name="telemetry_day_save" value="1" class="tm-btn is-primary" id="tm-day-save">Save day</button>
    <?php endif; ?>
<?php
$actions = ob_get_clean();

telemetry_app_open( 'day', [
    'channels'    => $channels,
    'active'      => $active_ch_key,
    'base_url'    => $base_url,
    'actions'     => $actions,
    'switch_args' => [ 'view' => 'day', 'date' => $date ],
] );
?>
    <div class="tm-toolbar tm-day-toolbar">
        <div class="tm-day-heading">
            <h1><?php echo esc_html( $day_title ); ?> <span class="tm-day-year"><?php echo esc_html( $year ); ?></span></h1>
            <p class="tm-muted">
                <?php if ( $before_start ) : ?>
                    <?php echo esc_html( $channel['name'] ); ?> hasn't started yet on this date.
                <?php elseif ( $has_custom ) : ?>
                    <?php echo esc_html( $channel['name'] ); ?>: this day has its own layout. Every feed and MediaTailor use it instead of the regular schedule<?php echo $has_weekly ? esc_html( ' and the weekly ' . $weekday_name . ' layout' ) : ''; ?>.
                <?php elseif ( $has_weekly ) : ?>
                    <?php echo esc_html( $channel['name'] ); ?>: this day follows the weekly <?php echo esc_html( $weekday_name ); ?> layout, shown here. Save day gives this date its own layout; the More menu changes or removes the weekly one.
                <?php else : ?>
                    <?php echo esc_html( $channel['name'] ); ?>: this day follows the <a href="<?php echo esc_url( $ws_url ); ?>">regular schedule</a>. Drag content onto it to give it its own layout.
                <?php endif; ?>
            </p>
        </div>
        <form method="get" class="tm-daynav">
            <input type="hidden" name="page" value="xmltv-generator">
            <input type="hidden" name="view" value="day">
            <input type="hidden" name="channel" value="<?php echo esc_attr( $active_ch_key ); ?>">
            <a class="tm-btn" href="<?php echo esc_url( $day_url( $prev_day ) ); ?>" title="Previous day"><span class="dashicons dashicons-arrow-left-alt2"></span><span class="screen-reader-text">Previous day</span></a>
            <label class="screen-reader-text" for="tm-day-date">Date</label>
            <input type="date" id="tm-day-date" name="date" value="<?php echo esc_attr( $date ); ?>" min="<?php echo esc_attr( $start_date ); ?>" onchange="this.form.submit()">
            <a class="tm-btn" href="<?php echo esc_url( $day_url( $next_day ) ); ?>" title="Next day"><span class="dashicons dashicons-arrow-right-alt2"></span><span class="screen-reader-text">Next day</span></a>
            <a class="tm-btn" href="<?php echo esc_url( $day_url( $today ) ); ?>">Today</a>
        </form>
    </div>

    <?php if ( $custom_dates ) : ?>
        <nav class="tm-day-chips" aria-label="Days with their own layout">
            <span class="tm-muted">Custom days:</span>
            <?php foreach ( array_slice( $custom_dates, 0, 14 ) as $cd ) :
                $cts = Telemetry_Scheduler::day_bounds( $cd, $tz_obj )[0]; ?>
                <a href="<?php echo esc_url( $day_url( $cd ) ); ?>" <?php echo $cd === $date ? 'aria-current="true"' : ''; ?>><?php echo esc_html( wp_date( 'D M j', $cts, $tz_obj ) ); ?></a>
            <?php endforeach; ?>
            <?php if ( count( $custom_dates ) > 14 ) : ?><span class="tm-muted">+<?php echo intval( count( $custom_dates ) - 14 ); ?> more</span><?php endif; ?>
        </nav>
    <?php endif; ?>

    <?php if ( $before_start ) : ?>
        <div class="tm-panel"><div class="tm-empty">
            This channel starts on <?php echo esc_html( wp_date( 'l, F j, Y', $ctx['start_ts'], $tz_obj ) ); ?>.
            <a href="<?php echo esc_url( $day_url( $start_date ) ); ?>">Open that day</a> or <a href="<?php echo esc_url( $ws_url ); ?>">change the start date</a>.
        </div></div>
    <?php else : ?>

    <form method="POST" action="<?php echo esc_url( $form_url ); ?>" id="tm-day-form">
        <?php wp_nonce_field( 'telemetry_day_save', 'telemetry_day_nonce' ); ?>
        <input type="hidden" name="telemetry_day_date" value="<?php echo esc_attr( $date ); ?>">
        <input type="hidden" name="telemetry_day_payload" id="tm-day-payload" value="">
        <input type="hidden" name="telemetry_day_template_name" id="tm-day-template-name" value="">
        <input type="hidden" name="telemetry_day_template_id" id="tm-day-template-id" value="">
    </form>

    <div id="tm-day-notes" class="tm-day-notes" hidden></div>

    <div class="tm-day">
        <section class="tm-panel tm-day-main" aria-labelledby="tm-day-main-title">
            <div class="tm-day-bar">
                <div class="tm-day-bar-text">
                    <h2 id="tm-day-main-title">Day</h2>
                    <span id="tm-day-summary" class="tm-day-summary"></span>
                </div>
                <div class="tm-day-tools">
                    <button type="button" class="tm-btn" id="tm-day-copy" title="Replace this day's layout with what the regular schedule airs on this date"><span class="dashicons dashicons-admin-page"></span>Start from regular schedule</button>
                    <button type="button" class="tm-btn is-accent" id="tm-day-autofill" title="Add breaks after programs and fill every empty stretch with B-roll, using this channel's settings"><span class="dashicons dashicons-editor-expand"></span>Autofill gaps</button>
                    <details class="tm-menu">
                        <summary class="tm-btn" aria-label="More actions"><span class="dashicons dashicons-ellipsis"></span></summary>
                        <div class="tm-popover tm-day-more">
                            <button type="button" class="tm-menu-item" id="tm-day-clear-fill"><span class="dashicons dashicons-dismiss"></span><span><strong>Remove autofill</strong><span class="tm-muted">Takes out the breaks and B-roll Autofill added</span></span></button>
                            <button type="button" class="tm-menu-item" id="tm-day-clear"><span class="dashicons dashicons-trash"></span><span><strong>Clear the day</strong><span class="tm-muted">Removes everything from this day's layout</span></span></button>
                            <button type="button" class="tm-menu-item" id="tm-day-import"><span class="dashicons dashicons-media-spreadsheet"></span><span><strong>Import from a spreadsheet…</strong><span class="tm-muted">Paste rows of start time, length and title</span></span></button>
                            <div class="tm-menu-sep">Repeat and reuse</div>
                            <button type="submit" form="tm-day-form" name="telemetry_day_save_weekly" value="1" class="tm-menu-item" id="tm-day-save-weekly"><span class="dashicons dashicons-update"></span><span><strong><?php echo esc_html( 'Save for every ' . $weekday_name ); ?></strong><span class="tm-muted">This layout airs each <?php echo esc_html( $weekday_name ); ?>, except on dates with their own</span></span></button>
                            <?php if ( $has_weekly ) : ?>
                                <button type="submit" form="tm-day-form" name="telemetry_day_clear_weekly" value="1" class="tm-menu-item" id="tm-day-clear-weekly" formnovalidate><span class="dashicons dashicons-no"></span><span><strong><?php echo esc_html( 'Remove the weekly ' . $weekday_name . ' layout' ); ?></strong><span class="tm-muted"><?php echo esc_html( $weekday_name ); ?>s go back to the regular schedule</span></span></button>
                            <?php endif; ?>
                            <button type="submit" form="tm-day-form" name="telemetry_day_save_template" value="1" class="tm-menu-item" id="tm-day-save-template"><span class="dashicons dashicons-category"></span><span><strong>Save as a template…</strong><span class="tm-muted">A named layout you can load on any date</span></span></button>
                            <?php foreach ( $templates as $tpl ) : ?>
                                <div class="tm-menu-tpl">
                                    <button type="button" class="tm-menu-item" data-load-template="<?php echo esc_attr( $tpl['id'] ); ?>"><span class="dashicons dashicons-download"></span><span><strong><?php echo esc_html( 'Load "' . $tpl['name'] . '"' ); ?></strong><span class="tm-muted"><?php echo esc_html( count( $tpl['items'] ) . ( count( $tpl['items'] ) === 1 ? ' item' : ' items' ) ); ?></span></span></button>
                                    <button type="submit" form="tm-day-form" name="telemetry_day_delete_template" value="1" class="tm-icon is-danger" data-delete-template="<?php echo esc_attr( $tpl['id'] ); ?>" formnovalidate title="<?php echo esc_attr( 'Delete the template "' . $tpl['name'] . '"' ); ?>"><span class="dashicons dashicons-trash"></span><span class="screen-reader-text">Delete template</span></button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </div>
            </div>
            <div class="tm-day-viewbar">
                <div class="tm-seg tm-day-zoom" role="group" aria-label="Zoom">
                    <button type="button" data-zoom="1.5">Compact</button><button type="button" data-zoom="3">Normal</button><button type="button" data-zoom="6">Detailed</button><button type="button" data-zoom="12">Close-up</button>
                </div>
                <label class="tm-day-opt">Snap to
                    <select id="tm-day-snap">
                        <option value="60">1 min</option>
                        <option value="300">5 min</option>
                        <option value="900">15 min</option>
                        <option value="1800">30 min</option>
                        <option value="1">Off</option>
                    </select>
                </label>
                <label class="tm-day-opt"><input type="checkbox" id="tm-day-ref-toggle" checked> Show regular schedule</label>
            </div>
            <div class="tm-day-head" id="tm-day-head" aria-hidden="true"><span>Time</span><span>Regular schedule</span><span>This day</span></div>
            <div class="tm-day-scroll" id="tm-day-scroll">
                <div class="tm-day-canvas" id="tm-day-canvas">
                    <div class="tm-day-gutter" id="tm-day-gutter" aria-hidden="true"></div>
                    <div class="tm-day-lane is-ref" id="tm-day-ref" aria-label="Regular schedule for this date, for reference"></div>
                    <div class="tm-day-lane is-day" id="tm-day-track" role="list" aria-label="<?php echo esc_attr( 'Layout for ' . $day_title ); ?>" aria-describedby="tm-day-help"></div>
                </div>
            </div>
            <p class="tm-day-help" id="tm-day-help">Drag items onto the day, or move them. Click empty time to choose where <strong>Add</strong> puts things. With an item selected: arrow keys move it, Delete removes it.</p>
        </section>

        <aside class="tm-day-side" aria-label="Item details and content">
            <?php // The preview player comes first; it and Add content start collapsed on each visit.
            telemetry_render_day_player_box(); ?>

            <section class="tm-box tm-day-inspector" id="tm-day-inspector" hidden>
                <div class="tm-box-head"><h3 id="tm-insp-title">Selected item</h3><button type="button" class="tm-icon" id="tm-insp-close" aria-label="Close"><span class="dashicons dashicons-no-alt"></span></button></div>
                <div class="tm-box-body">
                    <div class="tm-field"><label for="tm-insp-name">Title</label><input type="text" id="tm-insp-name"></div>
                    <div class="tm-pair">
                        <div class="tm-field"><label for="tm-insp-start">Starts</label><input type="text" id="tm-insp-start" class="tm-tc" inputmode="numeric" placeholder="HH:MM:SS" aria-describedby="tm-insp-start-hint"><span class="tm-hint" id="tm-insp-start-hint">24-hour clock</span></div>
                        <div class="tm-field"><label for="tm-insp-dur">Length</label><input type="text" id="tm-insp-dur" class="tm-tc" inputmode="numeric" placeholder="HH:MM:SS"></div>
                    </div>
                    <div class="tm-field"><label for="tm-insp-url">Stream URL</label><input type="url" id="tm-insp-url" placeholder="https://…/index.m3u8" spellcheck="false"><span class="tm-hint">HLS (.m3u8) for MediaTailor</span></div>
                    <div class="tm-field"><label for="tm-insp-cat">Category</label>
                        <select id="tm-insp-cat">
                            <option value="feature">Feature</option><option value="live">Live</option><option value="promo">Promo</option><option value="commercial">Ad</option><option value="broll">B-roll</option>
                        </select>
                    </div>
                    <p class="tm-day-insp-info" id="tm-insp-info"></p>
                    <div class="tm-day-insp-actions">
                        <button type="button" class="tm-btn is-small" id="tm-insp-snap">Start when the previous item ends</button>
                        <button type="button" class="button-link tm-danger-link" id="tm-insp-remove"><span class="dashicons dashicons-trash"></span>Remove</button>
                    </div>
                </div>
            </section>

            <section class="tm-box tm-finder xmltv-panel is-collapsed" id="tm-day-finder" aria-labelledby="tm-finder-title">
                <div class="tm-box-head xmltv-panel-header"><h3 id="tm-finder-title">Add content</h3><span class="tm-help">Library and this channel's lists</span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide" aria-expanded="false"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                <div class="tm-finder-at">
                    <label for="tm-day-insert">Add at</label>
                    <input type="text" id="tm-day-insert" class="tm-tc" inputmode="numeric" placeholder="HH:MM:SS">
                    <span class="tm-hint" id="tm-day-insert-hint"></span>
                </div>
                <div class="tm-finder-src" role="tablist" aria-label="Where to find content">
                    <button type="button" role="tab" data-src="library" aria-selected="true">Library</button>
                    <button type="button" role="tab" data-src="suggest" aria-selected="false" <?php echo Telemetry_Settings::get( 'suggestions' ) ? '' : 'hidden '; ?>title="Assets that fit the free time at the Add-at point and go with the item before it">Suggested</button>
                    <button type="button" role="tab" data-src="programs" aria-selected="false">Sequence</button>
                    <button type="button" role="tab" data-src="interstitials" aria-selected="false">Breaks</button>
                    <button type="button" role="tab" data-src="broll" aria-selected="false">B-roll</button>
                    <button type="button" role="tab" data-src="fixed" aria-selected="false">Fixed</button>
                </div>
                <div class="tm-finder-search">
                    <label class="screen-reader-text" for="tm-finder-q">Search</label>
                    <input type="search" id="tm-finder-q" placeholder="Search by title" autocomplete="off">
                </div>
                <ul class="tm-finder-list" id="tm-finder-list" aria-live="polite" aria-busy="false"></ul>
                <div class="tm-finder-foot">
                    <button type="button" class="tm-btn is-small" id="tm-finder-more" hidden>Load more</button>
                    <span class="tm-muted" id="tm-finder-status"></span>
                </div>
            </section>
        </aside>
    </div>

    <div id="telemetry-preflight-modal" class="xmltv-modal-overlay">
        <div class="xmltv-modal-content tm-pf-dialog"><div id="telemetry-preflight-content"></div></div>
    </div>
    <div id="tm-day-live" class="screen-reader-text" aria-live="polite"></div>
    <script type="application/json" id="tm-day-data"><?php echo wp_json_encode( $day_data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>
    <?php endif; ?>
<?php telemetry_app_close(); ?>
