// Telemetry desktop shell: starts the bundled PHP server on this computer only and shows it in a window.
const { app, BrowserWindow, Menu, shell, dialog, session } = require('electron');
const { spawn } = require('child_process');
const crypto = require('crypto');
const fs = require('fs');
const net = require('net');
const path = require('path');
const updater = require('./updater');

const HOST = '127.0.0.1';
const FIRST_PORT = 47600;
const KEY = crypto.randomBytes(24).toString('hex');
let php = null, win = null, splash = null, baseUrl = '', cronTimer = null, quitting = false;

const resDir = app.isPackaged ? process.resourcesPath : __dirname;
const appDir = path.join(resDir, 'app');
// Portable copy (Telemetry-Portable.exe): everything is kept in a "TelemetryData" folder beside the
// program, so it can live on a USB stick and leaves nothing behind on the computer it runs on.
const portableDir = process.env.PORTABLE_EXECUTABLE_DIR ? path.join(process.env.PORTABLE_EXECUTABLE_DIR, 'TelemetryData') : null;
if (portableDir) {
  try { fs.mkdirSync(path.join(portableDir, 'app'), { recursive: true }); app.setPath('userData', path.join(portableDir, 'app')); } catch (e) { /* a read-only folder: fall back to the normal place */ }
}
const dataDir = process.env.TELEMETRY_DATA_DIR || (portableDir && fs.existsSync(portableDir) ? portableDir : app.getPath('userData'));

function phpBinary() {
  if (process.env.TELEMETRY_PHP) return process.env.TELEMETRY_PHP;
  const name = process.platform === 'win32' ? 'php.exe' : 'php';
  const candidates = [
    path.join(resDir, 'php', name),
    path.join(__dirname, 'php', process.platform + '-' + process.arch, name),
  ];
  return candidates.find((p) => fs.existsSync(p)) || null;
}

function freePort(port, tries) {
  return new Promise((resolve, reject) => {
    const s = net.createServer();
    s.once('error', () => (tries > 0 ? resolve(freePort(port + 1, tries - 1)) : reject(new Error('No free port'))));
    s.once('listening', () => s.close(() => resolve(port)));
    s.listen(port, HOST);
  });
}

function phpArgs() {
  const args = [
    '-d', 'max_input_vars=20000', '-d', 'post_max_size=64M', '-d', 'upload_max_filesize=64M',
    '-d', 'memory_limit=512M', '-d', 'max_execution_time=300', '-d', 'display_errors=0',
    '-d', 'log_errors=1', '-d', 'error_log=' + path.join(dataDir, 'php-errors.log'),
  ];
  const ca = path.join(appDir, 'cacert.pem');
  if (fs.existsSync(ca)) args.push('-d', 'curl.cainfo=' + ca, '-d', 'openssl.cafile=' + ca);
  return args;
}

function phpEnv() {
  const env = Object.assign({}, process.env, {
    TELEMETRY_DATA_DIR: dataDir,
    TELEMETRY_APP_KEY: KEY,
    TELEMETRY_BASE_URL: baseUrl,
    TELEMETRY_TZ: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
  });
  const ca = path.join(appDir, 'cacert.pem');
  if (fs.existsSync(ca)) env.TELEMETRY_CA_BUNDLE = ca;
  if (process.platform !== 'win32') env.PHP_CLI_SERVER_WORKERS = '4';
  return env;
}

function waitForServer(port, deadline) {
  return new Promise((resolve, reject) => {
    const attempt = () => {
      const c = net.connect(port, HOST);
      c.once('connect', () => { c.destroy(); resolve(); });
      c.once('error', () => {
        c.destroy();
        if (Date.now() > deadline) reject(new Error('The built-in server did not start.'));
        else setTimeout(attempt, 120);
      });
    };
    attempt();
  });
}

async function startServer() {
  const bin = phpBinary();
  if (!bin) throw new Error('The PHP runtime is missing from this copy of Telemetry.');
  fs.mkdirSync(dataDir, { recursive: true });
  trimLogs();
  const port = await freePort(FIRST_PORT, 40);
  baseUrl = 'http://' + HOST + ':' + port;
  const log = fs.openSync(path.join(dataDir, 'server.log'), 'a');
  php = spawn(bin, phpArgs().concat(['-S', HOST + ':' + port, '-t', appDir, path.join(appDir, 'router.php')]), {
    cwd: appDir, env: phpEnv(), stdio: ['ignore', log, log], windowsHide: true, detached: process.platform !== 'win32',
  });
  php.on('exit', (code) => {
    php = null;
    if (!quitting) { dialog.showErrorBox('Telemetry', 'The built-in server stopped (code ' + code + '). Telemetry will close. Your data is safe.'); app.quit(); }
  });
  await waitForServer(port, Date.now() + 15000);
}

