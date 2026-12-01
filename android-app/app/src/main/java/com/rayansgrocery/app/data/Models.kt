package com.rayansgrocery.app.data

object AppConstants {
    const val APP_NAME = "Rayan's Grocery"
    const val APP_VERSION = "8.2.0"
    const val SCHEMA_VERSION = 10
    const val DEFAULT_ADMIN_PASSWORD = "ChangeMe123!"
    const val MIN_PASSWORD_LENGTH = 10
    const val AUTO_BACKUP_KEEP = 30
    const val LOGIN_MAX_FAILURES = 5
    const val LOGIN_LOCK_MINUTES = 15
    const val SESSION_IDLE_MS = 30L * 60L * 1000L
    const val EPS = 0.000001

    val DEFAULT_CATEGORIES = listOf(
        "Rice, Lentils & Grains", "Oil & Ghee", "Spices", "Biscuits & Snacks",
        "Beverages", "Dairy & Eggs", "Personal Care", "Household Cleaning",
        "Frozen Foods", "Baby Products", "Bakery", "Canned & Packaged Foods",
        "Fresh Produce", "Other"
    )

    val UNITS = listOf(
        "kg" to "Kilogram (kg)",
        "g" to "Gram (g)",
        "litre" to "Litre (L)",
        "ml" to "Millilitre (ml)",
        "piece" to "Piece",
        "packet" to "Packet",
        "carton" to "Carton",
        "dozen" to "Dozen",
        "bottle" to "Bottle",
        "box" to "Box"
    )

    val EXPENSE_CATEGORIES = listOf(
        "Shop Rent", "Electricity", "Water", "Employee Salary",
        "Transport", "Packaging", "Internet & Phone", "Repair & Maintenance",
        "Shop setup & equipment", "Licence & fees", "Other"
    )
}

enum class Role(val dbValue: String, val label: String) {
    ADMIN("admin", "Administrator"),
    CASHIER("cashier", "Cashier"),
    INVENTORY("inventory", "Inventory");

    companion object {
        fun fromDb(value: String?): Role = entries.firstOrNull { it.dbValue == value } ?: CASHIER
    }
}

enum class PaymentMethod(val dbValue: String, val label: String) {
    CASH("cash", "Cash"),
    BKASH("bkash", "bKash"),
    NAGAD("nagad", "Nagad"),
    BANK("bank", "Bank / Card");

    companion object {
        fun fromDb(value: String?): PaymentMethod = entries.firstOrNull { it.dbValue == value } ?: CASH
    }
}

enum class ExpenseMethod(val dbValue: String, val label: String) {
    CASH("cash", "Cash (shop drawer)"),
    BKASH("bkash", "bKash"),
    NAGAD("nagad", "Nagad"),
    BANK("bank", "Bank / Card"),
    OWNER("owner", "Paid by owner (not shop cash)");

    companion object {
        fun fromDb(value: String?): ExpenseMethod = entries.firstOrNull { it.dbValue == value } ?: CASH
    }
}

enum class CashMovementType(val dbValue: String, val direction: String, val label: String) {
    FLOAT_IN("float_in", "in", "Change float added to drawer"),
    OWNER_INVESTMENT("owner_investment", "in", "Owner put cash into the business"),
    BANK_WITHDRAWAL("bank_withdrawal", "in", "Cash withdrawn from bank for the shop"),
    OTHER_IN("other_in", "in", "Other cash in"),
    OWNER_DRAWING("owner_drawing", "out", "Owner took cash for personal use"),
    BANK_DEPOSIT("bank_deposit", "out", "Cash deposited to bank"),
    FLOAT_OUT("float_out", "out", "Change float removed from drawer"),
    OTHER_OUT("other_out", "out", "Other cash out");

    companion object {
        fun fromDb(value: String?): CashMovementType = entries.firstOrNull { it.dbValue == value } ?: FLOAT_IN
    }
}

