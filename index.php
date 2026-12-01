<?php
declare(strict_types=1);
define('RG_APP', true);

const APP_NAME = "Rayan's Grocery";
const APP_VERSION = '8.2.0';
const SCHEMA_VERSION = 10;            // PRAGMA user_version after all migrations have run
const APP_TIMEZONE = 'Asia/Dhaka';   // every business date (sales day, cash closing) uses this time zone
const STORAGE_DIR = __DIR__ . '/storage';
const DB_FILE = STORAGE_DIR . '/rayan_grocery.sqlite';
const BACKUP_DIR = STORAGE_DIR . '/backups';

date_default_timezone_set(APP_TIMEZONE);
require __DIR__ . '/includes/security.php';
require __DIR__ . '/includes/accounting.php';
require __DIR__ . '/includes/barcode.php';
require __DIR__ . '/includes/backup.php';
require __DIR__ . '/includes/corrections.php';
start_secure_session();
protect_storage();

function db(): PDO {
    if (($GLOBALS['RG_PDO'] ?? null) instanceof PDO) return $GLOBALS['RG_PDO'];
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $pdo = method_exists(PDO::class, 'connect') ? PDO::connect('sqlite:' . DB_FILE, null, null, $options) : new PDO('sqlite:' . DB_FILE, null, null, $options);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = DELETE');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $register = method_exists($pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    $pdo->$register('localdate', 'local_date_of', 1);
    $GLOBALS['RG_PDO'] = $pdo;
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version < SCHEMA_VERSION) migrate($pdo, $version);
    return $pdo;
}
function db_close(): void { $GLOBALS['RG_PDO'] = null; gc_collect_cycles(); }

/**
 * Schema migrations. Runs only when PRAGMA user_version is below SCHEMA_VERSION, i.e. once after an
 * update or after restoring an older backup. An existing database is copied to storage/backups first.
 */
