'use strict';
/**
 * Checks the desktop wrapper without Electron: starts the PHP server the way the app does, with the data
 * folder outside the app, signs in, makes sure data files are not served, and runs the scheduler once.
 * Run on the build machines before packaging:  node test-server.js
 */
const os = require('os');
const fs = require('fs');
const path = require('path');
const http = require('http');
const { execFileSync } = require('child_process');
const srv = require('./server');

let failed = 0, passed = 0;
const check = (ok, name, detail = '') => { if (ok) passed++; else { failed++; console.log('  FAIL: ' + name + ' ' + detail); } };

function request(url, { method = 'GET', body = null, cookie = '' } = {}) {
  return new Promise((resolve, reject) => {
    const u = new URL(url);
    const req = http.request({ hostname: u.hostname, port: u.port, path: u.pathname + u.search, method,
      headers: { ...(cookie ? { Cookie: cookie } : {}), ...(body ? { 'Content-Type': 'application/x-www-form-urlencoded', 'Content-Length': Buffer.byteLength(body) } : {}) } },
    (res) => { let d = ''; res.setEncoding('utf8'); res.on('data', (c) => (d += c)); res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: d })); });
    req.on('error', reject); if (body) req.write(body); req.end();
  });
}

(async () => {
  const dataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'rg-desktop-'));
  const p = srv.resolvePaths({ resourcesPath: null, devRoot: __dirname, dataDir });
  console.log('PHP: ' + p.php + '\nApp: ' + p.appRoot + '\nData: ' + dataDir);
  const ini = srv.writePhpIni(p);
  const mods = execFileSync(p.php, ['-c', ini, '-m']).toString().toLowerCase().split(/\r?\n/);
  for (const m of ['pdo_sqlite', 'mbstring', 'curl', 'openssl', 'session', 'ctype', 'filter']) check(mods.includes(m), 'PHP has ' + m);

  const s = await srv.startServer(p);
  try {
    let r = await request(s.url + '?page=login');
    check(r.status === 200 && r.body.includes('Sign in'), 'login page served', String(r.status));
    const cookie = (r.headers['set-cookie'] || []).map((c) => c.split(';')[0]).join('; ');
    const csrf = (r.body.match(/name="csrf" value="([0-9a-f]+)"/) || [])[1] || '';
    r = await request(s.url, { method: 'POST', cookie, body: new URLSearchParams({ action: 'login', csrf, username: 'admin', password: 'ChangeMe123!' }).toString() });
    check(r.status === 302 && /page=account/.test(r.headers.location || ''), 'first sign-in asks for a new password', r.status + ' ' + r.headers.location);
    check(fs.existsSync(path.join(p.storageDir, 'rayan_grocery.sqlite')), 'database created in the data folder (outside the app)');
    for (const bad of ['storage/rayan_grocery.sqlite', 'includes/bootstrap.php', 'automation.php', 'pages/loans.php', 'docs/google-sheets-sync.gs']) {
      r = await request(s.url + bad); check(r.status === 404, bad + ' not served', String(r.status));
    }
    r = await request(s.url + 'assets/style.css'); check(r.status === 200, 'assets served');
    const res = await srv.runAutomation(p, s.ini);
    check(res && res.ok === true, 'scheduler run (php automation.php) works', JSON.stringify(res));
    check(fs.readdirSync(path.join(p.storageDir, 'backups')).some((f) => f.endsWith('.sqlite')), 'daily backup made by the scheduler');
    if (process.env.RG_TEST_NETWORK) {
      const out = execFileSync(p.php, ['-c', ini, '-r', '$c=curl_init("https://api.telegram.org/");curl_setopt($c,CURLOPT_RETURNTRANSFER,1);curl_setopt($c,CURLOPT_NOBODY,1);$ok=curl_exec($c)!==false;echo $ok?"ok":curl_error($c);']).toString();
      check(out === 'ok', 'HTTPS works with the bundled certificates', out);
    }
  } finally { s.stop(); }
  console.log(`== Desktop wrapper: ${passed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