enum class LabelStock(
    val dbValue: String,
    val label: String,
    val widthMm: Float,
    val heightMm: Float,
    val isSheet: Boolean,
    val cols: Int,
    val rows: Int
) {
    A4_3X8("a4-3x8", "A4 sheet 3×8 (63.5×33.9 mm)", 63.5f, 33.9f, true, 3, 8),
    A4_4X10("a4-4x10", "A4 sheet 4×10 (48.5×25.4 mm)", 48.5f, 25.4f, true, 4, 10),
    ROLL_38X25("roll-38x25", "Thermal roll 38×25 mm", 38f, 25f, false, 1, 1),
    ROLL_50X30("roll-50x30", "Thermal roll 50×30 mm", 50f, 30f, false, 1, 1);

    companion object {
        fun fromDb(value: String?): LabelStock = entries.firstOrNull { it.dbValue == value } ?: A4_3X8
    }
}

enum class AppPage(val route: String) {
    DASHBOARD("dashboard"),
    SALES("sales"),
    INVOICE("invoice"),
    CUSTOMERS("customers"),
    CASHBOOK("cashbook"),
    PRODUCTS("products"),
    INVENTORY("inventory"),
    PURCHASES("purchases"),
    RETURNS("returns"),
    EXPENSES("expenses"),
    BARCODE("barcode"),
    PRICING("pricing"),
    REPORTS("reports"),
    ANALYTICS("analytics"),
    STAFF("staff"),
    BACKUPS("backups"),
    DELETED("deleted"),
    HEALTH("health"),
    SETTINGS("settings"),
    ACCOUNT("account")
}

object Permissions {
    fun canPage(role: Role, page: AppPage): Boolean = when (role) {
        Role.ADMIN -> true
        Role.CASHIER -> page in setOf(
            AppPage.DASHBOARD, AppPage.SALES, AppPage.INVOICE, AppPage.CUSTOMERS,
            AppPage.CASHBOOK, AppPage.PRODUCTS, AppPage.RETURNS, AppPage.EXPENSES,
            AppPage.BARCODE, AppPage.ACCOUNT
        )
        Role.INVENTORY -> page in setOf(
            AppPage.DASHBOARD, AppPage.PRODUCTS, AppPage.INVENTORY, AppPage.PURCHASES,
            AppPage.RETURNS, AppPage.BARCODE, AppPage.ACCOUNT
        )
    }

    fun canAction(role: Role, action: String): Boolean = when (action) {
        "checkout", "record_customer_payment", "send_due_whatsapp", "sales_return",
        "save_expense", "save_cash_close", "save_cash_movement" ->
            role == Role.ADMIN || role == Role.CASHIER

        "save_product", "save_category", "stock_adjustment", "save_purchase",
        "save_supplier", "purchase_return", "generate_barcodes" ->
            role == Role.ADMIN || role == Role.INVENTORY

        else -> role == Role.ADMIN
    }
}

data class ShopSettings(
    val shopName: String = AppConstants.APP_NAME,
    val tagline: String = "সাধ্যের মাঝেই সেরা বাজার",
    val ownerName: String = "",
    val phone: String = "",
    val address: String = "",
    val currency: String = "BDT",
    val language: String = "en",
    val receiptWidth: String = "80",
    val receiptMarginMm: Double = 3.0,
    val receiptFontPt: Double = 9.0,
    val labelSize: String = "a4-3x8"
) {
    val currencySymbol: String get() = if (currency == "USD") "$" else "৳"
}

data class UserAccount(
    val id: Long,
    val username: String,
    val role: Role,
    val active: Boolean,
    val mustChangePassword: Boolean,
    val lastLoginAt: String?,
    val passwordChangedAt: String?,
    val createdAt: String
)

data class Category(
    val id: Long,
    val name: String,
    val description: String,
    val productCount: Int = 0
)

data class Product(
    val id: Long,
    val name: String,
    val sku: String,
    val barcode: String,
    val categoryId: Long?,
    val categoryName: String,
    val unit: String,
    val purchasePrice: Double,
    val sellingPrice: Double,
    val wholesalePrice: Double,
    val stockQty: Double,
    val minStock: Double,
    val expiryDate: String?,
    val notes: String,
    val active: Boolean,
    val updatedAt: String
)

