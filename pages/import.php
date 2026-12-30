<?php
/** Import products: step 1 read a list (order website or file), step 2 check and import. Admin only. */
if (!defined('RG_APP')) { http_response_code(403); exit; }
$rows = $_SESSION['import_rows'] ?? null;
$plan = $rows ? import_plan($pdo, $rows) : [];
$count = fn($d) => count(array_filter($plan, fn($r) => $r['do'] === $d));
$noBuy = count(array_filter($plan, fn($r) => $r['do'] === 'add' && !(($r['purchase'] ?? 0) > 0)));
$noStock = count(array_filter($plan, fn($r) => $r['do'] === 'add' && $r['stock'] === null));
$url = app_setting('import_url') ?: IMPORT_DEFAULT_URL;
$label = ['add' => ['New', 'paid-text'], 'update' => ['Update', 'warn-text'], 'same' => ['Already up to date', ''], 'skip' => ['Skipped', 'due-text']];
$unitNames = ['kg' => 'kg', 'g' => 'g', 'litre' => 'L', 'ml' => 'ml', 'piece' => 'piece', 'packet' => 'packet', 'carton' => 'carton', 'dozen' => 'dozen', 'bottle' => 'bottle', 'box' => 'box'];
?>
<div class="page-heading"><div><div class="eyebrow">PRODUCTS · IMPORT</div><h1>Import products</h1><p>Bring in every item from your order website or from a file, without typing. Nothing is saved until you press Import.</p></div><a class="btn secondary" href="?page=products">← Products</a></div>

<?php if (!$rows): ?>
<div class="products-layout">
<section class="panel product-form-panel"><div class="panel-head"><div><h3>1 · From your order website</h3><p>Reads the current price list of Rayan's Grocery online (140 items with prices and categories).</p></div><span class="panel-icon">⇣</span></div>
  <form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="import_check"><input type="hidden" name="source" value="url">
    <label>Price list address<input name="url" value="<?= h($url) ?>" required></label>
    <div class="form-end"><button class="btn primary">Read the list →</button></div>
  </form>
</section>
<section class="panel categories-panel"><div class="panel-head"><div><h3>…or from a file</h3><p>JSON or CSV from any other program. Excel: File → Save As → CSV UTF-8 first.</p></div><span class="panel-icon">▤</span></div>
  <form method="post" enctype="multipart/form-data" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="import_check"><input type="hidden" name="source" value="file">
    <label>File<input type="file" name="import_file" accept=".json,.csv,.txt,application/json,text/csv" required></label>
    <p class="field-help">Columns it understands: name, price (selling), category, unit, code/SKU, barcode, purchase price, wholesale price, stock, low stock, notes, Bangla name, size.</p>
    <div class="form-end"><button class="btn primary">Read the file →</button></div>
  </form>
</section>
</div>
<?php else: ?>
<div class="inventory-stats">
  <div class="metric-card"><div class="metric-top"><span>New products</span><span class="metric-icon mint">＋</span></div><strong><?= $count('add') ?></strong><small>Will be added</small></div>
  <div class="metric-card"><div class="metric-top"><span>Already in the shop</span><span class="metric-icon sky">✎</span></div><strong><?= $count('update') ?> to update</strong><small><?= $count('same') ?> already up to date</small></div>
  <div class="metric-card"><div class="metric-top"><span>Skipped</span><span class="metric-icon peach">!</span></div><strong><?= $count('skip') ?></strong><small>See the reason in the list</small></div>
</div>
<section class="panel inventory-table-panel"><div class="panel-head"><div><h3>2 · Check and import</h3><p>Read from <?= h($_SESSION['import_source'] ?? '') ?>. Products are matched by code (SKU), then barcode, then name, so importing again later only updates prices.</p></div></div>
  <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="import_commit">
    <label class="check span-2"><input type="checkbox" name="update_existing" value="1" checked> Update the name and selling price of products that are already in the shop (stock is never changed)</label>
    <label>Opening stock for each new product<input type="number" name="opening_stock" min="0" step="0.001" value="0"></label>
    <p class="field-help">Leave 0: the Count stock page opens next so you can type what is on the shelf. Items with 0 stock do not show at the POS checkout.</p>
    <?php if ($noBuy): ?><p class="span-2 warn-text">⚠ <?= $noBuy ?> new products have no buying price in the list. They are saved with buying price 0, so profit reports will be too high until you enter buying prices (Products → Edit, or Pricing advisor).</p><?php endif; ?>
    <div class="span-2 form-end"><button class="btn secondary" form="importCancel">Cancel</button><button class="btn primary">Import <?= $count('add') + $count('update') ?> products →</button></div>
  </form>
  <form id="importCancel" method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="import_cancel"></form>
  <div class="table-scroll"><table class="data-table"><thead><tr><th>#</th><th>WHAT HAPPENS</th><th>CODE</th><th>NAME</th><th>CATEGORY</th><th>UNIT</th><th>SELL PRICE</th><th>BUY PRICE</th><th>NOTE</th></tr></thead><tbody>
  <?php foreach ($plan as $r): [$txt, $cls] = $label[$r['do']]; ?>
    <tr><td><?= (int)$r['line'] ?></td><td><b class="<?= $cls ?>"><?= h($txt) ?></b></td><td><?= h($r['sku'] ?: '—') ?></td>
      <td><b><?= h($r['name'] ?: '—') ?></b><?= $r['name_bn'] !== '' ? '<br><small>' . h($r['name_bn']) . '</small>' : '' ?></td>
      <td><?= h($r['category'] ?: 'Uncategorized') ?></td><td><?= h($unitNames[$r['unit']] ?? $r['unit']) ?></td>
      <td><?= $r['selling'] === null || $r['selling'] === false ? '—' : money((float)$r['selling']) ?></td><td><?= ($r['purchase'] ?? 0) > 0 ? money((float)$r['purchase']) : '—' ?></td>
      <td><small><?= h(implode('; ', array_filter([$r['problem'], implode('; ', $r['changes'] ?? []), implode('; ', $r['warn']), $r['available'] ? '' : 'out of stock on the order site']))) ?></small></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
