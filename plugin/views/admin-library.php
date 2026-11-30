<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once TELEMETRY_PLUGIN_DIR . 'views/partials/frame.php';

$cat_labels = [ 'feature' => 'Feature', 'promo' => 'Promo', 'commercial' => 'Ad', 'broll' => 'B-roll', 'live' => 'Live' ];
$tm_runs    = Telemetry_Rights::runs_used();   // runs used per asset, for the rights line under each title
$lib_url    = admin_url( 'admin.php?page=xmltv-generator&view=library' );
$first_item = $total_items ? ( $current_page - 1 ) * $items_per_page + 1 : 0;
$last_item  = min( $total_items, $current_page * $items_per_page );
$fmt_dur    = function ( $s ) { $s = intval( $s ); return sprintf( '%02d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ); };

// A column heading that sorts by it; clicking again reverses the order.
$sort_th = function ( $key, $label ) use ( $sort, $dir ) {
    $on   = $sort === $key;
    $next = ( $on && $dir === 'asc' ) ? 'desc' : 'asc';
    echo '<a class="tm-sort' . ( $on ? ' is-on' : '' ) . '" href="' . esc_url( add_query_arg( [ 'sort' => $key, 'dir' => $next, 'paged' => false, 'edit' => false ] ) ) . '" title="' . esc_attr( 'Sort by ' . strtolower( $label ) ) . '">' . esc_html( $label ) . ( $on ? ' <span aria-hidden="true">' . ( $dir === 'asc' ? '▲' : '▼' ) . '</span><span class="screen-reader-text">' . ( $dir === 'asc' ? ', sorted ascending' : ', sorted descending' ) . '</span>' : '' ) . '</a>';
};

ob_start(); ?>
    <a class="tm-btn" href="<?php echo esc_url( $export_url ); ?>"><span class="dashicons dashicons-download"></span>Export CSV</a>
<?php
telemetry_app_open( 'library', [ 'title' => 'Library', 'actions' => ob_get_clean() ] );
?>
    <div class="tm-toolbar">
        <h1>Library</h1>
        <span class="tm-muted"><?php echo esc_html( sprintf( '%d %s', count( $raw_library ), count( $raw_library ) === 1 ? 'asset' : 'assets' ) ); ?></span>
    </div>

    <div class="tm-lib">
        <div class="tm-panel">
            <div class="tm-lib-bar">
                <form method="get" role="search">
                    <input type="hidden" name="page" value="xmltv-generator">
                    <input type="hidden" name="view" value="library">
                    <label class="screen-reader-text" for="tm-lib-search">Search the library</label>
                    <input type="search" id="tm-lib-search" name="s" value="<?php echo esc_attr( $search_query ); ?>" placeholder="Search titles, descriptions, categories">
                    <button type="submit" class="tm-btn">Search</button>
                    <?php if ( $search_query !== '' ) : ?><a class="tm-btn" href="<?php echo esc_url( $lib_url ); ?>">Clear</a><?php endif; ?>
                </form>
                <?php if ( $total_items ) : ?><button type="button" class="tm-btn" id="tm-bulk-open" title="Change the category, rating, series or addresses of many assets at once">Bulk edit</button><?php endif; ?>
            </div>

            <form method="post" id="tm-lib-delete-form" action="<?php echo esc_url( remove_query_arg( 'edit' ) ); ?>">
                <?php wp_nonce_field( 'telemetry_save_library', 'telemetry_library_nonce' ); ?>
                <input type="hidden" name="library_action" value="delete_asset">
            </form>

            <?php if ( $total_items ) : ?>
            <form method="post" id="tm-lib-bulk-form" class="tm-lib-bulk" action="<?php echo esc_url( remove_query_arg( 'edit' ) ); ?>" data-total="<?php echo intval( $total_items ); ?>" hidden>
                <?php wp_nonce_field( 'telemetry_save_library', 'telemetry_library_nonce' ); ?>
                <input type="hidden" name="library_action" value="bulk_edit">
                <input type="hidden" name="bulk_search" value="<?php echo esc_attr( $search_query ); ?>">
                <strong id="tm-bulk-count">0 selected</strong>
                <label for="tm-bulk-what">With</label>
                <select name="bulk_scope" aria-label="Which assets">
                    <option value="selected">the ticked assets</option>
                    <option value="all"><?php echo esc_html( $search_query !== '' ? 'all ' . $total_items . ' that match the search' : 'all ' . $total_items . ' assets in the library' ); ?></option>
                </select>
                <select name="bulk_what" id="tm-bulk-what" onchange="var f=this.form,w=this.value;f.querySelector('.tm-bulk-value').hidden=!(w==='category'||w==='rating'||w==='series');f.querySelector('.tm-bulk-url').hidden=w!=='url';">
                    <option value="">Choose a change…</option>
                    <option value="category">Set the category to</option>
                    <option value="rating">Set the rating to</option>
                    <option value="series">Set the series to</option>
                    <option value="url">Replace text in the addresses</option>
                    <option value="delete">Delete</option>
                </select>
                <span class="tm-bulk-value" hidden><input type="text" name="bulk_value" placeholder="feature, promo, TV-PG, a show name…" aria-label="New value" list="tm-bulk-values"><datalist id="tm-bulk-values"><?php foreach ( [ 'feature', 'promo', 'commercial', 'broll', 'live', 'TV-Y', 'TV-Y7', 'TV-G', 'TV-PG', 'TV-14', 'TV-MA', 'G', 'PG', 'PG-13', 'R' ] as $bv ) echo '<option value="' . esc_attr( $bv ) . '">'; ?></datalist></span>
                <span class="tm-bulk-url" hidden><input type="text" name="bulk_find" placeholder="https://old-cdn.example.com/" aria-label="Find"> <span class="tm-muted">with</span> <input type="text" name="bulk_replace" placeholder="https://new-cdn.example.com/" aria-label="Replace with"></span>
                <button type="submit" class="tm-btn">Apply</button>
                <button type="button" class="button-link" id="tm-bulk-close">Close</button>
            </form>
            <?php endif; ?>

            <table class="tm-table">
                <thead><tr><th style="width:30px"><input type="checkbox" id="tm-lib-all" aria-label="Select every asset on this page" onclick="document.querySelectorAll('.tm-lib-pick').forEach(function(c){c.checked=this.checked;},this);"></th><th style="width:36px"><span class="screen-reader-text">Details</span></th><th><?php $sort_th( 'title', 'Title' ); ?></th><th style="width:150px"><?php $sort_th( 'series', 'Series' ); ?></th><th style="width:120px"><?php $sort_th( 'category', 'Category' ); ?></th><th class="tm-num" style="width:110px"><?php $sort_th( 'duration', 'Duration' ); ?></th><th style="width:120px"><span class="screen-reader-text">Actions</span></th></tr></thead>
                <tbody>
                    <?php if ( empty( $paged_library ) ) : ?>
                        <tr><td colspan="7" class="tm-empty"><?php echo $search_query !== '' ? 'No assets match that search.' : 'The library is empty. Add an asset or import a CSV.'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ( $paged_library as $id => $asset ) :
                        $cat = $asset['category'] ?? 'feature';
                        $did = 'tm-lib-d-' . md5( $id ); ?>
                        <tr class="tm-lib-row">
                            <td><input type="checkbox" class="tm-lib-pick" name="ids[]" value="<?php echo esc_attr( $id ); ?>" form="tm-lib-bulk-form" aria-label="<?php echo esc_attr( 'Select ' . ( $asset['title'] ?? 'Untitled' ) ); ?>"></td>
                            <td><button type="button" class="tm-icon" aria-expanded="false" aria-controls="<?php echo esc_attr( $did ); ?>" onclick="var d=document.getElementById(this.getAttribute('aria-controls'));d.hidden=!d.hidden;this.setAttribute('aria-expanded',String(!d.hidden));" title="Show details"><span class="dashicons dashicons-arrow-right-alt2"></span></button></td>
                            <td><span class="tm-lib-title"><?php echo esc_html( $asset['title'] ?? 'Untitled' ); ?></span><?php if ( ! empty( $asset['url'] ) ) : ?><span class="tm-lib-url"><?php echo esc_html( $asset['url'] ); ?></span><?php endif; ?><?php
                                if ( Telemetry_Rights::has( $asset ) ) {
                                    $rk = Telemetry_Rights::key_of( $asset );
                                    $rs = Telemetry_Rights::status( $asset, null, intval( $tm_runs[ $rk ] ?? 0 ) );
                                    echo '<span class="tm-rights is-' . esc_attr( $rs['state'] ) . '">' . esc_html( $rs['label'] ) . '</span>';
                                } ?></td>
                            <td class="tm-lib-series"><?php echo esc_html( (string) ( $asset['series'] ?? '' ) ); ?><?php if ( ( $asset['series'] ?? '' ) !== '' && ( $asset['episode_num'] ?? '' ) !== '' ) : ?> <span class="tm-muted"><?php echo esc_html( $asset['episode_num'] ); ?></span><?php endif; ?></td>
                            <td><span class="tm-cat-tag" data-cat="<?php echo esc_attr( $cat ); ?>"><?php echo esc_html( $cat_labels[ $cat ] ?? ucfirst( $cat ) ); ?></span></td>
                            <td class="tm-num tm-tc"><?php echo esc_html( $fmt_dur( $asset['duration'] ?? 0 ) ); ?></td>
                            <td class="tm-num"><a class="tm-lib-edit" href="<?php echo esc_url( add_query_arg( 'edit', rawurlencode( $id ) ) . '#tm-lib-asset-form' ); ?>">Edit</a> <button type="submit" form="tm-lib-delete-form" name="del_asset_id" value="<?php echo esc_attr( $id ); ?>" class="button-link tm-danger-link" data-confirm="<?php echo esc_attr( 'Delete "' . ( $asset['title'] ?? '' ) . '" from the library? Channels that already use it keep their copy.' ); ?>" data-confirm-ok="Delete" data-danger>Delete</button></td>
                        </tr>
                        <tr class="tm-lib-detail" id="<?php echo esc_attr( $did ); ?>" hidden>
                            <td></td><td></td>
                            <td colspan="5">
                                <div style="display:flex; gap:16px; align-items:flex-start;">
                                    <?php if ( ! empty( $asset['icon_url'] ) ) : ?><img src="<?php echo esc_url( $asset['icon_url'] ); ?>" alt=""><?php endif; ?>
                                    <dl>
                                        <dt>Description</dt><dd><?php echo ! empty( $asset['desc'] ) ? esc_html( $asset['desc'] ) : '—'; ?></dd>
                                        <dt>Stream URL</dt><dd><?php echo ! empty( $asset['url'] ) ? '<a href="' . esc_url( $asset['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $asset['url'] ) . '</a>' : '—'; ?></dd>
                                        <dt>VOD source</dt><dd><?php echo esc_html( $asset['vod_source'] ?? '' ) ?: '—'; ?></dd>
                                        <dt>Episode</dt><dd><?php echo esc_html( trim( ( $asset['sub_title'] ?? '' ) . ' ' . ( $asset['episode_num'] ?? '' ) ) ) ?: '—'; ?></dd>
                                        <dt>Rating, year</dt><dd><?php echo esc_html( trim( ( $asset['rating'] ?? '' ) . ' ' . ( $asset['date'] ?? '' ) ) ) ?: '—'; ?></dd>
                                        <dt>Flags</dt><dd><?php $f = []; if ( ! empty( $asset['is_new'] ) ) $f[] = 'New'; if ( ! empty( $asset['is_live'] ) ) $f[] = 'Live'; echo $f ? esc_html( implode( ', ', $f ) ) : '—'; ?></dd>
                                    </dl>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>


            <div class="tm-pager">
                <span class="tm-per">Show <?php foreach ( [ 15, 50, 100 ] as $pp ) : ?><a href="<?php echo esc_url( add_query_arg( [ 'per' => $pp, 'paged' => false, 'edit' => false ] ) ); ?>" <?php echo $items_per_page === $pp ? 'aria-current="true"' : ''; ?>><?php echo intval( $pp ); ?></a><?php endforeach; ?> per page</span>
                <span><?php echo $total_items ? esc_html( sprintf( 'Showing %d–%d of %d', $first_item, $last_item, $total_items ) ) : ''; ?></span>
                <?php if ( $total_pages > 1 ) : ?>
                    <span><?php echo paginate_links( [ 'base' => add_query_arg( 'paged', '%#%', remove_query_arg( [ 'paged', 'edit' ] ) ), 'format' => '', 'prev_text' => '‹', 'next_text' => '›', 'total' => $total_pages, 'current' => $current_page ] ); ?></span>
                <?php endif; ?>
            </div>
        </div>

        <aside class="tm-inspector" aria-label="Library tools">
            <section class="tm-box" id="tm-lib-verify">
                <div class="tm-box-head"><h3>Verify durations</h3></div>
                <div class="tm-box-body">
                    <p class="tm-hint" style="margin-top:0">Checks every asset's link and measures the real video length (HLS playlists and MP4 / MOV files), then updates any duration that differs.</p>
                    <button type="button" class="tm-btn is-primary" id="tm-lib-verify-btn" style="width:100%" <?php disabled( empty( $raw_library ) ); ?>><span class="dashicons dashicons-yes-alt"></span>Verify all durations</button>
                    <div id="tm-lib-verify-progress" class="tm-lib-verify-progress" role="status" aria-live="polite" hidden></div>
                    <?php if ( is_array( $verify_report ) ) :
                        $vr = $verify_report; ?>
                        <div class="tm-lib-verify-report">
                            <p class="tm-lib-verify-headline"><strong><?php echo esc_html( sprintf( '%d of %d %s verified', $vr['verified'], $vr['total'], $vr['total'] === 1 ? 'video' : 'videos' ) ); ?></strong><span class="tm-muted"><?php echo esc_html( wp_date( 'M j, g:i A', $vr['time'] ) ); ?></span></p>
                            <ul class="tm-lib-verify-counts">
                                <li class="is-ok"><span><?php echo esc_html( $vr['updated'] ); ?></span> updated to the real length</li>
                                <li class="is-ok"><span><?php echo esc_html( $vr['correct'] ); ?></span> already correct</li>
                                <?php if ( $vr['unmeasured'] ) : ?><li class="is-warn"><span><?php echo esc_html( $vr['unmeasured'] ); ?></span> reachable, but the length couldn't be read</li><?php endif; ?>
                                <?php if ( $vr['failed'] ) : ?><li class="is-bad"><span><?php echo esc_html( $vr['failed'] ); ?></span> couldn't be reached</li><?php endif; ?>
                                <?php if ( $vr['nourl'] ) : ?><li class="is-muted"><span><?php echo esc_html( $vr['nourl'] ); ?></span> have no link</li><?php endif; ?>
                            </ul>
                            <?php if ( ! empty( $vr['changes'] ) ) : ?>
                                <details><summary>Updated (<?php echo esc_html( count( $vr['changes'] ) ); ?>)</summary><ul class="tm-lib-verify-list">
                                    <?php foreach ( $vr['changes'] as $c ) : ?><li><strong><?php echo esc_html( $c['title'] ); ?></strong> <span class="tm-tc"><?php echo esc_html( $fmt_dur( $c['from'] ) . ' → ' . $fmt_dur( $c['to'] ) ); ?></span></li><?php endforeach; ?>
                                </ul></details>
                            <?php endif; ?>
                            <?php if ( ! empty( $vr['problems'] ) ) : ?>
                                <details><summary>Not verified (<?php echo esc_html( count( $vr['problems'] ) ); ?>)</summary><ul class="tm-lib-verify-list">
                                    <?php foreach ( $vr['problems'] as $c ) : ?><li><strong><?php echo esc_html( $c['title'] ); ?></strong> <span class="tm-muted"><?php echo esc_html( $c['message'] ); ?></span></li><?php endforeach; ?>
                                </ul></details>
                            <?php endif; ?>
                            <?php if ( $vr['updated'] ) : ?><p class="tm-hint" style="margin-bottom:0">Channels that already use these assets keep their own durations; run pre-flight on a channel to update its rows.</p><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php
            // One form adds an asset or edits the one opened with ?edit=<id>.
            $fa        = $edit_asset ?: [];
            $fv        = function ( $k ) use ( $fa ) { return esc_attr( (string) ( $fa[ $k ] ?? '' ) ); };
            $f_cats    = $cat_labels;
            $f_cat     = (string) ( $fa['category'] ?? 'feature' );
            if ( $f_cat !== '' && ! isset( $f_cats[ $f_cat ] ) ) $f_cats[ $f_cat ] = ucfirst( $f_cat );   // keep a category that isn't listed
            $f_ratings = [ 'TV-Y', 'TV-Y7', 'TV-G', 'TV-PG', 'TV-14', 'TV-MA', 'G', 'PG', 'PG-13', 'R' ];
            $f_rating  = (string) ( $fa['rating'] ?? '' );
            if ( $f_rating !== '' && ! in_array( $f_rating, $f_ratings, true ) ) $f_ratings[] = $f_rating;
            $list_url  = remove_query_arg( 'edit' );
            ?>
            <section class="tm-box<?php echo $edit_asset ? ' is-editing' : ''; ?>" id="tm-lib-asset-form">
                <div class="tm-box-head"><h3><?php echo $edit_asset ? 'Edit asset' : 'Add asset'; ?></h3><?php if ( $edit_asset ) : ?><a class="tm-help" href="<?php echo esc_url( $list_url ); ?>">Cancel</a><?php endif; ?></div>
                <div class="tm-box-body">
                    <form method="post" action="<?php echo esc_url( $list_url ); ?>">
                        <?php wp_nonce_field( 'telemetry_save_library', 'telemetry_library_nonce' ); ?>
                        <input type="hidden" name="library_action" value="save_asset">
                        <input type="hidden" name="asset_id" value="<?php echo esc_attr( $edit_id ); ?>">
                        <div class="tm-field"><label for="tm-a-title">Title</label><input type="text" id="tm-a-title" name="title" value="<?php echo $fv( 'title' ); ?>" required></div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-a-dur">Duration</label><input type="text" id="tm-a-dur" name="duration" class="tm-tc" value="<?php echo $edit_asset ? esc_attr( $fmt_dur( $fa['duration'] ?? 0 ) ) : ''; ?>" required placeholder="00:30:00" pattern="\s*(\d+|\d{1,3}:\d{1,2}(:\d{1,2})?)\s*" title="HH:MM:SS, MM:SS, or a number of seconds"><span class="tm-hint">HH:MM:SS, or seconds</span></div>
                            <div class="tm-field"><label for="tm-a-cat">Category</label>
                                <select id="tm-a-cat" name="category"><?php foreach ( $f_cats as $k => $label ) echo '<option value="' . esc_attr( $k ) . '"' . ( (string) $k === $f_cat ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>'; ?></select>
                            </div>
                        </div>
                        <div class="tm-field"><label for="tm-a-url">Stream URL</label><input type="url" id="tm-a-url" name="url" value="<?php echo $fv( 'url' ); ?>" placeholder="https://…/index.m3u8"><span class="tm-hint">HLS (.m3u8) is required for MediaTailor.</span></div>
                        <div class="tm-field"><label for="tm-a-vod">VOD source</label><input type="text" id="tm-a-vod" name="vod_source" value="<?php echo $fv( 'vod_source' ); ?>" placeholder="Used when there's no stream URL"></div>
                        <div class="tm-field"><label for="tm-a-series">Series</label><input type="text" id="tm-a-series" name="series" value="<?php echo $fv( 'series' ); ?>" placeholder="Show name"><span class="tm-hint">Assets with the same series name are its episodes, in season/episode order. A sequence row set to that series plays the next one each time.</span></div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-a-sub">Episode name</label><input type="text" id="tm-a-sub" name="sub_title" value="<?php echo $fv( 'sub_title' ); ?>"></div>
                            <div class="tm-field"><label for="tm-a-ep">Season/episode</label><input type="text" id="tm-a-ep" name="episode_num" value="<?php echo $fv( 'episode_num' ); ?>" placeholder="S1E2"></div>
                        </div>
                        <div class="tm-pair">
                            <div class="tm-field"><label for="tm-a-rating">Rating</label>
                                <select id="tm-a-rating" name="rating"><option value="">None</option><?php foreach ( $f_ratings as $r ) echo '<option value="' . esc_attr( $r ) . '"' . ( $r === $f_rating ? ' selected' : '' ) . '>' . esc_html( $r ) . '</option>'; ?></select>
                            </div>
                            <div class="tm-field"><label for="tm-a-year">Year</label><input type="text" id="tm-a-year" name="date" value="<?php echo $fv( 'date' ); ?>" inputmode="numeric" maxlength="10" placeholder="<?php echo esc_attr( wp_date( 'Y' ) ); ?>"></div>
                        </div>
                        <div class="tm-field"><label for="tm-a-icon">Thumbnail URL</label><input type="url" id="tm-a-icon" name="icon_url" value="<?php echo $fv( 'icon_url' ); ?>" placeholder="https://…/image.jpg"></div>
                        <div class="tm-field"><label for="tm-a-desc">Description</label><textarea id="tm-a-desc" name="desc" rows="3"><?php echo esc_textarea( (string) ( $fa['desc'] ?? '' ) ); ?></textarea></div>
                        <fieldset class="tm-fieldset">
                            <legend>Rights <span class="tm-muted">(optional)</span></legend>
                            <div class="tm-pair">
                                <div class="tm-field"><label for="tm-a-rs">May air from</label><input type="date" id="tm-a-rs" name="rights_start" value="<?php echo esc_attr( (string) ( $fa['rights_start'] ?? '' ) ); ?>"></div>
                                <div class="tm-field"><label for="tm-a-re">Through</label><input type="date" id="tm-a-re" name="rights_end" value="<?php echo esc_attr( (string) ( $fa['rights_end'] ?? '' ) ); ?>"></div>
                            </div>
                            <div class="tm-field"><label for="tm-a-rr">Runs allowed</label><input type="number" id="tm-a-rr" name="rights_runs" min="0" max="100000" step="1" value="<?php echo intval( $fa['rights_runs'] ?? 0 ) ?: ''; ?>" placeholder="No limit">
                                <span class="tm-hint">Telemetry warns when this asset is scheduled outside these dates or more often than allowed. It doesn't stop you. Runs are counted from the As-run record plus what is still scheduled.</span></div>
                        </fieldset>
                        <div class="tm-field" style="display:flex; gap:16px;">
                            <label style="display:inline-flex;gap:5px;align-items:center;color:var(--tm-ink);font-size:13px"><input type="checkbox" name="is_new" value="1" <?php checked( ! empty( $fa['is_new'] ) ); ?>> New</label>
                            <label style="display:inline-flex;gap:5px;align-items:center;color:var(--tm-ink);font-size:13px"><input type="checkbox" name="is_live" value="1" <?php checked( ! empty( $fa['is_live'] ) ); ?>> Live</label>
                        </div>
                        <button type="submit" class="tm-btn is-primary" style="width:100%"><?php echo $edit_asset ? 'Save changes' : 'Add to library'; ?></button>
                        <?php if ( $edit_asset ) : ?><p class="tm-hint" style="margin:8px 0 0">Channels and custom days that already use this asset keep their own copy; this changes the library only.</p><?php endif; ?>
                    </form>
                </div>
            </section>

            <section class="tm-box" id="tm-paste">
                <div class="tm-box-head" style="cursor:default"><h3>Paste video links</h3></div>
                <div class="tm-box-body">
                    <form method="post" action="<?php echo esc_url( $lib_url ); ?>">
                        <?php wp_nonce_field( Telemetry_Easy::NONCE, 'telemetry_easy_nonce' ); ?>
                        <div class="tm-field"><label for="tm-paste-links">One link per line</label><textarea id="tm-paste-links" name="links" rows="5" placeholder="https://cdn.example.com/show/index.m3u8&#10;My Title | https://cdn.example.com/other.m3u8" required></textarea>
                            <span class="tm-hint">Telemetry measures each video's length and names it from its link. Put <em>Title |</em> in front of a link to name it yourself. Up to <?php echo intval( Telemetry_Easy::PASTE_MAX ); ?> at a time.</span></div>
                        <div class="tm-field"><label for="tm-paste-cat">Add them as</label><select id="tm-paste-cat" name="links_category"><?php foreach ( $cat_labels as $ck => $cl ) : ?><option value="<?php echo esc_attr( $ck ); ?>"><?php echo esc_html( $cl ); ?></option><?php endforeach; ?></select></div>
                        <button type="submit" name="telemetry_paste_links" value="1" class="tm-btn is-primary" style="width:100%">Add these videos</button>
                    </form>
                </div>
            </section>
            <section class="tm-box">
                <div class="tm-box-head"><h3>Import from CSV</h3></div>
                <div class="tm-box-body">
                    <form method="post" enctype="multipart/form-data">
                        <?php wp_nonce_field( 'telemetry_save_library', 'telemetry_library_nonce' ); ?>
                        <input type="hidden" name="library_action" value="import_csv">
                        <div class="tm-field"><label for="tm-csv">CSV file</label><input type="file" id="tm-csv" name="telemetry_csv_file" accept=".csv" required><span class="tm-hint">Columns: Title, Duration (seconds or HH:MM:SS), Category, URL, Description. Optional after those, as in the export: VOD source, Episode name, Season/episode, Rating, Year, Thumbnail URL, New, Live, Series. The first row is treated as a header.</span></div>
                        <button type="submit" class="tm-btn">Import</button>
                    </form>
                </div>
            </section>

            <section class="tm-box">
                <div class="tm-box-head"><h3>Danger zone</h3></div>
                <div class="tm-box-body">
                    <form method="post">
                        <?php wp_nonce_field( 'telemetry_save_library', 'telemetry_library_nonce' ); ?>
                        <input type="hidden" name="library_action" value="wipe_library">
                        <p class="tm-hint" style="margin:0 0 10px">Removes every asset from the library. Items already added to channels stay in their lists.</p>
                        <button type="submit" class="button-link tm-danger-link" data-confirm="Delete every asset in the library? This can't be undone. Channels keep the items already in their lists." data-confirm-ok="Empty the library" data-danger><span class="dashicons dashicons-trash"></span>Empty the library</button>
                    </form>
                </div>
            </section>
        </aside>
    </div>
<?php telemetry_app_close(); ?>
