<?php
/**
 * Rayan's Grocery — automation (v9): daily Telegram alert to the owner and a daily copy to Google Sheets.
 *
 * run_automation() is called every few minutes by the desktop app (automation.php) and opportunistically
 * by the web app. Each task runs at most once per day, after its configured time, and records its result
 * in automation_log. Nothing here ever changes shop data.
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const AUTOMATION_DEFAULTS = [
    'tg_enabled' => '0', 'tg_token' => '', 'tg_chat_id' => '', 'alert_time' => '09:00', 'alert_days' => '7', 'expiry_days' => '30',
    'sheets_enabled' => '0', 'sheets_url' => '', 'sheets_secret' => '', 'sheets_time' => '21:30',
];
function auto_setting(string $key): string { return app_setting($key, AUTOMATION_DEFAULTS[$key] ?? ''); }

function automation_log_add(string $task, string $status, string $message): void {
    try {
        $pdo = db();
        $pdo->prepare('INSERT INTO automation_log(task,status,message) VALUES(?,?,?)')->execute([$task, $status, mb_substr($message, 0, 1000)]);
        $pdo->exec('DELETE FROM automation_log WHERE id NOT IN (SELECT id FROM automation_log ORDER BY id DESC LIMIT 500)');
    } catch (Throwable $e) { /* logging must never break anything */ }
}

/** HTTP request with curl when available, otherwise PHP streams. Returns [status code, body, error]. */
function http_request(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 30): array {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => $headers]);
        // A real POST (not CUSTOMREQUEST): Google Apps Script answers a POST with a 302 that must be followed with GET.
        if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body ?? ''); }
        elseif ($method !== 'GET') curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? 'Could not connect (check the internet connection): ' . curl_error($ch) : '';
        curl_close($ch);
        return [$code, $resp === false ? '' : (string)$resp, $err];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $code = (int)$m[1];
    return [$code, $resp === false ? '' : $resp, $resp === false ? 'Could not connect (check the internet connection).' : ''];
}

// ---------------------------------------------------------------- Telegram
function telegram_api(string $token, string $method): string {
    $base = getenv('RG_TELEGRAM_API') ?: 'https://api.telegram.org';   // overridable for automated tests
    return rtrim($base, '/') . '/bot' . $token . '/' . $method;
}
/** Sends text (split into ≤4000-character parts). Returns '' on success or the reason it failed. */
function telegram_send(string $text, ?string $token = null, ?string $chatId = null): string {
    $token = $token ?? auto_setting('tg_token'); $chatId = $chatId ?? auto_setting('tg_chat_id');
    if ($token === '' || $chatId === '') return 'Telegram is not set up yet (bot token and chat are needed).';
    foreach (str_split_unicode($text, 4000) as $part) {
        [$code, $body, $err] = http_request('POST', telegram_api($token, 'sendMessage'), json_encode(['chat_id' => $chatId, 'text' => $part, 'disable_web_page_preview' => true], JSON_UNESCAPED_UNICODE), ['Content-Type: application/json']);
        $json = json_decode($body, true);
        if ($err !== '') return $err;
        if ($code !== 200 || empty($json['ok'])) return 'Telegram refused the message: ' . ($json['description'] ?? ('HTTP ' . $code));
    }
    return '';
}
/** Reads the bot's recent messages and returns [chat id, name] of whoever last wrote to it. */
function telegram_find_chat(string $token): array {
    [$code, $body, $err] = http_request('GET', telegram_api($token, 'getUpdates'));
    if ($err !== '') throw new RuntimeException($err);
    $json = json_decode($body, true);
    if ($code !== 200 || empty($json['ok'])) throw new RuntimeException('Telegram did not accept the bot token: ' . ($json['description'] ?? ('HTTP ' . $code)));
    foreach (array_reverse($json['result'] ?? []) as $u) {
        $chat = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? null;
        if ($chat && isset($chat['id'])) return [(string)$chat['id'], trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? '')) ?: ($chat['title'] ?? $chat['username'] ?? '')];
    }
    throw new RuntimeException('No message found. Open your bot in Telegram, press Start (or send "hi"), then try again.');
}
function str_split_unicode(string $s, int $len): array {
    if (mb_strlen($s) <= $len) return [$s];
    $parts = []; $lines = explode("\n", $s); $cur = '';
    foreach ($lines as $line) {
        if (mb_strlen($cur) + mb_strlen($line) + 1 > $len && $cur !== '') { $parts[] = $cur; $cur = ''; }
        $cur .= ($cur === '' ? '' : "\n") . mb_substr($line, 0, $len);
    }
    if ($cur !== '') $parts[] = $cur;
    return $parts;
}

