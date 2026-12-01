<?php
/**
 * Rayan's Grocery — Phase 8.2 administrator corrections.
 *
 * "Delete" never just removes a row. It first UNDOES everything the record changed (stock, batches,
 * weighted-average cost, invoice and supplier balances), then stores a full copy of the record in
 * deleted_records with the reason, and writes an activity-log entry. If a record cannot be undone
 * exactly (for example goods already sold), the delete is refused with an explanation instead.
 *
 * Every action here is administrator-only (ACTION_PERMISSIONS) and has already passed gate_action().
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

function require_reason(string $page, array $params = []): string {
    $r = trim((string)($_POST['reason'] ?? ''));
    if ($r === '') flash_go($page, 'Give a reason for deleting this record.', true, $params);
    return mb_substr($r, 0, 200);
}
function archive_record(PDO $pdo, string $type, string $ref, string $summary, array $data, string $reason): void {
    $pdo->prepare('INSERT INTO deleted_records(record_type,record_ref,summary,data_json,reason,deleted_by) VALUES(?,?,?,?,?,?)')
        ->execute([$type, $ref, $summary, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), $reason, current_user_id()]);
}
function fetch_row(PDO $pdo, string $sql, array $params): ?array {
    $q = $pdo->prepare($sql); $q->execute($params); $r = $q->fetch();
    return $r ?: null;
}
function fetch_all(PDO $pdo, string $sql, array $params): array {
    $q = $pdo->prepare($sql); $q->execute($params); return $q->fetchAll();
}
/** Runs $fn inside a transaction; RuntimeException messages are shown to the user, anything else is generic. */
function in_transaction(PDO $pdo, string $page, array $params, callable $fn): void {
    try { $pdo->beginTransaction(); $fn(); $pdo->commit(); }
    catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go($page, $e instanceof RuntimeException ? $e->getMessage() : 'The change could not be saved. Nothing was changed.', true, $params);
    }
}
function add_back_batch(PDO $pdo, int $productId, float $qty, float $unitCost, string $type, int $sourceId, string $code): void {
    add_batch_capped($pdo, $productId, $qty, $unitCost, $type, $sourceId, $code);
}
function product_row(PDO $pdo, int $id): array {
    $p = fetch_row($pdo, 'SELECT * FROM products WHERE id=?', [$id]);
    if (!$p) throw new RuntimeException('A product on this record no longer exists, so it cannot be undone automatically.');
    return $p;
}

