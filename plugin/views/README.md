# views — admin page templates

## Overview

PHP templates for the Telemetry admin screens. They are required by `Telemetry_Admin`
in `../includes/class-telemetry-admin.php`, which loads channels, builds schedules and
handles saves. The views only render what they're given: none of them queries the
database, builds a schedule or saves.

## Interface

- partials: [./partials/README.md](./partials/README.md). The app frame, the on-air readout and the schedule row.

### `admin-welcome.php` — first run

- Shown instead of the workspace when no channels exist. It expects `$base_url` [admin-welcome.php:telemetry_new_channel]
- It renders a POST form: nonce `xmltv_page_action` in field `xmltv_nonce`, input `new_channel_name`, submit `telemetry_new_channel` [admin-welcome.php:telemetry_new_channel]

### `admin-workspace.php` (view `workspace`, the default)

It expects these variables from `Telemetry_Admin::render_workspace_view` [admin-workspace.php:telemetry_app_open]:

- Channel settings: `$channels`, `$active_ch_key`, `$base_url`, `$channel_name`, `$channel_id`, `$start_date`, `$selected_start_time`, `$days`, `$block_duration_hours`, `$broll_enable`, `$interstitials_enable`, `$promo_interval`, `$commercial_interval`.
- The four lists: `$programs`, `$broll_programs`, `$interstitial_programs`, `$fixed_programs`.
- Feed links (each carries the channel token): `$xmltv_url`, `$csv_url`, `$m3u8_url`, `$human_url`, `$mt_url`, `$mt_json_url`, `$mt_feed_url`.
- Built schedules: `$onair` (from `Telemetry_Scheduler::on_air`), `$mt_settings`, `$mt_plan`, and `$guide_from`/`$guide_until` (from `Telemetry_Scheduler::guide_window`).
- Presets: `$saved_presets`.

What it renders:

- One POST form, `#xmltv-settings-form` [admin-workspace.php:xmltv-settings-form]:
  - Nonce `xmltv_page_action` in field `xmltv_nonce`.
  - Channel fields: `xmltv_start_date`, `xmltv_start_time` (half-hour steps), `xmltv_block_duration_hours` (0.5–168), `xmltv_days` (*Days in guide*, 1–366), `xmltv_broll_enable`, `xmltv_interstitials_enable`, `xmltv_promo_interval`, `xmltv_commercial_interval`, `xmltv_channel_name`, `xmltv_channel_id`.
  - MediaTailor fields: `mt[channel_name|region|tier|slate_url|manifest_window|max_programs|horizon_hours|ad_markup]`.
  - Preset fields: `xmltv_preset_name`, `xmltv_preset_select`.
- Submit buttons: `xmltv_save_settings`, `telemetry_delete_channel` (only when there is more than one channel), `telemetry_mt_new_link` (labelled "Create new links"), `xmltv_save_preset`, `xmltv_load_preset`, `xmltv_delete_preset` [admin-workspace.php:xmltv_save_settings]
- A row `<template id="tm-row-template-{main|interstitial|broll|fixed}">` for each list, plus the rendered rows [admin-workspace.php:tm-row-template]
- The sequence toolbar has `#auto-pad-btn` (labelled "Fill to the hour") and `#clear-program-btn` [admin-workspace.php:$lists]
- A **Customize a day** link to the Day editor for this channel, in the screen heading [admin-workspace.php:tm-sched-head]
- An export menu linking to the six feed URLs, with a note that the links contain the channel's secret [admin-workspace.php:tm-popover]
- Copyable shell commands, one to run now and one crontab line. They download `$mt_feed_url`, shell-quoted, to `<file>.new`, rename it into place, and run the MediaTailor script with `--prune`. Next to them are notes on the token and the script's trust boundary [admin-workspace.php:$mt_cron]
- The DOM ids that `../assets/js` relies on: the list containers, `#block-status`, `#schedule-warnings`, the pre-flight and video modals, `#test-playlist-btn[data-m3u8-file]` (the M3U8 feed URL), and the library selects [admin-workspace.php:id=]

### `admin-day.php` (view `day`, the Day editor)

