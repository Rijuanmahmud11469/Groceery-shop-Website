/**
 * Rayan's Grocery — daily copy to Google Sheets.
 *
 * HOW TO USE (one time, about 5 minutes):
 *  1. Create a new Google Sheet (sheets.new). Name it e.g. "Rayan's Grocery — daily copy".
 *  2. Extensions → Apps Script. Delete what is there and paste this whole file.
 *     (The copy shown in the app's Automation page already has your secret filled in.)
 *  3. Click Deploy → New deployment → type "Web app".
 *       Execute as: Me          Who has access: Anyone
 *     Click Deploy, allow access, and copy the "Web app URL" (ends in /exec).
 *  4. Paste that URL in the app: Automation → Google Sheets → Web-app address. Save, then "Copy now".
 *
 * "Anyone" only means the app can reach this address without a Google sign-in. Nobody can read your
 * sheet through it, and nothing is written unless the request carries the secret below.
 */
const SECRET = '__SECRET__';

function doPost(e) {
  const lock = LockService.getScriptLock();
  if (!lock.tryLock(60000)) return reply({ ok: false, error: 'Busy, try again in a minute.' });
  try {
    const data = JSON.parse(e.postData.contents);
    if (!data || data.secret !== SECRET || SECRET === '__SECRET__') return reply({ ok: false, error: 'Wrong secret. Copy the script again from the app.' });
    const book = SpreadsheetApp.getActiveSpreadsheet();
    const names = Object.keys(data.sheets || {});
    names.forEach(function (name) {
      const rows = data.sheets[name];
      let sheet = book.getSheetByName(name) || book.insertSheet(name);
      sheet.clearContents();
      if (!rows || !rows.length) return;
      const width = rows.reduce(function (m, r) { return Math.max(m, r.length); }, 0);
      const grid = rows.map(function (r) { const c = r.slice(); while (c.length < width) c.push(''); return c; });
      sheet.getRange(1, 1, grid.length, width).setValues(grid);
      sheet.getRange(1, 1, 1, width).setFontWeight('bold');
      sheet.setFrozenRows(1);
    });
    const summary = book.getSheetByName('Summary');
    if (summary) book.setActiveSheet(summary), book.moveActiveSheet(1);
    return reply({ ok: true, sheets: names.length, at: new Date().toISOString() });
  } catch (err) {
    return reply({ ok: false, error: String(err && err.message || err) });
  } finally {
    lock.releaseLock();
  }
}

function doGet() {
  return reply({ ok: true, message: "Rayan's Grocery sync is deployed. The app sends data here with POST." });
}

function reply(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
