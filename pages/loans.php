<?php
/** Loans the shop took (money we owe). Administrator only. Included from index.php. */
if (!defined('RG_APP')) { http_response_code(403); exit; }
$loanRows = loans_overview($pdo, false);
$active = array_filter($loanRows, fn($l) => $l['status'] === 'active');
$owed = array_sum(array_column($active, 'balance'));
$soon = array_filter($active, fn($l) => $l['next_due_date'] && days_until($l['next_due_date']) <= 7);
$paidMonth = sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM loan_payments WHERE substr(payment_date,1,7)=substr(localdate('now'),1,7)", []);
$editLoan = isset($_GET['edit']) ? fetch_row($pdo, 'SELECT * FROM loans WHERE id=?', [(int)$_GET['edit']]) : null;
$lf = $editLoan ?? ['lender_name' => '', 'lender_phone' => '', 'principal' => '', 'received_date' => date('Y-m-d'), 'received_method' => 'cash', 'instalment_amount' => '', 'frequency' => 'monthly', 'next_due_date' => date('Y-m-d', strtotime('+1 month')), 'notes' => ''];
$payments = $pdo->query('SELECT p.*, l.lender_name, u.username FROM loan_payments p JOIN loans l ON l.id=p.loan_id LEFT JOIN users u ON u.id=p.user_id ORDER BY p.payment_date DESC, p.id DESC LIMIT 60')->fetchAll();
$shop = $settings['shop_name'] ?: APP_NAME;
?>
<div class="page-heading"><div><div class="eyebrow">MONEY WE OWE · v9</div><h1>Loans & instalments</h1><p>Money the shop borrowed, what is left to pay, and when the next instalment is due.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
<div class="inventory-stats">
  <div class="metric-card"><div class="metric-top"><span>Still to repay</span><span class="metric-icon peach">৳</span></div><strong><?= money($owed) ?></strong><small><?= count($active) ?> active loan(s)</small></div>
  <div class="metric-card"><div class="metric-top"><span>Due in the next 7 days</span><span class="metric-icon sky">◷</span></div><strong><?= money(array_sum(array_column($soon, 'next_amount'))) ?></strong><small><?= count($soon) ?> instalment(s)</small></div>
  <div class="metric-card"><div class="metric-top"><span>Repaid this month</span><span class="metric-icon mint">✓</span></div><strong><?= money($paidMonth) ?></strong><small>All payment methods</small></div>
