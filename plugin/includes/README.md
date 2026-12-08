# includes — Telemetry engine and WordPress glue

## Overview

The PHP classes behind the Telemetry plugin:

- `Telemetry_Core` wires the WordPress hooks.
- `Telemetry_Scheduler` is the single scheduling engine, and the only code that reads channels from the database.
- `Telemetry_Export` serves the feeds and checks feed access.
- `Telemetry_MediaTailor` turns a schedule into an AWS Elemental MediaTailor plan, plus a bash script for the AWS CLI.
- `Telemetry_Preflight` checks that stream URLs play.
- `Telemetry_Admin` is the controller for the admin screens: it loads data, builds schedules, hands both to the views and handles the form saves.

## Interface

### Loading and hooks

- `class-telemetry-core.php` require_once's the scheduler, preflight, mediatailor, admin and export classes [class-telemetry-core.php:require_once]
- `Telemetry_Core::init()` registers these hooks [class-telemetry-core.php:Telemetry_Core::init]:

| Hook | Callback | Access |
|---|---|---|
| `admin_menu` | `Telemetry_Admin::register_menus` | — |
| `admin_enqueue_scripts` | `Telemetry_Admin::enqueue_assets` | — |
| `admin_body_class` | `Telemetry_Admin::body_class` | Telemetry screens only |
| `wp_ajax_telemetry_set_theme` | `Telemetry_Admin::handle_set_theme` | logged in, nonce + `manage_options` |
| `wp_ajax_telemetry_probe_url` | `Telemetry_Core::handle_url_probe` | logged in, nonce + `manage_options` |
| `wp_ajax_telemetry_preview_schedule` | `Telemetry_Admin::handle_schedule_preview` | logged in, nonce + `manage_options` |
| `wp_ajax_telemetry_library_search` | `Telemetry_Admin::handle_library_search` | logged in, nonce + `manage_options` |
| `wp_ajax_telemetry_library_verify_targets`, `wp_ajax_telemetry_library_verify_apply` | `Telemetry_Admin::handle_library_verify_*` | logged in, nonce + `manage_options` |
| `wp_ajax_telemetry_day_autofill` | `Telemetry_Admin::handle_day_autofill` | logged in, nonce + `manage_options` |

- `Telemetry_Export::__construct()` registers these hooks [class-telemetry-export.php:Telemetry_Export::__construct]:

| Hook | Callback | Access |
|---|---|---|
| `wp_ajax_telemetry_export` and `wp_ajax_nopriv_telemetry_export` | `handle_export` | channel token, or a logged-in admin |
| `admin_post_export_library_csv` | `export_library_csv` | nonce `telemetry_export_library` + `manage_options` |

### Admin controller — `Telemetry_Admin`

- One menu page, slug `xmltv-generator`, capability `Telemetry_Admin::CAP` (`manage_options`) [class-telemetry-admin.php:Telemetry_Admin::register_menus]
- `render_main_page()` checks the capability, then routes on `$_GET['view']` [class-telemetry-admin.php:Telemetry_Admin::render_main_page]:
  - `grid` → `render_grid_view()`
  - `library` → `process_library_saves()`, then `render_library_view()`
  - `manual` → the help page
  - `day` → `process_day_saves()`, then `render_day_view()` (the Day editor)
  - anything else → `process_workspace_saves()`, then `render_workspace_view()`. With no channels, this shows `views/admin-welcome.php`.
- `enqueue_assets()` runs only on `toplevel_page_xmltv-generator` [class-telemetry-admin.php:Telemetry_Admin::enqueue_assets]. It loads:
  - the bundled select2 and hls.js from `assets/vendor/`;
  - `assets/css/telemetry-admin.css`, `assets/js/telemetry-engine.js` and `assets/js/telemetry-preflight.js`;
  - `telemetryData` = `{ajaxUrl, probeNonce, previewNonce, libraryNonce, verifyNonce}`. The library is no longer embedded in the page.
  - On `view=day` only: `assets/js/telemetry-day.js` with `telemetryDay` = `{ajaxUrl, libraryNonce, dayNonce}`.
  - On every Telemetry screen: `assets/js/telemetry-theme.js` with `telemetryTheme` = `{ajaxUrl, nonce}`.
