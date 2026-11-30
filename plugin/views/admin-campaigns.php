<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

// Set up by Telemetry_Campaigns::render_view(): $channels, $library, $campaigns, $outlook,
// $aired, $edit_id, $editing, $promo_assets, $other_assets, $titles, $now.
$here   = Telemetry_Campaigns::url();
$tz     = Telemetry_Scheduler::site_timezone();
$nice   = function ( $v ) { $d = DateTime::createFromFormat( '!Y-m-d H:i', (string) $v ); return $d ? $d->format( 'M j, g:i A' ) : ''; };
$states = [ 'running' => 'Running', 'scheduled' => 'Scheduled', 'ended' => 'Ended', 'paused' => 'Paused', 'broken' => 'No promo' ];
$hours  = function ( $sel ) { $o = ''; for ( $h = 0; $h < 24; $h++ ) $o .= '<option value="' . $h . '"' . ( $h === intval( $sel ) ? ' selected' : '' ) . '>' . ( $h === 0 ? '12 AM' : ( $h < 12 ? $h . ' AM' : ( $h === 12 ? '12 PM' : ( $h - 12 ) . ' PM' ) ) ) . '</option>'; return $o; };
$hl     = function ( $h ) { $h = intval( $h ); return $h === 0 ? '12 AM' : ( $h < 12 ? $h . ' AM' : ( $h === 12 ? '12 PM' : ( $h - 12 ) . ' PM' ) ); };
$hms    = function ( $s ) { $s = max( 0, intval( $s ) ); return sprintf( '%02d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ); };
$form   = $editing ?: [ 'name' => '', 'promotes' => '', 'promos' => [], 'channels' => [], 'start' => wp_date( 'Y-m-d' ) . ' 00:00', 'end' => wp_date( 'Y-m-d', $now + 7 * 86400 ) . ' 00:00', 'hour_from' => 0, 'hour_to' => 0, 'share' => 50, 'enabled' => true ];
$no_slots = [];
foreach ( $channels as $k => $ch ) if ( ( $ch['interstitials_enable'] ?? 'no' ) !== 'yes' || intval( $ch['promo_interval'] ?? 0 ) <= 0 ) $no_slots[ $k ] = $ch['name'];
uasort( $campaigns, function ( $a, $b ) { return strcmp( (string) $b['start'], (string) $a['start'] ); } );
?>
<?php telemetry_app_open( 'campaigns', [ 'title' => 'Promos' ] ); ?>
    <div class="tm-toolbar">
        <h1>Promo campaigns</h1>
        <span class="tm-muted"><?php echo esc_html( count( $campaigns ) . ( count( $campaigns ) === 1 ? ' campaign' : ' campaigns' ) ); ?></span>
    </div>

    <?php if ( $no_slots && $campaigns ) : ?>
        <div class="tm-note is-warn" style="margin-bottom:14px"><strong>No promo slots on <?php echo esc_html( implode( ', ', $no_slots ) ); ?>.</strong> Campaigns use the automatic promo breaks. On the Schedule screen, open <em>Gaps and breaks</em>, turn breaks on and set a promo interval.</div>
    <?php endif; ?>

    <div class="tm-health-lower">
        <section class="tm-panel">
            <?php if ( ! $campaigns ) : ?>
                <div class="tm-empty">
                    <p><strong>No campaigns yet.</strong></p>
                    <p>A campaign runs the promos you choose in the channel's automatic promo breaks between two dates, for example the week before a premiere. Outside a campaign, the breaks rotate through the channel's Breaks list as usual.</p>
                </div>
            <?php else : ?>
            <table class="tm-table tm-camp-table">
                <thead><tr><th>Campaign</th><th style="width:104px">Status</th><th style="width:190px">Runs</th><th class="tm-num" style="width:96px">Next 7 days</th><th class="tm-num" style="width:70px">Aired</th><th style="width:150px"></th></tr></thead>
                <tbody>
                    <?php foreach ( $campaigns as $id => $c ) :
                        $state = Telemetry_Campaigns::state( $c, $now, $library );
                        $o     = $outlook[ $id ] ?? [ 'plays' => 0, 'by_channel' => [], 'next_airing' => null ];
                        $names = [];
                        foreach ( (array) $c['promos'] as $pid ) if ( isset( $library[ $pid ] ) ) $names[] = $library[ $pid ]['title'];
                        $on    = empty( $c['channels'] ) ? 'All channels' : implode( ', ', array_map( function ( $k ) use ( $channels ) { return $channels[ $k ]['name'] ?? $k; }, $c['channels'] ) );
                        $split = [];
                        foreach ( $o['by_channel'] as $k => $n ) $split[] = ( $channels[ $k ]['name'] ?? $k ) . ': ' . $n;
                        ?>
                        <tr class="<?php echo $id === $edit_id ? 'is-editing' : ''; ?>">
                            <td>
                                <strong><?php echo esc_html( $c['name'] ); ?></strong>
                                <div class="tm-muted tm-camp-meta">
                                    <?php echo esc_html( count( $names ) . ( count( $names ) === 1 ? ' promo' : ' promos' ) . ( $names ? ': ' . implode( ', ', array_slice( $names, 0, 3 ) ) . ( count( $names ) > 3 ? '…' : '' ) : '' ) ); ?>
                                    · <?php echo esc_html( $on ); ?> · <?php echo esc_html( Telemetry_Campaigns::SHARES[ intval( $c['share'] ) ] ?? '' ); ?>
                                    <?php if ( intval( $c['hour_from'] ) !== intval( $c['hour_to'] ) ) : ?> · <?php echo esc_html( $hl( $c['hour_from'] ) . ' to ' . $hl( $c['hour_to'] ) ); ?><?php endif; ?>
                                </div>
                                <?php if ( $c['promotes'] !== '' ) : ?>
                                    <div class="tm-muted tm-camp-meta">Promotes <strong><?php echo esc_html( $c['promotes'] ); ?></strong><?php
                                        if ( $o['next_airing'] ) echo esc_html( ': next airs ' . wp_date( 'D M j, g:i A', $o['next_airing']['ts'] ) . ' on ' . ( $channels[ $o['next_airing']['channel'] ]['name'] ?? '' ) );
                                        else echo ': not scheduled in the next 7 days';
                                    ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="tm-camp-state is-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( $states[ $state ] ); ?></span></td>
                            <td class="tm-tc"><?php echo esc_html( $nice( $c['start'] ) ); ?><br><span class="tm-muted">to</span> <?php echo esc_html( $nice( $c['end'] ) ); ?></td>
                            <td class="tm-num" title="<?php echo esc_attr( implode( '; ', $split ) ); ?>"><?php echo intval( $o['plays'] ); ?><?php if ( $state === 'running' && ! $o['plays'] ) : ?><div class="tm-camp-warn">none placed</div><?php endif; ?></td>
                            <td class="tm-num"><?php echo intval( $aired[ $id ] ?? 0 ); ?></td>
                            <td class="tm-camp-actions">
                                <a href="<?php echo esc_url( Telemetry_Campaigns::url( [ 'edit' => $id ] ) ); ?>">Edit</a>
                                <form method="post" action="<?php echo esc_url( $here ); ?>">
                                    <?php wp_nonce_field( Telemetry_Campaigns::NONCE, 'telemetry_campaigns_nonce' ); ?>
                                    <button type="submit" class="button-link" name="telemetry_campaign_toggle" value="<?php echo esc_attr( $id ); ?>"><?php echo empty( $c['enabled'] ) ? 'Resume' : 'Pause'; ?></button>
                                    <button type="submit" class="button-link tm-danger-link" name="telemetry_campaign_delete" value="<?php echo esc_attr( $id ); ?>" data-confirm="<?php echo esc_attr( 'Delete the campaign "' . $c['name'] . '"? Its promo slots go back to the Breaks list. The promos themselves stay in the library.' ); ?>" data-confirm-ok="Delete campaign" data-danger>Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="tm-hint" style="padding:10px 14px;margin:0"><strong>Next 7 days</strong> is how many times the campaign's promos are placed in the schedule from now. <strong>Aired</strong> counts from the <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator&view=asrun' ) ); ?>">as-run record</a>, so it grows a day behind.</p>
            <?php endif; ?>
        </section>

        <aside class="tm-inspector" aria-label="Campaign editor">
            <section class="tm-box">
                <div class="tm-box-head" style="cursor:default"><h3><?php echo $editing ? 'Edit campaign' : 'New campaign'; ?></h3><?php if ( $editing ) : ?><a class="tm-help" href="<?php echo esc_url( $here ); ?>">Cancel</a><?php endif; ?></div>
                <div class="tm-box-body">
                    <?php if ( ! $promo_assets && ! $other_assets ) : ?>
                        <p class="tm-hint">Add your promo clips to the <a href="<?php echo esc_url( admin_url( 'admin.php?page=xmltv-generator&view=library' ) ); ?>">Library</a> first (category <em>Promo</em>), then come back to build a campaign.</p>
                    <?php else : ?>
                    <form method="post" action="<?php echo esc_url( $here ); ?>" id="tm-camp-form">
                        <?php wp_nonce_field( Telemetry_Campaigns::NONCE, 'telemetry_campaigns_nonce' ); ?>
                        <input type="hidden" name="campaign_id" value="<?php echo esc_attr( $edit_id ); ?>">
                        <div class="tm-field"><label for="tm-c-name">Name</label><input type="text" id="tm-c-name" name="c[name]" value="<?php echo esc_attr( $form['name'] ); ?>" maxlength="120" required placeholder="Fall premiere week"></div>
                        <div class="tm-field"><label for="tm-c-promotes">Promotes <span class="tm-muted">(optional)</span></label><input type="text" id="tm-c-promotes" name="c[promotes]" value="<?php echo esc_attr( $form['promotes'] ); ?>" list="tm-c-titles" placeholder="A show or series title">
                            <datalist id="tm-c-titles"><?php foreach ( $titles as $t ) echo '<option value="' . esc_attr( $t ) . '">'; ?></datalist>
                            <span class="tm-hint">Type a title or series from the library and the list shows when it next airs, to help you set the dates.</span></div>
                        <div class="tm-field"><span class="tm-label">Promos to run</span>
                            <div class="tm-checklist" role="group" aria-label="Promos to run">
                                <?php foreach ( [ 'Promos' => $promo_assets, 'Other clips' => $other_assets ] as $group => $list ) : if ( ! $list ) continue; ?>
                                    <?php if ( $promo_assets && $other_assets ) : ?><div class="tm-checklist-head"><?php echo esc_html( $group ); ?></div><?php endif; ?>
                                    <?php foreach ( $list as $pid => $a ) : ?>
                                        <label><input type="checkbox" name="c[promos][]" value="<?php echo esc_attr( $pid ); ?>" <?php checked( in_array( (string) $pid, array_map( 'strval', (array) $form['promos'] ), true ) ); ?>> <span><?php echo esc_html( $a['title'] ); ?></span> <span class="tm-muted tm-tc"><?php echo esc_html( $hms( $a['duration'] ) ); ?></span></label>
                                    <?php endforeach; ?>
                                <?php endforeach; ?>
                            </div>
                            <span class="tm-hint">With more than one, they take turns.</span></div>
                        <div class="tm-field"><label for="tm-c-start">Starts</label><input type="datetime-local" id="tm-c-start" name="c[start]" value="<?php echo esc_attr( str_replace( ' ', 'T', $form['start'] ) ); ?>" required></div>
                        <div class="tm-field"><label for="tm-c-end">Ends</label><input type="datetime-local" id="tm-c-end" name="c[end]" value="<?php echo esc_attr( str_replace( ' ', 'T', $form['end'] ) ); ?>" required></div>
                        <div class="tm-field"><label for="tm-c-share">How often</label>
                            <select id="tm-c-share" name="c[share]"><?php foreach ( Telemetry_Campaigns::SHARES as $v => $label ) : ?><option value="<?php echo intval( $v ); ?>" <?php selected( intval( $form['share'] ), $v ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
                            <span class="tm-hint">The share of the channel's promo slots this campaign takes while it runs. Campaigns running at the same time take turns.</span></div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-c-hf">Only between</label><select id="tm-c-hf" name="c[hour_from]"><?php echo $hours( $form['hour_from'] ); ?></select></div>
                            <div class="tm-field"><label for="tm-c-ht">and</label><select id="tm-c-ht" name="c[hour_to]"><?php echo $hours( $form['hour_to'] ); ?></select></div>
                        </div>
                        <p class="tm-hint" style="margin-top:-6px">Leave both the same to run all day. The range may pass midnight (8 PM to 2 AM).</p>
                        <?php if ( count( $channels ) > 1 ) : ?>
                        <div class="tm-field"><span class="tm-label">Channels</span>
                            <div class="tm-checklist" role="group" aria-label="Channels">
                                <?php foreach ( $channels as $k => $ch ) : ?>
                                    <label><input type="checkbox" name="c[channels][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( empty( $form['channels'] ) || in_array( $k, (array) $form['channels'], true ) ); ?>> <span><?php echo esc_html( $ch['name'] ); ?></span></label>
                                <?php endforeach; ?>
                            </div></div>
                        <?php else : foreach ( $channels as $k => $ch ) : ?><input type="hidden" name="c[channels][]" value="<?php echo esc_attr( $k ); ?>"><?php endforeach; endif; ?>
                        <label class="tm-check"><input type="checkbox" name="c[enabled]" value="1" <?php checked( ! empty( $form['enabled'] ) ); ?>> Switched on</label>
                        <p style="margin:14px 0 0"><button type="submit" name="telemetry_campaign_save" value="1" class="tm-btn is-primary"><?php echo $editing ? 'Save campaign' : 'Create campaign'; ?></button></p>
                    </form>
                    <?php endif; ?>
                </div>
            </section>
        </aside>
    </div>
<?php telemetry_app_close(); ?>
