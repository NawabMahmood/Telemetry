# assets/js — workspace and pre-flight scripts

## Overview

Admin-side JavaScript for the Telemetry workspace. `telemetry-engine.js` handles:

- creating rows, drag and drop, and locking;
- the debounced live schedule preview;
- URL checks and media preview;
- building the save payload;
- the test-playlist player.

`telemetry-preflight.js` runs the pre-flight console. It checks every item's URL
(four at a time) and compares each stream's real length with its scheduled length.
What it checks comes from a *source*: the workspace rows by default, or
`window.telemetryPreflightSource`, which the Day editor sets.
Both scripts are enqueued only on the Telemetry admin page.

`telemetry-theme.js` runs the top-bar color theme switch on every Telemetry screen. It has no
dependencies.

`telemetry-day.js` is the Day editor, loaded only on `view=day`. It has no dependencies
(no jQuery) and doesn't use the engine's globals.

## Interface

- `telemetry-library.js` is loaded only on the Library view. The **Verify all durations** button [telemetry-library.js:DOMContentLoaded]:
  1. lists the assets (`telemetry_library_verify_targets`);
  2. probes each distinct link, four at a time (`telemetry_probe_url`), showing progress;
  3. sends every result in one `telemetry_library_verify_apply`;
  4. reloads the page to show the report.

  Nothing changes if any step fails, and leaving the page mid-run asks for confirmation.

- `telemetry-day.js` [telemetry-day.js:IIFE]:
  - Reads `#tm-day-data` (JSON, see `../../includes/README.md`) and `telemetryDay` = `{ajaxUrl, libraryNonce, dayNonce}`. Does nothing if `#tm-day-data` is missing.
  - State: the day's items, each with a client-only `uid`; `start` and `duration` in seconds; `src_dur`; `fill`.
  - Layout: `layout()` applies the same rules as `Telemetry_Scheduler::splice_day()` (cut at the next item, hidden same-start items, carry-in, gaps, where the regular schedule resumes), so the timeline shows what will air. Back-to-back Autofill B-roll is drawn as one *B-roll fill* block.
  - Times: the server's `offsets` turn seconds after midnight into site wall-clock time, so 23- and 25-hour days label correctly. Typed times (`Add at`, `Starts`) are wall-clock; `fromWall()` takes the first occurrence.
  - Drag and drop uses pointer events with document-level listeners, a 4 px threshold, a ghost at the snapped time, auto-scroll near the timeline's edges and Escape to cancel. Mouse and pen drag from anywhere on a card or block; touch drags only from the grip (`.tm-fcard-grip`, `.tm-dblk-grip`, which have `touch-action: none`), so a swipe elsewhere still scrolls.
  - Snapping: to the end of an item (or the carry-in), to end where an item starts (within 10 px), else to the chosen grid.
  - Anything placed, moved or resized on top of Autofill items replaces them (`clearFillUnder`). Editing or moving an Autofill item clears its `fill` flag.
  - The inspector's `#tm-insp-url` accepts a web address (`http(s)://`) or a path on the site, the same rule as the server; anything else is refused with a message.
  - `#tm-day-export-note` says when the Export menu's links don't include unsaved changes.
  - Keyboard: blocks are focusable; ArrowUp/Down move by the snap step (Shift: 10 seconds), Delete/Backspace removes, Enter opens the inspector, Escape deselects. The finder's **+** adds at the *Add at* time (a fixed event at its own time). Changes are announced in `#tm-day-live`.
  - AJAX: `telemetry_library_search` (`nonce`, `q`, `page`) for the Library tab, and `telemetry_day_autofill` (`nonce`, `channel`, `date`, `items`).
  - Save: fills `#tm-day-payload` with the items sorted by start, on submit of `#tm-day-form`. It refuses to save an untouched regular day, asks before saving an empty day or reverting, and warns before leaving with unsaved changes.
  - localStorage keys: `tm_day_zoom`, `tm_day_snap`, `tm_day_ref`, `tm_day_src`, each read and written in try/catch.
- `telemetry-theme.js` [telemetry-theme.js:IIFE]: on a change of the `tm-theme` radios it swaps the body class (`tm-theme-light|dark|system`) at once, then POSTs `telemetry_set_theme` (`nonce`, `theme`) with `telemetryTheme` = `{ajaxUrl, nonce}`. The result is announced in `#tm-theme-status`; if the save fails, the choice still applies to the open page. The server renders the saved class, so nothing depends on this script to show the right theme.
- `telemetryData` (localized by PHP) keys read: `ajaxUrl`, `probeNonce`, `previewNonce`, `libraryNonce` [telemetry-engine.js:telemetryData] [telemetry-preflight.js:telemetryData]
- Globals set on `window` by the engine [telemetry-engine.js:window.refreshSchedulePreview]:
  - Time helpers: `parseTimeStr`, `formatTimeStr`, `parseDuration`, `formatDuration`.
  - `escapeHtml`.
  - Row helpers: `flashRow`, `resetPreflightDots`, `updateSimpleCalculations`, `isRowLocked`, `readRow`, `createRow`.
  - Workspace helpers: `collectWorkspaceLists`, `collectWorkspaceSettings`, `updateLiveCalculations`, `refreshSchedulePreview`, `telemetryShowPanel`.
  - State: `telemetryLastPreview`, `telemetryInlineHls`, `telemetryLibraryCache`.