- Color theme [class-telemetry-admin.php:Telemetry_Admin::theme_pref]:
  - `theme_pref($user_id = 0)` returns `light`, `dark` or `system` (the default, when the user meta `telemetry_theme` is empty or unknown).
  - `body_class()` (filter `admin_body_class`) adds `tm-theme-<pref>` on the screen `Telemetry_Admin::SCREEN_ID` (`toplevel_page_xmltv-generator`) only.
  - AJAX `telemetry_set_theme` (nonce `telemetry_theme`, request `theme`): saves `light` or `dark` as user meta, and deletes it for `system`. Anything else is a 400.
- Workspace POST actions use nonce `xmltv_page_action` in field `xmltv_nonce`, plus the capability check [class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]:
  - `telemetry_new_channel`: works with zero channels.
  - `telemetry_delete_channel`: a POST, refused for the last remaining channel.
  - `xmltv_save_preset`, `xmltv_load_preset`, `xmltv_delete_preset`.
  - `telemetry_mt_new_link`: rotates the channel's feed token.
  - `xmltv_save_settings`: program lists come from the JSON field `telemetry_json_payload`, falling back to the `xmltv_*_programs[]` arrays. MediaTailor settings come from `mt[]`.
- Library POST actions use nonce `telemetry_save_library` in field `telemetry_library_nonce`: `save_asset`, `delete_asset`, `wipe_library` and `import_csv`. The CSV columns are title, duration, category, url and desc, with a header row [class-telemetry-admin.php:Telemetry_Admin::process_library_saves]
- Library **Verify all durations**: nonce `telemetry_library_verify`, plus the capability check [class-telemetry-admin.php:Telemetry_Admin::handle_library_verify_apply]:
  - AJAX `telemetry_library_verify_targets` returns `[{id, title, url, duration}]`. The url is the asset's `url`, else its `vod_source`, if it is http(s).
  - The browser then measures each distinct url through `telemetry_probe_url`.
  - AJAX `telemetry_library_verify_apply` takes `results` (JSON `[{id, url, status, media, message}]`). It writes every measured length that differs in **one** update of `xmltv_program_library`, so parallel checks can't overwrite each other. It skips an asset whose link changed while the check ran.
  - The report `{time, total, verified, updated, correct, unmeasured, failed, nourl, changes[], problems[]}` is saved in option `telemetry_library_verify_report`, keeping at most 200 changes and 200 problems.
- AJAX `telemetry_library_search` [class-telemetry-admin.php:Telemetry_Admin::handle_library_search]:
  - Request: `nonce`, `q`, `page`.
  - Response: `{results: [{id, item}], more}`, 25 per page, matched on title.
- AJAX `telemetry_preview_schedule` [class-telemetry-admin.php:Telemetry_Admin::handle_schedule_preview]:
  - Request: `nonce` and a JSON `payload` with `settings`, `programs`, `broll` and `interstitials`.
  - Builds the first block from the unsaved edits.
  - Returns `anchor_secs`, `target_secs`, `run_secs`, `fill`, `rows`, `events[]` and `warnings`.
