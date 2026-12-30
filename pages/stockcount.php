<?php
/** Stock count: type the quantity on the shelf for many products, save once. Admin and inventory. */
if (!defined('RG_APP')) { http_response_code(403); exit; }
$cats = $pdo->query('SELECT id,name FROM categories ORDER BY name COLLATE NOCASE')->fetchAll();
$cat = (int)($_GET['cat'] ?? 0); $only = ($_GET['only'] ?? '') === 'zero';
$sql = 'SELECT p.id,p.name,p.sku,p.unit,p.stock_qty,c.name cat FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.active=1'
     . ($cat ? ' AND p.category_id=' . $cat : '') . ($only ? ' AND p.stock_qty<=0' : '') . ' ORDER BY c.name COLLATE NOCASE, p.name COLLATE NOCASE';
$list = $pdo->query($sql)->fetchAll();
$zero = (int)$pdo->query('SELECT COUNT(*) FROM products WHERE active=1 AND stock_qty<=0')->fetchColumn();
?>
<div class="page-heading"><div><div class="eyebrow">PRODUCTS · STOCK COUNT</div><h1>Count stock</h1><p>Type how many of each item are on the shelf, then save once. Leave a box empty to keep its stock. Items with 0 stock do not appear at the POS checkout.</p></div><a class="btn secondary" href="?page=products">← Products</a></div>
<section class="panel inventory-table-panel">
  <form method="get" class="inline-form"><input type="hidden" name="page" value="stockcount">
    <select name="cat" aria-label="Category"><option value="0">All categories</option><?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $cat === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
    <label class="check"><input type="checkbox" name="only" value="zero" <?= $only ? 'checked' : '' ?>> Only items with no stock (<?= $zero ?>)</label>
    <button class="btn secondary">Show</button>
  </form>
  <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_stock_count"><input type="hidden" name="cat" value="<?= $cat ?: '' ?>"><input type="hidden" name="only" value="<?= $only ? 'zero' : '' ?>">
  <div class="table-scroll"><table class="data-table"><thead><tr><th>CATEGORY</th><th>PRODUCT</th><th>CODE</th><th>NOW</th><th>COUNTED</th></tr></thead><tbody>
  <?php if (!$list): ?><tr><td colspan="5" class="no-results">No products here.</td></tr><?php else: foreach ($list as $p): ?>
    <tr><td><?= h($p['cat'] ?? 'Uncategorized') ?></td><td><b><?= h($p['name']) ?></b></td><td><?= h($p['sku'] ?: '—') ?></td>
      <td class="<?= (float)$p['stock_qty'] <= 0 ? 'due-text' : '' ?>"><?= h(qty_fmt((float)$p['stock_qty'])) ?> <?= h($p['unit']) ?></td>
      <td><input type="number" name="count[<?= (int)$p['id'] ?>]" min="0" step="0.001" inputmode="decimal" placeholder="—" aria-label="Counted quantity of <?= h($p['name']) ?>" style="max-width:110px"></td></tr>
  <?php endforeach; endif; ?>
  </tbody></table></div>
  <div class="form-end" style="margin-top:12px"><button class="btn primary">Save stock →</button></div>
  </form>
</section>
