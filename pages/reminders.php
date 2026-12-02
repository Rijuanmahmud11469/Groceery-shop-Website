<?php
/** Important dates and the "needs attention" list with WhatsApp tap-to-send. Admin and cashier. Included from index.php. */
if (!defined('RG_APP')) { http_response_code(403); exit; }
$att = attention_list($pdo, (int)auto_setting('alert_days'), (int)auto_setting('expiry_days'));
$admin = is_admin();
$reminderRows = $pdo->query("SELECT r.*, u.username FROM reminders r LEFT JOIN users u ON u.id=r.user_id ORDER BY CASE r.status WHEN 'active' THEN 0 ELSE 1 END, r.due_date, r.id LIMIT 200")->fetchAll();
$editRem = isset($_GET['edit']) ? fetch_row($pdo, 'SELECT * FROM reminders WHERE id=?', [(int)$_GET['edit']]) : null;
if ($editRem && !$admin && (int)$editRem['user_id'] !== current_user_id()) $editRem = null;
$rf = $editRem ?? ['title' => '', 'due_date' => date('Y-m-d', strtotime('+7 days')), 'repeat_every' => 'none', 'notify_days_before' => 3, 'contact_name' => '', 'contact_phone' => '', 'message' => '', 'amount' => ''];
$waBtn = fn(string $url) => $url === '' ? '<small>No valid mobile</small>' : '<a class="btn secondary whatsapp-link" target="_blank" rel="noopener" href="' . h($url) . '" title="Opens WhatsApp with the message ready. Check it, then press send.">WhatsApp</a>';
$dueChip = fn(int $d) => '<small class="' . ($d < 0 ? 'due-text' : ($d <= 1 ? 'warn-text' : '')) . '">' . h(due_label($d)) . '</small>';
$total = count($att['dates']) + count($att['low_stock']) + count($att['expired']) + count($att['expiring']) + ($admin ? count($att['loans']) : 0);
?>
<div class="page-heading"><div><div class="eyebrow">REMINDERS · v9</div><h1>Reminders & important dates</h1><p>Everything that needs attention in the next <?= (int)auto_setting('alert_days') ?> days, with one-tap WhatsApp messages.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
<div class="inventory-stats">
  <div class="metric-card"><div class="metric-top"><span>Needs attention</span><span class="metric-icon peach">!</span></div><strong><?= $total ?></strong><small>Dates, stock and expiry<?= $admin ? ', loans' : '' ?></small></div>
  <div class="metric-card"><div class="metric-top"><span>Customers owing</span><span class="metric-icon sky">♙</span></div><strong><?= count($att['customers']) ?></strong><small><?= money(array_sum(array_column($att['customers'], 'due'))) ?> in total</small></div>
  <?php if ($admin): ?><div class="metric-card"><div class="metric-top"><span>We owe suppliers</span><span class="metric-icon lavender">↙</span></div><strong><?= money(array_sum(array_column($att['suppliers'], 'due'))) ?></strong><small><?= count($att['suppliers']) ?> supplier(s)</small></div><?php endif; ?>
</div>

