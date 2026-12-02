<?php
/**
 * Rayan's Grocery — Phase 8 accounting and inventory helpers.
 *
 * Timestamps: every created_at column is stored by SQLite in UTC (CURRENT_TIMESTAMP).
 * The shop works in Asia/Dhaka time, so all "which day did this happen" questions go through
 * localdate() (registered as an SQLite function in db()) and all displays go through fmt_dt().
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const PAYMENT_METHODS = ['cash' => 'Cash', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'bank' => 'Bank / Card'];
/** Expenses can also be paid by the owner personally: still an expense, but no money leaves the shop drawer or accounts. */
const EXPENSE_METHODS = PAYMENT_METHODS + ['owner' => 'Paid by owner (not from shop cash)'];
const EXPENSE_CATEGORIES = ['Shop Rent', 'Electricity', 'Water', 'Employee Salary', 'Transport', 'Packaging', 'Internet & Phone', 'Repair & Maintenance', 'Shop setup & equipment', 'Licence & fees', 'Other'];
const CASH_MOVEMENT_TYPES = [
    'float_in'         => ['in',  'Change float added to drawer'],
    'owner_investment' => ['in',  'Owner put cash into the business'],
    'bank_withdrawal'  => ['in',  'Cash withdrawn from bank for the shop'],
    'other_in'         => ['in',  'Other cash in'],
    'owner_drawing'    => ['out', 'Owner took cash for personal use'],
    'bank_deposit'     => ['out', 'Cash deposited to bank'],
    'float_out'        => ['out', 'Change float removed from drawer'],
    'other_out'        => ['out', 'Other cash out'],
];
const EPS = 0.000001;

