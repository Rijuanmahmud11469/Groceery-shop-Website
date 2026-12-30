<?php
/**
 * Rayan's Grocery — shared start-up: constants, modules, database and migrations.
 * Used by index.php (web pages) and automation.php (scheduled tasks run by the desktop app).
 */
declare(strict_types=1);
if (!defined('RG_APP')) define('RG_APP', true);

const APP_NAME = "Rayan's Grocery";
const APP_VERSION = '9.1.0';
const SCHEMA_VERSION = 11;            // PRAGMA user_version after all migrations have run
const APP_TIMEZONE = 'Asia/Dhaka';   // every business date (sales day, cash closing) uses this time zone
// The desktop app (Electron) keeps shop data in the computer's app-data folder and passes it in RG_STORAGE_DIR.
define('APP_ROOT', dirname(__DIR__));
define('STORAGE_DIR', rtrim((string)(getenv('RG_STORAGE_DIR') ?: APP_ROOT . '/storage'), '/\\'));
define('DB_FILE', STORAGE_DIR . '/rayan_grocery.sqlite');
define('BACKUP_DIR', STORAGE_DIR . '/backups');
define('IS_DESKTOP', getenv('RG_DESKTOP') === '1');

date_default_timezone_set(APP_TIMEZONE);
require __DIR__ . '/security.php';
require __DIR__ . '/accounting.php';
require __DIR__ . '/barcode.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/corrections.php';
require __DIR__ . '/planner.php';
require __DIR__ . '/automation.php';
require __DIR__ . '/planner_actions.php';
require __DIR__ . '/product_import.php';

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
function setting(): array { return db()->query('SELECT * FROM settings WHERE id=1')->fetch() ?: []; }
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
    // Schema 11: loans the shop took (lenders), important-date reminders, automation settings and log.
    $pdo->exec("CREATE TABLE IF NOT EXISTS loans (
      id INTEGER PRIMARY KEY AUTOINCREMENT, lender_name TEXT NOT NULL, lender_phone TEXT NOT NULL DEFAULT '',
      principal REAL NOT NULL CHECK(principal>0), received_date TEXT NOT NULL, received_method TEXT NOT NULL DEFAULT 'cash',
      instalment_amount REAL NOT NULL DEFAULT 0, frequency TEXT NOT NULL DEFAULT 'monthly', next_due_date TEXT,
      notes TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', user_id INTEGER,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS loan_payments (
      id INTEGER PRIMARY KEY AUTOINCREMENT, loan_id INTEGER NOT NULL, amount REAL NOT NULL CHECK(amount>0),
      payment_date TEXT NOT NULL, method TEXT NOT NULL DEFAULT 'cash', note TEXT NOT NULL DEFAULT '',
      previous_due_date TEXT, user_id INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(loan_id) REFERENCES loans(id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS reminders (
      id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, due_date TEXT NOT NULL, repeat_every TEXT NOT NULL DEFAULT 'none',
      notify_days_before INTEGER NOT NULL DEFAULT 3, contact_name TEXT NOT NULL DEFAULT '', contact_phone TEXT NOT NULL DEFAULT '',
      message TEXT NOT NULL DEFAULT '', amount REAL NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active',
      user_id INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS automation_log (
      id INTEGER PRIMARY KEY AUTOINCREMENT, task TEXT NOT NULL, status TEXT NOT NULL, message TEXT NOT NULL DEFAULT '',
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
    foreach (['loan_in', 'loan_out'] as $column) $add('cash_closings', $column, 'REAL NOT NULL DEFAULT 0');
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