- AJAX calls (POST FormData to admin-ajax):
  - `telemetry_preview_schedule` with `nonce` and a JSON `payload` [telemetry-engine.js:window.refreshSchedulePreview]
  - `telemetry_probe_url` with `nonce`, `url` and `expected` [telemetry-engine.js:verify-url-btn handler] [telemetry-preflight.js:probe]
  - `telemetry_library_search` with `nonce`, `q` and `page`, used by the select2 library boxes. Results are cached in `window.telemetryLibraryCache` so the "Add" buttons can insert the chosen item [telemetry-engine.js:select2]
- Fetch: a GET of the M3U8 feed named in `#test-playlist-btn[data-m3u8-file]`, with a cache-busting `t=` parameter [telemetry-engine.js:testPlaylistBtn click]
- Save: the engine intercepts the `xmltv_save_settings` and `xmltv_save_preset` submits. It puts the four lists into a hidden `telemetry_json_payload` field and removes the names from the row inputs before submitting [telemetry-engine.js:settingsForm submit]
- DOM contract (selected) [telemetry-engine.js:DOMContentLoaded]:
  - List containers: `#xmltv-programs-container`, `#xmltv-broll-container`, `#xmltv-interstitial-container`, `#xmltv-fixed-container`.
  - Row templates: `<template id="tm-row-template-<type>">`.
  - Other ids: `#block-status`, `#schedule-warnings`, `#xmltv-settings-form`.
  - Row classes come from `views/partials/README.md`.
- Libraries: jQuery, select2 (server-side search, 25 per page) and hls.js through the global `Hls`. Both are bundled in `../vendor/` [telemetry-engine.js:select2] [telemetry-engine.js:playQueueItem]
- localStorage keys: `tm_active_tab`, `xmltv_state_<panelId>` [telemetry-engine.js:getStore/setStore]

## Invariants

- Load order: jQuery, then the engine, then pre-flight. Pre-flight calls the engine's helpers through `window` and has fallbacks. Without `escapeHtml`, its `esc` falls back to `String(t)` with no escaping [telemetry-preflight.js:esc]
- Only one preview request runs at a time: a new one aborts the previous one, and calls are debounced by 250 ms [telemetry-engine.js:window.refreshSchedulePreview]
- Pre-flight runs at most 4 probes at once, probes each unique URL once, discards stale runs and allows a 2-second length tolerance [telemetry-preflight.js:run] [telemetry-preflight.js:compareLength]
- Pre-flight sources [telemetry-preflight.js:workspaceSource]: an object with `collect()` → `[{id, title, url, duration, sub, readonly?}]`, `checks(items)` → `[{level, text, fix?: {label, action}, show?: fn}]` (may be a Promise), `missingUrl(item)`, `apply(item, media)`, `applied(item, media)`, `afterApply()` (optional), `jump(item)`, `mark(item)` (optional) and `subline()`. The core closes the window before a `fix`, `show` or `jump` runs, and never offers *Use video length* or *Edit* for a `readonly` item. `workspaceSource()` keeps the Schedule screen's behavior: rows, the server preview, the row dots and panels.
- The Day editor's source [telemetry-day.js:telemetryPreflightSource]: one entry per video and title (Autofill clips that air many times are one row), compared with `src_dur`. Checks come from the same `layout()` the timeline uses. *Use video length* sets `src_dur` on every use of the video and the new length on items that played in full (or that are now longer than the video). A day that still follows the regular schedule is listed from `D.regular`, read-only.
- "Use video length" (one row) and "Use all video lengths" (every row with a measured mismatch, Fixed-event templates included) write the measured length into the rows' duration fields. They change the workspace only; the user still saves [telemetry-preflight.js:applyLength]
- Rows can be dropped only next to rows of the same type [telemetry-engine.js:setupDragAndDrop]
- Text from the server or the user goes through `escapeHtml` or `esc` before reaching `innerHTML`. Values built from numbers (durations, clock marks) are inserted unescaped [telemetry-engine.js:renderSchedulePreview]
- The schedule preview shows breaks the scheduler adds by itself (interstitial events with no `source_index`) as yellow, non-editable `.xmltv-break-row` markers between rows, so the times in the list never drift silently [telemetry-engine.js:renderSchedulePreview]
- The media preview opens only `http(s)://` URLs, HTML-escaped, in `<iframe src>` or `<video src>` [telemetry-engine.js:preview-asset-btn handler]
- "Fill to the hour" (`#auto-pad-btn`) [telemetry-engine.js:fillToTheHour]:
  - **Filler rows** are created with category `broll`, so the scheduler never puts a break inside or before them. A slot runs program → ads → B-roll.
  - **Breaks first** [telemetry-engine.js:placeBreaks]: when breaks are on, it walks the sequence with the same counting rules as the scheduler and inserts the due ad and promo as real rows (category `commercial` / `promo`, `data-autofill="break"`) straight after each program, so they show in the list and are counted when aligning. A program already followed by an ad or promo row gets none added.
  - **What it fills:**
    - Before each unlocked program that would start partway through an hour and run past the next hour mark, it inserts B-roll rows (`data-autofill="1"`) so the program starts at :00.
    - It fills off-air gaps before locked items.
    - Then it fills to the block end.
  - **How it measures:** positions come from the server preview (`anchor_secs + rows[i].start`), so breaks are counted.
  - **Corrections:** if a break lands inside a fill, the fill is shortened (up to 3 tries per program), and the end fill is adjusted until `run_secs === target_secs`.
  - **What it leaves alone:** locked rows, rows already on the hour, rows that end by the next hour mark, and programs whose fill would pass the block end.
  - **Limits:** at most 120 passes, and at most 150 B-roll rows per fill [telemetry-engine.js:padWithBroll]

