'use strict';
/**
 * Rayan's Grocery — desktop app (macOS and Windows).
 * Runs the same PHP app as the web version on this computer only (127.0.0.1), keeps all data in the
 * user's application-data folder, and runs the daily automation every 10 minutes while open.
 */
const { app, BrowserWindow, Menu, shell, dialog, Notification, Tray, nativeImage } = require('electron');
const path = require('path');
const fs = require('fs');
const srv = require('./server');

const APP_TITLE = "Rayan's Grocery";
let win = null, server = null, stopScheduler = null, paths = null, tray = null, quitting = false;

// Build-machine check: RG_SMOKE_TEST=1 opens the packaged app with a throwaway data folder, confirms the
// sign-in page loads from the bundled PHP, and exits 0 (or 1 on failure).
const SMOKE = process.env.RG_SMOKE_TEST === '1';
if (SMOKE) app.setPath('userData', fs.mkdtempSync(path.join(require('os').tmpdir(), 'rg-smoke-')));
const gotLock = SMOKE || app.requestSingleInstanceLock();
if (!gotLock) app.quit();
app.on('second-instance', () => { if (win) { if (win.isMinimized()) win.restore(); win.show(); win.focus(); } });

function dataDir() { return path.join(app.getPath('userData')); }

function openExternalSafely(url) {
  if (/^(https?:|mailto:|tel:|whatsapp:)/i.test(url)) shell.openExternal(url);
}

function createWindow() {
  win = new BrowserWindow({
    width: 1400, height: 900, minWidth: 1000, minHeight: 640, title: APP_TITLE, show: false,
    icon: path.join(__dirname, 'build', 'icon.png'),
    webPreferences: { contextIsolation: true, nodeIntegration: false, sandbox: true, spellcheck: false },
  });
  win.once('ready-to-show', () => win.show());
  win.on('page-title-updated', (e) => { e.preventDefault(); win.setTitle(APP_TITLE); });
  // On Windows closing the window keeps the app running in the tray so alerts and the daily copy still happen.
  win.on('close', (e) => {
    if (!quitting && process.platform === 'win32' && tray) { e.preventDefault(); win.hide(); }
  });
  win.on('closed', () => { win = null; });
  win.loadURL(server.url);
  if (SMOKE) {
    setTimeout(() => { console.log('SMOKE FAIL: timeout'); app.exit(2); }, 60000);
    win.webContents.once('did-finish-load', async () => {
      const text = await win.webContents.executeJavaScript('document.body.innerText');
      const ok = text.includes('Sign in');
      console.log(ok ? 'SMOKE OK: sign-in page loaded from ' + server.url : 'SMOKE FAIL: ' + text.slice(0, 300));
      quitting = true; server.stop(); app.exit(ok ? 0 : 1);
    });
  }
}

function notify(title, body) {
  if (Notification.isSupported()) new Notification({ title, body }).show();
}

async function runNow(flag, label) {
  const r = await srv.runAutomation(paths, server.ini, flag);
  const res = (r && r.results) || {};
  const key = flag === '--digest' ? 'digest' : 'sheets';
  if (res[key] === 'ok') dialog.showMessageBox({ type: 'info', message: label + ' done.' });
  else dialog.showMessageBox({ type: 'warning', message: label + ' did not work', detail: String(res[key] || r.error || 'Turn it on in Alerts & Google Sheets first.') });
}

function buildMenu() {
  const isMac = process.platform === 'darwin';
  const openAtLogin = app.getLoginItemSettings().openAtLogin;
  const template = [
    ...(isMac ? [{ role: 'appMenu' }] : []),
    { label: 'File', submenu: [
      { label: 'Open data folder', click: () => shell.openPath(paths.dataDir) },
      { label: 'Open backups folder', click: () => { const b = path.join(paths.storageDir, 'backups'); fs.mkdirSync(b, { recursive: true }); shell.openPath(b); } },
      { type: 'separator' },
      { label: 'Send Telegram alert now', click: () => runNow('--digest', 'Telegram alert') },
      { label: 'Copy to Google Sheets now', click: () => runNow('--sheets', 'Google Sheets copy') },
      { type: 'separator' },
      { label: 'Open at login', type: 'checkbox', checked: openAtLogin, click: (item) => app.setLoginItemSettings({ openAtLogin: item.checked, openAsHidden: true }) },
      { type: 'separator' },
      isMac ? { role: 'close' } : { label: 'Quit', accelerator: 'Ctrl+Q', click: () => { quitting = true; app.quit(); } },
    ] },
    { role: 'editMenu' },
    { label: 'View', submenu: [{ role: 'reload' }, { type: 'separator' }, { role: 'resetZoom' }, { role: 'zoomIn' }, { role: 'zoomOut' }, { type: 'separator' }, { role: 'togglefullscreen' }] },
    { role: 'windowMenu' },
    { label: 'Help', submenu: [
      { label: 'Print current page', accelerator: 'CmdOrCtrl+P', click: () => win && win.webContents.print() },
      { label: 'About', click: () => dialog.showMessageBox({ type: 'info', message: APP_TITLE + ' ' + app.getVersion(), detail: 'Your data is stored only on this computer:\n' + paths.storageDir }) },
    ] },
  ];
  Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}