function stopServer() {
  quitting = true;
  if (cronTimer) { clearInterval(cronTimer); cronTimer = null; }
  if (!php) return;
  const pid = php.pid; php = null;
  try {
    // The server runs helper processes; stop the whole group, not just the first one.
    if (process.platform === 'win32') spawn('taskkill', ['/pid', String(pid), '/T', '/F'], { windowsHide: true });
    else process.kill(-pid, 'SIGTERM');
  } catch (e) { try { process.kill(pid); } catch (e2) {} }
}

function runCron() {
  const bin = phpBinary();
  if (!bin) return;
  const child = spawn(bin, phpArgs().concat([path.join(appDir, 'cron.php')]), { cwd: appDir, env: phpEnv(), stdio: 'ignore', windowsHide: true });
  child.on('error', () => {});
}

function isLocal(url) { return url.startsWith(baseUrl + '/') || url === baseUrl; }

/* ---- the start-up window ----
   A small window with the icon, the wordmark and a progress bar, shown the moment the app starts and
   closed when the main window has finished loading. Each step below is a real one, reported as it completes. */
const splashShownAt = Date.now();
function createSplash() {
  splash = new BrowserWindow({
    width: 520, height: 320, frame: false, resizable: false, maximizable: false, minimizable: false, fullscreenable: false,
    center: true, show: false, skipTaskbar: false, backgroundColor: '#0e1030', title: 'Telemetry is starting',
    webPreferences: { contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  splash.setMenuBarVisibility(false);
  const fonts = path.join(appDir, 'plugin', 'assets', 'vendor');
  splash.loadFile(path.join(__dirname, 'splash.html'), { query: { v: require('./package.json').version, fonts: fs.existsSync(fonts) ? require('url').pathToFileURL(fonts).href : '' } });
  splash.once('ready-to-show', () => { if (splash) splash.show(); });
  splash.on('closed', () => { splash = null; });
}
function progress(pct, text, next) {
  if (!splash || splash.isDestroyed()) return;
  splash.webContents.executeJavaScript('window.setProgress && window.setProgress(' + Number(pct) + ', ' + JSON.stringify(text || '') + ', ' + Number(next || pct) + ')').catch(() => {});
}
function closeSplash() { if (splash && !splash.isDestroyed()) splash.close(); splash = null; }

function createWindow(withSplash) {
  win = new BrowserWindow({
    width: 1440, height: 940, minWidth: 1000, minHeight: 640, title: 'Telemetry', backgroundColor: '#0e1030', show: !withSplash,
    webPreferences: { contextIsolation: true, nodeIntegration: false, sandbox: true },
  });
  win.webContents.setWindowOpenHandler(({ url }) => {
    // Feed links and outside links open in the normal browser; app pages stay in the app.
    if (isLocal(url) && /\/wp-admin\/admin\.php/.test(url)) return { action: 'allow' };
    shell.openExternal(url);
    return { action: 'deny' };
  });
  win.webContents.on('will-navigate', (e, url) => {
    if (!isLocal(url)) { e.preventDefault(); shell.openExternal(url); }
  });
  win.on('page-title-updated', (e) => e.preventDefault());
  win.on('closed', () => { win = null; closeSplash(); });
  if (withSplash) {
    // Show the main window only once its first screen has drawn, then take the start-up window away.
    let revealed = false;
    const reveal = () => {
      if (revealed || !win) return;
      revealed = true;
      progress(100, 'Ready');
      const wait = Math.max(350, 1200 - (Date.now() - splashShownAt));   // long enough to be seen, never a flash
      setTimeout(() => { if (win) { win.show(); win.focus(); } closeSplash(); }, wait);
    };
    win.webContents.once('did-start-loading', () => progress(72, 'Loading the screens', 96));
    win.webContents.once('dom-ready', () => progress(90, 'Almost there', 99));
    win.webContents.once('did-finish-load', reveal);
    win.webContents.once('did-fail-load', reveal);
    setTimeout(reveal, 20000);   // never leave the app hidden behind a stuck start-up window
  }
  win.loadURL(baseUrl + '/');
}

function wireContents(w) {
  const wc = w.webContents;
  // A page with unsaved changes asks the browser to confirm leaving. Electron shows no prompt of its own,
  // so without this the window would silently refuse to change page or close.
  wc.on('will-prevent-unload', (e) => {
    const auto = process.env.TELEMETRY_TEST_LEAVE;   // used only by the automated test
    const choice = auto !== undefined ? Number(auto) : dialog.showMessageBoxSync(w, {
      type: 'question', buttons: ['Leave without saving', 'Stay'], defaultId: 1, cancelId: 1,
      message: 'You have unsaved changes.', detail: 'If you leave this screen now, they will be lost.',
    });
    if (choice === 0) e.preventDefault();
  });
  // Right-click menu: Electron has none by default, so copy and paste would be keyboard-only.
  wc.on('context-menu', (e, p) => {
    const items = [];
    if (p.linkURL) items.push({ label: 'Copy Link', click: () => require('electron').clipboard.writeText(p.linkURL) }, { type: 'separator' });
    if (p.isEditable) items.push({ role: 'undo' }, { role: 'redo' }, { type: 'separator' }, { role: 'cut' }, { role: 'copy' }, { role: 'paste' }, { role: 'selectAll' });
    else if (p.selectionText) items.push({ role: 'copy' }, { role: 'selectAll' });
    if (!items.length) return;
    if (items[items.length - 1].type === 'separator') items.pop();
    Menu.buildFromTemplate(items).popup({ window: w });
  });
}

// Keep the log files from growing forever: start each one fresh once it passes 2 MB.
function trimLogs() {
  for (const f of ['server.log', 'php-errors.log']) {
    const file = path.join(dataDir, f);
    try { if (fs.statSync(file).size > 2 * 1024 * 1024) { fs.renameSync(file, file + '.old'); } } catch (e) {}
  }
}

function buildMenu() {
  const mac = process.platform === 'darwin';
  const go = (q) => () => win && win.loadURL(baseUrl + '/wp-admin/admin.php?page=xmltv-generator' + q);
  const template = [
    ...(mac ? [{ role: 'appMenu' }] : []),
    { label: 'File', submenu: [
      { label: 'Open Data Folder', click: () => shell.openPath(dataDir) },
      { type: 'separator' }, mac ? { role: 'close' } : { role: 'quit' },
    ] },
    { role: 'editMenu' },
    { label: 'View', submenu: [
      { label: 'Home', accelerator: 'CmdOrCtrl+0', click: go('&view=home') },
      { label: 'Schedule', accelerator: 'CmdOrCtrl+1', click: go('') },
      { label: 'Guide Grid', accelerator: 'CmdOrCtrl+2', click: go('&view=grid') },
      { label: 'Library', accelerator: 'CmdOrCtrl+3', click: go('&view=library') },
      { label: 'Health', accelerator: 'CmdOrCtrl+4', click: go('&view=health') },
      { type: 'separator' }, { role: 'reload' }, { role: 'resetZoom' }, { role: 'zoomIn' }, { role: 'zoomOut' },
      { type: 'separator' }, { role: 'togglefullscreen' }, { role: 'toggleDevTools' },
    ] },
    { role: 'windowMenu' },
    { label: 'Help', submenu: [{ label: 'Telemetry Help', click: go('&view=manual') }, { type: 'separator' }, ...updater.menuItems()] },
  ];
  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

if (!app.requestSingleInstanceLock()) {
  app.quit();
} else {
  app.on('second-instance', () => { if (win && win.isVisible()) { if (win.isMinimized()) win.restore(); win.focus(); } else if (splash) splash.focus(); });
  app.whenReady().then(async () => {
    try {
      createSplash();
      progress(8, 'Starting the built-in server', 45);
      await startServer();
      progress(48, 'Opening your schedules', 68);
      await session.defaultSession.cookies.set({ url: baseUrl, name: 'tm_key', value: KEY, httpOnly: true, sameSite: 'strict' });
      buildMenu();
      createWindow(true);
      updater.start(() => (win && !win.isDestroyed() ? win : null));
      setTimeout(runCron, 60 * 1000);
      cronTimer = setInterval(runCron, 60 * 60 * 1000);
    } catch (err) {
      closeSplash();
      dialog.showErrorBox('Telemetry could not start', String(err && err.message ? err.message : err));
      app.quit();
    }
  });
  app.on('browser-window-created', (e, w) => wireContents(w));
  app.on('activate', () => { if (!win && php) createWindow(); });
  app.on('window-all-closed', () => app.quit());
  // Stop the server only once quitting is certain: a quit can still be cancelled by "Stay" on unsaved changes.
  app.on('will-quit', stopServer);
  process.on('exit', stopServer);
  ['SIGINT', 'SIGTERM', 'SIGHUP'].forEach((sig) => process.on(sig, () => { stopServer(); app.exit(0); }));
}
