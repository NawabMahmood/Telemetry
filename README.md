# Telemetry

A linear TV channel scheduler. Build a channel from a library of videos, get a program
guide and feeds for guide apps (XMLTV, M3U8, CSV, calendar), and put it on air with
AWS Elemental MediaTailor.

It is a desktop app for Windows and Mac. Download it from the
[latest release](https://github.com/leeerickson/Telemetry/releases/latest):
`Telemetry-Setup.exe` installs it, `Telemetry-Portable.exe` runs without installing.

- **`desktop/`** - the app: an Electron window around a small private PHP server and a
  SQLite database. See `desktop/README.md`.
- **`plugin/`** - the engine and screens the app runs. Telemetry began as a WordPress
  plugin and this code still has that shape; it is no longer published as one.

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

From `plugin/`:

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

The apps appear in `desktop/dist/`. Local builds are not code-signed; the release workflow signs the Windows ones.

## Documents

- `docs/Signing.md` - getting the desktop app signed for Mac and Windows.
- `docs/MediaTailor-Guide.md` - connecting, publishing to and reading back from AWS MediaTailor.
- `plugin/includes/README.md` - notes on the engine's internals.

## Status

The engine has an automated test suite. The Windows app (installer and portable) is signed
and in use. The Mac builds are not signed and have not been launched on a Mac.

## Licence

GNU General Public License, version 3: see `LICENSE`. The engine's file headers say
GPL-2.0-or-later, which allows use under version 3.
