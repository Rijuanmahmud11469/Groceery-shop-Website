package com.rayansgrocery.app.ui.screens

import android.net.Uri
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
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
import androidx.compose.material.icons.filled.CloudDownload
import androidx.compose.material.icons.filled.Restore
import androidx.compose.material.icons.filled.Share
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Checkbox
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.AppConstants
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.LabelStock
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.Sale
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.print.PrintHelper
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.StatusTag
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.TextMuted
import java.io.File
import java.util.Locale

@Composable
fun StaffScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val staff = remember(refreshTick) { repo.getAllStaff() }
    var newUsername by remember { mutableStateOf("") }
    var newPassword by remember { mutableStateOf("") }
    var newRole by remember { mutableStateOf(Role.CASHIER) }

    var logUserFilter by remember { mutableStateOf("") }
    var logSearch by remember { mutableStateOf("") }
    val logs = remember(refreshTick, logUserFilter, logSearch) {
        repo.getActivityLog(actor, filterUser = logUserFilter, search = logSearch)
    }

    var editingUser by remember { mutableStateOf<UserAccount?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Staff Accounts & Activity", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "Create Staff Login", subtitle = "Temporary password must be changed at first sign-in") {
            OutlinedTextField(newUsername, { newUsername = it }, label = { Text("Username (3–32 chars)") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(newPassword, { newPassword = it }, label = { Text("Temporary password (min ${AppConstants.MIN_PASSWORD_LENGTH})") }, visualTransformation = PasswordVisualTransformation(), singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            AppDropdown("Role", Role.entries, newRole, { it.label }, { newRole = it })
            Spacer(Modifier.height(10.dp))
            Button(
                onClick = {
                    when (val res = repo.saveStaff(actor, newUsername, newPassword, newRole)) {
                        is RepoResult.Ok -> { newUsername = ""; newPassword = ""; onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) { Text("Create Account →") }
        }

        PanelCard(title = "Staff Access List") {
            staff.forEach { u ->
                val isSelf = u.id == actor.id
                Row(Modifier.fillMaxWidth().padding(vertical = 6.dp), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                            Text(u.username + if (isSelf) " (you)" else "", fontWeight = FontWeight.Bold)
                            StatusTag(if (u.active) u.role.label else "DEACTIVATED", isWarning = !u.active)
                        }
                        Text(
                            "Last login: ${u.lastLoginAt?.let { DateUtils.formatUtcToDhaka(it) } ?: "Never"}",
                            fontSize = 11.sp, color = TextMuted
                        )
                    }
                    if (!isSelf) {
                        OutlinedButton(onClick = { editingUser = u }) { Text("Manage") }
                    }
                }
                HorizontalDivider(color = BrandBorder)
            }
        }

        PanelCard(title = "Activity Log") {
            val userOpts = listOf("") + staff.map { it.username }
            AppDropdown(
                label = "Filter by person",
                items = userOpts,
                selectedItem = logUserFilter,
                itemLabel = { it.ifEmpty { "All people" } },
                onSelect = { logUserFilter = it }
            )
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(logSearch, { logSearch = it }, label = { Text("Search events (price, return, refused...)") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            if (logs.isEmpty()) Text("No matching activity.", color = TextMuted)
            else logs.take(80).forEach { a ->
                Column(Modifier.padding(vertical = 4.dp)) {
                    Text(a.event, fontSize = 13.sp, fontWeight = FontWeight.Medium)
                    Text("${DateUtils.formatUtcToDhaka(a.createdAt, "dd MMM yyyy, hh:mm:ss a")} · ${a.username.ifBlank { "—" }}", fontSize = 11.sp, color = TextMuted)
                }
                HorizontalDivider(color = BrandBorder)
            }
        }
    }

    if (editingUser != null) {
        val target = editingUser!!
        var role by remember { mutableStateOf(target.role) }
        var active by remember { mutableStateOf(target.active) }
        var tempPw by remember { mutableStateOf("") }
        AlertDialog(
            onDismissRequest = { editingUser = null },
            title = { Text("Manage ${target.username}") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    AppDropdown("Role", Role.entries, role, { it.label }, { role = it })
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Checkbox(checked = active, onCheckedChange = { active = it })
                        Text("Account active")
                    }
                    Button(
                        onClick = {
                            when (val res = repo.updateStaff(actor, target.id, role, active)) {
                                is RepoResult.Ok -> { editingUser = null; onFeedback(res.message, false); onChanged() }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Save Role & Status") }
                    HorizontalDivider()
                    OutlinedTextField(tempPw, { tempPw = it }, label = { Text("New temporary password") }, visualTransformation = PasswordVisualTransformation(), singleLine = true, modifier = Modifier.fillMaxWidth())
                    OutlinedButton(
                        onClick = {
                            when (val res = repo.resetStaffPassword(actor, target.id, tempPw)) {
                                is RepoResult.Ok -> { editingUser = null; onFeedback(res.message, false); onChanged() }
                                is RepoResult.Err -> onFeedback(res.message, true)
                            }
                        },
                        modifier = Modifier.fillMaxWidth()
                    ) { Text("Reset Password") }
                }
            },
            confirmButton = {},
            dismissButton = { TextButton(onClick = { editingUser = null }) { Text("Close") } }
        )
    }
}

@Composable
fun BackupsScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onRestoredLogout: () -> Unit,
    onChanged: () -> Unit
) {
    val context = LocalContext.current
    val files = remember(refreshTick) { repo.backupManager.listBackups() }
    var confirmRestoreUri by remember { mutableStateOf<Uri?>(null) }

    val openBackupLauncher = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        if (uri != null) confirmRestoreUri = uri
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Backup & Recovery", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text("Compatible with Rayan's Grocery v8.2.0 desktop/web .sqlite backups.", fontSize = 12.sp, color = TextMuted)

        PanelCard(title = "Create & Export Backup", subtitle = "Save a copy off this phone (Drive, USB, or WhatsApp/email)") {
            Button(
                onClick = {
                    when (val res = repo.createManualBackup(actor)) {
                        is RepoResult.Ok -> {
                            onFeedback(res.message, false)
                            onChanged()
                            PrintHelper.shareFile(context, res.data, "application/octet-stream", "Save or Share SQLite Backup")
                        }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) {
                Icon(Icons.Default.CloudDownload, contentDescription = null, modifier = Modifier.size(18.dp))
                Spacer(Modifier.width(8.dp))
                Text("Create & Export Backup (.sqlite)")
            }
        }

        PanelCard(title = "Restore from Backup", subtitle = "Validates integrity & schema before replacing live data. Saves a safety copy first.") {
            OutlinedButton(
                onClick = { openBackupLauncher.launch(arrayOf("*/*")) },
                colors = ButtonDefaults.outlinedButtonColors(contentColor = BrandDanger),
                modifier = Modifier.fillMaxWidth()
            ) {
                Icon(Icons.Default.Restore, contentDescription = null, modifier = Modifier.size(18.dp))
                Spacer(Modifier.width(8.dp))
                Text("Select .sqlite Backup File to Restore")
            }
        }

        PanelCard(title = "Backup Snapshots on Device (${files.size})") {
            if (files.isEmpty()) Text("No backup snapshots yet.", color = TextMuted)
            else files.forEach { b ->
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(b.name, fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                        Text("${b.typeLabel} · ${String.format(Locale.US, "%.1f", b.sizeBytes / 1024.0)} KB", fontSize = 11.sp, color = TextMuted)
                    }
                    IconButton(onClick = {
                        val f = File(repo.backupManager.backupDir, b.name)
                        if (f.exists()) PrintHelper.shareFile(context, f, "application/octet-stream", "Share ${b.name}")
                    }) { Icon(Icons.Default.Share, contentDescription = "Share") }
                }
                HorizontalDivider(color = BrandBorder)
            }
        }
    }

    if (confirmRestoreUri != null) {
        val uri = confirmRestoreUri!!
        var checked by remember { mutableStateOf(false) }
        AlertDialog(
            onDismissRequest = { confirmRestoreUri = null },
            title = { Text("Replace Shop Database?") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text("A safety copy of the current data will be saved first. Everyone will be signed out afterwards.")
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Checkbox(checked = checked, onCheckedChange = { checked = it })
                        Text("I understand all changes since this backup will be replaced.", fontSize = 13.sp)
                    }
                }
            },
            confirmButton = {
                Button(
                    onClick = {
                        when (val res = repo.restoreBackup(actor, uri)) {
                            is RepoResult.Ok -> {
                                confirmRestoreUri = null
                                onFeedback(res.message, false)
                                onRestoredLogout()
                            }
                            is RepoResult.Err -> {
                                confirmRestoreUri = null
                                onFeedback(res.message, true)
                            }
                        }
                    },
                    enabled = checked,
                    colors = ButtonDefaults.buttonColors(containerColor = BrandDanger)
                ) { Text("Restore Backup") }
            },
            dismissButton = { TextButton(onClick = { confirmRestoreUri = null }) { Text("Cancel") } }
        )
    }
}

@Composable
fun DeletedRecordsScreen(
    repo: GroceryRepository,
    refreshTick: Int
) {
    val all = remember(refreshTick) { repo.getDeletedRecords() }
    val types = remember(all) { listOf("All types") + all.map { it.recordType }.distinct().sorted() }
    var selectedType by remember { mutableStateOf("All types") }
    val shown = remember(all, selectedType) {
        if (selectedType == "All types") all else all.filter { it.recordType == selectedType }
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Deleted Records", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text("Audit archive of records deleted by administrators.", fontSize = 12.sp, color = TextMuted)

        AppDropdown("Filter type", types, selectedType, { it }, { selectedType = it })

        PanelCard(title = "Archive (${shown.size})") {
            if (shown.isEmpty()) Text("Nothing has been deleted.", color = TextMuted)
            else shown.forEach { d ->
                Column(Modifier.padding(vertical = 6.dp)) {
                    Text("${d.recordType} · ${d.recordRef}", fontWeight = FontWeight.Bold, fontSize = 14.sp)
                    Text(d.summary, fontSize = 13.sp)
                    Text("Reason: ${d.reason}", fontSize = 12.sp, color = BrandDanger)
                    Text("Deleted by ${d.deletedBy} · ${DateUtils.formatUtcToDhaka(d.deletedAt)}", fontSize = 11.sp, color = TextMuted)
                }
                HorizontalDivider(color = BrandBorder)
            }
        }
    }
}

@Composable
fun HealthScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val report = remember(refreshTick) { repo.backupManager.getHealthReport(repo.dbHelper.readableDatabase) }
    var fixingSale by remember { mutableStateOf<Sale?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("System Health & Data Checks", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "System Checks") {
            report.checks.forEach { chk ->
                Row(Modifier.fillMaxWidth().padding(vertical = 4.dp), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                    Column(Modifier.weight(1f)) {
                        Text(chk.label, fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                        Text(chk.value, fontSize = 11.sp, color = TextMuted)
                    }
                    StatusTag(if (chk.ok) "OK" else "CHECK", isWarning = !chk.ok)
                }
                HorizontalDivider(color = BrandBorder)
            }
        }

        PanelCard(title = "Unbalanced Invoices (${report.unbalancedSales.size})", subtitle = "Invoices where paid + due != total") {
            if (report.unbalancedSales.isEmpty()) {
                Text("✓ Every invoice balances (paid + due = total).", color = BrandGreen, fontWeight = FontWeight.Medium)
            } else {
                report.unbalancedSales.forEach { s ->
                    Row(Modifier.fillMaxWidth().padding(vertical = 4.dp), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text("${s.invoiceNo} · ${s.customerName}", fontWeight = FontWeight.Bold, fontSize = 13.sp)
                            Text("Total ${DateUtils.money(s.total, sym)} · Paid ${DateUtils.money(s.paid, sym)} · Due ${DateUtils.money(s.due, sym)}", fontSize = 11.sp, color = TextMuted)
                        }
                        OutlinedButton(onClick = { fixingSale = s }) { Text("Correct") }
                    }
                    HorizontalDivider(color = BrandBorder)
                }
            }
        }

        PanelCard(title = "Stock & Barcode Integrity") {
            if (report.negativeStock.isEmpty() && report.batchDrift.isEmpty() &&
                report.duplicateBarcodes.isEmpty() && report.invalidBarcodes.isEmpty() &&
                report.inconsistentPurchases.isEmpty()
            ) {
                Text("✓ No negative stock, batch drift, duplicate/invalid barcodes, or inconsistent purchases.", color = BrandGreen, fontSize = 13.sp)
            } else {
                report.negativeStock.forEach { Text("Negative stock: ${it.name} (${DateUtils.qtyFmt(it.stockQty)} ${it.unit})", color = BrandDanger, fontSize = 12.sp) }
                report.batchDrift.forEach { Text("Batch drift: ${it.name} (${DateUtils.qtyFmt(it.batchedQty)} batched vs ${DateUtils.qtyFmt(it.stockQty)} stock)", fontSize = 12.sp) }
                report.duplicateBarcodes.forEach { Text("Duplicate barcode ${it.barcode}: ${it.names}", color = BrandDanger, fontSize = 12.sp) }
                report.invalidBarcodes.forEach { Text("Bad check digit: ${it.name} (${it.barcode})", fontSize = 12.sp) }
                report.inconsistentPurchases.forEach { Text("Purchase balance issue: ${it.purchaseNo}", color = BrandDanger, fontSize = 12.sp) }
            }
        }

        if (report.migrations.isNotEmpty()) {
            PanelCard(title = "Upgrade History") {
                report.migrations.forEach { m ->
                    Text("v${m.appVersion} (schema ${m.version}) · ${DateUtils.formatUtcToDhaka(m.appliedAt)}", fontWeight = FontWeight.SemiBold, fontSize = 12.sp)
                    Text(m.description, fontSize = 11.sp, color = TextMuted)
                    HorizontalDivider(color = BrandBorder, modifier = Modifier.padding(vertical = 4.dp))
                }
            }
        }
    }

    if (fixingSale != null) {
        val s = fixingSale!!
        val suggestedPaid = s.initialPaid.coerceIn(0.0, s.total)
        var pStr by remember { mutableStateOf(String.format(Locale.US, "%.2f", suggestedPaid)) }
        var dStr by remember { mutableStateOf(String.format(Locale.US, "%.2f", (s.total - suggestedPaid).coerceAtLeast(0.0))) }
        var reason by remember { mutableStateOf("") }
        AlertDialog(
            onDismissRequest = { fixingSale = null },
            title = { Text("Fix ${s.invoiceNo}") },
            text = {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text("Total after returns: ${DateUtils.money(s.total, sym)}")
                    OutlinedTextField(pStr, { pStr = it }, label = { Text("Paid") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true)
                    OutlinedTextField(dStr, { dStr = it }, label = { Text("Due") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true)
                    OutlinedTextField(reason, { reason = it }, label = { Text("Reason *") }, singleLine = true)
                }
            },
            confirmButton = {
                Button(onClick = {
                    when (val res = repo.fixSaleBalance(actor, s.id, pStr.toDoubleOrNull() ?: -1.0, dStr.toDoubleOrNull() ?: -1.0, reason)) {
                        is RepoResult.Ok -> { fixingSale = null; onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                }) { Text("Save") }
            },
            dismissButton = { TextButton(onClick = { fixingSale = null }) { Text("Cancel") } }
        )
    }
}

@Composable
fun SettingsScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    var shopName by remember(settings) { mutableStateOf(settings.shopName) }
    var tagline by remember(settings) { mutableStateOf(settings.tagline) }
    var ownerName by remember(settings) { mutableStateOf(settings.ownerName) }
    var phone by remember(settings) { mutableStateOf(settings.phone) }
    var address by remember(settings) { mutableStateOf(settings.address) }
    var currency by remember(settings) { mutableStateOf(settings.currency) }
    var language by remember(settings) { mutableStateOf(settings.language) }

    var receiptWidth by remember(settings) { mutableStateOf(settings.receiptWidth) }
    var marginStr by remember(settings) { mutableStateOf(settings.receiptMarginMm.toString()) }
    var fontStr by remember(settings) { mutableStateOf(settings.receiptFontPt.toString()) }
    var labelStock by remember(settings) { mutableStateOf(LabelStock.fromDb(settings.labelSize)) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Shop Settings", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        PanelCard(title = "Shop Profile") {
            OutlinedTextField(shopName, { shopName = it }, label = { Text("Shop name") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(tagline, { tagline = it }, label = { Text("Tagline") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(ownerName, { ownerName = it }, label = { Text("Owner name") }, singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(phone, { phone = it }, label = { Text("Phone") }, singleLine = true, modifier = Modifier.weight(1f))
            }
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(address, { address = it }, label = { Text("Address") }, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                AppDropdown("Currency", listOf("BDT", "USD"), currency, { if (it == "BDT") "Taka (৳)" else "USD ($)" }, { currency = it }, modifier = Modifier.weight(1f))
                AppDropdown("Language", listOf("en", "bn"), language, { if (it == "en") "English" else "বাংলা" }, { language = it }, modifier = Modifier.weight(1f))
            }
            Spacer(Modifier.height(10.dp))
            Button(
                onClick = {
                    val updated = settings.copy(
                        shopName = shopName, tagline = tagline, ownerName = ownerName,
                        phone = phone, address = address, currency = currency, language = language
                    )
                    when (val res = repo.saveSettings(actor, updated)) {
                        is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) { Text("Save Shop Profile →") }
        }

        PanelCard(title = "Receipt & Label Printing") {
            val widthOpts = listOf("58" to "58 mm thermal roll", "80" to "80 mm thermal roll", "a4" to "A4 / regular printer")
            AppDropdown("Receipt width", widthOpts, widthOpts.firstOrNull { it.first == receiptWidth } ?: widthOpts[1], { it.second }, { receiptWidth = it.first })
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(marginStr, { marginStr = it }, label = { Text("Margin (mm)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(fontStr, { fontStr = it }, label = { Text("Font size (pt)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
            }
            Spacer(Modifier.height(8.dp))
            AppDropdown("Default label stock", LabelStock.entries, labelStock, { it.label }, { labelStock = it })
            Spacer(Modifier.height(10.dp))
            Button(
                onClick = {
                    when (val res = repo.savePrintSettings(actor, receiptWidth, marginStr.toDoubleOrNull() ?: -1.0, fontStr.toDoubleOrNull() ?: -1.0, labelStock.dbValue)) {
                        is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) { Text("Save Printing Settings →") }
        }
    }
}

@Composable
fun AccountScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    onPasswordChanged: (UserAccount) -> Unit,
    onFeedback: (String, Boolean) -> Unit
) {
    var currentPw by remember { mutableStateOf("") }
    var newPw by remember { mutableStateOf("") }
    var confirmPw by remember { mutableStateOf("") }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("My Account · ${actor.username}", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)
        Text("${actor.role.label} · Auto sign-out after 30 minutes idle", fontSize = 12.sp, color = TextMuted)

        if (actor.mustChangePassword) {
            Surface(color = Color(0xFFFEF3C7), shape = RoundedCornerShape(12.dp), border = BorderStroke(1.dp, Color(0xFFF59E0B)), modifier = Modifier.fillMaxWidth()) {
                Text(
                    "You are using a temporary or default password. Choose your own password to continue.",
                    color = Color(0xFF92400E),
                    fontSize = 13.sp,
                    modifier = Modifier.padding(12.dp)
                )
            }
        }

        PanelCard(title = "Change Password", subtitle = "Minimum ${AppConstants.MIN_PASSWORD_LENGTH} characters") {
            OutlinedTextField(currentPw, { currentPw = it }, label = { Text("Current password") }, visualTransformation = PasswordVisualTransformation(), singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(newPw, { newPw = it }, label = { Text("New password") }, visualTransformation = PasswordVisualTransformation(), singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(confirmPw, { confirmPw = it }, label = { Text("Confirm new password") }, visualTransformation = PasswordVisualTransformation(), singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(10.dp))
            Button(
                onClick = {
                    when (val res = repo.changeOwnPassword(actor, currentPw, newPw, confirmPw)) {
                        is RepoResult.Ok -> {
                            currentPw = ""; newPw = ""; confirmPw = ""
                            onFeedback(res.message, false)
                            onPasswordChanged(res.data)
                        }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) { Text("Change Password") }
        }
    }
}
