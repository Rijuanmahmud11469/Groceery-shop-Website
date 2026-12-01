package com.rayansgrocery.app.data

import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import com.rayansgrocery.app.security.BCrypt

/**
 * Exact SQLite schema compatible with Rayan's Grocery PHP v8.2.0 (PRAGMA user_version = 10).
 * Using SQLiteOpenHelper directly (without Room metadata tables) ensures .sqlite backups can be
 * imported/exported seamlessly between the desktop PHP web app and this Android app.
 */
class GroceryDbHelper(context: Context) : SQLiteOpenHelper(
    context,
    DB_NAME,
    null,
    AppConstants.SCHEMA_VERSION
) {
    companion object {
        const val DB_NAME = "rayan_grocery.sqlite"
    }

    override fun onConfigure(db: SQLiteDatabase) {
        super.onConfigure(db)
        db.setForeignKeyConstraintsEnabled(true)
    }

    override fun onCreate(db: SQLiteDatabase) {
        applyFullSchema(db, isNew = true, fromVersion = 0)
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {
        applyFullSchema(db, isNew = false, fromVersion = oldVersion)
    }

    fun applyFullSchema(db: SQLiteDatabase, isNew: Boolean, fromVersion: Int) {
        db.beginTransaction()
        try {
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT 'admin',
                    active INTEGER NOT NULL DEFAULT 1,
                    must_change_password INTEGER NOT NULL DEFAULT 0,
                    last_login_at TEXT,
                    password_changed_at TEXT,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS settings (
                    id INTEGER PRIMARY KEY CHECK (id = 1),
                    shop_name TEXT NOT NULL,
                    tagline TEXT NOT NULL DEFAULT '',
                    owner_name TEXT NOT NULL DEFAULT '',
                    phone TEXT NOT NULL DEFAULT '',
                    address TEXT NOT NULL DEFAULT '',
                    currency TEXT NOT NULL DEFAULT 'BDT',
                    language TEXT NOT NULL DEFAULT 'en',
                    receipt_width TEXT NOT NULL DEFAULT '80',
                    receipt_margin_mm REAL NOT NULL DEFAULT 3,
                    receipt_font_pt REAL NOT NULL DEFAULT 9,
                    label_size TEXT NOT NULL DEFAULT 'a4-3x8',
                    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS activity_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    event TEXT NOT NULL,
                    user_id INTEGER,
                    username TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS categories (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL COLLATE NOCASE UNIQUE,
                    description TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS products (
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
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS customers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    phone TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS sales (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    invoice_no TEXT NOT NULL UNIQUE,
                    customer_id INTEGER,
                    customer_name TEXT NOT NULL DEFAULT 'Walk-in Customer',
                    customer_phone TEXT NOT NULL DEFAULT '',
                    subtotal REAL NOT NULL DEFAULT 0,
                    discount REAL NOT NULL DEFAULT 0,
                    total REAL NOT NULL DEFAULT 0,
                    paid REAL NOT NULL DEFAULT 0,
                    initial_paid REAL DEFAULT NULL,
                    due REAL NOT NULL DEFAULT 0,
                    payment_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS sale_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sale_id INTEGER NOT NULL,
                    product_id INTEGER,
                    product_name TEXT NOT NULL,
                    unit TEXT NOT NULL,
                    quantity REAL NOT NULL,
                    unit_price REAL NOT NULL,
                    unit_cost REAL NOT NULL DEFAULT 0,
                    line_total REAL NOT NULL,
                    batched_qty REAL,
                    FOREIGN KEY(sale_id) REFERENCES sales(id) ON DELETE CASCADE,
                    FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS suppliers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    phone TEXT NOT NULL DEFAULT '',
                    address TEXT NOT NULL DEFAULT '',
                    notes TEXT NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS purchases (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    purchase_no TEXT NOT NULL UNIQUE,
                    supplier_id INTEGER,
                    supplier_name TEXT NOT NULL,
                    subtotal REAL NOT NULL DEFAULT 0,
                    paid REAL NOT NULL DEFAULT 0,
                    due REAL NOT NULL DEFAULT 0,
                    payment_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS purchase_items (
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
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS supplier_payments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    supplier_id INTEGER NOT NULL,
                    purchase_id INTEGER,
                    amount REAL NOT NULL,
                    payment_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE CASCADE,
                    FOREIGN KEY(purchase_id) REFERENCES purchases(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS customer_receipts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    customer_id INTEGER,
                    customer_name TEXT NOT NULL,
                    customer_phone TEXT NOT NULL DEFAULT '',
                    amount REAL NOT NULL,
                    payment_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    user_id INTEGER,
                    sale_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS product_batches (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id INTEGER NOT NULL,
                    batch_code TEXT NOT NULL DEFAULT '',
                    source_type TEXT NOT NULL DEFAULT 'opening',
                    source_id INTEGER,
                    quantity_in REAL NOT NULL,
                    quantity_remaining REAL NOT NULL,
                    unit_cost REAL NOT NULL DEFAULT 0,
                    expiry_date TEXT,
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS stock_movements (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_id INTEGER NOT NULL,
                    movement_type TEXT NOT NULL,
                    quantity REAL NOT NULL,
                    unit_cost REAL NOT NULL DEFAULT 0,
                    reference_type TEXT NOT NULL DEFAULT '',
                    reference_id INTEGER,
                    note TEXT NOT NULL DEFAULT '',
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS purchase_returns (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    return_no TEXT NOT NULL UNIQUE,
                    purchase_id INTEGER NOT NULL,
                    supplier_id INTEGER,
                    total REAL NOT NULL,
                    note TEXT NOT NULL DEFAULT '',
                    due_credit REAL,
                    refund_amount REAL,
                    refund_method TEXT NOT NULL DEFAULT 'supplier_credit',
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(purchase_id) REFERENCES purchases(id),
                    FOREIGN KEY(supplier_id) REFERENCES suppliers(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS purchase_return_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    return_id INTEGER NOT NULL,
                    purchase_item_id INTEGER NOT NULL,
                    product_id INTEGER,
                    quantity REAL NOT NULL,
                    unit_cost REAL NOT NULL,
                    line_total REAL NOT NULL,
                    FOREIGN KEY(return_id) REFERENCES purchase_returns(id) ON DELETE CASCADE,
                    FOREIGN KEY(purchase_item_id) REFERENCES purchase_items(id),
                    FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS sales_returns (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    return_no TEXT NOT NULL UNIQUE,
                    sale_id INTEGER NOT NULL,
                    total REAL NOT NULL,
                    refund_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    due_credit REAL,
                    refund_amount REAL,
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY(sale_id) REFERENCES sales(id)
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS sales_return_items (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    return_id INTEGER NOT NULL,
                    sale_item_id INTEGER NOT NULL,
                    product_id INTEGER,
                    quantity REAL NOT NULL,
                    unit_price REAL NOT NULL,
                    line_total REAL NOT NULL,
                    FOREIGN KEY(return_id) REFERENCES sales_returns(id) ON DELETE CASCADE,
                    FOREIGN KEY(sale_item_id) REFERENCES sale_items(id),
                    FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE SET NULL
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS backup_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    filename TEXT NOT NULL,
                    backup_type TEXT NOT NULL DEFAULT 'manual',
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS cash_closings (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    closing_date TEXT NOT NULL UNIQUE,
                    opening_cash REAL NOT NULL DEFAULT 0,
                    cash_sales REAL NOT NULL DEFAULT 0,
                    due_collections REAL NOT NULL DEFAULT 0,
                    expenses REAL NOT NULL DEFAULT 0,
                    supplier_payments REAL NOT NULL DEFAULT 0,
                    sales_refunds REAL NOT NULL DEFAULT 0,
                    supplier_refunds REAL NOT NULL DEFAULT 0,
                    other_cash_in REAL NOT NULL DEFAULT 0,
                    other_cash_out REAL NOT NULL DEFAULT 0,
                    expected_cash REAL NOT NULL DEFAULT 0,
                    counted_cash REAL NOT NULL DEFAULT 0,
                    variance REAL NOT NULL DEFAULT 0,
                    note TEXT NOT NULL DEFAULT '',
                    closed_by INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS expenses (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    category TEXT NOT NULL,
                    description TEXT NOT NULL,
                    amount REAL NOT NULL,
                    payment_method TEXT NOT NULL DEFAULT 'cash',
                    note TEXT NOT NULL DEFAULT '',
                    expense_date TEXT NOT NULL,
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS login_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL,
                    success INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS cash_movements (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    movement_date TEXT NOT NULL,
                    movement_type TEXT NOT NULL,
                    direction TEXT NOT NULL CHECK(direction IN ('in','out')),
                    amount REAL NOT NULL CHECK(amount>0),
                    reason TEXT NOT NULL,
                    user_id INTEGER,
                    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS deleted_expenses (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    original_id INTEGER NOT NULL,
                    category TEXT NOT NULL,
                    description TEXT NOT NULL,
                    amount REAL NOT NULL,
                    payment_method TEXT NOT NULL,
                    note TEXT NOT NULL DEFAULT '',
                    expense_date TEXT NOT NULL,
                    original_created_at TEXT,
                    original_user_id INTEGER,
                    deleted_by INTEGER,
                    reason TEXT NOT NULL,
                    deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS deleted_records (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    record_type TEXT NOT NULL,
                    record_ref TEXT NOT NULL DEFAULT '',
                    summary TEXT NOT NULL DEFAULT '',
                    data_json TEXT NOT NULL,
                    reason TEXT NOT NULL,
                    deleted_by INTEGER,
                    deleted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )
            db.execSQL(
                """
                CREATE TABLE IF NOT EXISTS migration_history (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    version INTEGER NOT NULL,
                    app_version TEXT NOT NULL,
                    description TEXT NOT NULL,
                    applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                """.trimIndent()
            )

            // Ensure columns exist if upgrading an imported Phase 6/7/8 database
            if (!isNew) {
                ensureColumn(db, "users", "role", "TEXT NOT NULL DEFAULT 'admin'")
                ensureColumn(db, "users", "active", "INTEGER NOT NULL DEFAULT 1")
                ensureColumn(db, "users", "must_change_password", "INTEGER NOT NULL DEFAULT 0")
                ensureColumn(db, "users", "last_login_at", "TEXT")
                ensureColumn(db, "users", "password_changed_at", "TEXT")
                ensureColumn(db, "activity_log", "user_id", "INTEGER")
                ensureColumn(db, "activity_log", "username", "TEXT NOT NULL DEFAULT ''")
                ensureColumn(db, "sales", "initial_paid", "REAL DEFAULT NULL")
                db.execSQL("UPDATE sales SET initial_paid=paid WHERE initial_paid IS NULL")
                for (tbl in listOf(
                    "sales", "purchases", "supplier_payments", "customer_receipts",
                    "expenses", "stock_movements", "sales_returns", "purchase_returns", "product_batches"
                )) {
                    ensureColumn(db, tbl, "user_id", "INTEGER")
                }
                ensureColumn(db, "sales_returns", "due_credit", "REAL")
                ensureColumn(db, "sales_returns", "refund_amount", "REAL")
                ensureColumn(db, "purchase_returns", "due_credit", "REAL")
                ensureColumn(db, "purchase_returns", "refund_amount", "REAL")
                ensureColumn(db, "purchase_returns", "refund_method", "TEXT NOT NULL DEFAULT 'supplier_credit'")
                for (col in listOf("sales_refunds", "supplier_refunds", "other_cash_in", "other_cash_out")) {
                    ensureColumn(db, "cash_closings", col, "REAL NOT NULL DEFAULT 0")
                }
                ensureColumn(db, "settings", "receipt_width", "TEXT NOT NULL DEFAULT '80'")
                ensureColumn(db, "settings", "receipt_margin_mm", "REAL NOT NULL DEFAULT 3")
                ensureColumn(db, "settings", "receipt_font_pt", "REAL NOT NULL DEFAULT 9")
                ensureColumn(db, "settings", "label_size", "TEXT NOT NULL DEFAULT 'a4-3x8'")
                ensureColumn(db, "customer_receipts", "sale_id", "INTEGER")
                ensureColumn(db, "sale_items", "batched_qty", "REAL")
            }

            // Indexes
            val indexes = listOf(
                "CREATE INDEX IF NOT EXISTS idx_sales_created ON sales(created_at)",
                "CREATE INDEX IF NOT EXISTS idx_sale_items_sale ON sale_items(sale_id)",
                "CREATE INDEX IF NOT EXISTS idx_receipts_created ON customer_receipts(created_at)",
                "CREATE INDEX IF NOT EXISTS idx_supplier_payments_created ON supplier_payments(created_at)",
                "CREATE INDEX IF NOT EXISTS idx_movements_product ON stock_movements(product_id)",
                "CREATE INDEX IF NOT EXISTS idx_batches_product ON product_batches(product_id)",
                "CREATE INDEX IF NOT EXISTS idx_products_barcode ON products(barcode)",
                "CREATE INDEX IF NOT EXISTS idx_login_attempts ON login_attempts(username, created_at)",
                "CREATE INDEX IF NOT EXISTS idx_sales_return_items_item ON sales_return_items(sale_item_id)"
            )
            indexes.forEach { db.execSQL(it) }

            // Net sale lines view
            db.execSQL("DROP VIEW IF EXISTS v_sale_lines")
            db.execSQL(
                """
                CREATE VIEW v_sale_lines AS
                SELECT si.*, si.quantity - COALESCE((SELECT SUM(r.quantity) FROM sales_return_items r WHERE r.sale_item_id=si.id),0) AS net_qty
                FROM sale_items si
                """.trimIndent()
            )

            // Guarantee at least one active admin
            val userCount = scalarLong(db, "SELECT COUNT(*) FROM users")
            if (userCount > 0L && scalarLong(db, "SELECT COUNT(*) FROM users WHERE role='admin' AND active=1") == 0L) {
                db.execSQL("UPDATE users SET role='admin', active=1 WHERE id=(SELECT MIN(id) FROM users)")
            }

            // Default categories
            for (cat in AppConstants.DEFAULT_CATEGORIES) {
                db.execSQL("INSERT OR IGNORE INTO categories(name) VALUES(?)", arrayOf(cat))
            }

            // Default admin user
            if (scalarLong(db, "SELECT COUNT(*) FROM users") == 0L) {
                val hash = BCrypt.hashpw(AppConstants.DEFAULT_ADMIN_PASSWORD)
                db.execSQL(
                    "INSERT INTO users(username,password_hash,role,must_change_password) VALUES(?,?,'admin',1)",
                    arrayOf("admin", hash)
                )
            }

            // Default settings
            if (scalarLong(db, "SELECT COUNT(*) FROM settings") == 0L) {
                db.execSQL(
                    "INSERT INTO settings(id,shop_name,tagline,owner_name,currency,language) VALUES(1,?,?,?,?,?)",
                    arrayOf(AppConstants.APP_NAME, "সাধ্যের মাঝেই সেরা বাজার", "", "BDT", "en")
                )
            }

            db.execSQL(
                "INSERT INTO migration_history(version,app_version,description) VALUES(?,?,?)",
                arrayOf(
                    AppConstants.SCHEMA_VERSION,
                    AppConstants.APP_VERSION,
                    if (isNew) "New database created on Android" else "Upgraded from schema $fromVersion"
                )
            )
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
    }

    private fun ensureColumn(db: SQLiteDatabase, table: String, column: String, definition: String) {
        val cols = mutableSetOf<String>()
        db.rawQuery("PRAGMA table_info($table)", null).use { c ->
            val nameIdx = c.getColumnIndex("name")
            while (c.moveToNext()) {
                if (nameIdx >= 0) cols.add(c.getString(nameIdx))
            }
        }
        if (!cols.contains(column)) {
            db.execSQL("ALTER TABLE $table ADD COLUMN $column $definition")
        }
    }

    private fun scalarLong(db: SQLiteDatabase, sql: String): Long {
        db.rawQuery(sql, null).use { c ->
            return if (c.moveToFirst()) c.getLong(0) else 0L
        }
    }
}