- Expects `$channels`, `$active_ch_key`, `$channel`, `$base_url`, `$tz_obj`, `$date`, `$today`, `$day_start`, `$prev_day`, `$next_day`, `$has_custom`, `$custom_dates` (upcoming dates with a layout), `$before_start`, `$ctx` (from `Telemetry_Scheduler::day_context`) and `$day_data` from `Telemetry_Admin::render_day_view` [admin-day.php:$day_data]
- Top bar: `#tm-day-state` (status), `#telemetry-preflight-btn` (Pre-flight), the Export menu `details#tm-day-export` ("this day only" links from `$day_feeds`, a `.tm-menu-note` when `$in_guide` is false, the channel feeds and MediaTailor files from `$feeds`, and `#tm-day-export-note`), `#tm-day-revert` (named `telemetry_day_revert`, only on a custom day) and `#tm-day-save` (named `telemetry_day_save`), both submitting `#tm-day-form` through the `form` attribute. Pre-flight and Save aren't shown for a date before the channel starts [admin-day.php:$actions]
- The pre-flight window: `#telemetry-preflight-modal` > `#telemetry-preflight-content`, the same ids as the workspace, filled by `../assets/js/telemetry-preflight.js` [admin-day.php:telemetry-preflight-modal]
- `#tm-day-form`: POST to the same channel and date, nonce `telemetry_day_save` in field `telemetry_day_nonce`, `telemetry_day_date`, and the hidden `#tm-day-payload` (`telemetry_day_payload`) that the script fills [admin-day.php:tm-day-form]
- A GET day navigator (`channel`, `date`, with `min` = the channel's start date) and links to the upcoming custom days [admin-day.php:tm-daynav]
- The timeline: `#tm-day-head`, `#tm-day-scroll` > `#tm-day-canvas` > `#tm-day-gutter`, `#tm-day-ref` (the regular schedule, for reference) and `#tm-day-track` (`role="list"`); tools `#tm-day-copy`, `#tm-day-autofill`, `#tm-day-clear-fill`, `#tm-day-clear`; view controls `.tm-day-zoom [data-zoom]`, `#tm-day-snap`, `#tm-day-ref-toggle`; `#tm-day-summary` and `#tm-day-notes` [admin-day.php:tm-day-main]
- The right column: the inspector `#tm-day-inspector` (`#tm-insp-name`, `#tm-insp-start`, `#tm-insp-dur`, `#tm-insp-url`, `#tm-insp-cat`, `#tm-insp-info`, `#tm-insp-snap`, `#tm-insp-remove`, `#tm-insp-close`) and the finder (`#tm-day-insert`, the `.tm-finder-src [data-src]` tabs `library|programs|interstitials|broll|fixed`, `#tm-finder-q`, `#tm-finder-list`, `#tm-finder-more`, `#tm-finder-status`) [admin-day.php:tm-day-side]
- `#tm-day-data`: `$day_data` as JSON, printed with `wp_json_encode` and the `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT` flags so text can't close the `<script>` element [admin-day.php:tm-day-data]
- For a date before the channel starts, only a message with links is shown: no form, no script data [admin-day.php:$before_start]

### `admin-grid.php` (view `grid`)

- Expects `$channels`, `$schedules` (keyed by channel, each from `build_window` for the visible window), `$custom_day` (keyed by channel: does the date have a custom day), `$tz_obj`, `$day_start`, `$active_date`, `$windows`, `$active_slot`, `$win_start` and `$win_end` from `Telemetry_Admin::render_grid_view` [admin-grid.php:$schedules]
- Layout: like the Day editor. Time runs down the page to scale, with one lane per channel, hour lines and guides at :15, :30 and :45; it reuses the Day editor's `tm-day-*` / `tm-d*` styles. It opens scrolled to an hour before now (or just above the first program) [admin-grid.php:tm-gridv]
- A GET day navigator reads `epg_date`, `slot` (`all`, `0-4`, … `20-24`) and `zoom` (pixels per minute: 1.5, 3, 6 or 12; passed in as `$zoom`). The controller parses all three [admin-grid.php:tm-daynav]
- Each channel's header links to that date in the Day editor ("Customize this day", or a *Custom day* badge and "Edit") [admin-grid.php:tm-day-link]

### `admin-library.php` (view `library`)

- Expects `$raw_library`, `$paged_library`, `$search_query`, `$total_items`, `$current_page`, `$items_per_page`, `$total_pages`, `$export_url` (nonced) and `$verify_report` (the last run, or null) [admin-library.php:telemetry_app_open]
- The right-hand column starts with the **Verify durations** box [admin-library.php:tm-lib-verify]:
  - the `#tm-lib-verify-btn` button;
  - a `#tm-lib-verify-progress` status line;
  - the last report: counts, plus collapsible "Updated" and "Not verified" lists.
- POST forms, each with nonce `telemetry_save_library` in field `telemetry_library_nonce`, posting `library_action` = `delete_asset`, `save_asset`, `import_csv` (file field `telemetry_csv_file`) or `wipe_library` [admin-library.php:library_action]

### `admin-manual.php` (view `manual`)

- The static help screen. Sections: whats-new, start, how, schedule, library, grid, day, preflight, feeds (titled Exports), mediatailor, continuous, trouble, glossary [admin-manual.php:$sections]
- No element may have the id `exports` (or another name a script checks for, such as `module` or `define`): an id becomes a `window` property, and WordPress's hoverIntent script then mistakes the page for a CommonJS module and throws [admin-manual.php:$sections]

## Invariants

- Each view exits when loaded without WordPress (the `ABSPATH` guard) [admin-workspace.php:ABSPATH]
- Views do no capability checks of their own. `Telemetry_Admin::render_main_page()` checks `manage_options` before including any of them [../includes/class-telemetry-admin.php:Telemetry_Admin::render_main_page]
- Dynamic output is escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea` or `esc_js` [admin-workspace.php:esc_*] [admin-library.php:esc_js]. These are the exceptions:
  - static markup (`$l['extra']`);
  - integer counts;
  - `paginate_links()`;
  - the `actions` buffer, whose dynamic parts are escaped inside it.
- Empty states [admin-grid.php:empty( $channels )] [admin-library.php:empty( $paged_library )]:
  - The workspace and the Day editor aren't shown with zero channels; `admin-welcome.php` is shown instead.
  - The grid shows "There are no channels yet."
  - A date before a channel's start shows "Nothing scheduled yet".
  - The library shows an empty or no-match message.

## Side Effects

- None of their own: no database, option or schedule calls. Output depends on the current time and the site timezone (the now line, displayed times) [admin-grid.php:time()]
- The browser loads library `icon_url` images from whatever host each one names [admin-library.php:icon_url]

## Verification

- No automated tests. Open each view under Telemetry in wp-admin.
