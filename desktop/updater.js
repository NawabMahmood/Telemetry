// Looks for a newer Telemetry on GitHub and, on an installed Windows copy, downloads the signed
// installer and runs it. Everywhere else it opens the download page. Nothing is sent except the
// request itself; the choice to check on start-up is kept in updates.json in the app's own folder.
const { app, dialog, shell, net } = require('electron');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { execFile, spawn } = require('child_process');

const REPO = 'leeerickson/Telemetry';
const FEED = 'https://api.github.com/repos/' + REPO + '/releases/latest';
const PAGE = 'https://github.com/' + REPO + '/releases/latest';
const DOWNLOADS = 'https://github.com/' + REPO + '/releases/download/';
const INSTALLER = 'Telemetry-Setup.exe';

let getWindow = () => null;
let busy = false;

// A message box on the main window when there is one, on its own otherwise.
function ask(win, options) { return win ? dialog.showMessageBox(win, options) : dialog.showMessageBox(options); }

function prefsFile() { return path.join(app.getPath('userData'), 'updates.json'); }
function readPrefs() {
  try { return Object.assign({ auto: true, skip: '' }, JSON.parse(fs.readFileSync(prefsFile(), 'utf8'))); } catch (e) { return { auto: true, skip: '' }; }
}
function writePrefs(p) { try { fs.writeFileSync(prefsFile(), JSON.stringify(p)); } catch (e) { /* a read-only folder: the choice lasts until the app closes */ } }

// "10.8.2" against "v10.9": 1 when a is newer, -1 when older, 0 when the same.
function compareVersions(a, b) {
  const parts = (v) => String(v).replace(/^v/i, '').split(/[.+-]/).map((n) => parseInt(n, 10) || 0);
  const x = parts(a), y = parts(b);
  for (let i = 0; i < Math.max(x.length, y.length); i++) {
    if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0) ? 1 : -1;
  }
  return 0;
}

// How this copy was put on the computer, which decides how it can be updated.
function kind() {
  if (process.env.PORTABLE_EXECUTABLE_DIR) return 'portable';
  if (process.platform === 'win32' && app.isPackaged && fs.existsSync(path.join(path.dirname(process.execPath), 'unins000.exe'))) return 'installed';
  return 'other';
}

// The installer's address, only if it is a real file on this project's own release page.
function installerAsset(release) {
  const a = (release.assets || []).find((x) => x && x.name === INSTALLER);
  return a && typeof a.browser_download_url === 'string' && a.browser_download_url.startsWith(DOWNLOADS) && a.size > 0 ? a : null;
}

async function latest() {
  const r = await net.fetch(FEED, { headers: { Accept: 'application/vnd.github+json', 'User-Agent': 'Telemetry-desktop' } });
  if (!r.ok) throw new Error('GitHub answered ' + r.status);
  const j = await r.json();
  if (!j || !j.tag_name) throw new Error('No release found');
  return j;
}

function signature(file) {
  return new Promise((resolve) => {
    const cmd = '$s = Get-AuthenticodeSignature -LiteralPath $env:TM_FILE; "$($s.Status)|$($s.SignerCertificate.Subject)"';
    execFile('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', cmd], { env: Object.assign({}, process.env, { TM_FILE: file }), windowsHide: true, timeout: 60000 }, (err, out) => {
      const [status, subject] = String(out || '').trim().split('|');
      resolve({ status: err ? 'Unknown' : status, subject: subject || '' });
    });
  });
}

// The download must be validly signed, and by the same publisher as the copy that is running.
async function trusted(file) {
  const got = await signature(file);
  if (got.status !== 'Valid') return false;
  const mine = await signature(process.execPath);
  return mine.status !== 'Valid' || mine.subject === got.subject;
}

async function download(asset, onProgress) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'telemetry-update-'));
  const file = path.join(dir, INSTALLER);
  const r = await net.fetch(asset.browser_download_url, { headers: { 'User-Agent': 'Telemetry-desktop' } });
  if (!r.ok || !r.body) throw new Error('The download answered ' + r.status);
  const out = fs.createWriteStream(file);
  const reader = r.body.getReader();
  let done = 0;
  for (;;) {
    const chunk = await reader.read();
    if (chunk.done) break;
    done += chunk.value.length;
    if (!out.write(Buffer.from(chunk.value))) await new Promise((ok) => out.once('drain', ok));
    onProgress(Math.min(1, done / asset.size));
  }
  await new Promise((ok, bad) => { out.on('error', bad); out.end(ok); });
  if (done !== asset.size) throw new Error('The download was cut short');
  return file;
}

