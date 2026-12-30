<?php
/**
 * Rayan's Grocery — import products from the order website (rayans-grocery.pages.dev/api/products),
 * or from a JSON / CSV file exported by any other program. Two steps: check (nothing saved), then import.
 * Administrator only. Stock is never changed for products that already exist.
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const IMPORT_DEFAULT_URL = 'https://rayans-grocery.pages.dev/api/products';
const IMPORT_MAX_ROWS = 5000;
const IMPORT_SIZE_WORDS = ["\u{09AC}\u{09DC}" => 'Large', "\u{09AC}\u{09A1}\u{09BC}" => 'Large', 'মাঝারি' => 'Medium', 'ছোট' => 'Small'];   // বড় in both spellings

/** Lower-case, spaces/underscores/dashes removed: "Selling Price" → "sellingprice". */
function import_key(string $h): string { return preg_replace('/[\s_\-\.\(\)\/]+/u', '', mb_strtolower(trim($h, " \t\n\r\0\x0B\xEF\xBB\xBF"))); }

/** Column names other programs use, for each product field. */
const IMPORT_ALIASES = [
    'sku'       => ['id', 'sku', 'code', 'productcode', 'itemcode', 'skuproductcode'],
    'barcode'   => ['barcode', 'ean', 'upc', 'gtin'],
    'name'      => ['name', 'productname', 'product', 'item', 'itemname', 'nameen', 'title', 'description'],
    'name_bn'   => ['namebn', 'bangla', 'banglaname', 'namebangla', 'bengali'],
    'size'      => ['size', 'pack', 'packsize', 'variant', 'weight'],
    'category'  => ['category', 'categoryname', 'group', 'type', 'department'],
    'unit'      => ['unit', 'uom', 'unitname'],
    'selling'   => ['price', 'sellingprice', 'sellprice', 'retailprice', 'retailsellingprice', 'mrp', 'saleprice', 'rate'],
    'purchase'  => ['purchaseprice', 'buyprice', 'buyingprice', 'cost', 'costprice', 'unitcost'],
    'wholesale' => ['wholesaleprice', 'wholesale', 'tradeprice'],
    'stock'     => ['stock', 'stockqty', 'quantity', 'qty', 'currentstock', 'currentstockquantity', 'instock', 'available'],
    'min_stock' => ['minstock', 'lowstock', 'lowstockalertat', 'reorderlevel', 'minimum'],
    'notes'     => ['notes', 'note', 'remarks', 'details'],
];

/** Turns decoded rows (arrays keyed by column name) into product rows the POS understands. */
function import_normalize(array $raw): array {
    $out = [];
    foreach (array_slice($raw, 0, IMPORT_MAX_ROWS) as $n => $row) {
        if (!is_array($row)) continue;
        $f = [];
        foreach ($row as $k => $v) {
            $key = import_key((string)$k);
            foreach (IMPORT_ALIASES as $field => $aliases) if (!isset($f[$field]) && in_array($key, $aliases, true)) { $f[$field] = is_scalar($v) ? trim((string)$v) : ''; break; }
        }
        $size = $f['size'] ?? '';
        $size = IMPORT_SIZE_WORDS[$size] ?? $size;
        $name = preg_replace('/\s+/u', ' ', trim(($f['name'] ?? '')));
        if ($size !== '' && !in_array(mb_strtolower($size), ['regular', 'single', 'piece', ''], true) && mb_stripos($name, $size) === false) $name .= ' ' . $size;
        // "stock" may be a number (quantity) or yes/no (available on the order site)
        $stockRaw = mb_strtolower($f['stock'] ?? '');
        $available = !in_array($stockRaw, ['no', 'n', 'false', '0', 'out', 'out of stock'], true);
        $qty = is_numeric($stockRaw) ? (float)$stockRaw : null;
        $money = fn($k) => isset($f[$k]) && $f[$k] !== '' ? (is_numeric($p = str_replace([',', '৳', 'Tk', 'tk', ' '], '', $f[$k])) ? (float)$p : false) : null;
        $out[] = [
            'line' => $n + 1, 'sku' => mb_substr($f['sku'] ?? '', 0, 60), 'barcode' => preg_replace('/\s+/', '', $f['barcode'] ?? ''),
            'name' => $name, 'name_bn' => $f['name_bn'] ?? '', 'category' => mb_substr($f['category'] ?? '', 0, 60),
            'unit' => import_unit($f['unit'] ?? '', $size), 'selling' => $money('selling'), 'purchase' => $money('purchase'),
            'wholesale' => $money('wholesale'), 'stock' => $qty, 'min_stock' => $money('min_stock'), 'available' => $available,
            'notes' => $f['notes'] ?? '',
        ];
    }
    return $out;
}

