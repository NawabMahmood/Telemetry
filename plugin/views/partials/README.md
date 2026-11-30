# views/partials — shared admin template pieces

## Overview

Template functions that the admin views require: the app frame (side rail,
channel switcher, on-air readout) and one schedule row. Each file is guarded by
`ABSPATH`, and its functions are wrapped in `function_exists` [frame.php:function_exists('telemetry_app_open')].

## Interface

- `telemetry_app_open($screen, array $args = [])` [frame.php:telemetry_app_open]
  - Prints the frame and leaves `div.tm-app > div.tm-app-main > div.tm-app-body` open.
  - `$args` keys: `channels`, `active`, `base_url`, `title`, `onair`, `actions`, `switch_args`.
  - Rail screens: `workspace` (Schedule), `day` (Day editor), `grid`, `library`, `manual`. When `active` is set, the Schedule and Day editor links keep that channel.
  - The channel switcher's links add `switch_args` (default: none, so they go back to the Schedule screen); the Day editor passes `view` and `date` so switching channel stays on the same day.
  - When channels exist, it prints a new-channel form that posts to the Schedule screen: nonce `xmltv_page_action` in field `xmltv_nonce`, input `new_channel_name`, submit `telemetry_new_channel`.
- `telemetry_app_close()` closes the three open divs [frame.php:telemetry_app_close]
- `telemetry_render_theme_switch()` prints the top-bar color theme switch, which `telemetry_app_open()` puts on every screen, before `actions` [frame.php:telemetry_render_theme_switch]:
  - `fieldset.tm-theme` with the legend "Color theme" and three radio inputs named `tm-theme` (`light`, `dark`, `system`), the saved one (`Telemetry_Admin::theme_pref()`) checked, and an `aria-live` status `#tm-theme-status`.
  - Each option has an inline SVG icon and a name (`.tm-theme-name`, visually hidden below 1800px wide; the label's `title` and the hidden text keep it named).
  - The System option shows the device's current scheme with CSS only: a sun (`.tm-sys-l`) or moon (`.tm-sys-d`) on the icon, and the matching hidden text "(currently light)" or "(currently dark)".
- `telemetry_render_onair($o)` prints `div.tm-onair[data-state]` for the readout from `Telemetry_Scheduler::on_air()`, which the controller passes in as `$args['onair']` [frame.php:telemetry_render_onair]
- `telemetry_render_row($prog, $index, $type)` [row.php:telemetry_render_row]
  - Prints one `div.tm-row.xmltv-row` row.
  - `$type` is `main`, `broll`, `interstitial` or `fixed`.
  - With `$index` = `__i__`, it prints the `<template>` markup that the JavaScript clones.
  - Field names follow `{xmltv_programs|xmltv_broll_programs|xmltv_interstitial_programs|xmltv_fixed_programs}[{index}][{field}]`.
  - Fields: `time` (main and fixed only), `locked` (main only), `title`, `duration`, `category`, `desc`, `url`, `url_status`, `vod_source`, `sub_title`, `episode_num`, `rating`, `date`, `is_new`, `is_live`, `icon_url`.
  - Classes the JavaScript relies on: `.row-time`, `.lock-time-btn`, `.row-locked`, `.row-title`, `.row-duration`, `.row-category`, `.preflight-dot`, `.copy-to-main-btn`, `.preview-asset-btn[data-url]`, `.col-toggle`, `.remove-program-btn`, `.row-url`, `.verify-url-btn`, `.url-status-input`, `.row-vod`.
  - Categories: `feature`, `promo`, `commercial`, `broll`, `live`.

## Invariants

- Dynamic output is escaped with `esc_attr`, `esc_html` or `esc_url` [frame.php:telemetry_app_open] [row.php:telemetry_render_row]
- **`$args['actions']` is echoed unescaped.** Callers must pass markup they have already escaped [frame.php:telemetry_app_open:$args['actions']]
- When `channels` is set, `$args['active']` and `$args['base_url']` are required [frame.php:telemetry_app_open]
- `$type` must be one of the four list types. Any other value is an undefined index [row.php:telemetry_render_row:$names]
- Unlocked main rows have a readonly time input. Title and duration are required. Fixed rows require a time [row.php:telemetry_render_row]

## Side Effects

- Displayed times use `wp_date`, so they depend on the site timezone [frame.php:telemetry_render_onair]
- No direct database or option access [frame.php] [row.php]

## Verification

- No automated tests. Check visually on the Telemetry admin screens.