/** UTC "Y-m-d H:i:s" from SQLite → Unix timestamp. */
function utc_ts(?string $v): int {
    if (!$v) return 0;
    $t = strtotime($v . ' UTC');
    return $t === false ? 0 : $t;
}
function fmt_dt(?string $v, string $format = 'd M Y, h:i A'): string {
    return $v ? date($format, utc_ts($v)) : '';
}
/** Local calendar date for an SQLite UTC timestamp (or 'now'). Used as the SQL function localdate(). */
function local_date_of(?string $v): ?string {
    if ($v === null || $v === '') return null;
    if ($v === 'now') return date('Y-m-d');
    $t = strtotime($v . ' UTC');
    return $t === false ? null : date('Y-m-d', $t);
}
function money(float $v): string { return '৳' . number_format($v, 2); }
function qty_fmt(float $v): string { $s = rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.'); return $s === '' || $s === '-0' ? '0' : $s; }
function valid_date(string $d): bool {
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt !== false && $dt->format('Y-m-d') === $d;
}

/**
 * Next document number for a prefix such as RG-20261130- . Uses the highest existing number,
 * so it can never collide with an earlier one (the Phase 7 count-based method could, around midnight
 * and after time-zone differences, and a collision made the whole sale fail).
 */
function next_doc_no(PDO $pdo, string $table, string $column, string $prefix): string {
    $q = $pdo->prepare("SELECT $column FROM $table WHERE $column LIKE ? ORDER BY $column DESC LIMIT 1");
    $q->execute([$prefix . '%']);
    $last = (string)$q->fetchColumn();
    $n = $last !== '' && preg_match('/(\d+)$/', $last, $m) ? (int)$m[1] + 1 : 1;
    return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

/**
 * Reduce tracked batches first-expiry-first-out. Optionally prefer batches from one source
 * (for example the purchase being returned). Unbatched legacy stock is simply left untracked.
 */
function consume_batches(PDO $pdo, int $productId, float $qty, ?string $preferType = null, ?int $preferId = null): float {
    $order = "CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END, expiry_date, id";
    if ($preferType !== null) $order = "CASE WHEN source_type=" . $pdo->quote($preferType) . " AND source_id=" . (int)$preferId . " THEN 0 ELSE 1 END, " . $order;
    $q = $pdo->prepare("SELECT id,quantity_remaining FROM product_batches WHERE product_id=? AND quantity_remaining>0 ORDER BY $order");
    $q->execute([$productId]);
    $upd = $pdo->prepare('UPDATE product_batches SET quantity_remaining=? WHERE id=?');
    $remaining = $qty;
    foreach ($q->fetchAll() as $b) {
        if ($remaining <= EPS) break;
        $take = min($remaining, (float)$b['quantity_remaining']);
        $upd->execute([round((float)$b['quantity_remaining'] - $take, 6), $b['id']]);
        $remaining = round($remaining - $take, 6);
    }
    return round($qty - max(0.0, $remaining), 6);   // quantity actually taken from tracked batches
}

/**
 * Put goods back into a batch (customer return, deleted sale, etc.). Call it after products.stock_qty has been
 * updated. Batches are capped so they never hold more than the product's real stock: stock entered before
 * Phase 6 has no batches, so goods taken from it are not put back into a batch either.
 */
function add_batch_capped(PDO $pdo, int $productId, float $qty, float $unitCost, string $type, ?int $sourceId, string $code): void {
    $stock = (float)$pdo->query('SELECT stock_qty FROM products WHERE id=' . $productId)->fetchColumn();
    $batched = (float)$pdo->query('SELECT COALESCE(SUM(quantity_remaining),0) FROM product_batches WHERE product_id=' . $productId)->fetchColumn();
    $q = round(min($qty, $stock - $batched), 6);
    if ($q <= EPS) return;
    $pdo->prepare('INSERT INTO product_batches(product_id,batch_code,source_type,source_id,quantity_in,quantity_remaining,unit_cost,user_id) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([$productId, $code, $type, $sourceId, $q, $q, $unitCost, current_user_id()]);
}

function record_movement(PDO $pdo, int $productId, string $type, float $qty, float $unitCost, string $refType, ?int $refId, string $note): void {
    $pdo->prepare('INSERT INTO stock_movements(product_id,movement_type,quantity,unit_cost,reference_type,reference_id,note,user_id) VALUES(?,?,?,?,?,?,?,?)')
        ->execute([$productId, $type, $qty, $unitCost, $refType, $refId, $note, current_user_id()]);
}

/** Sum helper: one numeric value from a prepared statement. */
function sum_of(PDO $pdo, string $sql, array $params): float {
    $q = $pdo->prepare($sql); $q->execute($params);
    return (float)$q->fetchColumn();
}

/**
 * Everything that moved physical cash in the drawer on one local calendar day.
 *
 *   expected = opening
 *            + cash received at checkout (initial payment only, never later due collections)
 *            + cash due collections
 *            + cash refunds received from suppliers (purchase returns)
 *            + other cash in (float, owner investment, bank withdrawal)
 *            + cash borrowed (loans received in cash)
 *            − cash expenses
 *            − cash paid to suppliers (at purchase and later balance payments)
 *            − cash refunded to customers (sales returns)
 *            − other cash out (owner drawings, bank deposits)
 *            − loan instalments paid in cash
 */
function cash_day_summary(PDO $pdo, string $date, float $opening): array {
    $s = [];
    $s['cash_sales'] = sum_of($pdo, "SELECT COALESCE(SUM(COALESCE(initial_paid,paid)),0) FROM sales WHERE localdate(created_at)=? AND lower(payment_method)='cash'", [$date]);
    $s['due_collections'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM customer_receipts WHERE localdate(created_at)=? AND lower(payment_method)='cash'", [$date]);
    $s['supplier_refunds'] = sum_of($pdo, "SELECT COALESCE(SUM(refund_amount),0) FROM purchase_returns WHERE localdate(created_at)=? AND refund_method='cash'", [$date]);
    $s['other_cash_in'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE movement_date=? AND direction='in'", [$date]);
    $s['expenses'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=? AND lower(payment_method)='cash'", [$date]);
    $s['supplier_payments'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE localdate(created_at)=? AND lower(payment_method)='cash'", [$date]);
    // Phase 6/7 returns did not store the refund split; their full value was treated as refunded.
    $s['sales_refunds'] = sum_of($pdo, "SELECT COALESCE(SUM(COALESCE(refund_amount,total)),0) FROM sales_returns WHERE localdate(created_at)=? AND refund_method='cash'", [$date]);
    $s['other_cash_out'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE movement_date=? AND direction='out'", [$date]);
    // Loans (v9): cash borrowed into the drawer, and cash instalments paid back.
    $s['loan_in'] = sum_of($pdo, "SELECT COALESCE(SUM(principal),0) FROM loans WHERE received_date=? AND received_method='cash'", [$date]);
    $s['loan_out'] = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM loan_payments WHERE payment_date=? AND method='cash'", [$date]);
    $s['opening_cash'] = $opening;
    $s['cash_in'] = $s['cash_sales'] + $s['due_collections'] + $s['supplier_refunds'] + $s['other_cash_in'] + $s['loan_in'];
    $s['cash_out'] = $s['expenses'] + $s['supplier_payments'] + $s['sales_refunds'] + $s['other_cash_out'] + $s['loan_out'];
    $s['expected_cash'] = round($opening + $s['cash_in'] - $s['cash_out'], 2);

    // Non-cash receipts for information (bKash, Nagad, bank): they never enter the drawer.
    $q = $pdo->prepare("SELECT lower(payment_method) m, SUM(v) total FROM (
          SELECT payment_method, COALESCE(initial_paid,paid) v FROM sales WHERE localdate(created_at)=?
          UNION ALL SELECT payment_method, amount FROM customer_receipts WHERE localdate(created_at)=?
        ) GROUP BY lower(payment_method)");
    $q->execute([$date, $date]);
    $s['receipts_by_method'] = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    return $s;
}

/** Reminder text when a change touches the cash of a day that has already been closed. */
function closed_day_note(PDO $pdo, array $dates): string {
    $closed = [];
    foreach (array_unique($dates) as $d) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM cash_closings WHERE closing_date=?'); $q->execute([$d]);
        if ((int)$q->fetchColumn() > 0) $closed[] = $d;
    }
    return $closed ? ' Cash for ' . implode(', ', $closed) . ' was already closed: re-close that day in Daily cash closing.' : '';
}

/** Opening cash suggestion: what was counted at the most recent earlier closing. */
function suggested_opening_cash(PDO $pdo, string $date): float {
    $q = $pdo->prepare('SELECT counted_cash FROM cash_closings WHERE closing_date<? ORDER BY closing_date DESC LIMIT 1');
    $q->execute([$date]);
    $v = $q->fetchColumn();
    return $v === false ? 0.0 : (float)$v;
}

/** Bangladesh mobile numbers in international form for wa.me links (01XXXXXXXXX → 8801XXXXXXXXX). */
function wa_phone(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if (preg_match('/^8801\d{9}$/', $d)) return $d;
    if (preg_match('/^01\d{9}$/', $d)) return '88' . $d;
    if (preg_match('/^1\d{9}$/', $d)) return '880' . $d;
    return strlen($d) >= 11 ? $d : '';
}