data class CartItem(
    val product: Product,
    val qty: Double
)

data class Sale(
    val id: Long,
    val invoiceNo: String,
    val customerId: Long?,
    val customerName: String,
    val customerPhone: String,
    val subtotal: Double,
    val discount: Double,
    val total: Double,
    val paid: Double,
    val initialPaid: Double,
    val due: Double,
    val paymentMethod: String,
    val note: String,
    val username: String,
    val createdAt: String
)

data class SaleItem(
    val id: Long,
    val saleId: Long,
    val productId: Long?,
    val productName: String,
    val unit: String,
    val quantity: Double,
    val unitPrice: Double,
    val unitCost: Double,
    val lineTotal: Double,
    val batchedQty: Double?
)

data class SaleReturnRef(
    val returnNo: String,
    val total: Double,
    val createdAt: String
)

data class CustomerSummary(
    val name: String,
    val phone: String,
    val invoices: Int,
    val billed: Double,
    val paid: Double,
    val due: Double,
    val lastSale: String?
)

data class CustomerReceipt(
    val id: Long,
    val customerName: String,
    val customerPhone: String,
    val amount: Double,
    val paymentMethod: String,
    val note: String,
    val username: String,
    val saleId: Long?,
    val createdAt: String
)

data class Supplier(
    val id: Long,
    val name: String,
    val phone: String,
    val address: String,
    val notes: String,
    val balance: Double,
    val purchaseCount: Int
)

data class PurchaseCartItem(
    val product: Product,
    val qty: Double,
    val cost: Double
)

data class Purchase(
    val id: Long,
    val purchaseNo: String,
    val supplierId: Long?,
    val supplierName: String,
    val subtotal: Double,
    val paid: Double,
    val due: Double,
    val paymentMethod: String,
    val note: String,
    val username: String,
    val createdAt: String
)

data class SupplierPayment(
    val id: Long,
    val supplierName: String,
    val purchaseNo: String?,
    val amount: Double,
    val paymentMethod: String,
    val note: String,
    val username: String,
    val createdAt: String
)

data class ProductBatch(
    val id: Long,
    val productId: Long,
    val productName: String,
    val unit: String,
    val batchCode: String,
    val sourceType: String,
    val quantityIn: Double,
    val quantityRemaining: Double,
    val unitCost: Double,
    val expiryDate: String?
)

data class StockMovement(
    val id: Long,
    val productName: String,
    val unit: String,
    val movementType: String,
    val quantity: Double,
    val unitCost: Double,
    val referenceType: String,
    val note: String,
    val username: String,
    val createdAt: String
)

data class ReturnablePurchaseItem(
    val itemId: Long,
    val purchaseId: Long,
    val purchaseNo: String,
    val productName: String,
    val supplierName: String,
    val unit: String,
    val unitCost: Double,
    val purchaseDue: Double,
    val returnable: Double
)

data class ReturnableSaleItem(
    val itemId: Long,
    val saleId: Long,
    val invoiceNo: String,
    val productName: String,
    val customerName: String,
    val unit: String,
    val unitPrice: Double,
    val returnable: Double,
    val createdAt: String
)

data class ReturnRecord(
    val id: Long,
    val isSalesReturn: Boolean,
    val returnNo: String,
    val originalNo: String,
    val party: String,
    val total: Double,
    val dueCredit: Double?,
    val refundAmount: Double?,
    val refundMethod: String,
    val username: String,
    val createdAt: String
)

data class Expense(
    val id: Long,
    val category: String,
    val description: String,
    val amount: Double,
    val paymentMethod: String,
    val note: String,
    val expenseDate: String,
    val username: String,
    val createdAt: String
)

data class DeletedExpense(
    val id: Long,
    val originalId: Long,
    val category: String,
    val description: String,
    val amount: Double,
    val paymentMethod: String,
    val expenseDate: String,
    val reason: String,
    val username: String,
    val deletedAt: String
)

