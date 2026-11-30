# Telemetry Blueprint

## System Overview

Telemetry (plugin header "Telemetry (v9 OO Engine)", version 10.1.0) is a WordPress admin tool
for programming a linear, TV-style channel. Two roles use it:

- **Admin**: a WordPress user with `manage_options`, who edits channels in wp-admin.
- **Operator**: whoever runs the generated MediaTailor script on a computer signed in to the AWS CLI.

For each channel, the admin builds four lists and a few settings. In the data model, each
list is a `list_type` in `{prefix}telemetry_programs`:

| In the UI | `list_type` | Role |
|---|---|---|
| Sequence (Primary Sequence) | `main` | Plays top to bottom in every block. A *locked* item starts at a fixed clock time. |
| Breaks | `interstitial` | Promos and ads, played straight after a program when due. An item with `category` = `commercial` is an ad; anything else is a promo. B-roll placed in the sequence never triggers a break. |
| B-roll | `broll` | Fills gaps and the end of each block when gap filling is on. |
| Fixed events | `fixed` | Templates only. They never air themselves; "Add to Playout" copies one into the sequence as a locked item. |

The **anchor time** is the channel's `start_date` + `start_time`. Time from the anchor is cut
into **blocks** of `block_duration_hours`, and every block plays the sequence from the top.
The full scheduling rules (breaks, locks, overruns, gaps) are in
[includes/README.md](./includes/README.md#scheduling-rules).

A **custom day** replaces that repeating timeline for one date (site time). The admin builds it
in the **Day editor** (`view=day`): items are pinned at the time they're dropped, and *Autofill*
writes breaks and B-roll into the empty time by the channel's own policy, so what's saved is what
airs. Custom days live in `{prefix}telemetry_days`, one row per channel and date. The rules at
midnight (carry-in, overrun, where the regular schedule resumes) are in
[includes/README.md](./includes/README.md#custom-days).

A single engine, `Telemetry_Scheduler`, turns this into a contiguous timeline: every second
belongs to exactly one event, and off-air time is a `gap` event. Every output is built from that
timeline through `Telemetry_Scheduler::build_window()`:

- **Guide feeds**: XMLTV, M3U8, CSV and a printable HTML page, from `admin-ajax.php?action=telemetry_export`. They cover today (site time) plus the channel's *Days in guide*, or one date (midnight to midnight, site time) with `&date=YYYY-MM-DD`, which the Day editor's Export menu uses.
- **AWS Elemental MediaTailor**: a plan (JSON) and a bash script that applies it with the AWS CLI. They cover the next *Schedule ahead* hours. The operator runs the script by hand or from cron.
- **wp-admin screens**: the guide grid (any day), the on-air status (now and next), the workspace live preview (the first block, from unsaved edits) and the Day editor's reference lane and carry-in.

Data flow:

```text
admin (wp-admin forms, views/) ──POST──▶ Telemetry_Admin ──▶ {prefix}telemetry_channels / {prefix}telemetry_programs, options
admin JS (assets/js) ──AJAX preview / probe / library search & verify / day autofill──▶ Telemetry_Admin, Telemetry_Core ──▶ Telemetry_Scheduler, Telemetry_Preflight
day editor (view=day) ──POST save / revert──▶ Telemetry_Admin ──▶ {prefix}telemetry_days
EPG app / IPTV player / cron ──GET admin-ajax telemetry_export &token=…──▶ Telemetry_Export ──▶ Telemetry_Scheduler::build_window ──▶ XMLTV | M3U8 | CSV | HTML
                                                                                       └──▶ Telemetry_MediaTailor::build_plan ──▶ bash script | JSON
```

## Added in 10.0

- **Series slots**: a sequence row with a `series` name plays the next episode (library assets with that series name, in season/episode order) each time the sequence reaches it. The episode count is part of the checkpoint, so it stays deterministic [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::attach_series]
- **Weekly layouts**: a day layout saved for a weekday (option `telemetry_weekly`) is spliced in like a custom day on every such date without its own [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::with_weekly]. **Day templates** (option `telemetry_day_templates`) are named layouts loaded in the Day editor.
- **Operations** (`Telemetry_Ops`): activity log, version history with restore, per-channel rules (repeat warning, public switch, playback URL), the nightly link check (WP-Cron hook `telemetry_nightly`), the MediaTailor fetch time, the Health screen (`view=health`) and channel backup files [includes/class-telemetry-ops.php:Telemetry_Ops]
- **Public output** (`Telemetry_Public`): shortcodes `[telemetry_guide]` and `[telemetry_player]`, and the public `telemetry_now` AJAX action. A channel is shown only when its rule `public` is on; no item URLs or tokens are ever output [includes/class-telemetry-public.php:Telemetry_Public::public_channel]
- **Feeds**: an `ics` calendar feed; XMLTV with every stored field; site-time columns in the CSV [includes/class-telemetry-export.php:Telemetry_Export::build_ics]
- **Database**: version 4 adds `series` to `{prefix}telemetry_programs`. `uninstall.php` removes the tables, options, transients, user meta and the cron hook when the plugin is deleted.
- **Translations**: text domain `telemetry`; so far only the shortcodes' text is wrapped (see `languages/README.md`).

## Local Interface

- `telemetry.php` defines these constants [telemetry.php:run_telemetry]:
  - `TELEMETRY_VERSION`
  - `TELEMETRY_DB_VERSION`
  - `TELEMETRY_PLUGIN_DIR`
  - `TELEMETRY_PLUGIN_URL`
- It requires `includes/class-telemetry-core.php`, then calls `run_telemetry()` (`Telemetry_Core::init()`) on every load [telemetry.php:run_telemetry]
- `telemetry_install_custom_tables()` creates the three tables with `dbDelta` [telemetry.php:telemetry_install_custom_tables]:
  - `{prefix}telemetry_channels`, with a unique `channel_key`
  - `{prefix}telemetry_programs`, with the index `(channel_key, list_type, sort_order)`
  - `{prefix}telemetry_days` (custom days): `channel_key`, `air_date`, `items` (JSON), `updated_at`, with the unique key `(channel_key, air_date)`
- `telemetry_maybe_upgrade()` runs on activation and on `admin_init` [telemetry.php:telemetry_maybe_upgrade]. It creates or updates the tables, then runs each pending migration once and records `telemetry_db_version`.

## Local Invariants

- Exits if `ABSPATH` is not defined [telemetry.php:run_telemetry]
- Raise `TELEMETRY_DB_VERSION` whenever the tables or stored data change, and add the migration to `telemetry_maybe_upgrade()`. WordPress does not run activation hooks when a plugin updates [telemetry.php:telemetry_maybe_upgrade]

## Local Side Effects

The version 3 upgrade only creates `{prefix}telemetry_days` (through `dbDelta`) [telemetry.php:telemetry_maybe_upgrade]

The version 2 migration does three things [telemetry.php:telemetry_maybe_upgrade]:

- imports channels from the legacy `telemetry_channels` option, if the tables are empty;
- drops the unused `loop_playlist` column;
- deletes the old compiled playlists in `wp-content/uploads/telemetry/`.

## Subdirectories & System Boundaries

- includes: [./includes/README.md](./includes/README.md). Contains:
  - hook wiring;
  - the scheduling engine and the only channel loaders;
  - feeds and feed access;
  - MediaTailor plan and script generation;
  - stream checks;
  - the admin controller and form saves.
- views: [./views/README.md](./views/README.md). Templates for the workspace, the Day editor, the first-run screen, the guide grid, the library and the help page. They render data that `Telemetry_Admin` prepares. They don't query the database, build schedules or save.
- assets: [./assets/README.md](./assets/README.md). The workspace JavaScript, the pre-flight checker and the Day editor, which call these AJAX actions: `telemetry_preview_schedule`, `telemetry_probe_url`, `telemetry_library_search` and `telemetry_day_autofill`. Also select2 and hls.js, bundled under `assets/vendor/`.

## Global Invariants

- **One engine, one window rule.** Each output builds from the saved channel through `Telemetry_Scheduler::build_window()`, so they show the same program order and start times for any moment they share. The exception is the live preview, which uses the unsaved edits and only the first block [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::build_window]
- **Custom days are spliced in by `build_window()`.** It builds the regular timeline (from the start of any custom day that can reach the window), then replaces each custom day's date with its layout. Every output therefore shows a custom day the same way, and any window gives exactly the events a wider window gives for the same time, including the end of its last event when a custom day after the window cuts it (tests 6, 7, 17 and 18 in `tests/days-test.php`). Custom days don't change the regular timeline underneath, so they don't touch the checkpoints or `signature()` [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::splice_day]
- **Rolling, deterministic timeline.** Events are always computed from the anchor time, so a program's start time never depends on when it is requested. A saved checkpoint, keyed by a signature of everything that shapes the timeline, avoids replaying the whole history. The cost of a request stays flat as a channel ages [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::signature]
- **Admin-only authoring.** Every screen and every save handler checks `manage_options` itself, and each save also checks a nonce [includes/class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
- **Light and dark themes.** Each admin picks Light, Dark or System (the default) in the top bar; it's stored per user. The server puts `tm-theme-<choice>` on `<body>`, so the page renders in the right theme without a flash, and the stylesheet does the rest through `color-scheme` and `light-dark()` tokens. Browsers without `light-dark()` stay light [includes/class-telemetry-admin.php:Telemetry_Admin::body_class] [assets/css/telemetry-admin.css:Color theme]
- **Feed access.** A feed is served to a request with the channel's token (`?token=`) or to a logged-in admin [includes/class-telemetry-export.php:Telemetry_Export::handle_export]:
  - The token is 160-bit and permanent, and is compared with `hash_equals`.
  - The same token covers every feed type for that channel.
  - "Create new links" rotates it, which stops every old link.
- **Atomic saves.** A channel's settings and lists are written in one database transaction. If any write fails, nothing changes. A custom day is one row, so its save is a single write [includes/class-telemetry-admin.php:Telemetry_Admin::save_channel] [includes/class-telemetry-admin.php:Telemetry_Admin::process_day_saves]
- **Wall-clock scheduling.** Blocks and locked times follow the site timezone across daylight-saving changes [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::wall_add]

## Global Side Effects

- Database tables: the three tables above.
- Options:
  - `xmltv_program_library` (the asset library) [includes/class-telemetry-admin.php:Telemetry_Admin::process_library_saves]
  - `xmltv_saved_presets` [includes/class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
  - `telemetry_mediatailor` (settings per channel) [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::save_settings]
  - `telemetry_mediatailor_tokens` (feed tokens per channel) [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::get_token]
  - `telemetry_db_version` [telemetry.php:telemetry_maybe_upgrade]
  - `telemetry_weekly`, `telemetry_day_templates`, `telemetry_rules`, `telemetry_history`, `telemetry_log`, `telemetry_health`, `telemetry_mt_fetch` (see "Added in 10.0")
  - `telemetry_library_verify_report` (the last library verification, shared by all admins) [includes/class-telemetry-admin.php:Telemetry_Admin::handle_library_verify_apply]
- User meta: `telemetry_theme` (`light` or `dark`; no value = match the system) [includes/class-telemetry-admin.php:Telemetry_Admin::handle_set_theme]
- Transients: one `telemetry_ckpt_<hash>` per channel holds up to 8 schedule checkpoints of a few hundred bytes each. An edit replaces them, and they are kept for 7 days [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::build_window]
- Network:
  - Stream checks run from the server to admin-entered URLs [includes/class-telemetry-preflight.php:Telemetry_Preflight::fetch]
  - No third-party scripts, styles or fonts are loaded [includes/class-telemetry-admin.php:Telemetry_Admin::enqueue_assets]
- External system: when the operator runs the generated script, it creates and deletes AWS MediaTailor resources (source locations, VOD sources, the channel and its programs) [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::render_script]

## Known Limits & Risks

- **Feed links are bearer secrets.** Anyone with a link can read that channel's feeds and MediaTailor plan. Links travel in query strings, so they appear in web-server logs and crontabs. They never expire, but "Create new links" rotates them [includes/class-telemetry-export.php:Telemetry_Export::feed_url]
- **The script runs what the site returns.** A scheduled job downloads the script from WordPress and runs it with the operator's AWS credentials. Anyone who controls the site, or its `manage_options` users, can therefore run commands on that computer. Mitigations:
  - give those credentials MediaTailor-only permissions;
  - review the script, or run it with `--dry-run`, before scheduling it;
  - rotate the link after any compromise.

  A JSON-only runner would remove this risk, but it is not built [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::render_script]
- **Run length and overlap.** At most `Telemetry_MediaTailor::MAX_PROGRAMS` (2000) programs per run, at about 0.35 s each, so about 12 minutes. Two things stop runs overlapping [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::render_script] [views/admin-workspace.php:$mt_cron]:
  - The suggested commands download the script to `<file>.new` and rename it into place, so a run still going keeps its own copy.
  - A run that starts while another is going skips itself, using a lock directory next to the state file.
- **Guide size.** *Days in guide* is 1–366 and *Block length* is 0.5–168 hours. A 366-day XMLTV feed of a dense channel is tens of MB per request [includes/class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
- **First request after an edit.** Checkpoints are tied to the channel's content. The first request after a save replays from the anchor time, which is linear in the channel's age: about 0.3 s for a channel almost three years old with 30-minute programs. After that, each caller resumes from the nearest earlier checkpoint. Up to `MAX_CHECKPOINTS` (8) are kept per channel, nearest to today first [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::build_window]
- **Start dates.** A start date before 2000 is treated as missing: today is used, with a warning. The upgrade repairs stored dates like this. A channel that hasn't started yet publishes its first *Days in guide* days [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::guide_window]
- **One secret per channel.** The same token opens every feed type, including the MediaTailor script. Rotating it breaks every consumer of that channel at once. Deleting a channel deletes its token, settings and checkpoints [includes/class-telemetry-admin.php:Telemetry_Admin::process_workspace_saves]
- **The M3U8 feed is not an HLS stream.** It is a list of the scheduled videos, for the preview player and simple IPTV apps. Use MediaTailor for a real linear channel [includes/class-telemetry-export.php:Telemetry_Export::build_m3u8]
- **Video lengths.** Pre-flight measures HLS playlists and MP4 / MOV files. It can't measure WebM or other formats, fragmented MP4s, or an MP4 whose header is after the video on a server that refuses Range requests [includes/class-telemetry-preflight.php:Telemetry_Preflight::mp4_duration]
- **Custom days and pinned items.** Autofill never moves what the admin placed, so a break is added only where it fits before the next item; programs placed back to back get no break between them. A day holds at most `Telemetry_Scheduler::MAX_DAY_ITEMS` (2000) items, and short B-roll clips use them fastest [includes/class-telemetry-scheduler.php:Telemetry_Scheduler::autofill_day]
- **MediaTailor sees a custom day on its next run.** The feeds and grid change as soon as the day is saved; a running MediaTailor channel changes when the script next runs with `--prune` [includes/class-telemetry-mediatailor.php:Telemetry_MediaTailor::build_plan]
- **No automated tests for `views/` or `assets/js/`.** Check them in wp-admin.
- **The nightly check depends on WP-Cron**, which only runs when the site gets visits (or a real cron calls `wp-cron.php`). It checks at most 150 videos per channel within about 150 seconds a night.
- **Series slots read the library live.** Unlike an ordinary row, which keeps its own copy, editing or deleting a series' assets changes what the channel airs.

## System Verification

- No WordPress or database is needed. Run from the plugin folder: `php tests/scheduler-test.php && php tests/days-test.php && php tests/preflight-test.php && php tests/mediatailor-test.php && php tests/export-test.php && php tests/ops-test.php && php tests/public-test.php`. The MediaTailor test also runs the generated script against `tests/fake-aws.py`, so it needs `bash` and `python3`.
