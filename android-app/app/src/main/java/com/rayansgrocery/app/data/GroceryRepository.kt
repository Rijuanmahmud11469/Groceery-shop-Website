package com.rayansgrocery.app.data

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.net.Uri
import com.rayansgrocery.app.security.BCrypt
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.util.Locale
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.min
import kotlin.math.roundToLong

sealed class RepoResult<out T> {
    data class Ok<T>(val data: T, val message: String = "") : RepoResult<T>()
    data class Err(val message: String) : RepoResult<Nothing>()
}

class GroceryRepository(context: Context) {
    private val appContext = context.applicationContext
    val dbHelper = GroceryDbHelper(appContext)
    val backupManager = BackupAndHealthManager(appContext, dbHelper)

    private val db: SQLiteDatabase
        get() = dbHelper.writableDatabase

    private fun round2(v: Double): Double = (v * 100.0).roundToLong() / 100.0
    private fun round4(v: Double): Double = (v * 10000.0).roundToLong() / 10000.0
    private fun round6(v: Double): Double = (v * 1000000.0).roundToLong() / 1000000.0

    private fun scalarDouble(sql: String, args: Array<String> = emptyArray()): Double {
        return db.rawQuery(sql, args).use { c -> if (c.moveToFirst()) c.getDouble(0) else 0.0 }
    }

    private fun scalarLong(sql: String, args: Array<String> = emptyArray()): Long {
        return db.rawQuery(sql, args).use { c -> if (c.moveToFirst()) c.getLong(0) else 0L }
    }

    private fun scalarString(sql: String, args: Array<String> = emptyArray()): String? {
        return db.rawQuery(sql, args).use { c -> if (c.moveToFirst() && !c.isNull(0)) c.getString(0) else null }
    }

    fun logEvent(user: UserAccount?, event: String) {
        val cv = ContentValues().apply {
            put("event", event)
            if (user != null) put("user_id", user.id) else putNull("user_id")
            put("username", user?.username ?: "")
        }
        db.insert("activity_log", null, cv)
    }

    // =========================================================================
    // AUTHENTICATION & STAFF
    // =========================================================================

    fun showDefaultAdminHint(): Boolean {
        val hash = scalarString("SELECT password_hash FROM users WHERE username='admin' AND active=1") ?: return false
        return BCrypt.checkpw(AppConstants.DEFAULT_ADMIN_PASSWORD, hash)
    }

    fun login(usernameRaw: String, password: String): RepoResult<UserAccount> {
        val username = usernameRaw.trim()
        if (username.isEmpty() || password.isEmpty()) {
            return RepoResult.Err("Enter your username and password.")
        }
        // Check lock: 5 failures in last 15 minutes
        val recentAttempts = mutableListOf<Int>()
        db.rawQuery(
            """
            SELECT success FROM login_attempts
            WHERE username=? AND datetime(created_at) >= datetime('now', '-${AppConstants.LOGIN_LOCK_MINUTES} minutes')
            ORDER BY id DESC LIMIT ${AppConstants.LOGIN_MAX_FAILURES}
            """.trimIndent(),
            arrayOf(username)
        ).use { c ->
            while (c.moveToNext()) recentAttempts.add(c.getInt(0))
        }
        if (recentAttempts.size >= AppConstants.LOGIN_MAX_FAILURES && recentAttempts.all { it == 0 }) {
            return RepoResult.Err("Too many failed sign-in attempts for this username. Wait ${AppConstants.LOGIN_LOCK_MINUTES} minutes.")
        }

        var foundUser: UserAccount? = null
        var storedHash = ""
        db.rawQuery("SELECT * FROM users WHERE username=?", arrayOf(username)).use { c ->
            if (c.moveToFirst()) {
                storedHash = c.getString(c.getColumnIndexOrThrow("password_hash"))
                foundUser = readUser(c)
            }
        }
        val pwOk = foundUser != null && BCrypt.checkpw(password, storedHash)
        if (pwOk && foundUser!!.active) {
            val cv = ContentValues().apply {
                put("username", username)
                put("success", 1)
            }
            db.insert("login_attempts", null, cv)

            val mustChange = foundUser!!.mustChangePassword || password == AppConstants.DEFAULT_ADMIN_PASSWORD
            val upd = ContentValues().apply {
                put("last_login_at", DateUtils.nowUtcSql())
                put("must_change_password", if (mustChange) 1 else 0)
            }
            db.update("users", upd, "id=?", arrayOf(foundUser!!.id.toString()))
            val updatedUser = foundUser!!.copy(mustChangePassword = mustChange)
            logEvent(updatedUser, "Signed in")
            backupManager.ensureDailyAutoSnapshot(db)
            return RepoResult.Ok(updatedUser)
        }

        val failCv = ContentValues().apply {
            put("username", username)
            put("success", 0)
        }
        db.insert("login_attempts", null, failCv)
        db.execSQL(
            "INSERT INTO activity_log(event,username) VALUES(?,?)",
            arrayOf("Failed sign-in attempt", username.take(64))
        )
        return if (pwOk) {
            RepoResult.Err("This account has been deactivated. Ask the shop administrator.")
        } else {
            RepoResult.Err("Invalid username or password.")
        }
    }

    fun refreshUser(userId: Long): UserAccount? {
        return db.rawQuery("SELECT * FROM users WHERE id=?", arrayOf(userId.toString())).use { c ->
            if (c.moveToFirst()) readUser(c) else null
        }
    }

    fun changeOwnPassword(
        actor: UserAccount,
        currentPassword: String,
        newPassword: String,
        confirmPassword: String
    ): RepoResult<UserAccount> {
        val hash = scalarString("SELECT password_hash FROM users WHERE id=?", arrayOf(actor.id.toString()))
            ?: return RepoResult.Err("Account not found.")
        if (!BCrypt.checkpw(currentPassword, hash)) return RepoResult.Err("Current password is incorrect.")
        if (newPassword.length < AppConstants.MIN_PASSWORD_LENGTH) {
            return RepoResult.Err("Password must be at least ${AppConstants.MIN_PASSWORD_LENGTH} characters.")
        }
        if (newPassword == AppConstants.DEFAULT_ADMIN_PASSWORD) {
            return RepoResult.Err("Choose a password other than the default one.")
        }
        if (newPassword != confirmPassword) return RepoResult.Err("New passwords do not match.")
        if (BCrypt.checkpw(newPassword, hash)) {
            return RepoResult.Err("The new password must be different from the current one.")
        }

        val newHash = BCrypt.hashpw(newPassword)
        val cv = ContentValues().apply {
            put("password_hash", newHash)
            put("must_change_password", 0)
            put("password_changed_at", DateUtils.nowUtcSql())
        }
        db.update("users", cv, "id=?", arrayOf(actor.id.toString()))
        val updated = actor.copy(mustChangePassword = false)
        logEvent(updated, "Changed own password")
        return RepoResult.Ok(updated, "Password changed successfully.")
    }

    fun getAllStaff(): List<UserAccount> {
        val list = mutableListOf<UserAccount>()
        db.rawQuery("SELECT * FROM users ORDER BY active DESC, id", null).use { c ->
            while (c.moveToNext()) list.add(readUser(c))
        }
        return list
    }