function migrate(PDO $pdo, int $fromVersion): void {
    $existing = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn() > 0;
    if ($existing) {
        if (!is_dir(BACKUP_DIR)) @mkdir(BACKUP_DIR, 0775, true);
        $pre = unique_backup_path('pre-upgrade-v' . SCHEMA_VERSION);
        if (!sqlite_snapshot($pdo, $pre)) throw new RuntimeException('Could not create the pre-upgrade backup in storage/backups. The database was not changed.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
            id INTEGER PRIMARY KEY CHECK (id = 1), shop_name TEXT NOT NULL,
            tagline TEXT NOT NULL DEFAULT '', owner_name TEXT NOT NULL DEFAULT '',
            phone TEXT NOT NULL DEFAULT '', address TEXT NOT NULL DEFAULT '',
            currency TEXT NOT NULL DEFAULT 'BDT', language TEXT NOT NULL DEFAULT 'en',
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS activity_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT, event TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        // Phase 2: product categories and inventory. CREATE IF NOT EXISTS keeps Phase 1 data intact.
        $pdo->exec("CREATE TABLE IF NOT EXISTS categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL COLLATE NOCASE UNIQUE,
            description TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            sku TEXT NOT NULL DEFAULT '',
            barcode TEXT NOT NULL DEFAULT '',
            category_id INTEGER,
            unit TEXT NOT NULL DEFAULT 'piece',
            purchase_price REAL NOT NULL DEFAULT 0,
            selling_price REAL NOT NULL DEFAULT 0,
            wholesale_price REAL NOT NULL DEFAULT 0,
            stock_qty REAL NOT NULL DEFAULT 0,
            min_stock REAL NOT NULL DEFAULT 0,
            expiry_date TEXT DEFAULT NULL,
            notes TEXT NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(category_id) REFERENCES categories(id) ON DELETE SET NULL
        )");
        // Phase 3: point-of-sale, customer records, invoices and sale line items.
        $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_no TEXT NOT NULL UNIQUE,
            customer_id INTEGER,
            customer_name TEXT NOT NULL DEFAULT 'Walk-in Customer',
            customer_phone TEXT NOT NULL DEFAULT '',
            subtotal REAL NOT NULL DEFAULT 0,
            discount REAL NOT NULL DEFAULT 0,
            total REAL NOT NULL DEFAULT 0,
            paid REAL NOT NULL DEFAULT 0,
            due REAL NOT NULL DEFAULT 0,
            payment_method TEXT NOT NULL DEFAULT 'cash',
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sale_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL,
            product_id INTEGER,
            product_name TEXT NOT NULL,
            unit TEXT NOT NULL,
            quantity REAL NOT NULL,
            unit_price REAL NOT NULL,
            unit_cost REAL NOT NULL DEFAULT 0,
            line_total REAL NOT NULL,
            FOREIGN KEY(sale_id) REFERENCES sales(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
        )");
        // Phase 4: suppliers, purchase invoices, line items and supplier payments.
        $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            address TEXT NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchases (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_no TEXT NOT NULL UNIQUE,
            supplier_id INTEGER,
            supplier_name TEXT NOT NULL,
            subtotal REAL NOT NULL DEFAULT 0,
            paid REAL NOT NULL DEFAULT 0,
            due REAL NOT NULL DEFAULT 0,
            payment_method TEXT NOT NULL DEFAULT 'cash',
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id INTEGER NOT NULL,
            product_id INTEGER,
            product_name TEXT NOT NULL,
            unit TEXT NOT NULL,
            quantity REAL NOT NULL,
            unit_cost REAL NOT NULL,
            line_total REAL NOT NULL,
            FOREIGN KEY(purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            supplier_id INTEGER NOT NULL,
            purchase_id INTEGER,
            amount REAL NOT NULL,
            payment_method TEXT NOT NULL DEFAULT 'cash',
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE CASCADE,
            FOREIGN KEY(purchase_id) REFERENCES purchases(id) ON DELETE SET NULL
        )");
        // Phase 5: customer receipts and operating expenses.
        // Preserve original checkout receipts separately from later customer due collections.
        $salesColumns = $pdo->query("PRAGMA table_info(sales)")->fetchAll();
        $hasInitialPaid = false;
        foreach ($salesColumns as $column) if ($column['name'] === 'initial_paid') $hasInitialPaid = true;
        if (!$hasInitialPaid) {
            $pdo->exec("ALTER TABLE sales ADD COLUMN initial_paid REAL DEFAULT NULL");
            $pdo->exec("UPDATE sales SET initial_paid=paid WHERE initial_paid IS NULL");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_receipts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER,
            customer_name TEXT NOT NULL,
            customer_phone TEXT NOT NULL DEFAULT '',
            amount REAL NOT NULL,
            payment_method TEXT NOT NULL DEFAULT 'cash',
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL
        )");
        // Phase 6: batch inventory, movements, returns and backup history.
        $pdo->exec("CREATE TABLE IF NOT EXISTS product_batches (
          id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL, batch_code TEXT NOT NULL DEFAULT '',
          source_type TEXT NOT NULL DEFAULT 'opening', source_id INTEGER, quantity_in REAL NOT NULL,
          quantity_remaining REAL NOT NULL, unit_cost REAL NOT NULL DEFAULT 0, expiry_date TEXT,
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
          id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL, movement_type TEXT NOT NULL,
          quantity REAL NOT NULL, unit_cost REAL NOT NULL DEFAULT 0, reference_type TEXT NOT NULL DEFAULT '',
          reference_id INTEGER, note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_returns (
          id INTEGER PRIMARY KEY AUTOINCREMENT, return_no TEXT NOT NULL UNIQUE, purchase_id INTEGER NOT NULL,
          supplier_id INTEGER, total REAL NOT NULL, note TEXT NOT NULL DEFAULT '',
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
          FOREIGN KEY(purchase_id) REFERENCES purchases(id), FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_return_items (
          id INTEGER PRIMARY KEY AUTOINCREMENT, return_id INTEGER NOT NULL, purchase_item_id INTEGER NOT NULL,
          product_id INTEGER, quantity REAL NOT NULL, unit_cost REAL NOT NULL, line_total REAL NOT NULL,
          FOREIGN KEY(return_id) REFERENCES purchase_returns(id) ON DELETE CASCADE,
          FOREIGN KEY(purchase_item_id) REFERENCES purchase_items(id), FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sales_returns (
          id INTEGER PRIMARY KEY AUTOINCREMENT, return_no TEXT NOT NULL UNIQUE, sale_id INTEGER NOT NULL,
          total REAL NOT NULL, refund_method TEXT NOT NULL DEFAULT 'cash', note TEXT NOT NULL DEFAULT '',
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(sale_id) REFERENCES sales(id)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS sales_return_items (
          id INTEGER PRIMARY KEY AUTOINCREMENT, return_id INTEGER NOT NULL, sale_item_id INTEGER NOT NULL,
          product_id INTEGER, quantity REAL NOT NULL, unit_price REAL NOT NULL, line_total REAL NOT NULL,
          FOREIGN KEY(return_id) REFERENCES sales_returns(id) ON DELETE CASCADE,
          FOREIGN KEY(sale_item_id) REFERENCES sale_items(id), FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS backup_log (
          id INTEGER PRIMARY KEY AUTOINCREMENT, filename TEXT NOT NULL, backup_type TEXT NOT NULL DEFAULT 'manual',
          created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        // Phase 7: staff roles, daily cash closing and configurable pricing targets.
        $pdo->exec("CREATE TABLE IF NOT EXISTS cash_closings (
          id INTEGER PRIMARY KEY AUTOINCREMENT, closing_date TEXT NOT NULL UNIQUE,
          opening_cash REAL NOT NULL DEFAULT 0, cash_sales REAL NOT NULL DEFAULT 0,
          due_collections REAL NOT NULL DEFAULT 0, expenses REAL NOT NULL DEFAULT 0,
          supplier_payments REAL NOT NULL DEFAULT 0, expected_cash REAL NOT NULL DEFAULT 0,
          counted_cash REAL NOT NULL DEFAULT 0, variance REAL NOT NULL DEFAULT 0,
          note TEXT NOT NULL DEFAULT '', closed_by INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS expenses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL,
            description TEXT NOT NULL,
            amount REAL NOT NULL,
            payment_method TEXT NOT NULL DEFAULT 'cash',
            note TEXT NOT NULL DEFAULT '',
            expense_date TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");
        $userCols = $pdo->query("PRAGMA table_info(users)")->fetchAll();
        if (!in_array('role', array_column($userCols,'name'), true)) $pdo->exec("ALTER TABLE users ADD COLUMN role TEXT NOT NULL DEFAULT 'admin'");
    // ---- Phase 8: acting user, audit trail, staff controls, cash management, printing ----
    $columns = fn(string $table): array => array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    $add = function (string $table, string $column, string $definition) use ($pdo, $columns): void {
        if (!in_array($column, $columns($table), true)) $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
    };
    $add('users', 'active', 'INTEGER NOT NULL DEFAULT 1');
    $add('users', 'must_change_password', 'INTEGER NOT NULL DEFAULT 0');
    $add('users', 'last_login_at', 'TEXT');
    $add('users', 'password_changed_at', 'TEXT');
    $add('activity_log', 'user_id', 'INTEGER');
    $add('activity_log', 'username', "TEXT NOT NULL DEFAULT ''");
    foreach (['sales', 'purchases', 'supplier_payments', 'customer_receipts', 'expenses', 'stock_movements', 'sales_returns', 'purchase_returns', 'product_batches'] as $table) $add($table, 'user_id', 'INTEGER');
    $add('sales_returns', 'due_credit', 'REAL');
    $add('sales_returns', 'refund_amount', 'REAL');
    $add('purchase_returns', 'due_credit', 'REAL');
    $add('purchase_returns', 'refund_amount', 'REAL');
    $add('purchase_returns', 'refund_method', "TEXT NOT NULL DEFAULT 'supplier_credit'");
    foreach (['sales_refunds', 'supplier_refunds', 'other_cash_in', 'other_cash_out'] as $column) $add('cash_closings', $column, 'REAL NOT NULL DEFAULT 0');
    $add('settings', 'receipt_width', "TEXT NOT NULL DEFAULT '80'");
    $add('settings', 'receipt_margin_mm', 'REAL NOT NULL DEFAULT 3');
    $add('settings', 'receipt_font_pt', 'REAL NOT NULL DEFAULT 9');
    $add('settings', 'label_size', "TEXT NOT NULL DEFAULT 'a4-3x8'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
      id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL, success INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cash_movements (
      id INTEGER PRIMARY KEY AUTOINCREMENT, movement_date TEXT NOT NULL, movement_type TEXT NOT NULL,
      direction TEXT NOT NULL CHECK(direction IN ('in','out')), amount REAL NOT NULL CHECK(amount>0),
      reason TEXT NOT NULL, user_id INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Schema 9: deleted expenses are archived here (never silently lost).
    $pdo->exec("CREATE TABLE IF NOT EXISTS deleted_expenses (
      id INTEGER PRIMARY KEY AUTOINCREMENT, original_id INTEGER NOT NULL, category TEXT NOT NULL, description TEXT NOT NULL,
      amount REAL NOT NULL, payment_method TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', expense_date TEXT NOT NULL,
      original_created_at TEXT, original_user_id INTEGER, deleted_by INTEGER, reason TEXT NOT NULL,
      deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    // Schema 10: archive of every record an administrator deletes (with the reason), and which invoice a collection paid.
    $pdo->exec("CREATE TABLE IF NOT EXISTS deleted_records (
      id INTEGER PRIMARY KEY AUTOINCREMENT, record_type TEXT NOT NULL, record_ref TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
      data_json TEXT NOT NULL, reason TEXT NOT NULL, deleted_by INTEGER, deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $add('customer_receipts', 'sale_id', 'INTEGER');
    $add('sale_items', 'batched_qty', 'REAL');   // how much of the line came out of tracked batches (exact undo)
    $pdo->exec("CREATE TABLE IF NOT EXISTS migration_history (
      id INTEGER PRIMARY KEY AUTOINCREMENT, version INTEGER NOT NULL, app_version TEXT NOT NULL,
      description TEXT NOT NULL, applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    foreach ([
        'CREATE INDEX IF NOT EXISTS idx_sales_created ON sales(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_sale_items_sale ON sale_items(sale_id)',
        'CREATE INDEX IF NOT EXISTS idx_receipts_created ON customer_receipts(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_supplier_payments_created ON supplier_payments(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_movements_product ON stock_movements(product_id)',
        'CREATE INDEX IF NOT EXISTS idx_batches_product ON product_batches(product_id)',
        'CREATE INDEX IF NOT EXISTS idx_products_barcode ON products(barcode)',
        'CREATE INDEX IF NOT EXISTS idx_login_attempts ON login_attempts(username, created_at)',
        'CREATE INDEX IF NOT EXISTS idx_sales_return_items_item ON sales_return_items(sale_item_id)',
    ] as $sql) $pdo->exec($sql);
    // Sale lines net of customer returns: used for cost of goods sold and product analytics.
    $pdo->exec('DROP VIEW IF EXISTS v_sale_lines');
    $pdo->exec('CREATE VIEW v_sale_lines AS SELECT si.*, si.quantity - COALESCE((SELECT SUM(r.quantity) FROM sales_return_items r WHERE r.sale_item_id=si.id),0) AS net_qty FROM sale_items si');
    // The shop must always have one active administrator.
    if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0
        && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn() === 0) {
        $pdo->exec("UPDATE users SET role='admin', active=1 WHERE id=(SELECT MIN(id) FROM users)");
    }
        $defaultCategories = [
            'Rice, Lentils & Grains','Oil & Ghee','Spices','Biscuits & Snacks',
            'Beverages','Dairy & Eggs','Personal Care','Household Cleaning',
            'Frozen Foods','Baby Products','Bakery','Canned & Packaged Foods',
            'Fresh Produce','Other'
        ];
        $catInsert = $pdo->prepare('INSERT OR IGNORE INTO categories(name) VALUES(?)');
        foreach ($defaultCategories as $categoryName) $catInsert->execute([$categoryName]);
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
            $stmt = $pdo->prepare("INSERT INTO users(username,password_hash,role,must_change_password) VALUES(?,?,'admin',1)");
            $stmt->execute(['admin', password_hash(DEFAULT_ADMIN_PASSWORD, PASSWORD_DEFAULT)]);
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM settings')->fetchColumn() === 0) {
            $stmt = $pdo->prepare('INSERT INTO settings(id,shop_name,tagline,owner_name,currency,language) VALUES(1,?,?,?,?,?)');
            $stmt->execute(["Rayan's Grocery", 'সাধ্যের মাঝেই সেরা বাজার', '', 'BDT', 'en']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $pdo->exec('PRAGMA user_version = ' . SCHEMA_VERSION);
    $pdo->prepare('INSERT INTO migration_history(version,app_version,description) VALUES(?,?,?)')
        ->execute([SCHEMA_VERSION, APP_VERSION, $existing ? 'Upgraded from schema ' . $fromVersion . ' (pre-upgrade backup saved)' : 'New database created']);
}
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function csrf(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function verify_csrf(): void {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(419); exit('Session expired. Please go back and try again.');
    }
}
function setting(): array { return db()->query('SELECT * FROM settings WHERE id=1')->fetch(); }
function go(string $page = 'dashboard', array $params = []): never { header('Location: ?' . http_build_query(['page' => $page] + $params)); exit; }

try {
    $pdo = db();
} catch (Throwable $e) {
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><title>Database problem</title><div style="font-family:sans-serif;max-width:640px;margin:10vh auto;line-height:1.6">'
       . '<h2>The shop database could not be opened or upgraded</h2><p>' . h($e->getMessage()) . '</p>'
       . '<p>No data has been deleted. Restore the previous application folder, or contact your developer with this message. '
       . 'Backups are in <code>storage/backups</code>.</p></div>';
    exit;
}
enforce_session($pdo);
if (!empty($_SESSION['user_id'])) daily_snapshot($pdo);
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
if ($action !== '') gate_action($action);


// =====================================================================================
// Actions. Every request with an action has already passed gate_action(): signed in (except
// login), role allowed by ACTION_PERMISSIONS, POST-only unless read-only, CSRF token verified.
// The handlers below only check business rules. Every money/stock change records the acting user.
// =====================================================================================
function flash_go(string $page, string $message, bool $error = false, array $params = []): never {
    $_SESSION[$error ? 'flash_error' : 'flash'] = $message;
    go($page, $params);
}
function num($v): float|false {
    $f = filter_var($v, FILTER_VALIDATE_FLOAT);
    return ($f === false || !is_finite((float)$f)) ? false : (float)$f;
}
function stream_backup_download(PDO $pdo): never {
    if (!is_dir(BACKUP_DIR)) @mkdir(BACKUP_DIR, 0775, true);
    $file = unique_backup_path('manual');
    if (!sqlite_snapshot($pdo, $file)) flash_go('backups', 'Backup failed. Check that the storage/backups folder is writable.', true);
    log_backup($pdo, $file, 'manual');
    log_event('Manual backup downloaded: ' . basename($file));
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="rayans-grocery-' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file); exit;
}

if ($action === 'login') {
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') { $_SESSION['login_error'] = 'Enter your username and password.'; go('login'); }
    if (login_locked($pdo, $username)) {
        $_SESSION['login_error'] = 'Too many failed sign-in attempts for this username. Wait ' . LOGIN_LOCK_MINUTES . ' minutes and try again.';
        go('login');
    }
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $stmt->execute([$username]);
    $user = $stmt->fetch();
    $passwordOk = $user && password_verify($password, $user['password_hash']);
    if ($passwordOk && (int)$user['active'] === 1) {
        record_login_attempt($pdo, $username, true);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = in_array($user['role'], ROLES, true) ? $user['role'] : 'cashier';
        $_SESSION['login_at'] = $_SESSION['last_seen'] = time();
        $_SESSION['epoch'] = session_epoch();
        $mustChange = (int)$user['must_change_password'] === 1 || $password === DEFAULT_ADMIN_PASSWORD;
        $_SESSION['must_change_password'] = $mustChange;
        $pdo->prepare('UPDATE users SET last_login_at=CURRENT_TIMESTAMP, must_change_password=? WHERE id=?')->execute([$mustChange ? 1 : 0, $user['id']]);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }
        log_event('Signed in');
        if ($mustChange) flash_go('account', 'Please choose a new password before you continue.');
        go();
    }
    record_login_attempt($pdo, $username, false);
    $pdo->prepare('INSERT INTO activity_log(event,username) VALUES(?,?)')->execute(['Failed sign-in attempt', mb_substr($username, 0, 64)]);
    $_SESSION['login_error'] = $passwordOk ? 'This account has been deactivated. Ask the shop administrator.' : 'Invalid username or password.';
    go('login');
}
if ($action === 'logout') {
    log_event('Signed out');
    end_session();
    header('Location: ?page=login'); exit;
}
if ($action === 'change_password') {
    $q = $pdo->prepare('SELECT password_hash FROM users WHERE id=?'); $q->execute([current_user_id()]); $hash = (string)$q->fetchColumn();
    $new = (string)($_POST['new_password'] ?? '');
    if (!password_verify((string)($_POST['current_password'] ?? ''), $hash)) flash_go('account', 'Current password is incorrect.', true);
    if (($problem = password_problem($new)) !== '') flash_go('account', $problem, true);
    if ($new !== (string)($_POST['confirm_password'] ?? '')) flash_go('account', 'New passwords do not match.', true);
    if (password_verify($new, $hash)) flash_go('account', 'The new password must be different from the current one.', true);
    $pdo->prepare('UPDATE users SET password_hash=?, must_change_password=0, password_changed_at=CURRENT_TIMESTAMP WHERE id=?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), current_user_id()]);
    $_SESSION['must_change_password'] = false;
    session_regenerate_id(true);
    log_event('Changed own password');
    flash_go('account', 'Password changed successfully.');
}

// ---------- Staff accounts (administrator) ----------
if ($action === 'save_staff') {
    $username = trim((string)($_POST['username'] ?? '')); $password = (string)($_POST['password'] ?? ''); $role = (string)($_POST['role'] ?? 'cashier');
    if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) flash_go('staff', 'Username must be 3–32 characters: letters, digits, dot, dash or underscore.', true);
    if (($problem = password_problem($password)) !== '') flash_go('staff', $problem, true);
    if (!in_array($role, ROLES, true)) flash_go('staff', 'Choose a valid role.', true);
    try {
        $pdo->prepare('INSERT INTO users(username,password_hash,role,active,must_change_password) VALUES(?,?,?,1,1)')
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
    } catch (Throwable $e) { flash_go('staff', 'That username already exists.', true); }
    log_event('Staff account created: ' . $username . ' (' . ROLE_LABELS[$role] . ')');
    flash_go('staff', 'Staff account created. The person must choose their own password at first sign-in.');
}
if ($action === 'update_staff') {
    $id = (int)($_POST['user_id'] ?? 0); $role = (string)($_POST['role'] ?? ''); $active = ($_POST['active'] ?? '0') === '1' ? 1 : 0;
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]); $target = $q->fetch();
    if (!$target || !in_array($role, ROLES, true)) flash_go('staff', 'Staff account not found.', true);
    if ($id === current_user_id() && ($role !== $target['role'] || !$active)) flash_go('staff', 'You cannot change your own role or deactivate your own account.', true);
    $wasActiveAdmin = $target['role'] === 'admin' && (int)$target['active'] === 1;
    if ($wasActiveAdmin && ($role !== 'admin' || !$active) && active_admin_count($pdo, $id) === 0) flash_go('staff', 'The shop must keep at least one active administrator.', true);
    $pdo->prepare('UPDATE users SET role=?, active=? WHERE id=?')->execute([$role, $active, $id]);
    $changes = [];
    if ($role !== $target['role']) $changes[] = 'role ' . ROLE_LABELS[$target['role']] . ' → ' . ROLE_LABELS[$role];
    if ($active !== (int)$target['active']) $changes[] = $active ? 'reactivated' : 'deactivated';
    if ($changes) log_event('Staff account ' . $target['username'] . ': ' . implode(', ', $changes));
    flash_go('staff', $changes ? 'Staff account updated.' : 'No changes to save.');
}
if ($action === 'reset_staff_password') {
    $id = (int)($_POST['user_id'] ?? 0); $password = (string)($_POST['new_password'] ?? '');
    $q = $pdo->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$id]); $target = $q->fetch();
    if (!$target) flash_go('staff', 'Staff account not found.', true);
    if ($id === current_user_id()) flash_go('staff', 'Change your own password from My account.', true);
    if (($problem = password_problem($password)) !== '') flash_go('staff', $problem, true);
    $pdo->prepare('UPDATE users SET password_hash=?, must_change_password=1, password_changed_at=CURRENT_TIMESTAMP WHERE id=?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    $pdo->prepare('DELETE FROM login_attempts WHERE username=?')->execute([$target['username']]);
    log_event('Temporary password set for ' . $target['username']);
    flash_go('staff', 'Temporary password set. ' . $target['username'] . ' must choose a new password at next sign-in.');
}

// ---------- Backup and restore (administrator) ----------
if ($action === 'manual_backup' || $action === 'backup') stream_backup_download($pdo);
if ($action === 'download_backup_file') {
    $name = basename((string)($_GET['file'] ?? ''));
    $path = BACKUP_DIR . '/' . $name;
    if (!preg_match('/^[A-Za-z0-9._-]+\.sqlite$/', $name) || !is_file($path)) flash_go('backups', 'Backup file not found.', true);
    log_event('Backup file downloaded: ' . $name);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="rayans-grocery-' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path); exit;
}
if ($action === 'restore_backup' || $action === 'restore') {
    $upload = $_FILES['backup_file'] ?? null;
    if (!$upload || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])) {
        flash_go('backups', 'Choose a backup file to restore (if the file is large, check PHP upload_max_filesize).', true);
    }
    $who = current_username();
    log_event('Restore started from file ' . basename((string)$upload['name']));
    $problem = restore_database_from($upload['tmp_name']);
    if ($problem !== '') { log_event('Restore refused: ' . $problem); flash_go('backups', $problem, true); }
    $pdo = db();   // opens the restored file (and upgrades it if it came from an older version)
    $pdo->prepare('INSERT INTO activity_log(event,username) VALUES(?,?)')->execute(['Database restored from backup file ' . basename((string)$upload['name']) . ' (previous data saved in storage/backups)', $who]);
    end_session('Backup restored. Sign in with an account that exists in the restored data.');
    header('Location: ?page=login'); exit;
}

// ---------- Settings (administrator) ----------
if ($action === 'save_settings') {
    $shopName = trim((string)($_POST['shop_name'] ?? '')) ?: "Rayan's Grocery";
    $pdo->prepare('UPDATE settings SET shop_name=?,tagline=?,owner_name=?,phone=?,address=?,currency=?,language=?,updated_at=CURRENT_TIMESTAMP WHERE id=1')->execute([
        mb_substr($shopName, 0, 120), mb_substr(trim((string)($_POST['tagline'] ?? '')), 0, 200), mb_substr(trim((string)($_POST['owner_name'] ?? '')), 0, 120),
        mb_substr(trim((string)($_POST['phone'] ?? '')), 0, 40), mb_substr(trim((string)($_POST['address'] ?? '')), 0, 400),
        in_array($_POST['currency'] ?? '', ['BDT', 'USD'], true) ? $_POST['currency'] : 'BDT',
        in_array($_POST['language'] ?? '', ['en', 'bn'], true) ? $_POST['language'] : 'en',
    ]);
    log_event('Shop profile updated');
    flash_go('settings', 'Shop settings saved successfully.');
}
if ($action === 'save_print_settings') {
    $width = (string)($_POST['receipt_width'] ?? '80'); $margin = num($_POST['receipt_margin_mm'] ?? 3); $font = num($_POST['receipt_font_pt'] ?? 9); $label = (string)($_POST['label_size'] ?? 'a4-3x8');
    if (!in_array($width, ['58', '80', 'a4'], true) || $margin === false || $margin < 0 || $margin > 10 || $font === false || $font < 7 || $font > 14 || !array_key_exists($label, LABEL_SIZES)) {
        flash_go('settings', 'Check the receipt width, margin (0–10 mm), font size (7–14 pt) and label size.', true);
    }
    $pdo->prepare('UPDATE settings SET receipt_width=?,receipt_margin_mm=?,receipt_font_pt=?,label_size=?,updated_at=CURRENT_TIMESTAMP WHERE id=1')->execute([$width, $margin, $font, $label]);
    log_event('Printing settings updated: receipt ' . $width . ($width === 'a4' ? '' : ' mm') . ', labels ' . $label);
    flash_go('settings', 'Printing settings saved.');
}

// ---------- Products, categories, barcodes ----------
if ($action === 'save_category') {
    $name = trim((string)($_POST['category_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 80) flash_go('products', 'Enter a category name (maximum 80 characters).', true);
    try { $pdo->prepare('INSERT INTO categories(name,description) VALUES(?,?)')->execute([$name, trim((string)($_POST['category_description'] ?? ''))]); }
    catch (PDOException $e) { flash_go('products', 'That category already exists.', true); }
    log_event('Category added: ' . $name);
    flash_go('products', 'Category added successfully.');
}
if ($action === 'save_product') {
    $id = (int)($_POST['product_id'] ?? 0);
    $name = trim((string)($_POST['name'] ?? '')); $sku = trim((string)($_POST['sku'] ?? '')); $barcode = trim((string)($_POST['barcode'] ?? ''));
    $categoryId = (int)($_POST['category_id'] ?? 0); $unit = (string)($_POST['unit'] ?? 'piece');
    $allowedUnits = ['kg', 'g', 'litre', 'ml', 'piece', 'packet', 'carton', 'dozen', 'bottle', 'box'];
    $purchase = num($_POST['purchase_price'] ?? '0'); $selling = num($_POST['selling_price'] ?? '0'); $wholesale = num($_POST['wholesale_price'] ?? '0');
    $stock = num($_POST['stock_qty'] ?? '0'); $minimum = num($_POST['min_stock'] ?? '0');
    $expiry = trim((string)($_POST['expiry_date'] ?? '')); $notes = trim((string)($_POST['notes'] ?? ''));
    $back = $id > 0 ? ['edit' => $id] : [];
    $existing = null;
    if ($id > 0) {
        $q = $pdo->prepare('SELECT * FROM products WHERE id=? AND active=1'); $q->execute([$id]); $existing = $q->fetch();
        if (!$existing) flash_go('products', 'Product not found.', true);
        if (!is_admin()) {   // inventory staff may edit details and stock, but prices stay as the owner set them
            $purchase = (float)$existing['purchase_price']; $selling = (float)$existing['selling_price']; $wholesale = (float)$existing['wholesale_price'];
        }
    }
    if ($name === '' || mb_strlen($name) > 120 || !in_array($unit, $allowedUnits, true) || in_array(false, [$purchase, $selling, $wholesale, $stock, $minimum], true) || min($purchase, $selling, $wholesale, $stock, $minimum) < 0) {
        flash_go('products', 'Check the product name, unit, prices and quantities. Values cannot be negative.', true, $back);
    }
    if ($expiry !== '' && !valid_date($expiry)) flash_go('products', 'Enter a valid expiry date.', true, $back);
    if (($problem = barcode_problem($barcode)) !== '') flash_go('products', $problem, true, $back);
    foreach (['barcode' => $barcode, 'sku' => $sku] as $field => $value) {
        if ($value === '') continue;
        $dup = $pdo->prepare("SELECT name FROM products WHERE active=1 AND $field=? AND id<>?"); $dup->execute([$value, $id]);
        if ($other = $dup->fetchColumn()) flash_go('products', 'That ' . strtoupper($field) . ' is already used by "' . $other . '".', true, $back);
    }
    if ($categoryId) { $c = $pdo->prepare('SELECT COUNT(*) FROM categories WHERE id=?'); $c->execute([$categoryId]); if (!(int)$c->fetchColumn()) $categoryId = 0; }
    $pdo->beginTransaction();
    try {
        if ($existing) {
            $pdo->prepare('UPDATE products SET name=?,sku=?,barcode=?,category_id=?,unit=?,purchase_price=?,selling_price=?,wholesale_price=?,stock_qty=?,min_stock=?,expiry_date=?,notes=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')
                ->execute([$name, $sku, $barcode, $categoryId ?: null, $unit, $purchase, $selling, $wholesale, $stock, $minimum, $expiry ?: null, $notes, $id]);
            $delta = round($stock - (float)$existing['stock_qty'], 6);
            if (abs($delta) > EPS) {   // stock edited on the form: keep the movement history and batches in step
                record_movement($pdo, $id, $delta > 0 ? 'edit_adjust_in' : 'edit_adjust_out', abs($delta), $purchase, 'product_edit', null, 'Stock changed on the product form');
                if ($delta > 0) $pdo->prepare("INSERT INTO product_batches(product_id,batch_code,source_type,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?)")
                    ->execute([$id, 'EDIT-' . date('YmdHis'), 'adjustment', $delta, $delta, $purchase, $expiry ?: null, current_user_id()]);
                else consume_batches($pdo, $id, abs($delta));
            }
            $changes = [];
            foreach (['name' => 'name', 'barcode' => 'barcode', 'sku' => 'SKU'] as $f => $label) if ((string)$existing[$f] !== ${$f}) $changes[] = "$label \"{$existing[$f]}\" → \"" . ${$f} . '"';
            foreach (['purchase_price' => [$purchase, 'buy price'], 'selling_price' => [$selling, 'selling price'], 'wholesale_price' => [$wholesale, 'wholesale price']] as $f => [$v, $label]) {
                if (abs((float)$existing[$f] - $v) > 0.0001) $changes[] = $label . ' ' . number_format((float)$existing[$f], 2) . ' → ' . number_format($v, 2);
            }
            if (abs($delta) > EPS) $changes[] = 'stock ' . qty_fmt((float)$existing['stock_qty']) . ' → ' . qty_fmt($stock) . ' ' . $unit;
            log_event('Product updated: ' . $name . ($changes ? ' — ' . implode('; ', $changes) : ''));
            $message = 'Product updated successfully.' . (!is_admin() ? ' Prices can only be changed by an administrator.' : '');
        } else {
            $pdo->prepare('INSERT INTO products(name,sku,barcode,category_id,unit,purchase_price,selling_price,wholesale_price,stock_qty,min_stock,expiry_date,notes) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$name, $sku, $barcode, $categoryId ?: null, $unit, $purchase, $selling, $wholesale, $stock, $minimum, $expiry ?: null, $notes]);
            $newId = (int)$pdo->lastInsertId();
            if ($stock > EPS) {
                record_movement($pdo, $newId, 'opening_in', $stock, $purchase, 'opening', null, 'Opening stock');
                $pdo->prepare("INSERT INTO product_batches(product_id,batch_code,source_type,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?)")
                    ->execute([$newId, 'OPEN-' . $newId, 'opening', $stock, $stock, $purchase, $expiry ?: null, current_user_id()]);
            }
            log_event('Product added: ' . $name . ' (opening stock ' . qty_fmt($stock) . ' ' . $unit . ')');
            $message = 'Product added successfully.';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('products', 'Could not save the product. Please try again.', true, $back);
    }
    flash_go('products', $message);
}
if ($action === 'delete_product') {
    $id = (int)($_POST['product_id'] ?? 0);
    $q = $pdo->prepare('SELECT name FROM products WHERE id=? AND active=1'); $q->execute([$id]); $productName = $q->fetchColumn();
    if (!$productName) flash_go('products', 'Product not found.', true);
    $pdo->prepare('UPDATE products SET active=0,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);
    log_event('Product archived: ' . $productName);
    flash_go('products', 'Product archived. Its record remains in the database.');
}
if ($action === 'generate_barcodes') {
    $rows = $pdo->query("SELECT id FROM products WHERE active=1 AND trim(barcode)='' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $used = $pdo->prepare('SELECT COUNT(*) FROM products WHERE barcode=?');
    $set = $pdo->prepare('UPDATE products SET barcode=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
    $count = 0;
    foreach ($rows as $pid) {
        $code = instore_ean13((int)$pid);
        $used->execute([$code]);
        if ((int)$used->fetchColumn() === 0) { $set->execute([$code, $pid]); $count++; }
    }
    log_event('In-store barcodes generated for ' . $count . ' product(s)');
    flash_go('barcode', $count ? "In-store EAN-13 barcodes created for $count product(s). Print their labels below." : 'Every active product already has a barcode.');
}
if ($action === 'save_pricing') {
    $pid = (int)($_POST['product_id'] ?? 0); $price = num($_POST['selling_price'] ?? null);
    $q = $pdo->prepare('SELECT name,selling_price FROM products WHERE id=? AND active=1'); $q->execute([$pid]); $product = $q->fetch();
    if (!$product || $price === false || $price < 0) flash_go('pricing', 'Choose a product and enter a valid selling price.', true);
    $pdo->prepare('UPDATE products SET selling_price=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$price, $pid]);
    log_event('Selling price changed: ' . $product['name'] . ' ' . number_format((float)$product['selling_price'], 2) . ' → ' . number_format($price, 2));
    flash_go('pricing', 'Selling price updated. Earlier invoices keep the price they were sold at.');
}

// ---------- Inventory ----------
if ($action === 'stock_adjustment') {
    $pid = (int)($_POST['product_id'] ?? 0); $qty = num($_POST['quantity'] ?? null);
    $dir = (string)($_POST['direction'] ?? 'add'); $reason = trim((string)($_POST['reason'] ?? '')); $expiry = trim((string)($_POST['expiry_date'] ?? ''));
    if ($pid < 1 || $qty === false || $qty <= 0 || !in_array($dir, ['add', 'remove'], true) || $reason === '' || ($expiry !== '' && !valid_date($expiry))) {
        flash_go('inventory', 'Enter a product, positive quantity and reason.', true);
    }
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM products WHERE id=? AND active=1'); $q->execute([$pid]); $pr = $q->fetch();
        if (!$pr) throw new RuntimeException('Product not found.');
        $delta = $dir === 'add' ? $qty : -$qty;
        if ((float)$pr['stock_qty'] + $delta < -EPS) throw new RuntimeException('Stock cannot become negative.');
        $pdo->prepare('UPDATE products SET stock_qty=stock_qty+?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$delta, $pid]);
        record_movement($pdo, $pid, $dir === 'add' ? 'adjustment_in' : 'adjustment_out', $qty, (float)$pr['purchase_price'], 'adjustment', null, $reason);
        if ($dir === 'add') $pdo->prepare("INSERT INTO product_batches(product_id,batch_code,source_type,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?)")
            ->execute([$pid, 'ADJ-' . date('YmdHis'), 'adjustment', $qty, $qty, $pr['purchase_price'], $expiry ?: null, current_user_id()]);
        else consume_batches($pdo, $pid, $qty);
        log_event('Stock adjustment: ' . ($dir === 'add' ? '+' : '−') . qty_fmt($qty) . ' ' . $pr['unit'] . ' ' . $pr['name'] . ' — ' . $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('inventory', $e instanceof RuntimeException ? $e->getMessage() : 'Adjustment failed.', true);
    }
    flash_go('inventory', 'Stock adjustment saved.');
}

// ---------- Returns ----------
if ($action === 'purchase_return') {
    $pid = (int)($_POST['purchase_id'] ?? 0); $iid = (int)($_POST['purchase_item_id'] ?? 0); $qty = num($_POST['quantity'] ?? null);
    $method = (string)($_POST['refund_method'] ?? 'supplier_credit');
    if ($pid < 1 || $iid < 1 || $qty === false || $qty <= 0 || ($method !== 'supplier_credit' && !array_key_exists($method, PAYMENT_METHODS))) {
        flash_go('returns', 'Select a purchase item, a valid quantity and how any balance is settled.', true);
    }
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT pi.*,p.supplier_id,p.due purchase_due,p.purchase_no FROM purchase_items pi JOIN purchases p ON p.id=pi.purchase_id WHERE pi.id=? AND pi.purchase_id=?');
        $q->execute([$iid, $pid]); $it = $q->fetch();
        if (!$it || !$it['product_id']) throw new RuntimeException('Purchase item not found.');
        $used = sum_of($pdo, 'SELECT COALESCE(SUM(quantity),0) FROM purchase_return_items WHERE purchase_item_id=?', [$iid]);
        if ($qty > (float)$it['quantity'] - $used + EPS) throw new RuntimeException('Return quantity exceeds the unreturned purchase quantity (' . qty_fmt((float)$it['quantity'] - $used) . ' ' . $it['unit'] . ').');
        $q = $pdo->prepare('SELECT stock_qty,purchase_price FROM products WHERE id=?'); $q->execute([$it['product_id']]); $product = $q->fetch();
        if ($qty > (float)$product['stock_qty'] + EPS) throw new RuntimeException('Not enough stock available to return.');
        $amount = round($qty * (float)$it['unit_cost'], 2);
        $credit = round(min((float)$it['purchase_due'], $amount), 2);
        $refund = round($amount - $credit, 2);
        $no = next_doc_no($pdo, 'purchase_returns', 'return_no', 'PRT-' . date('Ymd') . '-');
        $pdo->prepare('INSERT INTO purchase_returns(return_no,purchase_id,supplier_id,total,note,due_credit,refund_amount,refund_method,user_id) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$no, $pid, $it['supplier_id'], $amount, trim((string)($_POST['note'] ?? '')), $credit, $refund, $method, current_user_id()]);
        $rid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO purchase_return_items(return_id,purchase_item_id,product_id,quantity,unit_cost,line_total) VALUES(?,?,?,?,?,?)')
            ->execute([$rid, $iid, $it['product_id'], $qty, $it['unit_cost'], $amount]);
        // Remove the returned goods from the weighted-average cost as well as from stock.
        $stockBefore = (float)$product['stock_qty']; $stockAfter = $stockBefore - $qty;
        $avg = $stockAfter > EPS ? max(0.0, ($stockBefore * (float)$product['purchase_price'] - $qty * (float)$it['unit_cost']) / $stockAfter) : (float)$product['purchase_price'];
        $pdo->prepare('UPDATE products SET stock_qty=?,purchase_price=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([round($stockAfter, 6), round($avg, 4), $it['product_id']]);
        consume_batches($pdo, (int)$it['product_id'], $qty, 'purchase', $pid);
        record_movement($pdo, (int)$it['product_id'], 'purchase_return_out', $qty, (float)$it['unit_cost'], 'purchase_return', $rid, $no);
        if ($credit > 0) $pdo->prepare('UPDATE purchases SET due=? WHERE id=?')->execute([round((float)$it['purchase_due'] - $credit, 2), $pid]);
        $msg = "Purchase return $no saved: " . money($amount) . '.';
        if ($credit > 0) $msg .= ' ' . money($credit) . ' taken off the unpaid supplier bill.';
        if ($refund > 0) $msg .= $method === 'supplier_credit' ? ' ' . money($refund) . ' recorded as credit the supplier owes the shop.' : ' ' . money($refund) . ' received back by ' . PAYMENT_METHODS[$method] . '.';
        log_event('Purchase return ' . $no . ' (' . $it['purchase_no'] . '): ' . qty_fmt($qty) . ' ' . $it['unit'] . ' ' . $it['product_name'] . ', ' . money($amount));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('returns', $e instanceof RuntimeException ? $e->getMessage() : 'Purchase return failed.', true);
    }
    flash_go('returns', $msg);
}
if ($action === 'sales_return') {
    $sid = (int)($_POST['sale_id'] ?? 0); $iid = (int)($_POST['sale_item_id'] ?? 0); $qty = num($_POST['quantity'] ?? null);
    $method = (string)($_POST['refund_method'] ?? 'cash');
    if ($sid < 1 || $iid < 1 || $qty === false || $qty <= 0 || !array_key_exists($method, PAYMENT_METHODS)) flash_go('returns', 'Select a sale item, a valid return quantity and refund method.', true);
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sale_items WHERE id=? AND sale_id=?'); $q->execute([$iid, $sid]); $it = $q->fetch();
        $q = $pdo->prepare('SELECT * FROM sales WHERE id=?'); $q->execute([$sid]); $sale = $q->fetch();
        if (!$it || !$sale) throw new RuntimeException('Sale item not found.');
        $used = sum_of($pdo, 'SELECT COALESCE(SUM(quantity),0) FROM sales_return_items WHERE sale_item_id=?', [$iid]);
        if ($qty > (float)$it['quantity'] - $used + EPS) throw new RuntimeException('Return quantity exceeds the unreturned sold quantity (' . qty_fmt((float)$it['quantity'] - $used) . ' ' . $it['unit'] . ').');
        // The invoice discount is shared across its lines, so the customer gets back what they actually paid for this line.
        $lineSum = sum_of($pdo, 'SELECT COALESCE(SUM(line_total),0) FROM sale_items WHERE sale_id=?', [$sid]);
        $ratio = $lineSum > 0 ? min(1.0, (float)$sale['discount'] / $lineSum) : 0.0;
        $amount = round($qty * (float)$it['unit_price'] * (1 - $ratio), 2);
        $credit = round(min((float)$sale['due'], $amount), 2);           // unpaid part of the invoice is cancelled first
        $refund = round($amount - $credit, 2);                            // the rest is paid back to the customer
        if ($refund > (float)$sale['paid'] + 0.005) throw new RuntimeException('This invoice\'s recorded paid/due amounts do not cover the return. An administrator should check the invoice balance under System health first.');
        $no = next_doc_no($pdo, 'sales_returns', 'return_no', 'SRT-' . date('Ymd') . '-');
        $pdo->prepare('INSERT INTO sales_returns(return_no,sale_id,total,refund_method,note,due_credit,refund_amount,user_id) VALUES(?,?,?,?,?,?,?,?)')
            ->execute([$no, $sid, $amount, $method, trim((string)($_POST['note'] ?? '')), $credit, $refund, current_user_id()]);
        $rid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sales_return_items(return_id,sale_item_id,product_id,quantity,unit_price,line_total) VALUES(?,?,?,?,?,?)')
            ->execute([$rid, $iid, $it['product_id'], $qty, $it['unit_price'], $amount]);
        if ($it['product_id']) {
            $pdo->prepare('UPDATE products SET stock_qty=stock_qty+?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$qty, $it['product_id']]);
            record_movement($pdo, (int)$it['product_id'], 'sales_return_in', $qty, (float)$it['unit_cost'], 'sales_return', $rid, $no);
            add_batch_capped($pdo, (int)$it['product_id'], $qty, (float)$it['unit_cost'], 'sales_return', $rid, $no);
        }
        // Amounts are calculated in PHP and bound as values (Phase 7 used MIN(paid, ?) which SQLite compared as text and zeroed paid/due).
        $pdo->prepare('UPDATE sales SET total=?, paid=?, due=? WHERE id=?')->execute([
            round(max(0, (float)$sale['total'] - $amount), 2), round(max(0, (float)$sale['paid'] - $refund), 2), round(max(0, (float)$sale['due'] - $credit), 2), $sid]);
        log_event('Sales return ' . $no . ' (' . $sale['invoice_no'] . '): ' . qty_fmt($qty) . ' ' . $it['unit'] . ' ' . $it['product_name'] . ', ' . money($amount)
            . ($refund > 0 ? ', refunded ' . money($refund) . ' by ' . PAYMENT_METHODS[$method] : '') . ($credit > 0 ? ', due reduced ' . money($credit) : ''));
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('returns', $e instanceof RuntimeException ? $e->getMessage() : 'Sales return failed.', true);
    }
    $msg = "Sales return $no saved and stock updated.";
    if ($credit > 0) $msg .= ' ' . money($credit) . ' removed from the customer\'s due.';
    if ($refund > 0) $msg .= ' Give the customer ' . money($refund) . ' (' . PAYMENT_METHODS[$method] . ').';
    flash_go('returns', $msg);
}

// ---------- Customers ----------
if ($action === 'send_due_whatsapp') {
    $name = trim((string)($_GET['name'] ?? '')); $rawPhone = (string)($_GET['phone'] ?? '');
    $phone = wa_phone($rawPhone);
    $due = sum_of($pdo, 'SELECT COALESCE(SUM(due),0) FROM sales WHERE customer_name=? AND customer_phone=?', [$name, $rawPhone]);
    if ($phone === '' || $due <= 0) flash_go('customers', 'No valid Bangladesh mobile number or outstanding balance found for this customer.', true);
    $shop = setting()['shop_name'] ?: APP_NAME;
    $message = 'Assalamu Alaikum ' . $name . ', your outstanding balance at ' . $shop . ' is Tk ' . number_format($due, 2) . '. Please contact us to settle it. Thank you.';
    log_event('WhatsApp due reminder opened for ' . $name . ' (+' . $phone . ', ' . money($due) . ')');
    header('Location: https://wa.me/' . $phone . '?text=' . rawurlencode($message)); exit;
}
if ($action === 'record_customer_payment') {
    $key = trim((string)($_POST['customer_key'] ?? '')); $amount = num($_POST['amount'] ?? null); $method = (string)($_POST['payment_method'] ?? 'cash');
    if ($key === '' || $amount === false || $amount <= 0 || !array_key_exists($method, PAYMENT_METHODS)) flash_go('customers', 'Select a customer and enter a valid payment amount.', true);
    [$customerName, $customerPhone] = array_pad(explode('|', $key, 2), 2, '');
    $balance = sum_of($pdo, 'SELECT COALESCE(SUM(due),0) FROM sales WHERE customer_name=? AND customer_phone=?', [$customerName, $customerPhone]);
    if ($amount > $balance + 0.00001) flash_go('customers', 'Payment cannot exceed this customer’s outstanding balance (' . money($balance) . ').', true);
    try {
        $pdo->beginTransaction();
        $remaining = round($amount, 2);
        $q = $pdo->prepare('SELECT id,due FROM sales WHERE customer_name=? AND customer_phone=? AND due>0 ORDER BY id'); $q->execute([$customerName, $customerPhone]);
        $find = $pdo->prepare('SELECT id FROM customers WHERE name=? AND phone=? ORDER BY id LIMIT 1'); $find->execute([$customerName, $customerPhone]); $customerId = $find->fetchColumn() ?: null;
        $upd = $pdo->prepare('UPDATE sales SET paid=paid+?,due=due-? WHERE id=?');
        $ins = $pdo->prepare('INSERT INTO customer_receipts(customer_id,customer_name,customer_phone,amount,payment_method,note,user_id,sale_id) VALUES(?,?,?,?,?,?,?,?)');
        foreach ($q->fetchAll() as $sale) {
            if ($remaining <= 0) break;
            $part = round(min($remaining, (float)$sale['due']), 2);
            $upd->execute([$part, $part, $sale['id']]);
            $ins->execute([$customerId, $customerName, $customerPhone, $part, $method, trim((string)($_POST['note'] ?? '')) ?: 'Due collection', current_user_id(), $sale['id']]);
            $remaining = round($remaining - $part, 2);
        }
        log_event('Customer due collected: ' . $customerName . ' ' . money($amount) . ' by ' . PAYMENT_METHODS[$method]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('customers', 'Could not record customer payment.', true);
    }
    flash_go('customers', 'Customer payment recorded and oldest invoices settled.');
}

// ---------- Expenses ----------
if ($action === 'save_expense') {
    $category = trim((string)($_POST['category'] ?? '')); $description = trim((string)($_POST['description'] ?? ''));
    $amount = num($_POST['amount'] ?? null); $method = (string)($_POST['payment_method'] ?? 'cash'); $date = trim((string)($_POST['expense_date'] ?? date('Y-m-d')));
    if ($category === '' || $description === '' || $amount === false || $amount <= 0 || !array_key_exists($method, EXPENSE_METHODS) || !valid_date($date) || $date > date('Y-m-d')) {
        flash_go('expenses', 'Enter a category, description, valid amount, a date that is not in the future, and payment method.', true);
    }
    $pdo->prepare('INSERT INTO expenses(category,description,amount,payment_method,note,expense_date,user_id) VALUES(?,?,?,?,?,?,?)')
        ->execute([$category, $description, $amount, $method, trim((string)($_POST['note'] ?? '')), $date, current_user_id()]);
    log_event('Expense recorded: ' . $description . ' ' . money($amount) . ' (' . EXPENSE_METHODS[$method] . ', ' . $date . ')');
    flash_go('expenses', 'Expense recorded successfully.' . closed_day_note($pdo, $method === 'cash' ? [$date] : []));
}
if ($action === 'update_expense') {
    $id = (int)($_POST['expense_id'] ?? 0);
    $q = $pdo->prepare('SELECT * FROM expenses WHERE id=?'); $q->execute([$id]); $old = $q->fetch();
    if (!$old) flash_go('expenses', 'Expense not found.', true);
    $category = trim((string)($_POST['category'] ?? '')); $description = trim((string)($_POST['description'] ?? ''));
    $amount = num($_POST['amount'] ?? null); $method = (string)($_POST['payment_method'] ?? 'cash'); $date = trim((string)($_POST['expense_date'] ?? ''));
    $note = trim((string)($_POST['note'] ?? ''));
    if ($category === '' || $description === '' || $amount === false || $amount <= 0 || !array_key_exists($method, EXPENSE_METHODS) || !valid_date($date) || $date > date('Y-m-d')) {
        flash_go('expenses', 'Enter a category, description, valid amount, a date that is not in the future, and payment method.', true, ['edit' => $id]);
    }
    $pdo->prepare('UPDATE expenses SET category=?,description=?,amount=?,payment_method=?,note=?,expense_date=? WHERE id=?')
        ->execute([$category, $description, round($amount, 2), $method, $note, $date, $id]);
    $changes = [];
    foreach (['category' => $category, 'description' => $description, 'expense_date' => $date, 'note' => $note] as $f => $v) if ((string)$old[$f] !== $v) $changes[] = "$f \"{$old[$f]}\" → \"$v\"";
    if (abs((float)$old['amount'] - $amount) > 0.001) $changes[] = 'amount ' . money((float)$old['amount']) . ' → ' . money($amount);
    if ($old['payment_method'] !== $method) $changes[] = 'method ' . (EXPENSE_METHODS[$old['payment_method']] ?? $old['payment_method']) . ' → ' . EXPENSE_METHODS[$method];
    log_event('Expense #' . $id . ' edited (' . $old['description'] . ')' . ($changes ? ': ' . implode('; ', $changes) : ': no changes'));
    $cashDays = array_unique(array_merge($old['payment_method'] === 'cash' ? [$old['expense_date']] : [], $method === 'cash' ? [$date] : []));
    flash_go('expenses', ($changes ? 'Expense updated.' : 'No changes to save.') . ($changes ? closed_day_note($pdo, $cashDays) : ''));
}
if ($action === 'delete_expense') {
    $id = (int)($_POST['expense_id'] ?? 0); $reason = trim((string)($_POST['reason'] ?? ''));
    $q = $pdo->prepare('SELECT * FROM expenses WHERE id=?'); $q->execute([$id]); $old = $q->fetch();
    if (!$old) flash_go('expenses', 'Expense not found (it may already be deleted).', true);
    if ($reason === '') flash_go('expenses', 'Give a reason for deleting the expense.', true);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO deleted_expenses(original_id,category,description,amount,payment_method,note,expense_date,original_created_at,original_user_id,deleted_by,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$old['id'], $old['category'], $old['description'], $old['amount'], $old['payment_method'], $old['note'], $old['expense_date'], $old['created_at'], $old['user_id'], current_user_id(), mb_substr($reason, 0, 200)]);
        $pdo->prepare('DELETE FROM expenses WHERE id=?')->execute([$id]);
        log_event('Expense deleted: ' . $old['description'] . ' ' . money((float)$old['amount']) . ' (' . (EXPENSE_METHODS[$old['payment_method']] ?? $old['payment_method']) . ', ' . $old['expense_date'] . '). Reason: ' . $reason);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('expenses', 'Could not delete the expense.', true);
    }
    flash_go('expenses', 'Expense "' . $old['description'] . '" deleted. A copy is kept under Deleted expenses.' . closed_day_note($pdo, $old['payment_method'] === 'cash' ? [$old['expense_date']] : []));
}

// ---------- Suppliers and purchases ----------
if ($action === 'save_supplier') {
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') flash_go('purchases', 'Supplier name is required.', true);
    $pdo->prepare('INSERT INTO suppliers(name,phone,address,notes) VALUES(?,?,?,?)')->execute([$name, trim((string)($_POST['phone'] ?? '')), trim((string)($_POST['address'] ?? '')), trim((string)($_POST['notes'] ?? ''))]);
    log_event('Supplier added: ' . $name);
    flash_go('purchases', 'Supplier added successfully.');
}
if ($action === 'save_purchase') {
    $supplierId = (int)($_POST['supplier_id'] ?? 0); $rows = json_decode((string)($_POST['purchase_json'] ?? '[]'), true);
    $paid = num($_POST['paid'] ?? '0'); $method = (string)($_POST['payment_method'] ?? 'cash');
    if ($supplierId < 1 || !is_array($rows) || !$rows || $paid === false || $paid < 0 || !array_key_exists($method, PAYMENT_METHODS)) {
        flash_go('purchases', 'Select a supplier, add products and check the payment amount.', true);
    }
    try {
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM suppliers WHERE id=?'); $q->execute([$supplierId]); $supplier = $q->fetch();
        if (!$supplier) throw new RuntimeException('Selected supplier was not found.');
        $items = []; $subtotal = 0.0;
        foreach ($rows as $row) {
            $pid = (int)($row['id'] ?? 0); $qty = num($row['qty'] ?? null); $cost = num($row['cost'] ?? null);
            if ($pid < 1 || $qty === false || $cost === false || $qty <= 0 || $cost < 0) throw new RuntimeException('Invalid product quantity or purchase cost.');
            $q = $pdo->prepare('SELECT * FROM products WHERE id=? AND active=1'); $q->execute([$pid]); $product = $q->fetch();
            if (!$product) throw new RuntimeException('A selected product is unavailable.');
            $line = round($qty * $cost, 2); $subtotal += $line;
            $items[] = ['product' => $product, 'qty' => $qty, 'cost' => $cost, 'line' => $line];
        }
        $subtotal = round($subtotal, 2); $paid = round($paid, 2);
        if ($paid > $subtotal + 0.001) throw new RuntimeException('Paid amount cannot exceed the purchase total.');
        $due = round($subtotal - $paid, 2);
        $purchaseNo = next_doc_no($pdo, 'purchases', 'purchase_no', 'PUR-' . date('Ymd') . '-');
        $pdo->prepare('INSERT INTO purchases(purchase_no,supplier_id,supplier_name,subtotal,paid,due,payment_method,note,user_id) VALUES(?,?,?,?,?,?,?,?,?)')
            ->execute([$purchaseNo, $supplierId, $supplier['name'], $subtotal, $paid, $due, $method, trim((string)($_POST['note'] ?? '')), current_user_id()]);
        $purchaseId = (int)$pdo->lastInsertId();
        $lineStmt = $pdo->prepare('INSERT INTO purchase_items(purchase_id,product_id,product_name,unit,quantity,unit_cost,line_total) VALUES(?,?,?,?,?,?,?)');
        $stockStmt = $pdo->prepare('UPDATE products SET purchase_price=?,stock_qty=stock_qty+?,updated_at=CURRENT_TIMESTAMP WHERE id=?');
        $batchStmt = $pdo->prepare('INSERT INTO product_batches(product_id,batch_code,source_type,source_id,quantity_in,quantity_remaining,unit_cost,expiry_date,user_id) VALUES(?,?,?,?,?,?,?,?,?)');
        foreach ($items as $it) {
            $pr = $it['product']; $oldQty = (float)$pr['stock_qty']; $newQty = $oldQty + $it['qty'];
            // Weighted-average cost: (old inventory value + new purchase value) / resulting stock.
            $newAverage = $newQty > 0 ? (($oldQty * (float)$pr['purchase_price']) + ($it['qty'] * $it['cost'])) / $newQty : $it['cost'];
            $lineStmt->execute([$purchaseId, $pr['id'], $pr['name'], $pr['unit'], $it['qty'], $it['cost'], $it['line']]);
            $stockStmt->execute([round($newAverage, 4), $it['qty'], $pr['id']]);
            $batchStmt->execute([$pr['id'], $purchaseNo . '-' . $pr['id'], 'purchase', $purchaseId, $it['qty'], $it['qty'], $it['cost'], $pr['expiry_date'] ?: null, current_user_id()]);
            record_movement($pdo, (int)$pr['id'], 'purchase_in', $it['qty'], $it['cost'], 'purchase', $purchaseId, $purchaseNo);
        }
        if ($paid > 0) $pdo->prepare('INSERT INTO supplier_payments(supplier_id,purchase_id,amount,payment_method,note,user_id) VALUES(?,?,?,?,?,?)')
            ->execute([$supplierId, $purchaseId, $paid, $method, 'Payment with ' . $purchaseNo, current_user_id()]);
        log_event('Purchase recorded: ' . $purchaseNo . ' from ' . $supplier['name'] . ', ' . money($subtotal) . ' (paid ' . money($paid) . ')');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('purchases', $e instanceof RuntimeException ? $e->getMessage() : 'Purchase could not be saved. Please try again.', true);
    }
    flash_go('purchases', 'Purchase ' . $purchaseNo . ' saved. Stock and weighted-average costs updated.');
}
if ($action === 'supplier_payment') {
    $supplierId = (int)($_POST['supplier_id'] ?? 0); $amount = num($_POST['amount'] ?? null); $method = (string)($_POST['payment_method'] ?? 'cash');
    if ($supplierId < 1 || $amount === false || $amount <= 0 || !array_key_exists($method, PAYMENT_METHODS)) flash_go('purchases', 'Enter a valid supplier and payment amount.', true);
    $balance = sum_of($pdo, 'SELECT COALESCE(SUM(due),0) FROM purchases WHERE supplier_id=?', [$supplierId]);
    if ($amount > $balance + 0.00001) flash_go('purchases', 'Payment cannot exceed this supplier’s outstanding purchase balance (' . money($balance) . ').', true);
    try {
        $pdo->beginTransaction();
        $remaining = round($amount, 2);
        $q = $pdo->prepare('SELECT id,due FROM purchases WHERE supplier_id=? AND due>0 ORDER BY id'); $q->execute([$supplierId]);
        $upd = $pdo->prepare('UPDATE purchases SET paid=paid+?,due=due-? WHERE id=?');
        $ins = $pdo->prepare('INSERT INTO supplier_payments(supplier_id,purchase_id,amount,payment_method,note,user_id) VALUES(?,?,?,?,?,?)');
        foreach ($q->fetchAll() as $purchase) {
            if ($remaining <= 0) break;
            $part = round(min($remaining, (float)$purchase['due']), 2);
            $upd->execute([$part, $part, $purchase['id']]);
            $ins->execute([$supplierId, $purchase['id'], $part, $method, trim((string)($_POST['note'] ?? '')) ?: 'Supplier balance payment', current_user_id()]);
            $remaining = round($remaining - $part, 2);
        }
        log_event('Supplier payment recorded: supplier #' . $supplierId . ' ' . money($amount) . ' by ' . PAYMENT_METHODS[$method]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('purchases', 'Could not record supplier payment.', true);
    }
    flash_go('purchases', 'Supplier payment recorded successfully.');
}

// ---------- Point of sale ----------
if ($action === 'checkout') {
    $cart = json_decode((string)($_POST['cart_json'] ?? '[]'), true);
    $discount = num($_POST['discount'] ?? '0'); $paidInput = num($_POST['paid'] ?? '0');
    $paymentMethod = (string)($_POST['payment_method'] ?? 'cash');
    if (!is_array($cart) || !$cart || $discount === false || $paidInput === false || $discount < 0 || $paidInput < 0 || !array_key_exists($paymentMethod, PAYMENT_METHODS)) {
        flash_go('sales', 'Check the cart, discount and payment details.', true);
    }
    $customerName = trim((string)($_POST['customer_name'] ?? '')) ?: 'Walk-in Customer';
    $customerPhone = trim((string)($_POST['customer_phone'] ?? ''));
    $note = trim((string)($_POST['sale_note'] ?? ''));
    try {
        $pdo->beginTransaction();
        $items = []; $subtotal = 0.0;
        foreach ($cart as $row) {
            $pid = (int)($row['id'] ?? 0); $qty = num($row['qty'] ?? null);
            if ($pid < 1 || $qty === false || $qty <= 0) throw new RuntimeException('Invalid product or quantity in cart.');
            $q = $pdo->prepare('SELECT * FROM products WHERE id=? AND active=1'); $q->execute([$pid]); $product = $q->fetch();
            if (!$product) throw new RuntimeException('A product in your cart is no longer available.');
            if ($qty > (float)$product['stock_qty'] + 0.0000001) throw new RuntimeException('Insufficient stock for ' . $product['name'] . '. Available: ' . qty_fmt((float)$product['stock_qty']) . ' ' . $product['unit'] . '.');
            $line = round($qty * (float)$product['selling_price'], 2);
            $subtotal += $line;
            $items[] = ['product' => $product, 'qty' => $qty, 'line' => $line];
        }
        $subtotal = round($subtotal, 2); $discount = round($discount, 2);
        if ($discount > $subtotal) throw new RuntimeException('Discount cannot be greater than the subtotal.');
        $total = round($subtotal - $discount, 2);
        if ($paidInput > $total + 0.001) throw new RuntimeException('Paid amount cannot exceed the invoice total.');
        $paid = round(min($paidInput, $total), 2); $due = round($total - $paid, 2);
        if ($due > 0 && $customerName === 'Walk-in Customer') throw new RuntimeException('Enter the customer name (and phone) for a sale with an unpaid balance.');
        $customerId = null;
        if ($customerPhone !== '') { $q = $pdo->prepare('SELECT id FROM customers WHERE phone=? ORDER BY id LIMIT 1'); $q->execute([$customerPhone]); $customerId = $q->fetchColumn() ?: null; }
        if (!$customerId && $customerName !== 'Walk-in Customer') {
            $pdo->prepare('INSERT INTO customers(name,phone) VALUES(?,?)')->execute([$customerName, $customerPhone]);
            $customerId = (int)$pdo->lastInsertId();
        }
        $invoice = next_doc_no($pdo, 'sales', 'invoice_no', 'RG-' . date('Ymd') . '-');
        $pdo->prepare('INSERT INTO sales(invoice_no,customer_id,customer_name,customer_phone,subtotal,discount,total,paid,initial_paid,due,payment_method,note,user_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$invoice, $customerId, $customerName, $customerPhone, $subtotal, $discount, $total, $paid, $paid, $due, $paymentMethod, $note, current_user_id()]);
        $saleId = (int)$pdo->lastInsertId();
        $lineStmt = $pdo->prepare('INSERT INTO sale_items(sale_id,product_id,product_name,unit,quantity,unit_price,unit_cost,line_total) VALUES(?,?,?,?,?,?,?,?)');
        $stockStmt = $pdo->prepare('UPDATE products SET stock_qty=stock_qty-?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND stock_qty>=?');
        foreach ($items as $it) {
            $pr = $it['product'];
            $lineStmt->execute([$saleId, $pr['id'], $pr['name'], $pr['unit'], $it['qty'], $pr['selling_price'], $pr['purchase_price'], $it['line']]);
            $lineId = (int)$pdo->lastInsertId();
            $stockStmt->execute([$it['qty'], $pr['id'], $it['qty'] - 0.0000001]);
            if ($stockStmt->rowCount() !== 1) throw new RuntimeException('Stock changed during checkout. Please retry.');
            $taken = consume_batches($pdo, (int)$pr['id'], $it['qty']);   // first-expiry-first-out
            $pdo->prepare('UPDATE sale_items SET batched_qty=? WHERE id=?')->execute([$taken, $lineId]);
            record_movement($pdo, (int)$pr['id'], 'sale_out', $it['qty'], (float)$pr['purchase_price'], 'sale', $saleId, $invoice);
        }
        log_event('Sale completed: ' . $invoice . ' ' . money($total) . ' (' . PAYMENT_METHODS[$paymentMethod] . ($due > 0 ? ', due ' . money($due) : '') . ')');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash_go('sales', $e instanceof RuntimeException ? $e->getMessage() : 'Sale could not be completed. Please check the details and try again.', true);
    }
    go('invoice', ['id' => $saleId]);
}

// ---------- Daily cash ----------
if ($action === 'save_cash_close') {
    $date = (string)($_POST['closing_date'] ?? date('Y-m-d')); $opening = num($_POST['opening_cash'] ?? 0); $counted = num($_POST['counted_cash'] ?? 0);
    if (!valid_date($date) || $date > date('Y-m-d') || $opening === false || $counted === false || $opening < 0 || $counted < 0) {
        flash_go('cashbook', 'Enter a valid date (not in the future) and non-negative cash amounts.', true, ['date' => valid_date($date) ? $date : date('Y-m-d')]);
    }
    $q = $pdo->prepare('SELECT * FROM cash_closings WHERE closing_date=?'); $q->execute([$date]); $previous = $q->fetch();
    if ($previous && !is_admin()) flash_go('cashbook', 'This day is already closed. Only an administrator can re-close it.', true, ['date' => $date]);
    $s = cash_day_summary($pdo, $date, $opening);
    $variance = round($counted - $s['expected_cash'], 2);
    $pdo->prepare('INSERT INTO cash_closings(closing_date,opening_cash,cash_sales,due_collections,expenses,supplier_payments,sales_refunds,supplier_refunds,other_cash_in,other_cash_out,expected_cash,counted_cash,variance,note,closed_by)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(closing_date) DO UPDATE SET opening_cash=excluded.opening_cash,cash_sales=excluded.cash_sales,
        due_collections=excluded.due_collections,expenses=excluded.expenses,supplier_payments=excluded.supplier_payments,sales_refunds=excluded.sales_refunds,
        supplier_refunds=excluded.supplier_refunds,other_cash_in=excluded.other_cash_in,other_cash_out=excluded.other_cash_out,expected_cash=excluded.expected_cash,
        counted_cash=excluded.counted_cash,variance=excluded.variance,note=excluded.note,closed_by=excluded.closed_by,created_at=CURRENT_TIMESTAMP')
        ->execute([$date, $opening, $s['cash_sales'], $s['due_collections'], $s['expenses'], $s['supplier_payments'], $s['sales_refunds'], $s['supplier_refunds'],
                   $s['other_cash_in'], $s['other_cash_out'], $s['expected_cash'], $counted, $variance, trim((string)($_POST['note'] ?? '')), current_user_id()]);
    log_event(($previous ? 'Cash day re-closed' : 'Cash day closed') . ' for ' . $date . ': expected ' . money($s['expected_cash']) . ', counted ' . money($counted) . ', variance ' . money($variance)
        . ($previous ? ' (previously counted ' . money((float)$previous['counted_cash']) . ', variance ' . money((float)$previous['variance']) . ')' : ''));
    flash_go('cashbook', 'Daily cash closing saved. ' . ($variance == 0.0 ? 'Cash matches exactly.' : ($variance > 0 ? 'Drawer is OVER by ' . money($variance) . '.' : 'Drawer is SHORT by ' . money(-$variance) . '.')), false, ['date' => $date]);
}
if ($action === 'save_cash_movement') {
    $date = (string)($_POST['movement_date'] ?? date('Y-m-d')); $type = (string)($_POST['movement_type'] ?? ''); $amount = num($_POST['amount'] ?? null);
    $reason = trim((string)($_POST['reason'] ?? ''));
    if (!valid_date($date) || $date > date('Y-m-d') || !array_key_exists($type, CASH_MOVEMENT_TYPES) || $amount === false || $amount <= 0 || $reason === '') {
        flash_go('cashbook', 'Choose a type, a positive amount, a date that is not in the future and a reason.', true, ['date' => valid_date($date) ? $date : date('Y-m-d')]);
    }
    $q = $pdo->prepare('SELECT COUNT(*) FROM cash_closings WHERE closing_date=?'); $q->execute([$date]); $closed = (int)$q->fetchColumn() > 0;
    if ($closed && !is_admin()) flash_go('cashbook', 'This day is already closed. Ask an administrator to record the cash entry and re-close the day.', true, ['date' => $date]);
    $direction = CASH_MOVEMENT_TYPES[$type][0];
    $pdo->prepare('INSERT INTO cash_movements(movement_date,movement_type,direction,amount,reason,user_id) VALUES(?,?,?,?,?,?)')->execute([$date, $type, $direction, round($amount, 2), mb_substr($reason, 0, 200), current_user_id()]);
    log_event('Cash ' . ($direction === 'in' ? 'in' : 'out') . ': ' . CASH_MOVEMENT_TYPES[$type][1] . ' ' . money($amount) . ' on ' . $date . ' — ' . $reason);
    flash_go('cashbook', 'Cash entry saved.' . ($closed ? ' This day was already closed: re-close it so the closing includes this entry.' : ''), false, ['date' => $date]);
}

// ---------- Reports ----------
if ($action === 'export_report') {
    $from = (string)($_GET['from'] ?? date('Y-m-01')); $to = (string)($_GET['to'] ?? date('Y-m-d'));
    if (!valid_date($from) || !valid_date($to)) { $from = date('Y-m-01'); $to = date('Y-m-d'); }
    $type = in_array($_GET['type'] ?? '', ['summary', 'sales', 'expenses'], true) ? $_GET['type'] : 'summary';
    log_event('Report exported: ' . $type . ' ' . $from . ' to ' . $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rayans-grocery-' . $type . '-' . $from . '-to-' . $to . '.csv"');
    echo "\xEF\xBB\xBF";   // UTF-8 byte-order mark so Excel shows ৳ and Bangla correctly (Phase 7 printed the characters \xEF\xBB\xBF as text)
    $out = fopen('php://output', 'w');
    if ($type === 'sales') {
        fputcsv($out, ['Invoice', 'Date', 'Customer', 'Phone', 'Subtotal', 'Discount', 'Total after returns', 'Paid', 'Due', 'Payment method', 'Cashier']);
        $q = $pdo->prepare("SELECT s.invoice_no,s.created_at,s.customer_name,s.customer_phone,s.subtotal,s.discount,s.total,s.paid,s.due,s.payment_method,COALESCE(u.username,'') FROM sales s LEFT JOIN users u ON u.id=s.user_id WHERE localdate(s.created_at) BETWEEN ? AND ? ORDER BY s.id DESC");
        $q->execute([$from, $to]);
        while ($r = $q->fetch(PDO::FETCH_NUM)) { $r[1] = fmt_dt($r[1], 'Y-m-d H:i'); fputcsv($out, $r); }
    } elseif ($type === 'expenses') {
        fputcsv($out, ['Date', 'Category', 'Description', 'Amount', 'Payment method', 'Note']);
        $q = $pdo->prepare('SELECT expense_date,category,description,amount,payment_method,note FROM expenses WHERE expense_date BETWEEN ? AND ? ORDER BY expense_date DESC,id DESC');
        $q->execute([$from, $to]); while ($r = $q->fetch(PDO::FETCH_NUM)) fputcsv($out, $r);
    } else {
        $revenue = sum_of($pdo, 'SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at) BETWEEN ? AND ?', [$from, $to]);
        $cogs = sum_of($pdo, 'SELECT COALESCE(SUM(si.net_qty*si.unit_cost),0) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE localdate(s.created_at) BETWEEN ? AND ?', [$from, $to]);
        $expenseTotal = sum_of($pdo, 'SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?', [$from, $to]);
        fputcsv($out, [(setting()['shop_name'] ?: APP_NAME) . ' - Financial Summary']);
        fputcsv($out, ['From', $from, 'To', $to]);
        foreach ([['Net sales revenue (after discounts and returns)', $revenue], ['Cost of goods sold (net of returns)', $cogs], ['Gross profit', $revenue - $cogs],
                  ['Operating expenses', $expenseTotal], ['Net operating profit', $revenue - $cogs - $expenseTotal]] as [$label, $value]) {
            fputcsv($out, [$label, number_format($value, 2, '.', '')]);
        }
        fputcsv($out, ['Note', 'Operating estimate from recorded sale-time costs and expenses. Excludes tax, owner drawings, depreciation and unrecorded costs.']);
    }
    fclose($out); exit;
}

// ---------- Edit / delete corrections (administrator, see includes/corrections.php) ----------
if ($action !== '') handle_corrections($pdo, $action);

// ---------- Data corrections (administrator) ----------
if ($action === 'fix_sale_balance') {
    $sid = (int)($_POST['sale_id'] ?? 0); $paid = num($_POST['paid'] ?? null); $due = num($_POST['due'] ?? null); $reason = trim((string)($_POST['reason'] ?? ''));
    $q = $pdo->prepare('SELECT * FROM sales WHERE id=?'); $q->execute([$sid]); $sale = $q->fetch();
    if (!$sale || $paid === false || $due === false || $paid < 0 || $due < 0 || $reason === '') flash_go('health', 'Enter paid and due amounts (0 or more) and a reason.', true);
    if (abs(($paid + $due) - (float)$sale['total']) > 0.01) flash_go('health', 'Paid + due must equal the invoice total after returns (' . money((float)$sale['total']) . ').', true);
    $pdo->prepare('UPDATE sales SET paid=?, due=? WHERE id=?')->execute([round($paid, 2), round($due, 2), $sid]);
    log_event('Invoice ' . $sale['invoice_no'] . ' balance corrected: paid ' . money((float)$sale['paid']) . ' → ' . money($paid) . ', due ' . money((float)$sale['due']) . ' → ' . money($due) . '. Reason: ' . $reason);
    flash_go('health', 'Invoice ' . $sale['invoice_no'] . ' corrected.');
}


// ---------- Page access (same permission matrix as actions) ----------
$page = (string)($_GET['page'] ?? (empty($_SESSION['user_id']) ? 'login' : 'dashboard'));
if (empty($_SESSION['user_id'])) {
    if ($page !== 'login') go('login');
} else {
    if ($page === 'login') go();
    if (!empty($_SESSION['must_change_password']) && $page !== 'account') go('account');
    if (!array_key_exists($page, PAGE_PERMISSIONS)) $page = 'dashboard';
    if (!can_page($page)) {
        log_event('Access refused: page ' . $page);
        $_SESSION['flash_error'] = 'Your role (' . (ROLE_LABELS[current_role()] ?? '') . ') cannot open that page.';
        go('dashboard');
    }
}
$settings = setting();
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$flashError = $_SESSION['flash_error'] ?? ''; unset($_SESSION['flash_error']);
$loginError = $_SESSION['login_error'] ?? ''; unset($_SESSION['login_error']);

$labels = [
'en'=>['dashboard'=>'Dashboard','overview'=>'Your shop at a glance','products'=>'Products','sales'=>'Sales','purchases'=>'Purchases','customers'=>'Customers','suppliers'=>'Suppliers','expenses'=>'Expenses','reports'=>'Reports','settings'=>'Shop settings','logout'=>'Log out','welcome'=>'Welcome back','today_sales'=>"Today's sales",'today_profit'=>"Today's profit",'stock_items'=>'Stock items','customer_due'=>'Customer due','quick_actions'=>'Quick actions','new_sale'=>'New sale','add_product'=>'Add product','add_purchase'=>'Add purchase','record_expense'=>'Record expense','recent_activity'=>'Recent activity','no_activity'=>'No activity yet. Your activity will appear here.','phase_note'=>'Your business workspace is ready. Sales, products and accounting modules will be added in the next phases.','shop_profile'=>'Shop profile','shop_name'=>'Shop name','tagline'=>'Tagline','owner'=>'Owner name','phone'=>'Phone number','address'=>'Shop address','currency'=>'Currency','language'=>'Default language','save'=>'Save settings','security'=>'Account security','username'=>'Username','current_password'=>'Current password','new_password'=>'New password','confirm_password'=>'Confirm new password','change_password'=>'Change password','backup'=>'Database backup','download_backup'=>'Download backup','restore_backup'=>'Restore from backup','restore_warning'=>'Restoring replaces the current local database. Download a backup first.','login_title'=>'Sign in to your shop','sign_in'=>'Sign in','password'=>'Password','login_hint'=>'Use your administrator account to continue.','default_login'=>'First login: admin / ChangeMe123!','online'=>'Local system','local'=>'Stored on this computer','bdt'=>'Bangladeshi Taka (৳)','usd'=>'US Dollar ($)','english'=>'English','bangla'=>'বাংলা'],
'bn'=>['dashboard'=>'ড্যাশবোর্ড','overview'=>'আপনার দোকানের সারসংক্ষেপ','products'=>'পণ্য','sales'=>'বিক্রয়','purchases'=>'ক্রয়','customers'=>'কাস্টমার','suppliers'=>'সাপ্লায়ার','expenses'=>'খরচ','reports'=>'রিপোর্ট','settings'=>'দোকানের সেটিংস','logout'=>'লগ আউট','welcome'=>'স্বাগতম','today_sales'=>'আজকের বিক্রয়','today_profit'=>'আজকের লাভ','stock_items'=>'স্টক পণ্য','customer_due'=>'কাস্টমারের বাকি','quick_actions'=>'দ্রুত কাজ','new_sale'=>'নতুন বিক্রয়','add_product'=>'পণ্য যোগ','add_purchase'=>'ক্রয় যোগ','record_expense'=>'খরচ লিখুন','recent_activity'=>'সাম্প্রতিক কার্যক্রম','no_activity'=>'এখনো কোনো কার্যক্রম নেই।','phase_note'=>'আপনার ব্যবসার ওয়ার্কস্পেস প্রস্তুত। পরবর্তী ধাপে বিক্রয়, পণ্য ও হিসাবের মডিউল যোগ হবে।','shop_profile'=>'দোকানের তথ্য','shop_name'=>'দোকানের নাম','tagline'=>'স্লোগান','owner'=>'মালিকের নাম','phone'=>'ফোন নম্বর','address'=>'দোকানের ঠিকানা','currency'=>'মুদ্রা','language'=>'ডিফল্ট ভাষা','save'=>'সেটিংস সংরক্ষণ','security'=>'অ্যাকাউন্ট নিরাপত্তা','username'=>'ইউজারনেম','current_password'=>'বর্তমান পাসওয়ার্ড','new_password'=>'নতুন পাসওয়ার্ড','confirm_password'=>'নতুন পাসওয়ার্ড নিশ্চিত করুন','change_password'=>'পাসওয়ার্ড পরিবর্তন','backup'=>'ডাটাবেস ব্যাকআপ','download_backup'=>'ব্যাকআপ ডাউনলোড','restore_backup'=>'ব্যাকআপ পুনরুদ্ধার','restore_warning'=>'পুনরুদ্ধার করলে বর্তমান ডাটাবেস প্রতিস্থাপিত হবে। আগে ব্যাকআপ নিন।','login_title'=>'দোকানে প্রবেশ করুন','sign_in'=>'প্রবেশ করুন','password'=>'পাসওয়ার্ড','login_hint'=>'চালিয়ে যেতে অ্যাডমিন অ্যাকাউন্ট ব্যবহার করুন।','default_login'=>'প্রথম লগইন: admin / ChangeMe123!','online'=>'লোকাল সিস্টেম','local'=>'এই কম্পিউটারে সংরক্ষিত','bdt'=>'বাংলাদেশি টাকা (৳)','usd'=>'মার্কিন ডলার ($)','english'=>'English','bangla'=>'বাংলা']
];
$lang = $_GET['lang'] ?? ($settings['language'] ?? 'en');
if (!in_array($lang, ['en','bn'], true)) $lang = 'en';
$t = fn($key) => $labels[$lang][$key] ?? $key;
$activities = [];
if (!empty($_SESSION['user_id'])) {   // administrators see shop-wide activity; staff see their own
    $q = $pdo->prepare('SELECT event,created_at,username FROM activity_log' . (is_admin() ? '' : ' WHERE user_id=?') . ' ORDER BY id DESC LIMIT 6');
    $q->execute(is_admin() ? [] : [current_user_id()]); $activities = $q->fetchAll();
}
$shopName = $settings['shop_name'] ?: APP_NAME;
$showDefaultHint = false;
if ($page === 'login') {   // only advertise the default password while it still works
    $q = $pdo->prepare("SELECT password_hash FROM users WHERE username='admin' AND active=1"); $q->execute();
    $adminHash = $q->fetchColumn();
    $showDefaultHint = $adminHash && password_verify(DEFAULT_ADMIN_PASSWORD, (string)$adminHash);
}
$backupNotice = '';
if (!empty($_SESSION['user_id']) && is_admin()) {
    if (!empty($_SESSION['backup_warning'])) { $backupNotice = $_SESSION['backup_warning']; unset($_SESSION['backup_warning']); }
    else {
        $lastManual = last_backup($pdo, 'manual');
        if (!$lastManual || utc_ts($lastManual['created_at']) < time() - 7 * 86400) $backupNotice = 'No backup has been downloaded in the last 7 days. Download one from Backup & recovery and copy it to a USB drive or cloud storage.';
    }
}
$navItems = [
    ['dashboard', '▦', $t('dashboard')], ['sales', '↗', $t('sales')], ['customers', '♙', $t('customers')], ['cashbook', '⇄', 'Daily cash closing'],
    ['products', '▣', $t('products')], ['inventory', '▣', 'Advanced inventory'], ['purchases', '↙', $t('purchases') . ' & ' . $t('suppliers')],
    ['returns', '↩', 'Returns'], ['expenses', '৳', $t('expenses')], ['barcode', '▤', 'Barcode & labels'], ['pricing', '৳', 'Pricing advisor'],
    ['reports', '▥', $t('reports')], ['analytics', '◫', 'Analytics'], ['staff', '♙', 'Staff & activity'], ['backups', '▤', 'Backup & recovery'], ['deleted', '⌫', 'Deleted records'], ['health', '✚', 'System health'],
];
?>
<!doctype html>
<html lang="<?= $lang ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= h($shopName) ?> · <?= h($page === 'login' ? $t('sign_in') : ucfirst($page)) ?></title>
<link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="assets/phase8.css">
</head>
<body>
<?php if ($page === 'login'): ?>
<div class="login-wrap">
  <div class="login-card">
    <div class="brand-mark">R</div>
    <div class="eyebrow">GROCERY MANAGEMENT</div>
    <h1><?= h($shopName) ?></h1><p class="muted"><?= h($settings['tagline']) ?></p>
    <div class="language-switch"><a href="?page=login&lang=en">English</a><span>·</span><a href="?page=login&lang=bn">বাংলা</a></div>
    <h2><?= h($t('login_title')) ?></h2><p class="muted"><?= h($t('login_hint')) ?></p>
    <?php if ($loginError): ?><div class="alert error"><?= h($loginError) ?></div><?php endif; ?>
    <form method="post" class="form-stack" action="./">
      <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="login">
      <label><?= h($t('username')) ?><input name="username" autocomplete="username" required autofocus placeholder="admin"></label>
      <label><?= h($t('password')) ?><input type="password" name="password" autocomplete="current-password" required placeholder="••••••••••"></label>
      <button class="btn primary full"><?= h($t('sign_in')) ?> <span>→</span></button>
    </form>
    <?php if ($showDefaultHint): ?><div class="login-foot"><?= h($t('default_login')) ?><br><small>You will be asked to choose a new password straight away.</small></div><?php endif; ?>
  </div>
  <div class="login-side"><div class="side-leaf">✳</div><h2>Fresh business.<br>Clear numbers.</h2><p>A simpler way to manage your grocery shop, right from your computer.</p><div class="side-tag">LOCAL · PRIVATE · BILINGUAL</div></div>
</div>
<?php else: ?>
<div class="app-shell">
<aside class="sidebar">
  <a class="brand" href="?page=dashboard"><span class="brand-mark small">R</span><span><b>RAYAN'S</b><small>GROCERY</small></span></a>
  <div class="side-label">WORKSPACE</div>
  <nav>
    <?php foreach ($navItems as [$navPage, $navIcon, $navLabel]): if (!can_page($navPage)) continue; ?>
    <a class="<?= $page === $navPage || ($navPage === 'sales' && $page === 'invoice') ? 'active' : '' ?>" href="?page=<?= $navPage ?>"><span><?= $navIcon ?></span><?= h($navLabel) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="sidebar-bottom"><?php if (can_page('settings')): ?><a class="<?= $page==='settings'?'active':'' ?>" href="?page=settings"><span>⚙</span><?= h($t('settings')) ?></a><?php endif; ?><a class="<?= $page==='account'?'active':'' ?>" href="?page=account"><span>⌑</span>My account</a>
  <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="logout"><button class="logout"><span>↪</span><?= h($t('logout')) ?></button></form></div>
  <div class="sidebar-version">RAYAN'S GROCERY <span>PHASE 8 · v<?= APP_VERSION ?> · LOCAL</span></div>
</aside>
<main class="main">
<header class="topbar"><div><div class="crumb">RAYAN'S GROCERY <span>/</span> <?= h(strtoupper($page)) ?></div><div class="top-sub"><?= h($t('local')) ?></div></div><div class="top-actions"><span class="status-dot"></span><span class="status-text"><?= h($t('online')) ?></span><a class="lang-pill" href="?page=<?= h($page) ?>&lang=<?= $lang==='en'?'bn':'en' ?>"><?= $lang==='en'?'বাংলা':'English' ?></a><a class="user-chip" href="?page=account" title="My account"><span class="avatar"><?= h(mb_strtoupper(mb_substr(current_username(), 0, 1))) ?></span><span><b><?= h(current_username()) ?></b><small><?= h(ROLE_LABELS[current_role()] ?? '') ?></small></span></a></div></header>
<div class="content">
<?php if ($flash): ?><div class="alert success"><?= h($flash) ?></div><?php endif; ?>
<?php if ($flashError): ?><div class="alert error"><?= h($flashError) ?></div><?php endif; ?>
<?php if ($backupNotice && $page !== 'backups'): ?><div class="alert warning no-print">⚠ <?= h($backupNotice) ?> <a href="?page=backups"><b>Backup now →</b></a></div><?php endif; ?>
<?php if ($page === 'customers'): ?>
  <?php
    $customerRows=$pdo->query("SELECT customer_name,customer_phone,COUNT(*) AS invoices,COALESCE(SUM(total),0) AS billed,COALESCE(SUM(paid),0) AS paid,COALESCE(SUM(due),0) AS due,MAX(created_at) AS last_sale FROM sales WHERE due>0 OR customer_name<>'Walk-in Customer' GROUP BY customer_name,customer_phone ORDER BY due DESC,customer_name")->fetchAll();
    $customerDue=(float)$pdo->query('SELECT COALESCE(SUM(due),0) FROM sales')->fetchColumn();
    $receiptRows=$pdo->query('SELECT r.*,u.username FROM customer_receipts r LEFT JOIN users u ON u.id=r.user_id ORDER BY r.id DESC LIMIT 30')->fetchAll();
  ?>
  <div class="page-heading"><div><div class="eyebrow">CUSTOMER ACCOUNTS · PHASE 5</div><h1>Customer Due Management</h1><p>Track customer balances, collect partial payments and settle oldest invoices first.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
  <div class="inventory-stats"><div class="metric-card"><div class="metric-top"><span>Total customer due</span><span class="metric-icon peach">৳</span></div><strong>৳<?= number_format($customerDue,2) ?></strong><small>Outstanding across all sales</small></div><div class="metric-card"><div class="metric-top"><span>Customers with due</span><span class="metric-icon sky">♙</span></div><strong><?= count(array_filter($customerRows,fn($r)=>(float)$r['due']>0)) ?></strong><small>Accounts needing collection</small></div><div class="metric-card"><div class="metric-top"><span>Recent collections</span><span class="metric-icon mint">৳</span></div><strong>৳<?= number_format((float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM customer_receipts WHERE localdate(created_at)=localdate('now')")->fetchColumn(),2) ?></strong><small>Payments collected today</small></div></div>
  <div class="products-layout"><section class="panel product-form-panel"><div class="panel-head"><div><h3>Customer outstanding ledger</h3><p>Balances are grouped by customer name and phone number.</p></div><span class="panel-icon">♙</span></div><div class="table-scroll"><table class="data-table"><thead><tr><th>CUSTOMER</th><th>PHONE</th><th>INVOICES</th><th>BILLED</th><th>PAID</th><th>DUE</th><th>REMINDER</th></tr></thead><tbody><?php if(!$customerRows): ?><tr><td colspan="7" class="no-results">No customer accounts found yet.</td></tr><?php else: foreach($customerRows as $c): ?><tr><td><b><?= h($c['customer_name']) ?></b></td><td><?= h($c['customer_phone'] ?: '—') ?></td><td><?= (int)$c['invoices'] ?></td><td>৳<?= number_format((float)$c['billed'],2) ?></td><td>৳<?= number_format((float)$c['paid'],2) ?></td><td><b class="<?= (float)$c['due']>0?'due-text':'paid-text' ?>">৳<?= number_format((float)$c['due'],2) ?></b><?php if (is_admin()): ?><details class="inline-edit"><summary>Edit</summary><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="rename_customer"><input type="hidden" name="customer_key" value="<?= h($c['customer_name'].'|'.$c['customer_phone']) ?>"><input name="new_name" value="<?= h($c['customer_name']) ?>" required><input name="new_phone" value="<?= h($c['customer_phone']) ?>" placeholder="Phone"><button class="btn secondary">Save</button></form></details><?php endif; ?></td><td><?php if((float)$c['due']>0 && wa_phone($c['customer_phone'])!==''): ?><a class="btn secondary whatsapp-link" target="_blank" rel="noopener" title="Opens WhatsApp with a prefilled message to +<?= h(wa_phone($c['customer_phone'])) ?>. Check it before sending." href="?action=send_due_whatsapp&name=<?= rawurlencode($c['customer_name']) ?>&phone=<?= rawurlencode($c['customer_phone']) ?>">WhatsApp</a><?php elseif((float)$c['due']>0): ?><small>No valid mobile</small><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
  <section class="panel categories-panel"><div class="panel-head"><div><h3>Collect customer payment</h3><p>Payment is allocated to the oldest unpaid invoices.</p></div><span class="panel-icon">৳</span></div><form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="record_customer_payment"><label>Customer *<select name="customer_key" required><option value="">Select customer with due</option><?php foreach($customerRows as $c): if((float)$c['due']>0): ?><option value="<?= h($c['customer_name'].'|'.$c['customer_phone']) ?>"><?= h($c['customer_name']) ?><?= $c['customer_phone']?' · '.h($c['customer_phone']):'' ?> · Due ৳<?= number_format((float)$c['due'],2) ?></option><?php endif; endforeach; ?></select></label><label>Amount received (৳)<input type="number" name="amount" min="0.01" step="0.01" required></label><label>Payment method<select name="payment_method"><option value="cash">Cash</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank / Card</option></select></label><label>Note<input name="note" placeholder="Due collection note"></label><button class="btn primary">Record payment →</button></form></section></div>
  <section class="panel inventory-table-panel sales-history"><div class="panel-head"><div><h3>Recent customer collections</h3><p>Latest 30 due payments</p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>CUSTOMER</th><th>PHONE</th><th>AMOUNT</th><th>METHOD</th><th>NOTE</th><th>RECEIVED BY</th><?php if (is_admin()): ?><th></th><?php endif; ?></tr></thead><tbody><?php if(!$receiptRows): ?><tr><td colspan="7" class="no-results">No customer payments recorded yet.</td></tr><?php else: foreach($receiptRows as $r): ?><tr><td><?= h(date('d M Y, h:i A',utc_ts($r['created_at']))) ?></td><td><?= h($r['customer_name']) ?></td><td><?= h($r['customer_phone'] ?: '—') ?></td><td>৳<?= number_format((float)$r['amount'],2) ?></td><td><?= h(strtoupper($r['payment_method'])) ?></td><td><?= h($r['note']) ?></td><td><?= h($r['username'] ?? '—') ?></td><?php if (is_admin()): ?><td><?= delete_form('delete_customer_receipt', ['receipt_id' => $r['id']], 'Delete this collection of ৳' . number_format((float)$r['amount'], 2) . ' from ' . $r['customer_name'] . '? The amount goes back onto their due. Type the reason:') ?></td><?php endif; ?></tr><?php endforeach; endif; ?></tbody></table></div></section>
<?php elseif ($page === 'expenses'): ?>
  <?php
    $expenseRows = $pdo->query('SELECT e.*,u.username FROM expenses e LEFT JOIN users u ON u.id=e.user_id ORDER BY e.expense_date DESC,e.id DESC LIMIT 100')->fetchAll();
    $todayExpenses = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=localdate('now')")->fetchColumn();
    $monthExpenses = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE substr(expense_date,1,7)=substr(localdate('now'),1,7)")->fetchColumn();
    $canManageExpenses = can_action('delete_expense');
    $editExpense = null;
    if ($canManageExpenses && isset($_GET['edit'])) { $q = $pdo->prepare('SELECT * FROM expenses WHERE id=?'); $q->execute([(int)$_GET['edit']]); $editExpense = $q->fetch() ?: null; }
    $ex = $editExpense ?? ['category' => 'Other', 'description' => '', 'amount' => '', 'payment_method' => 'cash', 'expense_date' => date('Y-m-d'), 'note' => ''];
    $categoryOptions = EXPENSE_CATEGORIES;
    if (!in_array($ex['category'], $categoryOptions, true)) $categoryOptions[] = $ex['category'];
    $deletedRows = $canManageExpenses ? $pdo->query('SELECT d.*,u.username FROM deleted_expenses d LEFT JOIN users u ON u.id=d.deleted_by ORDER BY d.id DESC LIMIT 20')->fetchAll() : [];
  ?>
  <div class="page-heading"><div><div class="eyebrow">OPERATING COSTS · PHASE 8</div><h1>Expense Management</h1><p>Record and review your grocery shop's day-to-day operating expenses.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
  <div class="inventory-stats"><div class="metric-card"><div class="metric-top"><span>Today's expenses</span><span class="metric-icon peach">৳</span></div><strong>৳<?= number_format($todayExpenses,2) ?></strong><small>Recorded today</small></div><div class="metric-card"><div class="metric-top"><span>This month's expenses</span><span class="metric-icon lavender">৳</span></div><strong>৳<?= number_format($monthExpenses,2) ?></strong><small>Current calendar month</small></div><div class="metric-card"><div class="metric-top"><span>Expense entries</span><span class="metric-icon sky">▤</span></div><strong><?= (int)$pdo->query('SELECT COUNT(*) FROM expenses')->fetchColumn() ?></strong><small>All recorded expenses</small></div></div>
  <div class="products-layout"><section class="panel product-form-panel" id="expense-form"><div class="panel-head"><div><h3><?= $editExpense ? 'Edit expense #' . (int)$editExpense['id'] : 'Record an expense' ?></h3><p><?= $editExpense ? 'Changes are recorded in the activity log.' : 'Expenses reduce net profit but do not directly change inventory.' ?></p></div><span class="panel-icon"><?= $editExpense ? '✎' : '＋' ?></span></div>
    <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="<?= $editExpense ? 'update_expense' : 'save_expense' ?>"><?php if ($editExpense): ?><input type="hidden" name="expense_id" value="<?= (int)$editExpense['id'] ?>"><?php endif; ?>
      <label>Category *<select name="category" required><?php foreach ($categoryOptions as $cat): ?><option <?= $ex['category'] === $cat ? 'selected' : '' ?>><?= h($cat) ?></option><?php endforeach; ?></select></label>
      <label>Amount (৳) *<input type="number" name="amount" min="0.01" step="0.01" required value="<?= h($ex['amount']) ?>"></label>
      <label class="span-2">Description *<input name="description" required placeholder="e.g. December shop rent" value="<?= h($ex['description']) ?>"></label>
      <label>Paid with<select name="payment_method"><?php foreach (EXPENSE_METHODS as $k => $v): ?><option value="<?= $k ?>" <?= $ex['payment_method'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
      <label>Date<input type="date" name="expense_date" value="<?= h($ex['expense_date']) ?>" max="<?= date('Y-m-d') ?>" required></label>
      <label class="span-2">Note<input name="note" placeholder="Optional details" value="<?= h($ex['note']) ?>"></label>
      <p class="span-2 field-help">Choose <b>Cash</b> only when the money came out of the shop's cash drawer. If the owner paid from their own pocket (for example shop set-up costs), choose <b>Paid by owner</b>: it still counts as an expense but does not affect the daily cash count.</p>
      <div class="span-2 form-end"><?php if ($editExpense): ?><a class="btn secondary" href="?page=expenses">Cancel</a> <?php endif; ?><button class="btn primary"><?= $editExpense ? 'Save changes →' : 'Save expense →' ?></button></div></form></section>
  <section class="panel categories-panel"><div class="panel-head"><div><h3>Expense overview</h3><p>Quick breakdown by category this month.</p></div><span class="panel-icon">▥</span></div><?php $break=$pdo->query("SELECT category,SUM(amount) amount FROM expenses WHERE substr(expense_date,1,7)=substr(localdate('now'),1,7) GROUP BY category ORDER BY amount DESC")->fetchAll(); if(!$break): ?><p class="muted small">No expenses recorded this month.</p><?php else: foreach($break as $b): ?><div class="expense-break-row"><span><?= h($b['category']) ?></span><b>৳<?= number_format((float)$b['amount'],2) ?></b></div><?php endforeach; endif; ?></section></div>
  <section class="panel inventory-table-panel sales-history"><div class="panel-head"><div><h3>Expense history</h3><p>Latest 100 expense entries<?= $canManageExpenses ? ' · an administrator can edit or delete an entry; every change is logged' : ' · ask an administrator to correct a wrong entry' ?></p></div></div>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>CATEGORY</th><th>DESCRIPTION</th><th>AMOUNT</th><th>PAID WITH</th><th>NOTE</th><th>BY</th><?php if ($canManageExpenses): ?><th></th><?php endif; ?></tr></thead><tbody>
    <?php if (!$expenseRows): ?><tr><td colspan="8" class="no-results">No expenses recorded yet.</td></tr><?php else: foreach ($expenseRows as $e): ?><tr class="<?= $editExpense && (int)$editExpense['id'] === (int)$e['id'] ? 'editing-row' : '' ?>"><td><?= h($e['expense_date']) ?></td><td><?= h($e['category']) ?></td><td><b><?= h($e['description']) ?></b></td><td>৳<?= number_format((float)$e['amount'],2) ?></td><td><?= h(EXPENSE_METHODS[$e['payment_method']] ?? strtoupper($e['payment_method'])) ?></td><td><?= h($e['note']) ?></td><td><?= h($e['username'] ?? '—') ?></td>
      <?php if ($canManageExpenses): ?><td><div class="row-actions"><a href="?page=expenses&edit=<?= (int)$e['id'] ?>#expense-form">Edit</a><form method="post" onsubmit="const r=prompt('Why are you deleting &quot;<?= h(addslashes($e['description'])) ?>&quot; (৳<?= number_format((float)$e['amount'],2) ?>)?'); if(!r||!r.trim()) return false; this.reason.value=r.trim(); return true;"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="delete_expense"><input type="hidden" name="expense_id" value="<?= (int)$e['id'] ?>"><input type="hidden" name="reason" value=""><button>Delete</button></form></div></td><?php endif; ?></tr><?php endforeach; endif; ?>
    </tbody></table></div></section>
  <?php if ($deletedRows): ?><section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Deleted expenses</h3><p>Latest 20 deletions, kept for the record. They no longer count in reports or cash closing.</p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>DELETED</th><th>BY</th><th>REASON</th><th>EXPENSE DATE</th><th>DESCRIPTION</th><th>AMOUNT</th><th>PAID WITH</th></tr></thead><tbody>
  <?php foreach ($deletedRows as $d): ?><tr><td><?= h(fmt_dt($d['deleted_at'])) ?></td><td><?= h($d['username'] ?? '—') ?></td><td class="wrap"><?= h($d['reason']) ?></td><td><?= h($d['expense_date']) ?></td><td><?= h($d['description']) ?></td><td>৳<?= number_format((float)$d['amount'],2) ?></td><td><?= h(EXPENSE_METHODS[$d['payment_method']] ?? $d['payment_method']) ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>
<?php elseif ($page === 'reports'): ?>
  <?php
    $from=(string)($_GET['from'] ?? date('Y-m-01')); $to=(string)($_GET['to'] ?? date('Y-m-d'));
    if(!valid_date($from)) $from=date('Y-m-01');
    if(!valid_date($to)) $to=date('Y-m-d');
    $period=[$from,$to];
    $revenue=sum_of($pdo,"SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $cogs=sum_of($pdo,"SELECT COALESCE(SUM(si.net_qty*si.unit_cost),0) FROM v_sale_lines si JOIN sales sa ON sa.id=si.sale_id WHERE localdate(sa.created_at) BETWEEN ? AND ?",$period);
    $expenseTotal=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?",$period);
    $gross=$revenue-$cogs; $net=$gross-$expenseTotal;
    $salesCollected=sum_of($pdo,"SELECT COALESCE(SUM(COALESCE(initial_paid,paid)),0) FROM sales WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $salesDue=sum_of($pdo,"SELECT COALESCE(SUM(due),0) FROM sales WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $purchasePaid=sum_of($pdo,"SELECT COALESCE(SUM(paid),0) FROM purchases WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $purchaseDue=sum_of($pdo,"SELECT COALESCE(SUM(due),0) FROM purchases WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $dueCollections=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM customer_receipts WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $supplierPaid=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $salesRefunds=sum_of($pdo,"SELECT COALESCE(SUM(COALESCE(refund_amount,total)),0) FROM sales_returns WHERE localdate(created_at) BETWEEN ? AND ?",$period);
    $supplierRefunds=sum_of($pdo,"SELECT COALESCE(SUM(refund_amount),0) FROM purchase_returns WHERE refund_method<>'supplier_credit' AND localdate(created_at) BETWEEN ? AND ?",$period);
    $ownerIn=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='in' AND movement_date BETWEEN ? AND ?",$period);
    $ownerOut=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='out' AND movement_date BETWEEN ? AND ?",$period);
    $cashIn=$salesCollected+$dueCollections+$supplierRefunds+$ownerIn;
    $ownerPaidExpenses=sum_of($pdo,"SELECT COALESCE(SUM(amount),0) FROM expenses WHERE payment_method='owner' AND expense_date BETWEEN ? AND ?",$period);
    $shopPaidExpenses=$expenseTotal-$ownerPaidExpenses;
    $cashOut=$supplierPaid+$shopPaidExpenses+$salesRefunds+$ownerOut;
  ?>
  <div class="page-heading"><div><div class="eyebrow">BUSINESS INTELLIGENCE · PHASE 5</div><h1>Financial Reports</h1><p>Profit & loss, cashbook and operating performance for your selected period.</p></div><button class="btn secondary no-print" onclick="window.print()">Print / Save PDF ⎙</button></div>
  <section class="panel report-filter no-print"><form method="get" class="report-filter-form"><input type="hidden" name="page" value="reports"><label>From<input type="date" name="from" value="<?= h($from) ?>"></label><label>To<input type="date" name="to" value="<?= h($to) ?>"></label><button class="btn primary">Apply period</button><a class="btn secondary" href="?action=export_report&type=summary&from=<?= h($from) ?>&to=<?= h($to) ?>">Export summary CSV</a><a class="btn secondary" href="?action=export_report&type=sales&from=<?= h($from) ?>&to=<?= h($to) ?>">Sales CSV</a><a class="btn secondary" href="?action=export_report&type=expenses&from=<?= h($from) ?>&to=<?= h($to) ?>">Expenses CSV</a></form></section>
  <div class="inventory-stats"><div class="metric-card"><div class="metric-top"><span>Net sales revenue</span><span class="metric-icon mint">৳</span></div><strong>৳<?= number_format($revenue,2) ?></strong><small>After invoice discounts</small></div><div class="metric-card"><div class="metric-top"><span>Cost of goods sold</span><span class="metric-icon sky">▣</span></div><strong>৳<?= number_format($cogs,2) ?></strong><small>Sale-time average costs, net of customer returns</small></div><div class="metric-card"><div class="metric-top"><span>Gross profit</span><span class="metric-icon lavender">↗</span></div><strong>৳<?= number_format($gross,2) ?></strong><small>Revenue minus COGS</small></div></div>
  <div class="products-layout"><section class="panel product-form-panel"><div class="panel-head"><div><h3>Profit & loss statement</h3><p><?= h($from) ?> to <?= h($to) ?></p></div><span class="panel-icon">৳</span></div><div class="pnl-rows"><div><span>Net sales revenue</span><b>৳<?= number_format($revenue,2) ?></b></div><div><span>Less: Cost of goods sold</span><b>− ৳<?= number_format($cogs,2) ?></b></div><div class="pnl-subtotal"><span>Gross profit</span><b>৳<?= number_format($gross,2) ?></b></div><div><span>Less: Operating expenses</span><b>− ৳<?= number_format($expenseTotal,2) ?></b></div><div class="pnl-net"><span>Net operating profit</span><b>৳<?= number_format($net,2) ?></b></div></div><p class="report-note">This is an operating estimate based on saved sale-time unit costs and recorded expenses. It excludes taxes, owner drawings, depreciation and unrecorded costs. Revenue and cost of goods are both reduced by customer returns.</p></section>
  <section class="panel categories-panel"><div class="panel-head"><div><h3>Cashbook summary</h3><p>All payment methods (cash, bKash, Nagad, bank) received and paid in this period.</p></div><span class="panel-icon">⇄</span></div><div class="cashbook-row inflow"><span>Sales payments received</span><b>৳<?= number_format($salesCollected,2) ?></b></div><div class="cashbook-row inflow"><span>Customer due collections</span><b>৳<?= number_format($dueCollections,2) ?></b></div><div class="cashbook-row inflow"><span>Supplier refunds received</span><b>৳<?= number_format($supplierRefunds,2) ?></b></div><div class="cashbook-row inflow"><span>Owner / bank / float cash in</span><b>৳<?= number_format($ownerIn,2) ?></b></div><div class="cashbook-row outflow"><span>Supplier payments</span><b>৳<?= number_format($supplierPaid,2) ?></b></div><div class="cashbook-row outflow"><span>Operating expenses paid by the shop</span><b>৳<?= number_format($shopPaidExpenses,2) ?></b></div><?php if ($ownerPaidExpenses > 0): ?><div class="cashbook-row"><span>Expenses paid by the owner personally (not shop money, not counted here)</span><b>৳<?= number_format($ownerPaidExpenses,2) ?></b></div><?php endif; ?><div class="cashbook-row outflow"><span>Customer refunds (returns)</span><b>৳<?= number_format($salesRefunds,2) ?></b></div><div class="cashbook-row outflow"><span>Owner drawings / bank deposits / float out</span><b>৳<?= number_format($ownerOut,2) ?></b></div><div class="cashbook-net"><span>Net cash movement</span><b>৳<?= number_format($cashIn-$cashOut,2) ?></b></div></section></div>
  <section class="panel inventory-table-panel sales-history"><div class="panel-head"><div><h3>Financial position snapshot</h3><p>Balances as of <?= h($to) ?> (current outstanding totals are shown)</p></div></div><div class="financial-snapshot"><div><span>Customer receivables</span><b>৳<?= number_format((float)$pdo->query('SELECT COALESCE(SUM(due),0) FROM sales')->fetchColumn(),2) ?></b></div><div><span>Supplier payables</span><b>৳<?= number_format((float)$pdo->query('SELECT COALESCE(SUM(due),0) FROM purchases')->fetchColumn(),2) ?></b></div><div><span>Recorded expenses in period</span><b>৳<?= number_format($expenseTotal,2) ?></b></div><div><span>Sales outstanding from selected-period invoices</span><b>৳<?= number_format($salesDue,2) ?></b></div><div><span>Purchase outstanding from selected-period invoices</span><b>৳<?= number_format($purchaseDue,2) ?></b></div></div></section>
<?php elseif ($page === 'inventory'): ?>
<?php
$inv=$pdo->query("SELECT * FROM products WHERE active=1 ORDER BY name")->fetchAll();
$low=$pdo->query("SELECT * FROM products WHERE active=1 AND min_stock>0 AND stock_qty<=min_stock ORDER BY stock_qty")->fetchAll();
$batch=$pdo->query("SELECT b.*,p.name product_name,p.unit FROM product_batches b JOIN products p ON p.id=b.product_id WHERE b.quantity_remaining>0 ORDER BY CASE WHEN b.expiry_date IS NULL THEN 1 ELSE 0 END, b.expiry_date, b.id LIMIT 200")->fetchAll();
$soon=$pdo->query("SELECT COUNT(*) FROM product_batches WHERE quantity_remaining>0 AND expiry_date IS NOT NULL AND date(expiry_date)<=date(localdate('now'),'+30 day')")->fetchColumn();
$expired=$pdo->query("SELECT COUNT(*) FROM product_batches WHERE quantity_remaining>0 AND expiry_date IS NOT NULL AND date(expiry_date)<localdate('now')")->fetchColumn();
$value=(float)$pdo->query("SELECT COALESCE(SUM(stock_qty*purchase_price),0) FROM products WHERE active=1")->fetchColumn();
$mov=$pdo->query("SELECT m.*,p.name product_name,p.unit,u.username FROM stock_movements m JOIN products p ON p.id=m.product_id LEFT JOIN users u ON u.id=m.user_id ORDER BY m.id DESC LIMIT 60")->fetchAll();
?>
<div class="page-heading"><div><div class="eyebrow">ADVANCED INVENTORY · PHASE 6</div><h1>Inventory Control & Valuation</h1><p>Stock valuation, manual adjustments, batch records and expiry alerts.</p></div></div>
<div class="inventory-stats"><div class="metric-card"><span>Inventory value</span><strong>৳<?= number_format($value,2) ?></strong><small>Stock × weighted-average purchase cost</small></div><div class="metric-card"><span>Low stock</span><strong><?= count($low) ?></strong><small>At or below reorder level</small></div><div class="metric-card"><span>Expiring within 30 days</span><strong><?= (int)$soon ?></strong><small>Tracked batches</small></div><div class="metric-card"><span>Expired batches</span><strong><?= (int)$expired ?></strong><small>Require review</small></div></div>
<div class="products-layout"><section class="panel product-form-panel"><div class="panel-head"><div><h3>Manual stock adjustment</h3><p>Record stock count differences, damage or wastage.</p></div></div><form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="stock_adjustment"><label class="span-2">Product<select name="product_id" required><option value="">Select product</option><?php foreach($inv as $p): ?><option value="<?= (int)$p['id'] ?>"><?= h($p['name']) ?> · <?= h($p['stock_qty']) ?> <?= h($p['unit']) ?></option><?php endforeach; ?></select></label><label>Direction<select name="direction"><option value="add">Add stock</option><option value="remove">Remove stock</option></select></label><label>Quantity<input type="number" name="quantity" min="0.001" step="0.001" required></label><label>Expiry date (optional)<input type="date" name="expiry_date"></label><label>Reason<input name="reason" required placeholder="Damaged / stock count"></label><div class="span-2 form-end"><button class="btn primary">Save adjustment →</button></div></form></section><section class="panel categories-panel"><h3>Low-stock alerts</h3><?php if(!$low): ?><p class="muted small">No low-stock alerts.</p><?php else: foreach($low as $p): ?><div class="expense-break-row"><span><?= h($p['name']) ?> · <?= h($p['stock_qty']) ?> <?= h($p['unit']) ?></span><b>Min <?= h($p['min_stock']) ?></b></div><?php endforeach; endif; ?><h3>Expiry alerts</h3><?php foreach($batch as $b): if($b['expiry_date'] && $b['expiry_date']<=date('Y-m-d',strtotime('+30 days'))): ?><div class="expense-break-row"><span><?= h($b['product_name']) ?> · <?= h($b['batch_code']) ?> · <?= h($b['expiry_date']) ?></span><b><?= h($b['quantity_remaining']) ?> <?= h($b['unit']) ?></b></div><?php endif; endforeach; ?></section></div>
<section class="panel inventory-table-panel"><h3>Batch register</h3><p class="muted small">Purchases create batches using the product's saved expiry date at purchase time. Sales, removals and supplier returns reduce the earliest-expiring batch first (FEFO). Stock entered before Phase 6 may have no batch.</p><div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>BATCH</th><th>EXPIRY</th><th>RECEIVED</th><th>REMAINING</th><th>COST</th></tr></thead><tbody><?php foreach($batch as $b): ?><tr><td><?= h($b['product_name']) ?></td><td><?= h($b['batch_code']) ?></td><td><?= h($b['expiry_date']?:'Not set') ?></td><td><?= h(qty_fmt((float)$b['quantity_in'])) ?></td><td><?= h(qty_fmt((float)$b['quantity_remaining'])) ?> <?= h($b['unit']) ?></td><td>৳<?= number_format((float)$b['unit_cost'],2) ?></td></tr><?php endforeach; ?><?php if(!$batch): ?><tr><td colspan="6" class="no-results">No batch records yet. New purchases will create them.</td></tr><?php endif; ?></tbody></table></div></section>
<section class="panel inventory-table-panel"><h3>Stock movement history</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>PRODUCT</th><th>TYPE</th><th>QTY</th><th>COST</th><th>NOTE</th><th>BY</th><th></th></tr></thead><tbody><?php foreach($mov as $m): ?><tr><td><?= h(fmt_dt($m['created_at'])) ?></td><td><?= h($m['product_name']) ?></td><td><?= h($m['movement_type']) ?></td><td><?= h(qty_fmt((float)$m['quantity'])) ?> <?= h($m['unit']) ?></td><td>৳<?= number_format((float)$m['unit_cost'],2) ?></td><td><?= h($m['note']) ?></td><td><?= h($m['username'] ?? '—') ?></td><td><?= is_admin() && $m['reference_type'] === 'adjustment' ? delete_form('delete_stock_adjustment', ['movement_id' => $m['id']], 'Delete this stock adjustment (' . $m['product_name'] . ' ' . qty_fmt((float)$m['quantity']) . ' ' . $m['unit'] . ')? Stock is put back. Type the reason:') : '' ?></td></tr><?php endforeach; ?><?php if(!$mov): ?><tr><td colspan="8" class="no-results">No stock movement records yet.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($page === 'returns'): ?>
<?php
$canSalesReturn = can_action('sales_return'); $canPurchaseReturn = can_action('purchase_return');
$pi = $canPurchaseReturn ? array_filter($pdo->query("SELECT pi.id item_id,pi.purchase_id,pi.product_name,pi.unit,pi.unit_cost,p.purchase_no,p.supplier_name,p.due,
    pi.quantity-COALESCE((SELECT SUM(r.quantity) FROM purchase_return_items r WHERE r.purchase_item_id=pi.id),0) returnable
    FROM purchase_items pi JOIN purchases p ON p.id=pi.purchase_id WHERE pi.product_id IS NOT NULL ORDER BY pi.id DESC LIMIT 200")->fetchAll(), fn($r) => (float)$r['returnable'] > EPS) : [];
$si = $canSalesReturn ? array_filter($pdo->query("SELECT si.id item_id,si.sale_id,si.product_name,si.unit,si.unit_price,s.invoice_no,s.customer_name,s.created_at,
    si.quantity-COALESCE((SELECT SUM(r.quantity) FROM sales_return_items r WHERE r.sale_item_id=si.id),0) returnable
    FROM sale_items si JOIN sales s ON s.id=si.sale_id ORDER BY si.id DESC LIMIT 300")->fetchAll(), fn($r) => (float)$r['returnable'] > EPS) : [];
$history = array_merge(
    array_map(fn($r) => $r + ['kind' => 'Supplier return'], $pdo->query("SELECT r.id,'purchase' rtype,r.return_no,r.total,r.due_credit,r.refund_amount,r.refund_method,r.created_at,p.purchase_no original,p.supplier_name party,u.username FROM purchase_returns r JOIN purchases p ON p.id=r.purchase_id LEFT JOIN users u ON u.id=r.user_id ORDER BY r.id DESC LIMIT 40")->fetchAll()),
    array_map(fn($r) => $r + ['kind' => 'Customer return'], $pdo->query("SELECT r.id,'sales' rtype,r.return_no,r.total,r.due_credit,r.refund_amount,r.refund_method,r.created_at,s.invoice_no original,s.customer_name party,u.username FROM sales_returns r JOIN sales s ON s.id=r.sale_id LEFT JOIN users u ON u.id=r.user_id ORDER BY r.id DESC LIMIT 40")->fetchAll())
);
usort($history, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
?>
<div class="page-heading"><div><div class="eyebrow">RETURNS · PHASE 8</div><h1>Purchase & Sales Returns</h1><p>Returns first cancel any unpaid balance on the original bill; only the remainder is refunded.</p></div></div>
<div class="products-layout">
<?php if ($canPurchaseReturn): ?>
<section class="panel product-form-panel"><h3>Return to supplier</h3><p class="muted small">Stock, weighted-average cost and the supplier's unpaid bill are adjusted automatically.</p>
<form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="purchase_return">
<label class="span-2">Purchase line<select name="purchase_item_id" id="pri" required><option value="">Select purchase item</option><?php foreach($pi as $i): ?><option value="<?= (int)$i['item_id'] ?>" data-purchase="<?= (int)$i['purchase_id'] ?>"><?= h($i['purchase_no'].' · '.$i['product_name'].' · '.$i['supplier_name'].' · returnable '.qty_fmt((float)$i['returnable']).' '.$i['unit'].' @ ৳'.number_format((float)$i['unit_cost'],2).((float)$i['due']>0?' · bill due ৳'.number_format((float)$i['due'],2):'')) ?></option><?php endforeach; ?></select><input type="hidden" name="purchase_id" id="prid"></label>
<label>Quantity<input type="number" name="quantity" min="0.001" step="0.001" required></label>
<label>Any amount beyond the unpaid bill<select name="refund_method"><option value="supplier_credit">Supplier owes us (credit)</option><?php foreach(PAYMENT_METHODS as $k=>$v): ?><option value="<?= $k ?>">Refunded now by <?= h($v) ?></option><?php endforeach; ?></select></label>
<label class="span-2">Reason<input name="note" placeholder="Damaged, expired, wrong item…"></label>
<div class="span-2 form-end"><button class="btn primary" onclick="return confirm('Save this supplier return? Stock will be reduced.')">Save supplier return</button></div></form></section>
<?php endif; ?>
<?php if ($canSalesReturn): ?>
<section class="panel categories-panel"><h3>Customer sales return</h3><p class="muted small">The invoice discount is shared across its lines, so the refund matches what the customer actually paid.</p>
<form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="sales_return">
<label class="span-2">Sold line<select name="sale_item_id" id="sri" required><option value="">Select sale item</option><?php foreach($si as $i): ?><option value="<?= (int)$i['item_id'] ?>" data-sale="<?= (int)$i['sale_id'] ?>"><?= h($i['invoice_no'].' · '.fmt_dt($i['created_at'],'d M').' · '.$i['product_name'].' · '.$i['customer_name'].' · returnable '.qty_fmt((float)$i['returnable']).' '.$i['unit']) ?></option><?php endforeach; ?></select><input type="hidden" name="sale_id" id="srid"></label>
<label>Quantity<input type="number" name="quantity" min="0.001" step="0.001" required></label>
<label>Refund method<select name="refund_method"><?php foreach(PAYMENT_METHODS as $k=>$v): ?><option value="<?= $k ?>"><?= h($v) ?></option><?php endforeach; ?></select></label>
<label class="span-2">Reason<input name="note" placeholder="Reason for return"></label>
<div class="span-2 form-end"><button class="btn primary" onclick="return confirm('Save this customer return? Stock will be increased.')">Save customer return</button></div></form></section>
<?php endif; ?>
</div>
<section class="panel inventory-table-panel"><h3>Return history</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>TYPE</th><th>RETURN NO.</th><th>ORIGINAL</th><th>PARTY</th><th>VALUE</th><th>BILL DUE REDUCED</th><th>REFUND / CREDIT</th><th>BY</th><?php if (is_admin()): ?><th></th><?php endif; ?></tr></thead><tbody>
<?php foreach($history as $r): $legacy = $r['refund_amount'] === null; ?><tr><td><?= h(fmt_dt($r['created_at'])) ?></td><td><?= h($r['kind']) ?></td><td><b><?= h($r['return_no']) ?></b></td><td><?= h($r['original']) ?></td><td><?= h($r['party']) ?></td><td>৳<?= number_format((float)$r['total'],2) ?></td>
<td><?= $legacy ? '<small>before Phase 8</small>' : '৳'.number_format((float)$r['due_credit'],2) ?></td>
<td><?php if ($legacy): ?><small><?= h(strtoupper((string)$r['refund_method'])) ?></small><?php elseif ((float)$r['refund_amount'] > 0): ?>৳<?= number_format((float)$r['refund_amount'],2) ?> <small><?= h($r['refund_method']==='supplier_credit' ? 'supplier credit' : (PAYMENT_METHODS[$r['refund_method']] ?? $r['refund_method'])) ?></small><?php else: ?>—<?php endif; ?></td><td><?= h($r['username'] ?? '—') ?></td><?php if (is_admin()): ?><td><?= $legacy ? '<small>—</small>' : delete_form($r['rtype'] === 'sales' ? 'delete_sales_return' : 'delete_purchase_return', ['return_id' => $r['id']], 'Delete return ' . $r['return_no'] . '? Stock and the original bill go back to how they were before the return. Type the reason:') ?></td><?php endif; ?></tr><?php endforeach; ?>
<?php if(!$history): ?><tr><td colspan="10" class="no-results">No returns recorded yet.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($page === 'analytics'): ?>
<?php
$from=$_GET['from']??date('Y-m-01');$to=$_GET['to']??date('Y-m-d');
if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from))$from=date('Y-m-01');if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to))$to=date('Y-m-d');
$q=$pdo->prepare("SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at) BETWEEN ? AND ?");$q->execute([$from,$to]);$revenue=(float)$q->fetchColumn();
$q=$pdo->prepare("SELECT si.product_name,SUM(si.net_qty) qty,SUM(si.net_qty*si.unit_price) revenue,SUM(si.net_qty*si.unit_cost) cost FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE localdate(s.created_at) BETWEEN ? AND ? GROUP BY si.product_name ORDER BY qty DESC LIMIT 10");$q->execute([$from,$to]);$best=$q->fetchAll();
$q=$pdo->prepare("SELECT COALESCE(c.name,'Uncategorized') category,SUM(si.net_qty*si.unit_price) revenue FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id LEFT JOIN categories c ON c.id=p.category_id WHERE localdate(s.created_at) BETWEEN ? AND ? GROUP BY category ORDER BY revenue DESC");$q->execute([$from,$to]);$cats=$q->fetchAll();
$q=$pdo->prepare("SELECT si.product_name,SUM(si.net_qty*(si.unit_price-si.unit_cost)) profit FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE localdate(s.created_at) BETWEEN ? AND ? GROUP BY si.product_name ORDER BY profit DESC LIMIT 10");$q->execute([$from,$to]);$profits=$q->fetchAll();
$slow=$pdo->query("SELECT p.name,p.stock_qty,p.unit,COALESCE((SELECT SUM(si.net_qty) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE si.product_id=p.id AND localdate(s.created_at)>=date(localdate('now'),'-60 day')),0) sold FROM products p WHERE p.active=1 ORDER BY sold ASC,p.stock_qty DESC LIMIT 10")->fetchAll();
?>
<div class="page-heading"><div><div class="eyebrow">BUSINESS INTELLIGENCE · PHASE 6</div><h1>Business Analytics</h1><p>Best sellers, product margins, category revenue and slow-moving stock. Figures are net of customer returns and before invoice discounts.</p></div></div>
<section class="panel report-filter"><form method="get" class="report-filter-form"><input type="hidden" name="page" value="analytics"><label>From<input type="date" name="from" value="<?= h($from) ?>"></label><label>To<input type="date" name="to" value="<?= h($to) ?>"></label><button class="btn primary">Apply period</button></form></section>
<div class="products-layout"><section class="panel product-form-panel"><h3>Best-selling products</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>QTY</th><th>REVENUE</th><th>EST. GROSS PROFIT</th></tr></thead><tbody><?php foreach($best as $r): ?><tr><td><?= h($r['product_name']) ?></td><td><?= number_format((float)$r['qty'],3) ?></td><td>৳<?= number_format((float)$r['revenue'],2) ?></td><td>৳<?= number_format((float)$r['revenue']-$r['cost'],2) ?></td></tr><?php endforeach; ?><?php if(!$best): ?><tr><td colspan="4" class="no-results">No sales in this period.</td></tr><?php endif; ?></tbody></table></div></section><section class="panel categories-panel"><h3>Category revenue</h3><?php foreach($cats as $r): ?><div class="expense-break-row"><span><?= h($r['category']) ?></span><b>৳<?= number_format((float)$r['revenue'],2) ?></b></div><?php endforeach; ?><h3>Most profitable</h3><?php foreach($profits as $r): ?><div class="expense-break-row"><span><?= h($r['product_name']) ?></span><b>৳<?= number_format((float)$r['profit'],2) ?></b></div><?php endforeach; ?></section></div>
<section class="panel inventory-table-panel"><h3>Category sales chart</h3><p class="muted small">Relative revenue for the selected period.</p><?php $maxCategoryRevenue=max(array_map(fn($x)=>(float)$x['revenue'],$cats?:[['revenue'=>1]])); foreach($cats as $cr): ?><div class="chart-row"><span><?= h($cr['category']) ?></span><div class="chart-track"><i style="width:<?= $maxCategoryRevenue>0?max(2,((float)$cr['revenue']/$maxCategoryRevenue)*100):0 ?>%"></i></div><b>৳<?= number_format((float)$cr['revenue'],2) ?></b></div><?php endforeach; ?></section>
<section class="panel inventory-table-panel"><h3>Slow-moving stock · last 60 days</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>STOCK</th><th>QTY SOLD</th></tr></thead><tbody><?php foreach($slow as $r): ?><tr><td><?= h($r['name']) ?></td><td><?= h($r['stock_qty']) ?> <?= h($r['unit']) ?></td><td><?= h($r['sold']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php elseif ($page === 'backups'): ?>
<?php
$files = glob(BACKUP_DIR . '/*.sqlite') ?: [];
usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
$lastManual = last_backup($pdo, 'manual'); $lastAuto = last_backup($pdo, 'automatic');
$manualAge = $lastManual ? (int)floor((time() - utc_ts($lastManual['created_at'])) / 86400) : null;
$typeOf = fn(string $f): string => match (true) {
    str_starts_with($f, 'auto-') => 'Daily automatic', str_starts_with($f, 'manual-') => 'Manual download',
    str_starts_with($f, 'before-restore-') => 'Safety copy before restore', str_starts_with($f, 'pre-upgrade-') => 'Safety copy before upgrade', default => 'Other' };
?>
<div class="page-heading"><div><div class="eyebrow">DATA SAFETY · PHASE 8</div><h1>Backup & Recovery</h1><p>Download backups, keep a copy away from this computer, and restore safely.</p></div></div>
<div class="inventory-stats">
  <div class="metric-card"><div class="metric-top"><span>Last downloaded backup</span><span class="metric-icon <?= $manualAge === null || $manualAge > 7 ? 'peach' : 'mint' ?>">↓</span></div><strong><?= $lastManual ? h(fmt_dt($lastManual['created_at'], 'd M Y')) : 'Never' ?></strong><small><?= $manualAge === null ? 'Download one today and copy it off this computer' : ($manualAge === 0 ? 'Today' : $manualAge . ' day(s) ago') ?></small></div>
  <div class="metric-card"><div class="metric-top"><span>Last automatic snapshot</span><span class="metric-icon sky">◷</span></div><strong><?= $lastAuto ? h(fmt_dt($lastAuto['created_at'], 'd M Y')) : 'None yet' ?></strong><small>Made on the first sign-in each day · newest <?= AUTO_BACKUP_KEEP ?> kept</small></div>
  <div class="metric-card"><div class="metric-top"><span>Backup files on this computer</span><span class="metric-icon lavender">▤</span></div><strong><?= count($files) ?></strong><small><?= number_format(array_sum(array_map('filesize', $files)) / 1048576, 1) ?> MB in storage/backups</small></div>
</div>
<div class="products-layout"><section class="panel product-form-panel"><h3>Create backup</h3>
<form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="manual_backup"><button class="btn primary">Create & download backup ↓</button></form>
<ol class="steps-list"><li>Click the button above. Your browser saves a <code>.sqlite</code> file.</li><li>Copy that file to a USB drive <b>and/or</b> trusted cloud storage. A backup that stays on this computer does not protect against disk failure, theft or ransomware.</li><li>Once a month, test-restore a backup on a spare copy of the app to be sure it works.</li></ol>
<p class="report-note">Always download a backup before installing an update. Phase 8 also saves a copy automatically before it upgrades the database.</p></section>
<section class="panel categories-panel"><h3>Restore backup</h3><p class="muted small">The file is checked before anything changes. The current data is saved to storage/backups first. Everyone is signed out afterwards.</p>
<form method="post" enctype="multipart/form-data" class="form-stack" onsubmit="return confirm('Replace ALL current shop data with this backup? A safety copy of the current data will be saved first.')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="restore_backup">
<label>Backup file (.sqlite)<input type="file" name="backup_file" accept=".sqlite,.db" required></label>
<label class="check-row"><input type="checkbox" required> I understand that every sale, purchase and stock change made after this backup will be replaced.</label>
<button class="btn danger">Restore backup</button></form></section></div>
<section class="panel inventory-table-panel"><h3>Backup files on this computer</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>FILE</th><th>TYPE</th><th>DATE</th><th>SIZE</th><th></th></tr></thead><tbody>
<?php foreach ($files as $f): $bn = basename($f); ?><tr><td><b><?= h($bn) ?></b></td><td><?= h($typeOf($bn)) ?></td><td><?= h(date('d M Y, h:i A', filemtime($f))) ?></td><td><?= number_format(filesize($f) / 1024, 1) ?> KB</td><td><a class="row-actions-link" href="?action=download_backup_file&file=<?= rawurlencode($bn) ?>">Download</a></td></tr><?php endforeach; ?>
<?php if (!$files): ?><tr><td colspan="5" class="no-results">No backup files yet.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($page === 'purchases'): ?>
  <?php
    $supplierRows=$pdo->query("SELECT s.*,COALESCE((SELECT SUM(p.due) FROM purchases p WHERE p.supplier_id=s.id),0) AS balance,(SELECT COUNT(*) FROM purchases p WHERE p.supplier_id=s.id) AS purchase_count FROM suppliers s ORDER BY s.name")->fetchAll();
    $purchaseProducts=$pdo->query("SELECT id,name,sku,barcode,unit,purchase_price,stock_qty FROM products WHERE active=1 ORDER BY name COLLATE NOCASE")->fetchAll();
    $purchaseRows=$pdo->query("SELECT p.*,u.username FROM purchases p LEFT JOIN users u ON u.id=p.user_id ORDER BY p.id DESC LIMIT 30")->fetchAll();
    $supplierDue=(float)$pdo->query('SELECT COALESCE(SUM(due),0) FROM purchases')->fetchColumn();
    $purchaseTotal=(float)$pdo->query("SELECT COALESCE(SUM(subtotal),0) FROM purchases WHERE localdate(created_at)=localdate('now')")->fetchColumn();
  ?>
  <div class="page-heading"><div><div class="eyebrow">INVENTORY PROCUREMENT · PHASE 4</div><h1>Purchases & Suppliers</h1><p>Record stock purchases, supplier credit and payments with weighted-average costing.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
  <div class="inventory-stats">
    <div class="metric-card"><div class="metric-top"><span>Today's purchases</span><span class="metric-icon mint">৳</span></div><strong>৳<?= number_format($purchaseTotal,2) ?></strong><small>Purchase invoices recorded today</small></div>
    <div class="metric-card"><div class="metric-top"><span>Supplier outstanding</span><span class="metric-icon peach">৳</span></div><strong>৳<?= number_format($supplierDue,2) ?></strong><small>Total payable to suppliers</small></div>
    <div class="metric-card"><div class="metric-top"><span>Registered suppliers</span><span class="metric-icon sky">♧</span></div><strong><?= count($supplierRows) ?></strong><small>Supplier accounts</small></div>
  </div>
  <div class="products-layout purchase-layout">
    <section class="panel product-form-panel"><div class="panel-head"><div><h3>Record a purchase</h3><p>Add one or more products from a supplier. Fractional quantities are supported.</p></div><span class="panel-icon">＋</span></div>
      <?php if(!$supplierRows): ?><div class="alert">Add a supplier in the supplier form before recording a purchase.</div><?php endif; ?>
      <form method="post" id="purchaseForm" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_purchase"><input type="hidden" name="purchase_json" id="purchaseJson">
        <label class="span-2">Supplier *<select name="supplier_id" required><option value="">Select supplier</option><?php foreach($supplierRows as $sup): ?><option value="<?= (int)$sup['id'] ?>"><?= h($sup['name']) ?><?= $sup['balance']>0?' · Due ৳'.number_format((float)$sup['balance'],2):'' ?></option><?php endforeach; ?></select></label>
        <div class="span-2 purchase-picker"><label for="purchaseProduct">Add product</label><div class="picker-row"><select id="purchaseProduct"><option value="">Select product</option><?php foreach($purchaseProducts as $pr): ?><option value="<?= (int)$pr['id'] ?>" data-name="<?= h($pr['name']) ?>" data-unit="<?= h($pr['unit']) ?>" data-cost="<?= h($pr['purchase_price']) ?>" data-stock="<?= h($pr['stock_qty']) ?>"><?= h($pr['name']) ?> · current avg ৳<?= number_format((float)$pr['purchase_price'],2) ?>/<?= h($pr['unit']) ?></option><?php endforeach; ?></select><button type="button" class="btn secondary" id="addPurchaseProduct">＋ Add</button></div></div>
        <div class="span-2 purchase-cart-wrap"><table class="data-table"><thead><tr><th>PRODUCT</th><th>QTY</th><th>UNIT COST (৳)</th><th>TOTAL</th><th></th></tr></thead><tbody id="purchaseLines"><tr><td colspan="5" class="no-results">No products added to this purchase yet.</td></tr></tbody></table></div>
        <label>Amount paid (৳)<input type="number" name="paid" id="purchasePaid" min="0" step="0.01" value="0"></label>
        <label>Payment method<select name="payment_method"><option value="cash">Cash</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank / Card</option></select></label>
        <label class="span-2">Note<input name="note" placeholder="Invoice reference or purchase note"></label>
        <div class="span-2 purchase-summary"><span>Purchase total</span><b id="purchaseTotal">৳0.00</b><span>Outstanding due</span><b id="purchaseDue">৳0.00</b></div>
        <div class="span-2 form-end"><button class="btn primary" id="savePurchase" disabled>Save purchase & update stock →</button></div>
      </form>
    </section>
    <section class="panel categories-panel" id="suppliers"><div class="panel-head"><div><h3>Add supplier</h3><p>Create a supplier account for purchases and balances.</p></div><span class="panel-icon">♧</span></div>
      <form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_supplier">
        <label>Supplier / company name *<input name="name" required placeholder="e.g. Rahman Traders"></label>
        <label>Phone number<input name="phone" placeholder="01XXXXXXXXX"></label>
        <label>Address<input name="address" placeholder="Market / area"></label>
        <label>Notes<textarea name="notes" rows="2" placeholder="Optional details"></textarea></label>
        <button class="btn secondary">＋ Save supplier</button>
      </form>
      <div class="thin-line"></div><h4>Supplier accounts</h4>
      <div class="supplier-mini-list"><?php if(!$supplierRows): ?><p class="muted small">No suppliers added yet.</p><?php else: foreach($supplierRows as $sup): ?><div class="supplier-mini"><div><b><?= h($sup['name']) ?></b><small><?= h($sup['phone'] ?: 'No phone') ?> · <?= (int)$sup['purchase_count'] ?> purchases</small></div><strong class="<?= (float)$sup['balance']>0?'due-text':'paid-text' ?>">৳<?= number_format((float)$sup['balance'],2) ?></strong><?php if (is_admin()): ?><details class="inline-edit supplier-edit"><summary>Edit</summary><form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="update_supplier"><input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>"><input name="name" value="<?= h($sup['name']) ?>" required><input name="phone" value="<?= h($sup['phone']) ?>" placeholder="Phone"><input name="address" value="<?= h($sup['address']) ?>" placeholder="Address"><input name="notes" value="<?= h($sup['notes']) ?>" placeholder="Notes"><button class="btn secondary">Save supplier</button></form><?= delete_form('delete_supplier', ['supplier_id' => $sup['id']], 'Delete supplier ' . $sup['name'] . '? Only possible if it has no purchases or payments. Type the reason:', 'Delete supplier') ?></details><?php endif; ?></div><?php endforeach; endif; ?></div>
      <?php if($supplierRows && can_action('supplier_payment')): ?><form method="post" class="form-stack supplier-payment-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="supplier_payment"><h4>Pay supplier balance</h4><label>Supplier<select name="supplier_id" required><?php foreach($supplierRows as $sup): ?><option value="<?= (int)$sup['id'] ?>"><?= h($sup['name']) ?> · Due ৳<?= number_format((float)$sup['balance'],2) ?></option><?php endforeach; ?></select></label><label>Payment amount (৳)<input type="number" name="amount" min="0.01" step="0.01" required></label><label>Method<select name="payment_method"><option value="cash">Cash</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank / Card</option></select></label><label>Note<input name="note" placeholder="Optional payment note"></label><button class="btn secondary">Record supplier payment</button></form><?php endif; ?>
    </section>
  </div>
  <section class="panel inventory-table-panel sales-history"><div class="panel-head"><div><h3>Purchase history</h3><p>Latest 30 supplier invoices</p></div><span class="panel-icon">▤</span></div><div class="table-scroll"><table class="data-table"><thead><tr><th>PURCHASE NO.</th><th>DATE</th><th>SUPPLIER</th><th>TOTAL</th><th>PAID</th><th>DUE</th><th>STATUS</th><th>BY</th><?php if (is_admin()): ?><th></th><?php endif; ?></tr></thead><tbody><?php if(!$purchaseRows): ?><tr><td colspan="9" class="no-results">No purchases recorded yet.</td></tr><?php else: foreach($purchaseRows as $pr): ?><tr><td><b><?= h($pr['purchase_no']) ?></b></td><td><?= h(date('d M Y, h:i A',utc_ts($pr['created_at']))) ?></td><td><?= h($pr['supplier_name']) ?></td><td>৳<?= number_format((float)$pr['subtotal'],2) ?></td><td>৳<?= number_format((float)$pr['paid'],2) ?></td><td>৳<?= number_format((float)$pr['due'],2) ?></td><td><span class="tag <?= (float)$pr['due']>0?'warning':'green' ?>"><?= (float)$pr['due']>0?'DUE':'PAID' ?></span></td><td><?= h($pr['username'] ?? '—') ?></td><?php if (is_admin()): ?><td><div class="row-actions"><details class="inline-edit"><summary>Edit</summary><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="edit_purchase"><input type="hidden" name="purchase_id" value="<?= (int)$pr['id'] ?>"><select name="supplier_id"><?php foreach ($supplierRows as $sup): ?><option value="<?= (int)$sup['id'] ?>" <?= (int)$sup['id'] === (int)$pr['supplier_id'] ? 'selected' : '' ?>><?= h($sup['name']) ?></option><?php endforeach; ?></select><input name="note" value="<?= h($pr['note']) ?>" placeholder="Note"><button class="btn secondary">Save</button></form></details><?= delete_form('delete_purchase', ['purchase_id' => $pr['id']], 'Delete purchase ' . $pr['purchase_no'] . ' (৳' . number_format((float)$pr['subtotal'], 2) . ')? Stock, costs and payments recorded on it are reversed. Type the reason:') ?></div></td><?php endif; ?></tr><?php endforeach; endif; ?></tbody></table></div></section>
  <?php $supplierPayments = $pdo->query("SELECT sp.*,s.name supplier,p.purchase_no,u.username FROM supplier_payments sp LEFT JOIN suppliers s ON s.id=sp.supplier_id LEFT JOIN purchases p ON p.id=sp.purchase_id LEFT JOIN users u ON u.id=sp.user_id ORDER BY sp.id DESC LIMIT 30")->fetchAll(); ?>
  <section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Supplier payments</h3><p>Latest 30 payments to suppliers<?= is_admin() ? ' · deleting a payment makes that bill unpaid again' : '' ?></p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>SUPPLIER</th><th>PURCHASE</th><th>AMOUNT</th><th>METHOD</th><th>NOTE</th><th>BY</th><?php if (is_admin()): ?><th></th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($supplierPayments as $sp): ?><tr><td><?= h(fmt_dt($sp['created_at'])) ?></td><td><?= h($sp['supplier'] ?? '—') ?></td><td><?= h($sp['purchase_no'] ?? '—') ?></td><td>৳<?= number_format((float)$sp['amount'],2) ?></td><td><?= h(PAYMENT_METHODS[$sp['payment_method']] ?? $sp['payment_method']) ?></td><td><?= h($sp['note']) ?></td><td><?= h($sp['username'] ?? '—') ?></td><?php if (is_admin()): ?><td><?= delete_form('delete_supplier_payment', ['payment_id' => $sp['id']], 'Delete this payment of ৳' . number_format((float)$sp['amount'], 2) . ' to ' . ($sp['supplier'] ?? 'the supplier') . '? The bill becomes unpaid again. Type the reason:') ?></td><?php endif; ?></tr><?php endforeach; ?>
  <?php if (!$supplierPayments): ?><tr><td colspan="8" class="no-results">No supplier payments yet.</td></tr><?php endif; ?></tbody></table></div></section>
  <script>
  (()=>{const select=document.getElementById('purchaseProduct'), add=document.getElementById('addPurchaseProduct'), body=document.getElementById('purchaseLines'), paid=document.getElementById('purchasePaid'), cart=new Map();const money=n=>'৳'+Number(n||0).toFixed(2);const fmt=n=>Number(n).toFixed(3).replace(/\.?0+$/,'');
  function render(){body.innerHTML='';let total=0;if(!cart.size){body.innerHTML='<tr><td colspan="5" class="no-results">No products added to this purchase yet.</td></tr>';}cart.forEach((it,id)=>{const line=it.qty*it.cost;total+=line;const tr=document.createElement('tr');const name=document.createElement('td');name.textContent=it.name+' ('+it.unit+')';const q=document.createElement('td');const qi=document.createElement('input');qi.type='number';qi.min='0.001';qi.step='0.001';qi.value=it.qty;qi.className='mini-number';qi.addEventListener('change',()=>{let n=Number(qi.value);if(!Number.isFinite(n)||n<=0){cart.delete(id)}else it.qty=Math.round(n*1000)/1000;render()});q.append(qi);const c=document.createElement('td');const ci=document.createElement('input');ci.type='number';ci.min='0';ci.step='0.01';ci.value=it.cost;ci.className='mini-number';ci.addEventListener('change',()=>{let n=Number(ci.value);if(!Number.isFinite(n)||n<0){alert('Enter a valid cost');render();return;}it.cost=n;render()});c.append(ci);const amount=document.createElement('td');amount.textContent=money(line);const rem=document.createElement('td');const rb=document.createElement('button');rb.type='button';rb.className='cart-remove';rb.textContent='×';rb.onclick=()=>{cart.delete(id);render()};rem.append(rb);tr.append(name,q,c,amount,rem);body.append(tr)});const amountPaid=Math.max(0,Number(paid.value)||0);document.getElementById('purchaseTotal').textContent=money(total);document.getElementById('purchaseDue').textContent=money(Math.max(0,total-amountPaid));document.getElementById('purchaseJson').value=JSON.stringify([...cart.values()].map(x=>({id:x.id,qty:x.qty,cost:x.cost})));document.getElementById('savePurchase').disabled=!cart.size||amountPaid>total;}
  add.addEventListener('click',()=>{const opt=select.selectedOptions[0];if(!opt||!opt.value)return;const id=Number(opt.value);if(cart.has(id)){cart.get(id).qty=Math.round((cart.get(id).qty+1)*1000)/1000;}else cart.set(id,{id,name:opt.dataset.name,unit:opt.dataset.unit,cost:Number(opt.dataset.cost),qty:1});render()});paid.addEventListener('input',render);document.getElementById('purchaseForm').addEventListener('submit',e=>{if(!cart.size){e.preventDefault();return;}if(!confirm('Save this purchase, increase stock and recalculate weighted-average product costs?'))e.preventDefault()});render()})();
  </script>
<?php elseif ($page === 'barcode'): ?>
  <?php
    $barcodeProducts = $pdo->query("SELECT id,name,sku,barcode,unit,selling_price FROM products WHERE active=1 ORDER BY name COLLATE NOCASE")->fetchAll();
    $labelSize = array_key_exists($_GET['size'] ?? '', LABEL_SIZES) ? $_GET['size'] : ($settings['label_size'] ?? 'a4-3x8');
    if (!array_key_exists($labelSize, LABEL_SIZES)) $labelSize = 'a4-3x8';
    $ls = LABEL_SIZES[$labelSize];
    $missing = array_filter($barcodeProducts, fn($p) => trim((string)$p['barcode']) === '');
    $invalid = array_filter($barcodeProducts, fn($p) => $p['barcode'] !== '' && barcode_problem((string)$p['barcode']) !== '');
  ?>
  <div class="page-heading no-print"><div><div class="eyebrow">CHECKOUT TOOLS · PHASE 8</div><h1>Barcode Lookup & Price Labels</h1><p>Scan to look up a product, then print scannable EAN-13 / Code 128 shelf labels.</p></div></div>
  <section class="panel product-form-panel no-print"><div class="panel-head"><div><h3>Scan a product barcode</h3><p>Most USB scanners type the barcode and press Enter automatically. Click in the box first.</p></div></div><input id="barcodeLookup" class="barcode-input" autofocus placeholder="Scan or enter barcode / SKU, then press Enter" autocomplete="off"><div id="barcodeResult" class="barcode-result muted">Ready to scan.</div></section>
  <?php if ($invalid): ?><div class="alert warning no-print">⚠ <?= count($invalid) ?> product(s) have a numeric barcode with a wrong check digit: <?= h(implode(', ', array_map(fn($p) => $p['name'] . ' (' . $p['barcode'] . ')', array_slice($invalid, 0, 6)))) ?><?= count($invalid) > 6 ? '…' : '' ?>. Their labels print as Code 128 so they still scan as stored, but the number was probably typed wrong. Re-scan the product packaging and correct it on the product form.</div><?php endif; ?>
  <section class="panel inventory-table-panel no-print"><div class="panel-head"><div><h3>Print price labels</h3><p>Tick products, set copies, then print. Use “Actual size / 100%” in the print dialog.</p></div>
    <?php if ($missing && can_action('generate_barcodes')): ?><form method="post" onsubmit="return confirm('Create in-store EAN-13 barcodes (starting with 20…) for <?= count($missing) ?> product(s) without a barcode?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="generate_barcodes"><button class="btn secondary">Create barcodes for <?= count($missing) ?> product(s) without one</button></form><?php endif; ?></div>
    <div class="label-toolbar">
      <form method="get" class="inline-form"><input type="hidden" name="page" value="barcode"><label>Label stock <select name="size" onchange="this.form.submit()"><?php foreach (LABEL_SIZES as $k => $v): ?><option value="<?= $k ?>" <?= $k === $labelSize ? 'selected' : '' ?>><?= h($v['label']) ?></option><?php endforeach; ?></select></label></form>
      <input id="labelFilter" placeholder="Filter products…" autocomplete="off">
      <button type="button" class="btn secondary" id="selectAllLabels">Select all shown</button>
      <button type="button" class="btn secondary" id="clearLabels">Clear</button>
      <button type="button" class="btn primary" id="printLabels">Print selected labels ⎙</button>
    </div>
    <div class="table-scroll"><table class="data-table"><thead><tr><th></th><th>PRODUCT</th><th>BARCODE</th><th>TYPE</th><th>PRICE</th><th>COPIES</th></tr></thead><tbody id="labelRows">
    <?php foreach ($barcodeProducts as $pr): $code = (string)($pr['barcode'] ?: $pr['sku']); ?>
      <tr data-name="<?= h(mb_strtolower($pr['name'] . ' ' . $pr['sku'] . ' ' . $pr['barcode'])) ?>"><td><input type="checkbox" class="label-pick" value="<?= (int)$pr['id'] ?>" <?= barcode_printable($code) ? '' : 'disabled' ?>></td><td><b><?= h($pr['name']) ?></b><small><?= h($pr['sku']) ?></small></td>
      <td><?= h($code ?: '—') ?><?= !$pr['barcode'] && $pr['sku'] ? ' <small>(SKU)</small>' : '' ?></td><td><?= $code !== '' && barcode_printable($code) ? h(barcode_symbology($code)) : '<small>No code</small>' ?></td><td>৳<?= number_format((float)$pr['selling_price'], 2) ?></td><td><input type="number" class="mini-number label-copies" data-id="<?= (int)$pr['id'] ?>" min="1" max="200" value="1"></td></tr>
    <?php endforeach; ?>
    <?php if (!$barcodeProducts): ?><tr><td colspan="6" class="no-results">No active products.</td></tr><?php endif; ?>
    </tbody></table></div></section>
  <div id="labelTemplates" hidden>
  <?php foreach ($barcodeProducts as $pr): $code = (string)($pr['barcode'] ?: $pr['sku']); if (!barcode_printable($code)) continue; ?>
    <div class="shelf-label" data-id="<?= (int)$pr['id'] ?>"><div class="sl-name"><?= h($pr['name']) ?></div><div class="sl-code"><?= barcode_svg($code, $ls['h'] * 0.38) ?><span><?= h($code) ?></span></div><div class="sl-price">৳<?= number_format((float)$pr['selling_price'], 2) ?> <small>/ <?= h($pr['unit']) ?></small></div></div>
  <?php endforeach; ?>
  </div>
  <div id="printSheet" class="label-sheet <?= $ls['sheet'] ? 'sheet' : 'roll' ?>" style="--lw:<?= $ls['w'] ?>mm;--lh:<?= $ls['h'] ?>mm;--cols:<?= $ls['cols'] ?? 1 ?>;--gap:<?= $ls['gap'] ?? 0 ?>mm;--top:<?= $ls['top'] ?? 0 ?>mm;--side:<?= $ls['side'] ?? 0 ?>mm"></div>
  <style id="labelPageStyle">@media print{@page{<?= $ls['sheet'] ? 'size:A4;margin:0' : 'size:' . $ls['w'] . 'mm ' . $ls['h'] . 'mm;margin:0' ?>}}</style>
  <script>
  (() => {
    const products = <?= json_encode(array_map(fn($p) => ['name' => $p['name'], 'barcode' => $p['barcode'], 'sku' => $p['sku'], 'unit' => $p['unit'], 'price' => number_format((float)$p['selling_price'], 2)], $barcodeProducts), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const scan = document.getElementById('barcodeLookup'), out = document.getElementById('barcodeResult');
    const esc = v => String(v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    scan.addEventListener('keydown', e => { if (e.key !== 'Enter') return; e.preventDefault(); const v = scan.value.trim(); const p = products.find(x => x.barcode === v || x.sku.toLowerCase() === v.toLowerCase());
      out.innerHTML = p ? '<b>' + esc(p.name) + '</b> · ৳' + p.price + ' / ' + esc(p.unit) : 'No product found for <b>' + esc(v) + '</b>'; out.className = 'barcode-result ' + (p ? 'found' : 'missing'); scan.select(); });
    const rows = [...document.querySelectorAll('#labelRows tr[data-name]')];
    document.getElementById('labelFilter').addEventListener('input', e => { const q = e.target.value.toLowerCase().trim(); rows.forEach(r => r.style.display = r.dataset.name.includes(q) ? '' : 'none'); });
    document.getElementById('selectAllLabels').onclick = () => rows.forEach(r => { if (r.style.display !== 'none') { const c = r.querySelector('.label-pick'); if (!c.disabled) c.checked = true; } });
    document.getElementById('clearLabels').onclick = () => document.querySelectorAll('.label-pick').forEach(c => c.checked = false);
    document.getElementById('printLabels').onclick = () => {
      const sheet = document.getElementById('printSheet'); sheet.innerHTML = ''; let n = 0;
      const perPage = <?= $ls['sheet'] ? (int)($ls['cols'] * $ls['rows']) : 1 ?>; let pageDiv = null;
      document.querySelectorAll('.label-pick:checked').forEach(c => {
        const tpl = document.querySelector('#labelTemplates .shelf-label[data-id="' + c.value + '"]'); if (!tpl) return;
        const copies = Math.min(200, Math.max(1, parseInt(document.querySelector('.label-copies[data-id="' + c.value + '"]').value, 10) || 1));
        for (let i = 0; i < copies; i++) {
          if (n % perPage === 0) { pageDiv = document.createElement('div'); pageDiv.className = 'label-page'; sheet.appendChild(pageDiv); }
          pageDiv.appendChild(tpl.cloneNode(true)); n++;
        }
      });
      if (!n) { alert('Tick at least one product.'); return; }
      document.body.classList.add('printing-labels'); window.print();
    };
    window.addEventListener('afterprint', () => document.body.classList.remove('printing-labels'));
  })();
  </script>
<?php elseif ($page === 'pricing'): ?>
  <?php $pricingRows=$pdo->query("SELECT id,name,unit,purchase_price,selling_price,wholesale_price,stock_qty FROM products WHERE active=1 ORDER BY name")->fetchAll(); ?>
  <div class="page-heading"><div><div class="eyebrow">MARGIN & PRICE CONTROL · PHASE 7</div><h1>Pricing Advisor</h1><p>Review gross margin and model a target markup before changing shelf prices.</p></div></div>
  <section class="panel report-filter"><label>Target markup (%) <input id="targetMarkup" type="number" min="0" step="0.5" value="20" style="max-width:180px"></label><p class="report-note">Suggested price = current purchase cost × (1 + target markup). This is a planning aid, not a substitute for supplier, competitor or tax checks.</p></section>
  <section class="panel inventory-table-panel"><div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>BUY COST</th><th>CURRENT SELL</th><th>CURRENT GROSS MARGIN</th><th>SUGGESTED SELL</th><th>UPDATE</th></tr></thead><tbody><?php foreach($pricingRows as $pr): $margin=(float)$pr['selling_price']>0?((float)$pr['selling_price']-(float)$pr['purchase_price'])/(float)$pr['selling_price']*100:0; ?><tr><td><b><?= h($pr['name']) ?></b></td><td>৳<?= number_format((float)$pr['purchase_price'],2) ?></td><td>৳<?= number_format((float)$pr['selling_price'],2) ?></td><td><?= number_format($margin,1) ?>%</td><td class="suggested-price" data-cost="<?= h($pr['purchase_price']) ?>">৳<?= number_format((float)$pr['purchase_price']*1.2,2) ?></td><td><form method="post" class="inline-price-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_pricing"><input type="hidden" name="product_id" value="<?= (int)$pr['id'] ?>"><input type="number" name="selling_price" min="0" step="0.01" value="<?= h($pr['selling_price']) ?>"><button class="btn secondary">Save</button></form></td></tr><?php endforeach; ?></tbody></table></div></section>
  <script>document.getElementById('targetMarkup').addEventListener('input',e=>{const m=Math.max(0,Number(e.target.value)||0)/100;document.querySelectorAll('.suggested-price').forEach(el=>el.textContent='৳'+(Number(el.dataset.cost)*(1+m)).toFixed(2));});</script>
<?php elseif ($page === 'cashbook'): ?>
  <?php
    $cbDate = (string)($_GET['date'] ?? date('Y-m-d'));
    if (!valid_date($cbDate) || $cbDate > date('Y-m-d')) $cbDate = date('Y-m-d');
    $q = $pdo->prepare('SELECT c.*,u.username FROM cash_closings c LEFT JOIN users u ON u.id=c.closed_by WHERE closing_date=?'); $q->execute([$cbDate]); $closing = $q->fetch();
    $openingDefault = $closing ? (float)$closing['opening_cash'] : suggested_opening_cash($pdo, $cbDate);
    $live = cash_day_summary($pdo, $cbDate, $openingDefault);
    $changedSinceClose = $closing && abs($live['expected_cash'] - (float)$closing['expected_cash']) > 0.005;
    $q = $pdo->prepare('SELECT m.*,u.username FROM cash_movements m LEFT JOIN users u ON u.id=m.user_id WHERE movement_date=? ORDER BY m.id'); $q->execute([$cbDate]); $movements = $q->fetchAll();
    $q = $pdo->prepare("SELECT COALESCE(u.username,'(not recorded)') who, COUNT(*) invoices, SUM(s.total) total, SUM(CASE WHEN lower(s.payment_method)='cash' THEN COALESCE(s.initial_paid,s.paid) ELSE 0 END) cash, SUM(CASE WHEN lower(s.payment_method)<>'cash' THEN COALESCE(s.initial_paid,s.paid) ELSE 0 END) noncash, SUM(s.due) due
                        FROM sales s LEFT JOIN users u ON u.id=s.user_id WHERE localdate(s.created_at)=? GROUP BY who ORDER BY total DESC");
    $q->execute([$cbDate]); $byCashier = $q->fetchAll();
    $history = $pdo->query('SELECT c.*,u.username FROM cash_closings c LEFT JOIN users u ON u.id=c.closed_by ORDER BY closing_date DESC LIMIT 45')->fetchAll();
    $canClose = !$closing || is_admin();
    $lines = [['Opening cash in drawer', $live['opening_cash'], ''], ['Cash sales (paid at checkout)', $live['cash_sales'], '+'], ['Cash due collections', $live['due_collections'], '+'],
              ['Cash refunds from suppliers', $live['supplier_refunds'], '+'], ['Other cash in (float, owner, bank)', $live['other_cash_in'], '+'],
              ['Cash expenses', $live['expenses'], '−'], ['Cash paid to suppliers', $live['supplier_payments'], '−'], ['Cash refunds to customers', $live['sales_refunds'], '−'],
              ['Other cash out (drawings, bank deposit, float)', $live['other_cash_out'], '−']];
  ?>
  <div class="page-heading"><div><div class="eyebrow">END OF DAY CONTROL · PHASE 8</div><h1>Daily Cash Closing</h1><p>Reconcile the cash the records say should be in the drawer with the cash actually counted.</p></div>
    <form method="get" class="inline-form no-print"><input type="hidden" name="page" value="cashbook"><label>Business day <input type="date" name="date" value="<?= h($cbDate) ?>" max="<?= date('Y-m-d') ?>" onchange="this.form.submit()"></label></form></div>
  <?php if ($changedSinceClose): ?><div class="alert warning">⚠ Transactions were recorded after this day was closed. Expected cash is now <?= money($live['expected_cash']) ?> (closed at <?= money((float)$closing['expected_cash']) ?>). <?= is_admin() ? 'Re-close the day to update the record.' : 'Ask an administrator to re-close the day.' ?></div><?php endif; ?>
  <div class="products-layout">
    <section class="panel product-form-panel"><div class="panel-head"><div><h3>Cash drawer · <?= h(date('l, d M Y', strtotime($cbDate))) ?></h3><p>Only cash is counted here. bKash, Nagad and bank payments never enter the drawer.</p></div><?php if ($closing): ?><span class="tag green">CLOSED</span><?php endif; ?></div>
      <div class="pnl-rows cash-lines"><?php foreach ($lines as [$label, $value, $sign]): ?><div><span><?= $sign ? '<i>' . $sign . '</i> ' : '' ?><?= h($label) ?></span><b><?= money($value) ?></b></div><?php endforeach; ?><div class="pnl-net"><span>Expected cash in drawer</span><b id="expectedCash" data-base="<?= h($live['expected_cash'] - $live['opening_cash']) ?>"><?= money($live['expected_cash']) ?></b></div></div>
      <?php if ($canClose): ?>
      <form method="post" class="form-grid cash-close-form" onsubmit="return confirm('Save the cash closing for <?= h($cbDate) ?>?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_cash_close"><input type="hidden" name="closing_date" value="<?= h($cbDate) ?>">
        <label>Opening cash (৳)<input type="number" id="openingCash" name="opening_cash" min="0" step="0.01" value="<?= h(number_format($openingDefault, 2, '.', '')) ?>" required><small class="field-help"><?= $closing ? 'As saved at closing' : 'Suggested from the last counted closing' ?></small></label>
        <label>Physical cash counted (৳)<input type="number" id="countedCash" name="counted_cash" min="0" step="0.01" value="<?= h($closing ? number_format((float)$closing['counted_cash'], 2, '.', '') : '') ?>" required></label>
        <div class="span-2 variance-preview" id="variancePreview">Enter the counted cash to see the difference.</div>
        <label class="span-2">Note<input name="note" value="<?= h($closing['note'] ?? '') ?>" placeholder="Explain any difference (e.g. change given wrongly)"></label>
        <div class="span-2 form-end"><button class="btn primary"><?= $closing ? 'Re-close this day →' : 'Close this day →' ?></button></div></form>
      <?php endif; ?>
      <?php if ($closing): ?><div class="cash-summary"><div><small>Expected at closing</small><b><?= money((float)$closing['expected_cash']) ?></b></div><div><small>Counted</small><b><?= money((float)$closing['counted_cash']) ?></b></div><div><small><?= (float)$closing['variance'] < 0 ? 'Short' : ((float)$closing['variance'] > 0 ? 'Over' : 'Variance') ?></small><b class="<?= (float)$closing['variance'] < 0 ? 'negative' : 'positive' ?>"><?= money((float)$closing['variance']) ?></b></div></div><p class="report-note">Closed by <?= h($closing['username'] ?? '—') ?> at <?= h(fmt_dt($closing['created_at'])) ?>.<?= !$canClose ? ' Only an administrator can re-close this day.' : '' ?></p><?php if (is_admin()): ?><div class="form-end"><?= delete_form('delete_cash_closing', ['closing_date' => $cbDate], 'Delete the cash closing for ' . $cbDate . ' and reopen the day? Type the reason:', 'Delete closing (reopen day)') ?></div><?php endif; ?><?php endif; ?>
    </section>
    <section class="panel categories-panel"><h3>Cash in / cash out</h3><p class="muted small">Record cash that enters or leaves the drawer without a sale or expense, such as owner drawings, bank deposits or change float.</p>
      <form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_cash_movement"><input type="hidden" name="movement_date" value="<?= h($cbDate) ?>">
        <label>Type<select name="movement_type" required><?php foreach (CASH_MOVEMENT_TYPES as $k => [$dir, $label]): ?><option value="<?= $k ?>"><?= $dir === 'in' ? '＋ ' : '− ' ?><?= h($label) ?></option><?php endforeach; ?></select></label>
        <label>Amount (৳)<input type="number" name="amount" min="0.01" step="0.01" required></label>
        <label>Reason<input name="reason" required maxlength="200" placeholder="e.g. Deposited to DBBL account"></label>
        <button class="btn secondary">Save cash entry</button></form>
      <?php foreach ($movements as $m): ?><div class="expense-break-row"><span><?= $m['direction'] === 'in' ? '＋' : '−' ?> <?= h(CASH_MOVEMENT_TYPES[$m['movement_type']][1] ?? $m['movement_type']) ?><small class="block-small"><?= h($m['reason']) ?> · <?= h($m['username'] ?? '—') ?></small>
        <?php if (is_admin()): ?><details class="inline-edit"><summary>Edit</summary><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="update_cash_movement"><input type="hidden" name="movement_id" value="<?= (int)$m['id'] ?>"><select name="movement_type"><?php foreach (CASH_MOVEMENT_TYPES as $k => [$dir, $label]): ?><option value="<?= $k ?>" <?= $m['movement_type'] === $k ? 'selected' : '' ?>><?= $dir === 'in' ? '＋ ' : '− ' ?><?= h($label) ?></option><?php endforeach; ?></select><input type="number" name="amount" step="0.01" min="0.01" value="<?= h($m['amount']) ?>"><input name="description" value="<?= h($m['reason']) ?>" required><button class="btn secondary">Save</button></form><?= delete_form('delete_cash_movement', ['movement_id' => $m['id']], 'Delete this cash entry of ৳' . number_format((float)$m['amount'], 2) . '? Type the reason:') ?></details><?php endif; ?></span><b><?= money((float)$m['amount']) ?></b></div><?php endforeach; ?>
      <h3 class="mt">Non-cash received</h3>
      <?php $nonCash = array_filter($live['receipts_by_method'], fn($k) => $k !== 'cash', ARRAY_FILTER_USE_KEY); if (!$nonCash): ?><p class="muted small">No bKash, Nagad or bank receipts on this day.</p><?php endif; ?>
      <?php foreach ($nonCash as $m => $v): ?><div class="expense-break-row"><span><?= h(PAYMENT_METHODS[$m] ?? strtoupper($m)) ?></span><b><?= money((float)$v) ?></b></div><?php endforeach; ?>
      <h3 class="mt">Sales by staff member</h3>
      <?php if (!$byCashier): ?><p class="muted small">No sales on this day.</p><?php endif; ?>
      <?php foreach ($byCashier as $c): ?><div class="expense-break-row"><span><b><?= h($c['who']) ?></b> · <?= (int)$c['invoices'] ?> invoice(s)<small class="block-small">cash <?= money((float)$c['cash']) ?> · non-cash <?= money((float)$c['noncash']) ?> · due <?= money((float)$c['due']) ?></small></span><b><?= money((float)$c['total']) ?></b></div><?php endforeach; ?>
    </section>
  </div>
  <section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Closing history</h3><p>Daily reconciliation records. Over/short is counted minus expected.</p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>OPENING</th><th>CASH SALES</th><th>DUE COLL.</th><th>OTHER IN</th><th>EXPENSES</th><th>SUPPLIERS</th><th>REFUNDS</th><th>OTHER OUT</th><th>EXPECTED</th><th>COUNTED</th><th>OVER / SHORT</th><th>CLOSED BY</th></tr></thead><tbody>
  <?php foreach ($history as $r): $v = (float)$r['variance']; ?><tr><td><a class="row-actions-link" href="?page=cashbook&date=<?= h($r['closing_date']) ?>"><?= h($r['closing_date']) ?></a></td><td><?= money((float)$r['opening_cash']) ?></td><td><?= money((float)$r['cash_sales']) ?></td><td><?= money((float)$r['due_collections']) ?></td><td><?= money((float)$r['other_cash_in'] + (float)$r['supplier_refunds']) ?></td><td><?= money((float)$r['expenses']) ?></td><td><?= money((float)$r['supplier_payments']) ?></td><td><?= money((float)$r['sales_refunds']) ?></td><td><?= money((float)$r['other_cash_out']) ?></td><td><?= money((float)$r['expected_cash']) ?></td><td><?= money((float)$r['counted_cash']) ?></td><td><b class="<?= $v < 0 ? 'due-text' : 'paid-text' ?>"><?= $v < 0 ? 'Short ' . money(-$v) : ($v > 0 ? 'Over ' . money($v) : 'Exact') ?></b></td><td><?= h($r['username'] ?? '—') ?></td></tr><?php endforeach; ?>
  <?php if (!$history): ?><tr><td colspan="13" class="no-results">No daily closings recorded.</td></tr><?php endif; ?></tbody></table></div></section>
  <script>
  (() => { const o = document.getElementById('openingCash'), c = document.getElementById('countedCash'), e = document.getElementById('expectedCash'), out = document.getElementById('variancePreview');
    if (!o || !c) return; const base = Number(e.dataset.base) || 0; const fmt = n => '৳' + n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const upd = () => { const exp = (Number(o.value) || 0) + base; e.textContent = fmt(exp); if (c.value === '') { out.textContent = 'Enter the counted cash to see the difference.'; out.className = 'span-2 variance-preview'; return; }
      const v = Math.round(((Number(c.value) || 0) - exp) * 100) / 100; out.textContent = v === 0 ? 'Cash matches exactly.' : (v > 0 ? 'Drawer is OVER by ' + fmt(v) : 'Drawer is SHORT by ' + fmt(-v)); out.className = 'span-2 variance-preview ' + (v === 0 ? 'ok' : (v > 0 ? 'over' : 'short')); };
    o.addEventListener('input', upd); c.addEventListener('input', upd); upd(); })();
  </script>
<?php elseif ($page === 'staff'): ?>
  <?php
    $staffRows = $pdo->query('SELECT id,username,role,active,must_change_password,last_login_at,created_at FROM users ORDER BY active DESC, id')->fetchAll();
    $logUser = trim((string)($_GET['user'] ?? '')); $logSearch = trim((string)($_GET['q'] ?? ''));
    $sql = 'SELECT * FROM activity_log WHERE 1=1'; $params = [];
    if ($logUser !== '') { $sql .= ' AND username=?'; $params[] = $logUser; }
    if ($logSearch !== '') { $sql .= ' AND event LIKE ?'; $params[] = '%' . $logSearch . '%'; }
    $q = $pdo->prepare($sql . ' ORDER BY id DESC LIMIT 200'); $q->execute($params); $activityRows = $q->fetchAll();
    $permissionLabels = [
      'Open POS and sell' => 'checkout', 'Collect customer dues / WhatsApp reminder' => 'record_customer_payment', 'Customer returns and refunds' => 'sales_return',
      'Record expenses' => 'save_expense', 'Close the cash day (first time)' => 'save_cash_close', 'Cash in / cash out entries' => 'save_cash_movement',
      'Add and edit products (not prices)' => 'save_product', 'Stock adjustments' => 'stock_adjustment', 'Record purchases' => 'save_purchase', 'Supplier returns' => 'purchase_return',
      'Generate barcodes / print labels' => 'generate_barcodes', 'Archive products' => 'delete_product', 'Change prices (product form / pricing)' => 'save_pricing',
      'Pay supplier balances' => 'supplier_payment', 'Reports, analytics and exports' => 'export_report', 'Backups and restore' => 'manual_backup',
      'Staff accounts' => 'save_staff', 'Shop and printing settings' => 'save_settings', 'Re-close a closed cash day' => 'fix_sale_balance', 'Correct invoice balances' => 'fix_sale_balance',
    ];
  ?>
  <div class="page-heading"><div><div class="eyebrow">TEAM ACCESS & AUDIT · PHASE 8</div><h1>Staff Accounts & Activity</h1><p>Every person gets their own login. Permissions are checked on the server for every page and every action.</p></div></div>
  <div class="products-layout">
    <section class="panel product-form-panel"><div class="panel-head"><div><h3>Create staff login</h3><p>Give the person a temporary password. They must choose their own at first sign-in.</p></div></div>
      <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_staff">
        <label>Username<input name="username" minlength="3" maxlength="32" pattern="[A-Za-z0-9_.\-]+" required autocomplete="off"></label>
        <label>Temporary password<input type="password" name="password" minlength="<?= MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password"><small class="field-help">At least <?= MIN_PASSWORD_LENGTH ?> characters</small></label>
        <label class="span-2">Role<select name="role"><option value="cashier">Cashier: counter sales, dues, cash closing</option><option value="inventory">Inventory: products, stock, purchases</option><option value="admin">Administrator: everything</option></select></label>
        <div class="span-2 form-end"><button class="btn primary">Create account →</button></div></form></section>
    <section class="panel categories-panel"><div class="panel-head"><div><h3>What each role can do</h3><p>Enforced by the server, not just hidden menus.</p></div></div>
      <div class="table-scroll"><table class="data-table perm-table"><thead><tr><th>TASK</th><th>ADMIN</th><th>CASHIER</th><th>INVENTORY</th></tr></thead><tbody>
      <?php foreach ($permissionLabels as $label => $act): $roles = $label === 'Re-close a closed cash day' ? ['admin'] : (ACTION_PERMISSIONS[$act] ?? []); ?><tr><td><?= h($label) ?></td><?php foreach (ROLES as $r): ?><td><?= in_array($r, $roles, true) ? '<span class="yes">✓</span>' : '<span class="no">—</span>' ?></td><?php endforeach; ?></tr><?php endforeach; ?>
      </tbody></table></div></section>
  </div>
  <section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Staff access list</h3><p>Deactivate instead of deleting: a deactivated person cannot sign in, and their sales and history are kept.</p></div></div>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>USERNAME</th><th>ROLE & STATUS</th><th>LAST SIGN-IN</th><th>CREATED</th><th>SET TEMPORARY PASSWORD</th></tr></thead><tbody>
    <?php foreach ($staffRows as $u): $self = (int)$u['id'] === current_user_id(); ?><tr class="<?= (int)$u['active'] ? '' : 'inactive-row' ?>">
      <td><b><?= h($u['username']) ?></b><?= $self ? ' <small>(you)</small>' : '' ?><?= (int)$u['must_change_password'] ? '<small>Must change password</small>' : '' ?></td>
      <td><?php if ($self): ?><?= h(ROLE_LABELS[$u['role']] ?? $u['role']) ?> · Active<?php else: ?><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="update_staff"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
        <select name="role"><?php foreach (ROLES as $r): ?><option value="<?= $r ?>" <?= $u['role'] === $r ? 'selected' : '' ?>><?= ROLE_LABELS[$r] ?></option><?php endforeach; ?></select>
        <select name="active"><option value="1" <?= (int)$u['active'] ? 'selected' : '' ?>>Active</option><option value="0" <?= (int)$u['active'] ? '' : 'selected' ?>>Deactivated</option></select><button class="btn secondary">Save</button></form><?php endif; ?></td>
      <td><?= $u['last_login_at'] ? h(fmt_dt($u['last_login_at'])) : '<small>Never</small>' ?></td><td><?= h(fmt_dt($u['created_at'], 'd M Y')) ?></td>
      <td><?php if (!$self): ?><form method="post" class="inline-form" onsubmit="return confirm('Set a new temporary password for <?= h($u['username']) ?>?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="reset_staff_password"><input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>"><input type="password" name="new_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" required placeholder="New temporary password" autocomplete="new-password"><button class="btn secondary">Set</button></form><?php else: ?><a class="row-actions-link" href="?page=account">Change mine →</a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div></section>
  <section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Activity log</h3><p>Latest 200 matching events. Sign-ins, refused access, money, stock and setting changes are all recorded with the person who did them.</p></div></div>
    <form method="get" class="table-filters"><input type="hidden" name="page" value="staff"><select name="user"><option value="">All people</option><?php foreach ($staffRows as $u): ?><option <?= $logUser === $u['username'] ? 'selected' : '' ?>><?= h($u['username']) ?></option><?php endforeach; ?></select><input name="q" value="<?= h($logSearch) ?>" placeholder="Search events (e.g. price, refused, return)"><button class="btn secondary">Filter</button></form>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>DATE & TIME</th><th>PERSON</th><th>EVENT</th></tr></thead><tbody><?php foreach ($activityRows as $a): ?><tr><td><?= h(fmt_dt($a['created_at'], 'd M Y, h:i:s A')) ?></td><td><?= h(($a['username'] ?? '') !== '' ? $a['username'] : '—') ?></td><td class="wrap"><?= h($a['event']) ?></td></tr><?php endforeach; ?>
    <?php if (!$activityRows): ?><tr><td colspan="3" class="no-results">No matching activity.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($page === 'invoice'): ?>
  <?php
    $saleId=(int)($_GET['id'] ?? 0);
    $q=$pdo->prepare('SELECT s.*,u.username FROM sales s LEFT JOIN users u ON u.id=s.user_id WHERE s.id=?'); $q->execute([$saleId]); $sale=$q->fetch();
    if (!$sale) { echo '<div class="alert error">Invoice not found.</div>'; }
    else {
      $q=$pdo->prepare('SELECT * FROM sale_items WHERE sale_id=? ORDER BY id'); $q->execute([$saleId]); $invoiceItems=$q->fetchAll();
      $q=$pdo->prepare('SELECT return_no,total,created_at FROM sales_returns WHERE sale_id=? ORDER BY id'); $q->execute([$saleId]); $invoiceReturns=$q->fetchAll();
      $returnsValue=round((float)$sale['subtotal']-(float)$sale['discount']-(float)$sale['total'],2);
      $rw=(string)($settings['receipt_width'] ?? '80'); $rm=(float)($settings['receipt_margin_mm'] ?? 3); $rf=(float)($settings['receipt_font_pt'] ?? 9);
  ?>
  <?php if ($rw === 'a4'): ?><style>@media print{@page{size:A4;margin:12mm}body:has(.invoice-paper) .invoice-paper{width:auto!important;max-width:none!important;padding:0!important;font-size:<?= $rf + 1 ?>pt}}</style>
  <?php else: ?><style>
  /* Receipt preview on screen is the real paper width, so what you see is what prints. */
  .invoice-paper.receipt-<?= (int)$rw ?>,body:has(.invoice-paper) .invoice-paper.receipt-<?= (int)$rw ?>{width:<?= (int)$rw ?>mm!important;max-width:<?= (int)$rw ?>mm!important;padding:<?= $rm ?>mm!important;border-radius:0;box-sizing:border-box;font-family:Arial,'Noto Sans Bengali',sans-serif}
  .invoice-paper.receipt-<?= (int)$rw ?>,.invoice-paper.receipt-<?= (int)$rw ?> .data-table td,.invoice-paper.receipt-<?= (int)$rw ?> .data-table th,.invoice-paper.receipt-<?= (int)$rw ?> .invoice-totals>div,.invoice-paper.receipt-<?= (int)$rw ?> small,.invoice-paper.receipt-<?= (int)$rw ?> p,.invoice-paper.receipt-<?= (int)$rw ?> .invoice-meta b,.invoice-paper.receipt-<?= (int)$rw ?> .invoice-customer b{font-size:<?= $rf ?>pt!important}
  .invoice-paper.receipt-<?= (int)$rw ?> .invoice-brand h2{font-size:<?= $rf + 3 ?>pt!important}.invoice-paper.receipt-<?= (int)$rw ?> .invoice-totals{width:100%!important}.invoice-paper.receipt-<?= (int)$rw ?> .invoice-totals .grand{font-size:<?= $rf + 2 ?>pt!important}
  .invoice-paper.receipt-<?= (int)$rw ?> .invoice-logo{display:none}.invoice-paper.receipt-<?= (int)$rw ?> .data-table{white-space:normal}.invoice-paper.receipt-<?= (int)$rw ?> .data-table td,.invoice-paper.receipt-<?= (int)$rw ?> .data-table th{padding:1.2mm .6mm}
  .invoice-paper.receipt-<?= (int)$rw ?> .invoice-meta{flex-wrap:wrap;gap:1mm 4mm;padding:2.5mm 0}.invoice-paper.receipt-<?= (int)$rw ?> .invoice-brand{padding-bottom:2.5mm}.invoice-paper.receipt-<?= (int)$rw ?> .invoice-customer{padding:2mm;margin-bottom:2mm}
  @media print{body:has(.invoice-paper) .invoice-paper{margin:0!important;border:0!important;box-shadow:none!important}}
  </style>
  <style id="receiptPage">@media print{@page{size:<?= (int)$rw ?>mm 200mm;margin:0}}</style>
  <script>
  // Page height = measured receipt height, so continuous-roll printers stop feeding at the end of the receipt.
  addEventListener('DOMContentLoaded', () => { const paper = document.querySelector('.invoice-paper'), st = document.getElementById('receiptPage');
    const fit = () => { const mm = Math.ceil(paper.getBoundingClientRect().height * 25.4 / 96) + 4; st.textContent = '@media print{@page{size:<?= (int)$rw ?>mm ' + mm + 'mm;margin:0}}'; };
    fit(); addEventListener('beforeprint', fit); });
  </script><?php endif; ?>
  <div class="page-heading no-print"><div><div class="eyebrow">SALES · INVOICE</div><h1>Invoice <?= h($sale['invoice_no']) ?></h1><p>Sale saved and stock quantities updated. Receipt paper: <b><?= $rw === 'a4' ? 'A4' : (int)$rw . ' mm' ?></b><?= is_admin() ? ' · <a href="?page=settings#printing">change</a>' : '' ?>.</p></div><div class="invoice-actions"><a class="btn secondary" href="?page=sales">← New sale</a><button class="btn primary" id="printReceipt" onclick="window.print()">Print receipt ⎙</button></div></div>
  <?php if (is_admin()): ?><section class="panel admin-tools no-print"><details><summary>✎ Administrator: edit or delete this invoice</summary>
    <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="edit_sale"><input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">
      <label>Customer name<input name="customer_name" value="<?= h($sale['customer_name']) ?>"></label><label>Phone<input name="customer_phone" value="<?= h($sale['customer_phone']) ?>"></label>
      <label>Payment method<select name="payment_method"><?php foreach (PAYMENT_METHODS as $k => $v): ?><option value="<?= $k ?>" <?= $sale['payment_method'] === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label><label>Note<input name="note" value="<?= h($sale['note']) ?>"></label>
      <p class="span-2 field-help">To change items, quantities or prices: delete this invoice (its items go back to stock) and make the sale again. Invoices with returns or later due collections must have those deleted first.</p>
      <div class="span-2 form-end"><?= delete_form('delete_sale', ['sale_id' => $sale['id']], 'Delete invoice ' . $sale['invoice_no'] . '? Its items go back to stock and it leaves sales, reports and customer dues. Type the reason:', 'Delete invoice') ?> <button class="btn primary">Save changes</button></div></form>
  </details></section><?php endif; ?>
  <section class="invoice-paper receipt-<?= h($rw) ?>">
    <div class="invoice-brand"><div class="invoice-logo">R</div><div><h2><?= h($settings['shop_name']) ?></h2><p><?= h($settings['tagline']) ?></p><?php if($settings['address']): ?><small><?= h($settings['address']) ?></small><?php endif; ?><?php if($settings['phone']): ?><small>Phone: <?= h($settings['phone']) ?></small><?php endif; ?></div></div>
    <div class="invoice-meta"><div><span>INVOICE</span><b><?= h($sale['invoice_no']) ?></b></div><div><span>DATE</span><b><?= h(date('d M Y, h:i A',utc_ts($sale['created_at']))) ?></b></div><div><span>SERVED BY</span><b><?= h($sale['username'] ?? '—') ?></b></div></div>
    <div class="invoice-customer"><span>CUSTOMER</span><b><?= h($sale['customer_name']) ?></b><?php if($sale['customer_phone']): ?><small><?= h($sale['customer_phone']) ?></small><?php endif; ?></div>
    <table class="data-table invoice-table"><thead><tr><th>ITEM</th><th>QTY</th><th>PRICE</th><th class="right">TOTAL</th></tr></thead><tbody><?php foreach($invoiceItems as $it): ?><tr><td><b><?= h($it['product_name']) ?></b></td><td><?= rtrim(rtrim(number_format((float)$it['quantity'],3,'.',''),'0'),'.') ?> <?= h($it['unit']) ?></td><td>৳<?= number_format((float)$it['unit_price'],2) ?></td><td class="right">৳<?= number_format((float)$it['line_total'],2) ?></td></tr><?php endforeach; ?></tbody></table>
    <div class="invoice-totals"><div><span>Subtotal</span><b>৳<?= number_format((float)$sale['subtotal'],2) ?></b></div><div><span>Discount</span><b>− ৳<?= number_format((float)$sale['discount'],2) ?></b></div><?php if ($returnsValue > 0.005): ?><div><span>Returned items</span><b>− ৳<?= number_format($returnsValue,2) ?></b></div><?php endif; ?><div class="grand"><span>Total</span><b>৳<?= number_format((float)$sale['total'],2) ?></b></div><div><span>Paid (<?= h(strtoupper($sale['payment_method'])) ?>)</span><b>৳<?= number_format((float)$sale['paid'],2) ?></b></div><div class="due"><span>Due</span><b>৳<?= number_format((float)$sale['due'],2) ?></b></div></div>
    <?php if($sale['note']): ?><p class="invoice-note">Note: <?= h($sale['note']) ?></p><?php endif; ?>
    <?php if($invoiceReturns): ?><p class="invoice-note">Returns: <?= h(implode(', ', array_map(fn($r) => $r['return_no'] . ' (৳' . number_format((float)$r['total'], 2) . ', ' . fmt_dt($r['created_at'], 'd M') . ')', $invoiceReturns))) ?></p><?php endif; ?>
    <div class="invoice-thanks">Thank you for shopping with us!<small>সাধ্যের মাঝেই সেরা বাজার</small></div>
  </section>
  <?php } ?>
<?php elseif ($page === 'sales'): ?>
  <?php
    $posProducts=$pdo->query("SELECT id,name,sku,barcode,unit,selling_price,stock_qty FROM products WHERE active=1 AND stock_qty>0 ORDER BY name COLLATE NOCASE")->fetchAll();
    $recentSales=$pdo->query('SELECT s.*,u.username FROM sales s LEFT JOIN users u ON u.id=s.user_id ORDER BY s.id DESC LIMIT 30')->fetchAll();
    $todayTotal=(float)$pdo->query("SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at)=localdate('now')")->fetchColumn();
    $todayCount=(int)$pdo->query("SELECT COUNT(*) FROM sales WHERE localdate(created_at)=localdate('now')")->fetchColumn();
  ?>
  <div class="page-heading"><div><div class="eyebrow">CHECKOUT · PHASE 3</div><h1>POS Billing</h1><p>Fast checkout with fractional quantities, discounts and customer payments.</p></div><span class="date-chip">◷ <?= date('d M Y') ?></span></div>
  <div class="inventory-stats pos-stats"><div class="metric-card"><div class="metric-top"><span>Today's sales</span><span class="metric-icon mint">৳</span></div><strong>৳<?= number_format($todayTotal,2) ?></strong><small>Completed invoices today</small></div><div class="metric-card"><div class="metric-top"><span>Today's invoices</span><span class="metric-icon sky">▤</span></div><strong><?= $todayCount ?></strong><small>Sales transactions</small></div><div class="metric-card"><div class="metric-top"><span>Products available</span><span class="metric-icon peach">▣</span></div><strong><?= count($posProducts) ?></strong><small>Products with stock available</small></div></div>
  <div class="pos-layout">
    <section class="panel pos-catalog"><div class="panel-head"><div><h3>Find products</h3><p>Search by name, SKU or barcode. Select a product to add it to the bill.</p></div><span class="panel-icon">⌕</span></div>
      <input id="posSearch" class="pos-search" placeholder="Search or scan barcode…  (F2)" autocomplete="off" autofocus><div class="shortcut-hint">Shortcuts: <kbd>F2</kbd> search/scan · <kbd>F4</kbd> amount received · <kbd>F8</kbd> clear bill · <kbd>F9</kbd> complete sale</div>
      <div class="pos-product-grid" id="posProductGrid">
      <?php foreach($posProducts as $pr): ?><button type="button" class="pos-product" data-id="<?= (int)$pr['id'] ?>" data-name="<?= h($pr['name']) ?>" data-sku="<?= h($pr['sku']) ?>" data-barcode="<?= h($pr['barcode']) ?>" data-unit="<?= h($pr['unit']) ?>" data-price="<?= h($pr['selling_price']) ?>" data-stock="<?= h($pr['stock_qty']) ?>"><b><?= h($pr['name']) ?></b><small><?= h($pr['sku'] ?: ($pr['barcode'] ?: 'No code')) ?></small><span>৳<?= number_format((float)$pr['selling_price'],2) ?></span><em><?= rtrim(rtrim(number_format((float)$pr['stock_qty'],3,'.',''),'0'),'.') ?> <?= h($pr['unit']) ?> available</em></button><?php endforeach; ?>
      <?php if(!$posProducts): ?><div class="empty-pos">No products with available stock. Add products and stock first.</div><?php endif; ?>
      </div>
    </section>
    <section class="panel pos-cart"><div class="panel-head"><div><h3>Current bill</h3><p>Review quantities and payment before checkout.</p></div><button type="button" class="text-action" id="clearCart">Clear bill</button></div>
      <div class="cart-empty" id="cartEmpty"><span>🛒</span><b>Your cart is empty</b><small>Select products from the left to begin.</small></div>
      <div class="cart-lines" id="cartLines"></div>
      <form method="post" id="checkoutForm" class="checkout-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="checkout"><input type="hidden" name="cart_json" id="cartJson">
        <div class="customer-fields"><label>Customer name<input name="customer_name" placeholder="Walk-in Customer (optional)"></label><label>Phone number<input name="customer_phone" placeholder="01XXXXXXXXX"></label></div>
        <div class="bill-field"><label for="discount">Discount (৳)</label><input id="discount" name="discount" type="number" min="0" step="0.01" value="0"></div>
        <div class="bill-field"><label for="paymentMethod">Payment method</label><select name="payment_method" id="paymentMethod"><option value="cash">Cash</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="bank">Bank / Card</option></select></div>
        <div class="bill-field"><label for="paid">Amount received (৳)</label><input id="paid" name="paid" type="number" min="0" step="0.01" value="0" required></div>
        <div class="bill-totals"><div><span>Subtotal</span><b id="cartSubtotal">৳0.00</b></div><div><span>Discount</span><b id="cartDiscount">− ৳0.00</b></div><div class="bill-grand"><span>Total</span><b id="cartTotal">৳0.00</b></div><div><span>Due after payment</span><b id="cartDue">৳0.00</b></div></div>
        <label class="sale-note">Note (optional)<input name="sale_note" placeholder="Optional note for this sale"></label>
        <button class="btn primary full checkout-button" id="checkoutButton" disabled>Complete sale & print invoice →</button>
        <small class="checkout-hint">Stock is reduced only after a successful sale. For a credit (due) sale, enter the customer's name and phone. To split a payment across methods, take the main payment here and record the rest as a due collection with the other method.</small>
      </form>
    </section>
  </div>
  <section class="panel inventory-table-panel sales-history"><div class="panel-head"><div><h3>Recent sales</h3><p>Latest 30 invoices</p></div><span class="panel-icon">▤</span></div><div class="table-scroll"><table class="data-table"><thead><tr><th>INVOICE</th><th>DATE</th><th>CUSTOMER</th><th>TOTAL</th><th>PAID</th><th>DUE</th><th>STATUS</th><th>CASHIER</th><th></th></tr></thead><tbody><?php if(!$recentSales): ?><tr><td colspan="9" class="no-results">No sales yet. Create your first bill above.</td></tr><?php else: foreach($recentSales as $rs): ?><tr><td><b><?= h($rs['invoice_no']) ?></b></td><td><?= h(date('d M, h:i A',utc_ts($rs['created_at']))) ?></td><td><?= h($rs['customer_name']) ?></td><td>৳<?= number_format((float)$rs['total'],2) ?></td><td>৳<?= number_format((float)$rs['paid'],2) ?></td><td>৳<?= number_format((float)$rs['due'],2) ?></td><td><span class="tag <?= (float)$rs['due']>0?'warning':'green' ?>"><?= (float)$rs['due']>0?'PARTIAL / DUE':'PAID' ?></span></td><td><?= h($rs['username'] ?? '—') ?></td><td><div class="row-actions"><a class="row-actions-link" href="?page=invoice&id=<?= (int)$rs['id'] ?>">View<?= is_admin() ? ' / edit' : '' ?></a><?php if (is_admin()) echo delete_form('delete_sale', ['sale_id' => $rs['id']], 'Delete invoice ' . $rs['invoice_no'] . ' (৳' . number_format((float)$rs['total'], 2) . ')? Its items go back to stock. Type the reason:'); ?></div></td></tr><?php endforeach; endif; ?></tbody></table></div></section>
  <script>
  (() => {
    const buttons=[...document.querySelectorAll('.pos-product')], search=document.getElementById('posSearch');
    const cart=new Map(), lines=document.getElementById('cartLines'), empty=document.getElementById('cartEmpty');
    let paidManually=false;
    const money=n=>'৳'+Number(n||0).toFixed(2);
    const fmt=n=>Number(n).toFixed(3).replace(/\.?0+$/,'');
    function render(){
      lines.innerHTML=''; let subtotal=0;
      cart.forEach((item,id)=>{
        const line=item.qty*item.price; subtotal+=line;
        const div=document.createElement('div'); div.className='cart-line';
        const title=document.createElement('div'); title.className='cart-line-title';
        const b=document.createElement('b'); b.textContent=item.name;
        const sm=document.createElement('small'); sm.textContent=money(item.price)+' / '+item.unit+' · '+fmt(item.stock)+' available';
        title.append(b,sm);
        const qty=document.createElement('input'); qty.type='number'; qty.min='0.001'; qty.max=String(item.stock); qty.step='0.001'; qty.value=String(item.qty); qty.className='cart-qty'; qty.setAttribute('aria-label','Quantity');
        qty.addEventListener('change',()=>{let v=Number(qty.value);if(!Number.isFinite(v)||v<=0){cart.delete(id)}else if(v>item.stock){alert('Only '+fmt(item.stock)+' '+item.unit+' available.');qty.value=item.qty;return}else{item.qty=Math.round(v*1000)/1000;}render();});
        const amount=document.createElement('b'); amount.className='cart-line-amount'; amount.textContent=money(line);
        const remove=document.createElement('button');remove.type='button';remove.className='cart-remove';remove.textContent='×';remove.onclick=()=>{cart.delete(id);render()};
        div.append(title,qty,amount,remove);lines.append(div);
      });
      const discount=Math.max(0,Number(document.getElementById('discount').value)||0);
      const total=Math.max(0,subtotal-discount);
      const paidField=document.getElementById('paid');
      if(!paidManually) paidField.value=total.toFixed(2);
      const paid=Math.max(0,Number(paidField.value)||0);
      document.getElementById('cartSubtotal').textContent=money(subtotal);
      document.getElementById('cartDiscount').textContent='− '+money(discount);
      document.getElementById('cartTotal').textContent=money(total);
      document.getElementById('cartDue').textContent=money(Math.max(0,total-paid));
      document.getElementById('cartJson').value=JSON.stringify([...cart.values()].map(x=>({id:x.id,qty:x.qty})));
      empty.style.display=cart.size?'none':'flex';
      document.getElementById('checkoutButton').disabled=!cart.size||discount>subtotal||paid>total;
    }
    function add(btn){
      const id=Number(btn.dataset.id),stock=Number(btn.dataset.stock),existing=cart.get(id);
      if(existing){if(existing.qty+1>stock){alert('Available stock: '+fmt(stock)+' '+btn.dataset.unit);return;}existing.qty=Math.round((existing.qty+1)*1000)/1000;}
      else cart.set(id,{id,name:btn.dataset.name,unit:btn.dataset.unit,price:Number(btn.dataset.price),stock,qty:Math.min(1,stock)});
      render();
    }
    buttons.forEach(btn=>btn.addEventListener('click',()=>add(btn)));
    search.addEventListener('input',()=>{const q=search.value.toLowerCase().trim();buttons.forEach(btn=>{const hay=[btn.dataset.name,btn.dataset.sku,btn.dataset.barcode].join(' ').toLowerCase();btn.style.display=hay.includes(q)?'flex':'none';});});
    search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();const q=search.value.trim().toLowerCase();const match=buttons.find(b=>b.dataset.barcode.toLowerCase()===q||b.dataset.sku.toLowerCase()===q);if(match){add(match);search.value='';search.dispatchEvent(new Event('input'));}}});
    document.getElementById('clearCart').onclick=()=>{cart.clear();render()};
    document.addEventListener('keydown',e=>{
      if(e.key==='F2'){e.preventDefault();search.focus();search.select();}
      else if(e.key==='F4'){e.preventDefault();const f=document.getElementById('paid');f.focus();f.select();}
      else if(e.key==='F8'){e.preventDefault();if(cart.size&&confirm('Clear the current bill?')){cart.clear();render();}}
      else if(e.key==='F9'){e.preventDefault();const b=document.getElementById('checkoutButton');if(!b.disabled)document.getElementById('checkoutForm').requestSubmit();}
    });
    document.getElementById('discount').addEventListener('input',render);
    document.getElementById('paid').addEventListener('input',()=>{paidManually=true;render();});
    document.getElementById('checkoutForm').addEventListener('submit',e=>{if(!cart.size){e.preventDefault();return;}const subtotal=[...cart.values()].reduce((a,x)=>a+x.qty*x.price,0);const disc=Number(document.getElementById('discount').value)||0;const paid=Number(document.getElementById('paid').value)||0;if(disc>subtotal||paid>subtotal-disc){e.preventDefault();alert('Please check discount and received amount.');return;}if(!confirm('Complete this sale and reduce stock quantities?'))e.preventDefault();});
    render();
  })();
  </script>
<?php elseif ($page === 'products'): ?>
  <?php
    $categories = $pdo->query('SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.category_id=c.id AND p.active=1) AS product_count FROM categories c ORDER BY c.name')->fetchAll();
    $editing = null;
    if (isset($_GET['edit'])) { $q=$pdo->prepare('SELECT * FROM products WHERE id=? AND active=1'); $q->execute([(int)$_GET['edit']]); $editing=$q->fetch() ?: null; }
    $search = trim($_GET['q'] ?? '');
    $categoryFilter = (int)($_GET['category'] ?? 0);
    $sql = "SELECT p.*,c.name AS category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.active=1";
    $params=[];
    if ($search !== '') { $sql .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)"; $params=["%$search%","%$search%","%$search%"]; }
    if ($categoryFilter) { $sql .= " AND p.category_id=?"; $params[]=$categoryFilter; }
    $sql .= " ORDER BY p.name COLLATE NOCASE";
    $q=$pdo->prepare($sql); $q->execute($params); $productRows=$q->fetchAll();
    $totalProducts=(int)$pdo->query('SELECT COUNT(*) FROM products WHERE active=1')->fetchColumn();
    $lowStock=(int)$pdo->query('SELECT COUNT(*) FROM products WHERE active=1 AND min_stock>0 AND stock_qty<=min_stock')->fetchColumn();
    $canEditProducts=can_action('save_product'); $lockPrices=$editing && !is_admin();
    if(!$canEditProducts) $editing=null;
    $units=['kg'=>'Kilogram (kg)','g'=>'Gram (g)','litre'=>'Litre (L)','ml'=>'Millilitre (ml)','piece'=>'Piece','packet'=>'Packet','carton'=>'Carton','dozen'=>'Dozen','bottle'=>'Bottle','box'=>'Box'];
  ?>
  <div class="page-heading"><div><div class="eyebrow">INVENTORY MANAGEMENT · PHASE 8</div><h1>Products & Inventory</h1><p><?= $canEditProducts ? 'Add grocery items, manage fractional quantities and organize your stock.' : 'Product prices and stock (view only for your role).' ?></p></div><?php if($canEditProducts): ?><a class="btn primary" href="#product-form">＋ Add product</a><?php endif; ?></div>
  <div class="inventory-stats">
    <div class="metric-card"><div class="metric-top"><span>Active products</span><span class="metric-icon mint">▣</span></div><strong><?= $totalProducts ?></strong><small>Products in your catalog</small></div>
    <div class="metric-card"><div class="metric-top"><span>Categories</span><span class="metric-icon sky">▤</span></div><strong><?= count($categories) ?></strong><small>Default and custom categories</small></div>
    <div class="metric-card"><div class="metric-top"><span>Low stock alerts</span><span class="metric-icon peach">!</span></div><strong><?= $lowStock ?></strong><small>At or below minimum stock</small></div>
  </div>
  <div class="products-layout">
    <?php if($canEditProducts): ?>
    <section class="panel product-form-panel" id="product-form">
      <div class="panel-head"><div><h3><?= $editing ? 'Edit product' : 'Add a product' ?></h3><p>Quantity fields accept decimals, for example 0.5 kg or 1.25 litres.</p></div><span class="panel-icon">＋</span></div>
      <form method="post" class="form-grid">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_product"><input type="hidden" name="product_id" value="<?= h($editing['id'] ?? '') ?>">
        <label class="span-2">Product name *<input name="name" required maxlength="120" value="<?= h($editing['name'] ?? '') ?>" placeholder="e.g. Miniket Rice"></label>
        <label>Category<select name="category_id"><option value="0">Uncategorized</option><?php foreach($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)($editing['category_id'] ?? 0)===(int)$c['id']?'selected':'' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select></label>
        <label>Unit *<select name="unit"><?php foreach($units as $u=>$label): ?><option value="<?= h($u) ?>" <?= ($editing['unit'] ?? 'piece')===$u?'selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
        <label>SKU / Product code<input name="sku" value="<?= h($editing['sku'] ?? '') ?>" placeholder="e.g. RICE-001"></label>
        <label>Barcode<input name="barcode" value="<?= h($editing['barcode'] ?? '') ?>" placeholder="Scan the packaging barcode" autocomplete="off"><small class="field-help">EAN-13/UPC check digits are verified. Leave empty to create an in-store code later.</small></label>
        <label>Purchase price (৳)<input type="number" name="purchase_price" min="0" step="0.01"<?= $lockPrices ? " readonly title=\"Only an administrator can change prices\"" : "" ?> required value="<?= h($editing['purchase_price'] ?? '0.00') ?>"></label>
        <label>Retail selling price (৳)<input type="number" name="selling_price" min="0" step="0.01"<?= $lockPrices ? " readonly title=\"Only an administrator can change prices\"" : "" ?> required value="<?= h($editing['selling_price'] ?? '0.00') ?>"></label>
        <label>Wholesale price (৳)<input type="number" name="wholesale_price" min="0" step="0.01"<?= $lockPrices ? " readonly title=\"Only an administrator can change prices\"" : "" ?> value="<?= h($editing['wholesale_price'] ?? '0.00') ?>"></label>
        <label>Current stock quantity<input type="number" name="stock_qty" min="0" step="0.001" required value="<?= h($editing['stock_qty'] ?? '0') ?>"><small class="field-help">Decimals supported: 0.250, 1.500, etc.</small></label>
        <label>Low stock alert at<input type="number" name="min_stock" min="0" step="0.001" value="<?= h($editing['min_stock'] ?? '0') ?>"></label>
        <label>Expiry date<input type="date" name="expiry_date" value="<?= h($editing['expiry_date'] ?? '') ?>"></label>
        <?php if($lockPrices): ?><p class="span-2 field-help">Prices are locked for your role. Ask an administrator to change them.</p><?php endif; ?>
        <label class="span-2">Notes<textarea name="notes" rows="2" placeholder="Optional product details"><?= h($editing['notes'] ?? '') ?></textarea></label>
        <div class="span-2 form-end"><button class="btn primary"><?= $editing ? 'Update product' : 'Save product' ?> <span>→</span></button><?php if($editing): ?><a class="btn secondary" href="?page=products">Cancel</a><?php endif; ?></div>
      </form>
    </section>
    <?php endif; ?>
    <section class="panel categories-panel">
      <div class="panel-head"><div><h3>Product categories</h3><p>Default grocery categories are already included.</p></div><span class="panel-icon">▤</span></div>
      <?php if(can_action('save_category')): ?><form method="post" class="category-add"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_category"><input name="category_name" required maxlength="80" placeholder="New category name"><button class="btn secondary">＋ Add</button></form><?php endif; ?>
      <div class="category-list"><?php foreach($categories as $c): ?><a href="?page=products&category=<?= (int)$c['id'] ?>" class="category-row"><span class="category-dot"></span><span><?= h($c['name']) ?></span><small><?= (int)$c['product_count'] ?> items</small></a><?php endforeach; ?></div>
      <?php if (is_admin()): ?><details class="inline-edit manage-cats"><summary>✎ Rename or delete categories</summary><?php foreach ($categories as $c): ?><div class="cat-edit-row"><form method="post" class="inline-form"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="update_category"><input type="hidden" name="category_id" value="<?= (int)$c['id'] ?>"><input name="name" value="<?= h($c['name']) ?>" maxlength="80" required><button class="btn secondary">Rename</button></form><?= (int)$c['product_count'] === 0 ? delete_form('delete_category', ['category_id' => $c['id']], 'Delete the category ' . $c['name'] . '? Type the reason:') : '<small>' . (int)$c['product_count'] . ' products</small>' ?></div><?php endforeach; ?></details><?php endif; ?>
      <a class="clear-filter" href="?page=products">Show all categories →</a>
    </section>
  </div>
  <section class="panel inventory-table-panel">
    <div class="panel-head"><div><h3>Product list</h3><p><?= count($productRows) ?> matching active products · stock quantities retain decimal precision</p></div><span class="panel-icon">☷</span></div>
    <form method="get" class="table-filters"><input type="hidden" name="page" value="products"><input name="q" value="<?= h($search) ?>" placeholder="Search product, SKU or barcode"><select name="category"><option value="0">All categories</option><?php foreach($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $categoryFilter===(int)$c['id']?'selected':'' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select><button class="btn secondary">Search</button></form>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>CATEGORY</th><th>UNIT</th><th>BUY PRICE</th><th>SELL PRICE</th><th>STOCK</th><th>STATUS</th><th>ACTIONS</th></tr></thead><tbody>
    <?php if(!$productRows): ?><tr><td colspan="8" class="no-results">No products found. Add your first grocery product using the form above.</td></tr><?php else: foreach($productRows as $p): $isLow=((float)$p['min_stock']>0 && (float)$p['stock_qty']<=(float)$p['min_stock']); ?>
      <tr><td><b><?= h($p['name']) ?></b><small><?= h($p['sku'] ?: ($p['barcode'] ?: 'No SKU')) ?></small></td><td><?= h($p['category_name'] ?: 'Uncategorized') ?></td><td><?= h($units[$p['unit']] ?? $p['unit']) ?></td><td>৳<?= number_format((float)$p['purchase_price'],2) ?></td><td>৳<?= number_format((float)$p['selling_price'],2) ?></td><td><b><?= rtrim(rtrim(number_format((float)$p['stock_qty'],3,'.',''), '0'), '.') ?: '0' ?></b> <?= h($p['unit']) ?></td><td><span class="tag <?= $isLow?'warning':'green' ?>"><?= $isLow?'LOW STOCK':'IN STOCK' ?></span></td><td><div class="row-actions"><?php if($canEditProducts): ?><a href="?page=products&edit=<?= (int)$p['id'] ?>#product-form">Edit</a><?php endif; ?><?php if(can_action('delete_product')): ?><form method="post" onsubmit="return confirm('Archive this product? It will disappear from the active list but remain in the database.')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="delete_product"><input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>"><button>Archive</button></form><?php endif; ?><?php if(!$canEditProducts): ?>—<?php endif; ?></div></td></tr>
    <?php endforeach; endif; ?>
    </tbody></table></div>
  </section>
  <?php if (is_admin()): $archivedRows = $pdo->query("SELECT p.*,c.name category_name FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.active=0 ORDER BY p.updated_at DESC LIMIT 100")->fetchAll(); if ($archivedRows): ?>
  <section class="panel inventory-table-panel"><div class="panel-head"><div><h3>Archived products</h3><p>Archived products are hidden from the list and POS but keep their history. Restore one to sell it again.</p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>PRODUCT</th><th>CATEGORY</th><th>SELL PRICE</th><th>STOCK</th><th>ARCHIVED</th><th></th></tr></thead><tbody>
  <?php foreach ($archivedRows as $p): ?><tr><td><b><?= h($p['name']) ?></b><small><?= h($p['sku'] ?: $p['barcode']) ?></small></td><td><?= h($p['category_name'] ?: 'Uncategorized') ?></td><td>৳<?= number_format((float)$p['selling_price'], 2) ?></td><td><?= h(qty_fmt((float)$p['stock_qty'])) ?> <?= h($p['unit']) ?></td><td><?= h(fmt_dt($p['updated_at'], 'd M Y')) ?></td><td><form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="restore_product"><input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>"><button class="btn secondary">Restore</button></form></td></tr><?php endforeach; ?>
  </tbody></table></div></section><?php endif; endif; ?>
<?php elseif ($page === 'settings'): ?>
  <div class="page-heading"><div><div class="eyebrow">PREFERENCES</div><h1><?= h($t('settings')) ?></h1><p><?= h($t('shop_profile')) ?> · Manage your business information and local data.</p></div></div>
  <div class="settings-grid">
    <section class="panel"><div class="panel-head"><div><h3><?= h($t('shop_profile')) ?></h3><p>These details appear across your business workspace.</p></div><span class="panel-icon">✎</span></div>
      <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_settings">
        <label class="span-2"><?= h($t('shop_name')) ?><input name="shop_name" required value="<?= h($settings['shop_name']) ?>"></label>
        <label class="span-2"><?= h($t('tagline')) ?><input name="tagline" value="<?= h($settings['tagline']) ?>"></label>
        <label><?= h($t('owner')) ?><input name="owner_name" value="<?= h($settings['owner_name']) ?>"></label>
        <label><?= h($t('phone')) ?><input name="phone" value="<?= h($settings['phone']) ?>" placeholder="01XXXXXXXXX"></label>
        <label class="span-2"><?= h($t('address')) ?><textarea name="address" rows="2"><?= h($settings['address']) ?></textarea></label>
        <label><?= h($t('currency')) ?><select name="currency"><option value="BDT" <?= $settings['currency']==='BDT'?'selected':'' ?>><?= h($t('bdt')) ?></option><option value="USD" <?= $settings['currency']==='USD'?'selected':'' ?>><?= h($t('usd')) ?></option></select></label>
        <label><?= h($t('language')) ?><select name="language"><option value="en" <?= $settings['language']==='en'?'selected':'' ?>>English</option><option value="bn" <?= $settings['language']==='bn'?'selected':'' ?>>বাংলা</option></select></label>
        <div class="span-2 form-end"><button class="btn primary"><?= h($t('save')) ?> <span>→</span></button></div>
      </form>
    </section>
    <section class="panel" id="printing"><div class="panel-head"><div><h3>Receipt & label printing</h3><p>Match these to the thermal printer and label stock you actually use, then print a test receipt.</p></div><span class="panel-icon">⎙</span></div>
      <form method="post" class="form-grid"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_print_settings">
        <label>Receipt paper width<select name="receipt_width"><?php foreach (['58' => '58 mm thermal roll', '80' => '80 mm thermal roll', 'a4' => 'A4 / regular printer'] as $k => $v): ?><option value="<?= $k ?>" <?= ($settings['receipt_width'] ?? '80') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
        <label>Receipt margin (mm)<input type="number" name="receipt_margin_mm" min="0" max="10" step="0.5" value="<?= h($settings['receipt_margin_mm'] ?? 3) ?>"></label>
        <label>Receipt font size (pt)<input type="number" name="receipt_font_pt" min="7" max="14" step="0.5" value="<?= h($settings['receipt_font_pt'] ?? 9) ?>"></label>
        <label>Default label stock<select name="label_size"><?php foreach (LABEL_SIZES as $k => $v): ?><option value="<?= $k ?>" <?= ($settings['label_size'] ?? '') === $k ? 'selected' : '' ?>><?= h($v['label']) ?></option><?php endforeach; ?></select></label>
        <p class="span-2 field-help">In the browser print dialog choose the thermal printer, set margins to “None”, scale to 100% and turn off headers and footers. Paper feed and cutter behaviour are set in the printer driver.</p>
        <div class="span-2 form-end"><button class="btn primary">Save printing settings →</button></div></form>
    </section>
    <section class="panel"><div class="panel-head"><div><h3>Account, backups and system</h3><p>These have moved to their own pages.</p></div><span class="panel-icon">⌑</span></div>
      <div class="link-list"><a href="?page=account">⌑ Change my password →</a><a href="?page=backups">▤ Backup & recovery →</a><a href="?page=staff">♙ Staff accounts & activity log →</a><a href="?page=health">✚ System health & data checks →</a></div>
    </section>
  </div>
<?php elseif ($page === 'account'): ?>
  <?php $q = $pdo->prepare('SELECT * FROM users WHERE id=?'); $q->execute([current_user_id()]); $me = $q->fetch(); ?>
  <div class="page-heading"><div><div class="eyebrow">MY ACCOUNT</div><h1><?= h($me['username']) ?></h1><p><?= h(ROLE_LABELS[$me['role']] ?? $me['role']) ?> · signed in since <?= h(date('h:i A', (int)($_SESSION['login_at'] ?? time()))) ?> · you are signed out automatically after <?= SESSION_IDLE_SECONDS / 60 ?> minutes without activity.</p></div></div>
  <?php if (!empty($_SESSION['must_change_password'])): ?><div class="alert warning">You are using a temporary or default password. Choose your own password to continue using the system.</div><?php endif; ?>
  <div class="settings-grid">
    <section class="panel"><div class="panel-head"><div><h3>Change password</h3><p>At least <?= MIN_PASSWORD_LENGTH ?> characters. Do not share it. Every action is recorded under your name.</p></div><span class="panel-icon">⌑</span></div>
      <form method="post" class="form-stack"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="change_password">
        <label><?= h($t('current_password')) ?><input type="password" name="current_password" required autocomplete="current-password"></label>
        <label><?= h($t('new_password')) ?><input type="password" name="new_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password"></label>
        <label><?= h($t('confirm_password')) ?><input type="password" name="confirm_password" minlength="<?= MIN_PASSWORD_LENGTH ?>" required autocomplete="new-password"></label>
        <button class="btn primary"><?= h($t('change_password')) ?></button></form></section>
    <section class="panel"><div class="panel-head"><div><h3>Account details</h3><p>Ask an administrator to change your role.</p></div></div>
      <div class="expense-break-row"><span>Role</span><b><?= h(ROLE_LABELS[$me['role']] ?? $me['role']) ?></b></div>
      <div class="expense-break-row"><span>Last sign-in</span><b><?= $me['last_login_at'] ? h(fmt_dt($me['last_login_at'])) : '—' ?></b></div>
      <div class="expense-break-row"><span>Password last changed</span><b><?= $me['password_changed_at'] ? h(fmt_dt($me['password_changed_at'])) : 'Not recorded' ?></b></div>
      <div class="expense-break-row"><span>Pages you can open</span><b class="wrap"><?= h(implode(', ', array_map('ucfirst', array_keys(array_filter(PAGE_PERMISSIONS, fn($roles) => in_array(current_role(), $roles, true)))))) ?></b></div>
    </section>
  </div>
<?php elseif ($page === 'deleted'): ?>
  <?php
    $delType = (string)($_GET['type'] ?? '');
    $rows = $pdo->query("SELECT d.record_type, d.record_ref, d.summary, d.reason, d.deleted_at, d.data_json, u.username FROM deleted_records d LEFT JOIN users u ON u.id=d.deleted_by
                         UNION ALL SELECT 'Expense', '#' || e.original_id, e.description || ' · ৳' || printf('%.2f', e.amount) || ' · ' || e.expense_date, e.reason, e.deleted_at, NULL, u2.username FROM deleted_expenses e LEFT JOIN users u2 ON u2.id=e.deleted_by
                         ORDER BY deleted_at DESC LIMIT 300")->fetchAll();
    $types = array_values(array_unique(array_column($rows, 'record_type'))); sort($types);
    if ($delType !== '') $rows = array_values(array_filter($rows, fn($r) => $r['record_type'] === $delType));
  ?>
  <div class="page-heading"><div><div class="eyebrow">AUDIT · PHASE 8.2</div><h1>Deleted records</h1><p>Everything an administrator deleted, with the reason. The effects were undone when it was deleted; this list keeps a full copy for the record.</p></div></div>
  <section class="panel inventory-table-panel"><form method="get" class="table-filters"><input type="hidden" name="page" value="deleted"><select name="type" onchange="this.form.submit()"><option value="">All types</option><?php foreach ($types as $tp): ?><option <?= $delType === $tp ? 'selected' : '' ?>><?= h($tp) ?></option><?php endforeach; ?></select></form>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>DELETED</th><th>BY</th><th>TYPE</th><th>RECORD</th><th>DETAILS</th><th>REASON</th><th></th></tr></thead><tbody>
    <?php foreach ($rows as $r): ?><tr><td><?= h(fmt_dt($r['deleted_at'])) ?></td><td><?= h($r['username'] ?? '—') ?></td><td><?= h($r['record_type']) ?></td><td><b><?= h($r['record_ref']) ?></b></td><td class="wrap"><?= h($r['summary']) ?></td><td class="wrap"><?= h($r['reason']) ?></td><td><?php if ($r['data_json']): ?><details class="inline-edit"><summary>Full copy</summary><pre class="json-copy"><?= h($r['data_json']) ?></pre></details><?php endif; ?></td></tr><?php endforeach; ?>
    <?php if (!$rows): ?><tr><td colspan="7" class="no-results">Nothing has been deleted.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif ($page === 'health'): ?>
  <?php
    $writable = fn(string $d): bool => is_dir($d) && is_writable($d);
    $quick = (string)$pdo->query('PRAGMA quick_check')->fetchColumn();
    $checks = [
      ['PHP version', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=')],
      ['PDO SQLite extension', extension_loaded('pdo_sqlite') ? 'Loaded' : 'Missing', extension_loaded('pdo_sqlite')],
      ['mbstring extension', extension_loaded('mbstring') ? 'Loaded' : 'Missing (Bangla text may be cut incorrectly)', extension_loaded('mbstring')],
      ['SQLite version', (string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), version_compare((string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.27.0', '>=')],
      ['Database file', DB_FILE . ' (' . number_format(filesize(DB_FILE) / 1048576, 2) . ' MB)', is_file(DB_FILE)],
      ['Database integrity', $quick, $quick === 'ok'],
      ['Storage folder writable', STORAGE_DIR, $writable(STORAGE_DIR)],
      ['Backup folder writable', BACKUP_DIR, $writable(BACKUP_DIR)],
      ['Storage protected from web download', is_file(STORAGE_DIR . '/.htaccess') ? 'Apache rule present; start scripts use router.php' : 'Missing storage/.htaccess', is_file(STORAGE_DIR . '/.htaccess')],
      ['Application / schema version', APP_VERSION . ' / schema ' . (int)$pdo->query('PRAGMA user_version')->fetchColumn(), (int)$pdo->query('PRAGMA user_version')->fetchColumn() === SCHEMA_VERSION],
      ['Shop time zone', APP_TIMEZONE . ' · now ' . date('d M Y, h:i A'), true],
      ['Last downloaded backup', ($lb = last_backup($pdo, 'manual')) ? fmt_dt($lb['created_at']) : 'Never', $lb && utc_ts($lb['created_at']) > time() - 7 * 86400],
    ];
    $returnBug = $pdo->query("SELECT s.*, (SELECT COUNT(*) FROM sales_returns r WHERE r.sale_id=s.id AND r.refund_amount IS NULL) legacy_returns FROM sales s WHERE s.total>0.005 AND abs(s.paid+s.due-s.total)>0.01 ORDER BY s.id")->fetchAll();
    $negative = $pdo->query('SELECT name,stock_qty,unit FROM products WHERE active=1 AND stock_qty<-0.000001')->fetchAll();
    $batchDrift = $pdo->query('SELECT p.name,p.unit,p.stock_qty,SUM(b.quantity_remaining) batched FROM products p JOIN product_batches b ON b.product_id=p.id WHERE p.active=1 GROUP BY p.id HAVING batched>p.stock_qty+0.0001')->fetchAll();
    $dupBarcodes = $pdo->query("SELECT barcode,GROUP_CONCAT(name,', ') names,COUNT(*) n FROM products WHERE active=1 AND trim(barcode)<>'' GROUP BY barcode HAVING n>1")->fetchAll();
    $badBarcodes = array_filter($pdo->query("SELECT name,barcode FROM products WHERE active=1 AND trim(barcode)<>''")->fetchAll(), fn($r) => barcode_problem((string)$r['barcode']) !== '');
    $badPurchases = $pdo->query('SELECT purchase_no,subtotal,paid,due FROM purchases WHERE paid+due>subtotal+0.01 OR paid<0 OR due<0')->fetchAll();
    $migrations = $pdo->query('SELECT * FROM migration_history ORDER BY id DESC LIMIT 10')->fetchAll();
  ?>
  <div class="page-heading"><div><div class="eyebrow">SYSTEM HEALTH · PHASE 8</div><h1>System Health & Data Checks</h1><p>Technical checks and data-consistency checks. Run this after every update and after restoring a backup.</p></div></div>
  <section class="panel inventory-table-panel"><h3>System checks</h3><div class="table-scroll"><table class="data-table"><tbody><?php foreach ($checks as [$label, $value, $ok]): ?><tr><td><b><?= h($label) ?></b></td><td class="wrap"><?= h($value) ?></td><td><span class="tag <?= $ok ? 'green' : 'warning' ?>"><?= $ok ? 'OK' : 'CHECK' ?></span></td></tr><?php endforeach; ?></tbody></table></div></section>
  <section class="panel inventory-table-panel"><h3>Invoices whose paid + due does not equal the total (<?= count($returnBug) ?>)</h3>
    <p class="muted small">A Phase 6/7 bug set paid and due to ৳0 whenever a customer return was saved, so the customer's real due disappeared from the ledger. Check each invoice against the paper receipt or your memory, enter the correct split, and give a reason. The correction is recorded in the activity log.</p>
    <div class="table-scroll"><table class="data-table"><thead><tr><th>INVOICE</th><th>DATE</th><th>CUSTOMER</th><th>TOTAL NOW</th><th>PAID</th><th>DUE</th><th>PAID AT CHECKOUT</th><th>CORRECT TO</th></tr></thead><tbody>
    <?php foreach ($returnBug as $r): ?><tr><td><b><?= h($r['invoice_no']) ?></b><?= $r['legacy_returns'] ? '<small>has return from before Phase 8</small>' : '' ?></td><td><?= h(fmt_dt($r['created_at'], 'd M Y')) ?></td><td><?= h($r['customer_name']) ?><small><?= h($r['customer_phone']) ?></small></td><td><?= money((float)$r['total']) ?></td><td><?= money((float)$r['paid']) ?></td><td><?= money((float)$r['due']) ?></td><td><?= money((float)($r['initial_paid'] ?? 0)) ?></td>
      <td><form method="post" class="inline-form" onsubmit="return confirm('Save this correction for <?= h($r['invoice_no']) ?>?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="fix_sale_balance"><input type="hidden" name="sale_id" value="<?= (int)$r['id'] ?>">
        <input type="number" name="paid" step="0.01" min="0" placeholder="Paid" value="<?= h(number_format(min((float)$r['total'], (float)($r['initial_paid'] ?? 0)), 2, '.', '')) ?>" required><input type="number" name="due" step="0.01" min="0" placeholder="Due" value="<?= h(number_format(max(0, (float)$r['total'] - min((float)$r['total'], (float)($r['initial_paid'] ?? 0))), 2, '.', '')) ?>" required><input name="reason" placeholder="Reason" required><button class="btn secondary">Correct</button></form></td></tr><?php endforeach; ?>
    <?php if (!$returnBug): ?><tr><td colspan="8" class="no-results">✓ Every invoice balances (paid + due = total).</td></tr><?php endif; ?></tbody></table></div></section>
  <div class="products-layout">
    <section class="panel product-form-panel"><h3>Stock checks</h3>
      <?php if (!$negative && !$batchDrift): ?><p class="muted small">✓ No negative stock, and batch quantities do not exceed stock.</p><?php endif; ?>
      <?php foreach ($negative as $r): ?><div class="expense-break-row"><span>Negative stock: <?= h($r['name']) ?></span><b class="due-text"><?= h(qty_fmt((float)$r['stock_qty'])) ?> <?= h($r['unit']) ?></b></div><?php endforeach; ?>
      <?php foreach ($batchDrift as $r): ?><div class="expense-break-row"><span>Batches hold more than stock: <?= h($r['name']) ?><small class="block-small">usually from stock reduced before Phase 8. Expiry alerts may overstate this product.</small></span><b><?= h(qty_fmt((float)$r['batched'])) ?> vs <?= h(qty_fmt((float)$r['stock_qty'])) ?> <?= h($r['unit']) ?></b></div><?php endforeach; ?>
    </section>
    <section class="panel categories-panel"><h3>Barcode and purchase checks</h3>
      <?php if (!$dupBarcodes && !$badBarcodes && !$badPurchases): ?><p class="muted small">✓ No duplicate or invalid barcodes; purchase balances are consistent.</p><?php endif; ?>
      <?php foreach ($dupBarcodes as $r): ?><div class="expense-break-row"><span>Same barcode on <?= (int)$r['n'] ?> products: <?= h($r['names']) ?></span><b><?= h($r['barcode']) ?></b></div><?php endforeach; ?>
      <?php foreach ($badBarcodes as $r): ?><div class="expense-break-row"><span>Wrong check digit: <?= h($r['name']) ?></span><b><?= h($r['barcode']) ?></b></div><?php endforeach; ?>
      <?php foreach ($badPurchases as $r): ?><div class="expense-break-row"><span>Purchase paid + due exceeds total: <?= h($r['purchase_no']) ?></span><b><?= money((float)$r['paid']) ?> + <?= money((float)$r['due']) ?></b></div><?php endforeach; ?>
    </section>
  </div>
  <section class="panel inventory-table-panel"><h3>Upgrade history</h3><div class="table-scroll"><table class="data-table"><thead><tr><th>DATE</th><th>SCHEMA</th><th>APP VERSION</th><th>DETAILS</th></tr></thead><tbody><?php foreach ($migrations as $m): ?><tr><td><?= h(fmt_dt($m['applied_at'])) ?></td><td><?= (int)$m['version'] ?></td><td><?= h($m['app_version']) ?></td><td><?= h($m['description']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php else: ?>
  <div class="page-heading"><div><div class="eyebrow"><?= h(strtoupper(date('l, d M Y'))) ?></div><h1><?= h($t('welcome')) ?>, <?= h($settings['owner_name'] ?: 'Admin') ?> <span class="wave">✳</span></h1><p><?= h($t('overview')) ?> — <?= h($shopName) ?>.</p></div><?php if (can_page('settings')): ?><a class="btn primary" href="?page=settings">⚙ <?= h($t('settings')) ?></a><?php endif; ?></div>
  <div class="welcome-banner"><div><div class="banner-kicker">YOUR BUSINESS, IN ONE PLACE</div><h2><?= h($shopName) ?></h2><p><?= h($settings['tagline'] ?: 'সাধ্যের মাঝেই সেরা বাজার') ?></p><span class="banner-chip">✦ &nbsp;Your local business workspace is ready</span></div><div class="banner-art"><div class="art-circle c1"></div><div class="art-circle c2"></div><div class="art-leaf">✳</div></div></div>
  <div class="section-title"><div><h2><?= h($t('overview')) ?></h2><p>Live sales, profit, stock and customer balances from your local records.</p></div><span class="date-chip">◷ &nbsp;<?= date('d M Y') ?></span></div>
  <div class="metric-grid">
    <div class="metric-card"><div class="metric-top"><span><?= h($t('today_sales')) ?></span><span class="metric-icon mint">৳</span></div><strong>৳<?= number_format((float)$pdo->query("SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at)=localdate('now')")->fetchColumn(),2) ?></strong><small><i class="neutral-dot"></i> Today's completed sales</small></div>
    <?php if (is_admin()): ?><div class="metric-card"><div class="metric-top"><span><?= h($t('today_profit')) ?></span><span class="metric-icon lavender">↗</span></div><strong>৳<?= number_format(sum_of($pdo, "SELECT COALESCE(SUM(total),0) FROM sales WHERE localdate(created_at)=localdate('now')", []) - sum_of($pdo, "SELECT COALESCE(SUM(si.net_qty*si.unit_cost),0) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE localdate(s.created_at)=localdate('now')", []) - sum_of($pdo, "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=localdate('now')", []), 2) ?></strong><small><i class="neutral-dot"></i> Today's estimated net operating profit</small></div><?php endif; ?>
    <div class="metric-card"><div class="metric-top"><span><?= h($t('stock_items')) ?></span><span class="metric-icon peach">▣</span></div><strong><?= (int)$pdo->query('SELECT COUNT(*) FROM products WHERE active=1')->fetchColumn() ?></strong><small><i class="neutral-dot"></i> Active products in inventory</small></div>
    <div class="metric-card"><div class="metric-top"><span><?= h($t('customer_due')) ?></span><span class="metric-icon sky">♙</span></div><strong>৳<?= number_format((float)$pdo->query('SELECT COALESCE(SUM(due),0) FROM sales')->fetchColumn(),2) ?></strong><small><i class="neutral-dot"></i> Outstanding customer balances</small></div>
  </div>
  <div class="lower-grid">
    <section class="panel quick-panel"><div class="panel-head"><div><h3><?= h($t('quick_actions')) ?></h3><p>Shortcuts to your everyday work.</p></div><span class="panel-icon">✧</span></div>
      <div class="quick-grid"><?php if (can_page('sales')): ?><a class="quick-action" href="?page=sales"><span class="qa-icon mint">＋</span><b><?= h($t('new_sale')) ?></b><small>POS billing</small><em>OPEN POS →</em></a><?php endif; ?><a class="quick-action" href="?page=products"><span class="qa-icon peach">▣</span><b><?= h($t('add_product')) ?></b><small>Manage stock</small><em>OPEN PRODUCTS →</em></a><?php if (can_page('purchases')): ?><a class="quick-action" href="?page=purchases"><span class="qa-icon sky">↙</span><b><?= h($t('add_purchase')) ?></b><small>Supplier purchase</small><em>OPEN PURCHASES →</em></a><?php endif; ?><?php if (can_page('expenses')): ?><a class="quick-action" href="?page=expenses"><span class="qa-icon lavender">৳</span><b><?= h($t('record_expense')) ?></b><small>Track expenses</small><em>RECORD EXPENSE →</em></a><?php endif; ?></div>
    </section>
    <section class="panel activity-panel"><div class="panel-head"><div><h3><?= h($t('recent_activity')) ?></h3><p>Your latest system updates.</p></div><span class="panel-icon">◷</span></div>
      <?php if (!$activities): ?><div class="empty-state"><div>⌁</div><b><?= h($t('no_activity')) ?></b></div><?php else: ?><div class="activity-list"><?php foreach ($activities as $a): ?><div class="activity-item"><span class="activity-dot"></span><div><b><?= h($a['event']) ?></b><small><?= h(date('d M Y · h:i A', utc_ts($a['created_at']))) ?><?= ($a['username'] ?? '') !== '' ? ' · ' . h($a['username']) : '' ?></small></div></div><?php endforeach; ?></div><?php endif; ?>
    </section>
  </div>
  <div class="phase-note"><span>✦</span><div><b>Phase 8: staff permissions, accurate cash closing and scannable labels</b><p>Every action is now checked against your role and recorded under your name. Start each day from Daily cash closing and finish it there.</p></div><?php if (can_page('health')): ?><a href="?page=health">System health →</a><?php elseif (can_page('cashbook')): ?><a href="?page=cashbook">Cash closing →</a><?php endif; ?></div>
<?php endif; ?>
<footer>© <?= date('Y') ?> <?= h($shopName) ?> <span>Made for your business · Local & private</span></footer>
</div>
</main>
</div>
<?php endif; ?>
<script>
document.addEventListener('submit', function (e) {   // delete buttons: ask for the reason first
  const f = e.target; if (!f.matches || !f.matches('form.js-reason')) return;
  const r = prompt(f.dataset.prompt || 'Type the reason:');
  if (!r || !r.trim()) { e.preventDefault(); return; }
  f.querySelector('input[name=reason]').value = r.trim();
});
document.addEventListener('DOMContentLoaded',function(){
 const p=document.getElementById('pri'),ph=document.getElementById('prid');if(p&&ph)p.addEventListener('change',()=>ph.value=p.selectedOptions[0]?.dataset.purchase||'');
 const a=document.getElementById('sri'),ah=document.getElementById('srid');if(a&&ah)a.addEventListener('change',()=>ah.value=a.selectedOptions[0]?.dataset.sale||'');
});
</script></body></html>
