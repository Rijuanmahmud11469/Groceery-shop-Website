package com.rayansgrocery.app.ui.screens

import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.clickable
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
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Add
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material.icons.filled.Print
import androidx.compose.material.icons.filled.QrCodeScanner
import androidx.compose.material.icons.filled.Remove
import androidx.compose.material.icons.filled.ShoppingCart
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
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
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
import com.rayansgrocery.app.data.CartItem
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.PaymentMethod
import com.rayansgrocery.app.data.Product
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.Sale
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.print.PrintHelper
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.CameraBarcodeScannerDialog
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.ReasonDeleteDialog
import com.rayansgrocery.app.ui.components.StatusTag
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandGreenLight
import com.rayansgrocery.app.ui.theme.TextMuted
import kotlin.math.max
import kotlin.math.min

@Composable
fun PosScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onOpenInvoice: (Long) -> Unit,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val products = remember(refreshTick) { repo.getProducts(onlyInStock = true) }
    val recentSales = remember(refreshTick) { repo.getRecentSales(30) }
    var search by remember { mutableStateOf("") }
    var showScanner by remember { mutableStateOf(false) }

    val cart = remember { mutableStateMapOf<Long, CartItem>() }
    var discountStr by remember { mutableStateOf("0") }
    var paidStr by remember { mutableStateOf("0") }
    var paidManually by remember { mutableStateOf(false) }
    var paymentMethod by remember { mutableStateOf(PaymentMethod.CASH) }
    var customerName by remember { mutableStateOf("") }
    var customerPhone by remember { mutableStateOf("") }
    var saleNote by remember { mutableStateOf("") }
    var editingQtyItem by remember { mutableStateOf<CartItem?>(null) }
    var deletingSale by remember { mutableStateOf<Sale?>(null) }

    val subtotal = cart.values.sumOf { it.qty * it.product.sellingPrice }
    val discount = (discountStr.toDoubleOrNull() ?: 0.0).coerceAtLeast(0.0)
    val total = max(0.0, subtotal - discount)
    if (!paidManually) {
        paidStr = String.format(java.util.Locale.US, "%.2f", total)
    }
    val paid = (paidStr.toDoubleOrNull() ?: 0.0).coerceAtLeast(0.0)
    val due = max(0.0, total - paid)

    fun addProductToCart(p: Product) {
        val existing = cart[p.id]
        if (existing != null) {
            if (existing.qty + 1.0 > p.stockQty + 0.0001) {
                onFeedback("Only ${DateUtils.qtyFmt(p.stockQty)} ${p.unit} available for ${p.name}.", true)
                return
            }
            cart[p.id] = existing.copy(qty = existing.qty + 1.0)
        } else {
            cart[p.id] = CartItem(p, min(1.0, p.stockQty))
        }
    }

    fun handleBarcodeMatch(code: String) {
        val q = code.trim().lowercase()
        val exact = products.firstOrNull {
            it.barcode.lowercase() == q || it.sku.lowercase() == q
        }
        if (exact != null) {
            addProductToCart(exact)
            search = ""
            onFeedback("Added ${exact.name} to bill.", false)
        } else {
            search = code
            onFeedback("No in-stock product matched \"$code\".", true)
        }
    }

    val filteredProducts = remember(products, search) {
        val q = search.trim().lowercase()
        if (q.isEmpty()) products
        else products.filter {
            it.name.lowercase().contains(q) ||
                it.sku.lowercase().contains(q) ||
                it.barcode.lowercase().contains(q)
        }
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        // Search & Scan bar
        PanelCard(title = "POS Billing", subtitle = "Tap a product or scan its barcode to add to bill") {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(
                    value = search,
                    onValueChange = { search = it },
                    label = { Text("Search name, SKU or barcode") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                    keyboardActions = KeyboardActions(onSearch = {
                        if (search.isNotBlank()) handleBarcodeMatch(search)
                    }),
                    modifier = Modifier.weight(1f)
                )
                Button(
                    onClick = { showScanner = true },
                    modifier = Modifier.height(54.dp)
                ) {
                    Icon(Icons.Default.QrCodeScanner, contentDescription = "Scan")
                }
            }

            Spacer(Modifier.height(10.dp))
            if (filteredProducts.isEmpty()) {
                Text("No matching products with available stock.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    filteredProducts.take(25).forEach { p ->
                        Card(
                            modifier = Modifier
                                .fillMaxWidth()
                                .clickable { addProductToCart(p) },
                            shape = RoundedCornerShape(12.dp),
                            colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surfaceVariant.copy(alpha = 0.45f)),
                            border = BorderStroke(1.dp, BrandBorder)
                        ) {
                            Row(
                                modifier = Modifier.padding(12.dp),
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.SpaceBetween
                            ) {
                                Column(modifier = Modifier.weight(1f)) {
                                    Text(p.name, fontWeight = FontWeight.SemiBold, fontSize = 14.sp)
                                    Text(
                                        "${p.sku.ifBlank { p.barcode.ifBlank { "No code" } }} · ${DateUtils.qtyFmt(p.stockQty)} ${p.unit} left",
                                        fontSize = 12.sp,
                                        color = TextMuted
                                    )
                                }
                                Text(
                                    DateUtils.money(p.sellingPrice, sym),
                                    fontWeight = FontWeight.Bold,
                                    color = BrandGreen,
                                    fontSize = 15.sp
                                )
                            }
                        }
                    }
                    if (filteredProducts.size > 25) {
                        Text("Showing first 25 matches — refine search to see more.", fontSize = 12.sp, color = TextMuted)
                    }
                }
            }
        }

        // Current Bill / Cart
        PanelCard(
            title = "Current Bill (${cart.size})",
            subtitle = "Tap quantity to enter decimals like 0.5 kg",
            trailing = {
                if (cart.isNotEmpty()) {
                    TextButton(onClick = {
                        cart.clear()
                        paidManually = false
                    }) { Text("Clear", color = BrandDanger) }
                }
            }
        ) {
            if (cart.isEmpty()) {
                Row(verticalAlignment = Alignment.CenterVertically, modifier = Modifier.padding(vertical = 8.dp)) {
                    Icon(Icons.Default.ShoppingCart, contentDescription = null, tint = TextMuted)
                    Spacer(Modifier.width(8.dp))
                    Text("Cart is empty. Select products above.", color = TextMuted)
                }
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    cart.values.forEach { item ->
                        Row(
                            modifier = Modifier.fillMaxWidth(),
                            verticalAlignment = Alignment.CenterVertically
                        ) {
                            Column(modifier = Modifier.weight(1f)) {
                                Text(item.product.name, fontWeight = FontWeight.SemiBold, fontSize = 14.sp)
                                Text(
                                    "${DateUtils.money(item.product.sellingPrice, sym)} / ${item.product.unit}",
                                    fontSize = 12.sp,
                                    color = TextMuted
                                )
                            }
                            IconButton(onClick = {
                                val next = item.qty - 1.0
                                if (next <= 0) cart.remove(item.product.id)
                                else cart[item.product.id] = item.copy(qty = next)
                            }) { Icon(Icons.Default.Remove, contentDescription = "Decrease") }

                            Surface(
                                shape = RoundedCornerShape(8.dp),
                                border = BorderStroke(1.dp, BrandBorder),
                                modifier = Modifier.clickable { editingQtyItem = item }
                            ) {
                                Text(
                                    "${DateUtils.qtyFmt(item.qty)} ${item.product.unit}",
                                    modifier = Modifier.padding(horizontal = 10.dp, vertical = 6.dp),
                                    fontWeight = FontWeight.Bold,
                                    fontSize = 13.sp
                                )
                            }

                            IconButton(onClick = {
                                val next = item.qty + 1.0
                                if (next > item.product.stockQty + 0.0001) {
                                    onFeedback("Max stock: ${DateUtils.qtyFmt(item.product.stockQty)}", true)
                                } else {
                                    cart[item.product.id] = item.copy(qty = next)
                                }
                            }) { Icon(Icons.Default.Add, contentDescription = "Increase") }

                            Text(
                                DateUtils.money(item.qty * item.product.sellingPrice, sym),
                                fontWeight = FontWeight.Bold,
                                fontSize = 14.sp,
                                modifier = Modifier.padding(start = 6.dp)
                            )
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }

                Spacer(Modifier.height(10.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(
                        value = customerName,
                        onValueChange = { customerName = it },
                        label = { Text("Customer name") },
                        placeholder = { Text("Walk-in") },
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                    OutlinedTextField(
                        value = customerPhone,
                        onValueChange = { customerPhone = it },
                        label = { Text("Phone") },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone),
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                }

                Spacer(Modifier.height(8.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(
                        value = discountStr,
                        onValueChange = { discountStr = it },
                        label = { Text("Discount ($sym)") },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                    AppDropdown(
                        label = "Payment",
                        items = PaymentMethod.entries,
                        selectedItem = paymentMethod,
                        itemLabel = { it.label },
                        onSelect = { paymentMethod = it },
                        modifier = Modifier.weight(1f)
                    )
                }

                Spacer(Modifier.height(8.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(
                        value = paidStr,
                        onValueChange = {
                            paidManually = true
                            paidStr = it
                        },
                        label = { Text("Amount received ($sym)") },
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                    OutlinedTextField(
                        value = saleNote,
                        onValueChange = { saleNote = it },
                        label = { Text("Note (optional)") },
                        singleLine = true,
                        modifier = Modifier.weight(1f)
                    )
                }

                Spacer(Modifier.height(10.dp))
                Surface(color = BrandGreenLight, shape = RoundedCornerShape(12.dp), modifier = Modifier.fillMaxWidth()) {
                    Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Text("Subtotal")
                            Text(DateUtils.money(subtotal, sym))
                        }
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Text("Discount")
                            Text("− ${DateUtils.money(discount, sym)}")
                        }
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Text("Total", fontWeight = FontWeight.Bold, fontSize = 16.sp)
                            Text(DateUtils.money(total, sym), fontWeight = FontWeight.Bold, fontSize = 16.sp, color = BrandGreen)
                        }
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Text("Due after payment")
                            Text(
                                DateUtils.money(due, sym),
                                fontWeight = FontWeight.SemiBold,
                                color = if (due > 0) BrandDanger else BrandGreen
                            )
                        }
                    }
                }

                Spacer(Modifier.height(10.dp))
                Button(
                    onClick = {
                        when (val res = repo.checkout(
                            actor = actor,
                            cart = cart.values.toList(),
                            customerNameRaw = customerName,
                            customerPhoneRaw = customerPhone,
                            discountInput = discount,
                            paidInput = paid,
                            paymentMethod = paymentMethod,
                            noteRaw = saleNote
                        )) {
                            is RepoResult.Ok -> {
                                cart.clear()
                                discountStr = "0"
                                paidManually = false
                                customerName = ""
                                customerPhone = ""
                                saleNote = ""
                                onFeedback(res.message, false)
                                onChanged()
                                onOpenInvoice(res.data)
                            }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    enabled = cart.isNotEmpty() && discount <= subtotal && paid <= total + 0.001,
                    modifier = Modifier.fillMaxWidth().height(48.dp)
                ) {
                    Text("Complete Sale & View Invoice →", fontWeight = FontWeight.Bold)
                }
            }
        }

        // Recent Sales
        PanelCard(title = "Recent Sales", subtitle = "Latest 30 invoices") {
            if (recentSales.isEmpty()) {
                Text("No sales yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    recentSales.forEach { s ->
                        Card(
                            modifier = Modifier.fillMaxWidth().clickable { onOpenInvoice(s.id) },
                            shape = RoundedCornerShape(12.dp),
                            border = BorderStroke(1.dp, BrandBorder),
                            colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface)
                        ) {
                            Row(
                                modifier = Modifier.padding(12.dp),
                                verticalAlignment = Alignment.CenterVertically
                            ) {
                                Column(modifier = Modifier.weight(1f)) {
                                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                                        Text(s.invoiceNo, fontWeight = FontWeight.Bold, fontSize = 14.sp)
                                        StatusTag(if (s.due > 0) "DUE" else "PAID", isWarning = s.due > 0)
                                    }
                                    Text("${s.customerName} · ${DateUtils.formatUtcToDhaka(s.createdAt, "dd MMM, hh:mm a")}", fontSize = 12.sp, color = TextMuted)
                                    Text("By ${s.username} · ${s.paymentMethod.uppercase()}", fontSize = 11.sp, color = TextMuted)
                                }
                                Column(horizontalAlignment = Alignment.End) {
                                    Text(DateUtils.money(s.total, sym), fontWeight = FontWeight.Bold)
                                    if (s.due > 0) {
                                        Text("Due ${DateUtils.money(s.due, sym)}", fontSize = 12.sp, color = BrandDanger)
                                    }
                                }
                                if (actor.role == Role.ADMIN) {
                                    IconButton(onClick = { deletingSale = s }) {
                                        Icon(Icons.Default.Delete, contentDescription = "Delete", tint = BrandDanger)
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    if (showScanner) {
        CameraBarcodeScannerDialog(
            onScanned = { code ->
                showScanner = false
                handleBarcodeMatch(code)
            },
            onDismiss = { showScanner = false }
        )
    }

    if (editingQtyItem != null) {
        val target = editingQtyItem!!
        var qtyInput by remember(target.product.id) { mutableStateOf(DateUtils.qtyFmt(target.qty)) }
        AlertDialog(
            onDismissRequest = { editingQtyItem = null },
            title = { Text("Quantity: ${target.product.name}") },
            text = {
                OutlinedTextField(
                    value = qtyInput,
                    onValueChange = { qtyInput = it },
                    label = { Text("Qty (${target.product.unit}) — max ${DateUtils.qtyFmt(target.product.stockQty)}") },
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth()
                )
            },
            confirmButton = {
                Button(onClick = {
                    val v = qtyInput.toDoubleOrNull()
                    if (v == null || v <= 0) {
                        cart.remove(target.product.id)
                    } else if (v > target.product.stockQty + 0.0001) {
                        onFeedback("Only ${DateUtils.qtyFmt(target.product.stockQty)} available.", true)
                    } else {
                        cart[target.product.id] = target.copy(qty = v)
                    }
                    editingQtyItem = null
                }) { Text("Apply") }
            },
            dismissButton = {
                TextButton(onClick = { editingQtyItem = null }) { Text("Cancel") }
            }
        )
    }

    if (deletingSale != null) {
        val s = deletingSale!!
        ReasonDeleteDialog(
            title = "Delete Invoice ${s.invoiceNo}",
            message = "Items go back to stock and it leaves sales, reports, and customer dues.",
            onDismiss = { deletingSale = null },
            onConfirm = { reason ->
                when (val res = repo.deleteSale(actor, s.id, reason)) {
                    is RepoResult.Ok -> {
                        onFeedback(res.message, false)
                        onChanged()
                    }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingSale = null
            }
        )
    }
}

@Composable
fun InvoiceScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    saleId: Long,
    refreshTick: Int,
    onBack: () -> Unit,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val context = LocalContext.current
    val details = remember(saleId, refreshTick) { repo.getSaleDetails(saleId) }
    val sym = settings.currencySymbol

    if (details == null) {
        Column(Modifier.fillMaxSize().padding(16.dp)) {
            Text("Invoice not found.")
            Spacer(Modifier.height(8.dp))
            OutlinedButton(onClick = onBack) { Text("← Back to POS") }
        }
        return
    }

    val (sale, items, returns) = details
    var showEdit by remember { mutableStateOf(false) }
    var showDelete by remember { mutableStateOf(false) }
    val returnsVal = (sale.subtotal - sale.discount - sale.total).coerceAtLeast(0.0)

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceBetween,
            verticalAlignment = Alignment.CenterVertically
        ) {
            OutlinedButton(onClick = onBack) { Text("← New Sale") }
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                if (actor.role == Role.ADMIN) {
                    OutlinedButton(onClick = { showEdit = true }) {
                        Icon(Icons.Default.Edit, contentDescription = null, modifier = Modifier.size(16.dp))
                        Spacer(Modifier.width(4.dp))
                        Text("Edit")
                    }
                }
                Button(onClick = {
                    val html = PrintHelper.buildReceiptHtml(settings, sale, items, returns)
                    PrintHelper.printHtml(context, "Invoice-${sale.invoiceNo}", html, isThermalReceipt = settings.receiptWidth != "a4")
                }) {
                    Icon(Icons.Default.Print, contentDescription = null, modifier = Modifier.size(16.dp))
                    Spacer(Modifier.width(6.dp))
                    Text("Print / PDF")
                }
            }
        }

        Card(
            shape = RoundedCornerShape(14.dp),
            border = BorderStroke(1.dp, BrandBorder),
            colors = CardDefaults.cardColors(containerColor = Color.White)
        ) {
            Column(modifier = Modifier.fillMaxWidth().padding(18.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Text(settings.shopName, fontSize = 20.sp, fontWeight = FontWeight.Bold)
                if (settings.tagline.isNotBlank()) Text(settings.tagline, fontSize = 12.sp, color = TextMuted)
                if (settings.address.isNotBlank()) Text(settings.address, fontSize = 12.sp, color = TextMuted)
                if (settings.phone.isNotBlank()) Text("Phone: ${settings.phone}", fontSize = 12.sp, color = TextMuted)

                HorizontalDivider(modifier = Modifier.padding(vertical = 6.dp))
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                    Column {
                        Text("INVOICE", fontSize = 10.sp, color = TextMuted)
                        Text(sale.invoiceNo, fontWeight = FontWeight.Bold)
                    }
                    Column(horizontalAlignment = Alignment.End) {
                        Text("DATE", fontSize = 10.sp, color = TextMuted)
                        Text(DateUtils.formatUtcToDhaka(sale.createdAt), fontSize = 12.sp, fontWeight = FontWeight.Medium)
                    }
                }
                Text("Served by: ${sale.username}", fontSize = 12.sp, color = TextMuted)
                Surface(color = MaterialTheme.colorScheme.surfaceVariant, shape = RoundedCornerShape(8.dp), modifier = Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(10.dp)) {
                        Text("CUSTOMER", fontSize = 10.sp, color = TextMuted)
                        Text(sale.customerName, fontWeight = FontWeight.SemiBold)
                        if (sale.customerPhone.isNotBlank()) Text(sale.customerPhone, fontSize = 12.sp)
                    }
                }

                HorizontalDivider(modifier = Modifier.padding(vertical = 6.dp))
                items.forEach { it ->
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text(it.productName, fontWeight = FontWeight.SemiBold, fontSize = 14.sp)
                            Text("${DateUtils.qtyFmt(it.quantity)} ${it.unit} × ${DateUtils.money(it.unitPrice, sym)}", fontSize = 12.sp, color = TextMuted)
                        }
                        Text(DateUtils.money(it.lineTotal, sym), fontWeight = FontWeight.SemiBold)
                    }
                }

                HorizontalDivider(modifier = Modifier.padding(vertical = 6.dp))
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) { Text("Subtotal"); Text(DateUtils.money(sale.subtotal, sym)) }
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) { Text("Discount"); Text("− ${DateUtils.money(sale.discount, sym)}") }
                if (returnsVal > 0.005) {
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) { Text("Returned items"); Text("− ${DateUtils.money(returnsVal, sym)}") }
                }
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                    Text("Total", fontWeight = FontWeight.Bold, fontSize = 17.sp)
                    Text(DateUtils.money(sale.total, sym), fontWeight = FontWeight.Bold, fontSize = 17.sp, color = BrandGreen)
                }
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                    Text("Paid (${sale.paymentMethod.uppercase()})")
                    Text(DateUtils.money(sale.paid, sym))
                }
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                    Text("Due", fontWeight = FontWeight.Bold)
                    Text(DateUtils.money(sale.due, sym), fontWeight = FontWeight.Bold, color = if (sale.due > 0) BrandDanger else BrandGreen)
                }

                if (sale.note.isNotBlank()) {
                    Text("Note: ${sale.note}", fontSize = 12.sp, color = TextMuted)
                }
                if (returns.isNotEmpty()) {
                    Text("Returns: ${returns.joinToString { "${it.returnNo} (${DateUtils.money(it.total, sym)})" }}", fontSize = 12.sp, color = TextMuted)
                }
                Spacer(Modifier.height(6.dp))
                Text("Thank you for shopping with us!", fontWeight = FontWeight.SemiBold, modifier = Modifier.align(Alignment.CenterHorizontally))
                Text("সাধ্যের মাঝেই সেরা বাজার", fontSize = 12.sp, color = TextMuted, modifier = Modifier.align(Alignment.CenterHorizontally))
            }
        }
    }

    if (showEdit) {
        var cName by remember { mutableStateOf(sale.customerName) }
        var cPhone by remember { mutableStateOf(sale.customerPhone) }
        var cMethod by remember { mutableStateOf(PaymentMethod.fromDb(sale.paymentMethod)) }
        var cNote by remember { mutableStateOf(sale.note) }
        AlertDialog(
            onDismissRequest = { showEdit = false },
            title = { Text("Edit Invoice ${sale.invoiceNo}") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(cName, { cName = it }, label = { Text("Customer name") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    OutlinedTextField(cPhone, { cPhone = it }, label = { Text("Phone") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    AppDropdown("Payment method", PaymentMethod.entries, cMethod, { it.label }, { cMethod = it })
                    OutlinedTextField(cNote, { cNote = it }, label = { Text("Note") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    TextButton(onClick = { showEdit = false; showDelete = true }) {
                        Text("Delete this invoice...", color = BrandDanger)
                    }
                }
            },
            confirmButton = {
                Button(onClick = {
                    when (val res = repo.editSale(actor, sale.id, cName, cPhone, cMethod, cNote)) {
                        is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                    showEdit = false
                }) { Text("Save") }
            },
            dismissButton = { TextButton(onClick = { showEdit = false }) { Text("Cancel") } }
        )
    }

    if (showDelete) {
        ReasonDeleteDialog(
            title = "Delete Invoice ${sale.invoiceNo}",
            message = "Its items go back to stock and it leaves sales, reports, and dues.",
            onDismiss = { showDelete = false },
            onConfirm = { reason ->
                when (val res = repo.deleteSale(actor, sale.id, reason)) {
                    is RepoResult.Ok -> {
                        onFeedback(res.message, false)
                        onChanged()
                        onBack()
                    }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                showDelete = false
            }
        )
    }
}
