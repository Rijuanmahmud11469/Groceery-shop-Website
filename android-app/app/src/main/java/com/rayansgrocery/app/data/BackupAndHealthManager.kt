package com.rayansgrocery.app.data

import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.net.Uri
import android.os.Build
import java.io.File
import java.io.FileInputStream
import java.io.FileOutputStream
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

class BackupAndHealthManager(
    private val context: Context,
    private val dbHelper: GroceryDbHelper
) {
    val backupDir: File
        get() = File(context.filesDir, "backups").apply { if (!exists()) mkdirs() }

    private val dbFile: File
        get() = context.getDatabasePath(GroceryDbHelper.DB_NAME)

    fun listBackups(): List<BackupFileInfo> {
        val files = backupDir.listFiles { f -> f.isFile && f.name.endsWith(".sqlite") } ?: emptyArray()
        return files.sortedByDescending { it.lastModified() }.map { f ->
            val typeLabel = when {
                f.name.startsWith("auto-") -> "Daily automatic"
                f.name.startsWith("manual-") -> "Manual backup"
                f.name.startsWith("before-restore-") -> "Safety copy before restore"
                f.name.startsWith("pre-upgrade-") -> "Safety copy before upgrade"
                else -> "Other"
            }
            BackupFileInfo(f.name, typeLabel, f.length(), f.lastModified())
        }
    }

    fun createSnapshotFile(prefix: String): File {
        val stamp = SimpleDateFormat("yyyy-MM-dd_HH-mm-ss", Locale.US).apply {
            timeZone = DateUtils.DHAKA_TZ
        }.format(Date())
        var candidate = File(backupDir, "$prefix-$stamp.sqlite")
        var idx = 1
        while (candidate.exists()) {
            candidate = File(backupDir, "$prefix-$stamp-$idx.sqlite")
            idx++
        }
        val db = dbHelper.writableDatabase
        // Flush any WAL/pending state and copy cleanly
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            try {
                db.execSQL("VACUUM INTO '${candidate.absolutePath.replace("'", "''")}'")
                return candidate
            } catch (_: Throwable) {
                // Fallback to checkpoint + direct copy if SQLite version lacks VACUUM INTO
            }
        }
        db.rawQuery("PRAGMA wal_checkpoint(TRUNCATE)", null).close()
        dbFile.copyTo(candidate, overwrite = true)
        return candidate
    }

    fun ensureDailyAutoSnapshot(db: SQLiteDatabase) {
        val today = DateUtils.todayYmd()
        val hasToday = db.rawQuery(
            "SELECT COUNT(*) FROM backup_log WHERE backup_type='automatic' AND date(created_at, '+6 hours')=?",
            arrayOf(today)
        ).use { c -> c.moveToFirst() && c.getInt(0) > 0 }
        if (hasToday) return
        try {
            val file = createSnapshotFile("auto")
            db.execSQL(
                "INSERT INTO backup_log(filename,backup_type) VALUES(?, 'automatic')",
                arrayOf(file.name)
            )
            pruneAutoBackups()
        } catch (_: Throwable) {
            // Non-fatal
        }
    }

    private fun pruneAutoBackups() {
        val autos = (backupDir.listFiles { f -> f.isFile && f.name.startsWith("auto-") && f.name.endsWith(".sqlite") }
            ?: emptyArray()).sortedByDescending { it.lastModified() }
        if (autos.size > AppConstants.AUTO_BACKUP_KEEP) {
            autos.drop(AppConstants.AUTO_BACKUP_KEEP).forEach { it.delete() }
        }
    }

    fun restoreFromUri(uri: Uri, actingUser: String): String? {
        val tempFile = File(context.cacheDir, "restore_candidate_${System.currentTimeMillis()}.sqlite")
        return try {
            context.contentResolver.openInputStream(uri)?.use { input ->
                FileOutputStream(tempFile).use { output -> input.copyTo(output) }
            } ?: return "Could not open the selected backup file."

            if (!tempFile.exists() || tempFile.length() < 100) {
                return "Selected file is empty or unreadable."
            }
            val header = ByteArray(16)
            FileInputStream(tempFile).use { it.read(header) }
            val magic = String(header, Charsets.US_ASCII)
            if (!magic.startsWith("SQLite format 3")) {
                return "This file is not a valid SQLite database."
            }

            // Validate integrity, required Rayan's Grocery tables, and active admin
            val checkDb = SQLiteDatabase.openDatabase(tempFile.absolutePath, null, SQLiteDatabase.OPEN_READONLY)
            try {
                val integrity = checkDb.rawQuery("PRAGMA integrity_check", null).use { c ->
                    if (c.moveToFirst()) c.getString(0) else ""
                }
                if (integrity.lowercase(Locale.US) != "ok") {
                    return "Database integrity check failed: $integrity"
                }
                val tables = mutableSetOf<String>()
                checkDb.rawQuery("SELECT name FROM sqlite_master WHERE type='table'", null).use { c ->
                    while (c.moveToNext()) tables.add(c.getString(0))
                }
                val required = listOf("users", "settings", "products", "sales", "purchases", "expenses")
                if (!required.all { it in tables }) {
                    return "This SQLite file does not look like a Rayan's Grocery database."
                }
                val activeAdmins = checkDb.rawQuery(
                    "SELECT COUNT(*) FROM users WHERE (role='admin' OR role IS NULL) AND COALESCE(active,1)=1",
                    null
                ).use { c -> if (c.moveToFirst()) c.getInt(0) else 0 }
                if (activeAdmins < 1) {
                    return "Backup has no active administrator account."
                }
            } finally {
                checkDb.close()
            }

            // Safety copy before overwriting live DB
            createSnapshotFile("before-restore")
            dbHelper.close()

            // Remove journal/wal/shm siblings and copy validated DB into place
            val target = dbFile
            File("${target.absolutePath}-wal").delete()
            File("${target.absolutePath}-shm").delete()
            File("${target.absolutePath}-journal").delete()
            tempFile.copyTo(target, overwrite = true)

            // Reopen and upgrade schema if restored from an older Phase 6/7/8 version
            val reopened = dbHelper.writableDatabase
            val version = reopened.version
            if (version < AppConstants.SCHEMA_VERSION) {
                dbHelper.applyFullSchema(reopened, isNew = false, fromVersion = version)
                reopened.version = AppConstants.SCHEMA_VERSION
            }
            reopened.execSQL(
                "INSERT INTO activity_log(event,username) VALUES(?,?)",
                arrayOf("Database restored from backup (previous data saved in backups)", actingUser)
            )
            null
        } catch (e: Throwable) {
            "Restore failed: ${e.message ?: "Unknown error"}"
        } finally {
            tempFile.delete()
        }
    }

    fun lastBackupDate(db: SQLiteDatabase, type: String): String? {
        return db.rawQuery(
            "SELECT created_at FROM backup_log WHERE backup_type=? ORDER BY id DESC LIMIT 1",
            arrayOf(type)
        ).use { c -> if (c.moveToFirst()) c.getString(0) else null }
    }

    fun getHealthReport(db: SQLiteDatabase): HealthReport {
        val quick = db.rawQuery("PRAGMA quick_check", null).use { c ->
            if (c.moveToFirst()) c.getString(0) else "error"
        }
        val sqliteVer = db.rawQuery("SELECT sqlite_version()", null).use { c ->
            if (c.moveToFirst()) c.getString(0) else "?"
        }
        val dbSizeMb = if (dbFile.exists()) dbFile.length() / 1048576.0 else 0.0
        val schemaVer = db.version
        val lastManual = lastBackupDate(db, "manual")
        val manualRecent = lastManual != null &&
            (System.currentTimeMillis() - DateUtils.parseUtcSqlMillis(lastManual)) < 7L * 86400L * 1000L

        val checks = listOf(
            HealthCheckItem("Android OS / SDK", "API ${Build.VERSION.SDK_INT} (${Build.VERSION.RELEASE})", true),
            HealthCheckItem("SQLite engine version", sqliteVer, true),
            HealthCheckItem("Database file", "${dbFile.name} (${String.format(Locale.US, "%.2f", dbSizeMb)} MB)", dbFile.exists()),
            HealthCheckItem("Database integrity", quick, quick.equals("ok", ignoreCase = true)),
            HealthCheckItem("Backup folder writable", backupDir.absolutePath, backupDir.canWrite()),
            HealthCheckItem("App / schema version", "${AppConstants.APP_VERSION} / schema $schemaVer", schemaVer == AppConstants.SCHEMA_VERSION),
            HealthCheckItem("Shop time zone", "Asia/Dhaka · ${DateUtils.todayYmd()}", true),
            HealthCheckItem(
                "Last exported backup",
                lastManual?.let { DateUtils.formatUtcToDhaka(it) } ?: "Never",
                manualRecent
            )
        )

        val unbalanced = mutableListOf<Sale>()
        db.rawQuery(
            """
            SELECT s.*, COALESCE(u.username,'') AS uname
            FROM sales s LEFT JOIN users u ON u.id=s.user_id
            WHERE s.total>0.005 AND abs(s.paid+s.due-s.total)>0.01
            ORDER BY s.id
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                unbalanced.add(
                    Sale(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        invoiceNo = c.getString(c.getColumnIndexOrThrow("invoice_no")),
                        customerId = c.getLong(c.getColumnIndexOrThrow("customer_id")).takeIf { !c.isNull(c.getColumnIndexOrThrow("customer_id")) },
                        customerName = c.getString(c.getColumnIndexOrThrow("customer_name")),
                        customerPhone = c.getString(c.getColumnIndexOrThrow("customer_phone")),
                        subtotal = c.getDouble(c.getColumnIndexOrThrow("subtotal")),
                        discount = c.getDouble(c.getColumnIndexOrThrow("discount")),
                        total = c.getDouble(c.getColumnIndexOrThrow("total")),
                        paid = c.getDouble(c.getColumnIndexOrThrow("paid")),
                        initialPaid = c.getDouble(c.getColumnIndexOrThrow("initial_paid")),
                        due = c.getDouble(c.getColumnIndexOrThrow("due")),
                        paymentMethod = c.getString(c.getColumnIndexOrThrow("payment_method")),
                        note = c.getString(c.getColumnIndexOrThrow("note")),
                        username = c.getString(c.getColumnIndexOrThrow("uname")),
                        createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
                    )
                )
            }
        }

        val negativeStock = mutableListOf<Product>()
        db.rawQuery(
            "SELECT p.*, COALESCE(c.name,'Uncategorized') AS cname FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.active=1 AND p.stock_qty<-0.000001",
            null
        ).use { c ->
            while (c.moveToNext()) {
                negativeStock.add(
                    Product(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        name = c.getString(c.getColumnIndexOrThrow("name")),
                        sku = c.getString(c.getColumnIndexOrThrow("sku")),
                        barcode = c.getString(c.getColumnIndexOrThrow("barcode")),
                        categoryId = null,
                        categoryName = c.getString(c.getColumnIndexOrThrow("cname")),
                        unit = c.getString(c.getColumnIndexOrThrow("unit")),
                        purchasePrice = c.getDouble(c.getColumnIndexOrThrow("purchase_price")),
                        sellingPrice = c.getDouble(c.getColumnIndexOrThrow("selling_price")),
                        wholesalePrice = c.getDouble(c.getColumnIndexOrThrow("wholesale_price")),
                        stockQty = c.getDouble(c.getColumnIndexOrThrow("stock_qty")),
                        minStock = c.getDouble(c.getColumnIndexOrThrow("min_stock")),
                        expiryDate = c.getString(c.getColumnIndexOrThrow("expiry_date")),
                        notes = c.getString(c.getColumnIndexOrThrow("notes")),
                        active = true,
                        updatedAt = c.getString(c.getColumnIndexOrThrow("updated_at"))
                    )
                )
            }
        }

        val batchDrift = mutableListOf<BatchDriftItem>()
        db.rawQuery(
            """
            SELECT p.name, p.unit, p.stock_qty, SUM(b.quantity_remaining) AS batched
            FROM products p JOIN product_batches b ON b.product_id=p.id
            WHERE p.active=1 GROUP BY p.id HAVING batched > p.stock_qty + 0.0001
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                batchDrift.add(BatchDriftItem(c.getString(0), c.getString(1), c.getDouble(2), c.getDouble(3)))
            }
        }

        val dupBarcodes = mutableListOf<DuplicateBarcodeItem>()
        db.rawQuery(
            "SELECT barcode, GROUP_CONCAT(name, ', '), COUNT(*) n FROM products WHERE active=1 AND trim(barcode)<>'' GROUP BY barcode HAVING n>1",
            null
        ).use { c ->
            while (c.moveToNext()) {
                dupBarcodes.add(DuplicateBarcodeItem(c.getString(0), c.getString(1), c.getInt(2)))
            }
        }

        val invalidBarcodes = mutableListOf<Product>()
        db.rawQuery(
            "SELECT id, name, barcode, unit FROM products WHERE active=1 AND trim(barcode)<>''",
            null
        ).use { c ->
            while (c.moveToNext()) {
                val bc = c.getString(2)
                if (BarcodeUtils.barcodeProblem(bc).isNotEmpty()) {
                    invalidBarcodes.add(
                        Product(
                            id = c.getLong(0), name = c.getString(1), sku = "", barcode = bc,
                            categoryId = null, categoryName = "", unit = c.getString(3),
                            purchasePrice = 0.0, sellingPrice = 0.0, wholesalePrice = 0.0,
                            stockQty = 0.0, minStock = 0.0, expiryDate = null, notes = "",
                            active = true, updatedAt = ""
                        )
                    )
                }
            }
        }

        val badPurchases = mutableListOf<Purchase>()
        db.rawQuery(
            "SELECT id, purchase_no, supplier_name, subtotal, paid, due, payment_method, note, created_at FROM purchases WHERE paid+due>subtotal+0.01 OR paid<0 OR due<0",
            null
        ).use { c ->
            while (c.moveToNext()) {
                badPurchases.add(
                    Purchase(
                        id = c.getLong(0), purchaseNo = c.getString(1), supplierId = null,
                        supplierName = c.getString(2), subtotal = c.getDouble(3),
                        paid = c.getDouble(4), due = c.getDouble(5), paymentMethod = c.getString(6),
                        note = c.getString(7), username = "", createdAt = c.getString(8)
                    )
                )
            }
        }

        val migrations = mutableListOf<MigrationEntry>()
        db.rawQuery(
            "SELECT version, app_version, description, applied_at FROM migration_history ORDER BY id DESC LIMIT 10",
            null
        ).use { c ->
            while (c.moveToNext()) {
                migrations.add(MigrationEntry(c.getInt(0), c.getString(1), c.getString(2), c.getString(3)))
            }
        }

        return HealthReport(
            checks = checks,
            unbalancedSales = unbalanced,
            negativeStock = negativeStock,
            batchDrift = batchDrift,
            duplicateBarcodes = dupBarcodes,
            invalidBarcodes = invalidBarcodes,
            inconsistentPurchases = badPurchases,
            migrations = migrations
        )
    }
}