    fun saveStaff(actor: UserAccount, usernameRaw: String, tempPassword: String, role: Role): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_staff")) return RepoResult.Err("Permission denied.")
        val username = usernameRaw.trim()
        if (!Regex("""^[A-Za-z0-9_.\-]{3,32}$""").matches(username)) {
            return RepoResult.Err("Username must be 3–32 characters: letters, digits, dot, dash or underscore.")
        }
        if (tempPassword.length < AppConstants.MIN_PASSWORD_LENGTH) {
            return RepoResult.Err("Password must be at least ${AppConstants.MIN_PASSWORD_LENGTH} characters.")
        }
        if (tempPassword == AppConstants.DEFAULT_ADMIN_PASSWORD) {
            return RepoResult.Err("Choose a password other than the default one.")
        }
        if (scalarLong("SELECT COUNT(*) FROM users WHERE username=?", arrayOf(username)) > 0) {
            return RepoResult.Err("That username already exists.")
        }
        val cv = ContentValues().apply {
            put("username", username)
            put("password_hash", BCrypt.hashpw(tempPassword))
            put("role", role.dbValue)
            put("active", 1)
            put("must_change_password", 1)
        }
        db.insert("users", null, cv)
        logEvent(actor, "Staff account created: $username (${role.label})")
        return RepoResult.Ok(Unit, "Staff account created. They must choose their own password at first sign-in.")
    }

    fun updateStaff(actor: UserAccount, targetId: Long, newRole: Role, active: Boolean): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "update_staff")) return RepoResult.Err("Permission denied.")
        val target = refreshUser(targetId) ?: return RepoResult.Err("Staff account not found.")
        if (target.id == actor.id && (newRole != target.role || !active)) {
            return RepoResult.Err("You cannot change your own role or deactivate your own account.")
        }
        val wasActiveAdmin = target.role == Role.ADMIN && target.active
        if (wasActiveAdmin && (newRole != Role.ADMIN || !active)) {
            val otherAdmins = scalarLong(
                "SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?",
                arrayOf(targetId.toString())
            )
            if (otherAdmins == 0L) {
                return RepoResult.Err("The shop must keep at least one active administrator.")
            }
        }
        val cv = ContentValues().apply {
            put("role", newRole.dbValue)
            put("active", if (active) 1 else 0)
        }
        db.update("users", cv, "id=?", arrayOf(targetId.toString()))
        val changes = mutableListOf<String>()
        if (newRole != target.role) changes.add("role ${target.role.label} → ${newRole.label}")
        if (active != target.active) changes.add(if (active) "reactivated" else "deactivated")
        if (changes.isNotEmpty()) {
            logEvent(actor, "Staff account ${target.username}: ${changes.joinToString(", ")}")
        }
        return RepoResult.Ok(Unit, if (changes.isNotEmpty()) "Staff account updated." else "No changes to save.")
    }

    fun resetStaffPassword(actor: UserAccount, targetId: Long, tempPassword: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "reset_staff_password")) return RepoResult.Err("Permission denied.")
        val target = refreshUser(targetId) ?: return RepoResult.Err("Staff account not found.")
        if (target.id == actor.id) return RepoResult.Err("Change your own password from My account.")
        if (tempPassword.length < AppConstants.MIN_PASSWORD_LENGTH) {
            return RepoResult.Err("Password must be at least ${AppConstants.MIN_PASSWORD_LENGTH} characters.")
        }
        if (tempPassword == AppConstants.DEFAULT_ADMIN_PASSWORD) {
            return RepoResult.Err("Choose a password other than the default one.")
        }
        val cv = ContentValues().apply {
            put("password_hash", BCrypt.hashpw(tempPassword))
            put("must_change_password", 1)
            put("password_changed_at", DateUtils.nowUtcSql())
        }
        db.update("users", cv, "id=?", arrayOf(targetId.toString()))
        db.delete("login_attempts", "username=?", arrayOf(target.username))
        logEvent(actor, "Temporary password set for ${target.username}")
        return RepoResult.Ok(Unit, "Temporary password set for ${target.username}.")
    }

    fun getActivityLog(actor: UserAccount, filterUser: String = "", search: String = "", limit: Int = 200): List<ActivityEntry> {
        val sb = StringBuilder("SELECT id,event,username,created_at FROM activity_log WHERE 1=1")
        val args = mutableListOf<String>()
        if (actor.role != Role.ADMIN) {
            sb.append(" AND user_id=?")
            args.add(actor.id.toString())
        } else if (filterUser.isNotBlank()) {
            sb.append(" AND username=?")
            args.add(filterUser)
        }
        if (search.isNotBlank()) {
            sb.append(" AND event LIKE ?")
            args.add("%$search%")
        }
        sb.append(" ORDER BY id DESC LIMIT ?")
        args.add(limit.toString())
        val list = mutableListOf<ActivityEntry>()
        db.rawQuery(sb.toString(), args.toTypedArray()).use { c ->
            while (c.moveToNext()) {
                list.add(ActivityEntry(c.getLong(0), c.getString(1), c.getString(2), c.getString(3)))
            }
        }
        return list
    }

    // =========================================================================
    // SETTINGS & DASHBOARD
    // =========================================================================

    fun getSettings(): ShopSettings {
        return db.rawQuery("SELECT * FROM settings WHERE id=1", null).use { c ->
            if (!c.moveToFirst()) ShopSettings() else ShopSettings(
                shopName = c.getString(c.getColumnIndexOrThrow("shop_name")),
                tagline = c.getString(c.getColumnIndexOrThrow("tagline")),
                ownerName = c.getString(c.getColumnIndexOrThrow("owner_name")),
                phone = c.getString(c.getColumnIndexOrThrow("phone")),
                address = c.getString(c.getColumnIndexOrThrow("address")),
                currency = c.getString(c.getColumnIndexOrThrow("currency")),
                language = c.getString(c.getColumnIndexOrThrow("language")),
                receiptWidth = c.getString(c.getColumnIndexOrThrow("receipt_width")),
                receiptMarginMm = c.getDouble(c.getColumnIndexOrThrow("receipt_margin_mm")),
                receiptFontPt = c.getDouble(c.getColumnIndexOrThrow("receipt_font_pt")),
                labelSize = c.getString(c.getColumnIndexOrThrow("label_size"))
            )
        }
    }

    fun saveSettings(actor: UserAccount, s: ShopSettings): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_settings")) return RepoResult.Err("Permission denied.")
        val cv = ContentValues().apply {
            put("shop_name", s.shopName.trim().ifEmpty { AppConstants.APP_NAME }.take(120))
            put("tagline", s.tagline.trim().take(200))
            put("owner_name", s.ownerName.trim().take(120))
            put("phone", s.phone.trim().take(40))
            put("address", s.address.trim().take(400))
            put("currency", if (s.currency in listOf("BDT", "USD")) s.currency else "BDT")
            put("language", if (s.language in listOf("en", "bn")) s.language else "en")
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("settings", cv, "id=1", null)
        logEvent(actor, "Shop profile updated")
        return RepoResult.Ok(Unit, "Shop settings saved successfully.")
    }

    fun savePrintSettings(
        actor: UserAccount,
        receiptWidth: String,
        marginMm: Double,
        fontPt: Double,
        labelSize: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_print_settings")) return RepoResult.Err("Permission denied.")
        if (receiptWidth !in listOf("58", "80", "a4") || marginMm !in 0.0..10.0 || fontPt !in 7.0..14.0) {
            return RepoResult.Err("Check receipt width, margin (0–10 mm), and font size (7–14 pt).")
        }
        val cv = ContentValues().apply {
            put("receipt_width", receiptWidth)
            put("receipt_margin_mm", marginMm)
            put("receipt_font_pt", fontPt)
            put("label_size", labelSize)
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("settings", cv, "id=1", null)
        logEvent(actor, "Printing settings updated: receipt $receiptWidth, labels $labelSize")
        return RepoResult.Ok(Unit, "Printing settings saved.")
    }

    fun toggleLanguage(actor: UserAccount): String {
        val current = getSettings().language
        val next = if (current == "en") "bn" else "en"
        val cv = ContentValues().apply {
            put("language", next)
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("settings", cv, "id=1", null)
        return next
    }

    fun getDashboardOverview(actor: UserAccount): DashboardOverview {
        val today = DateUtils.todayYmd()
        val todaySales = scalarDouble("SELECT COALESCE(SUM(total),0) FROM sales WHERE date(created_at, '+6 hours')=?", arrayOf(today))
        val todayCogs = scalarDouble(
            "SELECT COALESCE(SUM(si.net_qty*si.unit_cost),0) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE date(s.created_at, '+6 hours')=?",
            arrayOf(today)
        )
        val todayExpenses = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=?", arrayOf(today))
        val stockItems = scalarLong("SELECT COUNT(*) FROM products WHERE active=1").toInt()
        val customerDue = scalarDouble("SELECT COALESCE(SUM(due),0) FROM sales")
        val activities = getActivityLog(actor, limit = 6)

        val backupNotice = if (actor.role == Role.ADMIN) {
            val lastManual = backupManager.lastBackupDate(db, "manual")
            if (lastManual == null || (System.currentTimeMillis() - DateUtils.parseUtcSqlMillis(lastManual)) > 7L * 86400L * 1000L) {
                "No backup has been exported in the last 7 days. Export one from Backup & Recovery."
            } else null
        } else null

        return DashboardOverview(
            todaySales = todaySales,
            todayProfit = todaySales - todayCogs - todayExpenses,
            stockItems = stockItems,
            customerDue = customerDue,
            recentActivities = activities,
            backupNotice = backupNotice
        )
    }

    // =========================================================================
    // PRODUCTS, CATEGORIES & BARCODES
    // =========================================================================

    fun getCategories(): List<Category> {
        val list = mutableListOf<Category>()
        db.rawQuery(
            "SELECT c.id, c.name, c.description, (SELECT COUNT(*) FROM products p WHERE p.category_id=c.id AND p.active=1) AS cnt FROM categories c ORDER BY c.name",
            null
        ).use { c ->
            while (c.moveToNext()) list.add(Category(c.getLong(0), c.getString(1), c.getString(2), c.getInt(3)))
        }
        return list
    }

    fun saveCategory(actor: UserAccount, nameRaw: String, description: String = ""): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_category")) return RepoResult.Err("Permission denied.")
        val name = nameRaw.trim()
        if (name.isEmpty() || name.length > 80) return RepoResult.Err("Enter a category name (max 80 characters).")
        if (scalarLong("SELECT COUNT(*) FROM categories WHERE name=? COLLATE NOCASE", arrayOf(name)) > 0) {
            return RepoResult.Err("That category already exists.")
        }
        val cv = ContentValues().apply {
            put("name", name)
            put("description", description.trim())
        }
        db.insert("categories", null, cv)
        logEvent(actor, "Category added: $name")
        return RepoResult.Ok(Unit, "Category added successfully.")
    }

    fun updateCategory(actor: UserAccount, id: Long, newNameRaw: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "update_category")) return RepoResult.Err("Permission denied.")
        val name = newNameRaw.trim()
        if (name.isEmpty() || name.length > 80) return RepoResult.Err("Enter a category name (max 80 characters).")
        val oldName = scalarString("SELECT name FROM categories WHERE id=?", arrayOf(id.toString()))
            ?: return RepoResult.Err("Category not found.")
        val dup = scalarLong("SELECT COUNT(*) FROM categories WHERE name=? COLLATE NOCASE AND id<>?", arrayOf(name, id.toString()))
        if (dup > 0) return RepoResult.Err("That category name is already used.")
        val cv = ContentValues().apply { put("name", name) }
        db.update("categories", cv, "id=?", arrayOf(id.toString()))
        logEvent(actor, "Category renamed: \"$oldName\" → \"$name\"")
        return RepoResult.Ok(Unit, "Category renamed.")
    }

    fun deleteCategory(actor: UserAccount, id: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_category")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val old = db.rawQuery("SELECT * FROM categories WHERE id=?", arrayOf(id.toString())).use { c ->
            if (!c.moveToFirst()) null else mapOf(
                "id" to c.getLong(0), "name" to c.getString(1), "description" to c.getString(2)
            )
        } ?: return RepoResult.Err("Category not found.")
        val activeCnt = scalarLong("SELECT COUNT(*) FROM products WHERE category_id=? AND active=1", arrayOf(id.toString()))
        if (activeCnt > 0) return RepoResult.Err("Cannot delete category with $activeCnt active product(s).")

        db.beginTransaction()
        try {
            archiveDeletedRecord(actor, "Category", "#$id", old["name"].toString(), JSONObject(old).toString(), reason)
            db.delete("categories", "id=?", arrayOf(id.toString()))
            logEvent(actor, "Category deleted: ${old["name"]}. Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Category deleted.")
    }

    fun getProducts(query: String = "", categoryId: Long = 0L, onlyInStock: Boolean = false, active: Boolean = true): List<Product> {
        val sb = StringBuilder(
            """
            SELECT p.*, COALESCE(c.name, 'Uncategorized') AS cname
            FROM products p LEFT JOIN categories c ON c.id=p.category_id
            WHERE p.active=?
            """.trimIndent()
        )
        val args = mutableListOf(if (active) "1" else "0")
        if (onlyInStock) sb.append(" AND p.stock_qty > 0")
        if (query.isNotBlank()) {
            sb.append(" AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)")
            val q = "%${query.trim()}%"
            args.add(q); args.add(q); args.add(q)
        }
        if (categoryId > 0L) {
            sb.append(" AND p.category_id=?")
            args.add(categoryId.toString())
        }
        sb.append(if (active) " ORDER BY p.name COLLATE NOCASE" else " ORDER BY p.updated_at DESC LIMIT 100")
        val list = mutableListOf<Product>()
        db.rawQuery(sb.toString(), args.toTypedArray()).use { c ->
            while (c.moveToNext()) list.add(readProduct(c))
        }
        return list
    }

    fun getProductById(id: Long): Product? {
        return db.rawQuery(
            "SELECT p.*, COALESCE(c.name,'Uncategorized') AS cname FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.id=?",
            arrayOf(id.toString())
        ).use { c -> if (c.moveToFirst()) readProduct(c) else null }
    }

    fun saveProduct(
        actor: UserAccount,
        id: Long?,
        nameRaw: String,
        skuRaw: String,
        barcodeRaw: String,
        categoryId: Long?,
        unit: String,
        purchasePriceInput: Double,
        sellingPriceInput: Double,
        wholesalePriceInput: Double,
        stockQty: Double,
        minStock: Double,
        expiryDateRaw: String?,
        notesRaw: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_product")) return RepoResult.Err("Permission denied.")
        val name = nameRaw.trim()
        val sku = skuRaw.trim()
        val barcode = barcodeRaw.trim()
        val expiry = expiryDateRaw?.trim()?.ifEmpty { null }
        val notes = notesRaw.trim()

        val existing = if (id != null && id > 0) getProductById(id) else null
        if (id != null && id > 0 && (existing == null || !existing.active)) {
            return RepoResult.Err("Product not found.")
        }

        val purchasePrice = if (existing != null && actor.role != Role.ADMIN) existing.purchasePrice else purchasePriceInput
        val sellingPrice = if (existing != null && actor.role != Role.ADMIN) existing.sellingPrice else sellingPriceInput
        val wholesalePrice = if (existing != null && actor.role != Role.ADMIN) existing.wholesalePrice else wholesalePriceInput

        if (name.isEmpty() || name.length > 120 ||
            AppConstants.UNITS.none { it.first == unit } ||
            minOf(purchasePrice, sellingPrice, wholesalePrice, stockQty, minStock) < 0.0
        ) {
            return RepoResult.Err("Check product name, unit, prices and quantities. Values cannot be negative.")
        }
        if (expiry != null && !DateUtils.isValidYmd(expiry)) {
            return RepoResult.Err("Enter a valid expiry date (YYYY-MM-DD).")
        }
        val bcProblem = BarcodeUtils.barcodeProblem(barcode)
        if (bcProblem.isNotEmpty()) return RepoResult.Err(bcProblem)

        if (barcode.isNotEmpty()) {
            val other = scalarString(
                "SELECT name FROM products WHERE active=1 AND barcode=? AND id<>?",
                arrayOf(barcode, (id ?: 0L).toString())
            )
            if (other != null) return RepoResult.Err("That BARCODE is already used by \"$other\".")
        }
        if (sku.isNotEmpty()) {
            val other = scalarString(
                "SELECT name FROM products WHERE active=1 AND sku=? AND id<>?",
                arrayOf(sku, (id ?: 0L).toString())
            )
            if (other != null) return RepoResult.Err("That SKU is already used by \"$other\".")
        }

        db.beginTransaction()
        try {
            val cv = ContentValues().apply {
                put("name", name)
                put("sku", sku)
                put("barcode", barcode)
                if (categoryId != null && categoryId > 0) put("category_id", categoryId) else putNull("category_id")
                put("unit", unit)
                put("purchase_price", purchasePrice)
                put("selling_price", sellingPrice)
                put("wholesale_price", wholesalePrice)
                put("stock_qty", stockQty)
                put("min_stock", minStock)
                if (expiry != null) put("expiry_date", expiry) else putNull("expiry_date")
                put("notes", notes)
                put("updated_at", DateUtils.nowUtcSql())
            }
            if (existing != null) {
                db.update("products", cv, "id=?", arrayOf(existing.id.toString()))
                val delta = round6(stockQty - existing.stockQty)
                if (abs(delta) > AppConstants.EPS) {
                    recordMovement(
                        actor, existing.id, if (delta > 0) "edit_adjust_in" else "edit_adjust_out",
                        abs(delta), purchasePrice, "product_edit", null, "Stock changed on product form"
                    )
                    if (delta > 0) {
                        insertBatch(actor, existing.id, "EDIT-${DateUtils.todayCompact()}", "adjustment", null, delta, purchasePrice, expiry)
                    } else {
                        consumeBatches(existing.id, abs(delta))
                    }
                }
                logEvent(actor, "Product updated: $name")
            } else {
                val newId = db.insert("products", null, cv)
                if (stockQty > AppConstants.EPS) {
                    recordMovement(actor, newId, "opening_in", stockQty, purchasePrice, "opening", null, "Opening stock")
                    insertBatch(actor, newId, "OPEN-$newId", "opening", null, stockQty, purchasePrice, expiry)
                }
                logEvent(actor, "Product added: $name (opening stock ${DateUtils.qtyFmt(stockQty)} $unit)")
            }
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        val msg = if (existing != null) {
            "Product updated." + if (actor.role != Role.ADMIN) " Prices are locked for your role." else ""
        } else "Product added successfully."
        return RepoResult.Ok(Unit, msg)
    }

    fun archiveProduct(actor: UserAccount, productId: Long): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_product")) return RepoResult.Err("Permission denied.")
        val p = getProductById(productId) ?: return RepoResult.Err("Product not found.")
        val cv = ContentValues().apply {
            put("active", 0)
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("products", cv, "id=?", arrayOf(productId.toString()))
        logEvent(actor, "Product archived: ${p.name}")
        return RepoResult.Ok(Unit, "Product archived.")
    }

    fun restoreProduct(actor: UserAccount, productId: Long): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "restore_product")) return RepoResult.Err("Permission denied.")
        val p = getProductById(productId) ?: return RepoResult.Err("Product not found.")
        if (p.active) return RepoResult.Err("Product is already active.")
        if (p.barcode.isNotEmpty()) {
            val dup = scalarString("SELECT name FROM products WHERE active=1 AND barcode=?", arrayOf(p.barcode))
            if (dup != null) return RepoResult.Err("Cannot restore: barcode ${p.barcode} is now used by \"$dup\".")
        }
        if (p.sku.isNotEmpty()) {
            val dup = scalarString("SELECT name FROM products WHERE active=1 AND sku=?", arrayOf(p.sku))
            if (dup != null) return RepoResult.Err("Cannot restore: SKU ${p.sku} is now used by \"$dup\".")
        }
        val cv = ContentValues().apply {
            put("active", 1)
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("products", cv, "id=?", arrayOf(productId.toString()))
        logEvent(actor, "Product restored: ${p.name}")
        return RepoResult.Ok(Unit, "${p.name} restored.")
    }

    fun generateMissingBarcodes(actor: UserAccount): RepoResult<Int> {
        if (!Permissions.canAction(actor.role, "generate_barcodes")) return RepoResult.Err("Permission denied.")
        val ids = mutableListOf<Long>()
        db.rawQuery("SELECT id FROM products WHERE active=1 AND trim(barcode)='' ORDER BY id", null).use { c ->
            while (c.moveToNext()) ids.add(c.getLong(0))
        }
        var count = 0
        db.beginTransaction()
        try {
            for (pid in ids) {
                val code = BarcodeUtils.instoreEan13(pid)
                if (scalarLong("SELECT COUNT(*) FROM products WHERE barcode=?", arrayOf(code)) == 0L) {
                    val cv = ContentValues().apply {
                        put("barcode", code)
                        put("updated_at", DateUtils.nowUtcSql())
                    }
                    db.update("products", cv, "id=?", arrayOf(pid.toString()))
                    count++
                }
            }
            logEvent(actor, "In-store barcodes generated for $count product(s)")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        val msg = if (count > 0) "In-store EAN-13 barcodes created for $count product(s)." else "Every active product already has a barcode."
        return RepoResult.Ok(count, msg)
    }

    fun savePricing(actor: UserAccount, productId: Long, newPrice: Double): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_pricing")) return RepoResult.Err("Permission denied.")
        val p = getProductById(productId) ?: return RepoResult.Err("Product not found.")
        if (newPrice < 0) return RepoResult.Err("Selling price cannot be negative.")
        val cv = ContentValues().apply {
            put("selling_price", round2(newPrice))
            put("updated_at", DateUtils.nowUtcSql())
        }
        db.update("products", cv, "id=?", arrayOf(productId.toString()))
        logEvent(actor, "Selling price changed: ${p.name} ${DateUtils.money(p.sellingPrice)} → ${DateUtils.money(newPrice)}")
        return RepoResult.Ok(Unit, "Selling price updated. Earlier invoices keep their original price.")
    }

    // =========================================================================
    // POS & INVOICES
    // =========================================================================

    fun checkout(
        actor: UserAccount,
        cart: List<CartItem>,
        customerNameRaw: String,
        customerPhoneRaw: String,
        discountInput: Double,
        paidInput: Double,
        paymentMethod: PaymentMethod,
        noteRaw: String
    ): RepoResult<Long> {
        if (!Permissions.canAction(actor.role, "checkout")) return RepoResult.Err("Permission denied.")
        if (cart.isEmpty()) return RepoResult.Err("Cart is empty.")
        if (discountInput < 0 || paidInput < 0) return RepoResult.Err("Discount and received amount cannot be negative.")

        val customerName = customerNameRaw.trim().ifEmpty { "Walk-in Customer" }
        val customerPhone = customerPhoneRaw.trim()
        val note = noteRaw.trim()

        db.beginTransaction()
        try {
            var subtotal = 0.0
            val validated = mutableListOf<Triple<Product, Double, Double>>()
            for (item in cart) {
                if (item.qty <= 0) throw IllegalArgumentException("Invalid quantity for ${item.product.name}.")
                val fresh = getProductById(item.product.id)
                    ?: throw IllegalArgumentException("${item.product.name} is unavailable.")
                if (!fresh.active) throw IllegalArgumentException("${fresh.name} is archived.")
                if (item.qty > fresh.stockQty + 0.0000001) {
                    throw IllegalArgumentException("Insufficient stock for ${fresh.name}. Available: ${DateUtils.qtyFmt(fresh.stockQty)} ${fresh.unit}.")
                }
                val line = round2(item.qty * fresh.sellingPrice)
                subtotal += line
                validated.add(Triple(fresh, item.qty, line))
            }
            subtotal = round2(subtotal)
            val discount = round2(discountInput)
            if (discount > subtotal) throw IllegalArgumentException("Discount cannot exceed subtotal.")
            val total = round2(subtotal - discount)
            if (paidInput > total + 0.001) throw IllegalArgumentException("Paid amount cannot exceed invoice total.")
            val paid = round2(min(paidInput, total))
            val due = round2(total - paid)
            if (due > 0 && customerName == "Walk-in Customer") {
                throw IllegalArgumentException("Enter the customer name (and phone) for a credit sale with unpaid balance.")
            }

            var customerId: Long? = null
            if (customerPhone.isNotEmpty()) {
                customerId = scalarString("SELECT id FROM customers WHERE phone=? ORDER BY id LIMIT 1", arrayOf(customerPhone))?.toLongOrNull()
            }
            if (customerId == null && customerName != "Walk-in Customer") {
                val cCv = ContentValues().apply {
                    put("name", customerName)
                    put("phone", customerPhone)
                }
                customerId = db.insert("customers", null, cCv)
            }

            val invoiceNo = nextDocNo("sales", "invoice_no", "RG-${DateUtils.todayCompact()}-")
            val saleCv = ContentValues().apply {
                put("invoice_no", invoiceNo)
                if (customerId != null) put("customer_id", customerId) else putNull("customer_id")
                put("customer_name", customerName)
                put("customer_phone", customerPhone)
                put("subtotal", subtotal)
                put("discount", discount)
                put("total", total)
                put("paid", paid)
                put("initial_paid", paid)
                put("due", due)
                put("payment_method", paymentMethod.dbValue)
                put("note", note)
                put("user_id", actor.id)
            }
            val saleId = db.insert("sales", null, saleCv)

            for ((pr, qty, line) in validated) {
                val itemCv = ContentValues().apply {
                    put("sale_id", saleId)
                    put("product_id", pr.id)
                    put("product_name", pr.name)
                    put("unit", pr.unit)
                    put("quantity", qty)
                    put("unit_price", pr.sellingPrice)
                    put("unit_cost", pr.purchasePrice)
                    put("line_total", line)
                }
                val lineId = db.insert("sale_items", null, itemCv)
                db.execSQL(
                    "UPDATE products SET stock_qty=stock_qty-?, updated_at=? WHERE id=?",
                    arrayOf(qty, DateUtils.nowUtcSql(), pr.id)
                )
                val taken = consumeBatches(pr.id, qty)
                db.execSQL("UPDATE sale_items SET batched_qty=? WHERE id=?", arrayOf(taken, lineId))
                recordMovement(actor, pr.id, "sale_out", qty, pr.purchasePrice, "sale", saleId, invoiceNo)
            }

            logEvent(actor, "Sale completed: $invoiceNo ${DateUtils.money(total)} (${paymentMethod.label}${if (due > 0) ", due ${DateUtils.money(due)}" else ""})")
            db.setTransactionSuccessful()
            return RepoResult.Ok(saleId, "Sale $invoiceNo saved.")
        } catch (e: IllegalArgumentException) {
            return RepoResult.Err(e.message ?: "Checkout failed.")
        } finally {
            db.endTransaction()
        }
    }

    fun getRecentSales(limit: Int = 50): List<Sale> {
        val list = mutableListOf<Sale>()
        db.rawQuery(
            "SELECT s.*, COALESCE(u.username,'—') AS uname FROM sales s LEFT JOIN users u ON u.id=s.user_id ORDER BY s.id DESC LIMIT ?",
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) list.add(readSale(c))
        }
        return list
    }

    fun getSaleDetails(saleId: Long): Triple<Sale, List<SaleItem>, List<SaleReturnRef>>? {
        val sale = db.rawQuery(
            "SELECT s.*, COALESCE(u.username,'—') AS uname FROM sales s LEFT JOIN users u ON u.id=s.user_id WHERE s.id=?",
            arrayOf(saleId.toString())
        ).use { c -> if (c.moveToFirst()) readSale(c) else null } ?: return null

        val items = mutableListOf<SaleItem>()
        db.rawQuery("SELECT * FROM sale_items WHERE sale_id=? ORDER BY id", arrayOf(saleId.toString())).use { c ->
            while (c.moveToNext()) {
                items.add(
                    SaleItem(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        saleId = c.getLong(c.getColumnIndexOrThrow("sale_id")),
                        productId = c.getColumnIndexOrThrow("product_id").let { idx -> if (c.isNull(idx)) null else c.getLong(idx) },
                        productName = c.getString(c.getColumnIndexOrThrow("product_name")),
                        unit = c.getString(c.getColumnIndexOrThrow("unit")),
                        quantity = c.getDouble(c.getColumnIndexOrThrow("quantity")),
                        unitPrice = c.getDouble(c.getColumnIndexOrThrow("unit_price")),
                        unitCost = c.getDouble(c.getColumnIndexOrThrow("unit_cost")),
                        lineTotal = c.getDouble(c.getColumnIndexOrThrow("line_total")),
                        batchedQty = c.getColumnIndexOrThrow("batched_qty").let { idx -> if (c.isNull(idx)) null else c.getDouble(idx) }
                    )
                )
            }
        }

        val returns = mutableListOf<SaleReturnRef>()
        db.rawQuery(
            "SELECT return_no, total, created_at FROM sales_returns WHERE sale_id=? ORDER BY id",
            arrayOf(saleId.toString())
        ).use { c ->
            while (c.moveToNext()) returns.add(SaleReturnRef(c.getString(0), c.getDouble(1), c.getString(2)))
        }
        return Triple(sale, items, returns)
    }

    fun editSale(
        actor: UserAccount,
        saleId: Long,
        customerName: String,
        customerPhone: String,
        method: PaymentMethod,
        note: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "edit_sale")) return RepoResult.Err("Permission denied.")
        val details = getSaleDetails(saleId) ?: return RepoResult.Err("Invoice not found.")
        val sale = details.first
        val name = customerName.trim().ifEmpty { "Walk-in Customer" }
        if (sale.due > 0 && name == "Walk-in Customer") {
            return RepoResult.Err("Credit invoices with due must keep a customer name.")
        }
        val cv = ContentValues().apply {
            put("customer_name", name)
            put("customer_phone", customerPhone.trim())
            put("payment_method", method.dbValue)
            put("note", note.trim())
        }
        db.update("sales", cv, "id=?", arrayOf(saleId.toString()))
        logEvent(actor, "Invoice ${sale.invoiceNo} updated ($name, ${method.label})")
        return RepoResult.Ok(Unit, "Invoice updated.")
    }

    fun deleteSale(actor: UserAccount, saleId: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_sale")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason for deleting the invoice.")
        val details = getSaleDetails(saleId) ?: return RepoResult.Err("Invoice not found.")
        val sale = details.first
        val items = details.second
        if (scalarLong("SELECT COUNT(*) FROM sales_returns WHERE sale_id=?", arrayOf(saleId.toString())) > 0) {
            return RepoResult.Err("This invoice has customer returns. Delete those returns first.")
        }
        if (scalarLong("SELECT COUNT(*) FROM customer_receipts WHERE sale_id=?", arrayOf(saleId.toString())) > 0) {
            return RepoResult.Err("This invoice has later due collections. Delete those collections first.")
        }

        db.beginTransaction()
        try {
            for (it in items) {
                if (it.productId != null) {
                    db.execSQL(
                        "UPDATE products SET stock_qty=stock_qty+?, updated_at=? WHERE id=?",
                        arrayOf(it.quantity, DateUtils.nowUtcSql(), it.productId)
                    )
                    val batchQty = it.batchedQty ?: it.quantity
                    if (batchQty > AppConstants.EPS) {
                        addBatchCapped(actor, it.productId, batchQty, it.unitCost, "sale_delete", saleId, sale.invoiceNo)
                    }
                    recordMovement(actor, it.productId, "sale_delete_in", it.quantity, it.unitCost, "sale_delete", saleId, "Deleted ${sale.invoiceNo}")
                }
            }
            val json = JSONObject().apply {
                put("invoice_no", sale.invoiceNo)
                put("customer_name", sale.customerName)
                put("total", sale.total)
                put("paid", sale.paid)
                put("due", sale.due)
                put("items", JSONArray().apply {
                    items.forEach { i ->
                        put(JSONObject().apply {
                            put("product", i.productName)
                            put("qty", i.quantity)
                            put("total", i.lineTotal)
                        })
                    }
                })
            }.toString()
            archiveDeletedRecord(
                actor, "Sale", sale.invoiceNo,
                "${sale.customerName} · ${DateUtils.money(sale.total)}", json, reason
            )
            db.delete("sales", "id=?", arrayOf(saleId.toString()))
            logEvent(actor, "Invoice ${sale.invoiceNo} deleted (${DateUtils.money(sale.total)}). Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Invoice ${sale.invoiceNo} deleted and stock restored.")
    }

    // =========================================================================
    // CUSTOMERS & DUES
    // =========================================================================

    fun getCustomerLedger(): List<CustomerSummary> {
        val list = mutableListOf<CustomerSummary>()
        db.rawQuery(
            """
            SELECT customer_name, customer_phone, COUNT(*) AS invoices,
                   COALESCE(SUM(total),0) AS billed, COALESCE(SUM(paid),0) AS paid,
                   COALESCE(SUM(due),0) AS due, MAX(created_at) AS last_sale
            FROM sales WHERE due>0 OR customer_name<>'Walk-in Customer'
            GROUP BY customer_name, customer_phone
            ORDER BY due DESC, customer_name
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    CustomerSummary(
                        name = c.getString(0),
                        phone = c.getString(1),
                        invoices = c.getInt(2),
                        billed = c.getDouble(3),
                        paid = c.getDouble(4),
                        due = c.getDouble(5),
                        lastSale = c.getString(6)
                    )
                )
            }
        }
        return list
    }

    fun getRecentCustomerReceipts(limit: Int = 30): List<CustomerReceipt> {
        val list = mutableListOf<CustomerReceipt>()
        db.rawQuery(
            "SELECT r.*, COALESCE(u.username,'—') AS uname FROM customer_receipts r LEFT JOIN users u ON u.id=r.user_id ORDER BY r.id DESC LIMIT ?",
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    CustomerReceipt(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        customerName = c.getString(c.getColumnIndexOrThrow("customer_name")),
                        customerPhone = c.getString(c.getColumnIndexOrThrow("customer_phone")),
                        amount = c.getDouble(c.getColumnIndexOrThrow("amount")),
                        paymentMethod = c.getString(c.getColumnIndexOrThrow("payment_method")),
                        note = c.getString(c.getColumnIndexOrThrow("note")),
                        username = c.getString(c.getColumnIndexOrThrow("uname")),
                        saleId = c.getColumnIndexOrThrow("sale_id").let { idx -> if (c.isNull(idx)) null else c.getLong(idx) },
                        createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
                    )
                )
            }
        }
        return list
    }

    fun recordCustomerPayment(
        actor: UserAccount,
        customerName: String,
        customerPhone: String,
        amountInput: Double,
        method: PaymentMethod,
        noteRaw: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "record_customer_payment")) return RepoResult.Err("Permission denied.")
        if (amountInput <= 0) return RepoResult.Err("Enter a valid payment amount.")
        val balance = scalarDouble(
            "SELECT COALESCE(SUM(due),0) FROM sales WHERE customer_name=? AND customer_phone=?",
            arrayOf(customerName, customerPhone)
        )
        if (amountInput > balance + 0.00001) {
            return RepoResult.Err("Payment cannot exceed outstanding balance (${DateUtils.money(balance)}).")
        }

        db.beginTransaction()
        try {
            var remaining = round2(amountInput)
            val cid = scalarString("SELECT id FROM customers WHERE name=? AND phone=? ORDER BY id LIMIT 1", arrayOf(customerName, customerPhone))?.toLongOrNull()
            val unpaid = mutableListOf<Pair<Long, Double>>()
            db.rawQuery(
                "SELECT id, due FROM sales WHERE customer_name=? AND customer_phone=? AND due>0 ORDER BY id",
                arrayOf(customerName, customerPhone)
            ).use { c ->
                while (c.moveToNext()) unpaid.add(c.getLong(0) to c.getDouble(1))
            }
            for ((sid, saleDue) in unpaid) {
                if (remaining <= 0) break
                val part = round2(min(remaining, saleDue))
                db.execSQL("UPDATE sales SET paid=paid+?, due=due-? WHERE id=?", arrayOf(part, part, sid))
                val cv = ContentValues().apply {
                    if (cid != null) put("customer_id", cid) else putNull("customer_id")
                    put("customer_name", customerName)
                    put("customer_phone", customerPhone)
                    put("amount", part)
                    put("payment_method", method.dbValue)
                    put("note", noteRaw.trim().ifEmpty { "Due collection" })
                    put("user_id", actor.id)
                    put("sale_id", sid)
                }
                db.insert("customer_receipts", null, cv)
                remaining = round2(remaining - part)
            }
            logEvent(actor, "Customer due collected: $customerName ${DateUtils.money(amountInput)} by ${method.label}")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Customer payment recorded and oldest invoices settled.")
    }

    fun renameCustomer(
        actor: UserAccount,
        oldName: String,
        oldPhone: String,
        newNameRaw: String,
        newPhoneRaw: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "rename_customer")) return RepoResult.Err("Permission denied.")
        val newName = newNameRaw.trim()
        val newPhone = newPhoneRaw.trim()
        if (newName.isEmpty()) return RepoResult.Err("Customer name cannot be empty.")
        db.beginTransaction()
        try {
            db.execSQL(
                "UPDATE sales SET customer_name=?, customer_phone=? WHERE customer_name=? AND customer_phone=?",
                arrayOf(newName, newPhone, oldName, oldPhone)
            )
            db.execSQL(
                "UPDATE customer_receipts SET customer_name=?, customer_phone=? WHERE customer_name=? AND customer_phone=?",
                arrayOf(newName, newPhone, oldName, oldPhone)
            )
            db.execSQL(
                "UPDATE customers SET name=?, phone=? WHERE name=? AND phone=?",
                arrayOf(newName, newPhone, oldName, oldPhone)
            )
            logEvent(actor, "Customer updated: $oldName → $newName ($newPhone)")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Customer details updated.")
    }

    fun deleteCustomerReceipt(actor: UserAccount, receiptId: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_customer_receipt")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val rec = db.rawQuery("SELECT * FROM customer_receipts WHERE id=?", arrayOf(receiptId.toString())).use { c ->
            if (!c.moveToFirst()) null else mapOf(
                "id" to c.getLong(c.getColumnIndexOrThrow("id")),
                "customer_name" to c.getString(c.getColumnIndexOrThrow("customer_name")),
                "amount" to c.getDouble(c.getColumnIndexOrThrow("amount")),
                "sale_id" to (c.getColumnIndexOrThrow("sale_id").let { idx -> if (c.isNull(idx)) null else c.getLong(idx) })
            )
        } ?: return RepoResult.Err("Receipt not found.")

        val amount = rec["amount"] as Double
        val saleId = rec["sale_id"] as Long?
        if (saleId != null) {
            val paid = scalarDouble("SELECT paid FROM sales WHERE id=?", arrayOf(saleId.toString()))
            if (paid + 0.005 < amount) {
                return RepoResult.Err("Cannot delete: the invoice no longer shows this payment.")
            }
        }

        db.beginTransaction()
        try {
            if (saleId != null) {
                db.execSQL("UPDATE sales SET paid=paid-?, due=due+? WHERE id=?", arrayOf(amount, amount, saleId))
            }
            archiveDeletedRecord(
                actor, "Customer Receipt", "#$receiptId",
                "${rec["customer_name"]} · ${DateUtils.money(amount)}",
                JSONObject(rec).toString(), reason
            )
            db.delete("customer_receipts", "id=?", arrayOf(receiptId.toString()))
            logEvent(actor, "Customer collection #$receiptId deleted (${DateUtils.money(amount)}). Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Customer collection deleted and due restored.")
    }

    // =========================================================================
    // SUPPLIERS & PURCHASES
    // =========================================================================

    fun getSuppliers(): List<Supplier> {
        val list = mutableListOf<Supplier>()
        db.rawQuery(
            """
            SELECT s.*, COALESCE((SELECT SUM(p.due) FROM purchases p WHERE p.supplier_id=s.id),0) AS balance,
                   (SELECT COUNT(*) FROM purchases p WHERE p.supplier_id=s.id) AS pcount
            FROM suppliers s ORDER BY s.name
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    Supplier(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        name = c.getString(c.getColumnIndexOrThrow("name")),
                        phone = c.getString(c.getColumnIndexOrThrow("phone")),
                        address = c.getString(c.getColumnIndexOrThrow("address")),
                        notes = c.getString(c.getColumnIndexOrThrow("notes")),
                        balance = c.getDouble(c.getColumnIndexOrThrow("balance")),
                        purchaseCount = c.getInt(c.getColumnIndexOrThrow("pcount"))
                    )
                )
            }
        }
        return list
    }

    fun saveSupplier(actor: UserAccount, nameRaw: String, phone: String, address: String, notes: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_supplier")) return RepoResult.Err("Permission denied.")
        val name = nameRaw.trim()
        if (name.isEmpty()) return RepoResult.Err("Supplier name is required.")
        val cv = ContentValues().apply {
            put("name", name)
            put("phone", phone.trim())
            put("address", address.trim())
            put("notes", notes.trim())
        }
        db.insert("suppliers", null, cv)
        logEvent(actor, "Supplier added: $name")
        return RepoResult.Ok(Unit, "Supplier added successfully.")
    }

    fun updateSupplier(actor: UserAccount, id: Long, nameRaw: String, phone: String, address: String, notes: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "update_supplier")) return RepoResult.Err("Permission denied.")
        val name = nameRaw.trim()
        if (name.isEmpty()) return RepoResult.Err("Supplier name is required.")
        val cv = ContentValues().apply {
            put("name", name)
            put("phone", phone.trim())
            put("address", address.trim())
            put("notes", notes.trim())
        }
        db.update("suppliers", cv, "id=?", arrayOf(id.toString()))
        db.execSQL("UPDATE purchases SET supplier_name=? WHERE supplier_id=?", arrayOf(name, id))
        logEvent(actor, "Supplier updated: $name")
        return RepoResult.Ok(Unit, "Supplier updated.")
    }

    fun deleteSupplier(actor: UserAccount, id: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_supplier")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        if (scalarLong("SELECT COUNT(*) FROM purchases WHERE supplier_id=?", arrayOf(id.toString())) > 0 ||
            scalarLong("SELECT COUNT(*) FROM supplier_payments WHERE supplier_id=?", arrayOf(id.toString())) > 0
        ) {
            return RepoResult.Err("Cannot delete supplier with existing purchases or payments.")
        }
        val name = scalarString("SELECT name FROM suppliers WHERE id=?", arrayOf(id.toString())) ?: return RepoResult.Err("Supplier not found.")
        db.beginTransaction()
        try {
            archiveDeletedRecord(actor, "Supplier", "#$id", name, JSONObject(mapOf("id" to id, "name" to name)).toString(), reason)
            db.delete("suppliers", "id=?", arrayOf(id.toString()))
            logEvent(actor, "Supplier deleted: $name. Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Supplier deleted.")
    }

    fun savePurchase(
        actor: UserAccount,
        supplierId: Long,
        lines: List<PurchaseCartItem>,
        paidInput: Double,
        method: PaymentMethod,
        note: String
    ): RepoResult<String> {
        if (!Permissions.canAction(actor.role, "save_purchase")) return RepoResult.Err("Permission denied.")
        if (supplierId < 1 || lines.isEmpty() || paidInput < 0) {
            return RepoResult.Err("Select a supplier, add products, and check the payment amount.")
        }
        val supplierName = scalarString("SELECT name FROM suppliers WHERE id=?", arrayOf(supplierId.toString()))
            ?: return RepoResult.Err("Selected supplier not found.")

        db.beginTransaction()
        try {
            var subtotal = 0.0
            val validated = mutableListOf<Triple<Product, Double, Double>>()
            for (line in lines) {
                if (line.qty <= 0 || line.cost < 0) throw IllegalArgumentException("Invalid quantity or unit cost.")
                val fresh = getProductById(line.product.id) ?: throw IllegalArgumentException("${line.product.name} unavailable.")
                if (!fresh.active) throw IllegalArgumentException("${fresh.name} is archived.")
                subtotal += round2(line.qty * line.cost)
                validated.add(Triple(fresh, line.qty, line.cost))
            }
            subtotal = round2(subtotal)
            val paid = round2(paidInput)
            if (paid > subtotal + 0.001) throw IllegalArgumentException("Paid amount cannot exceed purchase total.")
            val due = round2(subtotal - paid)

            val purchaseNo = nextDocNo("purchases", "purchase_no", "PUR-${DateUtils.todayCompact()}-")
            val purCv = ContentValues().apply {
                put("purchase_no", purchaseNo)
                put("supplier_id", supplierId)
                put("supplier_name", supplierName)
                put("subtotal", subtotal)
                put("paid", paid)
                put("due", due)
                put("payment_method", method.dbValue)
                put("note", note.trim())
                put("user_id", actor.id)
            }
            val purchaseId = db.insert("purchases", null, purCv)

            for ((pr, qty, cost) in validated) {
                val lineTotal = round2(qty * cost)
                val oldQty = pr.stockQty
                val newQty = oldQty + qty
                val newAvg = if (newQty > 0) ((oldQty * pr.purchasePrice) + (qty * cost)) / newQty else cost

                val liCv = ContentValues().apply {
                    put("purchase_id", purchaseId)
                    put("product_id", pr.id)
                    put("product_name", pr.name)
                    put("unit", pr.unit)
                    put("quantity", qty)
                    put("unit_cost", cost)
                    put("line_total", lineTotal)
                }
                db.insert("purchase_items", null, liCv)
                db.execSQL(
                    "UPDATE products SET purchase_price=?, stock_qty=stock_qty+?, updated_at=? WHERE id=?",
                    arrayOf(round4(newAvg), qty, DateUtils.nowUtcSql(), pr.id)
                )
                insertBatch(actor, pr.id, "$purchaseNo-${pr.id}", "purchase", purchaseId, qty, cost, pr.expiryDate)
                recordMovement(actor, pr.id, "purchase_in", qty, cost, "purchase", purchaseId, purchaseNo)
            }

            if (paid > 0) {
                val spCv = ContentValues().apply {
                    put("supplier_id", supplierId)
                    put("purchase_id", purchaseId)
                    put("amount", paid)
                    put("payment_method", method.dbValue)
                    put("note", "Payment with $purchaseNo")
                    put("user_id", actor.id)
                }
                db.insert("supplier_payments", null, spCv)
            }
            logEvent(actor, "Purchase recorded: $purchaseNo from $supplierName, ${DateUtils.money(subtotal)} (paid ${DateUtils.money(paid)})")
            db.setTransactionSuccessful()
            return RepoResult.Ok(purchaseNo, "Purchase $purchaseNo saved. Stock and weighted-average costs updated.")
        } catch (e: IllegalArgumentException) {
            return RepoResult.Err(e.message ?: "Purchase failed.")
        } finally {
            db.endTransaction()
        }
    }

    fun getPurchases(limit: Int = 30): List<Purchase> {
        val list = mutableListOf<Purchase>()
        db.rawQuery(
            "SELECT p.*, COALESCE(u.username,'—') AS uname FROM purchases p LEFT JOIN users u ON u.id=p.user_id ORDER BY p.id DESC LIMIT ?",
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    Purchase(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        purchaseNo = c.getString(c.getColumnIndexOrThrow("purchase_no")),
                        supplierId = c.getColumnIndexOrThrow("supplier_id").let { idx -> if (c.isNull(idx)) null else c.getLong(idx) },
                        supplierName = c.getString(c.getColumnIndexOrThrow("supplier_name")),
                        subtotal = c.getDouble(c.getColumnIndexOrThrow("subtotal")),
                        paid = c.getDouble(c.getColumnIndexOrThrow("paid")),
                        due = c.getDouble(c.getColumnIndexOrThrow("due")),
                        paymentMethod = c.getString(c.getColumnIndexOrThrow("payment_method")),
                        note = c.getString(c.getColumnIndexOrThrow("note")),
                        username = c.getString(c.getColumnIndexOrThrow("uname")),
                        createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
                    )
                )
            }
        }
        return list
    }

    fun getSupplierPayments(limit: Int = 30): List<SupplierPayment> {
        val list = mutableListOf<SupplierPayment>()
        db.rawQuery(
            """
            SELECT sp.id, COALESCE(s.name,'—') AS supplier, p.purchase_no, sp.amount, sp.payment_method, sp.note,
                   COALESCE(u.username,'—') AS uname, sp.created_at
            FROM supplier_payments sp
            LEFT JOIN suppliers s ON s.id=sp.supplier_id
            LEFT JOIN purchases p ON p.id=sp.purchase_id
            LEFT JOIN users u ON u.id=sp.user_id
            ORDER BY sp.id DESC LIMIT ?
            """.trimIndent(),
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    SupplierPayment(
                        id = c.getLong(0),
                        supplierName = c.getString(1),
                        purchaseNo = if (c.isNull(2)) null else c.getString(2),
                        amount = c.getDouble(3),
                        paymentMethod = c.getString(4),
                        note = c.getString(5),
                        username = c.getString(6),
                        createdAt = c.getString(7)
                    )
                )
            }
        }
        return list
    }

    fun recordSupplierPayment(
        actor: UserAccount,
        supplierId: Long,
        amountInput: Double,
        method: PaymentMethod,
        noteRaw: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "supplier_payment")) return RepoResult.Err("Permission denied.")
        if (supplierId < 1 || amountInput <= 0) return RepoResult.Err("Enter a valid supplier and payment amount.")
        val balance = scalarDouble("SELECT COALESCE(SUM(due),0) FROM purchases WHERE supplier_id=?", arrayOf(supplierId.toString()))
        if (amountInput > balance + 0.00001) {
            return RepoResult.Err("Payment cannot exceed outstanding balance (${DateUtils.money(balance)}).")
        }

        db.beginTransaction()
        try {
            var remaining = round2(amountInput)
            val unpaid = mutableListOf<Pair<Long, Double>>()
            db.rawQuery("SELECT id, due FROM purchases WHERE supplier_id=? AND due>0 ORDER BY id", arrayOf(supplierId.toString())).use { c ->
                while (c.moveToNext()) unpaid.add(c.getLong(0) to c.getDouble(1))
            }
            for ((pid, pDue) in unpaid) {
                if (remaining <= 0) break
                val part = round2(min(remaining, pDue))
                db.execSQL("UPDATE purchases SET paid=paid+?, due=due-? WHERE id=?", arrayOf(part, part, pid))
                val cv = ContentValues().apply {
                    put("supplier_id", supplierId)
                    put("purchase_id", pid)
                    put("amount", part)
                    put("payment_method", method.dbValue)
                    put("note", noteRaw.trim().ifEmpty { "Supplier balance payment" })
                    put("user_id", actor.id)
                }
                db.insert("supplier_payments", null, cv)
                remaining = round2(remaining - part)
            }
            logEvent(actor, "Supplier payment recorded: supplier #$supplierId ${DateUtils.money(amountInput)} by ${method.label}")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Supplier payment recorded.")
    }

    fun deletePurchase(actor: UserAccount, purchaseId: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_purchase")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val purchaseNo = scalarString("SELECT purchase_no FROM purchases WHERE id=?", arrayOf(purchaseId.toString()))
            ?: return RepoResult.Err("Purchase not found.")
        if (scalarLong("SELECT COUNT(*) FROM purchase_returns WHERE purchase_id=?", arrayOf(purchaseId.toString())) > 0) {
            return RepoResult.Err("This purchase has supplier returns. Delete those returns first.")
        }

        val items = mutableListOf<Triple<Long?, Double, Double>>()
        db.rawQuery("SELECT product_id, quantity, unit_cost FROM purchase_items WHERE purchase_id=?", arrayOf(purchaseId.toString())).use { c ->
            while (c.moveToNext()) {
                items.add(Triple(if (c.isNull(0)) null else c.getLong(0), c.getDouble(1), c.getDouble(2)))
            }
        }

        // Verify goods are still in stock and batches haven't been consumed
        for ((pid, qty, _) in items) {
            if (pid != null) {
                val p = getProductById(pid) ?: continue
                if (qty > p.stockQty + AppConstants.EPS) {
                    return RepoResult.Err("Cannot delete: some stock from ${p.name} has already been sold or removed.")
                }
                val remBatch = scalarDouble(
                    "SELECT COALESCE(SUM(quantity_remaining),0) FROM product_batches WHERE source_type='purchase' AND source_id=? AND product_id=?",
                    arrayOf(purchaseId.toString(), pid.toString())
                )
                if (remBatch + AppConstants.EPS < qty) {
                    return RepoResult.Err("Cannot delete: batch stock for ${p.name} was already consumed.")
                }
            }
        }

        db.beginTransaction()
        try {
            for ((pid, qty, cost) in items) {
                if (pid != null) {
                    val p = getProductById(pid)!!
                    val afterStock = p.stockQty - qty
                    val avg = if (afterStock > AppConstants.EPS) {
                        max(0.0, (p.stockQty * p.purchasePrice - qty * cost) / afterStock)
                    } else p.purchasePrice
                    db.execSQL(
                        "UPDATE products SET stock_qty=?, purchase_price=?, updated_at=? WHERE id=?",
                        arrayOf(round6(max(0.0, afterStock)), round4(avg), DateUtils.nowUtcSql(), pid)
                    )
                    db.delete("product_batches", "source_type='purchase' AND source_id=? AND product_id=?", arrayOf(purchaseId.toString(), pid.toString()))
                    recordMovement(actor, pid, "purchase_delete_out", qty, cost, "purchase_delete", purchaseId, "Deleted $purchaseNo")
                }
            }
            db.delete("supplier_payments", "purchase_id=?", arrayOf(purchaseId.toString()))
            archiveDeletedRecord(actor, "Purchase", purchaseNo, "Purchase $purchaseNo deleted", JSONObject(mapOf("purchase_no" to purchaseNo)).toString(), reason)
            db.delete("purchases", "id=?", arrayOf(purchaseId.toString()))
            logEvent(actor, "Purchase deleted: $purchaseNo. Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Purchase $purchaseNo deleted and stock reversed.")
    }

    fun deleteSupplierPayment(actor: UserAccount, paymentId: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_supplier_payment")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val rec = db.rawQuery("SELECT purchase_id, amount FROM supplier_payments WHERE id=?", arrayOf(paymentId.toString())).use { c ->
            if (!c.moveToFirst()) null else (if (c.isNull(0)) null else c.getLong(0)) to c.getDouble(1)
        } ?: return RepoResult.Err("Payment not found.")
        val (purchaseId, amount) = rec

        db.beginTransaction()
        try {
            if (purchaseId != null) {
                db.execSQL("UPDATE purchases SET paid=MAX(0, paid-?), due=due+? WHERE id=?", arrayOf(amount, amount, purchaseId))
            }
            archiveDeletedRecord(actor, "Supplier Payment", "#$paymentId", DateUtils.money(amount), JSONObject(mapOf("id" to paymentId, "amount" to amount)).toString(), reason)
            db.delete("supplier_payments", "id=?", arrayOf(paymentId.toString()))
            logEvent(actor, "Supplier payment #$paymentId deleted (${DateUtils.money(amount)}). Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Supplier payment deleted.")
    }

    // =========================================================================
    // INVENTORY, BATCHES & RETURNS
    // =========================================================================

    fun getLowStockProducts(): List<Product> {
        val list = mutableListOf<Product>()
        db.rawQuery(
            "SELECT p.*, COALESCE(c.name,'Uncategorized') AS cname FROM products p LEFT JOIN categories c ON c.id=p.category_id WHERE p.active=1 AND p.min_stock>0 AND p.stock_qty<=p.min_stock ORDER BY p.stock_qty",
            null
        ).use { c -> while (c.moveToNext()) list.add(readProduct(c)) }
        return list
    }

    fun getBatches(limit: Int = 200): List<ProductBatch> {
        val list = mutableListOf<ProductBatch>()
        db.rawQuery(
            """
            SELECT b.id, b.product_id, p.name, p.unit, b.batch_code, b.source_type,
                   b.quantity_in, b.quantity_remaining, b.unit_cost, b.expiry_date
            FROM product_batches b JOIN products p ON p.id=b.product_id
            WHERE b.quantity_remaining > 0
            ORDER BY CASE WHEN b.expiry_date IS NULL THEN 1 ELSE 0 END, b.expiry_date, b.id LIMIT ?
            """.trimIndent(),
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    ProductBatch(
                        c.getLong(0), c.getLong(1), c.getString(2), c.getString(3),
                        c.getString(4), c.getString(5), c.getDouble(6), c.getDouble(7),
                        c.getDouble(8), if (c.isNull(9)) null else c.getString(9)
                    )
                )
            }
        }
        return list
    }

    fun getStockMovements(limit: Int = 60): List<StockMovement> {
        val list = mutableListOf<StockMovement>()
        db.rawQuery(
            """
            SELECT m.id, p.name, p.unit, m.movement_type, m.quantity, m.unit_cost,
                   m.reference_type, m.note, COALESCE(u.username,'—') AS uname, m.created_at
            FROM stock_movements m
            JOIN products p ON p.id=m.product_id
            LEFT JOIN users u ON u.id=m.user_id
            ORDER BY m.id DESC LIMIT ?
            """.trimIndent(),
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    StockMovement(
                        c.getLong(0), c.getString(1), c.getString(2), c.getString(3),
                        c.getDouble(4), c.getDouble(5), c.getString(6), c.getString(7),
                        c.getString(8), c.getString(9)
                    )
                )
            }
        }
        return list
    }

    fun getInventoryValuation(): Double = scalarDouble("SELECT COALESCE(SUM(stock_qty*purchase_price),0) FROM products WHERE active=1")

    fun getExpiringCounts(): Pair<Int, Int> {
        val today = DateUtils.todayYmd()
        val soon = scalarLong(
            "SELECT COUNT(*) FROM product_batches WHERE quantity_remaining>0 AND expiry_date IS NOT NULL AND date(expiry_date)<=date(?, '+30 day')",
            arrayOf(today)
        ).toInt()
        val expired = scalarLong(
            "SELECT COUNT(*) FROM product_batches WHERE quantity_remaining>0 AND expiry_date IS NOT NULL AND date(expiry_date)<?",
            arrayOf(today)
        ).toInt()
        return soon to expired
    }

    fun stockAdjustment(
        actor: UserAccount,
        productId: Long,
        direction: String,
        qty: Double,
        expiryRaw: String?,
        reasonRaw: String
    ): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "stock_adjustment")) return RepoResult.Err("Permission denied.")
        val reason = reasonRaw.trim()
        val expiry = expiryRaw?.trim()?.ifEmpty { null }
        if (productId < 1 || qty <= 0 || direction !in listOf("add", "remove") || reason.isEmpty()) {
            return RepoResult.Err("Select a product, positive quantity, and reason.")
        }
        if (expiry != null && !DateUtils.isValidYmd(expiry)) return RepoResult.Err("Invalid expiry date.")
        val p = getProductById(productId) ?: return RepoResult.Err("Product not found.")
        val delta = if (direction == "add") qty else -qty
        if (p.stockQty + delta < -AppConstants.EPS) return RepoResult.Err("Stock cannot become negative.")

        db.beginTransaction()
        try {
            db.execSQL(
                "UPDATE products SET stock_qty=stock_qty+?, updated_at=? WHERE id=?",
                arrayOf(delta, DateUtils.nowUtcSql(), productId)
            )
            recordMovement(actor, productId, if (direction == "add") "adjustment_in" else "adjustment_out", qty, p.purchasePrice, "adjustment", null, reason)
            if (direction == "add") {
                insertBatch(actor, productId, "ADJ-${DateUtils.todayCompact()}", "adjustment", null, qty, p.purchasePrice, expiry)
            } else {
                consumeBatches(productId, qty)
            }
            val sign = if (direction == "add") "+" else "−"
            logEvent(actor, "Stock adjustment: $sign${DateUtils.qtyFmt(qty)} ${p.unit} ${p.name} — $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Stock adjustment saved.")
    }

    fun getReturnableSaleItems(): List<ReturnableSaleItem> {
        val list = mutableListOf<ReturnableSaleItem>()
        db.rawQuery(
            """
            SELECT si.id, si.sale_id, s.invoice_no, si.product_name, s.customer_name,
                   si.unit, si.unit_price,
                   si.quantity - COALESCE((SELECT SUM(r.quantity) FROM sales_return_items r WHERE r.sale_item_id=si.id),0) AS returnable,
                   s.created_at
            FROM sale_items si JOIN sales s ON s.id=si.sale_id
            ORDER BY si.id DESC LIMIT 200
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                val rem = c.getDouble(7)
                if (rem > AppConstants.EPS) {
                    list.add(
                        ReturnableSaleItem(
                            c.getLong(0), c.getLong(1), c.getString(2), c.getString(3),
                            c.getString(4), c.getString(5), c.getDouble(6), rem, c.getString(8)
                        )
                    )
                }
            }
        }
        return list
    }

    fun getReturnablePurchaseItems(): List<ReturnablePurchaseItem> {
        val list = mutableListOf<ReturnablePurchaseItem>()
        db.rawQuery(
            """
            SELECT pi.id, pi.purchase_id, p.purchase_no, pi.product_name, p.supplier_name,
                   pi.unit, pi.unit_cost, p.due,
                   pi.quantity - COALESCE((SELECT SUM(r.quantity) FROM purchase_return_items r WHERE r.purchase_item_id=pi.id),0) AS returnable
            FROM purchase_items pi JOIN purchases p ON p.id=pi.purchase_id
            WHERE pi.product_id IS NOT NULL
            ORDER BY pi.id DESC LIMIT 200
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                val rem = c.getDouble(8)
                if (rem > AppConstants.EPS) {
                    list.add(
                        ReturnablePurchaseItem(
                            c.getLong(0), c.getLong(1), c.getString(2), c.getString(3),
                            c.getString(4), c.getString(5), c.getDouble(6), c.getDouble(7), rem
                        )
                    )
                }
            }
        }
        return list
    }

    fun getReturnHistory(): List<ReturnRecord> {
        val list = mutableListOf<ReturnRecord>()
        db.rawQuery(
            """
            SELECT r.id, 1 AS is_sales, r.return_no, s.invoice_no, s.customer_name,
                   r.total, r.due_credit, r.refund_amount, r.refund_method,
                   COALESCE(u.username,'—'), r.created_at
            FROM sales_returns r JOIN sales s ON s.id=r.sale_id LEFT JOIN users u ON u.id=r.user_id
            UNION ALL
            SELECT r.id, 0 AS is_sales, r.return_no, p.purchase_no, p.supplier_name,
                   r.total, r.due_credit, r.refund_amount, r.refund_method,
                   COALESCE(u.username,'—'), r.created_at
            FROM purchase_returns r JOIN purchases p ON p.id=r.purchase_id LEFT JOIN users u ON u.id=r.user_id
            ORDER BY created_at DESC LIMIT 80
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    ReturnRecord(
                        id = c.getLong(0),
                        isSalesReturn = c.getInt(1) == 1,
                        returnNo = c.getString(2),
                        originalNo = c.getString(3),
                        party = c.getString(4),
                        total = c.getDouble(5),
                        dueCredit = if (c.isNull(6)) null else c.getDouble(6),
                        refundAmount = if (c.isNull(7)) null else c.getDouble(7),
                        refundMethod = c.getString(8),
                        username = c.getString(9),
                        createdAt = c.getString(10)
                    )
                )
            }
        }
        return list
    }

    fun saveSalesReturn(
        actor: UserAccount,
        saleId: Long,
        saleItemId: Long,
        qty: Double,
        method: PaymentMethod,
        note: String
    ): RepoResult<String> {
        if (!Permissions.canAction(actor.role, "sales_return")) return RepoResult.Err("Permission denied.")
        if (qty <= 0) return RepoResult.Err("Enter a valid return quantity.")

        db.beginTransaction()
        try {
            val item = db.rawQuery(
                "SELECT product_id, product_name, unit, quantity, unit_price, unit_cost FROM sale_items WHERE id=? AND sale_id=?",
                arrayOf(saleItemId.toString(), saleId.toString())
            ).use { c ->
                if (!c.moveToFirst()) null else object {
                    val productId = if (c.isNull(0)) null else c.getLong(0)
                    val productName = c.getString(1)
                    val unit = c.getString(2)
                    val quantity = c.getDouble(3)
                    val unitPrice = c.getDouble(4)
                    val unitCost = c.getDouble(5)
                }
            } ?: throw IllegalArgumentException("Sale item not found.")

            val sale = getSaleDetails(saleId)?.first ?: throw IllegalArgumentException("Invoice not found.")
            val used = scalarDouble("SELECT COALESCE(SUM(quantity),0) FROM sales_return_items WHERE sale_item_id=?", arrayOf(saleItemId.toString()))
            if (qty > item.quantity - used + AppConstants.EPS) {
                throw IllegalArgumentException("Return quantity exceeds unreturned sold quantity (${DateUtils.qtyFmt(item.quantity - used)} ${item.unit}).")
            }

            val lineSum = scalarDouble("SELECT COALESCE(SUM(line_total),0) FROM sale_items WHERE sale_id=?", arrayOf(saleId.toString()))
            val ratio = if (lineSum > 0) min(1.0, sale.discount / lineSum) else 0.0
            val amount = round2(qty * item.unitPrice * (1.0 - ratio))
            val credit = round2(min(sale.due, amount))
            val refund = round2(amount - credit)
            if (refund > sale.paid + 0.005) {
                throw IllegalArgumentException("Invoice paid/due does not cover this return. Check System Health first.")
            }

            val returnNo = nextDocNo("sales_returns", "return_no", "SRT-${DateUtils.todayCompact()}-")
            val retCv = ContentValues().apply {
                put("return_no", returnNo)
                put("sale_id", saleId)
                put("total", amount)
                put("refund_method", method.dbValue)
                put("note", note.trim())
                put("due_credit", credit)
                put("refund_amount", refund)
                put("user_id", actor.id)
            }
            val retId = db.insert("sales_returns", null, retCv)

            val riCv = ContentValues().apply {
                put("return_id", retId)
                put("sale_item_id", saleItemId)
                if (item.productId != null) put("product_id", item.productId) else putNull("product_id")
                put("quantity", qty)
                put("unit_price", item.unitPrice)
                put("line_total", amount)
            }
            db.insert("sales_return_items", null, riCv)

            if (item.productId != null) {
                db.execSQL(
                    "UPDATE products SET stock_qty=stock_qty+?, updated_at=? WHERE id=?",
                    arrayOf(qty, DateUtils.nowUtcSql(), item.productId)
                )
                recordMovement(actor, item.productId, "sales_return_in", qty, item.unitCost, "sales_return", retId, returnNo)
                addBatchCapped(actor, item.productId, qty, item.unitCost, "sales_return", retId, returnNo)
            }

            db.execSQL(
                "UPDATE sales SET total=?, paid=?, due=? WHERE id=?",
                arrayOf(round2(max(0.0, sale.total - amount)), round2(max(0.0, sale.paid - refund)), round2(max(0.0, sale.due - credit)), saleId)
            )
            logEvent(actor, "Sales return $returnNo (${sale.invoiceNo}): ${DateUtils.qtyFmt(qty)} ${item.unit} ${item.productName}, ${DateUtils.money(amount)}")
            db.setTransactionSuccessful()
            val msg = buildString {
                append("Sales return $returnNo saved.")
                if (credit > 0) append(" ${DateUtils.money(credit)} removed from customer due.")
                if (refund > 0) append(" Refund ${DateUtils.money(refund)} (${method.label}).")
            }
            return RepoResult.Ok(returnNo, msg)
        } catch (e: IllegalArgumentException) {
            return RepoResult.Err(e.message ?: "Sales return failed.")
        } finally {
            db.endTransaction()
        }
    }

    fun savePurchaseReturn(
        actor: UserAccount,
        purchaseId: Long,
        purchaseItemId: Long,
        qty: Double,
        refundMethod: String,
        note: String
    ): RepoResult<String> {
        if (!Permissions.canAction(actor.role, "purchase_return")) return RepoResult.Err("Permission denied.")
        if (qty <= 0) return RepoResult.Err("Enter a valid return quantity.")

        db.beginTransaction()
        try {
            val item = db.rawQuery(
                """
                SELECT pi.product_id, pi.product_name, pi.unit, pi.quantity, pi.unit_cost, p.supplier_id, p.due, p.purchase_no
                FROM purchase_items pi JOIN purchases p ON p.id=pi.purchase_id
                WHERE pi.id=? AND pi.purchase_id=?
                """.trimIndent(),
                arrayOf(purchaseItemId.toString(), purchaseId.toString())
            ).use { c ->
                if (!c.moveToFirst()) null else object {
                    val productId = if (c.isNull(0)) null else c.getLong(0)
                    val productName = c.getString(1)
                    val unit = c.getString(2)
                    val quantity = c.getDouble(3)
                    val unitCost = c.getDouble(4)
                    val supplierId = if (c.isNull(5)) null else c.getLong(5)
                    val purchaseDue = c.getDouble(6)
                    val purchaseNo = c.getString(7)
                }
            } ?: throw IllegalArgumentException("Purchase item not found.")

            val pid = item.productId ?: throw IllegalArgumentException("Product no longer exists.")
            val used = scalarDouble("SELECT COALESCE(SUM(quantity),0) FROM purchase_return_items WHERE purchase_item_id=?", arrayOf(purchaseItemId.toString()))
            if (qty > item.quantity - used + AppConstants.EPS) {
                throw IllegalArgumentException("Return quantity exceeds unreturned purchase quantity.")
            }
            val product = getProductById(pid) ?: throw IllegalArgumentException("Product not found.")
            if (qty > product.stockQty + AppConstants.EPS) {
                throw IllegalArgumentException("Not enough stock available to return.")
            }

            val amount = round2(qty * item.unitCost)
            val credit = round2(min(item.purchaseDue, amount))
            val refund = round2(amount - credit)
            val returnNo = nextDocNo("purchase_returns", "return_no", "PRT-${DateUtils.todayCompact()}-")

            val prCv = ContentValues().apply {
                put("return_no", returnNo)
                put("purchase_id", purchaseId)
                if (item.supplierId != null) put("supplier_id", item.supplierId) else putNull("supplier_id")
                put("total", amount)
                put("note", note.trim())
                put("due_credit", credit)
                put("refund_amount", refund)
                put("refund_method", refundMethod)
                put("user_id", actor.id)
            }
            val retId = db.insert("purchase_returns", null, prCv)

            val priCv = ContentValues().apply {
                put("return_id", retId)
                put("purchase_item_id", purchaseItemId)
                put("product_id", pid)
                put("quantity", qty)
                put("unit_cost", item.unitCost)
                put("line_total", amount)
            }
            db.insert("purchase_return_items", null, priCv)

            val afterStock = product.stockQty - qty
            val avg = if (afterStock > AppConstants.EPS) {
                max(0.0, (product.stockQty * product.purchasePrice - qty * item.unitCost) / afterStock)
            } else product.purchasePrice
            db.execSQL(
                "UPDATE products SET stock_qty=?, purchase_price=?, updated_at=? WHERE id=?",
                arrayOf(round6(afterStock), round4(avg), DateUtils.nowUtcSql(), pid)
            )
            consumeBatches(pid, qty, sourceType = "purchase", sourceId = purchaseId)
            recordMovement(actor, pid, "purchase_return_out", qty, item.unitCost, "purchase_return", retId, returnNo)
            if (credit > 0) {
                db.execSQL("UPDATE purchases SET due=? WHERE id=?", arrayOf(round2(item.purchaseDue - credit), purchaseId))
            }
            logEvent(actor, "Purchase return $returnNo (${item.purchaseNo}): ${DateUtils.qtyFmt(qty)} ${item.unit} ${item.productName}, ${DateUtils.money(amount)}")
            db.setTransactionSuccessful()
            return RepoResult.Ok(returnNo, "Purchase return $returnNo saved.")
        } catch (e: IllegalArgumentException) {
            return RepoResult.Err(e.message ?: "Purchase return failed.")
        } finally {
            db.endTransaction()
        }
    }

    fun deleteReturn(actor: UserAccount, returnId: Long, isSalesReturn: Boolean, reason: String): RepoResult<Unit> {
        val actionName = if (isSalesReturn) "delete_sales_return" else "delete_purchase_return"
        if (!Permissions.canAction(actor.role, actionName)) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")

        if (isSalesReturn) {
            val row = db.rawQuery(
                "SELECT return_no, sale_id, total, due_credit, refund_amount FROM sales_returns WHERE id=?",
                arrayOf(returnId.toString())
            ).use { c ->
                if (!c.moveToFirst()) null else object {
                    val no = c.getString(0); val saleId = c.getLong(1); val total = c.getDouble(2)
                    val dueCredit = if (c.isNull(3)) null else c.getDouble(3)
                    val refundAmt = if (c.isNull(4)) null else c.getDouble(4)
                }
            } ?: return RepoResult.Err("Return not found.")
            if (row.refundAmt == null || row.dueCredit == null) {
                return RepoResult.Err("Pre-Phase 8 returns without settlement details cannot be undone automatically.")
            }

            val items = mutableListOf<Pair<Long?, Double>>()
            db.rawQuery("SELECT product_id, quantity FROM sales_return_items WHERE return_id=?", arrayOf(returnId.toString())).use { c ->
                while (c.moveToNext()) items.add((if (c.isNull(0)) null else c.getLong(0)) to c.getDouble(1))
            }
            for ((pid, qty) in items) {
                if (pid != null) {
                    val p = getProductById(pid) ?: continue
                    if (qty > p.stockQty + AppConstants.EPS) {
                        return RepoResult.Err("Cannot delete: returned stock of ${p.name} has already been sold.")
                    }
                }
            }

            db.beginTransaction()
            try {
                for ((pid, qty) in items) {
                    if (pid != null) {
                        db.execSQL("UPDATE products SET stock_qty=stock_qty-?, updated_at=? WHERE id=?", arrayOf(qty, DateUtils.nowUtcSql(), pid))
                        consumeBatches(pid, qty, sourceType = "sales_return", sourceId = returnId)
                        recordMovement(actor, pid, "sales_return_delete_out", qty, 0.0, "sales_return_delete", returnId, "Deleted ${row.no}")
                    }
                }
                db.execSQL(
                    "UPDATE sales SET total=total+?, paid=paid+?, due=due+? WHERE id=?",
                    arrayOf(row.total, row.refundAmt, row.dueCredit, row.saleId)
                )
                archiveDeletedRecord(actor, "Sales Return", row.no, DateUtils.money(row.total), JSONObject(mapOf("return_no" to row.no, "total" to row.total)).toString(), reason)
                db.delete("sales_returns", "id=?", arrayOf(returnId.toString()))
                logEvent(actor, "Sales return ${row.no} deleted. Reason: $reason")
                db.setTransactionSuccessful()
            } finally {
                db.endTransaction()
            }
            return RepoResult.Ok(Unit, "Sales return ${row.no} deleted and invoice restored.")
        } else {
            val row = db.rawQuery(
                "SELECT return_no, purchase_id, total, due_credit, refund_amount FROM purchase_returns WHERE id=?",
                arrayOf(returnId.toString())
            ).use { c ->
                if (!c.moveToFirst()) null else object {
                    val no = c.getString(0); val purchaseId = c.getLong(1); val total = c.getDouble(2)
                    val dueCredit = if (c.isNull(3)) null else c.getDouble(3)
                    val refundAmt = if (c.isNull(4)) null else c.getDouble(4)
                }
            } ?: return RepoResult.Err("Return not found.")
            if (row.refundAmt == null || row.dueCredit == null) {
                return RepoResult.Err("Pre-Phase 8 returns cannot be undone automatically.")
            }
            val items = mutableListOf<Triple<Long?, Double, Double>>()
            db.rawQuery("SELECT product_id, quantity, unit_cost FROM purchase_return_items WHERE return_id=?", arrayOf(returnId.toString())).use { c ->
                while (c.moveToNext()) items.add(Triple(if (c.isNull(0)) null else c.getLong(0), c.getDouble(1), c.getDouble(2)))
            }
            db.beginTransaction()
            try {
                for ((pid, qty, cost) in items) {
                    if (pid != null) {
                        val p = getProductById(pid)!!
                        val newStock = p.stockQty + qty
                        val avg = if (newStock > AppConstants.EPS) ((p.stockQty * p.purchasePrice) + (qty * cost)) / newStock else cost
                        db.execSQL("UPDATE products SET stock_qty=?, purchase_price=?, updated_at=? WHERE id=?", arrayOf(round6(newStock), round4(avg), DateUtils.nowUtcSql(), pid))
                        addBatchCapped(actor, pid, qty, cost, "purchase_return_delete", returnId, row.no)
                        recordMovement(actor, pid, "purchase_return_delete_in", qty, cost, "purchase_return_delete", returnId, "Deleted ${row.no}")
                    }
                }
                db.execSQL("UPDATE purchases SET due=due+? WHERE id=?", arrayOf(row.dueCredit, row.purchaseId))
                archiveDeletedRecord(actor, "Purchase Return", row.no, DateUtils.money(row.total), JSONObject(mapOf("return_no" to row.no, "total" to row.total)).toString(), reason)
                db.delete("purchase_returns", "id=?", arrayOf(returnId.toString()))
                logEvent(actor, "Purchase return ${row.no} deleted. Reason: $reason")
                db.setTransactionSuccessful()
            } finally {
                db.endTransaction()
            }
            return RepoResult.Ok(Unit, "Purchase return ${row.no} deleted and bill restored.")
        }
    }

    // =========================================================================
    // EXPENSES
    // =========================================================================

    fun getExpenses(limit: Int = 100): List<Expense> {
        val list = mutableListOf<Expense>()
        db.rawQuery(
            "SELECT e.*, COALESCE(u.username,'—') AS uname FROM expenses e LEFT JOIN users u ON u.id=e.user_id ORDER BY e.expense_date DESC, e.id DESC LIMIT ?",
            arrayOf(limit.toString())
        ).use { c ->
            while (c.moveToNext()) {
                list.add(
                    Expense(
                        id = c.getLong(c.getColumnIndexOrThrow("id")),
                        category = c.getString(c.getColumnIndexOrThrow("category")),
                        description = c.getString(c.getColumnIndexOrThrow("description")),
                        amount = c.getDouble(c.getColumnIndexOrThrow("amount")),
                        paymentMethod = c.getString(c.getColumnIndexOrThrow("payment_method")),
                        note = c.getString(c.getColumnIndexOrThrow("note")),
                        expenseDate = c.getString(c.getColumnIndexOrThrow("expense_date")),
                        username = c.getString(c.getColumnIndexOrThrow("uname")),
                        createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
                    )
                )
            }
        }
        return list
    }

    fun getExpenseSummary(): Triple<Double, Double, List<Pair<String, Double>>> {
        val today = DateUtils.todayYmd()
        val month = DateUtils.currentMonthYm()
        val tAmt = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date=?", arrayOf(today))
        val mAmt = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE substr(expense_date,1,7)=?", arrayOf(month))
        val breakdown = mutableListOf<Pair<String, Double>>()
        db.rawQuery(
            "SELECT category, SUM(amount) AS amt FROM expenses WHERE substr(expense_date,1,7)=? GROUP BY category ORDER BY amt DESC",
            arrayOf(month)
        ).use { c ->
            while (c.moveToNext()) breakdown.add(c.getString(0) to c.getDouble(1))
        }
        return Triple(tAmt, mAmt, breakdown)
    }

    fun saveOrUpdateExpense(
        actor: UserAccount,
        id: Long?,
        category: String,
        descriptionRaw: String,
        amount: Double,
        method: ExpenseMethod,
        date: String,
        note: String
    ): RepoResult<Unit> {
        val actionName = if (id != null && id > 0) "update_expense" else "save_expense"
        if (!Permissions.canAction(actor.role, actionName)) return RepoResult.Err("Permission denied.")
        val desc = descriptionRaw.trim()
        if (category.isBlank() || desc.isEmpty() || amount <= 0 || !DateUtils.isValidYmd(date) || date > DateUtils.todayYmd()) {
            return RepoResult.Err("Enter category, description, valid amount, and date (not in future).")
        }
        val cv = ContentValues().apply {
            put("category", category.trim())
            put("description", desc)
            put("amount", round2(amount))
            put("payment_method", method.dbValue)
            put("note", note.trim())
            put("expense_date", date)
            if (id == null || id <= 0) put("user_id", actor.id)
        }
        if (id != null && id > 0) {
            db.update("expenses", cv, "id=?", arrayOf(id.toString()))
            logEvent(actor, "Expense #$id edited: $desc ${DateUtils.money(amount)}")
            return RepoResult.Ok(Unit, "Expense updated.")
        } else {
            db.insert("expenses", null, cv)
            logEvent(actor, "Expense recorded: $desc ${DateUtils.money(amount)} (${method.label}, $date)")
            return RepoResult.Ok(Unit, "Expense recorded.")
        }
    }

    fun deleteExpense(actor: UserAccount, expenseId: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_expense")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val old = db.rawQuery("SELECT * FROM expenses WHERE id=?", arrayOf(expenseId.toString())).use { c ->
            if (!c.moveToFirst()) null else object {
                val id = c.getLong(c.getColumnIndexOrThrow("id"))
                val category = c.getString(c.getColumnIndexOrThrow("category"))
                val description = c.getString(c.getColumnIndexOrThrow("description"))
                val amount = c.getDouble(c.getColumnIndexOrThrow("amount"))
                val method = c.getString(c.getColumnIndexOrThrow("payment_method"))
                val note = c.getString(c.getColumnIndexOrThrow("note"))
                val date = c.getString(c.getColumnIndexOrThrow("expense_date"))
                val createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
                val userId = c.getColumnIndexOrThrow("user_id").let { idx -> if (c.isNull(idx)) null else c.getLong(idx) }
            }
        } ?: return RepoResult.Err("Expense not found.")

        db.beginTransaction()
        try {
            val cv = ContentValues().apply {
                put("original_id", old.id)
                put("category", old.category)
                put("description", old.description)
                put("amount", old.amount)
                put("payment_method", old.method)
                put("note", old.note)
                put("expense_date", old.date)
                put("original_created_at", old.createdAt)
                if (old.userId != null) put("original_user_id", old.userId) else putNull("original_user_id")
                put("deleted_by", actor.id)
                put("reason", reason.trim().take(200))
            }
            db.insert("deleted_expenses", null, cv)
            db.delete("expenses", "id=?", arrayOf(expenseId.toString()))
            logEvent(actor, "Expense deleted: ${old.description} ${DateUtils.money(old.amount)}. Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Expense deleted and archived.")
    }

    fun getDeletedRecords(typeFilter: String = ""): List<DeletedRecordItem> {
        val list = mutableListOf<DeletedRecordItem>()
        db.rawQuery(
            """
            SELECT d.record_type, d.record_ref, d.summary, d.reason, COALESCE(u.username,'—'), d.deleted_at, d.data_json
            FROM deleted_records d LEFT JOIN users u ON u.id=d.deleted_by
            UNION ALL
            SELECT 'Expense', '#' || e.original_id, e.description || ' · ৳' || printf('%.2f', e.amount) || ' · ' || e.expense_date,
                   e.reason, COALESCE(u2.username,'—'), e.deleted_at, NULL
            FROM deleted_expenses e LEFT JOIN users u2 ON u2.id=e.deleted_by
            ORDER BY deleted_at DESC LIMIT 300
            """.trimIndent(),
            null
        ).use { c ->
            while (c.moveToNext()) {
                val rType = c.getString(0)
                if (typeFilter.isEmpty() || rType == typeFilter) {
                    list.add(
                        DeletedRecordItem(
                            recordType = rType,
                            recordRef = c.getString(1),
                            summary = c.getString(2),
                            reason = c.getString(3),
                            deletedBy = c.getString(4),
                            deletedAt = c.getString(5),
                            dataJson = if (c.isNull(6)) null else c.getString(6)
                        )
                    )
                }
            }
        }
        return list
    }

    // =========================================================================
    // DAILY CASH CLOSING
    // =========================================================================

    fun suggestedOpeningCash(date: String): Double {
        return scalarDouble(
            "SELECT counted_cash FROM cash_closings WHERE closing_date < ? ORDER BY closing_date DESC LIMIT 1",
            arrayOf(date)
        )
    }

    fun getCashClosing(date: String): CashClosing? {
        return db.rawQuery(
            "SELECT c.*, COALESCE(u.username,'—') AS uname FROM cash_closings c LEFT JOIN users u ON u.id=c.closed_by WHERE closing_date=?",
            arrayOf(date)
        ).use { c ->
            if (!c.moveToFirst()) null else readCashClosing(c)
        }
    }

    fun getCashClosingHistory(limit: Int = 45): List<CashClosing> {
        val list = mutableListOf<CashClosing>()
        db.rawQuery(
            "SELECT c.*, COALESCE(u.username,'—') AS uname FROM cash_closings c LEFT JOIN users u ON u.id=c.closed_by ORDER BY closing_date DESC LIMIT ?",
            arrayOf(limit.toString())
        ).use { c -> while (c.moveToNext()) list.add(readCashClosing(c)) }
        return list
    }

    fun getCashDaySummary(date: String, openingCash: Double): CashDaySummary {
        val cashSales = scalarDouble(
            "SELECT COALESCE(SUM(COALESCE(initial_paid, paid)),0) FROM sales WHERE lower(payment_method)='cash' AND date(created_at, '+6 hours')=?",
            arrayOf(date)
        )
        val dueCollections = scalarDouble(
            "SELECT COALESCE(SUM(amount),0) FROM customer_receipts WHERE lower(payment_method)='cash' AND date(created_at, '+6 hours')=?",
            arrayOf(date)
        )
        val supplierRefunds = scalarDouble(
            "SELECT COALESCE(SUM(refund_amount),0) FROM purchase_returns WHERE lower(refund_method)='cash' AND date(created_at, '+6 hours')=?",
            arrayOf(date)
        )
        val otherIn = scalarDouble(
            "SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='in' AND movement_date=?",
            arrayOf(date)
        )
        val expenses = scalarDouble(
            "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE lower(payment_method)='cash' AND expense_date=?",
            arrayOf(date)
        )
        val supplierPayments = scalarDouble(
            "SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE lower(payment_method)='cash' AND date(created_at, '+6 hours')=?",
            arrayOf(date)
        )
        val salesRefunds = scalarDouble(
            "SELECT COALESCE(SUM(COALESCE(refund_amount, total)),0) FROM sales_returns WHERE lower(refund_method)='cash' AND date(created_at, '+6 hours')=?",
            arrayOf(date)
        )
        val otherOut = scalarDouble(
            "SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='out' AND movement_date=?",
            arrayOf(date)
        )
        val expected = round2(
            openingCash + cashSales + dueCollections + supplierRefunds + otherIn -
                expenses - supplierPayments - salesRefunds - otherOut
        )

        val byMethod = mutableMapOf<String, Double>()
        db.rawQuery(
            "SELECT lower(payment_method), COALESCE(SUM(COALESCE(initial_paid, paid)),0) FROM sales WHERE date(created_at, '+6 hours')=? GROUP BY lower(payment_method)",
            arrayOf(date)
        ).use { c ->
            while (c.moveToNext()) {
                val m = c.getString(0)
                byMethod[m] = (byMethod[m] ?: 0.0) + c.getDouble(1)
            }
        }
        db.rawQuery(
            "SELECT lower(payment_method), COALESCE(SUM(amount),0) FROM customer_receipts WHERE date(created_at, '+6 hours')=? GROUP BY lower(payment_method)",
            arrayOf(date)
        ).use { c ->
            while (c.moveToNext()) {
                val m = c.getString(0)
                byMethod[m] = (byMethod[m] ?: 0.0) + c.getDouble(1)
            }
        }

        return CashDaySummary(
            date = date,
            openingCash = round2(openingCash),
            cashSales = round2(cashSales),
            dueCollections = round2(dueCollections),
            supplierRefunds = round2(supplierRefunds),
            otherCashIn = round2(otherIn),
            expenses = round2(expenses),
            supplierPayments = round2(supplierPayments),
            salesRefunds = round2(salesRefunds),
            otherCashOut = round2(otherOut),
            expectedCash = expected,
            receiptsByMethod = byMethod
        )
    }

    fun getCashMovements(date: String): List<CashMovement> {
        val list = mutableListOf<CashMovement>()
        db.rawQuery(
            "SELECT m.id, m.movement_date, m.movement_type, m.direction, m.amount, m.reason, COALESCE(u.username,'—') FROM cash_movements m LEFT JOIN users u ON u.id=m.user_id WHERE m.movement_date=? ORDER BY m.id",
            arrayOf(date)
        ).use { c ->
            while (c.moveToNext()) {
                list.add(CashMovement(c.getLong(0), c.getString(1), c.getString(2), c.getString(3), c.getDouble(4), c.getString(5), c.getString(6)))
            }
        }
        return list
    }

    fun getSalesByStaff(date: String): List<CashierDayStat> {
        val list = mutableListOf<CashierDayStat>()
        db.rawQuery(
            """
            SELECT COALESCE(u.username,'(not recorded)') AS who, COUNT(*) AS invoices, SUM(s.total) AS total,
                   SUM(CASE WHEN lower(s.payment_method)='cash' THEN COALESCE(s.initial_paid,s.paid) ELSE 0 END) AS cash,
                   SUM(CASE WHEN lower(s.payment_method)<>'cash' THEN COALESCE(s.initial_paid,s.paid) ELSE 0 END) AS noncash,
                   SUM(s.due) AS due
            FROM sales s LEFT JOIN users u ON u.id=s.user_id
            WHERE date(s.created_at, '+6 hours')=?
            GROUP BY who ORDER BY total DESC
            """.trimIndent(),
            arrayOf(date)
        ).use { c ->
            while (c.moveToNext()) {
                list.add(CashierDayStat(c.getString(0), c.getInt(1), c.getDouble(2), c.getDouble(3), c.getDouble(4), c.getDouble(5)))
            }
        }
        return list
    }

    fun saveCashClose(actor: UserAccount, date: String, opening: Double, counted: Double, note: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_cash_close")) return RepoResult.Err("Permission denied.")
        if (!DateUtils.isValidYmd(date) || date > DateUtils.todayYmd() || opening < 0 || counted < 0) {
            return RepoResult.Err("Enter a valid date (not in future) and non-negative amounts.")
        }
        val existing = getCashClosing(date)
        if (existing != null && actor.role != Role.ADMIN) {
            return RepoResult.Err("This day is already closed. Only an administrator can re-close it.")
        }
        val summary = getCashDaySummary(date, opening)
        val variance = round2(counted - summary.expectedCash)
        db.execSQL(
            """
            INSERT INTO cash_closings(closing_date,opening_cash,cash_sales,due_collections,expenses,supplier_payments,sales_refunds,supplier_refunds,other_cash_in,other_cash_out,expected_cash,counted_cash,variance,note,closed_by)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(closing_date) DO UPDATE SET
                opening_cash=excluded.opening_cash, cash_sales=excluded.cash_sales,
                due_collections=excluded.due_collections, expenses=excluded.expenses,
                supplier_payments=excluded.supplier_payments, sales_refunds=excluded.sales_refunds,
                supplier_refunds=excluded.supplier_refunds, other_cash_in=excluded.other_cash_in,
                other_cash_out=excluded.other_cash_out, expected_cash=excluded.expected_cash,
                counted_cash=excluded.counted_cash, variance=excluded.variance,
                note=excluded.note, closed_by=excluded.closed_by, created_at=CURRENT_TIMESTAMP
            """.trimIndent(),
            arrayOf(
                date, summary.openingCash, summary.cashSales, summary.dueCollections,
                summary.expenses, summary.supplierPayments, summary.salesRefunds,
                summary.supplierRefunds, summary.otherCashIn, summary.otherCashOut,
                summary.expectedCash, round2(counted), variance, note.trim(), actor.id
            )
        )
        logEvent(actor, "${if (existing != null) "Cash day re-closed" else "Cash day closed"} for $date: expected ${DateUtils.money(summary.expectedCash)}, counted ${DateUtils.money(counted)}")
        val msg = when {
            abs(variance) < 0.005 -> "Daily cash closing saved. Cash matches exactly."
            variance > 0 -> "Daily cash closing saved. Drawer is OVER by ${DateUtils.money(variance)}."
            else -> "Daily cash closing saved. Drawer is SHORT by ${DateUtils.money(-variance)}."
        }
        return RepoResult.Ok(Unit, msg)
    }

    fun deleteCashClosing(actor: UserAccount, date: String, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_cash_closing")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        val existing = getCashClosing(date) ?: return RepoResult.Err("Closing not found.")
        db.beginTransaction()
        try {
            archiveDeletedRecord(actor, "Cash Closing", date, "Expected ${DateUtils.money(existing.expectedCash)}, Counted ${DateUtils.money(existing.countedCash)}", JSONObject(mapOf("date" to date, "counted" to existing.countedCash)).toString(), reason)
            db.delete("cash_closings", "closing_date=?", arrayOf(date))
            logEvent(actor, "Cash closing for $date deleted (day reopened). Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Day $date reopened.")
    }

    fun saveCashMovement(actor: UserAccount, date: String, type: CashMovementType, amount: Double, reasonRaw: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "save_cash_movement")) return RepoResult.Err("Permission denied.")
        val reason = reasonRaw.trim()
        if (!DateUtils.isValidYmd(date) || date > DateUtils.todayYmd() || amount <= 0 || reason.isEmpty()) {
            return RepoResult.Err("Enter valid date, positive amount, and reason.")
        }
        val closed = getCashClosing(date) != null
        if (closed && actor.role != Role.ADMIN) {
            return RepoResult.Err("Day is already closed. Ask an administrator.")
        }
        val cv = ContentValues().apply {
            put("movement_date", date)
            put("movement_type", type.dbValue)
            put("direction", type.direction)
            put("amount", round2(amount))
            put("reason", reason.take(200))
            put("user_id", actor.id)
        }
        db.insert("cash_movements", null, cv)
        logEvent(actor, "Cash ${type.direction}: ${type.label} ${DateUtils.money(amount)} on $date — $reason")
        return RepoResult.Ok(Unit, "Cash entry saved." + if (closed) " Re-close day to update closing." else "")
    }

    fun deleteCashMovement(actor: UserAccount, id: Long, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "delete_cash_movement")) return RepoResult.Err("Permission denied.")
        if (reason.isBlank()) return RepoResult.Err("Give a reason.")
        db.beginTransaction()
        try {
            archiveDeletedRecord(actor, "Cash Entry", "#$id", "Deleted cash movement #$id", JSONObject(mapOf("id" to id)).toString(), reason)
            db.delete("cash_movements", "id=?", arrayOf(id.toString()))
            logEvent(actor, "Cash entry #$id deleted. Reason: $reason")
            db.setTransactionSuccessful()
        } finally {
            db.endTransaction()
        }
        return RepoResult.Ok(Unit, "Cash entry deleted.")
    }

    // =========================================================================
    // REPORTS, ANALYTICS, BACKUPS & HEALTH
    // =========================================================================

    fun getReportSummary(from: String, to: String): ReportSummary {
        val period = arrayOf(from, to)
        val revenue = scalarDouble("SELECT COALESCE(SUM(total),0) FROM sales WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val cogs = scalarDouble("SELECT COALESCE(SUM(si.net_qty*si.unit_cost),0) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE date(s.created_at, '+6 hours') BETWEEN ? AND ?", period)
        val expenses = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expense_date BETWEEN ? AND ?", period)
        val gross = revenue - cogs
        val net = gross - expenses
        val salesCollected = scalarDouble("SELECT COALESCE(SUM(COALESCE(initial_paid,paid)),0) FROM sales WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val salesDue = scalarDouble("SELECT COALESCE(SUM(due),0) FROM sales WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val purchasePaid = scalarDouble("SELECT COALESCE(SUM(paid),0) FROM purchases WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val purchaseDue = scalarDouble("SELECT COALESCE(SUM(due),0) FROM purchases WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val dueCollections = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM customer_receipts WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val supplierPaid = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM supplier_payments WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val salesRefunds = scalarDouble("SELECT COALESCE(SUM(COALESCE(refund_amount,total)),0) FROM sales_returns WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val supplierRefunds = scalarDouble("SELECT COALESCE(SUM(refund_amount),0) FROM purchase_returns WHERE refund_method<>'supplier_credit' AND date(created_at, '+6 hours') BETWEEN ? AND ?", period)
        val ownerIn = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='in' AND movement_date BETWEEN ? AND ?", period)
        val ownerOut = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE direction='out' AND movement_date BETWEEN ? AND ?", period)
        val ownerPaidExp = scalarDouble("SELECT COALESCE(SUM(amount),0) FROM expenses WHERE payment_method='owner' AND expense_date BETWEEN ? AND ?", period)

        return ReportSummary(
            from = from, to = to, revenue = revenue, cogs = cogs, grossProfit = gross,
            expenses = expenses, netProfit = net, salesCollected = salesCollected,
            salesDue = salesDue, purchasePaid = purchasePaid, purchaseDue = purchaseDue,
            dueCollections = dueCollections, supplierPaid = supplierPaid,
            salesRefunds = salesRefunds, supplierRefunds = supplierRefunds,
            ownerIn = ownerIn, ownerOut = ownerOut, ownerPaidExpenses = ownerPaidExp,
            shopPaidExpenses = expenses - ownerPaidExp,
            totalReceivables = scalarDouble("SELECT COALESCE(SUM(due),0) FROM sales"),
            totalPayables = scalarDouble("SELECT COALESCE(SUM(due),0) FROM purchases")
        )
    }

    fun exportCsv(actor: UserAccount, type: String, from: String, to: String): File {
        val dir = File(appContext.cacheDir, "exports").apply { if (!exists()) mkdirs() }
        val file = File(dir, "rayans-grocery-$type-$from-to-$to.csv")
        val sb = StringBuilder("\uFEFF") // UTF-8 BOM for Excel Bangla & ৳ support
        when (type) {
            "sales" -> {
                sb.appendLine("Invoice,Date,Customer,Phone,Subtotal,Discount,Total after returns,Paid,Due,Payment method,Cashier")
                db.rawQuery(
                    """
                    SELECT s.invoice_no, s.created_at, s.customer_name, s.customer_phone, s.subtotal, s.discount,
                           s.total, s.paid, s.due, s.payment_method, COALESCE(u.username,'')
                    FROM sales s LEFT JOIN users u ON u.id=s.user_id
                    WHERE date(s.created_at, '+6 hours') BETWEEN ? AND ? ORDER BY s.id DESC
                    """.trimIndent(),
                    arrayOf(from, to)
                ).use { c ->
                    while (c.moveToNext()) {
                        val cols = listOf(
                            c.getString(0), DateUtils.formatUtcToDhaka(c.getString(1), "yyyy-MM-dd HH:mm"),
                            c.getString(2), c.getString(3), c.getDouble(4).toString(), c.getDouble(5).toString(),
                            c.getDouble(6).toString(), c.getDouble(7).toString(), c.getDouble(8).toString(),
                            c.getString(9), c.getString(10)
                        )
                        sb.appendLine(cols.joinToString(",") { csvEsc(it) })
                    }
                }
            }
            "expenses" -> {
                sb.appendLine("Date,Category,Description,Amount,Payment method,Note")
                db.rawQuery(
                    "SELECT expense_date, category, description, amount, payment_method, note FROM expenses WHERE expense_date BETWEEN ? AND ? ORDER BY expense_date DESC, id DESC",
                    arrayOf(from, to)
                ).use { c ->
                    while (c.moveToNext()) {
                        val cols = listOf(c.getString(0), c.getString(1), c.getString(2), c.getDouble(3).toString(), c.getString(4), c.getString(5))
                        sb.appendLine(cols.joinToString(",") { csvEsc(it) })
                    }
                }
            }
            else -> {
                val r = getReportSummary(from, to)
                sb.appendLine("${csvEsc(getSettings().shopName)} - Financial Summary")
                sb.appendLine("From,$from,To,$to")
                sb.appendLine("Net sales revenue,${String.format(Locale.US, "%.2f", r.revenue)}")
                sb.appendLine("Cost of goods sold,${String.format(Locale.US, "%.2f", r.cogs)}")
                sb.appendLine("Gross profit,${String.format(Locale.US, "%.2f", r.grossProfit)}")
                sb.appendLine("Operating expenses,${String.format(Locale.US, "%.2f", r.expenses)}")
                sb.appendLine("Net operating profit,${String.format(Locale.US, "%.2f", r.netProfit)}")
            }
        }
        file.writeText(sb.toString(), Charsets.UTF_8)
        logEvent(actor, "Report exported: $type $from to $to")
        return file
    }

    fun getAnalytics(from: String, to: String): AnalyticsData {
        val period = arrayOf(from, to)
        val revenue = scalarDouble("SELECT COALESCE(SUM(total),0) FROM sales WHERE date(created_at, '+6 hours') BETWEEN ? AND ?", period)

        val best = mutableListOf<ProductStat>()
        db.rawQuery(
            """
            SELECT si.product_name, SUM(si.net_qty) qty, SUM(si.net_qty*si.unit_price) rev, SUM(si.net_qty*si.unit_cost) cost
            FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id
            WHERE date(s.created_at, '+6 hours') BETWEEN ? AND ?
            GROUP BY si.product_name ORDER BY qty DESC LIMIT 10
            """.trimIndent(),
            period
        ).use { c -> while (c.moveToNext()) best.add(ProductStat(c.getString(0), c.getDouble(1), c.getDouble(2), c.getDouble(2) - c.getDouble(3))) }

        val cats = mutableListOf<CategoryStat>()
        db.rawQuery(
            """
            SELECT COALESCE(c.name,'Uncategorized') category, SUM(si.net_qty*si.unit_price) rev
            FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id
            LEFT JOIN products p ON p.id=si.product_id LEFT JOIN categories c ON c.id=p.category_id
            WHERE date(s.created_at, '+6 hours') BETWEEN ? AND ?
            GROUP BY category ORDER BY rev DESC
            """.trimIndent(),
            period
        ).use { c -> while (c.moveToNext()) cats.add(CategoryStat(c.getString(0), c.getDouble(1))) }

        val profits = mutableListOf<ProductProfitStat>()
        db.rawQuery(
            """
            SELECT si.product_name, SUM(si.net_qty*(si.unit_price-si.unit_cost)) profit
            FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id
            WHERE date(s.created_at, '+6 hours') BETWEEN ? AND ?
            GROUP BY si.product_name ORDER BY profit DESC LIMIT 10
            """.trimIndent(),
            period
        ).use { c -> while (c.moveToNext()) profits.add(ProductProfitStat(c.getString(0), c.getDouble(1))) }

        val today = DateUtils.todayYmd()
        val slow = mutableListOf<SlowStockStat>()
        db.rawQuery(
            """
            SELECT p.name, p.stock_qty, p.unit,
                   COALESCE((SELECT SUM(si.net_qty) FROM v_sale_lines si JOIN sales s ON s.id=si.sale_id WHERE si.product_id=p.id AND date(s.created_at, '+6 hours')>=date(?, '-60 day')),0) AS sold
            FROM products p WHERE p.active=1 ORDER BY sold ASC, p.stock_qty DESC LIMIT 10
            """.trimIndent(),
            arrayOf(today)
        ).use { c -> while (c.moveToNext()) slow.add(SlowStockStat(c.getString(0), c.getDouble(1), c.getString(2), c.getDouble(3))) }

        return AnalyticsData(revenue, best, cats, profits, slow)
    }

    fun createManualBackup(actor: UserAccount): RepoResult<File> {
        if (!Permissions.canAction(actor.role, "manual_backup")) return RepoResult.Err("Permission denied.")
        return try {
            val file = backupManager.createSnapshotFile("manual")
            db.execSQL("INSERT INTO backup_log(filename,backup_type) VALUES(?, 'manual')", arrayOf(file.name))
            logEvent(actor, "Manual backup created: ${file.name}")
            RepoResult.Ok(file, "Backup created: ${file.name}")
        } catch (e: Throwable) {
            RepoResult.Err("Backup failed: ${e.message}")
        }
    }

    fun restoreBackup(actor: UserAccount, uri: Uri): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "restore_backup")) return RepoResult.Err("Permission denied.")
        val problem = backupManager.restoreFromUri(uri, actor.username)
        return if (problem != null) RepoResult.Err(problem)
        else RepoResult.Ok(Unit, "Backup restored. Please sign in again.")
    }

    fun fixSaleBalance(actor: UserAccount, saleId: Long, paid: Double, due: Double, reason: String): RepoResult<Unit> {
        if (!Permissions.canAction(actor.role, "fix_sale_balance")) return RepoResult.Err("Permission denied.")
        val sale = getSaleDetails(saleId)?.first ?: return RepoResult.Err("Invoice not found.")
        if (paid < 0 || due < 0 || reason.isBlank()) return RepoResult.Err("Enter non-negative amounts and a reason.")
        if (abs((paid + due) - sale.total) > 0.01) {
            return RepoResult.Err("Paid + due must equal invoice total (${DateUtils.money(sale.total)}).")
        }
        val cv = ContentValues().apply {
            put("paid", round2(paid))
            put("due", round2(due))
        }
        db.update("sales", cv, "id=?", arrayOf(saleId.toString()))
        logEvent(actor, "Invoice ${sale.invoiceNo} balance corrected: paid ${DateUtils.money(sale.paid)} → ${DateUtils.money(paid)}, due ${DateUtils.money(sale.due)} → ${DateUtils.money(due)}. Reason: $reason")
        return RepoResult.Ok(Unit, "Invoice ${sale.invoiceNo} corrected.")
    }

    // =========================================================================
    // INTERNAL HELPERS (Batches, Movements, Doc Numbers, Cursors)
    // =========================================================================

    private fun nextDocNo(table: String, column: String, prefix: String): String {
        val last = scalarString("SELECT $column FROM $table WHERE $column LIKE ? ORDER BY id DESC LIMIT 1", arrayOf("$prefix%"))
        val num = if (last != null && last.length > prefix.length) {
            (last.substring(prefix.length).toIntOrNull() ?: 0) + 1
        } else 1
        return prefix + num.toString().padStart(4, '0')
    }

    private fun recordMovement(
        actor: UserAccount,
        productId: Long,
        type: String,
        qty: Double,
        cost: Double,
        refType: String,
        refId: Long?,
        note: String
    ) {
        val cv = ContentValues().apply {
            put("product_id", productId)
            put("movement_type", type)
            put("quantity", qty)
            put("unit_cost", cost)
            put("reference_type", refType)
            if (refId != null) put("reference_id", refId) else putNull("reference_id")
            put("note", note)
            put("user_id", actor.id)
        }
        db.insert("stock_movements", null, cv)
    }

    private fun insertBatch(
        actor: UserAccount,
        productId: Long,
        batchCode: String,
        sourceType: String,
        sourceId: Long?,
        qty: Double,
        cost: Double,
        expiry: String?
    ) {
        val cv = ContentValues().apply {
            put("product_id", productId)
            put("batch_code", batchCode)
            put("source_type", sourceType)
            if (sourceId != null) put("source_id", sourceId) else putNull("source_id")
            put("quantity_in", qty)
            put("quantity_remaining", qty)
            put("unit_cost", cost)
            if (expiry != null) put("expiry_date", expiry) else putNull("expiry_date")
            put("user_id", actor.id)
        }
        db.insert("product_batches", null, cv)
    }

    private fun addBatchCapped(
        actor: UserAccount,
        productId: Long,
        qty: Double,
        cost: Double,
        sourceType: String,
        sourceId: Long,
        code: String
    ) {
        val stockNow = scalarDouble("SELECT stock_qty FROM products WHERE id=?", arrayOf(productId.toString()))
        val batchedNow = scalarDouble("SELECT COALESCE(SUM(quantity_remaining),0) FROM product_batches WHERE product_id=?", arrayOf(productId.toString()))
        val room = max(0.0, stockNow - batchedNow)
        val add = min(qty, room)
        if (add > AppConstants.EPS) {
            insertBatch(actor, productId, code, sourceType, sourceId, add, cost, null)
        }
    }

    private fun consumeBatches(productId: Long, qty: Double, sourceType: String? = null, sourceId: Long? = null): Double {
        var remaining = qty
        var taken = 0.0
        val where = StringBuilder("product_id=? AND quantity_remaining>0")
        val args = mutableListOf(productId.toString())
        if (sourceType != null && sourceId != null) {
            where.append(" AND source_type=? AND source_id=?")
            args.add(sourceType)
            args.add(sourceId.toString())
        }
        val batches = mutableListOf<Pair<Long, Double>>()
        db.rawQuery(
            "SELECT id, quantity_remaining FROM product_batches WHERE $where ORDER BY CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END, expiry_date, id",
            args.toTypedArray()
        ).use { c ->
            while (c.moveToNext()) batches.add(c.getLong(0) to c.getDouble(1))
        }
        for ((bid, bRem) in batches) {
            if (remaining <= AppConstants.EPS) break
            val take = min(remaining, bRem)
            db.execSQL("UPDATE product_batches SET quantity_remaining=quantity_remaining-? WHERE id=?", arrayOf(take, bid))
            remaining -= take
            taken += take
        }
        return round6(taken)
    }

    private fun archiveDeletedRecord(
        actor: UserAccount,
        type: String,
        ref: String,
        summary: String,
        json: String,
        reason: String
    ) {
        val cv = ContentValues().apply {
            put("record_type", type)
            put("record_ref", ref)
            put("summary", summary)
            put("data_json", json)
            put("reason", reason.trim().take(200))
            put("deleted_by", actor.id)
        }
        db.insert("deleted_records", null, cv)
    }

    private fun csvEsc(v: String): String {
        val needsQuote = v.contains(',') || v.contains('"') || v.contains('\n') || v.contains('\r')
        return if (needsQuote) "\"${v.replace("\"", "\"\"")}\"" else v
    }

    private fun readUser(c: android.database.Cursor): UserAccount {
        return UserAccount(
            id = c.getLong(c.getColumnIndexOrThrow("id")),
            username = c.getString(c.getColumnIndexOrThrow("username")),
            role = Role.fromDb(c.getString(c.getColumnIndexOrThrow("role"))),
            active = c.getInt(c.getColumnIndexOrThrow("active")) == 1,
            mustChangePassword = c.getInt(c.getColumnIndexOrThrow("must_change_password")) == 1,
            lastLoginAt = c.getColumnIndexOrThrow("last_login_at").let { if (c.isNull(it)) null else c.getString(it) },
            passwordChangedAt = c.getColumnIndexOrThrow("password_changed_at").let { if (c.isNull(it)) null else c.getString(it) },
            createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
        )
    }

    private fun readProduct(c: android.database.Cursor): Product {
        return Product(
            id = c.getLong(c.getColumnIndexOrThrow("id")),
            name = c.getString(c.getColumnIndexOrThrow("name")),
            sku = c.getString(c.getColumnIndexOrThrow("sku")),
            barcode = c.getString(c.getColumnIndexOrThrow("barcode")),
            categoryId = c.getColumnIndexOrThrow("category_id").let { if (c.isNull(it)) null else c.getLong(it) },
            categoryName = c.getString(c.getColumnIndexOrThrow("cname")),
            unit = c.getString(c.getColumnIndexOrThrow("unit")),
            purchasePrice = c.getDouble(c.getColumnIndexOrThrow("purchase_price")),
            sellingPrice = c.getDouble(c.getColumnIndexOrThrow("selling_price")),
            wholesalePrice = c.getDouble(c.getColumnIndexOrThrow("wholesale_price")),
            stockQty = c.getDouble(c.getColumnIndexOrThrow("stock_qty")),
            minStock = c.getDouble(c.getColumnIndexOrThrow("min_stock")),
            expiryDate = c.getColumnIndexOrThrow("expiry_date").let { if (c.isNull(it)) null else c.getString(it) },
            notes = c.getString(c.getColumnIndexOrThrow("notes")),
            active = c.getInt(c.getColumnIndexOrThrow("active")) == 1,
            updatedAt = c.getString(c.getColumnIndexOrThrow("updated_at"))
        )
    }

    private fun readSale(c: android.database.Cursor): Sale {
        val paid = c.getDouble(c.getColumnIndexOrThrow("paid"))
        val initIdx = c.getColumnIndexOrThrow("initial_paid")
        return Sale(
            id = c.getLong(c.getColumnIndexOrThrow("id")),
            invoiceNo = c.getString(c.getColumnIndexOrThrow("invoice_no")),
            customerId = c.getColumnIndexOrThrow("customer_id").let { if (c.isNull(it)) null else c.getLong(it) },
            customerName = c.getString(c.getColumnIndexOrThrow("customer_name")),
            customerPhone = c.getString(c.getColumnIndexOrThrow("customer_phone")),
            subtotal = c.getDouble(c.getColumnIndexOrThrow("subtotal")),
            discount = c.getDouble(c.getColumnIndexOrThrow("discount")),
            total = c.getDouble(c.getColumnIndexOrThrow("total")),
            paid = paid,
            initialPaid = if (c.isNull(initIdx)) paid else c.getDouble(initIdx),
            due = c.getDouble(c.getColumnIndexOrThrow("due")),
            paymentMethod = c.getString(c.getColumnIndexOrThrow("payment_method")),
            note = c.getString(c.getColumnIndexOrThrow("note")),
            username = c.getString(c.getColumnIndexOrThrow("uname")),
            createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
        )
    }

    private fun readCashClosing(c: android.database.Cursor): CashClosing {
        return CashClosing(
            closingDate = c.getString(c.getColumnIndexOrThrow("closing_date")),
            openingCash = c.getDouble(c.getColumnIndexOrThrow("opening_cash")),
            cashSales = c.getDouble(c.getColumnIndexOrThrow("cash_sales")),
            dueCollections = c.getDouble(c.getColumnIndexOrThrow("due_collections")),
            expenses = c.getDouble(c.getColumnIndexOrThrow("expenses")),
            supplierPayments = c.getDouble(c.getColumnIndexOrThrow("supplier_payments")),
            salesRefunds = c.getDouble(c.getColumnIndexOrThrow("sales_refunds")),
            supplierRefunds = c.getDouble(c.getColumnIndexOrThrow("supplier_refunds")),
            otherCashIn = c.getDouble(c.getColumnIndexOrThrow("other_cash_in")),
            otherCashOut = c.getDouble(c.getColumnIndexOrThrow("other_cash_out")),
            expectedCash = c.getDouble(c.getColumnIndexOrThrow("expected_cash")),
            countedCash = c.getDouble(c.getColumnIndexOrThrow("counted_cash")),
            variance = c.getDouble(c.getColumnIndexOrThrow("variance")),
            note = c.getString(c.getColumnIndexOrThrow("note")),
            closedBy = c.getString(c.getColumnIndexOrThrow("uname")),
            createdAt = c.getString(c.getColumnIndexOrThrow("created_at"))
        )
    }
}
