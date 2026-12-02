<?php
/**
 * Rayan's Grocery — loans, reminders and the "who needs attention" list (v9).
 *
 * Used by the Loans and Reminders pages, and by the daily Telegram alert (automation.php).
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const LOAN_FREQUENCIES = ['monthly' => 'Every month', 'weekly' => 'Every week', 'once' => 'One payment (no instalments)'];
const REMINDER_REPEATS = ['none' => 'Does not repeat', 'weekly' => 'Every week', 'monthly' => 'Every month', 'yearly' => 'Every year'];

/** Small key/value store for automation and message settings. */
function app_setting(string $key, string $default = ''): string {
    static $cache = null;
    if ($key === '__reset__') { $cache = null; return ''; }
    if ($cache === null) {
        try { $cache = db()->query('SELECT key,value FROM app_settings')->fetchAll(PDO::FETCH_KEY_PAIR); }
        catch (Throwable $e) { $cache = []; }
    }
    return array_key_exists($key, $cache) ? (string)$cache[$key] : $default;
}
function set_app_setting(string $key, string $value): void {
    db()->prepare('INSERT INTO app_settings(key,value,updated_at) VALUES(?,?,CURRENT_TIMESTAMP) ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=CURRENT_TIMESTAMP')->execute([$key, $value]);
    app_setting('__reset__');
}

/** Date + one period. Month/year steps keep the day of month where possible (31 Jan → 28/29 Feb). */
function add_period(string $date, string $every): string {
    $d = new DateTimeImmutable($date);
    $y = (int)$d->format('Y'); $m = (int)$d->format('m'); $day = (int)$d->format('d');
    if ($every === 'weekly') return $d->modify('+7 days')->format('Y-m-d');
    if ($every === 'monthly') { $m++; if ($m > 12) { $m = 1; $y++; } }
    elseif ($every === 'yearly') { $y++; }
    else return $date;
    $last = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
    return sprintf('%04d-%02d-%02d', $y, $m, min($day, $last));
}
function days_until(string $date): int {
    return (int)floor((strtotime($date . ' 00:00:00') - strtotime(date('Y-m-d') . ' 00:00:00')) / 86400);
}
function due_label(int $days): string {
    return match (true) { $days < 0 => abs($days) . ' day(s) overdue', $days === 0 => 'due today', $days === 1 => 'due tomorrow', default => 'in ' . $days . ' days' };
}

function loan_paid(PDO $pdo, int $loanId): float {
    return sum_of($pdo, 'SELECT COALESCE(SUM(amount),0) FROM loan_payments WHERE loan_id=?', [$loanId]);
}
/** Active loans with their balance and next instalment. */
function loans_overview(PDO $pdo, bool $activeOnly = true): array {
    $rows = $pdo->query('SELECT l.*, COALESCE((SELECT SUM(amount) FROM loan_payments p WHERE p.loan_id=l.id),0) AS paid FROM loans l' . ($activeOnly ? " WHERE l.status='active'" : '') . " ORDER BY CASE l.status WHEN 'active' THEN 0 ELSE 1 END, COALESCE(l.next_due_date,'9999-12-31'), l.id")->fetchAll();
    foreach ($rows as &$r) {
        $r['balance'] = round((float)$r['principal'] - (float)$r['paid'], 2);
        $r['next_amount'] = $r['frequency'] === 'once' || (float)$r['instalment_amount'] <= 0 ? $r['balance'] : min((float)$r['instalment_amount'], $r['balance']);
    }
    return $rows;
}

/** Fill a message template. Placeholders: {name} {amount} {date} {shop} {title} */
function fill_template(string $template, array $values): string {
    $map = [];
    foreach ($values as $k => $v) $map['{' . $k . '}'] = (string)$v;
    return strtr($template, $map);
}
const DEFAULT_TEMPLATES = [
    'tpl_customer' => "আসসালামু আলাইকুম {name}, {shop}-এ আপনার বাকি ৳{amount}। সুবিধামতো সময়ে পরিশোধ করার অনুরোধ রইল। ধন্যবাদ।",
    'tpl_supplier' => "আসসালামু আলাইকুম {name}, {shop} থেকে বলছি। আপনার পাওনা ৳{amount} শীঘ্রই পরিশোধ করা হবে। ধন্যবাদ।",
    'tpl_lender'   => "আসসালামু আলাইকুম {name}, {shop} থেকে বলছি। {date} তারিখের কিস্তি ৳{amount} পরিশোধ করা হবে। ধন্যবাদ।",
    'tpl_reminder' => "আসসালামু আলাইকুম {name}, {shop} থেকে বলছি: {title} — {date}।",
];
function template(string $key): string { return app_setting($key, DEFAULT_TEMPLATES[$key] ?? ''); }
function wa_link(string $phone, string $text): string {
    $p = wa_phone($phone);
    return $p === '' ? '' : 'https://wa.me/' . $p . '?text=' . rawurlencode($text);
}