<div class="products-layout">
<section class="panel product-form-panel">
  <div class="panel-head"><div><h3>Coming up</h3><p>Tap WhatsApp to open the message ready to send. Nothing is sent until you press send in WhatsApp.</p></div><span class="panel-icon">◷</span></div>
  <?php if ($admin && $att['loans']): ?><h4 class="mini-head">Loan instalments we must pay</h4>
    <?php foreach ($att['loans'] as $l): ?><div class="expense-break-row"><span><b><?= h($l['lender_name']) ?></b> · <?= money((float)$l['next_amount']) ?><br><?= h(date('d M Y', strtotime($l['next_due_date']))) ?> <?= $dueChip($l['days']) ?></span><span><?= $waBtn($l['wa']) ?> <a class="btn secondary" href="?page=loans">Pay</a></span></div><?php endforeach; endif; ?>
  <?php if ($att['dates']): ?><h4 class="mini-head">Important dates</h4>
    <?php foreach ($att['dates'] as $r): ?><div class="expense-break-row"><span><b><?= h($r['title']) ?></b><?= (float)$r['amount'] > 0 ? ' · ' . money((float)$r['amount']) : '' ?><br><?= h(date('d M Y', strtotime($r['due_date']))) ?> <?= $dueChip($r['days']) ?><?= $r['contact_name'] !== '' ? ' · ' . h($r['contact_name']) : '' ?></span>
      <span><?= $r['contact_phone'] !== '' ? $waBtn($r['wa']) : '' ?> <form method="post" class="inline-del"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="reminder_done"><input type="hidden" name="reminder_id" value="<?= (int)$r['id'] ?>"><button class="btn secondary" title="<?= $r['repeat_every'] !== 'none' ? 'Moves it to the next date' : 'Removes it from this list' ?>">Done ✓</button></form></span></div><?php endforeach; endif; ?>
  <?php if ($att['expired'] || $att['expiring']): ?><h4 class="mini-head">Expiry</h4>
    <?php foreach ($att['expired'] as $b): ?><div class="expense-break-row"><span><b><?= h($b['name']) ?></b> · <?= h(qty_fmt((float)$b['quantity_remaining'])) ?> <?= h($b['unit']) ?><br><small class="due-text">Expired <?= h(date('d M Y', strtotime($b['expiry_date']))) ?> — remove from the shelf</small></span><span></span></div><?php endforeach; ?>
    <?php foreach ($att['expiring'] as $b): $d = days_until($b['expiry_date']); ?><div class="expense-break-row"><span><b><?= h($b['name']) ?></b> · <?= h(qty_fmt((float)$b['quantity_remaining'])) ?> <?= h($b['unit']) ?><br><small class="<?= $d <= 7 ? 'warn-text' : '' ?>">Expires <?= h(date('d M Y', strtotime($b['expiry_date']))) ?> (<?= h(due_label($d)) ?>)</small></span><span></span></div><?php endforeach; endif; ?>
  <?php if ($att['low_stock']): ?><h4 class="mini-head">Low stock</h4>
    <?php foreach ($att['low_stock'] as $p): ?><div class="expense-break-row"><span><b><?= h($p['name']) ?></b><br><small class="<?= (float)$p['stock_qty'] <= 0 ? 'due-text' : 'warn-text' ?>"><?= h(qty_fmt((float)$p['stock_qty'])) ?> <?= h($p['unit']) ?> left (minimum <?= h(qty_fmt((float)$p['min_stock'])) ?>)</small></span><span><?= can_page('purchases') ? '<a class="btn secondary" href="?page=purchases">Reorder</a>' : '' ?></span></div><?php endforeach; endif; ?>
  <?php if ($total === 0): ?><div class="empty-state"><div>✓</div><b>Nothing needs attention right now.</b></div><?php endif; ?>
</section>

