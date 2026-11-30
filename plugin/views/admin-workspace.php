<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';
require_once TELEMETRY_PLUGIN_DIR . 'views/partials/row.php';

$start_label = '';
try {
    $start_label = ( new DateTime( $start_date . ' ' . $selected_start_time, wp_timezone() ) )->format( 'M j, Y \a\t g:i A' );
} catch ( Exception $e ) {}
$start_short = '';   // for the Schedule box's header, where room is tight
try {
    $start_short = ( new DateTime( $start_date . ' ' . $selected_start_time, wp_timezone() ) )->format( 'M j, g:i A' );
} catch ( Exception $e ) {}
$block_label = rtrim( rtrim( number_format( (float) $block_duration_hours, 1 ), '0' ), '.' );

$lists = [
    'main' => [
        'items' => $programs, 'panel_id' => 'xmltv-panel-main', 'container' => 'xmltv-programs-container', 'tab' => 'Sequence',
        'help' => 'Plays top to bottom in every block. Lock an item to pin its start time; gaps and overruns appear in the list.',
        'empty' => 'The sequence is empty. Find an item in the library below and add it.',
        'select_id' => 'xmltv-history-select', 'add_id' => 'add-history-btn', 'add_label' => 'Add to sequence',
        'extra' => '<span class="tm-spacer"></span><button type="button" class="tm-btn" id="auto-pad-btn" title="Adds B-roll so each program starts at the top of the hour instead of running across it, then fills the rest of the block"><span class="dashicons dashicons-editor-expand"></span>Fill to the hour</button><button type="button" class="button-link tm-danger-link" id="clear-program-btn">Clear sequence</button>',
    ],
    'interstitial' => [
        'items' => $interstitial_programs, 'panel_id' => 'xmltv-panel-interstitial', 'container' => 'xmltv-interstitial-container', 'tab' => 'Breaks',
        'help' => 'Promos and ads. When breaks are on, a due ad and promo play straight after each program, before any B-roll (Gaps and breaks settings).',
        'empty' => 'No promos or ads yet.',
        'select_id' => 'xmltv-interstitial-history-select', 'add_id' => 'add-interstitial-history-btn', 'add_label' => 'Add break',
    ],
    'broll' => [
        'items' => $broll_programs, 'panel_id' => 'xmltv-panel-broll', 'container' => 'xmltv-broll-container', 'tab' => 'B-roll',
        'help' => 'Fills gaps and the end of each block when gap filling is on. The first HLS item is also the MediaTailor filler slate unless you choose another.',
        'empty' => 'No B-roll yet. Without it, gaps go off air.',
        'select_id' => 'xmltv-broll-history-select', 'add_id' => 'add-broll-history-btn', 'add_label' => 'Add B-roll',
    ],
    'fixed' => [
        'items' => $fixed_programs, 'panel_id' => 'xmltv-panel-fixed', 'container' => 'xmltv-fixed-container', 'tab' => 'Fixed events',
        'help' => 'Templates for items that air at a set time. They don\'t air on their own: add one to the sequence to lock it in place.',
        'empty' => 'No fixed events.',
        'select_id' => 'xmltv-fixed-history-select', 'add_id' => 'add-fixed-history-btn', 'add_label' => 'Add template',
        'extra' => '<button type="button" class="tm-btn" id="add-fixed-to-playout-btn">Add straight to sequence</button>',
    ],
];