/** The daily alert text for the owner. Returns '' if there is nothing to report. */
function daily_digest_text(PDO $pdo): string {
    $days = max(1, (int)auto_setting('alert_days')); $expiryDays = max(1, (int)auto_setting('expiry_days'));
    $a = attention_list($pdo, $days, $expiryDays);
    $shop = setting()['shop_name'] ?: APP_NAME;
    $y = date('Y-m-d', strtotime('-1 day'));
    $ySales = sum_of($pdo, 'SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at)=?', [$y]);
    $L = ["🛒 {$shop} — " . date('d M Y'), "Yesterday's sales: ৳" . number_format($ySales, 2)];
    $section = function (string $title, array $lines) use (&$L) { if ($lines) { $L[] = ''; $L[] = $title; foreach (array_slice($lines, 0, 25) as $l) $L[] = '• ' . $l; if (count($lines) > 25) $L[] = '• … and ' . (count($lines) - 25) . ' more'; } };
    $section('📉 Low stock (' . count($a['low_stock']) . ')', array_map(fn($p) => $p['name'] . ': ' . qty_fmt((float)$p['stock_qty']) . ' ' . $p['unit'] . ' left (minimum ' . qty_fmt((float)$p['min_stock']) . ')', $a['low_stock']));
    $section('⛔ Expired stock (' . count($a['expired']) . ')', array_map(fn($b) => $b['name'] . ': ' . qty_fmt((float)$b['quantity_remaining']) . ' ' . $b['unit'] . ', expired ' . date('d M', strtotime($b['expiry_date'])), $a['expired']));
    $section('⏳ Expiring within ' . $expiryDays . ' days (' . count($a['expiring']) . ')', array_map(fn($b) => $b['name'] . ': ' . qty_fmt((float)$b['quantity_remaining']) . ' ' . $b['unit'] . ', expires ' . date('d M', strtotime($b['expiry_date'])), $a['expiring']));
    $section('🏦 Loan instalments (' . count($a['loans']) . ')', array_map(fn($l) => $l['lender_name'] . ': ৳' . number_format((float)$l['next_amount'], 2) . ' ' . due_label($l['days']) . ' (' . date('d M', strtotime($l['next_due_date'])) . ')', $a['loans']));
    $section('📅 Important dates (' . count($a['dates']) . ')', array_map(fn($r) => $r['title'] . ' — ' . due_label($r['days']) . ' (' . date('d M', strtotime($r['due_date'])) . ')' . ((float)$r['amount'] > 0 ? ', ৳' . number_format((float)$r['amount'], 2) : ''), $a['dates']));
    $custDue = array_sum(array_map(fn($c) => (float)$c['due'], $a['customers']));
    $suppDue = array_sum(array_map(fn($s) => (float)$s['due'], $a['suppliers']));
    if ($custDue > 0) $section('💰 Customers owe ৳' . number_format($custDue, 2) . ' (' . count($a['customers']) . ' customers)', array_map(fn($c) => $c['customer_name'] . ': ৳' . number_format((float)$c['due'], 2) . ' (' . $c['days_owed'] . ' days)', array_slice($a['customers'], 0, 10)));
    if ($suppDue > 0) $section('🚚 Shop owes suppliers ৳' . number_format($suppDue, 2), array_map(fn($s) => $s['name'] . ': ৳' . number_format((float)$s['due'], 2), array_slice($a['suppliers'], 0, 10)));
    $L[] = ''; $L[] = 'Open the Reminders page to send WhatsApp messages.';
    return implode("\n", $L);
}

