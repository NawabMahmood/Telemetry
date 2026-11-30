# assets

## Overview

Static assets for the Telemetry admin page:

- `css/telemetry-admin.css` is the stylesheet. All colors are tokens on `:root`, with light values first and then a *Color theme* block (inside `@supports (color: light-dark(#000, #fff))`) that pairs every token with its dark value through `light-dark()`. The theme follows `color-scheme` on the root element, set from the body class `tm-theme-light|dark|system`. Literal colors appear only on the console frame and status dots, which look the same in both themes. Add a color as a token, with both values; each program category has a bar color, a tint and an ink (`--tm-cat-<category>`, `-tint`, `-ink`) used by sequence rows, guide blocks and library tags alike. The color-bar strip (`--tm-bars`) marks the top bar, the pre-flight window, the help page and the first-run screen. In the Day editor, hatching always means time that isn't the admin's own content (off air, still playing from the day before, filler until the regular schedule resumes).
- `js/` holds the plugin's own scripts.
- `vendor/` holds the bundled third-party libraries.

## Subdirectories & Boundaries

- js: [./js/README.md](./js/README.md). The workspace engine (rows, live preview, saves, library search, media preview, test player), the pre-flight URL checker and the Day editor. They talk to PHP only through the `telemetry_preview_schedule`, `telemetry_probe_url`, `telemetry_library_search` and `telemetry_day_autofill` AJAX actions, and the Day editor's form post.
- vendor: [./vendor/README.md](./vendor/README.md). select2 4.1.0 and hls.js 1.7.0, bundled so wp-admin loads no code from a CDN.