/**
 * Everything that needs attention within $days (default 7), for the Reminders page and the daily alert.
 * Returns ['loans'=>[], 'dates'=>[], 'customers'=>[], 'suppliers'=>[], 'low_stock'=>[], 'expiring'=>[], 'expired'=>[]].
 */
function attention_list(PDO $pdo, int $days = 7, int $expiryDays = 30): array {
    $shop = setting()['shop_name'] ?: APP_NAME;
    $limit = date('Y-m-d', strtotime('+' . $days . ' days'));
    $out = ['loans' => [], 'dates' => [], 'customers' => [], 'suppliers' => [], 'low_stock' => [], 'expiring' => [], 'expired' => []];
    foreach (loans_overview($pdo) as $l) {
        if (!$l['next_due_date'] || $l['next_due_date'] > $limit || $l['balance'] <= 0) continue;
        $l['days'] = days_until($l['next_due_date']);
        $l['wa'] = wa_link($l['lender_phone'], fill_template(template('tpl_lender'), ['name' => $l['lender_name'], 'amount' => number_format((float)$l['next_amount'], 2), 'date' => date('d M Y', strtotime($l['next_due_date'])), 'shop' => $shop]));
        $out['loans'][] = $l;
    }
    $q = $pdo->query("SELECT * FROM reminders WHERE status='active' ORDER BY due_date, id");
    foreach ($q->fetchAll() as $r) {
        $window = date('Y-m-d', strtotime('+' . max($days, (int)$r['notify_days_before']) . ' days'));
        if ($r['due_date'] > $window) continue;
        $r['days'] = days_until($r['due_date']);
        $r['wa'] = $r['contact_phone'] !== '' ? wa_link($r['contact_phone'], $r['message'] !== '' ? $r['message'] : fill_template(template('tpl_reminder'), ['name' => $r['contact_name'], 'title' => $r['title'], 'date' => date('d M Y', strtotime($r['due_date'])), 'amount' => number_format((float)$r['amount'], 2), 'shop' => $shop])) : '';
        $out['dates'][] = $r;
    }
    $q = $pdo->query("SELECT customer_name, customer_phone, SUM(due) due, MIN(CASE WHEN due>0 THEN created_at END) oldest FROM sales WHERE due>0.005 GROUP BY customer_name, customer_phone ORDER BY due DESC");
    foreach ($q->fetchAll() as $c) {
        $c['days_owed'] = max(0, (int)floor((time() - utc_ts($c['oldest'])) / 86400));
        $c['wa'] = wa_link($c['customer_phone'], fill_template(template('tpl_customer'), ['name' => $c['customer_name'], 'amount' => number_format((float)$c['due'], 2), 'shop' => $shop]));
        $out['customers'][] = $c;
    }
    $q = $pdo->query("SELECT s.id, s.name, s.phone, SUM(p.due) due, MIN(p.created_at) oldest FROM purchases p JOIN suppliers s ON s.id=p.supplier_id WHERE p.due>0.005 GROUP BY s.id ORDER BY due DESC");
    foreach ($q->fetchAll() as $s) {
        $s['days_owed'] = max(0, (int)floor((time() - utc_ts($s['oldest'])) / 86400));
        $s['wa'] = wa_link($s['phone'], fill_template(template('tpl_supplier'), ['name' => $s['name'], 'amount' => number_format((float)$s['due'], 2), 'shop' => $shop]));
        $out['suppliers'][] = $s;
    }
    $out['low_stock'] = $pdo->query('SELECT name, stock_qty, min_stock, unit FROM products WHERE active=1 AND min_stock>0 AND stock_qty<=min_stock ORDER BY (stock_qty/min_stock), name')->fetchAll();
    $q = $pdo->prepare("SELECT p.name, p.unit, b.batch_code, b.expiry_date, b.quantity_remaining FROM product_batches b JOIN products p ON p.id=b.product_id
                        WHERE p.active=1 AND b.quantity_remaining>0.0001 AND b.expiry_date IS NOT NULL AND b.expiry_date<=? ORDER BY b.expiry_date, p.name");
    $q->execute([date('Y-m-d', strtotime('+' . $expiryDays . ' days'))]);
    foreach ($q->fetchAll() as $b) {
        if ($b['expiry_date'] < date('Y-m-d')) $out['expired'][] = $b; else $out['expiring'][] = $b;
    }
    return $out;
}
