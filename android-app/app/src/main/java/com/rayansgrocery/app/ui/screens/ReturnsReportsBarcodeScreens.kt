package com.rayansgrocery.app.ui.screens

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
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
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Print
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Share
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.Checkbox
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.BarcodeUtils
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.LabelStock
import com.rayansgrocery.app.data.PaymentMethod
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.Product
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.ReturnRecord
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.print.PrintHelper
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.BarcodeCanvas
import com.rayansgrocery.app.ui.components.CameraBarcodeScannerDialog
import com.rayansgrocery.app.ui.components.MetricCard
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.ReasonDeleteDialog
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandGreenLight
import com.rayansgrocery.app.ui.theme.BrandLavender
import com.rayansgrocery.app.ui.theme.BrandMint
import com.rayansgrocery.app.ui.theme.BrandSky
import com.rayansgrocery.app.ui.theme.TextMuted
import java.util.Locale

@Composable
fun ReturnsScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val canSalesReturn = Permissions.canAction(actor.role, "sales_return")
    val canPurchaseReturn = Permissions.canAction(actor.role, "purchase_return")
    val saleItems = remember(refreshTick, canSalesReturn) { if (canSalesReturn) repo.getReturnableSaleItems() else emptyList() }
    val purchaseItems = remember(refreshTick, canPurchaseReturn) { if (canPurchaseReturn) repo.getReturnablePurchaseItems() else emptyList() }
    val history = remember(refreshTick) { repo.getReturnHistory() }

    var selSaleItem by remember(saleItems) { mutableStateOf(saleItems.firstOrNull()) }
    var sQtyStr by remember { mutableStateOf("") }
    var sMethod by remember { mutableStateOf(PaymentMethod.CASH) }
    var sNote by remember { mutableStateOf("") }

    var selPurchaseItem by remember(purchaseItems) { mutableStateOf(purchaseItems.firstOrNull()) }
    var pQtyStr by remember { mutableStateOf("") }
    var pMethod by remember { mutableStateOf("supplier_credit") }
    var pNote by remember { mutableStateOf("") }

    var deletingReturn by remember { mutableStateOf<ReturnRecord?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Purchase & Sales Returns", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text("Returns cancel unpaid balance on the original bill first; the remainder is refunded.", fontSize = 12.sp, color = TextMuted)

        if (canSalesReturn) {
            PanelCard(title = "Customer Sales Return", subtitle = "Shares invoice discount across lines and restores stock") {
                if (saleItems.isEmpty()) {
                    Text("No returnable sale items found.", color = TextMuted)
                } else {
                    AppDropdown(
                        label = "Sold line *",
                        items = saleItems,
                        selectedItem = selSaleItem,
                        itemLabel = { "${it.invoiceNo} · ${it.productName} (${it.customerName}) · max ${DateUtils.qtyFmt(it.returnable)} ${it.unit}" },
                        onSelect = { selSaleItem = it }
                    )
                    Spacer(Modifier.height(8.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(sQtyStr, { sQtyStr = it }, label = { Text("Quantity") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                        AppDropdown("Refund method", PaymentMethod.entries, sMethod, { it.label }, { sMethod = it }, modifier = Modifier.weight(1f))
                    }
                    Spacer(Modifier.height(8.dp))
                    OutlinedTextField(sNote, { sNote = it }, label = { Text("Reason") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    Spacer(Modifier.height(10.dp))
                    Button(
                        onClick = {
                            val it = selSaleItem ?: return@Button
                            val q = sQtyStr.toDoubleOrNull() ?: 0.0
                            when (val res = repo.saveSalesReturn(actor, it.saleId, it.itemId, q, sMethod, sNote)) {
                                is RepoResult.Ok -> { sQtyStr = ""; sNote = ""; onFeedback(res.message, false); onChanged() }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Save Customer Return →") }
                }
            }
        }

        if (canPurchaseReturn) {
            PanelCard(title = "Return to Supplier", subtitle = "Adjusts stock, average cost, and supplier bill") {
                if (purchaseItems.isEmpty()) {
                    Text("No returnable purchase items found.", color = TextMuted)
                } else {
                    AppDropdown(
                        label = "Purchase line *",
                        items = purchaseItems,
                        selectedItem = selPurchaseItem,
                        itemLabel = { "${it.purchaseNo} · ${it.productName} (${it.supplierName}) · max ${DateUtils.qtyFmt(it.returnable)} ${it.unit}" },
                        onSelect = { selPurchaseItem = it }
                    )
                    Spacer(Modifier.height(8.dp))
                    val pMethods = listOf("supplier_credit" to "Supplier credit") + PaymentMethod.entries.map { it.dbValue to "Refund by ${it.label}" }
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(pQtyStr, { pQtyStr = it }, label = { Text("Quantity") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                        AppDropdown(
                            label = "Excess settlement",
                            items = pMethods,
                            selectedItem = pMethods.firstOrNull { it.first == pMethod } ?: pMethods.first(),
                            itemLabel = { it.second },
                            onSelect = { pMethod = it.first },
                            modifier = Modifier.weight(1f)
                        )
                    }
                    Spacer(Modifier.height(8.dp))
                    OutlinedTextField(pNote, { pNote = it }, label = { Text("Reason") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    Spacer(Modifier.height(10.dp))
                    Button(
                        onClick = {
                            val it = selPurchaseItem ?: return@Button
                            val q = pQtyStr.toDoubleOrNull() ?: 0.0
                            when (val res = repo.savePurchaseReturn(actor, it.purchaseId, it.itemId, q, pMethod, pNote)) {
                                is RepoResult.Ok -> { pQtyStr = ""; pNote = ""; onFeedback(res.message, false); onChanged() }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Save Supplier Return →") }
                }
            }
        }

        PanelCard(title = "Return History") {
            if (history.isEmpty()) {
                Text("No returns recorded yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    history.forEach { r ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Text("${r.returnNo} · ${if (r.isSalesReturn) "Customer" else "Supplier"} (${r.originalNo})", fontWeight = FontWeight.Bold, fontSize = 13.sp)
                                Text("${r.party} · ${DateUtils.formatUtcToDhaka(r.createdAt)}", fontSize = 12.sp, color = TextMuted)
                                Text(
                                    "Value ${DateUtils.money(r.total, sym)}" +
                                        (r.dueCredit?.let { " · Due reduced ${DateUtils.money(it, sym)}" } ?: "") +
                                        (r.refundAmount?.let { if (it > 0) " · Refund ${DateUtils.money(it, sym)}" else "" } ?: ""),
                                    fontSize = 11.sp
                                )
                            }
                            if (actor.role == Role.ADMIN && r.refundAmount != null) {
                                IconButton(onClick = { deletingReturn = r }) {
                                    Icon(Icons.Default.Delete, contentDescription = "Delete", tint = BrandDanger)
                                }
                            }
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }
    }

    if (deletingReturn != null) {
        val r = deletingReturn!!
        ReasonDeleteDialog(
            title = "Delete Return ${r.returnNo}",
            message = "Stock and the original bill go back to how they were before this return.",
            onDismiss = { deletingReturn = null },
            onConfirm = { reason ->
                when (val res = repo.deleteReturn(actor, r.id, r.isSalesReturn, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingReturn = null
            }
        )
    }
}

@Composable
fun ReportsScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int
) {
    val context = LocalContext.current
    val sym = settings.currencySymbol
    var from by remember { mutableStateOf(DateUtils.firstOfMonthYmd()) }
    var to by remember { mutableStateOf(DateUtils.todayYmd()) }
    val validFrom = if (DateUtils.isValidYmd(from)) from else DateUtils.firstOfMonthYmd()
    val validTo = if (DateUtils.isValidYmd(to)) to else DateUtils.todayYmd()
    val r = remember(validFrom, validTo, refreshTick) { repo.getReportSummary(validFrom, validTo) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
            Text("Financial Reports", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
            OutlinedButton(onClick = {
                PrintHelper.printHtml(context, "Report-$validFrom-$validTo", PrintHelper.buildReportHtml(settings, r))
            }) {
                Icon(Icons.Default.Print, contentDescription = null, modifier = Modifier.size(16.dp))
                Spacer(Modifier.width(4.dp))
                Text("Print / PDF")
            }
        }

        PanelCard(title = "Period & CSV Exports") {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(from, { from = it }, label = { Text("From") }, singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(to, { to = it }, label = { Text("To") }, singleLine = true, modifier = Modifier.weight(1f))
            }
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                listOf("summary" to "Summary CSV", "sales" to "Sales CSV", "expenses" to "Expenses CSV").forEach { (type, lbl) ->
                    OutlinedButton(
                        onClick = {
                            val file = repo.exportCsv(actor, type, validFrom, validTo)
                            PrintHelper.shareFile(context, file, "text/csv", "Share $lbl")
                        },
                        modifier = Modifier.weight(1f)
                    ) {
                        Icon(Icons.Default.Share, contentDescription = null, modifier = Modifier.size(14.dp))
                        Spacer(Modifier.width(4.dp))
                        Text(lbl, fontSize = 11.sp)
                    }
                }
            }
        }

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Net Revenue", DateUtils.money(r.revenue, sym), "After discounts & returns", BrandMint, Modifier.weight(1f))
            MetricCard("Gross Profit", DateUtils.money(r.grossProfit, sym), "Revenue minus COGS", BrandLavender, Modifier.weight(1f))
        }

        PanelCard(title = "Profit & Loss Statement", subtitle = "$validFrom to $validTo") {
            ReportRow("Net sales revenue", DateUtils.money(r.revenue, sym))
            ReportRow("Less: Cost of goods sold", "− ${DateUtils.money(r.cogs, sym)}")
            HorizontalDivider(color = BrandBorder, modifier = Modifier.padding(vertical = 4.dp))
            ReportRow("Gross profit", DateUtils.money(r.grossProfit, sym), bold = true)
            ReportRow("Less: Operating expenses", "− ${DateUtils.money(r.expenses, sym)}")
            HorizontalDivider(color = BrandBorder, modifier = Modifier.padding(vertical = 4.dp))
            ReportRow("Net operating profit", DateUtils.money(r.netProfit, sym), bold = true, highlight = true)
        }

        PanelCard(title = "Cashbook Summary", subtitle = "All payment methods combined") {
            ReportRow("Sales payments received", DateUtils.money(r.salesCollected, sym))
            ReportRow("Customer due collections", DateUtils.money(r.dueCollections, sym))
            ReportRow("Supplier refunds received", DateUtils.money(r.supplierRefunds, sym))
            ReportRow("Owner / bank / float cash in", DateUtils.money(r.ownerIn, sym))
            ReportRow("Supplier payments", "− ${DateUtils.money(r.supplierPaid, sym)}")
            ReportRow("Shop-paid expenses", "− ${DateUtils.money(r.shopPaidExpenses, sym)}")
            if (r.ownerPaidExpenses > 0) {
                ReportRow("Owner-paid expenses (excluded)", DateUtils.money(r.ownerPaidExpenses, sym))
            }
            ReportRow("Customer refunds", "− ${DateUtils.money(r.salesRefunds, sym)}")
            ReportRow("Owner drawings / bank out", "− ${DateUtils.money(r.ownerOut, sym)}")
            val netCash = (r.salesCollected + r.dueCollections + r.supplierRefunds + r.ownerIn) -
                (r.supplierPaid + r.shopPaidExpenses + r.salesRefunds + r.ownerOut)
            HorizontalDivider(color = BrandBorder, modifier = Modifier.padding(vertical = 4.dp))
            ReportRow("Net cash movement", DateUtils.money(netCash, sym), bold = true, highlight = true)
        }

        PanelCard(title = "Position Snapshot") {
            ReportRow("Total customer receivables", DateUtils.money(r.totalReceivables, sym))
            ReportRow("Total supplier payables", DateUtils.money(r.totalPayables, sym))
            ReportRow("Unpaid sales from period", DateUtils.money(r.salesDue, sym))
            ReportRow("Unpaid purchases from period", DateUtils.money(r.purchaseDue, sym))
        }
    }
}

@Composable
private fun ReportRow(label: String, value: String, bold: Boolean = false, highlight: Boolean = false) {
    Row(Modifier.fillMaxWidth().padding(vertical = 3.dp), Arrangement.SpaceBetween) {
        Text(label, fontWeight = if (bold) FontWeight.Bold else FontWeight.Normal, fontSize = 13.sp)
        Text(
            value,
            fontWeight = if (bold) FontWeight.Bold else FontWeight.Medium,
            color = if (highlight) BrandGreen else MaterialTheme.colorScheme.onSurface,
            fontSize = 14.sp
        )
    }
}

@Composable
fun AnalyticsScreen(
    repo: GroceryRepository,
    settings: ShopSettings,
    refreshTick: Int
) {
    val sym = settings.currencySymbol
    var from by remember { mutableStateOf(DateUtils.firstOfMonthYmd()) }
    var to by remember { mutableStateOf(DateUtils.todayYmd()) }
    val validFrom = if (DateUtils.isValidYmd(from)) from else DateUtils.firstOfMonthYmd()
    val validTo = if (DateUtils.isValidYmd(to)) to else DateUtils.todayYmd()
    val data = remember(validFrom, validTo, refreshTick) { repo.getAnalytics(validFrom, validTo) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Business Analytics", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "Period Filter") {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(from, { from = it }, label = { Text("From") }, singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(to, { to = it }, label = { Text("To") }, singleLine = true, modifier = Modifier.weight(1f))
            }
        }

        PanelCard(title = "Best-Selling Products") {
            if (data.bestSellers.isEmpty()) Text("No sales in this period.", color = TextMuted)
            else data.bestSellers.forEach { b ->
                Row(Modifier.fillMaxWidth().padding(vertical = 4.dp), Arrangement.SpaceBetween) {
                    Column(Modifier.weight(1f)) {
                        Text(b.name, fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                        Text("Sold ${DateUtils.qtyFmt(b.qty)} · Est. profit ${DateUtils.money(b.profit, sym)}", fontSize = 11.sp, color = TextMuted)
                    }
                    Text(DateUtils.money(b.revenue, sym), fontWeight = FontWeight.Bold)
                }
                HorizontalDivider(color = BrandBorder)
            }
        }

        PanelCard(title = "Category Revenue") {
            if (data.categoryRevenue.isEmpty()) Text("No sales in this period.", color = TextMuted)
            else {
                val maxRev = data.categoryRevenue.maxOf { it.revenue }.coerceAtLeast(1.0)
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    data.categoryRevenue.forEach { cat ->
                        Column {
                            Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                                Text(cat.category, fontSize = 13.sp)
                                Text(DateUtils.money(cat.revenue, sym), fontWeight = FontWeight.Bold, fontSize = 13.sp)
                            }
                            Spacer(Modifier.height(3.dp))
                            Box(
                                modifier = Modifier.fillMaxWidth().height(8.dp).background(BrandBorder, RoundedCornerShape(4.dp))
                            ) {
                                val pct = (cat.revenue / maxRev).toFloat().coerceIn(0.02f, 1f)
                                Box(
                                    modifier = Modifier.fillMaxWidth(pct).height(8.dp).background(BrandGreen, RoundedCornerShape(4.dp))
                                )
                            }
                        }
                    }
                }
            }
        }

        PanelCard(title = "Slow-Moving Stock (Last 60 Days)") {
            if (data.slowMoving.isEmpty()) Text("No active products.", color = TextMuted)
            else data.slowMoving.forEach { s ->
                Row(Modifier.fillMaxWidth().padding(vertical = 4.dp), Arrangement.SpaceBetween) {
                    Text(s.name, fontSize = 13.sp, modifier = Modifier.weight(1f))
                    Text("${DateUtils.qtyFmt(s.stockQty)} ${s.unit} · Sold ${DateUtils.qtyFmt(s.soldQty)}", fontSize = 12.sp, color = TextMuted)
                }
                HorizontalDivider(color = BrandBorder)
            }
        }
    }
}

@Composable
fun BarcodeScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val context = LocalContext.current
    val sym = settings.currencySymbol
    val products = remember(refreshTick) { repo.getProducts() }
    var scanInput by remember { mutableStateOf("") }
    var matchedProduct by remember { mutableStateOf<Product?>(null) }
    var noMatchCode by remember { mutableStateOf<String?>(null) }
    var showScanner by remember { mutableStateOf(false) }

    var labelStock by remember(settings.labelSize) { mutableStateOf(LabelStock.fromDb(settings.labelSize)) }
    val selectedIds = remember { mutableStateMapOf<Long, Boolean>() }
    val copiesMap = remember { mutableStateMapOf<Long, Int>() }
    var filter by remember { mutableStateOf("") }
    val missingCount = remember(products) { products.count { it.barcode.isBlank() } }

    fun lookupCode(codeRaw: String) {
        val q = codeRaw.trim().lowercase()
        val found = products.firstOrNull { it.barcode.lowercase() == q || it.sku.lowercase() == q }
        matchedProduct = found
        noMatchCode = if (found == null && q.isNotEmpty()) codeRaw.trim() else null
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Barcode Lookup & Price Labels", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "Scan or Enter Barcode") {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(
                    value = scanInput,
                    onValueChange = { scanInput = it },
                    label = { Text("Barcode / SKU") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                    keyboardActions = KeyboardActions(onSearch = { lookupCode(scanInput) }),
                    modifier = Modifier.weight(1f)
                )
                Button(onClick = { showScanner = true }, modifier = Modifier.height(54.dp)) {
                    Icon(Icons.Default.QrCodeScanner, contentDescription = "Camera Scan")
                }
            }
            if (matchedProduct != null) {
                val p = matchedProduct!!
                Spacer(Modifier.height(10.dp))
                Surface(color = BrandGreenLight, shape = RoundedCornerShape(12.dp), modifier = Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(12.dp)) {
                        Text(p.name, fontWeight = FontWeight.Bold, fontSize = 16.sp, color = BrandGreen)
                        Text("${DateUtils.money(p.sellingPrice, sym)} / ${p.unit} · Stock: ${DateUtils.qtyFmt(p.stockQty)}", fontSize = 13.sp)
                        val code = p.barcode.ifBlank { p.sku }
                        if (BarcodeUtils.isPrintable(code)) {
                            Spacer(Modifier.height(8.dp))
                            BarcodeCanvas(code)
                        }
                    }
                }
            } else if (noMatchCode != null) {
                Spacer(Modifier.height(8.dp))
                Text("No product found for \"$noMatchCode\".", color = BrandDanger, fontWeight = FontWeight.Medium)
            }
        }

        PanelCard(title = "Print Shelf Labels", subtitle = "Generate in-store EAN-13 codes or print labels") {
            if (missingCount > 0 && Permissions.canAction(actor.role, "generate_barcodes")) {
                OutlinedButton(
                    onClick = {
                        when (val res = repo.generateMissingBarcodes(actor)) {
                            is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    modifier = Modifier.fillMaxWidth()
                ) { Text("Create EAN-13 barcodes for $missingCount product(s)") }
                Spacer(Modifier.height(8.dp))
            }

            AppDropdown("Label stock", LabelStock.entries, labelStock, { it.label }, { labelStock = it })
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(filter, { filter = it }, label = { Text("Filter products") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))

            val filtered = products.filter {
                val q = filter.trim().lowercase()
                q.isEmpty() || it.name.lowercase().contains(q) || it.barcode.lowercase().contains(q) || it.sku.lowercase().contains(q)
            }

            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedButton(onClick = {
                    filtered.forEach { if (BarcodeUtils.isPrintable(it.barcode.ifBlank { it.sku })) selectedIds[it.id] = true }
                }, modifier = Modifier.weight(1f)) { Text("Select All") }
                OutlinedButton(onClick = { selectedIds.clear() }, modifier = Modifier.weight(1f)) { Text("Clear") }
            }
            Spacer(Modifier.height(8.dp))

            Button(
                onClick = {
                    val entries = products.mapNotNull { p ->
                        if (selectedIds[p.id] == true) p to (copiesMap[p.id] ?: 1) else null
                    }
                    if (entries.isEmpty()) {
                        onFeedback("Select at least one product with a barcode/SKU.", true)
                    } else {
                        val html = PrintHelper.buildLabelsHtml(settings, labelStock, entries)
                        PrintHelper.printHtml(context, "Price-Labels", html)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) {
                Icon(Icons.Default.Print, contentDescription = null, modifier = Modifier.size(16.dp))
                Spacer(Modifier.width(6.dp))
                Text("Print Selected Labels")
            }

            Spacer(Modifier.height(10.dp))
            filtered.take(30).forEach { p ->
                val code = p.barcode.ifBlank { p.sku }
                val printable = BarcodeUtils.isPrintable(code)
                Row(
                    Modifier
                        .fillMaxWidth()
                        .clickable(enabled = printable) { selectedIds[p.id] = !(selectedIds[p.id] ?: false) }
                        .padding(vertical = 4.dp),
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    Checkbox(
                        checked = selectedIds[p.id] == true,
                        onCheckedChange = { if (printable) selectedIds[p.id] = it },
                        enabled = printable
                    )
                    Column(Modifier.weight(1f)) {
                        Text(p.name, fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                        Text(
                            if (printable) "$code (${BarcodeUtils.barcodeSymbology(code)}) · ${DateUtils.money(p.sellingPrice, sym)}" else "No code",
                            fontSize = 11.sp, color = TextMuted
                        )
                    }
                    OutlinedTextField(
                        value = (copiesMap[p.id] ?: 1).toString(),
                        onValueChange = { v -> copiesMap[p.id] = (v.toIntOrNull() ?: 1).coerceIn(1, 200) },
                        label = { Text("Qty") },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number),
                        singleLine = true,
                        modifier = Modifier.width(68.dp)
                    )
                }
                HorizontalDivider(color = BrandBorder)
            }
        }
    }

    if (showScanner) {
        CameraBarcodeScannerDialog(
            onScanned = { code ->
                showScanner = false
                scanInput = code
                lookupCode(code)
            },
            onDismiss = { showScanner = false }
        )
    }
}

@Composable
fun PricingScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val products = remember(refreshTick) { repo.getProducts() }
    var targetMarkupStr by remember { mutableStateOf("20") }
    val markup = (targetMarkupStr.toDoubleOrNull() ?: 0.0).coerceAtLeast(0.0) / 100.0
    val editPrices = remember { mutableStateMapOf<Long, String>() }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Pricing Advisor", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "Target Markup (%)") {
            OutlinedTextField(
                value = targetMarkupStr,
                onValueChange = { targetMarkupStr = it },
                label = { Text("Target markup %") },
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                singleLine = true,
                modifier = Modifier.fillMaxWidth()
            )
            Spacer(Modifier.height(6.dp))
            Text("Suggested price = current purchase cost × (1 + markup). Earlier invoices keep their sold price.", fontSize = 12.sp, color = TextMuted)
        }

        PanelCard(title = "Products (${products.size})") {
            products.forEach { p ->
                val margin = if (p.sellingPrice > 0) ((p.sellingPrice - p.purchasePrice) / p.sellingPrice) * 100.0 else 0.0
                val suggested = p.purchasePrice * (1.0 + markup)
                val priceInput = editPrices[p.id] ?: String.format(Locale.US, "%.2f", p.sellingPrice)

                Card(
                    shape = RoundedCornerShape(10.dp),
                    border = BorderStroke(1.dp, BrandBorder),
                    colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface),
                    modifier = Modifier.padding(vertical = 4.dp)
                ) {
                    Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Text(p.name, fontWeight = FontWeight.Bold)
                        Text(
                            "Buy ${DateUtils.money(p.purchasePrice, sym)} · Margin ${String.format(Locale.US, "%.1f", margin)}% · Suggested ${DateUtils.money(suggested, sym)}",
                            fontSize = 12.sp,
                            color = TextMuted
                        )
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                            OutlinedTextField(
                                value = priceInput,
                                onValueChange = { editPrices[p.id] = it },
                                label = { Text("Selling price ($sym)") },
                                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                                singleLine = true,
                                modifier = Modifier.weight(1f)
                            )
                            Button(onClick = {
                                val newP = priceInput.toDoubleOrNull() ?: -1.0
                                when (val res = repo.savePricing(actor, p.id, newP)) {
                                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                                    is RepoResult.Err -> onFeedback(res.message, true)
                                }
                            }) { Text("Save") }
                        }
                    }
                }
            }
        }
    }
}
