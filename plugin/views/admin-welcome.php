<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/*
 * First run: there are no channels yet. A short wizard that ends with a working
 * channel. Handled by Telemetry_Easy::process_posts().
 */
require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

$w = wp_unslash( $_POST['w'] ?? [] );
$w = is_array( $w ) ? $w : [];
$has_videos = (bool) array_filter( (array) get_option( 'xmltv_program_library', [] ), function ( $a ) { return is_array( $a ) && ! in_array( strtolower( (string) ( $a['category'] ?? '' ) ), [ 'promo', 'commercial', 'broll' ], true ); } );
telemetry_app_open( 'workspace', [ 'title' => 'Schedule' ] );
?>
    <div class="tm-panel tm-welcome tm-wizard">
        <h1>Create your first channel</h1>
        <p>Answer four questions and Telemetry builds a working channel. Everything can be changed afterwards.</p>
        <form method="POST" action="<?php echo esc_url( $base_url ); ?>">
            <?php wp_nonce_field( Telemetry_Easy::NONCE, 'telemetry_easy_nonce' ); ?>
            <ol class="tm-wizard-steps">
                <li>
                    <label class="tm-wizard-q" for="tm-first-channel-name">What is the channel called?</label>
                    <input type="text" id="tm-first-channel-name" name="w[name]" value="<?php echo esc_attr( (string) ( $w['name'] ?? '' ) ); ?>" placeholder="My Channel" maxlength="120" required autofocus>
                </li>
                <li>
                    <label class="tm-wizard-q" for="tm-w-links">Where are your videos? <span class="tm-muted">(optional)</span></label>
                    <textarea id="tm-w-links" name="w[links]" rows="4" placeholder="Paste one stream link per line, for example&#10;https://cdn.example.com/show-one/index.m3u8&#10;My Title | https://cdn.example.com/show-two/index.m3u8"><?php echo esc_textarea( (string) ( $w['links'] ?? '' ) ); ?></textarea>
                    <span class="tm-hint">Telemetry reads each video's length itself. <?php echo $has_videos ? 'Your Library already has videos, so you can leave this empty.' : 'Leave it empty to add videos later in the Library.'; ?></span>
                </li>
                <li>
                    <span class="tm-wizard-q" id="tm-w-block-l">How often should the lineup repeat?</span>
                    <div class="tm-wizard-choices" role="radiogroup" aria-labelledby="tm-w-block-l">
                        <?php foreach ( [ '24' => [ 'Once a day', 'A full 24-hour schedule' ], '4' => [ 'Every 4 hours', 'A good start for a small library' ], '1' => [ 'Every hour', 'A short loop' ] ] as $v => $l ) : ?>
                            <label><input type="radio" name="w[block]" value="<?php echo esc_attr( $v ); ?>" <?php checked( (string) ( $w['block'] ?? '4' ), (string) $v ); ?>><span><strong><?php echo esc_html( $l[0] ); ?></strong><em><?php echo esc_html( $l[1] ); ?></em></span></label>
                        <?php endforeach; ?>
                    </div>
                </li>
                <li>
                    <span class="tm-wizard-q" id="tm-w-gaps-l">When the lineup runs short, what should play?</span>
                    <div class="tm-wizard-choices" role="radiogroup" aria-labelledby="tm-w-gaps-l">
                        <label><input type="radio" name="w[gaps]" value="loop" <?php checked( (string) ( $w['gaps'] ?? 'loop' ), 'loop' ); ?>><span><strong>A filler loop</strong><em>A clip you choose plays until the next program</em></span></label>
                        <label><input type="radio" name="w[gaps]" value="off" <?php checked( (string) ( $w['gaps'] ?? 'loop' ), 'off' ); ?>><span><strong>Nothing</strong><em>The channel goes off air in the gaps</em></span></label>
                    </div>
                </li>
            </ol>
            <label class="tm-check" style="margin:4px 0 14px"><input type="checkbox" name="w[build]" value="1" <?php checked( ! isset( $_POST['telemetry_wizard'] ) || ! empty( $w['build'] ) ); ?>> Fill the first block with my videos for me</label>
            <p style="margin-bottom:0"><button type="submit" name="telemetry_wizard" value="1" class="tm-btn is-primary">Create channel</button></p>
        </form>
    </div>
    <div class="tm-panel tm-welcome tm-wizard-alt">
        <div><strong>Just looking?</strong> <span class="tm-muted">Try Telemetry with a ready-made channel of sample videos. You can remove it with one click.</span></div>
        <form method="POST" action="<?php echo esc_url( $base_url ); ?>">
            <?php wp_nonce_field( Telemetry_Easy::NONCE, 'telemetry_easy_nonce' ); ?>
            <button type="submit" name="telemetry_sample_add" value="1" class="tm-btn">Try it with sample data</button>
        </form>
    </div>
<?php telemetry_app_close(); ?>
