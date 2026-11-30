# assets/vendor — bundled third-party libraries

## Overview

Third-party libraries and fonts that ship with the plugin. They are not loaded from a CDN, so wp-admin
doesn't run code from another server and doesn't depend on that server being reachable.
`Telemetry_Admin::enqueue_assets()` loads them on the Telemetry page only. The fonts are referenced by `@font-face` rules in `css/telemetry-admin.css` under their own family names (`Telemetry Plex…`), so they never clash with fonts a theme or another plugin loads.

| Library | Version | Files | Source | Licence |
|---|---|---|---|---|
| select2 | 4.1.0 | `select2/select2.min.js`, `select2/select2.min.css` | github.com/select2/select2, tag `4.1.0`, `dist/` | MIT (`select2/LICENSE.md`) |
| IBM Plex (Sans, Sans Condensed, Mono) | master @ `71f5589` | `plex/*.woff2` (Latin-1 subsets: Sans 400/500/600, Sans Condensed 600, Mono 400/500) | github.com/IBM/plex, `packages/*/fonts/split/woff2/` | SIL OFL 1.1 (`plex/LICENSE.txt`) |
| hls.js | 1.7.0 | `hls/hls.min.js` | github.com/video-dev/hls.js, release `v1.7.0`, `release.zip` → `dist/hls.min.js` | Apache-2.0 |

## Invariants

- Don't edit these files. To upgrade, replace them with the new release and update this table and the version strings in `enqueue_assets()`.