data class DeletedRecordItem(
    val recordType: String,
    val recordRef: String,
    val summary: String,
    val reason: String,
    val deletedBy: String,
    val deletedAt: String,
    val dataJson: String?
)

data class CashDaySummary(
    val date: String,
    val openingCash: Double,
    val cashSales: Double,
    val dueCollections: Double,
    val supplierRefunds: Double,
    val otherCashIn: Double,
    val expenses: Double,
    val supplierPayments: Double,
    val salesRefunds: Double,
    val otherCashOut: Double,
    val expectedCash: Double,
    val receiptsByMethod: Map<String, Double>
)

data class CashClosing(
    val closingDate: String,
    val openingCash: Double,
    val cashSales: Double,
    val dueCollections: Double,
    val expenses: Double,
    val supplierPayments: Double,
    val salesRefunds: Double,
    val supplierRefunds: Double,
    val otherCashIn: Double,
    val otherCashOut: Double,
    val expectedCash: Double,
    val countedCash: Double,
    val variance: Double,
    val note: String,
    val closedBy: String,
    val createdAt: String
)

data class CashMovement(
    val id: Long,
    val movementDate: String,
    val movementType: String,
    val direction: String,
    val amount: Double,
    val reason: String,
    val username: String
)

data class CashierDayStat(
    val username: String,
    val invoices: Int,
    val total: Double,
    val cash: Double,
    val nonCash: Double,
    val due: Double
)

data class ActivityEntry(
    val id: Long,
    val event: String,
    val username: String,
    val createdAt: String
)

data class ReportSummary(
    val from: String,
    val to: String,
    val revenue: Double,
    val cogs: Double,
    val grossProfit: Double,
    val expenses: Double,
    val netProfit: Double,
    val salesCollected: Double,
    val salesDue: Double,
    val purchasePaid: Double,
    val purchaseDue: Double,
    val dueCollections: Double,
    val supplierPaid: Double,
    val salesRefunds: Double,
    val supplierRefunds: Double,
    val ownerIn: Double,
    val ownerOut: Double,
    val ownerPaidExpenses: Double,
    val shopPaidExpenses: Double,
    val totalReceivables: Double,
    val totalPayables: Double
)

data class AnalyticsData(
    val revenue: Double,
    val bestSellers: List<ProductStat>,
    val categoryRevenue: List<CategoryStat>,
    val mostProfitable: List<ProductProfitStat>,
    val slowMoving: List<SlowStockStat>
)

data class ProductStat(val name: String, val qty: Double, val revenue: Double, val profit: Double)
data class CategoryStat(val category: String, val revenue: Double)
data class ProductProfitStat(val name: String, val profit: Double)
data class SlowStockStat(val name: String, val stockQty: Double, val unit: String, val soldQty: Double)

data class BackupFileInfo(
    val name: String,
    val typeLabel: String,
    val sizeBytes: Long,
    val lastModifiedMs: Long
)

data class HealthReport(
    val checks: List<HealthCheckItem>,
    val unbalancedSales: List<Sale>,
    val negativeStock: List<Product>,
    val batchDrift: List<BatchDriftItem>,
    val duplicateBarcodes: List<DuplicateBarcodeItem>,
    val invalidBarcodes: List<Product>,
    val inconsistentPurchases: List<Purchase>,
    val migrations: List<MigrationEntry>
)

data class HealthCheckItem(val label: String, val value: String, val ok: Boolean)
data class BatchDriftItem(val name: String, val unit: String, val stockQty: Double, val batchedQty: Double)
data class DuplicateBarcodeItem(val barcode: String, val names: String, val count: Int)
data class MigrationEntry(val version: Int, val appVersion: String, val description: String, val appliedAt: String)

data class DashboardOverview(
    val todaySales: Double,
    val todayProfit: Double,
    val stockItems: Int,
    val customerDue: Double,
    val recentActivities: List<ActivityEntry>,
    val backupNotice: String?
)