ob_start(); ?>
    <span id="block-status" class="tm-status is-updating" role="status" aria-live="polite"><span class="dashicons dashicons-clock"></span> Calculating…</span>
    <button type="button" id="telemetry-preflight-btn" class="tm-btn"><span class="dashicons dashicons-yes-alt"></span>Pre-flight</button>
    <details class="tm-menu">
        <summary class="tm-btn">Export <span class="dashicons dashicons-arrow-down-alt2"></span></summary>
        <div class="tm-popover">
            <a class="tm-menu-item" href="<?php echo esc_url( $xmltv_url ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-rss"></span><span><strong>XMLTV guide</strong><span class="tm-muted">Program guide feed for EPG apps</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $csv_url ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-media-spreadsheet"></span><span><strong>CSV rundown</strong><span class="tm-muted">Every item with start times, for spreadsheets</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $m3u8_url ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-playlist-video"></span><span><strong>M3U8 playlist</strong><span class="tm-muted">A list of the scheduled videos, for the preview player and simple IPTV apps</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $human_url ); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-calendar-alt"></span><span><strong>Printable schedule</strong><span class="tm-muted">Readable page of the full schedule</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $ics_url ); ?>"><span class="dashicons dashicons-calendar"></span><span><strong>Calendar (ICS)</strong><span class="tm-muted">The programs as calendar entries, for Google, Apple or Outlook calendars</span></span></a>
            <div class="tm-menu-sep">AWS MediaTailor</div>
            <a class="tm-menu-item" href="<?php echo esc_url( $mt_url ); ?>"><span class="dashicons dashicons-cloud-upload"></span><span><strong>MediaTailor setup script</strong><span class="tm-muted">Creates or updates the channel with the AWS CLI</span></span></a>
            <a class="tm-menu-item" href="<?php echo esc_url( $mt_json_url ); ?>"><span class="dashicons dashicons-media-code"></span><span><strong>MediaTailor plan (JSON)</strong><span class="tm-muted">The same setup as data, for your own tooling</span></span></a>
            <div class="tm-menu-foot">These links contain this channel's secret, so EPG apps and scheduled jobs can read them without logging in. Share them only with the apps that need them.</div>
        </div>
    </details>
    <button type="button" class="tm-btn" id="tm-publish-btn" title="Saves, checks the schedule and shows the links to share"><span class="dashicons dashicons-megaphone"></span>Publish</button>
    <span class="tm-undo" role="group" aria-label="Undo and redo"><button type="button" class="tm-btn tm-undo-btn" id="tm-undo" aria-label="Undo" title="Undo (Ctrl+Z)" disabled><span class="dashicons dashicons-undo"></span></button><button type="button" class="tm-btn tm-undo-btn" id="tm-redo" aria-label="Redo" title="Redo (Ctrl+Y)" disabled><span class="dashicons dashicons-redo"></span></button></span>
    <details class="tm-menu" id="tm-changes">
        <summary class="tm-btn" id="tm-changes-btn" title="What Save changes will write, compared with the saved schedule">No changes</summary>
        <div class="tm-popover tm-changes-pop" id="tm-changes-list"><p class="tm-menu-note">Nothing has changed since this page loaded.</p></div>
    </details>
    <button type="submit" form="xmltv-settings-form" name="xmltv_save_settings" value="1" class="tm-btn is-primary">Save changes</button>
<?php
$actions = ob_get_clean();