</div>
<div class="products-layout">
<section class="panel product-form-panel" id="loan-form"><div class="panel-head"><div><h3><?= $editLoan ? 'Edit loan from ' . h($editLoan['lender_name']) : 'Record a loan' ?></h3><p>Cash loans are counted in that day's cash closing. Repayments move the next due date forward automatically.</p></div><span class="panel-icon"><?= $editLoan ? '✎' : '＋' ?></span></div>
  <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_loan"><?php if ($editLoan): ?><input type="hidden" name="loan_id" value="<?= (int)$editLoan['id'] ?>"><?php endif; ?>
    <label>Lender (person, bank or NGO) *<input name="lender_name" required maxlength="120" value="<?= h($lf['lender_name']) ?>" placeholder="e.g. BRAC, Karim bhai"></label>
    <label>Lender's mobile (for WhatsApp)<input name="lender_phone" value="<?= h($lf['lender_phone']) ?>" placeholder="01XXXXXXXXX"></label>
    <label>Amount borrowed (৳) *<input type="number" name="principal" min="0.01" step="0.01" required value="<?= h($lf['principal']) ?>"></label>
    <label>Date received *<input type="date" name="received_date" required max="<?= date('Y-m-d') ?>" value="<?= h($lf['received_date']) ?>"></label>
    <label>Received as<select name="received_method"><?php foreach (PAYMENT_METHODS as $k => $v): ?><option value="<?= $k ?>" <?= $lf['received_method'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
    <label>Repayment<select name="frequency"><?php foreach (LOAN_FREQUENCIES as $k => $v): ?><option value="<?= $k ?>" <?= $lf['frequency'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
    <label>Instalment amount (৳)<input type="number" name="instalment_amount" min="0" step="0.01" value="<?= h($lf['instalment_amount']) ?>" placeholder="0 = whole balance"></label>
    <label>Next payment due<input type="date" name="next_due_date" value="<?= h((string)$lf['next_due_date']) ?>"></label>
    <label class="span-2">Notes<input name="notes" value="<?= h($lf['notes']) ?>" placeholder="Interest, agreement details…"></label>
    <div class="span-2 form-end"><?php if ($editLoan): ?><a class="btn secondary" href="?page=loans">Cancel</a><?php endif; ?><button class="btn primary"><?= $editLoan ? 'Save changes' : 'Save loan' ?> →</button></div>
  </form>
</section>
<section class="panel categories-panel"><div class="panel-head"><div><h3>Coming up</h3><p>Next instalments, soonest first.</p></div><span class="panel-icon">◷</span></div>
  <?php if (!$active): ?><div class="empty-state"><div>✓</div><b>No loans to repay.</b></div><?php else: foreach (array_slice($active, 0, 8) as $l): $d = $l['next_due_date'] ? days_until($l['next_due_date']) : null; ?>
    <div class="expense-break-row"><span><b><?= h($l['lender_name']) ?></b><br><small class="<?= $d !== null && $d < 0 ? 'due-text' : '' ?>"><?= $l['next_due_date'] ? h(date('d M Y', strtotime($l['next_due_date']))) . ' · ' . h(due_label($d)) : 'No date set' ?></small></span><b><?= money((float)$l['next_amount']) ?></b></div>
  <?php endforeach; endif; ?>
</section>
</div>
<section class="panel inventory-table-panel"><h3>All loans</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>LENDER</th><th>RECEIVED</th><th>BORROWED</th><th>REPAID</th><th>BALANCE</th><th>NEXT DUE</th><th>PAY AN INSTALMENT</th><th></th></tr></thead><tbody>
<?php if (!$loanRows): ?><tr><td colspan="8" class="no-results">No loans recorded yet.</td></tr><?php else: foreach ($loanRows as $l):
  $wa = $l['status'] === 'active' && $l['next_due_date'] ? wa_link($l['lender_phone'], fill_template(template('tpl_lender'), ['name' => $l['lender_name'], 'amount' => number_format((float)$l['next_amount'], 2), 'date' => date('d M Y', strtotime($l['next_due_date'])), 'shop' => $shop])) : ''; ?>
  <tr><td><b><?= h($l['lender_name']) ?></b><br><small><?= h($l['lender_phone'] ?: '—') ?><?= $l['notes'] !== '' ? ' · ' . h($l['notes']) : '' ?></small></td>
  <td><?= h(date('d M Y', strtotime($l['received_date']))) ?><br><small><?= h(PAYMENT_METHODS[$l['received_method']] ?? $l['received_method']) ?></small></td>
  <td><?= money((float)$l['principal']) ?></td><td><?= money((float)$l['paid']) ?></td>
  <td><b class="<?= $l['balance'] > 0 ? 'due-text' : 'paid-text' ?>"><?= $l['status'] === 'closed' ? 'Repaid ✓' : money($l['balance']) ?></b></td>
  <td><?php if ($l['status'] === 'active' && $l['next_due_date']): $d = days_until($l['next_due_date']); ?><?= h(date('d M Y', strtotime($l['next_due_date']))) ?><br><small class="<?= $d < 0 ? 'due-text' : '' ?>"><?= h(due_label($d)) ?> · <?= money((float)$l['next_amount']) ?></small><?php else: ?>—<?php endif; ?>
    <?php if ($wa): ?><br><a class="btn secondary whatsapp-link" target="_blank" rel="noopener" href="<?= h($wa) ?>" title="Opens WhatsApp with the message ready. Check it, then press send.">WhatsApp</a><?php endif; ?></td>
  <td><?php if ($l['status'] === 'active'): ?><details class="inline-edit"><summary>Record payment</summary><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="record_loan_payment"><input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
      <input type="number" name="amount" min="0.01" max="<?= h((string)$l['balance']) ?>" step="0.01" required value="<?= h((string)$l['next_amount']) ?>" aria-label="Amount">
      <input type="date" name="payment_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required aria-label="Date">
      <select name="method" aria-label="Paid with"><?php foreach (PAYMENT_METHODS as $k => $v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select>
      <input name="note" placeholder="Note"><button class="btn primary">Save</button></form></details><?php else: ?>—<?php endif; ?></td>
  <td><div class="row-actions"><a href="?page=loans&edit=<?= (int)$l['id'] ?>#loan-form">Edit</a><?php if ((float)$l['paid'] <= 0): ?><?= delete_form('delete_loan', ['loan_id' => $l['id']], 'Delete the loan from ' . $l['lender_name'] . ' (' . money((float)$l['principal']) . ')? Type the reason:') ?><?php endif; ?></div></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div></section>
<section class="panel inventory-table-panel"><h3>Repayment history</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>LENDER</th><th>AMOUNT</th><th>PAID WITH</th><th>NOTE</th><th>BY</th><th></th></tr></thead><tbody>
<?php if (!$payments): ?><tr><td colspan="7" class="no-results">No repayments yet.</td></tr><?php else: foreach ($payments as $p): ?>
  <tr><td><?= h(date('d M Y', strtotime($p['payment_date']))) ?></td><td><?= h($p['lender_name']) ?></td><td><?= money((float)$p['amount']) ?></td><td><?= h(PAYMENT_METHODS[$p['method']] ?? $p['method']) ?></td><td><?= h($p['note']) ?></td><td><?= h($p['username'] ?? '—') ?></td>
  <td><?= delete_form('delete_loan_payment', ['payment_id' => $p['id']], 'Delete this repayment of ' . money((float)$p['amount']) . ' to ' . $p['lender_name'] . '? The balance goes back up. Type the reason:') ?></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div></section>