async function installFrom(asset, version) {
  const win = getWindow();
  const bar = (v) => { if (win && !win.isDestroyed()) win.setProgressBar(v); };
  let file;
  try {
    bar(0.01);
    file = await download(asset, (f) => bar(Math.max(0.01, f)));
    bar(2); // "working on it" while the signature is checked
    if (!(await trusted(file))) throw new Error('The downloaded installer is not signed by the publisher of this copy of Telemetry, so it was not run.');
  } catch (err) {
    bar(-1);
    if (file) { try { fs.rmSync(path.dirname(file), { recursive: true, force: true }); } catch (e) {} }
    const pick = await ask(win, { type: 'warning', message: 'The update could not be installed', detail: String(err && err.message ? err.message : err), buttons: ['Open the download page', 'Close'], defaultId: 0, cancelId: 1 });
    if (pick.response === 0) shell.openExternal(PAGE);
    return;
  }
  bar(-1);
  const pick = await ask(win, { type: 'info', message: 'Telemetry ' + version + ' is ready to install', detail: 'Telemetry will close, update and open again. Your schedules and library are not touched.', buttons: ['Install now', 'Not now'], defaultId: 0, cancelId: 1 });
  if (pick.response !== 0) return;
  // The installer waits for this copy to close, replaces it and, because of /relaunch=1, opens the new one.
  spawn(file, ['/SILENT', '/SUPPRESSMSGBOXES', '/NORESTART', '/CLOSEAPPLICATIONS', '/relaunch=1'], { detached: true, stdio: 'ignore' }).unref();
  app.quit();
}

// manual: asked for from the Help menu, so it always answers, even with "you are up to date".
async function check(manual) {
  if (busy) return;
  busy = true;
  try {
    const win = getWindow(), prefs = readPrefs(), mine = app.getVersion();
    let release;
    try { release = await latest(); } catch (err) {
      if (manual) await ask(win, { type: 'warning', message: 'Could not check for updates', detail: 'Telemetry could not reach GitHub. Check the internet connection and try again.\n\n' + String(err && err.message ? err.message : err), buttons: ['OK'] });
      return;
    }
    const version = String(release.tag_name).replace(/^v/i, '');
    if (compareVersions(version, mine) <= 0) {
      if (manual) await ask(win, { type: 'info', message: 'Telemetry is up to date', detail: 'You have version ' + mine + ', the newest there is.', buttons: ['OK'] });
      return;
    }
    if (!manual && prefs.skip === version) return;
    const asset = kind() === 'installed' ? installerAsset(release) : null;
    const how = asset ? 'Telemetry can download it and update itself.'
      : kind() === 'portable' ? 'This is the portable version: download the new Telemetry-Portable.exe and put it in place of this one. Your TelemetryData folder stays as it is.'
        : 'Download the new version from the release page and put it in place of this one. Your schedules and library stay as they are.';
    const pick = await ask(win, {
      type: 'info', message: 'Telemetry ' + version + ' is available', detail: 'You have version ' + mine + '. ' + how,
      buttons: [asset ? 'Download and install' : 'Open the download page', 'Later', 'Skip this version'], defaultId: 0, cancelId: 1,
    });
    if (pick.response === 2) { prefs.skip = version; writePrefs(prefs); return; }
    if (pick.response !== 0) return;
    if (asset) await installFrom(asset, version); else shell.openExternal(PAGE);
  } finally { busy = false; }
}

function menuItems() {
  return [
    { label: 'Check for Updates…', click: () => check(true) },
    { label: 'Check Automatically on Start-up', type: 'checkbox', checked: readPrefs().auto, click: (item) => { const p = readPrefs(); p.auto = item.checked; writePrefs(p); } },
  ];
}

// Called once the main window is up. Looks quietly a few seconds later, unless it was switched off.
function start(windowGetter) {
  getWindow = windowGetter;
  if (app.isPackaged && readPrefs().auto) setTimeout(() => check(false).catch(() => {}), 8000);
}

module.exports = { start, check, menuItems, compareVersions, installerAsset, kind };
