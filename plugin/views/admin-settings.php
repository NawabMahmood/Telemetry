<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Admin::render_settings_view(): $channels, $key, $channel, $rules, $mt,
// $settings (app-wide), $mode, $skin, $skins, $tips_on.
$here     = add_query_arg( array_filter( [ 'page' => 'xmltv-generator', 'view' => 'settings', 'channel' => $key ] ), admin_url( 'admin.php' ) );
$base     = admin_url( 'admin.php?page=xmltv-generator' );
$desktop  = Telemetry_Settings::owns_timezone();
$tz       = wp_timezone();
$yesno    = function ( $name, $id, $value, $yes, $no ) {
    echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="yes" ' . selected( $value, 'yes', false ) . '>' . esc_html( $yes ) . '</option><option value="no" ' . selected( $value, 'no', false ) . '>' . esc_html( $no ) . '</option></select>';
};
$sections = [ 'set-look' => 'Appearance', 'set-help' => 'Tips and suggestions', 'set-general' => 'General', 'set-channel' => 'Channel', 'set-schedule' => 'Schedule', 'set-gaps' => 'Gaps and breaks', 'set-mt' => 'AWS MediaTailor', 'set-data' => 'Data and backups' ];
if ( ! $channel ) unset( $sections['set-channel'], $sections['set-schedule'], $sections['set-gaps'], $sections['set-mt'] );
telemetry_app_open( 'settings', [ 'title' => 'Settings', 'active' => $key ] );
?>
    <div class="tm-toolbar">
        <h1>Settings</h1>
        <span class="tm-muted">Telemetry <?php echo esc_html( TELEMETRY_VERSION ); ?></span>
    </div>

    <div class="tm-settings">
        <nav class="tm-settings-nav" aria-label="Settings sections">
            <span class="tm-settings-nav-h">This app</span>
            <?php $i = 0; foreach ( $sections as $id => $label ) : ?>
                <?php if ( $id === 'set-channel' ) : ?><span class="tm-settings-nav-h">The channel</span><?php elseif ( $id === 'set-data' ) : ?><span class="tm-settings-nav-h">More</span><?php endif; ?>
                <a href="#<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></a>
            <?php endforeach; ?>
        </nav>

        <div class="tm-settings-main">
            <form method="post" action="<?php echo esc_url( $here ); ?>" class="tm-settings-form">
                <?php wp_nonce_field( 'telemetry_settings', 'telemetry_settings_nonce' ); ?>

                <section class="tm-box tm-set" id="set-look">
                    <div class="tm-box-head" style="cursor:default"><h3>Appearance</h3><span class="tm-help">Only for you</span></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-skin">Theme</label><span class="tm-hint">The colors, font and background of every Telemetry screen.</span></div>
                            <div class="tm-set-control">
                                <select id="tm-set-skin" name="tm_skin">
                                    <?php $tm_si = array_slice( $skins, 0, 1, true ); foreach ( $tm_si as $sk => $s ) : ?><option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $skin, $sk ); ?>><?php echo esc_html( $s['label'] ); ?> (default)</option><?php endforeach; ?>
                                    <option value="standard" <?php selected( $skin, '' ); ?>>Standard</option>
                                    <?php foreach ( array_slice( $skins, 1, null, true ) as $sk => $s ) : ?><option value="<?php echo esc_attr( $sk ); ?>" <?php selected( $skin, $sk ); ?>><?php echo esc_html( $s['label'] ); ?></option><?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><span class="tm-label" id="tm-set-mode-l">Light or dark</span><span class="tm-hint">Applies to the Streaming Idiot and Standard themes. The other themes set their own.</span></div>
                            <div class="tm-set-control tm-set-radios" role="radiogroup" aria-labelledby="tm-set-mode-l">
                                <?php foreach ( [ 'light' => 'Light', 'dark' => 'Dark', 'system' => 'Match my device' ] as $mv => $ml ) : ?>
                                    <label><input type="radio" name="tm_mode" value="<?php echo esc_attr( $mv ); ?>" <?php checked( $mode, $mv ); ?>> <?php echo esc_html( $ml ); ?></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="tm-box tm-set" id="set-help">
                    <div class="tm-box-head" style="cursor:default"><h3>Tips and suggestions</h3></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-tips">Next-step tips</label><span class="tm-hint">The card in the bottom-right corner that says what to do next. Only for you.</span></div>
                            <div class="tm-set-control"><label class="tm-switch-line"><input type="checkbox" id="tm-set-tips" name="tm_tips" value="1" <?php checked( $tips_on ); ?>> Show tips</label>
                                <button type="submit" name="telemetry_restart_tips" value="1" class="button-link" formnovalidate>Start the tips over</button></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-sug">Suggestions</label><span class="tm-hint">Proposes what to add next on the Schedule screen and in the Day editor, from series, titles and the time left.</span></div>
                            <div class="tm-set-control"><label class="tm-switch-line"><input type="checkbox" id="tm-set-sug" name="s[suggestions]" value="1" <?php checked( $settings['suggestions'] ); ?>> Show suggestions</label></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-plain">Everyday words</label><span class="tm-hint">Says "filler" for B-roll, "lineup" for sequence, "cycle" for block, "safety check" for pre-flight and "aired log" for as-run, on every screen. For everyone.</span></div>
                            <div class="tm-set-control"><label class="tm-switch-line"><input type="checkbox" id="tm-set-plain" name="s[plain_words]" value="1" <?php checked( $settings['plain_words'] ); ?>> Use everyday words</label></div>
                        </div>
                    </div>
                </section>

                <section class="tm-box tm-set" id="set-general">
                    <div class="tm-box-head" style="cursor:default"><h3>General</h3><span class="tm-help">For everyone</span></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-tz">Time zone</label><span class="tm-hint">Every start time, guide and export uses this clock.</span></div>
                            <div class="tm-set-control">
                                <?php if ( $desktop ) : ?>
                                    <?php $tz_chosen = Telemetry_Settings::chosen_timezone(); $tz_pc = (string) getenv( 'TELEMETRY_TZ' ); ?>
                                    <select id="tm-set-tz" name="tm_timezone">
                                        <option value="" <?php selected( $tz_chosen, '' ); ?>>This computer's time zone<?php echo $tz_pc !== '' ? esc_html( ' (' . str_replace( '_', ' ', $tz_pc ) . ')' ) : ''; ?></option>
                                        <?php foreach ( timezone_identifiers_list() as $zone ) : ?><option value="<?php echo esc_attr( $zone ); ?>" <?php selected( $tz_chosen, $zone ); ?>><?php echo esc_html( str_replace( '_', ' ', $zone ) ); ?></option><?php endforeach; ?>
                                    </select>
                                    <span class="tm-hint">Now <?php echo esc_html( wp_date( 'g:i A, D M j' ) ); ?> there. Changing it keeps each schedule's clock times and moves them to the new zone.</span>
                                <?php else : ?>
                                    <strong id="tm-set-tz"><?php echo esc_html( str_replace( '_', ' ', $tz->getName() ) ); ?></strong>
                                    <span class="tm-hint">Now <?php echo esc_html( wp_date( 'g:i A, D M j' ) ); ?>. Set by WordPress: <a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">Settings &gt; General</a>.</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-soon">Warn that rights are ending</label><span class="tm-hint">How long before a title's last allowed date the Library starts flagging it.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-soon" name="s[rights_soon_days]" min="1" max="180" step="1" value="<?php echo intval( $settings['rights_soon_days'] ); ?>" required> days before</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-keep">Keep the as-run record for</label><span class="tm-hint">Older days are removed by the nightly job.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-keep" name="s[asrun_keep_days]" min="30" max="3650" step="1" value="<?php echo intval( $settings['asrun_keep_days'] ); ?>" required> days</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-tol">Match playout logs within</label><span class="tm-hint">The starting choice when you import a log on the As-run screen.</span></div>
                            <div class="tm-set-control"><select id="tm-set-tol" name="s[asrun_tolerance]"><?php foreach ( [ 60 => '1 minute', 300 => '5 minutes', 900 => '15 minutes', 1800 => '30 minutes' ] as $tv => $tl ) : ?><option value="<?php echo intval( $tv ); ?>" <?php selected( $settings['asrun_tolerance'], $tv ); ?>><?php echo esc_html( $tl ); ?></option><?php endforeach; ?></select></div>
                        </div>
                    </div>
                    <footer class="tm-set-foot"><button type="submit" name="telemetry_save_app" value="1" class="tm-btn is-primary">Save settings</button><span class="tm-muted">Saves Appearance, Tips and suggestions, and General.</span></footer>
                </section>
            </form>

            <?php if ( ! $channel ) : ?>
                <section class="tm-box tm-set"><div class="tm-box-body"><p class="tm-hint" style="margin:0">Channel settings appear here once you have a channel. <a href="<?php echo esc_url( $base ); ?>">Create one on the Schedule screen.</a></p></div></section>
            <?php else : ?>
            <div class="tm-set-channelbar">
                <h2>Channel settings</h2>
                <?php if ( count( $channels ) > 1 ) : ?>
                <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                    <input type="hidden" name="page" value="xmltv-generator"><input type="hidden" name="view" value="settings">
                    <label for="tm-set-ch">Channel</label>
                    <select id="tm-set-ch" name="channel" onchange="this.form.submit()"><?php foreach ( $channels as $k => $ch ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $k, $key ); ?>><?php echo esc_html( $ch['name'] ); ?></option><?php endforeach; ?></select>
                    <noscript><button type="submit" class="tm-btn">Go</button></noscript>
                </form>
                <?php else : ?><span class="tm-muted"><?php echo esc_html( $channel['name'] ); ?></span><?php endif; ?>
            </div>

            <form method="post" action="<?php echo esc_url( $here ); ?>" class="tm-settings-form" id="tm-set-channel-form">
                <?php wp_nonce_field( 'telemetry_settings', 'telemetry_settings_nonce' ); ?>
                <input type="hidden" name="channel" value="<?php echo esc_attr( $key ); ?>">

                <section class="tm-box tm-set" id="set-channel">
                    <div class="tm-box-head" style="cursor:default"><h3>Channel</h3></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-name">Name</label><span class="tm-hint">Shown in the guide and at the top of the screens.</span></div>
                            <div class="tm-set-control"><input type="text" id="tm-set-name" name="xmltv_channel_name" value="<?php echo esc_attr( $channel['name'] ); ?>" maxlength="255" required></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-id">Guide channel ID</label><span class="tm-hint">How guide apps identify the channel in the XMLTV feed. Keep it stable once apps use it.</span></div>
                            <div class="tm-set-control"><input type="text" id="tm-set-id" name="xmltv_channel_id" value="<?php echo esc_attr( $channel['id'] ); ?>" maxlength="100" required></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-play">Playback URL</label><span class="tm-hint">The live stream viewers watch, for example the MediaTailor playback URL. Optional.</span></div>
                            <div class="tm-set-control"><input type="url" id="tm-set-play" name="rules[playback_url]" value="<?php echo esc_attr( $rules['playback_url'] ); ?>" placeholder="https://…/index.m3u8"></div>
                        </div>
                        <?php if ( ! $desktop ) : ?>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-public">Show on your website</label><span class="tm-hint">Lets the <code>[telemetry_guide]</code> and <code>[telemetry_player]</code> shortcodes show this channel to visitors.</span></div>
                            <div class="tm-set-control"><input type="hidden" name="rules[public]" value="no"><label class="tm-switch-line"><input type="checkbox" id="tm-set-public" name="rules[public]" value="yes" <?php checked( $rules['public'] ); ?>> Public</label></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </section>

                <section class="tm-box tm-set" id="set-schedule">
                    <div class="tm-box-head" style="cursor:default"><h3>Schedule</h3></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-date">Starts on</label><span class="tm-hint">When the first block begins. Blocks repeat from here.</span></div>
                            <div class="tm-set-control tm-set-inline"><input type="date" id="tm-set-date" name="xmltv_start_date" value="<?php echo esc_attr( $channel['start_date'] ); ?>" required>
                                <label class="screen-reader-text" for="tm-set-time">Start time</label><input type="time" id="tm-set-time" name="xmltv_start_time" step="1" value="<?php echo esc_attr( substr( (string) $channel['start_time'], 0, 8 ) ); ?>" required></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-block">Block length</label><span class="tm-hint">The sequence plays once per block, then repeats.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-block" name="xmltv_block_duration_hours" min="0.5" max="168" step="0.5" value="<?php echo esc_attr( $channel['block_duration_hours'] + 0 ); ?>" required> hours</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-days">Days in the guide</label><span class="tm-hint">How far ahead the guide feeds reach, from today.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-days" name="xmltv_days" min="1" max="366" step="1" value="<?php echo intval( $channel['days'] ); ?>" required> days</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-repeat">Warn when a program repeats within</label><span class="tm-hint">Pre-flight lists the repeats. 0 turns the warning off.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-repeat" name="rules[repeat_hours]" min="0" max="168" step="1" value="<?php echo intval( $rules['repeat_hours'] ); ?>"> hours</span></div>
                        </div>
                    </div>
                </section>

                <section class="tm-box tm-set" id="set-gaps">
                    <div class="tm-box-head" style="cursor:default"><h3>Gaps and breaks</h3></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-broll">When there's a gap</label><span class="tm-hint">B-roll fill plays clips from the channel's B-roll list until the next program.</span></div>
                            <div class="tm-set-control"><?php $yesno( 'xmltv_broll_enable', 'tm-set-broll', $channel['broll_enable'], 'Fill with B-roll', 'Leave off air' ); ?></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-inter">Breaks</label><span class="tm-hint">Promos and ads from the Breaks list, placed after programs. Promo campaigns need this on.</span></div>
                            <div class="tm-set-control"><?php $yesno( 'xmltv_interstitials_enable', 'tm-set-inter', $channel['interstitials_enable'], 'Insert promos and ads', 'No breaks' ); ?></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-promo">A promo every</label><span class="tm-hint">Minutes of programs between promos. 0 means never.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-promo" name="xmltv_promo_interval" min="0" max="1440" step="1" value="<?php echo intval( $channel['promo_interval'] ); ?>"> minutes</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-ad">An ad every</label><span class="tm-hint">Minutes of programs between ads. 0 means never.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-ad" name="xmltv_commercial_interval" min="0" max="1440" step="1" value="<?php echo intval( $channel['commercial_interval'] ); ?>"> minutes</span></div>
                        </div>
                    </div>
                </section>

                <section class="tm-box tm-set" id="set-mt">
                    <div class="tm-box-head" style="cursor:default"><h3>AWS MediaTailor</h3><a class="tm-help" href="<?php echo esc_url( add_query_arg( 'view', 'manual', $base ) . '#mediatailor' ); ?>">Guide</a></div>
                    <div class="tm-box-body">
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-usemt">Broadcast with MediaTailor</label><span class="tm-hint">Turn off if this channel is only a guide. Health then leaves out the MediaTailor lines.</span></div>
                            <div class="tm-set-control"><input type="hidden" name="rules[no_mediatailor]" value="yes"><label class="tm-switch-line"><input type="checkbox" id="tm-set-usemt" name="rules[no_mediatailor]" value="no" <?php checked( ! $rules['no_mediatailor'] ); ?>> Use MediaTailor for this channel</label></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mtname">Channel name in AWS</label><span class="tm-hint">Keep the name and region the same and the playback URL never changes.</span></div>
                            <div class="tm-set-control tm-set-inline"><input type="text" id="tm-set-mtname" name="mt[channel_name]" value="<?php echo esc_attr( $mt['channel_name'] ); ?>" pattern="[A-Za-z0-9_-]+" title="Letters, numbers, hyphens and underscores" required>
                                <label class="screen-reader-text" for="tm-set-mtregion">Region</label><input type="text" id="tm-set-mtregion" name="mt[region]" value="<?php echo esc_attr( $mt['region'] ); ?>" style="max-width:130px" title="AWS region, for example us-east-1" required></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mttier">Tier</label><span class="tm-hint">As offered by AWS. Only used when the channel is first created.</span></div>
                            <div class="tm-set-control"><select id="tm-set-mttier" name="mt[tier]"><option value="BASIC" <?php selected( $mt['tier'], 'BASIC' ); ?>>Basic</option><option value="STANDARD" <?php selected( $mt['tier'], 'STANDARD' ); ?>>Standard</option></select></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mtslate">Filler slate</label><span class="tm-hint">An HLS video that plays when nothing is scheduled. Empty uses the first HLS video in B-roll.</span></div>
                            <div class="tm-set-control"><input type="url" id="tm-set-mtslate" name="mt[slate_url]" value="<?php echo esc_attr( $mt['slate_url'] ); ?>" placeholder="First HLS video in B-roll"></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mthor">Schedule ahead</label><span class="tm-hint">Hours of programs sent each time the script runs. Keep it longer than the time between runs.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-mthor" name="mt[horizon_hours]" min="6" max="720" step="1" value="<?php echo intval( $mt['horizon_hours'] ); ?>" required> hours</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mtmax">Program limit</label><span class="tm-hint">Your AWS quota of programs per channel (400 unless AWS raised it).</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-mtmax" name="mt[max_programs]" min="1" max="<?php echo intval( Telemetry_MediaTailor::MAX_PROGRAMS ); ?>" step="1" value="<?php echo intval( $mt['max_programs'] ); ?>" required> programs</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mtwin">Manifest window</label><span class="tm-hint">Seconds of video listed in the live playlist.</span></div>
                            <div class="tm-set-control"><span class="tm-set-unit"><input type="number" id="tm-set-mtwin" name="mt[manifest_window]" min="30" max="3600" step="1" value="<?php echo intval( $mt['manifest_window'] ); ?>" required> seconds</span></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-mtad">Ad markers</label><span class="tm-hint">How ad breaks are marked in the stream.</span></div>
                            <div class="tm-set-control"><select id="tm-set-mtad" name="mt[ad_markup]"><option value="DATERANGE" <?php selected( $mt['ad_markup'], 'DATERANGE' ); ?>>DATERANGE (most players)</option><option value="SCTE35_ENHANCED" <?php selected( $mt['ad_markup'], 'SCTE35_ENHANCED' ); ?>>SCTE-35 enhanced (CUE-OUT/IN)</option></select></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-pubend">Publish endpoint</label><span class="tm-hint">Optional. The address of a publishing endpoint you run in AWS. With one saved, the Publish window can send the schedule itself, with no script to run. Leave empty to publish with the script.</span></div>
                            <div class="tm-set-control"><input type="url" id="tm-set-pubend" name="pub[endpoint]" value="<?php echo esc_attr( $pub['endpoint'] ); ?>" placeholder="https://" autocomplete="off" spellcheck="false"></div>
                        </div>
                        <div class="tm-set-row">
                            <div class="tm-set-label"><label for="tm-set-pubkey">Endpoint key</label><span class="tm-hint">Proves to the endpoint that the schedule comes from you. Kept on this computer and sent only to the address above. It is never written into an export, the script or a backup.</span></div>
                            <div class="tm-set-control"><input type="password" id="tm-set-pubkey" name="pub[key]" value="" maxlength="<?php echo intval( Telemetry_Publish::KEY_MAX ); ?>" placeholder="<?php echo $pub['has_key'] ? 'Saved. Leave empty to keep it.' : 'Paste the key'; ?>" autocomplete="new-password" spellcheck="false">
                                <?php if ( $pub['endpoint'] !== '' && ! $pub['has_key'] ) : ?><span class="tm-hint">No key is saved yet, so Publish can't send anything.</span><?php endif; ?></div>
                        </div>
                    </div>
                    <footer class="tm-set-foot"><button type="submit" name="telemetry_save_channel_settings" value="1" class="tm-btn is-primary">Save channel settings</button><span class="tm-muted">Saves Channel, Schedule, Gaps and breaks, and AWS MediaTailor for <?php echo esc_html( $channel['name'] ); ?>. The sequence and lists stay as they are.</span></footer>
                </section>
            </form>
            <?php endif; ?>

            <section class="tm-box tm-set" id="set-data">
                <div class="tm-box-head" style="cursor:default"><h3>Data and backups</h3></div>
                <div class="tm-box-body">
                    <?php if ( $channel ) : ?>
                    <div class="tm-set-row">
                        <div class="tm-set-label"><span class="tm-label">Back up this channel</span><span class="tm-hint">One file with its settings, lists and custom days. Restore it on the Health screen.</span></div>
                        <div class="tm-set-control"><a class="tm-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( [ 'action' => 'telemetry_backup', 'channel' => $key ], admin_url( 'admin-post.php' ) ), 'telemetry_backup' ) ); ?>"><span class="dashicons dashicons-download"></span> Download backup</a></div>
                    </div>
                    <div class="tm-set-row">
                        <div class="tm-set-label"><span class="tm-label">Feed links</span><span class="tm-hint">The XMLTV, M3U8 and other links are in Export on the Schedule screen. Replacing them is under Keep MediaTailor up to date there.</span></div>
                        <div class="tm-set-control"><a class="tm-btn" href="<?php echo esc_url( add_query_arg( 'channel', $key, $base ) ); ?>">Open the Schedule screen</a></div>
                    </div>
                    <?php endif; ?>
                    <div class="tm-set-row">
                        <div class="tm-set-label"><span class="tm-label">Library</span><span class="tm-hint">Export every asset as a spreadsheet, or import one, on the Library screen.</span></div>
                        <div class="tm-set-control"><a class="tm-btn" href="<?php echo esc_url( add_query_arg( 'view', 'library', $base ) ); ?>">Open the Library</a></div>
                    </div>
                    <div class="tm-set-row">
                        <div class="tm-set-label"><span class="tm-label">Sample channel</span><span class="tm-hint">A ready-made channel of sample videos to explore with. Removing it takes its videos with it and leaves yours alone.</span></div>
                        <div class="tm-set-control"><form method="post" action="<?php echo esc_url( $here ); ?>"><?php wp_nonce_field( Telemetry_Easy::NONCE, 'telemetry_easy_nonce' ); ?>
                            <?php if ( Telemetry_Easy::has_sample() ) : ?><button type="submit" name="telemetry_sample_remove" value="1" class="tm-btn" data-confirm="Remove the sample channel and the sample videos? Your own channels and videos stay." data-confirm-ok="Remove the sample">Remove the sample</button>
                            <?php else : ?><button type="submit" name="telemetry_sample_add" value="1" class="tm-btn">Add the sample channel</button><?php endif; ?></form></div>
                    </div>
                    <?php if ( $desktop ) : ?>
                    <div class="tm-set-row">
                        <div class="tm-set-label"><span class="tm-label">Where your data is</span><span class="tm-hint">Everything is in one file, <code>telemetry.sqlite</code>. Copy it to back up the whole app or move to another computer. File &gt; Open Data Folder shows it.</span></div>
                        <div class="tm-set-control"><code class="tm-set-path"><?php echo esc_html( rtrim( (string) getenv( 'TELEMETRY_DATA_DIR' ), '/\\' ) ); ?></code></div>
                    </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
    <script>
    (function () {
        // Warn before leaving with unsaved settings, and mark which Save button they belong to.
        var dirty = null;
        document.querySelectorAll('.tm-settings-form').forEach(function (f) {
            f.addEventListener('input', function () { dirty = f; f.classList.add('is-dirty'); });
            f.addEventListener('change', function () { dirty = f; f.classList.add('is-dirty'); });
            f.addEventListener('submit', function () { dirty = null; });
        });
        window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
        // Try a theme before saving it.
        var skin = document.getElementById('tm-set-skin');
        if (skin) skin.addEventListener('change', function () {
            Array.prototype.slice.call(document.body.classList).forEach(function (c) { if (c.indexOf('tm-skin-') === 0) document.body.classList.remove(c); });
            if (skin.value !== 'standard') document.body.classList.add('tm-skin-' + skin.value);
        });
        document.querySelectorAll('input[name="tm_mode"]').forEach(function (r) { r.addEventListener('change', function () {
            document.body.classList.remove('tm-theme-light', 'tm-theme-dark', 'tm-theme-system'); document.body.classList.add('tm-theme-' + r.value);
        }); });
    })();
    </script>
<?php telemetry_app_close(); ?>
