package com.rayansgrocery.app.ui.screens

import android.content.Intent
import android.net.Uri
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
import androidx.compose.material.icons.filled.Chat
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Edit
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
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.BarcodeUtils
import com.rayansgrocery.app.data.CustomerReceipt
import com.rayansgrocery.app.data.CustomerSummary
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.PaymentMethod
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.Product
import com.rayansgrocery.app.data.Purchase
import com.rayansgrocery.app.data.PurchaseCartItem
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.Supplier
import com.rayansgrocery.app.data.SupplierPayment
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.MetricCard
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.ReasonDeleteDialog
import com.rayansgrocery.app.ui.components.StatusTag
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandPeach
import com.rayansgrocery.app.ui.theme.BrandSky
import com.rayansgrocery.app.ui.theme.TextMuted
import java.net.URLEncoder
import kotlin.math.max

@Composable
fun CustomersScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val context = LocalContext.current
    val sym = settings.currencySymbol
    val customers = remember(refreshTick) { repo.getCustomerLedger() }
    val receipts = remember(refreshTick) { repo.getRecentCustomerReceipts() }
    val totalDue = remember(customers) { customers.sumOf { it.due } }
    val withDue = remember(customers) { customers.filter { it.due > 0.001 } }

    var selectedCustomer by remember(withDue) { mutableStateOf(withDue.firstOrNull()) }
    var payAmountStr by remember { mutableStateOf("") }
    var payMethod by remember { mutableStateOf(PaymentMethod.CASH) }
    var payNote by remember { mutableStateOf("") }

    var renamingCustomer by remember { mutableStateOf<CustomerSummary?>(null) }
    var deletingReceipt by remember { mutableStateOf<CustomerReceipt?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Customer Due Management", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Total Due", DateUtils.money(totalDue, sym), "Across all sales", BrandPeach, Modifier.weight(1f))
            MetricCard("Accounts Due", withDue.size.toString(), "Need collection", BrandSky, Modifier.weight(1f))
        }

        if (Permissions.canAction(actor.role, "record_customer_payment")) {
            PanelCard(title = "Collect Customer Payment", subtitle = "Allocates automatically to oldest unpaid invoices") {
                if (withDue.isEmpty()) {
                    Text("No customers currently have an unpaid due.", color = TextMuted)
                } else {
                    AppDropdown(
                        label = "Customer *",
                        items = withDue,
                        selectedItem = selectedCustomer,
                        itemLabel = { "${it.name}${if (it.phone.isNotBlank()) " · ${it.phone}" else ""} · Due ${DateUtils.money(it.due, sym)}" },
                        onSelect = { selectedCustomer = it }
                    )
                    Spacer(Modifier.height(8.dp))
                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(
                            value = payAmountStr,
                            onValueChange = { payAmountStr = it },
                            label = { Text("Amount ($sym)") },
                            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
                            singleLine = true,
                            modifier = Modifier.weight(1f)
                        )
                        AppDropdown(
                            label = "Method",
                            items = PaymentMethod.entries,
                            selectedItem = payMethod,
                            itemLabel = { it.label },
                            onSelect = { payMethod = it },
                            modifier = Modifier.weight(1f)
                        )
                    }
                    Spacer(Modifier.height(8.dp))
                    OutlinedTextField(payNote, { payNote = it }, label = { Text("Note") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    Spacer(Modifier.height(10.dp))
                    Button(
                        onClick = {
                            val c = selectedCustomer ?: return@Button
                            val amt = payAmountStr.toDoubleOrNull() ?: 0.0
                            when (val res = repo.recordCustomerPayment(actor, c.name, c.phone, amt, payMethod, payNote)) {
                                is RepoResult.Ok -> {
                                    payAmountStr = ""; payNote = ""
                                    onFeedback(res.message, false); onChanged()
                                }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Record Payment →") }
                }
            }
        }

        PanelCard(title = "Customer Outstanding Ledger") {
            if (customers.isEmpty()) {
                Text("No customer accounts yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    customers.forEach { c ->
                        val waPhone = BarcodeUtils.formatBangladeshWhatsAppPhone(c.phone)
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
                                    Text(c.name, fontWeight = FontWeight.Bold, fontSize = 14.sp)
                                    Text("${c.phone.ifBlank { "No phone" }} · ${c.invoices} invoice(s)", fontSize = 12.sp, color = TextMuted)
                                    Text(
                                        "Billed ${DateUtils.money(c.billed, sym)} · Paid ${DateUtils.money(c.paid, sym)}",
                                        fontSize = 11.sp,
                                        color = TextMuted
                                    )
                                }
                                Column(horizontalAlignment = Alignment.End) {
                                    Text(
                                        DateUtils.money(c.due, sym),
                                        fontWeight = FontWeight.Bold,
                                        color = if (c.due > 0) BrandDanger else BrandGreen
                                    )
                                    Row {
                                        if (c.due > 0 && waPhone.isNotEmpty()) {
                                            IconButton(onClick = {
                                                val msg = "Assalamu Alaikum ${c.name}, your outstanding balance at ${settings.shopName} is Tk ${String.format("%.2f", c.due)}. Please contact us to settle it. Thank you."
                                                val url = "https://wa.me/$waPhone?text=${URLEncoder.encode(msg, "UTF-8")}"
                                                repo.logEvent(actor, "WhatsApp due reminder opened for ${c.name} (+$waPhone)")
                                                context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url)))
                                            }) {
                                                Icon(Icons.Default.Chat, contentDescription = "WhatsApp", tint = BrandGreen)
                                            }
                                        }
                                        if (actor.role == Role.ADMIN) {
                                            IconButton(onClick = { renamingCustomer = c }) {
                                                Icon(Icons.Default.Edit, contentDescription = "Edit")
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        PanelCard(title = "Recent Customer Collections") {
            if (receipts.isEmpty()) {
                Text("No collections yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    receipts.forEach { r ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Text("${r.customerName} · ${DateUtils.money(r.amount, sym)}", fontWeight = FontWeight.SemiBold)
                                Text("${DateUtils.formatUtcToDhaka(r.createdAt)} · ${r.paymentMethod.uppercase()} · By ${r.username}", fontSize = 11.sp, color = TextMuted)
                            }
                            if (actor.role == Role.ADMIN) {
                                IconButton(onClick = { deletingReceipt = r }) {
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

    if (renamingCustomer != null) {
        val c = renamingCustomer!!
        var newName by remember { mutableStateOf(c.name) }
        var newPhone by remember { mutableStateOf(c.phone) }
        AlertDialog(
            onDismissRequest = { renamingCustomer = null },
            title = { Text("Edit Customer") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(newName, { newName = it }, label = { Text("Name") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                    OutlinedTextField(newPhone, { newPhone = it }, label = { Text("Phone") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                }
            },
            confirmButton = {
                Button(onClick = {
                    when (val res = repo.renameCustomer(actor, c.name, c.phone, newName, newPhone)) {
                        is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                    renamingCustomer = null
                }) { Text("Save") }
            },
            dismissButton = { TextButton(onClick = { renamingCustomer = null }) { Text("Cancel") } }
        )
    }

    if (deletingReceipt != null) {
        val r = deletingReceipt!!
        ReasonDeleteDialog(
            title = "Delete Collection",
            message = "Delete ${DateUtils.money(r.amount, sym)} from ${r.customerName}? The amount goes back onto their due.",
            onDismiss = { deletingReceipt = null },
            onConfirm = { reason ->
                when (val res = repo.deleteCustomerReceipt(actor, r.id, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingReceipt = null
            }
        )
    }
}

@Composable
fun PurchasesScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val suppliers = remember(refreshTick) { repo.getSuppliers() }
    val products = remember(refreshTick) { repo.getProducts() }
    val purchases = remember(refreshTick) { repo.getPurchases() }
    val payments = remember(refreshTick) { repo.getSupplierPayments() }
    val totalDue = remember(suppliers) { suppliers.sumOf { it.balance } }

    // Purchase cart state
    var selectedSupplier by remember(suppliers) { mutableStateOf(suppliers.firstOrNull()) }
    var pickerProduct by remember(products) { mutableStateOf(products.firstOrNull()) }
    val lines = remember { mutableStateListOf<PurchaseCartItem>() }
    var paidStr by remember { mutableStateOf("0") }
    var payMethod by remember { mutableStateOf(PaymentMethod.CASH) }
    var purNote by remember { mutableStateOf("") }

    // Add supplier state
    var supName by remember { mutableStateOf("") }
    var supPhone by remember { mutableStateOf("") }
    var supAddress by remember { mutableStateOf("") }
    var supNotes by remember { mutableStateOf("") }

    // Pay supplier balance state
    var paySupplier by remember(suppliers) { mutableStateOf(suppliers.firstOrNull { it.balance > 0 }) }
    var paySupAmount by remember { mutableStateOf("") }
    var paySupMethod by remember { mutableStateOf(PaymentMethod.CASH) }
    var paySupNote by remember { mutableStateOf("") }

    var editingLineIdx by remember { mutableStateOf<Int?>(null) }
    var deletingPurchase by remember { mutableStateOf<Purchase?>(null) }
    var deletingPayment by remember { mutableStateOf<SupplierPayment?>(null) }

    val subtotal = lines.sumOf { it.qty * it.cost }
    val paidAmt = (paidStr.toDoubleOrNull() ?: 0.0).coerceAtLeast(0.0)
    val dueAmt = max(0.0, subtotal - paidAmt)

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Purchases & Suppliers", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Payable Due", DateUtils.money(totalDue, sym), "Owed to suppliers", BrandPeach, Modifier.weight(1f))
            MetricCard("Suppliers", suppliers.size.toString(), "Registered accounts", BrandSky, Modifier.weight(1f))
        }

        if (Permissions.canAction(actor.role, "save_purchase")) {
            PanelCard(title = "Record Purchase", subtitle = "Increases stock & updates weighted-average cost") {
                if (suppliers.isEmpty()) {
                    Text("Add a supplier below before recording a purchase.", color = TextMuted)
                } else {
                    AppDropdown(
                        label = "Supplier *",
                        items = suppliers,
                        selectedItem = selectedSupplier,
                        itemLabel = { "${it.name}${if (it.balance > 0) " · Due ${DateUtils.money(it.balance, sym)}" else ""}" },
                        onSelect = { selectedSupplier = it }
                    )
                    Spacer(Modifier.height(8.dp))
                    if (products.isNotEmpty()) {
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            AppDropdown(
                                label = "Product",
                                items = products,
                                selectedItem = pickerProduct,
                                itemLabel = { "${it.name} (avg ${DateUtils.money(it.purchasePrice, sym)})" },
                                onSelect = { pickerProduct = it },
                                modifier = Modifier.weight(1f)
                            )
                            Button(onClick = {
                                val p = pickerProduct ?: return@Button
                                val idx = lines.indexOfFirst { it.product.id == p.id }
                                if (idx >= 0) {
                                    lines[idx] = lines[idx].copy(qty = lines[idx].qty + 1.0)
                                } else {
                                    lines.add(PurchaseCartItem(p, 1.0, p.purchasePrice))
                                }
                            }) {
                                Icon(Icons.Default.Add, contentDescription = null)
                            }
                        }
                    }

                    if (lines.isNotEmpty()) {
                        Spacer(Modifier.height(8.dp))
                        lines.forEachIndexed { idx, line ->
                            Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                                Column(Modifier.weight(1f)) {
                                    Text(line.product.name, fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                                    Text("${DateUtils.qtyFmt(line.qty)} ${line.product.unit} × ${DateUtils.money(line.cost, sym)}", fontSize = 12.sp, color = TextMuted)
                                }
                                OutlinedButton(onClick = { editingLineIdx = idx }) {
                                    Text("Edit")
                                }
                                IconButton(onClick = { lines.removeAt(idx) }) {
                                    Icon(Icons.Default.Delete, contentDescription = "Remove", tint = BrandDanger)
                                }
                            }
                            HorizontalDivider(color = BrandBorder)
                        }

                        Spacer(Modifier.height(8.dp))
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            OutlinedTextField(paidStr, { paidStr = it }, label = { Text("Paid ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                            AppDropdown("Method", PaymentMethod.entries, payMethod, { it.label }, { payMethod = it }, modifier = Modifier.weight(1f))
                        }
                        Spacer(Modifier.height(8.dp))
                        OutlinedTextField(purNote, { purNote = it }, label = { Text("Note") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                        Spacer(Modifier.height(8.dp))
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Text("Total: ${DateUtils.money(subtotal, sym)}", fontWeight = FontWeight.Bold)
                            Text("Due: ${DateUtils.money(dueAmt, sym)}", fontWeight = FontWeight.Bold, color = if (dueAmt > 0) BrandDanger else BrandGreen)
                        }
                        Spacer(Modifier.height(8.dp))
                        Button(
                            onClick = {
                                val sup = selectedSupplier ?: return@Button
                                when (val res = repo.savePurchase(actor, sup.id, lines.toList(), paidAmt, payMethod, purNote)) {
                                    is RepoResult.Ok -> {
                                        lines.clear(); paidStr = "0"; purNote = ""
                                        onFeedback(res.message, false); onChanged()
                                    }
                                    is RepoResult.Err -> onFeedback(res.message, true)
                                }
                            },
                            enabled = paidAmt <= subtotal + 0.001,
                            modifier = Modifier.fillMaxWidth()
                        ) { Text("Save Purchase & Update Stock →") }
                    }
                }
            }
        }

        if (Permissions.canAction(actor.role, "save_supplier")) {
            PanelCard(title = "Add Supplier") {
                OutlinedTextField(supName, { supName = it }, label = { Text("Supplier / company name *") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                Spacer(Modifier.height(8.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(supPhone, { supPhone = it }, label = { Text("Phone") }, singleLine = true, modifier = Modifier.weight(1f))
                    OutlinedTextField(supAddress, { supAddress = it }, label = { Text("Address") }, singleLine = true, modifier = Modifier.weight(1f))
                }
                Spacer(Modifier.height(8.dp))
                OutlinedTextField(supNotes, { supNotes = it }, label = { Text("Notes") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                Spacer(Modifier.height(8.dp))
                OutlinedButton(
                    onClick = {
                        when (val res = repo.saveSupplier(actor, supName, supPhone, supAddress, supNotes)) {
                            is RepoResult.Ok -> {
                                supName = ""; supPhone = ""; supAddress = ""; supNotes = ""
                                onFeedback(res.message, false); onChanged()
                            }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    modifier = Modifier.fillMaxWidth()
                ) { Text("＋ Save Supplier") }
            }
        }

        if (suppliers.any { it.balance > 0 } && Permissions.canAction(actor.role, "supplier_payment")) {
            PanelCard(title = "Pay Supplier Balance") {
                val owing = suppliers.filter { it.balance > 0 }
                AppDropdown(
                    label = "Supplier",
                    items = owing,
                    selectedItem = paySupplier ?: owing.firstOrNull(),
                    itemLabel = { "${it.name} · Due ${DateUtils.money(it.balance, sym)}" },
                    onSelect = { paySupplier = it }
                )
                Spacer(Modifier.height(8.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(paySupAmount, { paySupAmount = it }, label = { Text("Amount ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                    AppDropdown("Method", PaymentMethod.entries, paySupMethod, { it.label }, { paySupMethod = it }, modifier = Modifier.weight(1f))
                }
                Spacer(Modifier.height(8.dp))
                OutlinedTextField(paySupNote, { paySupNote = it }, label = { Text("Note") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                Spacer(Modifier.height(8.dp))
                Button(
                    onClick = {
                        val s = paySupplier ?: owing.firstOrNull() ?: return@Button
                        val amt = paySupAmount.toDoubleOrNull() ?: 0.0
                        when (val res = repo.recordSupplierPayment(actor, s.id, amt, paySupMethod, paySupNote)) {
                            is RepoResult.Ok -> {
                                paySupAmount = ""; paySupNote = ""
                                onFeedback(res.message, false); onChanged()
                            }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    modifier = Modifier.fillMaxWidth()
                ) { Text("Record Supplier Payment") }
            }
        }

        PanelCard(title = "Purchase History") {
            if (purchases.isEmpty()) {
                Text("No purchases yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    purchases.forEach { p ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                                    Text(p.purchaseNo, fontWeight = FontWeight.Bold, fontSize = 13.sp)
                                    StatusTag(if (p.due > 0) "DUE" else "PAID", isWarning = p.due > 0)
                                }
                                Text("${p.supplierName} · ${DateUtils.formatUtcToDhaka(p.createdAt, "dd MMM, hh:mm a")}", fontSize = 12.sp, color = TextMuted)
                                Text("Total ${DateUtils.money(p.subtotal, sym)} · Due ${DateUtils.money(p.due, sym)}", fontSize = 12.sp)
                            }
                            if (actor.role == Role.ADMIN) {
                                IconButton(onClick = { deletingPurchase = p }) {
                                    Icon(Icons.Default.Delete, contentDescription = "Delete", tint = BrandDanger)
                                }
                            }
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }

        if (payments.isNotEmpty()) {
            PanelCard(title = "Supplier Payments") {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    payments.forEach { sp ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Text("${sp.supplierName} · ${DateUtils.money(sp.amount, sym)}", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                                Text("${DateUtils.formatUtcToDhaka(sp.createdAt)} · ${sp.paymentMethod.uppercase()} · ${sp.purchaseNo ?: "—"}", fontSize = 11.sp, color = TextMuted)
                            }
                            if (actor.role == Role.ADMIN) {
                                IconButton(onClick = { deletingPayment = sp }) {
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

    if (editingLineIdx != null) {
        val idx = editingLineIdx!!
        val line = lines.getOrNull(idx)
        if (line != null) {
            var qStr by remember { mutableStateOf(DateUtils.qtyFmt(line.qty)) }
            var cStr by remember { mutableStateOf(line.cost.toString()) }
            AlertDialog(
                onDismissRequest = { editingLineIdx = null },
                title = { Text(line.product.name) },
                text = {
                    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                        OutlinedTextField(qStr, { qStr = it }, label = { Text("Qty (${line.product.unit})") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true)
                        OutlinedTextField(cStr, { cStr = it }, label = { Text("Unit cost ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true)
                    }
                },
                confirmButton = {
                    Button(onClick = {
                        val q = qStr.toDoubleOrNull() ?: 0.0
                        val c = cStr.toDoubleOrNull() ?: -1.0
                        if (q > 0 && c >= 0) {
                            lines[idx] = line.copy(qty = q, cost = c)
                        }
                        editingLineIdx = null
                    }) { Text("Apply") }
                },
                dismissButton = { TextButton(onClick = { editingLineIdx = null }) { Text("Cancel") } }
            )
        }
    }

    if (deletingPurchase != null) {
        val p = deletingPurchase!!
        ReasonDeleteDialog(
            title = "Delete Purchase ${p.purchaseNo}",
            message = "Reverses stock, weighted-average cost, and supplier payments on this bill.",
            onDismiss = { deletingPurchase = null },
            onConfirm = { reason ->
                when (val res = repo.deletePurchase(actor, p.id, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingPurchase = null
            }
        )
    }

    if (deletingPayment != null) {
        val sp = deletingPayment!!
        ReasonDeleteDialog(
            title = "Delete Supplier Payment",
            message = "Delete ${DateUtils.money(sp.amount, sym)} to ${sp.supplierName}? The bill becomes unpaid again.",
            onDismiss = { deletingPayment = null },
            onConfirm = { reason ->
                when (val res = repo.deleteSupplierPayment(actor, sp.id, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingPayment = null
            }
        )
    }
}
