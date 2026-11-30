# Telemetry

A linear TV channel scheduler. Build a channel from a library of videos, get a program
guide and feeds for guide apps (XMLTV, M3U8, CSV, calendar), and put it on air with
AWS Elemental MediaTailor.

It comes in two forms that share the same code:

- **`plugin/`** - the WordPress plugin. Zip this folder as `Telemetry/` and upload it
  under Plugins > Add New.
- **`desktop/`** - a stand-alone app for Windows and Mac. It runs the plugin's code on a
  small private PHP server with a stand-in for WordPress and a SQLite database, inside an
  Electron window. See `desktop/README.md`.

## What it does

- Schedule: a sequence of programs that repeats in blocks, with breaks, promos, ads and
  B-roll fill; custom days and weekly layouts in the Day editor; a guide grid.
- Library with series, ratings, rights (licence window and runs allowed), CSV import and
  export, and adding videos by pasting links.
- Suggestions and "Fill it for me", promo campaigns, an as-run record that can be checked
  against a playout log.
- Health checks, backups, history, a setup wizard, next-step tips, search, undo and redo,
  19 themes, a Settings screen and built-in Help with short videos.

## Running the tests

No WordPress is needed. From `plugin/`:

```bash
for t in tests/*-test.php; do php "$t" | tail -1; done
```

## Building the desktop app

Needs Node.js 18 or newer. From `desktop/`:

```bash
mkdir -p app/plugin && cp -r ../plugin/telemetry.php ../plugin/includes ../plugin/views ../plugin/assets ../plugin/languages app/plugin/
```

```bash
npm install
```

```bash
npm run fetch-php
```

```bash
npm run dist
```

The apps appear in `desktop/dist/`. The builds are not code-signed.

## Documents

- `docs/Signing.md` - getting the desktop app signed for Mac and Windows.
- `docs/MediaTailor-Guide.md` - connecting, publishing to and reading back from AWS MediaTailor.
- `plugin/includes/README.md` - notes on the plugin's internals.

## Status

The plugin has an automated test suite and has been exercised in a browser through the
desktop shell on Linux. It has not yet been run inside a live WordPress site, and the
Windows and Mac desktop builds have not been launched on those systems.

## Licence

GNU General Public License, version 3: see `LICENSE`. The plugin's own file headers say
GPL-2.0-or-later, which allows use under version 3.