function buildTray() {
  if (process.platform !== 'win32') return;   // macOS keeps running in the Dock
  const img = nativeImage.createFromPath(path.join(__dirname, 'build', 'icon.png')).resize({ width: 16, height: 16 });
  tray = new Tray(img);
  tray.setToolTip(APP_TITLE + ' — alerts keep running');
  tray.setContextMenu(Menu.buildFromTemplate([
    { label: 'Open ' + APP_TITLE, click: () => (win ? win.show() : createWindow()) },
    { type: 'separator' },
    { label: 'Quit', click: () => { quitting = true; app.quit(); } },
  ]));
  tray.on('click', () => (win ? win.show() : createWindow()));
}

app.whenReady().then(async () => {
  if (!gotLock) return;
  paths = srv.resolvePaths({ resourcesPath: process.resourcesPath, devRoot: __dirname, dataDir: dataDir() });
  try {
    server = await srv.startServer(paths, (line) => process.env.RG_DEBUG && process.stdout.write(line));
  } catch (e) {
    if (SMOKE) { console.log('SMOKE FAIL: ' + e.message); app.exit(1); return; }
    dialog.showErrorBox(APP_TITLE + ' could not start', e.message + '\n\nData folder: ' + paths.dataDir);
    app.exit(1); return;
  }
  buildMenu(); buildTray(); createWindow();
  let lastError = '';
  stopScheduler = srv.startScheduler(paths, server.ini, 10, (r) => {
    const res = (r && r.results) || {};
    const errs = Object.entries(res).filter(([, v]) => v !== 'ok').map(([k, v]) => (k === 'digest' ? 'Telegram: ' : 'Google Sheets: ') + v);
    if (r && r.ok === false) errs.push(r.error);
    const msg = errs.join('\n');
    if (msg && msg !== lastError) notify(APP_TITLE + ' — automation problem', msg.slice(0, 200));
    lastError = msg;
  });
  // If PHP stops unexpectedly, restart it once and reload.
  const watch = (s, restarts) => s.proc.on('exit', async () => {
    if (quitting) return;
    if (restarts >= 3) { dialog.showErrorBox(APP_TITLE, 'The shop server keeps stopping. Quit and open the app again. Details are in server.log in the data folder.'); return; }
    try { server = await srv.startServer(paths); watch(server, restarts + 1); if (win) win.loadURL(server.url); }
    catch (e) { dialog.showErrorBox(APP_TITLE, 'The shop server stopped: ' + e.message); }
  });
  watch(server, 0);
});

// Every window (the main one and any it opens, such as a printed invoice): shop pages stay in the app;
// WhatsApp, Telegram and Google links open in the normal browser or app.
app.on('web-contents-created', (_e, contents) => {
  const inApp = (url) => server && url.startsWith(new URL(server.url).origin);
  let loaded = false;
  contents.on('did-finish-load', () => { loaded = true; });
  contents.setWindowOpenHandler(({ url }) => {
    if (inApp(url)) return { action: 'allow', overrideBrowserWindowOptions: { width: 900, height: 1000, autoHideMenuBar: true, webPreferences: { contextIsolation: true, nodeIntegration: false, sandbox: true } } };
    openExternalSafely(url); return { action: 'deny' };
  });
  const guard = (e, url) => {
    if (inApp(url)) return;
    e.preventDefault(); openExternalSafely(url);
    // A window opened only to reach WhatsApp (the shop page redirects there) would stay blank: close it.
    const w = BrowserWindow.fromWebContents(contents);
    if (w && w !== win && !loaded) w.close();
  };
  contents.on('will-navigate', guard);
  contents.on('will-redirect', guard);
});

app.on('activate', () => { if (!win && server) createWindow(); else if (win) win.show(); });
app.on('window-all-closed', () => { if (process.platform !== 'darwin' && !tray) app.quit(); });
app.on('before-quit', () => { quitting = true; if (stopScheduler) stopScheduler(); if (server) server.stop(); });