telemetry_app_open( 'workspace', [
    'channels' => $channels,
    'active'   => $active_ch_key,
    'base_url' => $base_url,
    'onair'    => $onair,
    'actions'  => $actions,
] );
?>
    <div class="tm-sched-head">
        <div>
            <h1><?php echo esc_html( $channel_name ); ?></h1>
            <p><?php echo esc_html( sprintf( 'Starts %s. Repeats in %s-hour blocks. The guide feeds cover %d %s from today (%s to %s).', $start_label, $block_label, $days, $days == 1 ? 'day' : 'days', wp_date( 'M j, Y', $guide_from ), wp_date( 'M j, Y', $guide_until - 1 ) ) ); ?></p>
        </div>
        <a class="tm-btn" href="<?php echo esc_url( add_query_arg( [ 'page' => 'xmltv-generator', 'view' => 'day', 'channel' => $active_ch_key ], admin_url( 'admin.php' ) ) ); ?>" title="Lay out one date by hand: drag content onto a whole day, then autofill the gaps"><span class="dashicons dashicons-calendar-alt"></span>Customize a day</a>
    </div>
    <div id="schedule-warnings" style="display:none;"></div>

    <form method="POST" action="<?php echo esc_url( add_query_arg( 'channel', $active_ch_key, $base_url ) ); ?>" id="xmltv-settings-form">
        <?php wp_nonce_field( 'xmltv_page_action', 'xmltv_nonce' ); ?>
        <div class="tm-sched">
            <div class="tm-panel">
                <div class="tm-tabs" role="tablist" aria-label="Lists">
                    <?php foreach ( $lists as $type => $l ) : ?>
                        <button type="button" class="tm-tab" role="tab" id="tm-tab-<?php echo esc_attr( $type ); ?>" aria-controls="<?php echo esc_attr( $l['panel_id'] ); ?>" aria-selected="<?php echo $type === 'main' ? 'true' : 'false'; ?>" data-panel="<?php echo esc_attr( $l['panel_id'] ); ?>"><?php echo esc_html( $l['tab'] ); ?> <span class="tm-count" data-count-for="<?php echo esc_attr( $l['container'] ); ?>"><?php echo count( $l['items'] ); ?></span></button>
                    <?php endforeach; ?>
                </div>
                <?php foreach ( $lists as $type => $l ) :
                    $mod = in_array( $type, [ 'broll', 'interstitial' ], true ) ? ' is-pool' : ( $type === 'fixed' ? ' is-fixed' : '' ); ?>
                    <section class="tm-tabpanel xmltv-panel" id="<?php echo esc_attr( $l['panel_id'] ); ?>" role="tabpanel" aria-labelledby="tm-tab-<?php echo esc_attr( $type ); ?>" <?php echo $type === 'main' ? '' : 'hidden'; ?>>
                        <p class="tm-tabpanel-help"><?php echo esc_html( $l['help'] ); ?></p>
                        <?php if ( $type === 'main' ) : // List or Timeline: the same sequence, as rows or drawn to scale ?>
                            <div class="tm-day-viewbar tm-seq-viewbar">
                                <div class="tm-seg tm-day-zoom" role="group" aria-label="View">
                                    <button type="button" data-seq-view="list" aria-pressed="true">List</button><button type="button" data-seq-view="timeline" aria-pressed="false">Timeline</button>
                                </div>
                                <div class="tm-seg tm-day-zoom" id="tm-seq-zoom" role="group" aria-label="Zoom" hidden>
                                    <button type="button" data-seq-zoom="1.5">Compact</button><button type="button" data-seq-zoom="3">Normal</button><button type="button" data-seq-zoom="6">Detailed</button><button type="button" data-seq-zoom="12">Close-up</button>
                                </div>
                                <span id="tm-seq-note" class="tm-seq-note" hidden title="One block, to scale, including breaks and fill. Click an item to edit it in the list.">
                                    <span class="tm-legend" aria-hidden="true"><?php foreach ( [ 'feature' => 'Feature', 'live' => 'Live', 'promo' => 'Promo', 'commercial' => 'Ad', 'broll' => 'B-roll', 'gap' => 'Off air' ] as $lk => $ll ) : ?><span><i class="<?php echo $lk === 'gap' ? 'is-gap' : ''; ?>" style="--c: var(--tm-cat-<?php echo esc_attr( $lk ); ?>); --t: var(--tm-cat-<?php echo esc_attr( $lk ); ?>-tint);"></i><?php echo esc_html( $ll ); ?></span><?php endforeach; ?></span>
                                </span>
                            </div>
                            <div class="tm-seq-timeline" id="tm-seq-timeline" hidden>
                                <div class="tm-day-scroll tm-seq-scroll" id="tm-seq-scroll">
                                    <div class="tm-day-canvas no-ref" id="tm-seq-canvas">
                                        <div class="tm-day-gutter" id="tm-seq-gutter" aria-hidden="true"></div>
                                        <div class="tm-day-lane is-day" id="tm-seq-track" role="list" aria-label="The sequence on a timeline"></div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                        <div class="tm-list-head<?php echo esc_attr( $mod ); ?>" aria-hidden="true">
                            <?php if ( $type !== 'fixed' ) : ?><span></span><?php endif; ?>
                            <?php if ( $type === 'main' ) : ?><span>Starts</span><?php elseif ( $type === 'fixed' ) : ?><span>Airs at</span><?php endif; ?>
                            <span>Title</span><span style="text-align:right">Duration</span><span>Category</span><span></span><span></span>
                        </div>
                        <div class="tm-list<?php echo esc_attr( $mod ); ?>" id="<?php echo esc_attr( $l['container'] ); ?>"><?php foreach ( $l['items'] as $i => $prog ) telemetry_render_row( $prog, $i, $type ); ?></div>
                        <div class="tm-empty"><?php echo esc_html( $l['empty'] ); ?></div>
                        <div class="tm-foot xmltv-workspace-toolbar">
                            <select id="<?php echo esc_attr( $l['select_id'] ); ?>" class="xmltv-searchable-select" aria-label="Find an asset in the library"></select>
                            <button type="button" class="tm-btn" id="<?php echo esc_attr( $l['add_id'] ); ?>"><span class="dashicons dashicons-plus-alt2"></span><?php echo esc_html( $l['add_label'] ); ?></button>
                            <?php if ( ! empty( $l['extra'] ) ) echo $l['extra']; // static markup defined above ?>
                        </div>
                        <?php if ( $type === 'main' ) : ?>
                        <section class="tm-suggest" id="tm-suggest" aria-label="Suggestions" hidden>
                            <header class="tm-suggest-head">
                                <button type="button" class="tm-suggest-toggle" id="tm-suggest-toggle" aria-expanded="true" aria-controls="tm-suggest-list"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span> <strong>Suggestions</strong></button>
                                <span class="tm-muted" id="tm-suggest-why"></span>
                                <button type="button" class="tm-btn is-small" id="tm-fill-btn" hidden title="Adds programs from the Library until the block is full: series in order, nothing repeated until it has to be"><span class="dashicons dashicons-admin-customizer"></span>Fill it for me</button>
                            </header>
                            <ul class="tm-suggest-list" id="tm-suggest-list" aria-live="polite"></ul>
                        </section>
                        <?php endif; ?>
                        <template id="tm-row-template-<?php echo esc_attr( $type ); ?>"><?php telemetry_render_row( [], '__i__', $type ); ?></template>
                    </section>
                <?php endforeach; ?>
            </div>

            <aside class="tm-inspector" aria-label="Channel settings">
                <?php // Every box in this column starts collapsed on each visit; the preview player comes first.
                telemetry_render_player_box( $m3u8_url ); ?>

                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-settings">
                    <div class="tm-box-head xmltv-panel-header"><h3>Schedule</h3><span class="tm-help"><?php echo esc_html( ( $start_short !== '' ? $start_short . ' · ' : '' ) . $block_label . 'h blocks' ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-start-date">Start date</label><input type="date" id="tm-start-date" name="xmltv_start_date" value="<?php echo esc_attr( $start_date ); ?>"></div>
                            <div class="tm-field"><label for="xmltv-anchor-time">Start time</label>
                                <select name="xmltv_start_time" id="xmltv-anchor-time">
                                    <?php
                                    // A start time that isn't on a half hour (older data, an import) has no
                                    // option below. Without its own option the browser showed 12:00 AM, and
                                    // the next save moved the channel's anchor to midnight.
                                    $st = strlen( $selected_start_time ) === 5 ? $selected_start_time . ':00' : $selected_start_time;
                                    if ( preg_match( '/^(\d{2}):(\d{2}):(\d{2})$/', $st, $tm ) && ! ( in_array( $tm[2], [ '00', '30' ], true ) && $tm[3] === '00' ) ) {
                                        $sh = intval( $tm[1] );
                                        echo '<option value="' . esc_attr( $st ) . '" selected>' . esc_html( ( $sh % 12 == 0 ? 12 : $sh % 12 ) . ':' . $tm[2] . ( $tm[3] !== '00' ? ':' . $tm[3] : '' ) . ' ' . ( $sh < 12 ? 'AM' : 'PM' ) ) . '</option>';
                                    }
                                    for ( $h = 0; $h < 24; $h++ ) { foreach ( [ '00', '30' ] as $m ) { $val = str_pad( $h, 2, '0', STR_PAD_LEFT ) . ':' . $m . ':00'; echo '<option value="' . esc_attr( $val ) . '" ' . ( $selected_start_time === $val || $selected_start_time === substr( $val, 0, 5 ) ? 'selected' : '' ) . '>' . ( $h % 12 == 0 ? 12 : $h % 12 ) . ':' . $m . ' ' . ( $h < 12 ? 'AM' : 'PM' ) . '</option>'; } } ?>
                                </select>
                            </div>
                        </div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="xmltv-block-duration">Block length</label><input type="number" name="xmltv_block_duration_hours" id="xmltv-block-duration" value="<?php echo esc_attr( $block_duration_hours ); ?>" min="0.5" max="168" step="any"><span class="tm-hint">Hours</span></div>
                            <div class="tm-field"><label for="tm-days">Days in guide</label><input type="number" id="tm-days" name="xmltv_days" value="<?php echo esc_attr( $days ); ?>" min="1" max="366"><span class="tm-hint">From today, rolling forward</span></div>
                        </div>
                    </div>
                </section>

                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-breaks">
                    <div class="tm-box-head xmltv-panel-header"><h3>Gaps and breaks</h3><span class="tm-help"><?php echo esc_html( ( $broll_enable === 'yes' ? 'B-roll fill' : 'Off air' ) . ' · ' . ( $interstitials_enable === 'yes' ? 'promo ' . $promo_interval . 'm, ad ' . $commercial_interval . 'm' : 'no breaks' ) ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <div class="tm-field"><label for="tm-broll-enable">When there's a gap</label>
                            <select id="tm-broll-enable" name="xmltv_broll_enable">
                                <option value="yes" <?php selected( $broll_enable, 'yes' ); ?>>Fill with B-roll</option>
                                <option value="no" <?php selected( $broll_enable, 'no' ); ?>>Leave off air</option>
                            </select>
                        </div>
                        <div class="tm-field"><label for="tm-inter-enable">Breaks</label>
                            <select id="tm-inter-enable" name="xmltv_interstitials_enable">
                                <option value="yes" <?php selected( $interstitials_enable, 'yes' ); ?>>Insert promos and ads</option>
                                <option value="no" <?php selected( $interstitials_enable, 'no' ); ?>>No breaks</option>
                            </select>
                        </div>
                        <div class="tm-field"><label for="tm-repeat-hours">Warn when a program repeats within</label><input type="number" id="tm-repeat-hours" name="rules[repeat_hours]" value="<?php echo esc_attr( $rules['repeat_hours'] ); ?>" min="0" max="168"><span class="tm-hint">Hours (0 = no warning). Pre-flight lists the repeats; breaks and B-roll don't count.</span></div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-promo-int">Promo every</label><input type="number" id="tm-promo-int" name="xmltv_promo_interval" value="<?php echo esc_attr( $promo_interval ); ?>" min="0" max="1440"><span class="tm-hint">Minutes (0 = never)</span></div>
                            <div class="tm-field"><label for="tm-ad-int">Ad every</label><input type="number" id="tm-ad-int" name="xmltv_commercial_interval" value="<?php echo esc_attr( $commercial_interval ); ?>" min="0" max="1440"><span class="tm-hint">Minutes (0 = never)</span></div>
                        </div>
                    </div>
                </section>

                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-channel">
                    <div class="tm-box-head xmltv-panel-header"><h3>Channel</h3><span class="tm-help"><?php echo esc_html( $channel_id . ( $rules['public'] ? ' · on the public site' : '' ) ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <div class="tm-field"><label for="tm-ch-name">Name</label><input type="text" id="tm-ch-name" name="xmltv_channel_name" value="<?php echo esc_attr( $channel_name ); ?>"></div>
                        <div class="tm-field"><label for="tm-ch-id">Channel ID</label><input type="text" id="tm-ch-id" name="xmltv_channel_id" value="<?php echo esc_attr( $channel_id ); ?>"><span class="tm-hint">Used as the channel ID in the XMLTV guide.</span></div>
                        <div class="tm-field"><label for="tm-playback-url">Playback URL</label><input type="url" id="tm-playback-url" name="rules[playback_url]" value="<?php echo esc_attr( $rules['playback_url'] ); ?>" placeholder="https://….mediatailor.….amazonaws.com/…/index.m3u8"><span class="tm-hint">The channel's stream, printed by the MediaTailor script when it finishes. Used by the <code>[telemetry_player]</code> shortcode.</span></div>
                        <div class="tm-field">
                            <input type="hidden" name="rules[public]" value="no">
                            <label style="display:inline-flex;gap:6px;align-items:center;color:var(--tm-ink);font-size:13px"><input type="checkbox" name="rules[public]" value="yes" <?php checked( $rules['public'] ); ?>> Show this channel on the public site</label>
                            <span class="tm-hint">Lets the shortcodes <code>[telemetry_guide channel="<?php echo esc_html( $active_ch_key ); ?>"]</code> and <code>[telemetry_player channel="<?php echo esc_html( $active_ch_key ); ?>"]</code> show its schedule to visitors. Off: they show nothing.</span>
                        </div>
                        <?php if ( count( $channels ) > 1 ) : ?>
                            <p style="margin:14px 0 0"><button type="submit" name="telemetry_delete_channel" value="1" class="button-link tm-danger-link" formnovalidate data-confirm="<?php echo esc_attr( 'Delete "' . $channel_name . '" and its whole schedule, custom days and feed links? This can\'t be undone. (Health > Download backup saves a copy first.)' ); ?>" data-confirm-ok="Delete channel" data-danger><span class="dashicons dashicons-trash" style="font-size:16px;width:16px;height:16px"></span> Delete channel</button></p>
                        <?php endif; ?>
                    </div>
                </section>

<?php
                $mt_slate_opts = [];
                foreach ( $broll_programs as $b ) { $u = Telemetry_MediaTailor::item_url( $b ); if ( Telemetry_MediaTailor::is_hls( $u ) ) $mt_slate_opts[ $u ] = 'B-roll: ' . $b['title']; }
                foreach ( $interstitial_programs as $b ) { $u = Telemetry_MediaTailor::item_url( $b ); if ( Telemetry_MediaTailor::is_hls( $u ) ) $mt_slate_opts[ $u ] = 'Break: ' . $b['title']; }
                $mt_custom = $mt_settings['slate_url'] !== '' && ! isset( $mt_slate_opts[ $mt_settings['slate_url'] ] );
                ?>
                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-mediatailor">
                    <div class="tm-box-head xmltv-panel-header"><h3>AWS MediaTailor</h3>
                        <?php if ( $rules['no_mediatailor'] ) : ?><span class="tm-help">Not used</span>
                        <?php elseif ( $mt_plan ) : ?><span class="tm-help"><span class="tm-dot <?php echo empty( $mt_plan['errors'] ) ? 'is-ok' : 'is-bad'; ?>"></span> <?php echo empty( $mt_plan['errors'] ) ? esc_html( count( $mt_plan['programs'] ) . ' programs ready' ) : 'Needs attention'; ?></span><?php endif; ?>
                        <button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <div class="tm-field">
                            <input type="hidden" name="rules[no_mediatailor]" value="no">
                            <label style="display:inline-flex;gap:6px;align-items:center;color:var(--tm-ink);font-size:13px"><input type="checkbox" name="rules[no_mediatailor]" value="yes" <?php checked( $rules['no_mediatailor'] ); ?>> This channel doesn't use MediaTailor</label>
                            <span class="tm-hint">Hides the MediaTailor rows on the Health screen, so they don't show as needing attention.</span>
                        </div>
                        <?php if ( $mt_plan && ! $rules['no_mediatailor'] ) : ?>
                            <?php foreach ( $mt_plan['errors'] as $msg ) : ?><p class="tm-mt-msg is-bad"><?php echo esc_html( $msg ); ?></p><?php endforeach; ?>
                            <?php if ( empty( $mt_plan['errors'] ) ) : ?>
                                <p class="tm-mt-msg"><?php echo esc_html( sprintf( '%d programs, %d videos on %d %s, from %s to %s (UTC).', count( $mt_plan['programs'] ), count( $mt_plan['vod_sources'] ), count( $mt_plan['source_locations'] ), count( $mt_plan['source_locations'] ) === 1 ? 'server' : 'servers', wp_date( 'M j g:i A', strtotime( $mt_plan['window']['from'] ), new DateTimeZone( 'UTC' ) ), wp_date( 'M j g:i A', strtotime( $mt_plan['window']['to'] ), new DateTimeZone( 'UTC' ) ) ) ); ?></p>
                            <?php endif; ?>
                            <?php foreach ( $mt_plan['warnings'] as $msg ) : ?><p class="tm-mt-msg is-warn"><?php echo esc_html( $msg ); ?></p><?php endforeach; ?>
                        <?php endif; ?>
                        <div class="tm-field"><label for="tm-mt-name">Channel name in AWS</label><input type="text" id="tm-mt-name" name="mt[channel_name]" value="<?php echo esc_attr( $mt_settings['channel_name'] ); ?>"><span class="tm-hint">Letters, numbers, hyphens. Becomes part of the playback URL.</span></div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-mt-region">Region</label><input type="text" id="tm-mt-region" name="mt[region]" value="<?php echo esc_attr( $mt_settings['region'] ); ?>" list="tm-mt-regions"></div>
                            <div class="tm-field"><label for="tm-mt-tier">Tier</label><select id="tm-mt-tier" name="mt[tier]"><option value="BASIC" <?php selected( $mt_settings['tier'], 'BASIC' ); ?>>Basic</option><option value="STANDARD" <?php selected( $mt_settings['tier'], 'STANDARD' ); ?>>Standard</option></select></div>
                        </div>
                        <datalist id="tm-mt-regions"><?php foreach ( [ 'us-east-1', 'us-west-2', 'eu-west-1', 'eu-central-1', 'ap-northeast-1', 'ap-southeast-1', 'ap-southeast-2', 'ap-south-1', 'sa-east-1' ] as $r ) echo '<option value="' . esc_attr( $r ) . '">'; ?></datalist>
                        <div class="tm-field"><label for="tm-mt-slate">Filler slate</label>
                            <select id="tm-mt-slate" name="mt[slate_url]">
                                <option value="" <?php selected( $mt_settings['slate_url'], '' ); ?>>First HLS video in B-roll</option>
                                <?php foreach ( $mt_slate_opts as $u => $label ) : ?><option value="<?php echo esc_attr( $u ); ?>" <?php selected( $mt_settings['slate_url'], $u ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                                <?php if ( $mt_custom ) : ?><option value="<?php echo esc_attr( $mt_settings['slate_url'] ); ?>" selected><?php echo esc_html( $mt_settings['slate_url'] ); ?></option><?php endif; ?>
                            </select>
                            <span class="tm-hint">Plays whenever nothing is scheduled. Must be HLS.</span>
                        </div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-mt-window">Manifest window</label><input type="number" id="tm-mt-window" name="mt[manifest_window]" min="30" max="3600" value="<?php echo esc_attr( $mt_settings['manifest_window'] ); ?>"><span class="tm-hint">Seconds</span></div>
                            <div class="tm-field"><label for="tm-mt-max">Program limit</label><input type="number" id="tm-mt-max" name="mt[max_programs]" min="1" max="<?php echo esc_attr( Telemetry_MediaTailor::MAX_PROGRAMS ); ?>" value="<?php echo esc_attr( $mt_settings['max_programs'] ); ?>"><span class="tm-hint">Your AWS quota (at most <?php echo esc_html( Telemetry_MediaTailor::MAX_PROGRAMS ); ?> per run)</span></div>
                        </div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-mt-horizon">Schedule ahead</label><input type="number" id="tm-mt-horizon" name="mt[horizon_hours]" min="6" max="720" value="<?php echo esc_attr( $mt_settings['horizon_hours'] ); ?>"><span class="tm-hint">Hours sent each run</span></div>
                            <div></div>
                        </div>
                        <div class="tm-field"><label for="tm-mt-markup">Ad markers</label><select id="tm-mt-markup" name="mt[ad_markup]"><option value="DATERANGE" <?php selected( $mt_settings['ad_markup'], 'DATERANGE' ); ?>>DATERANGE (most players)</option><option value="SCTE35_ENHANCED" <?php selected( $mt_settings['ad_markup'], 'SCTE35_ENHANCED' ); ?>>SCTE-35 enhanced (CUE-OUT/IN)</option></select></div>
                        <p class="tm-hint" style="margin:10px 0 0">Keep the channel name and region the same and every run adds to the same channel, so the playback URL never changes. Run the script once with <code>--public</code> so players can open that URL. <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator&view=manual#mediatailor' ) ); ?>">Full guide</a></p>
                    </div>
                </section>

                <?php
                $mt_file = Telemetry_MediaTailor::name( 'mediatailor-' . $active_ch_key ) . '.sh';
                $mt_dir  = '~/telemetry-' . Telemetry_MediaTailor::name( $active_ch_key );
                $mt_q    = "'" . str_replace( "'", "'\\''", $mt_feed_url ) . "'";   // shell-quoted
                // Download to a temporary file, then rename it into place: a run that is still
                // going keeps reading its own copy instead of a half-overwritten script.
                $mt_get  = 'curl -fsS ' . $mt_q . ' -o ' . $mt_file . '.new && mv ' . $mt_file . '.new ' . $mt_file;
                $mt_once = 'mkdir -p ' . $mt_dir . ' && cd ' . $mt_dir . ' && ' . $mt_get . ' && bash ' . $mt_file . ' --prune';
                $mt_cron = '17 */6 * * * mkdir -p ' . $mt_dir . ' && cd ' . $mt_dir . ' && ' . $mt_get . ' && bash ' . $mt_file . ' --prune >> mediatailor.log 2>&1';
                ?>
                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-mt-auto">
                    <div class="tm-box-head xmltv-panel-header"><h3>Keep MediaTailor up to date</h3><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <p style="margin-top:0">Run this on a computer or server that's signed in to the AWS CLI. Each run fetches the latest schedule from this site, adds the next <?php echo intval( $mt_settings['horizon_hours'] ); ?> hours to the same MediaTailor channel, and removes programs that have aired.</p>
                        <div class="tm-field"><label for="tm-mt-once">Run now</label><textarea id="tm-mt-once" class="tm-code" rows="4" readonly><?php echo esc_textarea( $mt_once ); ?></textarea><button type="button" class="tm-btn is-small tm-copy" data-copy="tm-mt-once">Copy</button></div>
                        <div class="tm-field"><label for="tm-mt-cron">Run every 6 hours (crontab line)</label><textarea id="tm-mt-cron" class="tm-code" rows="4" readonly><?php echo esc_textarea( $mt_cron ); ?></textarea><button type="button" class="tm-btn is-small tm-copy" data-copy="tm-mt-cron">Copy</button><span class="tm-hint">Add with <code>crontab -e</code>. If cron can't find <code>aws</code>, put <code>PATH=/usr/local/bin:/usr/bin:/bin</code> on the first line of the crontab. Keep Schedule ahead longer than the time between runs.</span></div>
                        <p class="tm-hint">The link contains this channel's feed secret: anyone with it can download the schedule and the MediaTailor script (not your AWS keys). It also appears in web-server logs and in the crontab, so keep those private.</p>
                        <p class="tm-hint"><strong>Security:</strong> the scheduled job runs whatever script this site returns, using the AWS credentials on that computer. Give those credentials MediaTailor permissions only (no IAM or other services), and if this site is ever compromised, rotate the link below and check the job. Runs don't overlap: the command replaces the script only after downloading it completely, and a run that starts while another is still going skips itself.</p>
                        <button type="submit" name="telemetry_mt_new_link" value="1" class="button-link tm-danger-link" data-confirm="Create new links? Every current link for this channel (XMLTV, M3U8, CSV, calendar, printable and MediaTailor) stops working, and any EPG app or scheduled job using one must be updated." data-confirm-ok="Create new links" data-danger>Create new links</button>
                    </div>
                </section>

                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-history">
                    <div class="tm-box-head xmltv-panel-header"><h3>History</h3><span class="tm-help"><?php echo esc_html( count( $versions ) . ( count( $versions ) === 1 ? ' version' : ' versions' ) ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <?php if ( ! $versions ) : ?>
                            <p class="tm-hint" style="margin:0">Each save keeps the channel as it was just before, so a save can be undone. The last <?php echo intval( Telemetry_Ops::MAX_VERSIONS ); ?> are kept.</p>
                        <?php else : ?>
                            <ul class="tm-versions">
                                <?php foreach ( $versions as $ver ) : ?>
                                    <li>
                                        <span><?php echo esc_html( 'Before the ' . ( $ver['why'] === 'save' ? 'save' : preg_replace( '/^before /', '', $ver['why'] ) ) . ' on ' . wp_date( 'M j, g:i A', $ver['t'] ) ); ?><span class="tm-muted"><?php echo esc_html( $ver['user'] . ' · ' . $ver['counts']['main'] . ' in the sequence, ' . $ver['counts']['interstitial'] . ' breaks, ' . $ver['counts']['broll'] . ' B-roll' ); ?></span></span>
                                        <button type="submit" name="telemetry_restore_version" value="<?php echo esc_attr( $ver['id'] ); ?>" class="tm-btn is-small" formnovalidate data-confirm="Restore the channel as it was then? Your current schedule is kept as a version, so this can be undone. Unsaved changes on this page are lost." data-confirm-ok="Restore">Restore</button>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="tm-hint" style="margin:8px 0 0">A version holds the settings and the four lists. Custom days, feed links and MediaTailor settings aren't part of it.</p>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="tm-box xmltv-panel is-collapsed" id="xmltv-panel-presets">
                    <div class="tm-box-head xmltv-panel-header"><h3>Presets</h3><span class="tm-help"><?php echo esc_html( count( $saved_presets ) . ( count( $saved_presets ) === 1 ? ' preset' : ' presets' ) ); ?></span><button type="button" class="xmltv-panel-toggle" aria-label="Show or hide"><span class="dashicons dashicons-arrow-down-alt2"></span></button></div>
                    <div class="tm-box-body">
                        <div class="tm-field"><label for="xmltv_preset_name_input">Save the sequence as a preset</label>
                            <div class="tm-url"><input type="text" name="xmltv_preset_name" id="xmltv_preset_name_input" placeholder="Preset name"><button type="submit" name="xmltv_save_preset" id="xmltv_save_preset_btn" value="1" class="tm-btn">Save</button></div>
                        </div>
                        <?php if ( ! empty( $saved_presets ) ) : ?>
                            <div class="tm-field"><label for="xmltv_preset_select_id">Load a preset</label>
                                <select name="xmltv_preset_select" id="xmltv_preset_select_id">
                                    <option value="">Choose a preset</option>
                                    <?php foreach ( $saved_presets as $p_id => $p_data ) : ?>
                                        <option value="<?php echo esc_attr( $p_id ); ?>"><?php echo esc_html( $p_data['name'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div style="display:flex; gap:8px; margin-top:8px; align-items:center">
                                    <button type="submit" name="xmltv_load_preset" id="xmltv_load_preset_btn" value="1" class="tm-btn" data-confirm="Replace the current sequence with this preset? Unsaved changes on this page are lost." data-confirm-ok="Replace sequence">Replace sequence</button>
                                    <button type="submit" name="xmltv_delete_preset" id="xmltv_delete_preset_btn" value="1" class="button-link tm-danger-link">Delete preset</button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </section>

            </aside>
        </div>
    </form>

    <datalist id="tm-series-list"><?php foreach ( $series_names as $sn ) echo '<option value="' . esc_attr( $sn ) . '">'; ?></datalist>
    <div id="telemetry-preflight-modal" class="xmltv-modal-overlay">
        <div class="xmltv-modal-content tm-pf-dialog"><div id="telemetry-preflight-content"></div></div>
    </div>
    <div id="xmltv-video-modal" class="xmltv-modal-overlay">
        <div class="xmltv-modal-content xmltv-modal-content-dark"><span class="xmltv-modal-close" id="close-video-modal">&times;</span><div id="xmltv-modal-player-container"></div></div>
    </div>
<?php telemetry_app_close(); ?>
