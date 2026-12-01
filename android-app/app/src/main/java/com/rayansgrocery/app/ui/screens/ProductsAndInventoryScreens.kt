package com.rayansgrocery.app.ui.screens

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Archive
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Restore
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.AppConstants
import com.rayansgrocery.app.data.Category
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.Product
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.CameraBarcodeScannerDialog
import com.rayansgrocery.app.ui.components.ConfirmActionDialog
import com.rayansgrocery.app.ui.components.MetricCard
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.StatusTag
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandMint
import com.rayansgrocery.app.ui.theme.BrandPeach
import com.rayansgrocery.app.ui.theme.BrandSky
import com.rayansgrocery.app.ui.theme.TextMuted

@Composable
fun ProductsScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val canEdit = Permissions.canAction(actor.role, "save_product")
    val canArchive = Permissions.canAction(actor.role, "delete_product")
    val canAddCat = Permissions.canAction(actor.role, "save_category")

    val categories = remember(refreshTick) { repo.getCategories() }
    var search by remember { mutableStateOf("") }
    var selectedCategoryId by remember { mutableStateOf(0L) }
    val products = remember(refreshTick, search, selectedCategoryId) {
        repo.getProducts(query = search, categoryId = selectedCategoryId, active = true)
    }
    val archived = remember(refreshTick, actor.role) {
        if (actor.role == Role.ADMIN) repo.getProducts(active = false) else emptyList()
    }
    val lowCount = remember(products) { products.count { it.minStock > 0 && it.stockQty <= it.minStock } }

    var showProductForm by remember { mutableStateOf(false) }
    var editingProduct by remember { mutableStateOf<Product?>(null) }
    var archivingProduct by remember { mutableStateOf<Product?>(null) }
    var newCategoryName by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text("Products & Inventory", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
                Text(if (canEdit) "Manage items, fractional units, and stock" else "View-only catalog", fontSize = 12.sp, color = TextMuted)
            }
            if (canEdit) {
                Button(onClick = { editingProduct = null; showProductForm = true }) {
                    Icon(Icons.Default.Add, contentDescription = null, modifier = Modifier.size(18.dp))
                    Spacer(Modifier.width(4.dp))
                    Text("Add")
                }
            }
        }

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Active", products.size.toString(), "Matching items", BrandMint, Modifier.weight(1f))
            MetricCard("Categories", categories.size.toString(), "Grocery groups", BrandSky, Modifier.weight(1f))
            MetricCard("Low Stock", lowCount.toString(), "At/below min", BrandPeach, Modifier.weight(1f))
        }

        PanelCard(title = "Find Products") {
            OutlinedTextField(
                value = search,
                onValueChange = { search = it },
                label = { Text("Search name, SKU or barcode") },
                singleLine = true,
                modifier = Modifier.fillMaxWidth()
            )
            Spacer(Modifier.height(8.dp))
            val filterOptions = listOf(Category(0L, "All categories", "")) + categories
            AppDropdown(
                label = "Category",
                items = filterOptions,
                selectedItem = filterOptions.firstOrNull { it.id == selectedCategoryId } ?: filterOptions.first(),
                itemLabel = { if (it.id == 0L) it.name else "${it.name} (${it.productCount})" },
                onSelect = { selectedCategoryId = it.id }
            )
        }

        if (canAddCat) {
            PanelCard(title = "Add Category") {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                    OutlinedTextField(
                        value = newCategoryName,
                        onValueChange = { newCategoryName = it },
                        label = { Text("New category name") },
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                    Button(onClick = {
                        when (val res = repo.saveCategory(actor, newCategoryName)) {
                            is RepoResult.Ok -> { newCategoryName = ""; onFeedback(res.message, false); onChanged() }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    }) { Text("Add") }
                }
            }
        }

        PanelCard(title = "Product List (${products.size})") {
            if (products.isEmpty()) {
                Text("No products found.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    products.forEach { p ->
                        val isLow = p.minStock > 0 && p.stockQty <= p.minStock
                        Card(
                            shape = RoundedCornerShape(12.dp),
                            border = BorderStroke(1.dp, BrandBorder),
                            colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                        ) {
                            Row(
                                modifier = Modifier.fillMaxWidth().padding(12.dp),
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Column(modifier = Modifier.weight(1f)) {
                                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                                        Text(p.name, fontWeight = FontWeight.Bold, fontSize = 14.sp)
                                        StatusTag(if (isLow) "LOW" else "IN STOCK", isWarning = isLow)
                                    }
                                    Text("${p.categoryName} · ${p.sku.ifBlank { p.barcode.ifBlank { "No code" } }}", fontSize = 12.sp, color = TextMuted)
                                    Text(
                                        "Buy ${DateUtils.money(p.purchasePrice, sym)} · Sell ${DateUtils.money(p.sellingPrice, sym)} · Stock ${DateUtils.qtyFmt(p.stockQty)} ${p.unit}",
                                        fontSize = 12.sp
                                    )
                                }
                                if (canEdit) {
                                    IconButton(onClick = { editingProduct = p; showProductForm = true }) {
                                        Icon(Icons.Default.Edit, contentDescription = "Edit")
                                    }
                                }
                                if (canArchive) {
                                    IconButton(onClick = { archivingProduct = p }) {
                                        Icon(Icons.Default.Archive, contentDescription = "Archive")
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        if (archived.isNotEmpty()) {
            PanelCard(title = "Archived Products (${archived.size})", subtitle = "Tap restore to make sellable again") {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    archived.forEach { p ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Text(p.name, fontWeight = FontWeight.SemiBold)
                                Text("Stock ${DateUtils.qtyFmt(p.stockQty)} ${p.unit} · ${DateUtils.money(p.sellingPrice, sym)}", fontSize = 12.sp, color = TextMuted)
                            }
                            OutlinedButton(onClick = {
                                when (val res = repo.restoreProduct(actor, p.id)) {
                                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                                    is RepoResult.Err -> onFeedback(res.message, true)
                                }
                            }) {
                                Icon(Icons.Default.Restore, contentDescription = null, modifier = Modifier.size(16.dp))
                                Spacer(Modifier.width(4.dp))
                                Text("Restore")
                            }
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }
    }

    if (showProductForm) {
        ProductFormDialog(
            actor = actor,
            editing = editingProduct,
            categories = categories,
            sym = sym,
            onDismiss = { showProductForm = false },
            onSave = { name, sku, barcode, catId, unit, buy, sell, whole, stock, minS, expiry, notes ->
                when (val res = repo.saveProduct(actor, editingProduct?.id, name, sku, barcode, catId, unit, buy, sell, whole, stock, minS, expiry, notes)) {
                    is RepoResult.Ok -> {
                        showProductForm = false
                        onFeedback(res.message, false)
                        onChanged()
                    }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
            }
        )
    }

    if (archivingProduct != null) {
        val p = archivingProduct!!
        ConfirmActionDialog(
            title = "Archive ${p.name}?",
            message = "It will disappear from the active list and POS, but keep its database history.",
            confirmLabel = "Archive",
            onDismiss = { archivingProduct = null },
            onConfirm = {
                when (val res = repo.archiveProduct(actor, p.id)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                archivingProduct = null
            }
        )
    }
}

@Composable
private fun ProductFormDialog(
    actor: UserAccount,
    editing: Product?,
    categories: List<Category>,
    sym: String,
    onDismiss: () -> Unit,
    onSave: (String, String, String, Long?, String, Double, Double, Double, Double, Double, String?, String) -> Unit
) {
    val lockPrices = editing != null && actor.role != Role.ADMIN
    var name by remember { mutableStateOf(editing?.name ?: "") }
    var sku by remember { mutableStateOf(editing?.sku ?: "") }
    var barcode by remember { mutableStateOf(editing?.barcode ?: "") }
    var categoryId by remember { mutableStateOf(editing?.categoryId ?: 0L) }
    var unit by remember { mutableStateOf(editing?.unit ?: "piece") }
    var buyStr by remember { mutableStateOf((editing?.purchasePrice ?: 0.0).toString()) }
    var sellStr by remember { mutableStateOf((editing?.sellingPrice ?: 0.0).toString()) }
    var wholeStr by remember { mutableStateOf((editing?.wholesalePrice ?: 0.0).toString()) }
    var stockStr by remember { mutableStateOf(DateUtils.qtyFmt(editing?.stockQty ?: 0.0)) }
    var minStr by remember { mutableStateOf(DateUtils.qtyFmt(editing?.minStock ?: 0.0)) }
    var expiry by remember { mutableStateOf(editing?.expiryDate ?: "") }
    var notes by remember { mutableStateOf(editing?.notes ?: "") }
    var showScanner by remember { mutableStateOf(false) }

    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(if (editing == null) "Add Product" else "Edit Product", fontWeight = FontWeight.Bold) },
        text = {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()),
                verticalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                OutlinedTextField(name, { name = it }, label = { Text("Product name *") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                val catItems = listOf(Category(0L, "Uncategorized", "")) + categories
                AppDropdown(
                    label = "Category",
                    items = catItems,
                    selectedItem = catItems.firstOrNull { it.id == categoryId } ?: catItems.first(),
                    itemLabel = { it.name },
                    onSelect = { categoryId = it.id }
                )
                AppDropdown(
                    label = "Unit *",
                    items = AppConstants.UNITS,
                    selectedItem = AppConstants.UNITS.firstOrNull { it.first == unit } ?: AppConstants.UNITS[4],
                    itemLabel = { it.second },
                    onSelect = { unit = it.first }
                )
                OutlinedTextField(sku, { sku = it }, label = { Text("SKU / code") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    OutlinedTextField(barcode, { barcode = it }, label = { Text("Barcode (EAN-13 / UPC / Code128)") }, singleLine = true, modifier = Modifier.weight(1f))
                    IconButton(onClick = { showScanner = true }) { Icon(Icons.Default.QrCodeScanner, contentDescription = "Scan") }
                }
                OutlinedTextField(
                    buyStr, { buyStr = it }, label = { Text("Purchase price ($sym)") },
                    readOnly = lockPrices, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    singleLine = true, modifier = Modifier.fillMaxWidth()
                )
                OutlinedTextField(
                    sellStr, { sellStr = it }, label = { Text("Selling price ($sym)") },
                    readOnly = lockPrices, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    singleLine = true, modifier = Modifier.fillMaxWidth()
                )
                OutlinedTextField(
                    wholeStr, { wholeStr = it }, label = { Text("Wholesale price ($sym)") },
                    readOnly = lockPrices, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    singleLine = true, modifier = Modifier.fillMaxWidth()
                )
                if (lockPrices) {
                    Text("Prices are locked for your role.", fontSize = 11.sp, color = TextMuted)
                }
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(stockStr, { stockStr = it }, label = { Text("Stock qty") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                    OutlinedTextField(minStr, { minStr = it }, label = { Text("Min alert") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                }
                OutlinedTextField(expiry, { expiry = it }, label = { Text("Expiry (YYYY-MM-DD)") }, placeholder = { Text("2026-12-31") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                OutlinedTextField(notes, { notes = it }, label = { Text("Notes") }, modifier = Modifier.fillMaxWidth())
            }
        },
        confirmButton = {
            Button(onClick = {
                onSave(
                    name, sku, barcode, categoryId.takeIf { it > 0 }, unit,
                    buyStr.toDoubleOrNull() ?: -1.0,
                    sellStr.toDoubleOrNull() ?: -1.0,
                    wholeStr.toDoubleOrNull() ?: 0.0,
                    stockStr.toDoubleOrNull() ?: -1.0,
                    minStr.toDoubleOrNull() ?: 0.0,
                    expiry.ifBlank { null },
                    notes
                )
            }) { Text(if (editing == null) "Save" else "Update") }
        },
        dismissButton = { TextButton(onClick = onDismiss) { Text("Cancel") } }
    )

    if (showScanner) {
        CameraBarcodeScannerDialog(
            onScanned = { code -> barcode = code; showScanner = false },
            onDismiss = { showScanner = false }
        )
    }
}

@Composable
fun InventoryScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val products = remember(refreshTick) { repo.getProducts() }
    val lowStock = remember(refreshTick) { repo.getLowStockProducts() }
    val batches = remember(refreshTick) { repo.getBatches() }
    val movements = remember(refreshTick) { repo.getStockMovements() }
    val valuation = remember(refreshTick) { repo.getInventoryValuation() }
    val (soonCount, expiredCount) = remember(refreshTick) { repo.getExpiringCounts() }

    var selectedProduct by remember(products) { mutableStateOf(products.firstOrNull()) }
    var direction by remember { mutableStateOf("add") }
    var qtyStr by remember { mutableStateOf("") }
    var expiry by remember { mutableStateOf("") }
    var reason by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Inventory Control & Valuation", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Valuation", DateUtils.money(valuation, sym), "Stock × avg cost", BrandGreen, Modifier.weight(1f))
            MetricCard("Low Stock", lowStock.size.toString(), "Need reorder", BrandPeach, Modifier.weight(1f))
        }
        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Expiring ≤30d", soonCount.toString(), "Tracked batches", BrandSky, Modifier.weight(1f))
            MetricCard("Expired", expiredCount.toString(), "Require review", BrandPeach, Modifier.weight(1f))
        }

        if (Permissions.canAction(actor.role, "stock_adjustment")) {
            PanelCard(title = "Manual Stock Adjustment", subtitle = "Record count differences, damage or wastage") {
                if (products.isEmpty()) {
                    Text("Add products first.", color = TextMuted)
                } else {
                    AppDropdown(
                        label = "Product",
                        items = products,
                        selectedItem = selectedProduct,
                        itemLabel = { "${it.name} (${DateUtils.qtyFmt(it.stockQty)} ${it.unit})" },
                        onSelect = { selectedProduct = it }
                    )
                    Spacer(Modifier.height(8.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        AppDropdown(
                            label = "Direction",
                            items = listOf("add" to "Add stock (+)", "remove" to "Remove stock (−)"),
                            selectedItem = if (direction == "add") "add" to "Add stock (+)" else "remove" to "Remove stock (−)",
                            itemLabel = { it.second },
                            onSelect = { direction = it.first },
                            modifier = Modifier.weight(1f)
                        )
                        OutlinedTextField(
                            value = qtyStr,
                            onValueChange = { qtyStr = it },
                            label = { Text("Qty") },
                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                            singleLine = true,
                            modifier = Modifier.weight(1f)
                        )
                    }
                    Spacer(Modifier.height(8.dp))
                    OutlinedTextField(expiry, { expiry = it }, label = { Text("Expiry (YYYY-MM-DD, optional)") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    Spacer(Modifier.height(8.dp))
                    OutlinedTextField(reason, { reason = it }, label = { Text("Reason *") }, placeholder = { Text("Damaged / stock count") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    Spacer(Modifier.height(10.dp))
                    Button(
                        onClick = {
                            val pid = selectedProduct?.id ?: 0L
                            val q = qtyStr.toDoubleOrNull() ?: 0.0
                            when (val res = repo.stockAdjustment(actor, pid, direction, q, expiry, reason)) {
                                is RepoResult.Ok -> {
                                    qtyStr = ""; expiry = ""; reason = ""
                                    onFeedback(res.message, false); onChanged()
                                }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Save Adjustment →") }
                }
            }
        }

        PanelCard(title = "Batch Register (FEFO)", subtitle = "Earliest-expiring batches are sold first") {
            if (batches.isEmpty()) {
                Text("No active batches yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    batches.take(40).forEach { b ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Column(Modifier.weight(1f)) {
                                Text("${b.productName} · ${b.batchCode}", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                                Text("Exp: ${b.expiryDate ?: "Not set"} · Cost ${DateUtils.money(b.unitCost, sym)}", fontSize = 12.sp, color = TextMuted)
                            }
                            Text("${DateUtils.qtyFmt(b.quantityRemaining)} ${b.unit}", fontWeight = FontWeight.Bold)
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }

        PanelCard(title = "Recent Stock Movements") {
            if (movements.isEmpty()) {
                Text("No movements recorded yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    movements.take(40).forEach { m ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Column(Modifier.weight(1f)) {
                                Text("${m.productName} (${m.movementType})", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                                Text("${DateUtils.formatUtcToDhaka(m.createdAt)} · ${m.note} · ${m.username}", fontSize = 11.sp, color = TextMuted)
                            }
                            Text("${DateUtils.qtyFmt(m.quantity)} ${m.unit}", fontWeight = FontWeight.Bold)
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }
    }
}