// ---------------------------------------------------------------- Google Sheets
/** Text that a spreadsheet would treat as a formula is sent with a leading apostrophe. */
function sheet_cell($v) {
    if ($v === null) return '';
    if (is_int($v) || is_float($v)) return $v;
    $s = (string)$v;
    // Numbers from the database arrive as numbers. Text that only looks like a number (barcodes, phones such as
    // 017…) is kept as text, and text that a spreadsheet would run as a formula is neutralised.
    return ($s !== '' && (is_numeric($s) || in_array($s[0], ['=', '+', '-', '@'], true))) ? "'" . $s : $s;
}
function sheet_rows(PDO $pdo, string $sql, array $params = [], int $limit = 20000): array {
    $q = $pdo->prepare($sql . ' LIMIT ' . $limit); $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    $out = [array_keys($rows[0])];
    foreach ($rows as $r) $out[] = array_map('sheet_cell', array_values($r));
    return $out;
}
function sheets_payload(PDO $pdo): array {
    $since = date('Y-m-d', strtotime('-365 days'));
    $sheets = [
        'Products' => sheet_rows($pdo, "SELECT p.id, p.name, c.name AS category, p.sku, p.barcode, p.unit, p.purchase_price AS avg_cost, p.selling_price, p.wholesale_price, p.stock_qty, p.min_stock, ROUND(p.stock_qty*p.purchase_price,2) AS stock_value, CASE p.active WHEN 1 THEN 'active' ELSE 'archived' END AS status FROM products p LEFT JOIN categories c ON c.id=p.category_id ORDER BY p.name"),
        'Sales' => sheet_rows($pdo, "SELECT s.invoice_no, localdate(s.created_at) AS date, s.customer_name, s.customer_phone, s.subtotal, s.discount, s.total, s.paid, s.due, s.payment_method, COALESCE(u.username,'') AS cashier FROM sales s LEFT JOIN users u ON u.id=s.user_id WHERE localdate(s.created_at)>=? ORDER BY s.id DESC", [$since]),
        'Sale items' => sheet_rows($pdo, "SELECT s.invoice_no, localdate(s.created_at) AS date, i.product_name, i.quantity, i.net_qty AS quantity_after_returns, i.unit, i.unit_price, i.unit_cost, i.line_total FROM v_sale_lines i JOIN sales s ON s.id=i.sale_id WHERE localdate(s.created_at)>=? ORDER BY s.id DESC, i.id", [$since]),
        'Customer dues' => sheet_rows($pdo, "SELECT customer_name, customer_phone, COUNT(*) AS invoices, SUM(total) AS billed, SUM(paid) AS paid, SUM(due) AS due FROM sales WHERE due>0.005 GROUP BY customer_name, customer_phone ORDER BY due DESC"),
        'Purchases' => sheet_rows($pdo, "SELECT purchase_no, localdate(created_at) AS date, supplier_name, subtotal, paid, due, payment_method, note FROM purchases WHERE localdate(created_at)>=? ORDER BY id DESC", [$since]),
        'Supplier dues' => sheet_rows($pdo, "SELECT s.name AS supplier, s.phone, SUM(p.due) AS due FROM purchases p JOIN suppliers s ON s.id=p.supplier_id WHERE p.due>0.005 GROUP BY s.id ORDER BY due DESC"),
        'Expenses' => sheet_rows($pdo, "SELECT expense_date AS date, category, description, amount, payment_method, note FROM expenses WHERE expense_date>=? ORDER BY expense_date DESC, id DESC", [$since]),
        'Loans' => sheet_rows($pdo, "SELECT l.lender_name, l.lender_phone, l.principal, COALESCE((SELECT SUM(amount) FROM loan_payments p WHERE p.loan_id=l.id),0) AS repaid, l.principal-COALESCE((SELECT SUM(amount) FROM loan_payments p WHERE p.loan_id=l.id),0) AS balance, l.instalment_amount, l.frequency, l.next_due_date, l.status, l.received_date FROM loans l ORDER BY l.status, l.next_due_date"),
        'Loan payments' => sheet_rows($pdo, "SELECT l.lender_name, p.payment_date, p.amount, p.method, p.note FROM loan_payments p JOIN loans l ON l.id=p.loan_id ORDER BY p.payment_date DESC, p.id DESC"),
        'Cash closings' => sheet_rows($pdo, "SELECT closing_date, opening_cash, cash_sales, due_collections, expenses, supplier_payments, sales_refunds, loan_in, loan_out, other_cash_in, other_cash_out, expected_cash, counted_cash, variance FROM cash_closings ORDER BY closing_date DESC"),
        'Reminders' => sheet_rows($pdo, "SELECT title, due_date, repeat_every, contact_name, contact_phone, amount, status FROM reminders ORDER BY status, due_date"),
    ];
    $sheets = array_filter($sheets, fn($rows) => $rows !== []);
    $today = date('Y-m-d');
    $sheets['Summary'] = [['item', 'value'],
        ['Copied at', date('d M Y, h:i A')], ['Shop', setting()['shop_name'] ?: APP_NAME],
        ['Sales today', sum_of($pdo, 'SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at)=?', [$today])],
        ['Sales this month', sum_of($pdo, 'SELECT COALESCE(SUM(total),0) FROM sales WHERE substr(localdate(created_at),1,7)=?', [substr($today, 0, 7)])],
        ['Stock value at cost', sum_of($pdo, 'SELECT COALESCE(SUM(stock_qty*purchase_price),0) FROM products WHERE active=1', [])],
        ['Customers owe the shop', sum_of($pdo, 'SELECT COALESCE(SUM(due),0) FROM sales', [])],
        ['Shop owes suppliers', sum_of($pdo, 'SELECT COALESCE(SUM(due),0) FROM purchases', [])],
        ['Loan balance', sum_of($pdo, "SELECT COALESCE(SUM(l.principal-COALESCE((SELECT SUM(amount) FROM loan_payments p WHERE p.loan_id=l.id),0)),0) FROM loans l WHERE l.status='active'", [])],
        ['Sales and purchases sheets cover', 'the last 365 days'],
    ];
    $sheets['Summary'] = array_map(fn($r) => array_map('sheet_cell', $r), $sheets['Summary']);
    return $sheets;
}
/** Sends the copy. Returns '' on success or the reason it failed. */
function sheets_export(PDO $pdo, ?string $url = null, ?string $secret = null): string {
    $url = $url ?? auto_setting('sheets_url'); $secret = $secret ?? auto_setting('sheets_secret');
    if (!preg_match('#^https://#', $url) && !getenv('RG_ALLOW_HTTP_SHEETS')) return 'Paste the Google Apps Script web-app address (it starts with https://script.google.com/…).';
    $payload = json_encode(['secret' => $secret, 'generated_at' => date('c'), 'sheets' => sheets_payload($pdo)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    [$code, $body, $err] = http_request('POST', $url, $payload, ['Content-Type: application/json'], 120);
    if ($err !== '') return $err;
    $json = json_decode($body, true);
    if (!is_array($json)) return 'Google did not return the expected answer (HTTP ' . $code . '). Check that the web app is deployed with access "Anyone".';
    if (empty($json['ok'])) return 'Google Sheets refused the copy: ' . ($json['error'] ?? 'unknown error');
    return '';
}

// ---------------------------------------------------------------- scheduler
/** Runs whatever is due now. $force = ['digest'=>true] / ['sheets'=>true] runs immediately ("Run now"). */
function run_automation(PDO $pdo, array $force = []): array {
    $results = [];
    $today = date('Y-m-d'); $now = date('H:i');
    if (empty($force)) daily_snapshot($pdo);   // keep daily backups even if nobody signs in
    // Due = switched on, past its time today, not yet done today, and (after a failure) at least 30 minutes since the last try.
    $due = function (string $enabledKey, string $timeKey, string $lastKey, string $tryKey) use ($now, $today): bool {
        if (auto_setting($enabledKey) !== '1' || $now < auto_setting($timeKey) || app_setting($lastKey) === $today) return false;
        $try = app_setting($tryKey);
        return $try === '' || strtotime($try) < time() - 1800;
    };
    if (!empty($force['digest']) || $due('tg_enabled', 'alert_time', 'last_digest_date', 'last_digest_try')) {
        if (empty($force['digest'])) set_app_setting('last_digest_try', date('c'));
        $text = daily_digest_text($pdo);
        $err = telegram_send($text);
        if ($err === '') { if (empty($force['digest'])) set_app_setting('last_digest_date', $today); automation_log_add('telegram', 'ok', 'Daily alert sent (' . mb_strlen($text) . ' characters).'); $results['digest'] = 'ok'; }
        else { automation_log_add('telegram', 'error', $err); $results['digest'] = $err; }
    }
    if (!empty($force['sheets']) || $due('sheets_enabled', 'sheets_time', 'last_sheets_date', 'last_sheets_try')) {
        if (empty($force['sheets'])) set_app_setting('last_sheets_try', date('c'));
        $err = sheets_export($pdo);
        if ($err === '') { if (empty($force['sheets'])) set_app_setting('last_sheets_date', $today); set_app_setting('last_sheets_ok', date('c')); automation_log_add('sheets', 'ok', 'Daily copy saved to Google Sheets.'); $results['sheets'] = 'ok'; }
        else { automation_log_add('sheets', 'error', $err); $results['sheets'] = $err; }
    }
    return $results;
}