## Side Effects

- Network: preview POSTs on every debounced workspace change. Probe POSTs come from the verify buttons and from pre-flight. One GET fetches the playlist file [telemetry-engine.js:window.refreshSchedulePreview]
- Writes to localStorage and the clipboard (`.tm-copy`) [telemetry-engine.js:tm-copy handler]
- Media autoplay in the preview modal and the inline playlist player [telemetry-engine.js:playQueueItem]
- Rewrites row time inputs, gap and time-mark rows, `#block-status` and `#schedule-warnings`, and moves WordPress notices into the app body [telemetry-engine.js:DOMContentLoaded notices]

## Verification

- No automated tests. Run Pre-Flight and the live preview on the workspace screen, and drag, move, autofill and save a day in the Day editor.

## Sequence tab: Timeline view

- The Sequence tab has a List / Timeline switch (`[data-seq-view]`, remembered in `localStorage` as `tm_seq_view`; zoom in `tm_seq_zoom`) [telemetry-engine.js:telemetryRenderSeqTimeline]
- Timeline draws the first block to scale from the same server preview the list uses (`window.telemetryLastPreview`; its events now carry `category`), with the day editor's styles: items by category, automatic breaks, grouped B-roll fill, off-air gaps, the end of the block, and guides at :15, :30 and :45.
- It is read-only. Clicking an item (or Enter on it) switches to the list and focuses that row. The rows stay in the DOM while the timeline shows, so saving and the preview are unchanged.

## Right-hand column and the preview player

- The preview player (`#xmltv-panel-player`, rendered by `telemetry_render_player_box()` in `views/partials/frame.php`) is the first box in the right-hand column of the Schedule screen and the Day editor. On the Schedule screen it plays the saved M3U8 feed [telemetry-engine.js:playQueueItem]. The Day editor has its own player (`telemetry_render_day_player_box()`, driven by `telemetry-day.js`): it plays what is on the page, unsaved changes included, by schedule time. It moves a playhead (`.tm-dplay`) down the timeline and keeps it in view, marks the item on air, stops an item where the timeline cuts it, skips items with no stream URL or that fail to load, and has Previous, Next and *Skip to* a time of day. `window.telemetryDayPlayer` exposes `playAt(seconds)`, `stop()` and `state()` [telemetry-day.js:playAt]
- The player and the open/close handling of `.xmltv-panel` boxes run in their own `DOMContentLoaded` listener, so they work on both screens. `window.telemetrySetPanel(panel, collapsed)` opens or closes a box.
- Every box in that column is rendered collapsed and nothing is remembered: each visit starts with all of them closed. A box still opens by itself when it's needed (a field in it fails validation; on the Day editor, clicking empty time opens *Add content*).

## Dialogs, and the 10.1 interface changes

- `telemetry-engine.js` defines `window.tmConfirm`, `tmAlert`, `tmPrompt` (promises) and `tmToast`. Every screen uses them in place of the browser's own dialogs; `telemetry-day.js` falls back to the browser's if they're missing [telemetry-engine.js:tmDialog]
- A submit button with `data-confirm="…"` (optionally `data-confirm-ok`, `data-danger`) asks first, then submits as that button with `form.requestSubmit(button)` [telemetry-engine.js:data-confirm]
- The Day editor's form goes through `decide(button)` before it submits. The submit is re-issued from a timer, because a form ignores a new submit while it is still handling one [telemetry-day.js:decide]
- Rows have Move up / Move down buttons (`.move-row-btn`), the same as dragging. Start times show seconds only when they aren't zero (`setRowTime`).
- The guide grid's blocks link to the Day editor with `#at=<seconds after midnight>`, which the Day editor opens at.

