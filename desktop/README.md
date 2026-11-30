# Telemetry for desktop (Windows and Mac)

Telemetry, the linear TV channel scheduler, as an app that runs on one computer. No WordPress, no web server
to set up, no account. The same screens as the WordPress plugin (version 10.7.0): Home, Schedule, Day editor,
Guide grid, Library, Promos, As-run, Health, Settings, Help.

## Installing

These builds are **not code-signed** (that needs a paid Apple / Microsoft developer certificate), so each
system asks once before it will open the app.

**Windows** - unzip `Telemetry-win32-x64.zip` anywhere (for example `C:\Program Files\Telemetry`) and run
`Telemetry.exe`. If "Windows protected your PC" appears, choose *More info* then *Run anyway*.

**Mac** - unzip `Telemetry-darwin-arm64.zip` (Apple silicon: M1 and later) or `Telemetry-darwin-x64.zip`
(Intel) and drag `Telemetry.app` to Applications. The first time, macOS will refuse to open it. Open
Terminal and run:

```bash
xattr -cr /Applications/Telemetry.app
```

then open the app normally. (On older macOS: right-click the app, choose *Open*, then *Open* again.)
If macOS still says the app is damaged, also run:

```bash
codesign --force --deep --sign - /Applications/Telemetry.app
```

## What is different from the WordPress plugin

- **Your data lives on this computer**, in one file called `telemetry.sqlite`. Use *File > Open Data Folder*
  to find it. Copy that file to back everything up; copy it to another computer to move.
  - Windows: `%APPDATA%\Telemetry`
  - Mac: `~/Library/Application Support/Telemetry`
- **Feed links only work on this computer, and only while the app is open.** The XMLTV, M3U8, CSV, calendar
  and MediaTailor links start with `http://127.0.0.1:47600/...`. A guide app or scheduled job on the *same*
  computer can read them; nothing on the internet or another computer can. To publish a guide for other
  people, save the feed to a file and upload it, or keep using the WordPress plugin on a website.
- **The public guide page and shortcodes do not apply** - there is no website to show them on.
- **Nightly link checks run only while the app is open** (it checks roughly once an hour whether one is due).
- **There is one user: you.** Anything opened inside the app window is trusted. Other programs on the
  computer cannot use the editing screens; they can only read a feed if they have that channel's secret link.
- Moving a channel between the plugin and the app: use *Health > Download backup* on one and
  *Restore from a backup* on the other. The library moves with its CSV export and import.

## Building it yourself

Needs Node.js 18 or newer.

```bash
npm install
```

```bash
npm run fetch-php
```

```bash
npm run dist
```

The apps appear in `dist/`. `npm start` runs it straight from this folder (it uses `php/<system>-<chip>/`).
To build just one: `node build/dist.js win32-x64` (or `darwin-arm64`, `darwin-x64`, `linux-x64`).

## How it is put together

- `main.js` - the desktop window (Electron). It starts a private PHP server that only this computer can reach.
- `app/plugin/` - the Telemetry plugin's own code, unchanged.
- `app/wp/shim.php` - a stand-in for the parts of WordPress the plugin uses, storing data in SQLite.
- `app/router.php`, `app/cron.php` - page routing and the hourly background check.
- `php/` - the PHP runtime for each system (static builds published by the NativePHP project, PHP 8.3).

## Licences

Telemetry and this wrapper: GPL-2.0-or-later. Electron: MIT. PHP: PHP License. Dashicons font: GPL-2.0.
jQuery: MIT. Certificate list (`app/cacert.pem`): Mozilla's, MPL-2.0.