/** Returns true when the action was one of the correction actions (they all redirect, so this only matters for clarity). */
function handle_corrections(PDO $pdo, string $action): void {
    switch ($action) {

    // ---------------- Sales ----------------
    case 'delete_sale': {
        $sid = (int)($_POST['sale_id'] ?? 0);
        $sale = fetch_row($pdo, 'SELECT * FROM sales WHERE id=?', [$sid]) ?? flash_go('sales', 'Invoice not found (it may already be deleted).', true);
        $reason = require_reason('invoice', ['id' => $sid]);
        if ((int)sum_of($pdo, 'SELECT COUNT(*) FROM sales_returns WHERE sale_id=?', [$sid]) > 0) {
            flash_go('invoice', 'This invoice has customer returns. Delete those returns first (Returns page), then delete the invoice.', true, ['id' => $sid]);
        }
        $collected = round((float)$sale['paid'] - (float)($sale['initial_paid'] ?? $sale['paid']), 2);
        if ($collected > 0.005) flash_go('invoice', 'Due collections of ' . money($collected) . ' were received on this invoice later. Delete those collections first (Customers page → Recent customer collections), then delete the invoice.', true, ['id' => $sid]);
        $items = fetch_all($pdo, 'SELECT * FROM sale_items WHERE sale_id=?', [$sid]);
        in_transaction($pdo, 'invoice', ['id' => $sid], function () use ($pdo, $sale, $items, $sid, $reason) {
            foreach ($items as $it) {
                if (!$it['product_id']) continue;
                $p = fetch_row($pdo, 'SELECT id FROM products WHERE id=?', [$it['product_id']]);
                if (!$p) continue;   // product removed entirely: nothing to put back
                $pdo->prepare('UPDATE products SET stock_qty=stock_qty+?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$it['quantity'], $it['product_id']]);
                $back = $it['batched_qty'] !== null ? (float)$it['batched_qty'] : (float)$it['quantity'];   // older sales: capped by add_batch_capped
                add_back_batch($pdo, (int)$it['product_id'], $back, (float)$it['unit_cost'], 'sale_void', $sid, 'VOID-' . $sale['invoice_no']);
                record_movement($pdo, (int)$it['product_id'], 'sale_void_in', (float)$it['quantity'], (float)$it['unit_cost'], 'sale_void', $sid, 'Deleted invoice ' . $sale['invoice_no']);
            }
            $pdo->prepare('DELETE FROM sale_items WHERE sale_id=?')->execute([$sid]);
            $pdo->prepare('DELETE FROM sales WHERE id=?')->execute([$sid]);
            archive_record($pdo, 'Sale', $sale['invoice_no'], $sale['customer_name'] . ' · total ' . money((float)$sale['total']) . ' · paid ' . money((float)$sale['paid']) . ' (' . (PAYMENT_METHODS[$sale['payment_method']] ?? $sale['payment_method']) . ')', ['sale' => $sale, 'items' => $items], $reason);
            log_event('Invoice deleted: ' . $sale['invoice_no'] . ' ' . money((float)$sale['total']) . ' — stock returned. Reason: ' . $reason);
        });
        $cash = strtolower($sale['payment_method']) === 'cash' && (float)($sale['initial_paid'] ?? $sale['paid']) > 0;
        flash_go('sales', 'Invoice ' . $sale['invoice_no'] . ' deleted. Its items are back in stock and it no longer counts in sales or customer dues.' . closed_day_note($pdo, $cash ? [local_date_of($sale['created_at'])] : []));
    }
    case 'edit_sale': {
        $sid = (int)($_POST['sale_id'] ?? 0);
        $sale = fetch_row($pdo, 'SELECT * FROM sales WHERE id=?', [$sid]) ?? flash_go('sales', 'Invoice not found.', true);
        $name = trim((string)($_POST['customer_name'] ?? '')) ?: 'Walk-in Customer';
        $phone = trim((string)($_POST['customer_phone'] ?? ''));
        $note = trim((string)($_POST['note'] ?? ''));
        $method = (string)($_POST['payment_method'] ?? $sale['payment_method']);
        if (!array_key_exists($method, PAYMENT_METHODS)) flash_go('invoice', 'Choose a valid payment method.', true, ['id' => $sid]);
        if ((float)$sale['due'] > 0 && $name === 'Walk-in Customer') flash_go('invoice', 'This invoice still has a due, so it needs a customer name.', true, ['id' => $sid]);
        $customerId = $sale['customer_id'];
        if ($name !== $sale['customer_name'] || $phone !== $sale['customer_phone']) {
            $customerId = null;
            if ($phone !== '') $customerId = fetch_row($pdo, 'SELECT id FROM customers WHERE phone=? ORDER BY id LIMIT 1', [$phone])['id'] ?? null;
            if (!$customerId && $name !== 'Walk-in Customer') { $pdo->prepare('INSERT INTO customers(name,phone) VALUES(?,?)')->execute([$name, $phone]); $customerId = (int)$pdo->lastInsertId(); }
        }
        $pdo->prepare('UPDATE sales SET customer_name=?,customer_phone=?,customer_id=?,note=?,payment_method=? WHERE id=?')->execute([$name, $phone, $customerId, $note, $method, $sid]);
        $changes = [];
        foreach (['customer_name' => $name, 'customer_phone' => $phone, 'note' => $note] as $f => $v) if ((string)$sale[$f] !== $v) $changes[] = str_replace('_', ' ', $f) . ' "' . $sale[$f] . '" → "' . $v . '"';
        if ($sale['payment_method'] !== $method) $changes[] = 'payment method ' . (PAYMENT_METHODS[$sale['payment_method']] ?? $sale['payment_method']) . ' → ' . PAYMENT_METHODS[$method];
        if ($changes) log_event('Invoice ' . $sale['invoice_no'] . ' edited: ' . implode('; ', $changes));
        $cashChanged = $sale['payment_method'] !== $method && in_array('cash', [$sale['payment_method'], $method], true) && (float)($sale['initial_paid'] ?? 0) > 0;
        flash_go('invoice', ($changes ? 'Invoice updated.' : 'No changes to save.') . closed_day_note($pdo, $cashChanged ? [local_date_of($sale['created_at'])] : []), false, ['id' => $sid]);
    }

    // ---------------- Customer collections and names ----------------
    case 'delete_customer_receipt': {
        $rid = (int)($_POST['receipt_id'] ?? 0);
        $r = fetch_row($pdo, 'SELECT * FROM customer_receipts WHERE id=?', [$rid]) ?? flash_go('customers', 'Collection not found (it may already be deleted).', true);
        $reason = require_reason('customers');
        in_transaction($pdo, 'customers', [], function () use ($pdo, $r, $rid, $reason) {
            $amount = (float)$r['amount'];
            $sale = !empty($r['sale_id']) ? fetch_row($pdo, 'SELECT * FROM sales WHERE id=?', [$r['sale_id']]) : null;
            if ($sale) {
                if ((float)$sale['paid'] + 0.005 < $amount) throw new RuntimeException('The invoice this collection paid no longer shows that payment, so it cannot be undone automatically.');
                $pdo->prepare('UPDATE sales SET paid=?, due=? WHERE id=?')->execute([round((float)$sale['paid'] - $amount, 2), round((float)$sale['due'] + $amount, 2), $sale['id']]);
            } else {
                // Collections recorded before Phase 8.2 did not store the invoice: take the payment back from the
                // customer's newest invoices that received later payments.
                $remaining = $amount;
                foreach (fetch_all($pdo, 'SELECT id,paid,due,COALESCE(initial_paid,0) ip FROM sales WHERE customer_name=? AND customer_phone=? AND paid-COALESCE(initial_paid,0)>0.005 ORDER BY id DESC', [$r['customer_name'], $r['customer_phone']]) as $s) {
                    if ($remaining <= 0.005) break;
                    $part = round(min($remaining, (float)$s['paid'] - (float)$s['ip']), 2);
                    $pdo->prepare('UPDATE sales SET paid=?, due=? WHERE id=?')->execute([round((float)$s['paid'] - $part, 2), round((float)$s['due'] + $part, 2), $s['id']]);
                    $remaining = round($remaining - $part, 2);
                }
                if ($remaining > 0.005) throw new RuntimeException('Could not find the invoices this collection was applied to, so it cannot be undone automatically.');
            }
            $pdo->prepare('DELETE FROM customer_receipts WHERE id=?')->execute([$rid]);
            archive_record($pdo, 'Customer collection', '#' . $rid, $r['customer_name'] . ' · ' . money($amount) . ' (' . (PAYMENT_METHODS[$r['payment_method']] ?? $r['payment_method']) . ')', ['receipt' => $r, 'sale' => $sale], $reason);
            log_event('Customer collection deleted: ' . $r['customer_name'] . ' ' . money($amount) . ' — due restored. Reason: ' . $reason);
        });
        flash_go('customers', 'Collection deleted. ' . money((float)$r['amount']) . ' is back on ' . $r['customer_name'] . '\'s due.' . closed_day_note($pdo, strtolower($r['payment_method']) === 'cash' ? [local_date_of($r['created_at'])] : []));
    }
    case 'rename_customer': {
        [$oldName, $oldPhone] = array_pad(explode('|', (string)($_POST['customer_key'] ?? ''), 2), 2, '');
        $name = trim((string)($_POST['new_name'] ?? '')); $phone = trim((string)($_POST['new_phone'] ?? ''));
        if ($oldName === '' || $name === '' || $name === 'Walk-in Customer') flash_go('customers', 'Enter the customer\'s name.', true);
        $n = (int)sum_of($pdo, 'SELECT COUNT(*) FROM sales WHERE customer_name=? AND customer_phone=?', [$oldName, $oldPhone]);
        if (!$n) flash_go('customers', 'Customer not found.', true);
        in_transaction($pdo, 'customers', [], function () use ($pdo, $oldName, $oldPhone, $name, $phone) {
            foreach (['sales' => ['customer_name', 'customer_phone'], 'customer_receipts' => ['customer_name', 'customer_phone'], 'customers' => ['name', 'phone']] as $t => [$cn, $cp]) {
                $pdo->prepare("UPDATE $t SET $cn=?, $cp=? WHERE $cn=? AND $cp=?")->execute([$name, $phone, $oldName, $oldPhone]);
            }
            log_event('Customer renamed: "' . $oldName . '" ' . ($oldPhone ?: '(no phone)') . ' → "' . $name . '" ' . ($phone ?: '(no phone)'));
        });
        flash_go('customers', 'Customer updated on ' . $n . ' invoice(s) and their collections.');
    }

    // ---------------- Purchases, suppliers, supplier payments ----------------
    case 'delete_purchase': {
        $pid = (int)($_POST['purchase_id'] ?? 0);
        $pur = fetch_row($pdo, 'SELECT * FROM purchases WHERE id=?', [$pid]) ?? flash_go('purchases', 'Purchase not found (it may already be deleted).', true);
        $reason = require_reason('purchases');
        if ((int)sum_of($pdo, 'SELECT COUNT(*) FROM purchase_returns WHERE purchase_id=?', [$pid]) > 0) flash_go('purchases', 'This purchase has supplier returns. Delete those returns first (Returns page), then delete the purchase.', true);
        $items = fetch_all($pdo, 'SELECT * FROM purchase_items WHERE purchase_id=?', [$pid]);
        $payments = fetch_all($pdo, 'SELECT * FROM supplier_payments WHERE purchase_id=?', [$pid]);
        in_transaction($pdo, 'purchases', [], function () use ($pdo, $pur, $items, $payments, $pid, $reason) {
            foreach ($items as $it) {
                if (!$it['product_id']) continue;
                $p = product_row($pdo, (int)$it['product_id']);
                $q = (float)$it['quantity']; $S = (float)$p['stock_qty'];
                if ($S + EPS < $q) throw new RuntimeException($p['name'] . ': only ' . qty_fmt($S) . ' ' . $p['unit'] . ' in stock but this purchase added ' . qty_fmt($q) . '. Some were already sold, so the purchase cannot be deleted. Record a supplier return or a stock adjustment instead.');
                $newS = $S - $q;
                $avg = $newS > EPS ? max(0.0, ($S * (float)$p['purchase_price'] - $q * (float)$it['unit_cost']) / $newS) : (float)$p['purchase_price'];
                $pdo->prepare('UPDATE products SET stock_qty=?,purchase_price=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([round(max(0, $newS), 6), round($avg, 4), $p['id']]);
                consume_batches($pdo, (int)$p['id'], $q, 'purchase', $pid);
                record_movement($pdo, (int)$p['id'], 'purchase_void_out', $q, (float)$it['unit_cost'], 'purchase_void', $pid, 'Deleted purchase ' . $pur['purchase_no']);
            }
            $pdo->prepare('DELETE FROM supplier_payments WHERE purchase_id=?')->execute([$pid]);
            $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id=?')->execute([$pid]);
            $pdo->prepare('DELETE FROM purchases WHERE id=?')->execute([$pid]);
            archive_record($pdo, 'Purchase', $pur['purchase_no'], $pur['supplier_name'] . ' · total ' . money((float)$pur['subtotal']) . ' · paid ' . money((float)$pur['paid']), ['purchase' => $pur, 'items' => $items, 'payments' => $payments], $reason);
            log_event('Purchase deleted: ' . $pur['purchase_no'] . ' ' . money((float)$pur['subtotal']) . ' — stock and costs reversed' . ($payments ? ', ' . count($payments) . ' payment(s) removed' : '') . '. Reason: ' . $reason);
        });
        $paid = array_sum(array_map(fn($x) => (float)$x['amount'], $payments));
        $cashDays = array_map(fn($x) => local_date_of($x['created_at']), array_filter($payments, fn($x) => strtolower($x['payment_method']) === 'cash'));
        flash_go('purchases', 'Purchase ' . $pur['purchase_no'] . ' deleted. Stock and weighted-average costs were reversed.' . ($paid > 0 ? ' Payments of ' . money($paid) . ' recorded on it were removed too.' : '') . closed_day_note($pdo, $cashDays));
    }
    case 'edit_purchase': {
        $pid = (int)($_POST['purchase_id'] ?? 0); $sup = (int)($_POST['supplier_id'] ?? 0); $note = trim((string)($_POST['note'] ?? ''));
        $pur = fetch_row($pdo, 'SELECT * FROM purchases WHERE id=?', [$pid]) ?? flash_go('purchases', 'Purchase not found.', true);
        $supplier = fetch_row($pdo, 'SELECT * FROM suppliers WHERE id=?', [$sup]) ?? flash_go('purchases', 'Choose a supplier.', true);
        in_transaction($pdo, 'purchases', [], function () use ($pdo, $pur, $supplier, $pid, $note) {
            $pdo->prepare('UPDATE purchases SET supplier_id=?,supplier_name=?,note=? WHERE id=?')->execute([$supplier['id'], $supplier['name'], $note, $pid]);
            $pdo->prepare('UPDATE supplier_payments SET supplier_id=? WHERE purchase_id=?')->execute([$supplier['id'], $pid]);
            $pdo->prepare('UPDATE purchase_returns SET supplier_id=? WHERE purchase_id=?')->execute([$supplier['id'], $pid]);
            log_event('Purchase ' . $pur['purchase_no'] . ' edited: supplier "' . $pur['supplier_name'] . '" → "' . $supplier['name'] . '"' . ($note !== $pur['note'] ? '; note updated' : ''));
        });
        flash_go('purchases', 'Purchase updated.');
    }
    case 'delete_supplier_payment': {
        $id = (int)($_POST['payment_id'] ?? 0);
        $pay = fetch_row($pdo, 'SELECT sp.*,s.name supplier FROM supplier_payments sp LEFT JOIN suppliers s ON s.id=sp.supplier_id WHERE sp.id=?', [$id]) ?? flash_go('purchases', 'Payment not found (it may already be deleted).', true);
        $reason = require_reason('purchases');
        in_transaction($pdo, 'purchases', [], function () use ($pdo, $pay, $id, $reason) {
            $pur = $pay['purchase_id'] ? fetch_row($pdo, 'SELECT * FROM purchases WHERE id=?', [$pay['purchase_id']]) : null;
            if ($pur) $pdo->prepare('UPDATE purchases SET paid=?, due=? WHERE id=?')->execute([round(max(0, (float)$pur['paid'] - (float)$pay['amount']), 2), round((float)$pur['due'] + (float)$pay['amount'], 2), $pur['id']]);
            $pdo->prepare('DELETE FROM supplier_payments WHERE id=?')->execute([$id]);
            archive_record($pdo, 'Supplier payment', '#' . $id, ($pay['supplier'] ?? 'Supplier') . ' · ' . money((float)$pay['amount']) . ($pur ? ' on ' . $pur['purchase_no'] : ''), ['payment' => $pay, 'purchase' => $pur], $reason);
            log_event('Supplier payment deleted: ' . ($pay['supplier'] ?? '') . ' ' . money((float)$pay['amount']) . ($pur ? ' (' . $pur['purchase_no'] . ' is unpaid again)' : '') . '. Reason: ' . $reason);
        });
        flash_go('purchases', 'Supplier payment deleted; the supplier\'s due went back up by ' . money((float)$pay['amount']) . '.' . closed_day_note($pdo, strtolower($pay['payment_method']) === 'cash' ? [local_date_of($pay['created_at'])] : []));
    }
    case 'update_supplier': {
        $id = (int)($_POST['supplier_id'] ?? 0); $name = trim((string)($_POST['name'] ?? ''));
        $s = fetch_row($pdo, 'SELECT * FROM suppliers WHERE id=?', [$id]) ?? flash_go('purchases', 'Supplier not found.', true);
        if ($name === '') flash_go('purchases', 'Supplier name is required.', true);
        in_transaction($pdo, 'purchases', [], function () use ($pdo, $s, $id, $name) {
            $pdo->prepare('UPDATE suppliers SET name=?,phone=?,address=?,notes=? WHERE id=?')->execute([$name, trim((string)($_POST['phone'] ?? '')), trim((string)($_POST['address'] ?? '')), trim((string)($_POST['notes'] ?? '')), $id]);
            $pdo->prepare('UPDATE purchases SET supplier_name=? WHERE supplier_id=?')->execute([$name, $id]);
            log_event('Supplier edited: ' . $s['name'] . ($s['name'] !== $name ? ' → ' . $name : ''));
        });
        flash_go('purchases', 'Supplier updated.');
    }
    case 'delete_supplier': {
        $id = (int)($_POST['supplier_id'] ?? 0);
        $s = fetch_row($pdo, 'SELECT * FROM suppliers WHERE id=?', [$id]) ?? flash_go('purchases', 'Supplier not found.', true);
        $reason = require_reason('purchases');
        if ((int)sum_of($pdo, 'SELECT (SELECT COUNT(*) FROM purchases WHERE supplier_id=?)+(SELECT COUNT(*) FROM supplier_payments WHERE supplier_id=?)', [$id, $id]) > 0) {
            flash_go('purchases', $s['name'] . ' has purchases or payments, so it cannot be deleted. Delete those first, or keep the supplier.', true);
        }
        $pdo->prepare('DELETE FROM suppliers WHERE id=?')->execute([$id]);
        archive_record($pdo, 'Supplier', $s['name'], $s['phone'], ['supplier' => $s], $reason);
        log_event('Supplier deleted: ' . $s['name'] . '. Reason: ' . $reason);
        flash_go('purchases', 'Supplier deleted.');
    }

    // ---------------- Returns ----------------
    case 'delete_sales_return': {
        $rid = (int)($_POST['return_id'] ?? 0);
        $ret = fetch_row($pdo, 'SELECT * FROM sales_returns WHERE id=?', [$rid]) ?? flash_go('returns', 'Return not found (it may already be deleted).', true);
        $reason = require_reason('returns');
        if ($ret['refund_amount'] === null) flash_go('returns', 'This return was made before Phase 8 and did not record how it was settled, so it cannot be undone automatically.', true);
        $items = fetch_all($pdo, 'SELECT * FROM sales_return_items WHERE return_id=?', [$rid]);
        in_transaction($pdo, 'returns', [], function () use ($pdo, $ret, $items, $rid, $reason) {
            foreach ($items as $it) {
                if (!$it['product_id']) continue;
                $p = product_row($pdo, (int)$it['product_id']);
                if ((float)$p['stock_qty'] + EPS < (float)$it['quantity']) throw new RuntimeException($p['name'] . ': the returned goods are no longer in stock, so the return cannot be deleted.');
                $cost = (float)(fetch_row($pdo, 'SELECT unit_cost FROM sale_items WHERE id=?', [$it['sale_item_id']])['unit_cost'] ?? $p['purchase_price']);
                $pdo->prepare('UPDATE products SET stock_qty=stock_qty-?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$it['quantity'], $p['id']]);
                consume_batches($pdo, (int)$p['id'], (float)$it['quantity'], 'sales_return', $rid);
                record_movement($pdo, (int)$p['id'], 'sales_return_void_out', (float)$it['quantity'], $cost, 'sales_return_void', $rid, 'Deleted return ' . $ret['return_no']);
            }
            $sale = fetch_row($pdo, 'SELECT * FROM sales WHERE id=?', [$ret['sale_id']]);
            if ($sale) $pdo->prepare('UPDATE sales SET total=?, paid=?, due=? WHERE id=?')->execute([
                round((float)$sale['total'] + (float)$ret['total'], 2), round((float)$sale['paid'] + (float)$ret['refund_amount'], 2), round((float)$sale['due'] + (float)$ret['due_credit'], 2), $sale['id']]);
            $pdo->prepare('DELETE FROM sales_return_items WHERE return_id=?')->execute([$rid]);
            $pdo->prepare('DELETE FROM sales_returns WHERE id=?')->execute([$rid]);
            archive_record($pdo, 'Customer return', $ret['return_no'], ($sale['invoice_no'] ?? '') . ' · ' . money((float)$ret['total']), ['return' => $ret, 'items' => $items], $reason);
            log_event('Customer return deleted: ' . $ret['return_no'] . ' — invoice ' . ($sale['invoice_no'] ?? '') . ' restored. Reason: ' . $reason);
        });
        $cash = $ret['refund_method'] === 'cash' && (float)$ret['refund_amount'] > 0;
        flash_go('returns', 'Return ' . $ret['return_no'] . ' deleted. The invoice and stock are as they were before the return.' . closed_day_note($pdo, $cash ? [local_date_of($ret['created_at'])] : []));
    }
    case 'delete_purchase_return': {
        $rid = (int)($_POST['return_id'] ?? 0);
        $ret = fetch_row($pdo, 'SELECT * FROM purchase_returns WHERE id=?', [$rid]) ?? flash_go('returns', 'Return not found (it may already be deleted).', true);
        $reason = require_reason('returns');
        if ($ret['refund_amount'] === null) flash_go('returns', 'This return was made before Phase 8 and did not record how it was settled, so it cannot be undone automatically.', true);
        $items = fetch_all($pdo, 'SELECT * FROM purchase_return_items WHERE return_id=?', [$rid]);
        in_transaction($pdo, 'returns', [], function () use ($pdo, $ret, $items, $rid, $reason) {
            foreach ($items as $it) {
                if (!$it['product_id']) continue;
                $p = product_row($pdo, (int)$it['product_id']);
                $q = (float)$it['quantity']; $S = (float)$p['stock_qty']; $newS = $S + $q;
                $avg = $newS > EPS ? ($S * (float)$p['purchase_price'] + $q * (float)$it['unit_cost']) / $newS : (float)$it['unit_cost'];
                $pdo->prepare('UPDATE products SET stock_qty=?,purchase_price=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([round($newS, 6), round($avg, 4), $p['id']]);
                add_back_batch($pdo, (int)$p['id'], $q, (float)$it['unit_cost'], 'purchase_return_void', $rid, 'VOID-' . $ret['return_no']);
                record_movement($pdo, (int)$p['id'], 'purchase_return_void_in', $q, (float)$it['unit_cost'], 'purchase_return_void', $rid, 'Deleted return ' . $ret['return_no']);
            }
            $pur = fetch_row($pdo, 'SELECT * FROM purchases WHERE id=?', [$ret['purchase_id']]);
            if ($pur && (float)$ret['due_credit'] > 0) $pdo->prepare('UPDATE purchases SET due=? WHERE id=?')->execute([round((float)$pur['due'] + (float)$ret['due_credit'], 2), $pur['id']]);
            $pdo->prepare('DELETE FROM purchase_return_items WHERE return_id=?')->execute([$rid]);
            $pdo->prepare('DELETE FROM purchase_returns WHERE id=?')->execute([$rid]);
            archive_record($pdo, 'Supplier return', $ret['return_no'], ($pur['purchase_no'] ?? '') . ' · ' . money((float)$ret['total']), ['return' => $ret, 'items' => $items], $reason);
            log_event('Supplier return deleted: ' . $ret['return_no'] . ' — stock and supplier bill restored. Reason: ' . $reason);
        });
        $cash = $ret['refund_method'] === 'cash' && (float)$ret['refund_amount'] > 0;
        flash_go('returns', 'Return ' . $ret['return_no'] . ' deleted. Stock and the supplier bill are as they were before the return.' . closed_day_note($pdo, $cash ? [local_date_of($ret['created_at'])] : []));
    }

    // ---------------- Inventory ----------------
    case 'delete_stock_adjustment': {
        $mid = (int)($_POST['movement_id'] ?? 0);
        $m = fetch_row($pdo, "SELECT * FROM stock_movements WHERE id=? AND reference_type='adjustment'", [$mid]) ?? flash_go('inventory', 'Only manual stock adjustments can be deleted here.', true);
        $reason = require_reason('inventory');
        in_transaction($pdo, 'inventory', [], function () use ($pdo, $m, $mid, $reason) {
            $p = product_row($pdo, (int)$m['product_id']); $q = (float)$m['quantity'];
            if ($m['movement_type'] === 'adjustment_in') {
                if ((float)$p['stock_qty'] + EPS < $q) throw new RuntimeException($p['name'] . ': the added stock has already been used, so this adjustment cannot be deleted.');
                $pdo->prepare('UPDATE products SET stock_qty=stock_qty-?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$q, $p['id']]);
                consume_batches($pdo, (int)$p['id'], $q);
            } else {
                $pdo->prepare('UPDATE products SET stock_qty=stock_qty+?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$q, $p['id']]);
                add_back_batch($pdo, (int)$p['id'], $q, (float)$m['unit_cost'], 'adjustment_void', $mid, 'VOID-ADJ-' . $mid);
            }
            $pdo->prepare('DELETE FROM stock_movements WHERE id=?')->execute([$mid]);
            archive_record($pdo, 'Stock adjustment', '#' . $mid, $p['name'] . ' ' . ($m['movement_type'] === 'adjustment_in' ? '+' : '−') . qty_fmt($q) . ' ' . $p['unit'] . ' (' . $m['note'] . ')', ['movement' => $m], $reason);
            log_event('Stock adjustment deleted: ' . $p['name'] . ' ' . ($m['movement_type'] === 'adjustment_in' ? '+' : '−') . qty_fmt($q) . ' ' . $p['unit'] . ' reversed. Reason: ' . $reason);
        });
        flash_go('inventory', 'Stock adjustment deleted and reversed.');
    }

    // ---------------- Cash ----------------
    case 'update_cash_movement': {
        $id = (int)($_POST['movement_id'] ?? 0);
        $m = fetch_row($pdo, 'SELECT * FROM cash_movements WHERE id=?', [$id]) ?? flash_go('cashbook', 'Cash entry not found.', true);
        $type = (string)($_POST['movement_type'] ?? ''); $amount = num($_POST['amount'] ?? null); $desc = trim((string)($_POST['description'] ?? ''));
        if (!array_key_exists($type, CASH_MOVEMENT_TYPES) || $amount === false || $amount <= 0 || $desc === '') flash_go('cashbook', 'Choose a type, a positive amount and a reason.', true, ['date' => $m['movement_date']]);
        $pdo->prepare('UPDATE cash_movements SET movement_type=?,direction=?,amount=?,reason=? WHERE id=?')->execute([$type, CASH_MOVEMENT_TYPES[$type][0], round($amount, 2), mb_substr($desc, 0, 200), $id]);
        log_event('Cash entry #' . $id . ' edited: ' . (CASH_MOVEMENT_TYPES[$m['movement_type']][1] ?? $m['movement_type']) . ' ' . money((float)$m['amount']) . ' → ' . CASH_MOVEMENT_TYPES[$type][1] . ' ' . money($amount));
        flash_go('cashbook', 'Cash entry updated.' . closed_day_note($pdo, [$m['movement_date']]), false, ['date' => $m['movement_date']]);
    }
    case 'delete_cash_movement': {
        $id = (int)($_POST['movement_id'] ?? 0);
        $m = fetch_row($pdo, 'SELECT * FROM cash_movements WHERE id=?', [$id]) ?? flash_go('cashbook', 'Cash entry not found (it may already be deleted).', true);
        $reason = require_reason('cashbook', ['date' => $m['movement_date']]);
        $pdo->prepare('DELETE FROM cash_movements WHERE id=?')->execute([$id]);
        archive_record($pdo, 'Cash entry', '#' . $id, (CASH_MOVEMENT_TYPES[$m['movement_type']][1] ?? $m['movement_type']) . ' ' . money((float)$m['amount']) . ' on ' . $m['movement_date'], ['movement' => $m], $reason);
        log_event('Cash entry deleted: ' . (CASH_MOVEMENT_TYPES[$m['movement_type']][1] ?? '') . ' ' . money((float)$m['amount']) . ' on ' . $m['movement_date'] . '. Reason: ' . $reason);
        flash_go('cashbook', 'Cash entry deleted.' . closed_day_note($pdo, [$m['movement_date']]), false, ['date' => $m['movement_date']]);
    }
    case 'delete_cash_closing': {
        $date = (string)($_POST['closing_date'] ?? '');
        $c = fetch_row($pdo, 'SELECT * FROM cash_closings WHERE closing_date=?', [$date]) ?? flash_go('cashbook', 'Closing not found.', true);
        $reason = require_reason('cashbook', ['date' => $date]);
        $pdo->prepare('DELETE FROM cash_closings WHERE closing_date=?')->execute([$date]);
        archive_record($pdo, 'Cash closing', $date, 'expected ' . money((float)$c['expected_cash']) . ', counted ' . money((float)$c['counted_cash']), ['closing' => $c], $reason);
        log_event('Cash closing deleted (day reopened): ' . $date . '. Reason: ' . $reason);
        flash_go('cashbook', 'The closing for ' . $date . ' was deleted. The day is open again and can be closed afresh.', false, ['date' => $date]);
    }

    // ---------------- Categories and products ----------------
    case 'update_category': {
        $id = (int)($_POST['category_id'] ?? 0); $name = trim((string)($_POST['name'] ?? ''));
        $c = fetch_row($pdo, 'SELECT * FROM categories WHERE id=?', [$id]) ?? flash_go('products', 'Category not found.', true);
        if ($name === '' || mb_strlen($name) > 80) flash_go('products', 'Enter a category name (maximum 80 characters).', true);
        try { $pdo->prepare('UPDATE categories SET name=? WHERE id=?')->execute([$name, $id]); }
        catch (PDOException $e) { flash_go('products', 'Another category already has that name.', true); }
        log_event('Category renamed: ' . $c['name'] . ' → ' . $name);
        flash_go('products', 'Category renamed.');
    }
    case 'delete_category': {
        $id = (int)($_POST['category_id'] ?? 0);
        $c = fetch_row($pdo, 'SELECT * FROM categories WHERE id=?', [$id]) ?? flash_go('products', 'Category not found.', true);
        $reason = require_reason('products');
        $n = (int)sum_of($pdo, 'SELECT COUNT(*) FROM products WHERE category_id=? AND active=1', [$id]);
        if ($n) flash_go('products', 'The category "' . $c['name'] . '" still has ' . $n . ' product(s). Move them to another category first.', true);
        $pdo->prepare('UPDATE products SET category_id=NULL WHERE category_id=?')->execute([$id]);   // archived products become uncategorised
        $pdo->prepare('DELETE FROM categories WHERE id=?')->execute([$id]);
        archive_record($pdo, 'Category', $c['name'], '', ['category' => $c], $reason);
        log_event('Category deleted: ' . $c['name'] . '. Reason: ' . $reason);
        flash_go('products', 'Category deleted.');
    }
    case 'restore_product': {
        $id = (int)($_POST['product_id'] ?? 0);
        $p = fetch_row($pdo, 'SELECT * FROM products WHERE id=? AND active=0', [$id]) ?? flash_go('products', 'Archived product not found.', true);
        foreach (['barcode', 'sku'] as $f) {
            if ((string)$p[$f] === '') continue;
            $other = fetch_row($pdo, "SELECT name FROM products WHERE active=1 AND $f=? AND id<>?", [$p[$f], $id]);
            if ($other) flash_go('products', 'Cannot restore: its ' . strtoupper($f) . ' ' . $p[$f] . ' is now used by "' . $other['name'] . '".', true);
        }
        $pdo->prepare('UPDATE products SET active=1,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
        log_event('Product restored from archive: ' . $p['name']);
        flash_go('products', $p['name'] . ' restored. It is back in the product list and POS.');
    }
    }
}

/** Small inline delete form; the reason is asked for by a browser prompt (see the script at the end of index.php). */
function delete_form(string $action, array $fields, string $prompt, string $label = 'Delete'): string {
    $html = '<form method="post" class="js-reason inline-del" data-prompt="' . h($prompt) . '"><input type="hidden" name="csrf" value="' . h(csrf()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
    foreach ($fields as $k => $v) $html .= '<input type="hidden" name="' . h($k) . '" value="' . h((string)$v) . '">';
    return $html . '<input type="hidden" name="reason" value=""><button class="link-danger">' . h($label) . '</button></form>';
}
