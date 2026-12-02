<?php
/** Automation settings: Telegram daily alert, Google Sheets daily copy, WhatsApp message templates. Admin only. */
if (!defined('RG_APP')) { http_response_code(403); exit; }
if (auto_setting('sheets_secret') === '') set_app_setting('sheets_secret', bin2hex(random_bytes(16)));
$tgToken = auto_setting('tg_token'); $tgChat = auto_setting('tg_chat_id');
$tgMasked = $tgToken === '' ? '' : substr($tgToken, 0, strpos($tgToken, ':') ?: 6) . ':••••••••' . substr($tgToken, -4);
$script = str_replace('__SECRET__', auto_setting('sheets_secret'), (string)@file_get_contents(APP_ROOT . '/docs/google-sheets-sync.gs'));
$logRows = $pdo->query('SELECT * FROM automation_log ORDER BY id DESC LIMIT 30')->fetchAll();
$lastOk = auto_setting('last_sheets_ok') ?: app_setting('last_sheets_ok');
$on = fn(string $k) => auto_setting($k) === '1';
$preview = daily_digest_text($pdo);
?>
<div class="page-heading"><div><div class="eyebrow">AUTOMATION · v9</div><h1>Alerts & daily Google Sheets copy</h1><p>The app checks every 10 minutes while it is open<?= IS_DESKTOP ? '' : ' (in the web version: whenever someone opens the dashboard)' ?>. Nothing here sends messages to customers by itself.</p></div><span class="date-chip">◷ <?= date('d M Y, h:i A') ?></span></div>
<div class="inventory-stats">
  <div class="metric-card"><div class="metric-top"><span>Telegram daily alert</span><span class="metric-icon <?= $on('tg_enabled') ? 'mint' : 'peach' ?>">✈</span></div><strong><?= $on('tg_enabled') ? 'On · ' . h(auto_setting('alert_time')) : 'Off' ?></strong><small><?= $tgChat !== '' ? 'Connected to ' . h(app_setting('tg_chat_name') ?: 'chat ' . $tgChat) : 'Not connected yet' ?></small></div>
  <div class="metric-card"><div class="metric-top"><span>Google Sheets copy</span><span class="metric-icon <?= $on('sheets_enabled') ? 'mint' : 'peach' ?>">▦</span></div><strong><?= $on('sheets_enabled') ? 'On · ' . h(auto_setting('sheets_time')) : 'Off' ?></strong><small><?= $lastOk ? 'Last copy ' . h(date('d M, h:i A', strtotime($lastOk))) : 'No copy yet' ?></small></div>
  <div class="metric-card"><div class="metric-top"><span>Local backups</span><span class="metric-icon sky">▤</span></div><strong>Daily</strong><small>Automatic, on this computer (Backup & recovery)</small></div>
</div>

<form method="post" class="products-layout"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_automation">
<section class="panel product-form-panel"><div class="panel-head"><div><h3>1 · Telegram alert to your phone</h3><p>Every morning: low stock, expired and expiring items, loan instalments, important dates, customer and supplier dues.</p></div><span class="panel-icon">✈</span></div>
  <ol class="steps-list">
    <li>In Telegram, open <b>@BotFather</b>, send <code>/newbot</code>, choose any name. It replies with a <b>token</b>.</li>
    <li>Paste the token below. Then open your new bot in Telegram and press <b>Start</b>.</li>
    <li>Press <b>Connect</b> below. You will get a test message.</li>
  </ol>
  <div class="form-grid">
    <label class="span-2">Bot token<input name="tg_token" form="tgConnect" autocomplete="off" placeholder="<?= h($tgMasked ?: '123456789:ABCdef…') ?>"></label>
    <div class="span-2 form-end"><button class="btn secondary" form="tgConnect">Connect</button><?php if ($tgChat !== ''): ?><button class="btn secondary" form="tgTest">Send test</button><button class="btn secondary" form="tgNow">Send today's alert now</button><?php endif; ?></div>
    <label class="check span-2"><input type="checkbox" name="tg_enabled" value="1" <?= $on('tg_enabled') ? 'checked' : '' ?> <?= $tgChat === '' ? 'disabled' : '' ?>> Send the alert every day</label>
    <label>At (time)<input type="time" name="alert_time" value="<?= h(auto_setting('alert_time')) ?>"></label>
    <label>Look ahead (days) for loans and dates<input type="number" name="alert_days" min="1" max="60" value="<?= (int)auto_setting('alert_days') ?>"></label>
    <label>Warn about expiry within (days)<input type="number" name="expiry_days" min="1" max="365" value="<?= (int)auto_setting('expiry_days') ?>"></label>
  </div>
  <details class="inline-edit"><summary>Preview today's alert</summary><pre class="code-box"><?= h($preview) ?></pre></details>