- Day editor (`view=day`, query args `channel` and `date`) [class-telemetry-admin.php:Telemetry_Admin::render_day_view]:
  - `render_day_view()` also passes the Export menu's links: `$feeds` (the channel's six feed links), `$day_feeds` (`csv`, `human` and `xmltv` for this date), `$in_guide` (whether the date is inside `guide_window()`), `$guide_from` and `$guide_until`.
  - `render_day_view()` builds the page data from `Telemetry_Scheduler::day_context()` and the saved day, and hands it to `views/admin-day.php` as `$day_data`, which the view prints as JSON in `#tm-day-data`. Fields: `channel`, `date`, `dayLen`, `tail`, `now`, `hasCustom`, `items`, `carry`, `regular` (events as offsets from midnight, with `fill` set on engine breaks and B-roll), `floor` (channel start, as an offset), `beforeStart`, `nextCustom`, `marks` (hour labels), `offsets` (UTC offset changes), `policy`, `lists` (the channel's four lists) and `maxItems`.
  - POST saves use nonce `telemetry_day_save` in field `telemetry_day_nonce`, plus the capability check, with `telemetry_day_date` [class-telemetry-admin.php:Telemetry_Admin::process_day_saves]:
    - `telemetry_day_save` with the JSON field `telemetry_day_payload`: the items go through `normalize_day_items()` and are written as one row (update, else insert). Refused for a date before the channel starts.
    - `telemetry_day_revert`: deletes the row, so the date follows the regular schedule again.
  - AJAX `telemetry_day_autofill` (nonce `telemetry_day_ajax`): request `channel`, `date`, `items` (JSON). It loads the saved channel, works out the carry-in and the channel start itself, and returns `Telemetry_Scheduler::autofill_day()` [class-telemetry-admin.php:Telemetry_Admin::handle_day_autofill]
- `render_grid_view()` also passes `$custom_day[channel_key]` (does the shown date have a custom day) [class-telemetry-admin.php:Telemetry_Admin::render_grid_view]
- `insert_list_to_db($key, $type, $items)` is public static. It returns false as soon as an insert fails. The upgrade migration also uses it [class-telemetry-admin.php:Telemetry_Admin::insert_list_to_db]

### Feeds — `Telemetry_Export`

- `feed_url($key, $type, $date = null)` is the permanent link: `admin-ajax.php?action=telemetry_export&type=…&channel=…&token=…`, plus `&date=Y-m-d` for a guide type when `$date` is given [class-telemetry-export.php:Telemetry_Export::feed_url]
- `handle_export()` reads `channel`, `type` and `token` from `$_GET` [class-telemetry-export.php:Telemetry_Export::handle_export]. Types:
  - `GUIDE_TYPES`: `xmltv` (inline), `m3u8` (inline), `csv` (attachment, UTC times) and `human` (an HTML page). They cover `guide_window()`, or with `date` (a real `Y-m-d` from 2000 to 2100, else 400) that date's `day_bounds()`; the file names get `-<date>` and the printable page shows the date.
  - `MT_TYPES`: `mediatailor` (a bash script) and `mediatailor-json` (the plan).
  - Any other type returns 400.
- `build_m3u8(array $events)` skips gaps and URL-less events, and strips line breaks from titles and URLs [class-telemetry-export.php:Telemetry_Export::build_m3u8]
- `csv_cell($v)` prefixes values that start with `= + - @`, a tab or a carriage return with `'`, so spreadsheet apps don't run them as formulas [class-telemetry-export.php:Telemetry_Export::csv_cell]
- AJAX `telemetry_probe_url` [class-telemetry-core.php:Telemetry_Core::handle_url_probe]:
  - Request: POST `nonce`, `url`, `expected`.
  - Returns `Telemetry_Preflight::probe()`.

### Scheduling engine — `Telemetry_Scheduler`

- Constants: `KIND_PROGRAM`, `KIND_INTERSTITIAL`, `KIND_BROLL`, `KIND_GAP`; `MIN_BLOCK_SECS` = 1800; `MAX_EVENTS` = 200000 [class-telemetry-scheduler.php:Telemetry_Scheduler]
- Loaders. These are the only database readers for channels [class-telemetry-scheduler.php:Telemetry_Scheduler::load_channels]:
  - `load_channels()` returns every channel keyed by `channel_key`, in two queries.
  - `load_channel($key)` returns one channel, or null.
  - Both go through `channel_from_rows()` and `row_to_item()`.
- `build(array $channel, array $opts = [])` [class-telemetry-scheduler.php:Telemetry_Scheduler::build]:
  - Options: `tz`, `max_blocks`, `window_start`/`window_end`, and the rolling-mode options `from`, `until` and `resume`.
  - Returns `{events, warnings, start_ts, end_ts, first_block, checkpoint}`.
- `build_window($channel, $from, $until, $opts = [])` is the rolling window that every live output uses [class-telemetry-scheduler.php:Telemetry_Scheduler::build_window]:
  - It reads the custom days from `DAY_LOOKBACK` (2) days before `$from` to `$until`. If there are any, it builds from the start of the earliest one, splices each in with `splice_day()`, then keeps the events that overlap `[$from, $until)`.
  - It keeps one transient per channel, `telemetry_ckpt_<md5('k|'.key)>`, holding `{sig, list}` with up to `MAX_CHECKPOINTS` (8) checkpoints, nearest to today first.
  - It resumes from the latest checkpoint at or before where it builds from.
  - It adds the build's own checkpoint afterwards.
  - A different signature (the channel was edited) replaces the list.
- `forget_checkpoints($key)` deletes that transient. It is used when a channel is deleted [class-telemetry-scheduler.php:Telemetry_Scheduler::forget_checkpoints]
- `signature($channel, $tz)` hashes everything that shapes the timeline. A checkpoint is reused only while it matches [class-telemetry-scheduler.php:Telemetry_Scheduler::signature]
- `guide_window($channel, $now)` returns `[start of today in site time, + days]`. For a channel that hasn't started yet, the end is `start date + days` [class-telemetry-scheduler.php:Telemetry_Scheduler::guide_window]
- A start date before `MIN_YEAR` (2000) is treated as missing: today is used, with a warning [class-telemetry-scheduler.php:Telemetry_Scheduler::build]
- `on_air($channel, $now)` returns `{state: before|on|after, now, next, starts}` [class-telemetry-scheduler.php:Telemetry_Scheduler::on_air]
- `normalize_input($raw, $has_time = false)` turns workspace rows into items [class-telemetry-scheduler.php:Telemetry_Scheduler::normalize_input]
- Time helpers: `parse_duration()`, `parse_clock()`, `wall_add()`, `site_timezone()` and `fmt()` [class-telemetry-scheduler.php:Telemetry_Scheduler::wall_add]
- Events carry `full_duration`, the item's own length before any cut [class-telemetry-scheduler.php:Telemetry_Scheduler::push]
- Custom days [class-telemetry-scheduler.php:Telemetry_Scheduler::splice_day]:
  - A custom-day item is a normal item plus `start` (seconds after the date's midnight, elapsed, so 23- and 25-hour days work), `src_dur` (the video's own length) and `fill` (`'1'` when Autofill added it).
  - Readers: `custom_days($channel, $from_date, $to_date)` uses the channel's own `custom_days` array when it has one (tests, `day_context()`), otherwise `load_custom_days()`. `load_custom_days()` and `custom_day_dates()` are the only readers of `{prefix}telemetry_days`; they suppress database errors, because a feed can run before the upgrade creates the table.
  - Helpers: `day_bounds($date)` = `[midnight, next midnight]`, `local_date()`, `shift_date()`, `kind_for_category()` (`broll` → B-roll, `commercial`/`promo` → interstitial, else program).
  - `normalize_day_items($raw, $day_len)` returns `[items sorted by start, dropped]`: `normalize_input()`'s cleaning, a start in `[0, day_len)`, at most `MAX_DAY_ITEMS` (2000).
  - `day_layout($items, $d0, $day_len)` positions items and applies the cut rule.
  - `splice_day($events, $date, $items, $channel, $tz, $floor)` replaces one date in a contiguous event list. Custom-day events have `custom_day` = the date, `day_index`, and `block` = -1.
  - `day_context($channel, $date)` returns `{d0, dend, day_len, carry, carry_end, events, start_ts}` for the Day editor: the event still playing at midnight (earlier custom days applied) and the regular events to 12 hours past the day (this day's and later layouts ignored).
  - `autofill_day($channel, $items, $day_len, $carry_end)` returns `{items, breaks, broll, broll_secs, empty_secs, notes}`.

### MediaTailor — `Telemetry_MediaTailor`

- Settings are stored per channel in option `telemetry_mediatailor` [class-telemetry-mediatailor.php:Telemetry_MediaTailor::sanitize]:
  - `defaults()`, `get_settings()`, `save_settings()` and `sanitize()` read and write them.
  - The keys are `channel_name`, `region`, `tier`, `slate_url`, `manifest_window`, `ad_markup`, `max_programs` (at most `MAX_PROGRAMS` = 2000) and `horizon_hours`.
- `get_token($key, $regenerate = false)` and `token_matches($key, $token)` manage the channel's feed token in option `telemetry_mediatailor_tokens`. The option name is kept from older versions, so existing MediaTailor links keep working [class-telemetry-mediatailor.php:Telemetry_MediaTailor::get_token]
- `build_plan(array $channel, array $settings, $now = null)` returns `{source_locations, vod_sources, channel, programs[], errors, warnings, skipped, window}` [class-telemetry-mediatailor.php:Telemetry_MediaTailor::build_plan]
- `render_script($plan)` returns the bash script and `render_json($plan)` returns the plan as JSON. Script flags: `--dry-run`, `--prune`, `--start`. State is kept in `.telemetry-<channel>-programs`, and the lock in `.telemetry-<channel>-programs.lock` [class-telemetry-mediatailor.php:Telemetry_MediaTailor::render_script]
- `item_url()`, `is_hls()` and `name()` are public helpers [class-telemetry-mediatailor.php:Telemetry_MediaTailor::name]

### Publish to an endpoint — `Telemetry_Publish`

- Optional, and off for a channel until an address is saved. Settings are stored per channel in option `telemetry_publish` as `{endpoint, key}`, apart from `telemetry_mediatailor`, because those settings are written into the plan, the script and the channel backup [class-telemetry-publish.php:Telemetry_Publish::save_settings]:
  - `get_settings()`, `save_settings()` (returns a note for the user, or `''`), `forget()` and `status()`. `status()` is what the views get: `{endpoint, host, has_key, ready}`, never the key.
  - `clean_endpoint()` accepts `https://` only (`http://` for `127.0.0.1`, `localhost` and `[::1]`), refuses a login in the address, and removes a trailing slash, query and `/v1/schedule`. It returns `''` for empty and `null` for unusable.
  - `clean_key()` keeps visible ASCII, at most `KEY_MAX` (512).
  - An empty key keeps the saved one. An empty address forgets the key. A different host with no key typed forgets the key.
- `send($channel_key, $dry_run, $now = null, $http = null)` loads the saved channel and calls `send_channel()`, which builds the plan with `Telemetry_MediaTailor::build_plan()` and makes one request [class-telemetry-publish.php:Telemetry_Publish::send_channel]:
  - `POST <endpoint>/v1/schedule`, headers `x-telemetry-key` and `content-type: application/json`, body `{plan, channel, dry_run, block_hours}` where `channel` is the MediaTailor `channel_name`.
  - Timeout `TIMEOUT` (40 s), `redirection` 0.
  - A plan with errors is not sent.
  - Returns `{ok, code, dry_run, title, lines[], errors[], more, channel, programs}`. A real publish (not a check) is written to the activity log, with the host and never the key.
- `interpret($response, $dry_run)` turns the answer or a `WP_Error` into that result; `summary_lines()` and `warning_lines()` word the optional `summary` and `rows[].warnings`. Text from the endpoint is stripped of tags and cut to `TEXT_MAX` (300) [class-telemetry-publish.php:Telemetry_Publish::interpret]
- AJAX `telemetry_publish_send` (nonce `Telemetry_Easy::NONCE`, plus the capability check): request `channel`, `dry_run` (anything but `0` is a check). Returns the result above [class-telemetry-publish.php:Telemetry_Publish::handle_ajax]
- `Telemetry_Easy::publish_info()` adds `send` = `{host, ready, channel, settings}` when an address is saved and the channel uses MediaTailor, else `null`; the Publish window shows Check and Publish from it [class-telemetry-easy.php:Telemetry_Easy::publish_info]
- The request contract is in `docs/MediaTailor-Guide.md`, section 12. Tests: `tests/publish-test.php`.

### Stream checks — `Telemetry_Preflight`

- `probe($url, $expected_secs = 0)` returns `{status: ok|warn|error, message, code, media_duration, kind}` [class-telemetry-preflight.php:Telemetry_Preflight::probe]:
  - HLS: the sum of the segment lengths (for a master playlist, every rendition is measured and the shortest is used, because MediaTailor plays the shortest one).
  - MP4 / MOV: the length from the `moov` > `mvhd` box.
  - Other files: `media_duration` is null.
- `mp4_duration($url, $first_response)` walks the top-level boxes using their sizes [class-telemetry-preflight.php:Telemetry_Preflight::mp4_duration]:
  - It reads only what it needs, with ranged GETs of up to `CHUNK` (64 KiB) and at most `MAX_HOPS` (12).
  - It handles mvhd versions 0 and 1 and 64-bit box sizes.
  - It returns whole seconds, or null. When it returns null, `Telemetry_Preflight::$mp4_why` says why: `format`, `range`, `fragment` or `corrupt`.
- `resolve($base, $rel)` turns a relative playlist URL into an absolute one [class-telemetry-preflight.php:Telemetry_Preflight::resolve]

## Invariants

### Access control

- **Feed access.** `handle_export` serves the request only if one of these holds [class-telemetry-export.php:Telemetry_Export::handle_export]:
  - `token_matches(channel, token)`, which uses `hash_equals`;
  - the user can `manage_options`.

  Otherwise it returns 403. Nonces are not accepted for feeds.
- Every admin handler checks `current_user_can( Telemetry_Admin::CAP )` itself, as well as its nonce [class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]

### Input and output handling

- `normalize_input` [class-telemetry-scheduler.php:Telemetry_Scheduler::normalize_input]:
  - Saved program text is stripped of tags.
  - URLs must be `http(s)://` or site-relative (`/…`). Anything else, such as `javascript:` or `data:`, is dropped. Spaces and non-ASCII characters are percent-encoded, not removed (`clean_url()`).
  - Rows with no title or zero duration are dropped.
- Library URLs go through `esc_url_raw` with http and https only [class-telemetry-admin.php:Telemetry_Admin::process_library_saves]
- Channel settings are validated on save [class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]:
  - The start date must be a real `Y-m-d` date between 2000 and 2100, and the start time `HH:MM[:SS]`. An invalid value keeps the previous one and shows a warning.
  - *Days in guide* is 1–366 (`MAX_DAYS`), *Block length* 0.5–168 hours (`MAX_BLOCK_HRS`), and the intervals 0–1440 minutes.
- MediaTailor settings: the region must match a regex, the tier and ad markup come from fixed lists, and the numbers are clamped [class-telemetry-mediatailor.php:Telemetry_MediaTailor::sanitize]
- The generated script single-quotes every argument and removes newlines from comment lines [class-telemetry-mediatailor.php:Telemetry_MediaTailor::render_script]:
  - A plan with errors produces a script that prints them and exits 1.
  - A run that finds another run's lock exits 0 without calling AWS. A lock older than 12 hours is treated as left over from a crash.
- Stream checks use `wp_safe_remote_request` (private addresses refused) unless the host is the site's own host. They time out after 8 s, follow at most 3 redirects and download at most 1 MiB per playlist [class-telemetry-preflight.php:Telemetry_Preflight::fetch]
- A plain file is checked with one ranged GET of 64 KiB, never a full download. Measuring an MP4 whose header comes after the video takes one more ranged GET per box it skips, and needs the server to answer `206 Partial Content` [class-telemetry-preflight.php:Telemetry_Preflight::probe_file]
- The JavaScript preview only opens `http(s)://` URLs [../assets/js/telemetry-engine.js:preview-asset-btn handler]

### Scheduling rules

- **Contiguous timeline.** Every second between the start and the end belongs to exactly one event. Off-air time is a `gap` event [class-telemetry-scheduler.php:Telemetry_Scheduler::build]
- **Blocks.** Blocks are `max(1800 s, block_duration_hours)` of wall-clock time and follow DST. Each block plays the sequence from the top. If the sequence runs past the block, the next block starts when it ends, and a warning is recorded [class-telemetry-scheduler.php:Telemetry_Scheduler::wall_add]
- **Breaks.** Straight after each sequence program, a due ad and then a due promo play [class-telemetry-scheduler.php:Telemetry_Scheduler::build]:
  - "Due" means enough program time has played since the last one (`commercial_interval` / `promo_interval`, in minutes; 0 = never).
  - Sequence items with `category` = `broll` are filler: they neither count toward a break nor trigger one, so a slot runs program → ads → B-roll.
  - Ads are interstitials with `category` = `commercial`. If one pool is empty, the other is used.
  - Sequence items with `category` = `commercial` or `promo` are explicit breaks: they air as `interstitial` events, reset their own counter, and suppress the automatic break straight before them. "Fill to the hour" writes breaks into the sequence this way, so the saved list is exactly what airs.
  - A change to these rules raises the `engine` number in `signature()`, so saved checkpoints are discarded.
- **Locked items.** A locked item starts at a fixed wall-clock offset from the start of its block. Content that ends early before it is padded with B-roll, or with a gap. Content that runs long is cut at the locked time [class-telemetry-scheduler.php:Telemetry_Scheduler::truncate_to]
- **Rolling mode** (`from`/`until`) gives exactly the events a full build from the anchor would give for that window. This is covered by tests 13a–13c [class-telemetry-scheduler.php:Telemetry_Scheduler::build]:
  - It drops events that ended before `from` as it goes.
  - It always finishes the last block, so later locked items still cut earlier content.
  - It doesn't cut the last event at `until`.
- **Custom days.** <a id="custom-days"></a> A custom day replaces its date in every live output [class-telemetry-scheduler.php:Telemetry_Scheduler::splice_day]:
  - Items play at their pinned times. An item that runs into the next one is cut there, and marked `truncated` (MediaTailor clips it). Two items with the same start: the earlier one in the list never airs. An item set shorter than its video (`duration` < `src_dur`) is also `truncated`.
  - Empty time is a `gap` event. What's saved is what airs: Autofill writes breaks and B-roll into the day as items.
  - **Carry-in:** a program or break (not B-roll) still playing at midnight finishes, unless an item is pinned before it ends, which cuts it. B-roll or off-air time stops at midnight.
  - **End:** the day ends at the next midnight, or when its last item ends if that's later. A regular B-roll or off-air event under way then simply starts late. A regular program under way is never joined part-way: the time until its end is filled with the channel's B-roll from the top of the list (if gap filling is on) or off air, and the regular schedule continues from the next event.
  - Nothing airs before the channel's start (`$floor`).
  - The regular timeline underneath is unchanged, so the day after a custom day is the same as without it.
- **Autofill** (`autofill_day`) removes earlier `fill` items, then follows the channel's own switches and lists [class-telemetry-scheduler.php:Telemetry_Scheduler::autofill_day]:
  - Breaks: the same counting as rule "Breaks" above, from zero at the start of the day. A due break is added straight after a program only if it fits before the next item (the first ad or promo in rotation that fits); otherwise it stays due. A program already followed by an ad or promo item gets none.
  - B-roll: every empty stretch from the end of the carry-in (and not before the channel starts) to midnight, in rotation, the last clip cut to fit. B-roll items get `category` = `broll`. It stops at `MAX_DAY_ITEMS` and says so in `notes`.
- **Windows.** Guide feeds cover `guide_window()`. The MediaTailor plan covers `[max(now, schedule start), now + horizon_hours)`. A commercial becomes a pre-roll ad break only when the next HLS item starts exactly where it ends. The plan stops at `max_programs` [class-telemetry-mediatailor.php:Telemetry_MediaTailor::build_plan]

## Side Effects

- Database table `{prefix}telemetry_days`: the Day editor saves (one row per channel and date) and reverts (delete). Deleting a channel deletes its rows in the same transaction [class-telemetry-admin.php:Telemetry_Admin::process_day_saves]
- Database tables `{prefix}telemetry_channels` and `{prefix}telemetry_programs`:
  - A save updates the channel row, then deletes and re-inserts its lists, inside `START TRANSACTION` … `COMMIT`, with `ROLLBACK` on any failure [class-telemetry-admin.php:Telemetry_Admin::save_channel]
  - Loading a preset replaces the sequence in a transaction [class-telemetry-admin.php:Telemetry_Admin::replace_lists]
  - A channel delete removes the channel's rows from all three tables in a transaction. It also removes the channel's feed token, MediaTailor settings and checkpoints [class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
- Options written: `xmltv_program_library`, `xmltv_saved_presets`, `telemetry_mediatailor`, `telemetry_mediatailor_tokens`, `telemetry_publish` and `telemetry_library_verify_report` [class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
- Transients: `telemetry_ckpt_*` schedule checkpoints, kept for 7 days [class-telemetry-scheduler.php:Telemetry_Scheduler::build_window]
- Outbound HTTP to admin-supplied stream URLs during stream checks [class-telemetry-preflight.php:Telemetry_Preflight::fetch]
- Outbound HTTP to the channel's publish endpoint, only when Check or Publish is pressed in the Publish window [class-telemetry-publish.php:Telemetry_Publish::send_channel]
- Feeds send headers and a body, then `exit`. The workspace page echoes notices [class-telemetry-export.php:Telemetry_Export::handle_export]
- Time dependence: windows use `time()` and the site timezone [class-telemetry-scheduler.php:Telemetry_Scheduler::guide_window]

## Verification

- Run from the plugin folder (no WordPress needed): `php tests/scheduler-test.php && php tests/days-test.php && php tests/preflight-test.php && php tests/mediatailor-test.php`

## Feeds and library (9.11)

- `Telemetry_Export::build_xmltv($events, $channel)` writes every stored field in DTD order: `title`, `sub-title`, `desc`, `date`, `category` (plus `Live` for a live item), `length`, `icon`, `episode-num` (`xmltv_ns` for `S2E5`-style values, and `onscreen`), `new`, `rating` (`VCHIP` for TV-*, `MPAA` for film ratings). Text is stripped of characters XML 1.0 forbids [class-telemetry-export.php:Telemetry_Export::build_xmltv]
- `Telemetry_Export::csv_rows($events)` keeps the first seven columns (start in UTC) and appends `Start Date / Start Time / End Time (site time)` and `Time Zone` [class-telemetry-export.php:Telemetry_Export::csv_rows]
- `Telemetry_Export::build_human()` shows site time, with UTC in small print [class-telemetry-export.php:Telemetry_Export::build_human]
- Library `save_asset` adds an asset, or replaces the one whose id is posted in `asset_id` (the form opened with `?edit=<id>`). All fields go through `Telemetry_Admin::library_asset()`; duration takes HH:MM:SS, MM:SS or seconds. The library CSV has the columns in `Telemetry_Admin::LIBRARY_CSV`; only the first three are required on import [class-telemetry-admin.php:Telemetry_Admin::library_asset]
- Tests: `tests/export-test.php`.