<section class="panel categories-panel" id="reminder-form"><div class="panel-head"><div><h3><?= $editRem ? 'Edit reminder' : 'Add an important date' ?></h3><p>Rent, electricity bill, trade licence renewal, a promise to a customer…</p></div><span class="panel-icon"><?= $editRem ? '✎' : '＋' ?></span></div>
  <form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_reminder"><?php if ($editRem): ?><input type="hidden" name="reminder_id" value="<?= (int)$editRem['id'] ?>"><?php endif; ?>
    <label>What is it? *<input name="title" required maxlength="150" value="<?= h($rf['title']) ?>" placeholder="e.g. Shop rent"></label>
    <label>Date *<input type="date" name="due_date" required value="<?= h($rf['due_date']) ?>"></label>
    <label>Repeats<select name="repeat_every"><?php foreach (REMINDER_REPEATS as $k => $v): ?><option value="<?= $k ?>" <?= $rf['repeat_every'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
    <label>Remind me this many days before<input type="number" name="notify_days_before" min="0" max="60" value="<?= (int)$rf['notify_days_before'] ?>"></label>
    <label>Amount (৳, optional)<input type="number" name="amount" min="0" step="0.01" value="<?= h((string)$rf['amount']) ?>"></label>
    <label>Contact name (optional)<input name="contact_name" value="<?= h($rf['contact_name']) ?>" placeholder="e.g. Landlord"></label>
    <label>Contact mobile (for WhatsApp)<input name="contact_phone" value="<?= h($rf['contact_phone']) ?>" placeholder="01XXXXXXXXX"></label>
    <label>WhatsApp message (optional)<textarea name="message" rows="3" placeholder="Leave empty to use the standard message"><?= h($rf['message']) ?></textarea></label>
    <div class="form-end"><?php if ($editRem): ?><a class="btn secondary" href="?page=reminders">Cancel</a><?php endif; ?><button class="btn primary"><?= $editRem ? 'Save changes' : 'Add reminder' ?> →</button></div>
  </form>
</section>
</div>

<div class="products-layout">
<section class="panel product-form-panel"><div class="panel-head"><div><h3>Customers who owe us</h3><p>Largest balance first. The message is the template from Automation settings.</p></div><span class="panel-icon">♙</span></div>
  <div class="table-scroll"><table class="data-table"><thead><tr><th>CUSTOMER</th><th>PHONE</th><th>DUE</th><th>OLDEST</th><th></th></tr></thead><tbody>
  <?php if (!$att['customers']): ?><tr><td colspan="5" class="no-results">No customer dues.</td></tr><?php else: foreach (array_slice($att['customers'], 0, 40) as $c): ?>
    <tr><td><b><?= h($c['customer_name']) ?></b></td><td><?= h($c['customer_phone'] ?: '—') ?></td><td><b class="due-text"><?= money((float)$c['due']) ?></b></td><td><?= (int)$c['days_owed'] ?> day(s)</td><td><?= $waBtn($c['wa']) ?></td></tr>
  <?php endforeach; endif; ?></tbody></table></div>
  <?php if (count($att['customers']) > 40): ?><p class="muted small">Showing the 40 largest. <a href="?page=customers">All customers →</a></p><?php endif; ?>
</section>
<?php if ($admin): ?>
<section class="panel categories-panel"><div class="panel-head"><div><h3>Suppliers we owe</h3><p>Let them know when you will pay.</p></div><span class="panel-icon">↙</span></div>
  <?php if (!$att['suppliers']): ?><div class="empty-state"><div>✓</div><b>Nothing owed to suppliers.</b></div><?php else: foreach ($att['suppliers'] as $s): ?>
    <div class="expense-break-row"><span><b><?= h($s['name']) ?></b><br><small><?= money((float)$s['due']) ?> · oldest <?= (int)$s['days_owed'] ?> day(s)</small></span><span><?= $waBtn($s['wa']) ?></span></div>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>
</div>

<section class="panel inventory-table-panel"><h3>All reminders</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>WHAT</th><th>REPEATS</th><th>CONTACT</th><th>AMOUNT</th><th>STATUS</th><th>ADDED BY</th><th></th></tr></thead><tbody>
<?php if (!$reminderRows): ?><tr><td colspan="8" class="no-results">No reminders yet. Add rent, bills and licence renewals so you never miss them.</td></tr><?php else: foreach ($reminderRows as $r): $mine = $admin || (int)$r['user_id'] === current_user_id(); ?>
  <tr><td><?= h(date('d M Y', strtotime($r['due_date']))) ?><?= $r['status'] === 'active' ? '<br>' . $dueChip(days_until($r['due_date'])) : '' ?></td><td><b><?= h($r['title']) ?></b></td><td><?= h(REMINDER_REPEATS[$r['repeat_every']] ?? '') ?></td><td><?= h(trim($r['contact_name'] . ' ' . $r['contact_phone']) ?: '—') ?></td><td><?= (float)$r['amount'] > 0 ? money((float)$r['amount']) : '—' ?></td>
  <td><?= $r['status'] === 'active' ? 'Active' : 'Done ✓' ?></td><td><?= h($r['username'] ?? '—') ?></td>
  <td><div class="row-actions"><?php if ($mine): ?><a href="?page=reminders&edit=<?= (int)$r['id'] ?>#reminder-form"><?= $r['status'] === 'active' ? 'Edit' : 'Reopen' ?></a><?php endif; ?><?php if ($admin): ?><?= delete_form('delete_reminder', ['reminder_id' => $r['id']], 'Delete the reminder "' . $r['title'] . '"? Type the reason:') ?><?php endif; ?></div></td></tr>
<?php endforeach; endif; ?>
</tbody></table></div></section>