</section>

<section class="panel categories-panel"><div class="panel-head"><div><h3>2 · Daily copy to Google Sheets</h3><p>Products, sales, dues, purchases, expenses, loans, cash closings and reminders, refreshed every day.</p></div><span class="panel-icon">▦</span></div>
  <ol class="steps-list">
    <li>Make a new Google Sheet (<b>sheets.new</b>), then <b>Extensions → Apps Script</b>.</li>
    <li>Delete what is there and paste the script below (it already has your secret).</li>
    <li><b>Deploy → New deployment → Web app</b>. Execute as <b>Me</b>, access <b>Anyone</b>. Copy the web-app URL.</li>
    <li>Paste the URL here, tick “Copy every day”, save, then press <b>Copy now</b>.</li>
  </ol>
  <details class="inline-edit"><summary>Show the script to paste</summary><textarea class="code-box" rows="12" readonly onclick="this.select()"><?= h($script) ?></textarea><small>Keep this script private: it contains your secret.</small></details>
  <div class="form-stack">
    <label>Web-app address<input name="sheets_url" value="<?= h(auto_setting('sheets_url')) ?>" placeholder="https://script.google.com/macros/s/…/exec"></label>
    <label class="check"><input type="checkbox" name="sheets_enabled" value="1" <?= $on('sheets_enabled') ? 'checked' : '' ?>> Copy every day</label>
    <label>At (time)<input type="time" name="sheets_time" value="<?= h(auto_setting('sheets_time')) ?>"></label>
    <div class="form-end"><?php if (auto_setting('sheets_url') !== ''): ?><button class="btn secondary" form="sheetsNow">Copy now</button><?php endif; ?><button class="btn secondary" form="newSecret" onclick="return confirm('Make a new secret? You will have to paste the script into Google again.')">New secret</button></div>
  </div>
</section>

<section class="panel inventory-table-panel" style="grid-column:1/-1"><div class="panel-head"><div><h3>3 · WhatsApp messages</h3><p>Used by the WhatsApp buttons on Reminders, Customers and Loans. Placeholders: {name} {amount} {date} {title} {shop}. Messages open in WhatsApp ready to send — you check and press send.</p></div><span class="panel-icon">✆</span></div>
  <div class="form-grid">
    <label>To a customer who owes us<textarea name="tpl_customer" rows="3"><?= h(template('tpl_customer')) ?></textarea></label>
    <label>To a supplier we owe<textarea name="tpl_supplier" rows="3"><?= h(template('tpl_supplier')) ?></textarea></label>
    <label>To a lender (instalment)<textarea name="tpl_lender" rows="3"><?= h(template('tpl_lender')) ?></textarea></label>
    <label>Important date contact<textarea name="tpl_reminder" rows="3"><?= h(template('tpl_reminder')) ?></textarea></label>
    <p class="span-2 field-help">Empty a box and save to go back to the standard message.</p>
    <div class="span-2 form-end"><button class="btn primary">Save automation settings →</button></div>
  </div>
</section>
</form>

<form id="tgConnect" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="telegram_connect"></form>
<form id="tgTest" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="telegram_test"></form>
<form id="tgNow" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="run_automation_now"><input type="hidden" name="what" value="digest"></form>
<form id="sheetsNow" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="run_automation_now"><input type="hidden" name="what" value="sheets"></form>
<form id="newSecret" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="new_sheets_secret"></form>

<section class="panel inventory-table-panel"><h3>Automation log</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>WHEN</th><th>TASK</th><th>RESULT</th><th>DETAILS</th></tr></thead><tbody>
<?php if (!$logRows): ?><tr><td colspan="4" class="no-results">Nothing has run yet.</td></tr><?php else: foreach ($logRows as $r): ?>
  <tr><td><?= h(fmt_dt($r['created_at'])) ?></td><td><?= h(['telegram' => 'Telegram', 'sheets' => 'Google Sheets'][$r['task']] ?? $r['task']) ?></td><td><b class="<?= $r['status'] === 'ok' ? 'paid-text' : 'due-text' ?>"><?= $r['status'] === 'ok' ? 'OK' : 'Failed' ?></b></td><td><?= h($r['message']) ?></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div></section>
