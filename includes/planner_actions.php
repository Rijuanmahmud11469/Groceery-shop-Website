<?php
/**
 * Rayan's Grocery — actions for loans, reminders and automation settings (v9).
 * Every action here has already passed gate_action() (role, POST, CSRF).
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

function handle_planner_actions(PDO $pdo, string $action): void {
    switch ($action) {

    // ---------------- Loans the shop took ----------------
    case 'save_loan': {
        $id = (int)($_POST['loan_id'] ?? 0);
        $old = $id ? (fetch_row($pdo, 'SELECT * FROM loans WHERE id=?', [$id]) ?? flash_go('loans', 'Loan not found.', true)) : null;
        $name = trim((string)($_POST['lender_name'] ?? '')); $phone = trim((string)($_POST['lender_phone'] ?? ''));
        $principal = num($_POST['principal'] ?? null); $received = (string)($_POST['received_date'] ?? '');
        $method = (string)($_POST['received_method'] ?? 'cash'); $inst = num($_POST['instalment_amount'] ?? 0);
        $freq = (string)($_POST['frequency'] ?? 'monthly'); $next = trim((string)($_POST['next_due_date'] ?? '')); $notes = trim((string)($_POST['notes'] ?? ''));
        $back = $id ? ['edit' => $id] : [];
        if ($name === '' || $principal === false || $principal <= 0 || !valid_date($received) || $received > date('Y-m-d') || !array_key_exists($method, PAYMENT_METHODS)
            || $inst === false || $inst < 0 || !array_key_exists($freq, LOAN_FREQUENCIES) || ($next !== '' && !valid_date($next))) {
            flash_go('loans', 'Enter the lender, the amount borrowed, the date received (not in the future), how it was received and a valid next due date.', true, $back);
        }
        if ($old && $principal + 0.005 < loan_paid($pdo, $id)) flash_go('loans', 'The amount borrowed cannot be less than what has already been repaid (' . money(loan_paid($pdo, $id)) . ').', true, $back);
        if ($old) {
            $pdo->prepare('UPDATE loans SET lender_name=?,lender_phone=?,principal=?,received_date=?,received_method=?,instalment_amount=?,frequency=?,next_due_date=?,notes=? WHERE id=?')
                ->execute([$name, $phone, round($principal, 2), $received, $method, round($inst, 2), $freq, $next ?: null, $notes, $id]);
            $changes = [];
            foreach (['lender_name' => $name, 'lender_phone' => $phone, 'received_date' => $received, 'received_method' => $method, 'frequency' => $freq, 'next_due_date' => $next] as $f => $v) if ((string)$old[$f] !== $v) $changes[] = str_replace('_', ' ', $f) . ' "' . $old[$f] . '" → "' . $v . '"';
            foreach (['principal' => $principal, 'instalment_amount' => $inst] as $f => $v) if (abs((float)$old[$f] - $v) > 0.001) $changes[] = str_replace('_', ' ', $f) . ' ' . money((float)$old[$f]) . ' → ' . money($v);
            log_event('Loan from ' . $name . ' edited' . ($changes ? ': ' . implode('; ', $changes) : ''));
            $days = array_unique(array_merge($old['received_method'] === 'cash' ? [$old['received_date']] : [], $method === 'cash' ? [$received] : []));
            flash_go('loans', 'Loan updated.' . closed_day_note($pdo, $days));
        }
        $pdo->prepare('INSERT INTO loans(lender_name,lender_phone,principal,received_date,received_method,instalment_amount,frequency,next_due_date,notes,user_id) VALUES(?,?,?,?,?,?,?,?,?,?)')
            ->execute([$name, $phone, round($principal, 2), $received, $method, round($inst, 2), $freq, $next ?: null, $notes, current_user_id()]);
        log_event('Loan recorded: ' . money($principal) . ' from ' . $name . ' (' . PAYMENT_METHODS[$method] . ', ' . $received . ')');
        flash_go('loans', 'Loan from ' . $name . ' recorded.' . ($method === 'cash' ? ' The cash is counted in that day\'s cash closing.' : '') . closed_day_note($pdo, $method === 'cash' ? [$received] : []));
    }
    case 'record_loan_payment': {
        $id = (int)($_POST['loan_id'] ?? 0);
        $loan = fetch_row($pdo, 'SELECT * FROM loans WHERE id=?', [$id]) ?? flash_go('loans', 'Loan not found.', true);
        $amount = num($_POST['amount'] ?? null); $date = (string)($_POST['payment_date'] ?? date('Y-m-d')); $method = (string)($_POST['method'] ?? 'cash');
        $balance = round((float)$loan['principal'] - loan_paid($pdo, $id), 2);
        if ($amount === false || $amount <= 0 || !valid_date($date) || $date > date('Y-m-d') || !array_key_exists($method, PAYMENT_METHODS)) flash_go('loans', 'Enter a positive amount, a date that is not in the future and the payment method.', true);
        if ($amount > $balance + 0.005) flash_go('loans', 'That is more than the remaining balance (' . money($balance) . ').', true);
        $newBalance = round($balance - $amount, 2);
        $next = $loan['next_due_date'];
        if ($newBalance > 0.005 && $loan['frequency'] !== 'once' && $next) $next = add_period($next, $loan['frequency']);
        in_transaction($pdo, 'loans', [], function () use ($pdo, $loan, $id, $amount, $date, $method, $next, $newBalance) {
            $pdo->prepare('INSERT INTO loan_payments(loan_id,amount,payment_date,method,note,previous_due_date,user_id) VALUES(?,?,?,?,?,?,?)')
                ->execute([$id, round($amount, 2), $date, $method, trim((string)($_POST['note'] ?? '')), $loan['next_due_date'], current_user_id()]);
            $pdo->prepare('UPDATE loans SET next_due_date=?, status=? WHERE id=?')->execute([$next, $newBalance <= 0.005 ? 'closed' : 'active', $id]);
            log_event('Loan instalment paid to ' . $loan['lender_name'] . ': ' . money($amount) . ' (' . PAYMENT_METHODS[$method] . ', ' . $date . '), balance ' . money(max(0, $newBalance)));
        });
        flash_go('loans', 'Payment recorded. ' . ($newBalance <= 0.005 ? 'The loan from ' . $loan['lender_name'] . ' is fully repaid.' : 'Remaining ' . money($newBalance) . ($next ? ', next due ' . date('d M Y', strtotime($next)) . '.' : '.')) . closed_day_note($pdo, $method === 'cash' ? [$date] : []));
    }
    case 'delete_loan_payment': {
        $pid = (int)($_POST['payment_id'] ?? 0);
        $p = fetch_row($pdo, 'SELECT p.*, l.lender_name, l.principal FROM loan_payments p JOIN loans l ON l.id=p.loan_id WHERE p.id=?', [$pid]) ?? flash_go('loans', 'Payment not found (it may already be deleted).', true);
        $reason = require_reason('loans');
        in_transaction($pdo, 'loans', [], function () use ($pdo, $p, $pid, $reason) {
            $latest = (int)sum_of($pdo, 'SELECT MAX(id) FROM loan_payments WHERE loan_id=?', [$p['loan_id']]) === $pid;
            $pdo->prepare('DELETE FROM loan_payments WHERE id=?')->execute([$pid]);
            if ($latest) $pdo->prepare('UPDATE loans SET next_due_date=? WHERE id=?')->execute([$p['previous_due_date'], $p['loan_id']]);
            $pdo->prepare("UPDATE loans SET status='active' WHERE id=? AND principal-COALESCE((SELECT SUM(amount) FROM loan_payments WHERE loan_id=?),0)>0.005")->execute([$p['loan_id'], $p['loan_id']]);
            archive_record($pdo, 'Loan payment', '#' . $pid, $p['lender_name'] . ' · ' . money((float)$p['amount']) . ' on ' . $p['payment_date'], ['payment' => $p], $reason);
            log_event('Loan payment deleted: ' . $p['lender_name'] . ' ' . money((float)$p['amount']) . ' (' . $p['payment_date'] . '). Reason: ' . $reason);
        });
        flash_go('loans', 'Payment deleted; the loan balance went back up by ' . money((float)$p['amount']) . '.' . closed_day_note($pdo, $p['method'] === 'cash' ? [$p['payment_date']] : []));
    }
    case 'delete_loan': {
        $id = (int)($_POST['loan_id'] ?? 0);
        $loan = fetch_row($pdo, 'SELECT * FROM loans WHERE id=?', [$id]) ?? flash_go('loans', 'Loan not found.', true);
        $reason = require_reason('loans');
        if ((int)sum_of($pdo, 'SELECT COUNT(*) FROM loan_payments WHERE loan_id=?', [$id]) > 0) flash_go('loans', 'This loan has payments. Delete its payments first, or keep it (it closes by itself when fully repaid).', true);
        $pdo->prepare('DELETE FROM loans WHERE id=?')->execute([$id]);
        archive_record($pdo, 'Loan', $loan['lender_name'], money((float)$loan['principal']) . ' received ' . $loan['received_date'], ['loan' => $loan], $reason);
        log_event('Loan deleted: ' . $loan['lender_name'] . ' ' . money((float)$loan['principal']) . '. Reason: ' . $reason);
        flash_go('loans', 'Loan deleted.' . closed_day_note($pdo, $loan['received_method'] === 'cash' ? [$loan['received_date']] : []));
    }

    // ---------------- Important dates ----------------
    case 'save_reminder': {
        $id = (int)($_POST['reminder_id'] ?? 0);
        $old = $id ? (fetch_row($pdo, 'SELECT * FROM reminders WHERE id=?', [$id]) ?? flash_go('reminders', 'Reminder not found.', true)) : null;
        if ($old && !is_admin() && (int)$old['user_id'] !== current_user_id()) flash_go('reminders', 'Only an administrator can change a reminder someone else added.', true);
        $title = trim((string)($_POST['title'] ?? '')); $due = (string)($_POST['due_date'] ?? ''); $repeat = (string)($_POST['repeat_every'] ?? 'none');
        $notify = (int)($_POST['notify_days_before'] ?? 3); $amount = num($_POST['amount'] ?? 0);
        if ($title === '' || mb_strlen($title) > 150 || !valid_date($due) || !array_key_exists($repeat, REMINDER_REPEATS) || $notify < 0 || $notify > 60 || $amount === false || $amount < 0) {
            flash_go('reminders', 'Enter a title, a valid date, how often it repeats, and remind-before days between 0 and 60.', true, $id ? ['edit' => $id] : []);
        }
        $vals = [$title, $due, $repeat, $notify, trim((string)($_POST['contact_name'] ?? '')), trim((string)($_POST['contact_phone'] ?? '')), trim((string)($_POST['message'] ?? '')), round($amount, 2)];
        if ($old) {
            $pdo->prepare("UPDATE reminders SET title=?,due_date=?,repeat_every=?,notify_days_before=?,contact_name=?,contact_phone=?,message=?,amount=?,status='active' WHERE id=?")->execute([...$vals, $id]);
            log_event('Reminder edited: ' . $title . ' (' . $due . ')');
            flash_go('reminders', 'Reminder updated.');
        }
        $pdo->prepare('INSERT INTO reminders(title,due_date,repeat_every,notify_days_before,contact_name,contact_phone,message,amount,user_id) VALUES(?,?,?,?,?,?,?,?,?)')->execute([...$vals, current_user_id()]);
        log_event('Reminder added: ' . $title . ' (' . $due . ', ' . REMINDER_REPEATS[$repeat] . ')');
        flash_go('reminders', 'Reminder added. It appears here ' . $notify . ' day(s) before ' . date('d M Y', strtotime($due)) . ' and in the daily Telegram alert.');
    }
    case 'reminder_done': {
        $id = (int)($_POST['reminder_id'] ?? 0);
        $r = fetch_row($pdo, 'SELECT * FROM reminders WHERE id=?', [$id]) ?? flash_go('reminders', 'Reminder not found.', true);
        if ($r['repeat_every'] !== 'none') {
            $next = add_period($r['due_date'], $r['repeat_every']);
            $pdo->prepare('UPDATE reminders SET due_date=? WHERE id=?')->execute([$next, $id]);
            log_event('Reminder done: ' . $r['title'] . ' (' . $r['due_date'] . '); next on ' . $next);
            flash_go('reminders', '"' . $r['title'] . '" marked done. Next one: ' . date('d M Y', strtotime($next)) . '.');
        }
        $pdo->prepare("UPDATE reminders SET status='done' WHERE id=?")->execute([$id]);
        log_event('Reminder done: ' . $r['title'] . ' (' . $r['due_date'] . ')');
        flash_go('reminders', '"' . $r['title'] . '" marked done.');
    }
    case 'delete_reminder': {
        $id = (int)($_POST['reminder_id'] ?? 0);
        $r = fetch_row($pdo, 'SELECT * FROM reminders WHERE id=?', [$id]) ?? flash_go('reminders', 'Reminder not found.', true);
        $reason = require_reason('reminders');
        $pdo->prepare('DELETE FROM reminders WHERE id=?')->execute([$id]);
        archive_record($pdo, 'Reminder', $r['title'], $r['due_date'] . ' · ' . (REMINDER_REPEATS[$r['repeat_every']] ?? ''), ['reminder' => $r], $reason);
        log_event('Reminder deleted: ' . $r['title'] . '. Reason: ' . $reason);
        flash_go('reminders', 'Reminder deleted.');
    }

    // ---------------- Automation settings ----------------
    case 'save_automation': {
        $time = fn(string $k, string $d) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)($_POST[$k] ?? '')) ? (string)$_POST[$k] : $d;
        $token = trim((string)($_POST['tg_token'] ?? ''));
        if ($token !== '' && !preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $token)) flash_go('automation', 'That does not look like a Telegram bot token (it looks like 123456789:ABC…). Copy it again from BotFather.', true);
        $url = trim((string)($_POST['sheets_url'] ?? ''));
        if ($url !== '' && !preg_match('#^https://script\.google\.com/macros/s/[A-Za-z0-9_-]+/exec$#', $url) && !(getenv('RG_ALLOW_HTTP_SHEETS') && str_starts_with($url, 'http://127.0.0.1:'))) flash_go('automation', 'The Google web-app address should look like https://script.google.com/macros/s/…/exec', true);
        if ($token !== '') set_app_setting('tg_token', $token);
        set_app_setting('tg_enabled', ($_POST['tg_enabled'] ?? '') === '1' ? '1' : '0');
        set_app_setting('alert_time', $time('alert_time', '09:00'));
        set_app_setting('alert_days', (string)max(1, min(60, (int)($_POST['alert_days'] ?? 7))));
        set_app_setting('expiry_days', (string)max(1, min(365, (int)($_POST['expiry_days'] ?? 30))));
        set_app_setting('sheets_enabled', ($_POST['sheets_enabled'] ?? '') === '1' ? '1' : '0');
        if ($url !== '' || isset($_POST['sheets_url'])) set_app_setting('sheets_url', $url);
        set_app_setting('sheets_time', $time('sheets_time', '21:30'));
        foreach (array_keys(DEFAULT_TEMPLATES) as $k) if (isset($_POST[$k])) set_app_setting($k, trim((string)$_POST[$k]) ?: DEFAULT_TEMPLATES[$k]);
        if (auto_setting('tg_enabled') === '1' && (auto_setting('tg_token') === '' || auto_setting('tg_chat_id') === '')) set_app_setting('tg_enabled', '0');
        if (auto_setting('sheets_enabled') === '1' && auto_setting('sheets_url') === '') set_app_setting('sheets_enabled', '0');
        log_event('Automation settings saved (Telegram ' . (auto_setting('tg_enabled') === '1' ? 'on' : 'off') . ', Google Sheets ' . (auto_setting('sheets_enabled') === '1' ? 'on' : 'off') . ')');
        flash_go('automation', 'Automation settings saved.' . (($_POST['tg_enabled'] ?? '') === '1' && auto_setting('tg_enabled') !== '1' ? ' Telegram stays off until the bot is connected (step 3).' : ''));
    }
    case 'telegram_connect': {
        $token = trim((string)($_POST['tg_token'] ?? '')) ?: auto_setting('tg_token');
        if (!preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/', $token)) flash_go('automation', 'Paste the bot token from BotFather first.', true);
        try { [$chatId, $who] = telegram_find_chat($token); }
        catch (RuntimeException $e) { flash_go('automation', $e->getMessage(), true); }
        set_app_setting('tg_token', $token); set_app_setting('tg_chat_id', $chatId); set_app_setting('tg_chat_name', $who);
        $err = telegram_send('✅ ' . (setting()['shop_name'] ?: APP_NAME) . ' is connected. Daily alerts will arrive here.', $token, $chatId);
        log_event('Telegram connected to ' . ($who ?: 'chat ' . $chatId));
        flash_go('automation', $err === '' ? 'Connected to ' . ($who ?: 'your Telegram') . '. A test message was sent. Now switch on daily alerts and save.' : 'Connected, but the test message failed: ' . $err, $err !== '');
    }
    case 'telegram_test': {
        $err = telegram_send('🔔 Test message from ' . (setting()['shop_name'] ?: APP_NAME) . ' — ' . date('d M Y, h:i A'));
        automation_log_add('telegram', $err === '' ? 'ok' : 'error', $err === '' ? 'Test message sent.' : $err);
        flash_go('automation', $err === '' ? 'Test message sent. Check Telegram.' : $err, $err !== '');
    }
    case 'run_automation_now': {
        $what = (string)($_POST['what'] ?? '');
        if (!in_array($what, ['digest', 'sheets'], true)) flash_go('automation', 'Unknown task.', true);
        $res = run_automation($pdo, [$what => true]);
        $r = $res[$what] ?? 'not run';
        flash_go('automation', $r === 'ok' ? ($what === 'digest' ? 'Today\'s alert was sent to Telegram.' : 'A full copy was saved to Google Sheets.') : $r, $r !== 'ok');
    }
    case 'new_sheets_secret': {
        set_app_setting('sheets_secret', bin2hex(random_bytes(16)));
        log_event('Google Sheets secret changed');
        flash_go('automation', 'A new secret was made. Paste the updated script into Google Apps Script and deploy it again.');
    }
    }
}
