<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'telemetry_render_row' ) ) {
    /**
     * Renders one schedule row. Used for saved rows and, with $index = '__i__',
     * for the <template> the workspace clones when adding rows, so both share
     * exactly the same markup.
     *
     * @param array      $prog  Item fields (may be empty for a template).
     * @param int|string $index Row index used in field names.
     * @param string     $type  main | broll | interstitial | fixed
     */
    function telemetry_render_row( $prog, $index, $type ) {
        $is_main  = $type === 'main';
        $is_fixed = $type === 'fixed';
        $is_pool  = ! $is_main && ! $is_fixed;
        $names    = [ 'main' => 'xmltv_programs', 'broll' => 'xmltv_broll_programs', 'interstitial' => 'xmltv_interstitial_programs', 'fixed' => 'xmltv_fixed_programs' ];
        $n        = function ( $field ) use ( $names, $type, $index ) { return esc_attr( $names[ $type ] . '[' . $index . '][' . $field . ']' ); };
        $v        = function ( $field, $default = '' ) use ( $prog ) { return esc_attr( $prog[ $field ] ?? $default ); };

        $default_cat = $type === 'interstitial' ? 'promo' : ( $type === 'broll' ? 'broll' : 'feature' );
        $cat         = $prog['category'] ?? $default_cat;
        $dur         = intval( $prog['duration'] ?? 0 );
        $dur_str     = sprintf( '%02d:%02d:%02d', intdiv( $dur, 3600 ), intdiv( $dur % 3600, 60 ), $dur % 60 );
        $is_locked   = $is_main && ( $prog['locked'] ?? 'false' ) === 'true';
        $url         = $prog['url'] ?? '';
        $time_val    = $prog['time'] ?? ( $is_fixed ? '12:00:00' : '00:00:00' );
        if ( strlen( $time_val ) === 5 ) $time_val .= ':00';

        $classes = 'tm-row xmltv-row is-collapsed' . ( $is_locked ? ' is-locked' : '' ) . ( $is_fixed ? ' no-drag' : '' );
        ?>
<div class="<?php echo esc_attr( $classes ); ?>" <?php echo $is_fixed ? '' : 'draggable="true"'; ?> data-type="<?php echo esc_attr( $type ); ?>" data-category="<?php echo esc_attr( $cat ); ?>">
    <div class="tm-line row-main">
        <?php if ( ! $is_fixed ) : ?>
            <span class="tm-handle col-drag" title="Drag to reorder"><span class="dashicons dashicons-menu"></span></span>
        <?php endif; ?>

        <?php if ( $is_main ) : ?>
            <div class="tm-time col-time-main">
                <span class="overlap-alert" title="Cut short by a locked item"><span class="dashicons dashicons-warning"></span></span>
                <input type="time" step="1" class="row-time" name="<?php echo $n( 'time' ); ?>" value="<?php echo esc_attr( $time_val ); ?>" aria-label="Start time" <?php echo $is_locked ? '' : 'readonly'; ?> title="<?php echo $is_locked ? 'Locked: airs at this time' : 'Calculated start time. Click the lock to pin it.'; ?>">
                <button type="button" class="lock-time-btn<?php echo $is_locked ? ' is-locked' : ''; ?>" title="<?php echo $is_locked ? 'Unlock (play in sequence)' : 'Lock to this time'; ?>" aria-pressed="<?php echo $is_locked ? 'true' : 'false'; ?>"><span class="dashicons <?php echo $is_locked ? 'dashicons-lock' : 'dashicons-unlock'; ?>"></span><span class="screen-reader-text">Lock start time</span></button>
                <input type="hidden" class="row-locked" name="<?php echo $n( 'locked' ); ?>" value="<?php echo $is_locked ? 'true' : 'false'; ?>">
            </div>
        <?php elseif ( $is_fixed ) : ?>
            <div class="tm-time"><input type="time" step="1" name="<?php echo $n( 'time' ); ?>" value="<?php echo esc_attr( $time_val ); ?>" aria-label="Airs at" required></div>
        <?php endif; ?>

        <div class="tm-title"><input type="text" class="row-title" name="<?php echo $n( 'title' ); ?>" value="<?php echo $v( 'title' ); ?>" placeholder="Untitled" aria-label="Title" required></div>
        <div class="tm-dur"><input type="text" class="row-duration" name="<?php echo $n( 'duration' ); ?>" value="<?php echo esc_attr( $dur_str ); ?>" placeholder="00:00:00" aria-label="Duration (HH:MM:SS)" required></div>
        <div class="tm-cat">
            <select class="row-category" name="<?php echo $n( 'category' ); ?>" aria-label="Category">
                <?php
                // A category from the library or a CSV import that isn't in this list keeps its
                // own option. Without one the browser showed "Feature" and the next save stored that.
                $cats = [ 'feature' => 'Feature', 'promo' => 'Promo', 'commercial' => 'Ad', 'broll' => 'B-roll', 'live' => 'Live' ];
                if ( (string) $cat !== '' && ! isset( $cats[ $cat ] ) ) $cats[ $cat ] = ucfirst( $cat );
                foreach ( $cats as $k => $label ) : ?>
                    <option value="<?php echo esc_attr( $k ); ?>" <?php echo (string) $cat === (string) $k ? 'selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <span class="preflight-dot" title="Pre-flight status"></span>
        <div class="tm-actions">
            <?php if ( $is_fixed ) : ?>
                <button type="button" class="button button-small copy-to-main-btn" title="Add a locked copy to the sequence">Add to sequence</button>
            <?php endif; ?>
            <?php if ( ! $is_fixed ) : // the same as dragging, for the keyboard ?>
                <button type="button" class="tm-icon move-row-btn" data-move="up" title="Move up"><span class="dashicons dashicons-arrow-up-alt2"></span><span class="screen-reader-text">Move up</span></button>
                <button type="button" class="tm-icon move-row-btn" data-move="down" title="Move down"><span class="dashicons dashicons-arrow-down-alt2"></span><span class="screen-reader-text">Move down</span></button>
            <?php endif; ?>
            <button type="button" class="tm-icon preview-asset-btn" data-url="<?php echo esc_attr( $url ?: ( $prog['vod_source'] ?? '' ) ); ?>" title="Preview video"><span class="dashicons dashicons-controls-play"></span><span class="screen-reader-text">Preview</span></button>
            <button type="button" class="tm-icon col-toggle" title="Edit details" aria-expanded="false"><span class="dashicons dashicons-edit"></span><span class="screen-reader-text">Edit details</span></button>
            <button type="button" class="tm-icon is-danger remove-program-btn" title="Remove"><span class="dashicons dashicons-trash"></span><span class="screen-reader-text">Remove</span></button>
        </div>
    </div>

    <div class="tm-editor row-expanded">
        <div class="tm-field is-wide">
            <label>Description</label>
            <input type="text" name="<?php echo $n( 'desc' ); ?>" value="<?php echo $v( 'desc' ); ?>" placeholder="Shown in the program guide">
        </div>
        <div class="tm-field is-half">
            <label>Stream URL</label>
            <div class="tm-url">
                <input type="text" class="row-url" name="<?php echo $n( 'url' ); ?>" value="<?php echo esc_attr( $url ); ?>" placeholder="https://…/playlist.m3u8">
                <button type="button" class="button verify-url-btn<?php echo ( $prog['url_status'] ?? '' ) === 'verified' ? ' status-verified' : ''; ?>">Check</button>
            </div>
            <input type="hidden" class="url-status-input" name="<?php echo $n( 'url_status' ); ?>" value="<?php echo $v( 'url_status' ); ?>">
        </div>
        <div class="tm-field is-half">
            <label>VOD source</label>
            <input type="text" class="row-vod" name="<?php echo $n( 'vod_source' ); ?>" value="<?php echo $v( 'vod_source' ); ?>" placeholder="Used when there's no stream URL">
        </div>
        <div class="tm-field">
            <label>Episode name</label>
            <input type="text" name="<?php echo $n( 'sub_title' ); ?>" value="<?php echo $v( 'sub_title' ); ?>">
        </div>
        <?php if ( $is_main ) : ?>
        <div class="tm-field is-half">
            <label>Series slot</label>
            <input type="text" name="<?php echo $n( 'series' ); ?>" value="<?php echo $v( 'series' ); ?>" list="tm-series-list" placeholder="Leave empty for a fixed video" title="Name a series from the library and this row plays its next episode every time the sequence reaches it. Title, length and stream then come from the episode.">
        </div>
        <?php endif; ?>
        <div class="tm-field is-sixth">
            <label>Season/episode</label>
            <input type="text" name="<?php echo $n( 'episode_num' ); ?>" value="<?php echo $v( 'episode_num' ); ?>" placeholder="S1E2">
        </div>
        <div class="tm-field is-sixth">
            <label>Rating</label>
            <select name="<?php echo $n( 'rating' ); ?>">
                <option value="">None</option>
                <?php
                $ratings = [ 'TV-Y', 'TV-Y7', 'TV-G', 'TV-PG', 'TV-14', 'TV-MA', 'G', 'PG', 'PG-13', 'R' ];
                if ( (string) ( $prog['rating'] ?? '' ) !== '' && ! in_array( $prog['rating'], $ratings, true ) ) $ratings[] = (string) $prog['rating'];   // keep a rating that isn't listed
                foreach ( $ratings as $r ) : ?>
                    <option value="<?php echo esc_attr( $r ); ?>" <?php echo ( $prog['rating'] ?? '' ) === $r ? 'selected' : ''; ?>><?php echo esc_html( $r ); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="tm-field is-sixth">
            <label>Year</label>
            <select name="<?php echo $n( 'date' ); ?>">
                <option value="">None</option>
                <?php
                $year_now = (int) wp_date( 'Y' ) + 2;
                $year_val = (string) ( $prog['date'] ?? '' );
                if ( $year_val !== '' && ! ( ctype_digit( $year_val ) && (int) $year_val >= 1920 && (int) $year_val <= $year_now ) ) : // keep a value that isn't a listed year ?>
                    <option value="<?php echo esc_attr( $year_val ); ?>" selected><?php echo esc_html( $year_val ); ?></option>
                <?php endif; ?>
                <?php for ( $y = $year_now; $y >= 1920; $y-- ) : ?>
                    <option value="<?php echo $y; ?>" <?php echo (string) ( $prog['date'] ?? '' ) === (string) $y ? 'selected' : ''; ?>><?php echo $y; ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div class="tm-field is-sixth">
            <label>Flags</label>
            <div class="tm-checks">
                <label><input type="checkbox" name="<?php echo $n( 'is_new' ); ?>" value="1" <?php echo ! empty( $prog['is_new'] ) ? 'checked' : ''; ?>> New</label>
                <label><input type="checkbox" name="<?php echo $n( 'is_live' ); ?>" value="1" <?php echo ! empty( $prog['is_live'] ) ? 'checked' : ''; ?>> Live</label>
            </div>
        </div>
        <div class="tm-field is-wide">
            <label>Thumbnail URL</label>
            <input type="text" name="<?php echo $n( 'icon_url' ); ?>" value="<?php echo $v( 'icon_url' ); ?>" placeholder="https://…/image.jpg">
        </div>
    </div>
</div>
        <?php
    }
}