/** The POS unit for a row: an explicit unit if it is one the POS knows, else a guess from the pack size. */
function import_unit(string $unit, string $size): string {
    $u = mb_strtolower(trim($unit));
    $map = ['kg' => 'kg', 'kilogram' => 'kg', 'g' => 'g', 'gm' => 'g', 'gram' => 'g', 'l' => 'litre', 'litre' => 'litre', 'liter' => 'litre', 'ml' => 'ml',
            'pcs' => 'piece', 'pc' => 'piece', 'piece' => 'piece', 'packet' => 'packet', 'pack' => 'packet', 'pkt' => 'packet', 'carton' => 'carton',
            'dozen' => 'dozen', 'bottle' => 'bottle', 'box' => 'box'];
    if (isset($map[$u])) return $map[$u];
    $s = mb_strtolower($size);   // the order site sells per pack: "1kg" atta is one piece of 1 kg
    if (str_contains($s, 'bottle')) return 'bottle';
    if (str_contains($s, 'box')) return 'box';
    if (preg_match('/pack|refill/', $s)) return 'packet';
    return 'piece';
}

/** Reads JSON (an array of objects, or {products:[…]}) or CSV text. Returns [rows, error]. */
function import_parse(string $text, string $hint = ''): array {
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $t = ltrim($text);
    if ($t !== '' && ($t[0] === '[' || $t[0] === '{')) {
        $j = json_decode($t, true);
        if (!is_array($j)) return [[], 'The file looks like JSON but could not be read.'];
        if (isset($j['products']) && is_array($j['products'])) $j = $j['products'];
        elseif (isset($j['items']) && is_array($j['items'])) $j = $j['items'];
        return [array_values($j), ''];
    }
    if (str_contains(strtolower($hint), 'xls')) return [[], 'Excel files: in Excel choose File → Save As → CSV UTF-8, then import that CSV.'];
    $lines = preg_split('/\r\n|\r|\n/', $text);
    $first = $lines[0] ?? '';
    $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
    $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
    $head = fgetcsv($fh, 0, $sep, '"', '');
    if (!$head || count($head) < 2) return [[], 'The CSV file needs a first row with column names, such as name, price, category.'];
    $rows = [];
    $width = count($head);
    while (($r = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
        if ($r === [null] || trim(implode('', $r)) === '') continue;
        $r = array_slice(array_pad($r, $width, ''), 0, $width);
        $rows[] = array_combine($head, $r);
    }
    fclose($fh);
    return [$rows, ''];
}

/** Decides, for each row, what the import will do. Nothing is written here. */
function import_plan(PDO $pdo, array $rows): array {
    $bySku = []; $byBarcode = []; $byName = [];
    foreach ($pdo->query('SELECT id,name,sku,barcode,selling_price,purchase_price,wholesale_price,category_id,unit FROM products WHERE active=1')->fetchAll() as $p) {
        if ($p['sku'] !== '') $bySku[mb_strtolower($p['sku'])] = $p;
        if ($p['barcode'] !== '') $byBarcode[$p['barcode']] = $p;
        $byName[mb_strtolower($p['name'])] = $p;
    }
    $seen = []; $plan = [];
    foreach ($rows as $r) {
        $r['problem'] = ''; $r['warn'] = [];
        if ($r['name'] === '') $r['problem'] = 'no product name';
        elseif (mb_strlen($r['name']) > 120) $r['problem'] = 'name longer than 120 characters';
        elseif ($r['selling'] === false || $r['purchase'] === false || $r['wholesale'] === false || $r['min_stock'] === false) $r['problem'] = 'a price is not a number';
        elseif (($r['selling'] ?? 0) < 0 || ($r['purchase'] ?? 0) < 0 || ($r['wholesale'] ?? 0) < 0 || ($r['stock'] ?? 0) < 0) $r['problem'] = 'negative price or stock';
        $key = $r['sku'] !== '' ? 'sku:' . mb_strtolower($r['sku']) : 'name:' . mb_strtolower($r['name']);
        if ($r['problem'] === '' && isset($seen[$key])) $r['problem'] = 'same ' . ($r['sku'] !== '' ? 'code ' . $r['sku'] : 'name') . ' as line ' . $seen[$key];
        $seen[$key] = $r['line'];
        if ($r['barcode'] !== '' && barcode_problem($r['barcode']) !== '') { $r['warn'][] = 'barcode ' . $r['barcode'] . ' is not valid and was left out'; $r['barcode'] = ''; }
        $match = ($r['sku'] !== '' ? ($bySku[mb_strtolower($r['sku'])] ?? null) : null) ?? ($r['barcode'] !== '' ? ($byBarcode[$r['barcode']] ?? null) : null) ?? ($byName[mb_strtolower($r['name'])] ?? null);
        if ($match && $r['barcode'] !== '' && isset($byBarcode[$r['barcode']]) && (int)$byBarcode[$r['barcode']]['id'] !== (int)$match['id']) { $r['warn'][] = 'barcode already used by "' . $byBarcode[$r['barcode']]['name'] . '" and was left out'; $r['barcode'] = ''; }
        if (!$match && $r['barcode'] !== '' && isset($byBarcode[$r['barcode']])) { $r['warn'][] = 'barcode already used and was left out'; $r['barcode'] = ''; }
        if (!$match && $r['sku'] !== '' && isset($byName[mb_strtolower($r['name'])]) && $byName[mb_strtolower($r['name'])]['sku'] === '') $match = $byName[mb_strtolower($r['name'])];
        $r['match'] = $match;
        if ($r['problem'] !== '') $r['do'] = 'skip';
        elseif (!$match) $r['do'] = 'add';
        else {
            $changes = [];
            if ($r['selling'] !== null && abs((float)$match['selling_price'] - $r['selling']) > 0.001) $changes[] = 'price ' . number_format((float)$match['selling_price'], 2) . ' → ' . number_format($r['selling'], 2);
            if ($r['purchase'] !== null && $r['purchase'] > 0 && abs((float)$match['purchase_price'] - $r['purchase']) > 0.001) $changes[] = 'buy price → ' . number_format($r['purchase'], 2);
            if ($match['name'] !== $r['name']) $changes[] = 'name → ' . $r['name'];
            $r['changes'] = $changes;
            $r['do'] = $changes ? 'update' : 'same';
        }
        $plan[] = $r;
    }
    return $plan;
}

function import_category_id(PDO $pdo, string $name, array &$cache): ?int {
    $name = trim($name);
    if ($name === '') return null;
    $k = mb_strtolower($name);
    if (!isset($cache[$k])) {
        $q = $pdo->prepare('SELECT id FROM categories WHERE lower(name)=lower(?)'); $q->execute([$name]);
        $id = $q->fetchColumn();
        if (!$id) { $pdo->prepare('INSERT INTO categories(name) VALUES(?)')->execute([$name]); $id = $pdo->lastInsertId(); }
        $cache[$k] = (int)$id;
    }
    return $cache[$k];
}

/** Writes the plan. Returns [added, updated, unchanged, skipped]. */
function import_apply(PDO $pdo, array $plan, bool $updateExisting, float $openingStock): array {
    $n = ['add' => 0, 'update' => 0, 'same' => 0, 'skip' => 0]; $cats = [];
    $pdo->beginTransaction();
    try {
        foreach ($plan as $r) {
            $do = $r['do'];
            if ($do === 'update' && !$updateExisting) $do = 'same';
            $n[$do]++;
            if ($do === 'add') {
                $notes = trim(implode(' · ', array_filter([$r['name_bn'] !== '' ? 'বাংলা: ' . $r['name_bn'] : '', $r['notes'], !$r['available'] ? 'Out of stock on the order site when imported' : ''])));
                $stock = $r['stock'] ?? $openingStock;
                $pdo->prepare('INSERT INTO products(name,sku,barcode,category_id,unit,purchase_price,selling_price,wholesale_price,stock_qty,min_stock,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$r['name'], $r['sku'], $r['barcode'], import_category_id($pdo, $r['category'], $cats), $r['unit'], round((float)($r['purchase'] ?? 0), 2),
                               round((float)($r['selling'] ?? 0), 2), round((float)($r['wholesale'] ?? 0), 2), $stock, (float)($r['min_stock'] ?? 0), $notes]);
                $id = (int)$pdo->lastInsertId();
                if ($stock > EPS) {
                    record_movement($pdo, $id, 'opening_in', $stock, (float)($r['purchase'] ?? 0), 'opening', null, 'Opening stock (import)');
                    $pdo->prepare("INSERT INTO product_batches(product_id,batch_code,source_type,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?)")
                        ->execute([$id, 'OPEN-' . $id, 'opening', $stock, $stock, (float)($r['purchase'] ?? 0), null, current_user_id()]);
                }
            } elseif ($do === 'update') {
                $m = $r['match'];
                $pdo->prepare('UPDATE products SET name=?, selling_price=?, purchase_price=?, sku=CASE WHEN sku=\'\' THEN ? ELSE sku END, updated_at=CURRENT_TIMESTAMP WHERE id=?')
                    ->execute([$r['name'], round((float)($r['selling'] ?? $m['selling_price']), 2), round(($r['purchase'] ?? 0) > 0 ? (float)$r['purchase'] : (float)$m['purchase_price'], 2), $r['sku'], $m['id']]);
            }
        }
        log_event('Products imported: ' . $n['add'] . ' added, ' . $n['update'] . ' updated, ' . $n['same'] . ' unchanged, ' . $n['skip'] . ' skipped');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return $n;
}

function handle_import_actions(PDO $pdo, string $action): void {
    switch ($action) {
    case 'import_check': {
        $text = ''; $hint = '';
        if (($_POST['source'] ?? '') === 'file') {
            $f = $_FILES['import_file'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) flash_go('import', 'Choose a file first (JSON or CSV).', true);
            if ($f['size'] > 5 * 1024 * 1024) flash_go('import', 'That file is larger than 5 MB.', true);
            $text = (string)file_get_contents($f['tmp_name']); $hint = (string)$f['name'];
        } else {
            $url = trim((string)($_POST['url'] ?? IMPORT_DEFAULT_URL));
            if (!preg_match('#^https://[^\s/]+\.[^\s/]+/#', $url) && !(getenv('RG_ALLOW_HTTP_SHEETS') && str_starts_with($url, 'http://127.0.0.1:'))) flash_go('import', 'Enter a web address that starts with https://', true);
            [$code, $body, $err] = http_request('GET', $url, null, ['Accept: application/json, text/csv'], 30);
            if ($err !== '') flash_go('import', $err, true);
            if ($code !== 200) flash_go('import', 'The website answered with error ' . $code . '. Check the address.', true);
            $text = $body; $hint = $url;
            set_app_setting('import_url', $url);
        }
        [$raw, $err] = import_parse($text, $hint);
        if ($err !== '') flash_go('import', $err, true);
        $rows = import_normalize($raw);
        if (!$rows) flash_go('import', 'No products were found in that list.', true);
        $_SESSION['import_rows'] = $rows;
        $_SESSION['import_source'] = $hint;
        flash_go('import', count($rows) . ' products read. Check the list below, then press Import.');
    }
    case 'import_commit': {
        $rows = $_SESSION['import_rows'] ?? null;
        if (!$rows) flash_go('import', 'Read the list again first (step 1).', true);
        $opening = num($_POST['opening_stock'] ?? '0');
        if ($opening === false || $opening < 0) flash_go('import', 'Opening stock must be 0 or more.', true);
        try { $n = import_apply($pdo, import_plan($pdo, $rows), ($_POST['update_existing'] ?? '') === '1', (float)$opening); }
        catch (Throwable $e) { flash_go('import', 'Nothing was imported: ' . $e->getMessage(), true); }
        unset($_SESSION['import_rows'], $_SESSION['import_source']);
        flash_go(can_page('stockcount') && $n['add'] ? 'stockcount' : 'products', 'Import finished: ' . $n['add'] . ' added, ' . $n['update'] . ' updated, ' . $n['same'] . ' already up to date' . ($n['skip'] ? ', ' . $n['skip'] . ' skipped' : '') . '.' . ($n['add'] ? ' Now type the stock on the shelf for each item below: items with 0 stock do not show at the POS checkout.' : ''), false, $n['add'] ? ['only' => 'zero'] : []);
    }
    case 'import_cancel': {
        unset($_SESSION['import_rows'], $_SESSION['import_source']);
        flash_go('import', 'Import cancelled. Nothing was changed.');
    }
    }
}

/** Stock count: set many products' stock at once (after an import, or a shelf count). Admin and inventory staff. */
function handle_stock_count(PDO $pdo, string $action): void {
    if ($action !== 'save_stock_count') return;
    $counts = $_POST['count'] ?? [];
    if (!is_array($counts)) flash_go('stockcount', 'Nothing to save.', true);
    $changed = 0; $bad = [];
    $pdo->beginTransaction();
    try {
        foreach ($counts as $id => $v) {
            $v = trim((string)$v);
            if ($v === '') continue;
            $p = fetch_row($pdo, 'SELECT id,name,unit,stock_qty,purchase_price FROM products WHERE id=? AND active=1', [(int)$id]);
            if (!$p) continue;
            $qty = num($v);
            if ($qty === false || $qty < 0) { $bad[] = $p['name']; continue; }
            $delta = round($qty - (float)$p['stock_qty'], 6);
            if (abs($delta) <= EPS) continue;
            $pdo->prepare('UPDATE products SET stock_qty=?, updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$qty, $p['id']]);
            record_movement($pdo, (int)$p['id'], $delta > 0 ? 'count_in' : 'count_out', abs($delta), (float)$p['purchase_price'], 'stock_count', null, 'Stock count');
            if ($delta > 0) $pdo->prepare("INSERT INTO product_batches(product_id,batch_code,source_type,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?)")
                ->execute([$p['id'], 'COUNT-' . date('YmdHis') . '-' . $p['id'], 'adjustment', $delta, $delta, (float)$p['purchase_price'], null, current_user_id()]);
            else consume_batches($pdo, (int)$p['id'], abs($delta));
            $changed++;
        }
        if ($changed) log_event('Stock count saved: ' . $changed . ' product(s) changed');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('stockcount', 'Nothing was saved: ' . $e->getMessage(), true);
    }
    flash_go('stockcount', $changed . ' product(s) updated.' . ($bad ? ' Not a valid number for: ' . implode(', ', array_slice($bad, 0, 5)) . '.' : ''), (bool)$bad, array_filter(['cat' => $_POST['cat'] ?? '', 'only' => $_POST['only'] ?? '']));
}
