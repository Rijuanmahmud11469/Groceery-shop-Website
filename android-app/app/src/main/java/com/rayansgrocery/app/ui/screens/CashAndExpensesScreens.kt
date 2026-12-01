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
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material.icons.filled.Edit
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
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
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.AppConstants
import com.rayansgrocery.app.data.CashMovement
import com.rayansgrocery.app.data.CashMovementType
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.Expense
import com.rayansgrocery.app.data.ExpenseMethod
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.PaymentMethod
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.ui.components.AppDropdown
import com.rayansgrocery.app.ui.components.MetricCard
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.components.ReasonDeleteDialog
import com.rayansgrocery.app.ui.components.StatusTag
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandGreenLight
import com.rayansgrocery.app.ui.theme.BrandLavender
import com.rayansgrocery.app.ui.theme.BrandPeach
import com.rayansgrocery.app.ui.theme.TextMuted
import java.util.Locale
import kotlin.math.abs

@Composable
fun CashbookScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    var cbDate by remember { mutableStateOf(DateUtils.todayYmd()) }
    val closing = remember(cbDate, refreshTick) { repo.getCashClosing(cbDate) }
    val suggestedOpening = remember(cbDate, refreshTick) {
        closing?.openingCash ?: repo.suggestedOpeningCash(cbDate)
    }

    var openingStr by remember(cbDate, closing) {
        mutableStateOf(String.format(Locale.US, "%.2f", suggestedOpening))
    }
    var countedStr by remember(cbDate, closing) {
        mutableStateOf(closing?.let { String.format(Locale.US, "%.2f", it.countedCash) } ?: "")
    }
    var closeNote by remember(cbDate, closing) { mutableStateOf(closing?.note ?: "") }

    val openingVal = openingStr.toDoubleOrNull() ?: suggestedOpening
    val live = remember(cbDate, openingVal, refreshTick) { repo.getCashDaySummary(cbDate, openingVal) }
    val movements = remember(cbDate, refreshTick) { repo.getCashMovements(cbDate) }
    val byStaff = remember(cbDate, refreshTick) { repo.getSalesByStaff(cbDate) }
    val history = remember(refreshTick) { repo.getCashClosingHistory() }

    val changedSinceClose = closing != null && abs(live.expectedCash - closing.expectedCash) > 0.005
    val canClose = closing == null || actor.role == Role.ADMIN

    // Cash in/out state
    var movType by remember { mutableStateOf(CashMovementType.OWNER_DRAWING) }
    var movAmount by remember { mutableStateOf("") }
    var movReason by remember { mutableStateOf("") }
    var deletingMovement by remember { mutableStateOf<CashMovement?>(null) }
    var showReopenDialog by remember { mutableStateOf(false) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Daily Cash Closing", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        OutlinedTextField(
            value = cbDate,
            onValueChange = { if (it.length <= 10) cbDate = it },
            label = { Text("Business day (YYYY-MM-DD)") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth()
        )

        if (changedSinceClose) {
            Surface(
                color = Color(0xFFFEF3C7),
                shape = RoundedCornerShape(12.dp),
                border = BorderStroke(1.dp, BrandPeach),
                modifier = Modifier.fillMaxWidth()
            ) {
                Text(
                    "⚠ Transactions occurred after this day was closed. Expected cash is now ${DateUtils.money(live.expectedCash, sym)} (closed at ${DateUtils.money(closing!!.expectedCash, sym)}).",
                    color = Color(0xFF92400E),
                    fontSize = 13.sp,
                    modifier = Modifier.padding(12.dp)
                )
            }
        }

        PanelCard(
            title = DateUtils.formatYmdFriendly(cbDate),
            subtitle = "Cash drawer only (bKash/Nagad/Bank do not enter drawer)",
            trailing = { if (closing != null) StatusTag("CLOSED") }
        ) {
            val lines = listOf(
                Triple("Opening cash in drawer", live.openingCash, ""),
                Triple("Cash sales (at checkout)", live.cashSales, "+"),
                Triple("Cash due collections", live.dueCollections, "+"),
                Triple("Cash refunds from suppliers", live.supplierRefunds, "+"),
                Triple("Other cash in", live.otherCashIn, "+"),
                Triple("Cash expenses", live.expenses, "−"),
                Triple("Cash paid to suppliers", live.supplierPayments, "−"),
                Triple("Cash refunds to customers", live.salesRefunds, "−"),
                Triple("Other cash out (drawings/bank)", live.otherCashOut, "−")
            )
            Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
                lines.forEach { (label, v, sign) ->
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                        Text("${if (sign.isNotEmpty()) "$sign " else ""}$label", fontSize = 13.sp)
                        Text(DateUtils.money(v, sym), fontWeight = FontWeight.Medium, fontSize = 13.sp)
                    }
                }
                HorizontalDivider(color = BrandBorder, modifier = Modifier.padding(vertical = 4.dp))
                Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                    Text("Expected cash in drawer", fontWeight = FontWeight.Bold, fontSize = 15.sp)
                    Text(DateUtils.money(live.expectedCash, sym), fontWeight = FontWeight.Bold, fontSize = 16.sp, color = BrandGreen)
                }
            }

            if (canClose) {
                Spacer(Modifier.height(12.dp))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(openingStr, { openingStr = it }, label = { Text("Opening ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                    OutlinedTextField(countedStr, { countedStr = it }, label = { Text("Counted ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                }
                val countedVal = countedStr.toDoubleOrNull()
                if (countedVal != null) {
                    val variance = countedVal - live.expectedCash
                    val statusText = when {
                        abs(variance) < 0.005 -> "Cash matches exactly."
                        variance > 0 -> "Drawer is OVER by ${DateUtils.money(variance, sym)}"
                        else -> "Drawer is SHORT by ${DateUtils.money(-variance, sym)}"
                    }
                    Spacer(Modifier.height(6.dp))
                    Surface(color = BrandGreenLight, shape = RoundedCornerShape(8.dp), modifier = Modifier.fillMaxWidth()) {
                        Text(statusText, modifier = Modifier.padding(10.dp), fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                    }
                }
                Spacer(Modifier.height(8.dp))
                OutlinedTextField(closeNote, { closeNote = it }, label = { Text("Note (explain any variance)") }, singleLine = true, modifier = Modifier.fillMaxWidth())
                Spacer(Modifier.height(10.dp))
                Button(
                    onClick = {
                        val cVal = countedStr.toDoubleOrNull() ?: -1.0
                        when (val res = repo.saveCashClose(actor, cbDate, openingVal, cVal, closeNote)) {
                            is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    modifier = Modifier.fillMaxWidth()
                ) { Text(if (closing != null) "Re-close This Day →" else "Close This Day →") }
            }

            if (closing != null && actor.role == Role.ADMIN) {
                Spacer(Modifier.height(6.dp))
                OutlinedButton(
                    onClick = { showReopenDialog = true },
                    colors = ButtonDefaults.outlinedButtonColors(contentColor = BrandDanger),
                    modifier = Modifier.fillMaxWidth()
                ) { Text("Delete Closing (Reopen Day)") }
            }
        }

        PanelCard(title = "Cash In / Cash Out", subtitle = "Owner drawings, bank deposits, or change float") {
            AppDropdown(
                label = "Type",
                items = CashMovementType.entries,
                selectedItem = movType,
                itemLabel = { "${if (it.direction == "in") "＋" else "−"} ${it.label}" },
                onSelect = { movType = it }
            )
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(movAmount, { movAmount = it }, label = { Text("Amount ($sym)") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(movReason, { movReason = it }, label = { Text("Reason *") }, singleLine = true, modifier = Modifier.weight(1.4f))
            }
            Spacer(Modifier.height(8.dp))
            OutlinedButton(
                onClick = {
                    val amt = movAmount.toDoubleOrNull() ?: 0.0
                    when (val res = repo.saveCashMovement(actor, cbDate, movType, amt, movReason)) {
                        is RepoResult.Ok -> { movAmount = ""; movReason = ""; onFeedback(res.message, false); onChanged() }
                        is RepoResult.Err -> onFeedback(res.message, true)
                    }
                },
                modifier = Modifier.fillMaxWidth()
            ) { Text("Save Cash Entry") }

            if (movements.isNotEmpty()) {
                Spacer(Modifier.height(8.dp))
                movements.forEach { m ->
                    val label = CashMovementType.fromDb(m.movementType).label
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                        Column(Modifier.weight(1f)) {
                            Text("${if (m.direction == "in") "＋" else "−"} $label · ${DateUtils.money(m.amount, sym)}", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                            Text("${m.reason} · ${m.username}", fontSize = 11.sp, color = TextMuted)
                        }
                        if (actor.role == Role.ADMIN) {
                            IconButton(onClick = { deletingMovement = m }) {
                                Icon(Icons.Default.Delete, contentDescription = "Delete", tint = BrandDanger)
                            }
                        }
                    }
                    HorizontalDivider(color = BrandBorder)
                }
            }
        }

        val nonCash = live.receiptsByMethod.filterKeys { it != "cash" }
        if (nonCash.isNotEmpty()) {
            PanelCard(title = "Non-Cash Received (${cbDate})") {
                nonCash.forEach { (method, amt) ->
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                        Text(PaymentMethod.fromDb(method).label)
                        Text(DateUtils.money(amt, sym), fontWeight = FontWeight.Bold)
                    }
                }
            }
        }

        if (byStaff.isNotEmpty()) {
            PanelCard(title = "Sales by Staff Member") {
                byStaff.forEach { st ->
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                        Column(Modifier.weight(1f)) {
                            Text("${st.username} · ${st.invoices} invoice(s)", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                            Text("Cash ${DateUtils.money(st.cash, sym)} · Non-cash ${DateUtils.money(st.nonCash, sym)} · Due ${DateUtils.money(st.due, sym)}", fontSize = 11.sp, color = TextMuted)
                        }
                        Text(DateUtils.money(st.total, sym), fontWeight = FontWeight.Bold)
                    }
                    HorizontalDivider(color = BrandBorder)
                }
            }
        }

        if (history.isNotEmpty()) {
            PanelCard(title = "Closing History") {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    history.forEach { h ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                            Column(Modifier.weight(1f)) {
                                Text(h.closingDate, fontWeight = FontWeight.Bold, fontSize = 13.sp)
                                Text("Exp ${DateUtils.money(h.expectedCash, sym)} · Counted ${DateUtils.money(h.countedCash, sym)} · By ${h.closedBy}", fontSize = 11.sp, color = TextMuted)
                            }
                            Text(
                                when {
                                    abs(h.variance) < 0.005 -> "Exact"
                                    h.variance > 0 -> "Over ${DateUtils.money(h.variance, sym)}"
                                    else -> "Short ${DateUtils.money(-h.variance, sym)}"
                                },
                                fontWeight = FontWeight.Bold,
                                color = if (h.variance < -0.005) BrandDanger else BrandGreen,
                                fontSize = 12.sp
                            )
                        }
                        HorizontalDivider(color = BrandBorder)
                    }
                }
            }
        }
    }

    if (deletingMovement != null) {
        val m = deletingMovement!!
        ReasonDeleteDialog(
            title = "Delete Cash Entry",
            message = "Delete ${DateUtils.money(m.amount, sym)} (${m.reason})?",
            onDismiss = { deletingMovement = null },
            onConfirm = { reason ->
                when (val res = repo.deleteCashMovement(actor, m.id, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingMovement = null
            }
        )
    }

    if (showReopenDialog) {
        ReasonDeleteDialog(
            title = "Reopen $cbDate?",
            message = "Delete the cash closing for $cbDate so it can be closed fresh.",
            confirmLabel = "Reopen Day",
            onDismiss = { showReopenDialog = false },
            onConfirm = { reason ->
                when (val res = repo.deleteCashClosing(actor, cbDate, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                showReopenDialog = false
            }
        )
    }
}

@Composable
fun ExpensesScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onFeedback: (String, Boolean) -> Unit,
    onChanged: () -> Unit
) {
    val sym = settings.currencySymbol
    val (todayExp, monthExp, breakdown) = remember(refreshTick) { repo.getExpenseSummary() }
    val expenses = remember(refreshTick) { repo.getExpenses() }
    val canManage = Permissions.canAction(actor.role, "delete_expense")

    var editingId by remember { mutableStateOf<Long?>(null) }
    var category by remember { mutableStateOf(AppConstants.EXPENSE_CATEGORIES.last()) }
    var description by remember { mutableStateOf("") }
    var amountStr by remember { mutableStateOf("") }
    var method by remember { mutableStateOf(ExpenseMethod.CASH) }
    var dateStr by remember { mutableStateOf(DateUtils.todayYmd()) }
    var note by remember { mutableStateOf("") }
    var deletingExpense by remember { mutableStateOf<Expense?>(null) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Expense Management", style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.Bold)

        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard("Today", DateUtils.money(todayExp, sym), "Recorded today", BrandPeach, Modifier.weight(1f))
            MetricCard("This Month", DateUtils.money(monthExp, sym), "Current month", BrandLavender, Modifier.weight(1f))
        }

        PanelCard(title = if (editingId != null) "Edit Expense #$editingId" else "Record Expense") {
            AppDropdown("Category *", AppConstants.EXPENSE_CATEGORIES, category, { it }, { category = it })
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(description, { description = it }, label = { Text("Description *") }, placeholder = { Text("e.g. Shop rent") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(8.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                OutlinedTextField(amountStr, { amountStr = it }, label = { Text("Amount ($sym) *") }, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), singleLine = true, modifier = Modifier.weight(1f))
                OutlinedTextField(dateStr, { dateStr = it }, label = { Text("Date") }, singleLine = true, modifier = Modifier.weight(1f))
            }
            Spacer(Modifier.height(8.dp))
            AppDropdown("Paid with", ExpenseMethod.entries, method, { it.label }, { method = it })
            Spacer(Modifier.height(8.dp))
            OutlinedTextField(note, { note = it }, label = { Text("Note") }, singleLine = true, modifier = Modifier.fillMaxWidth())
            Spacer(Modifier.height(10.dp))
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                if (editingId != null) {
                    OutlinedButton(onClick = {
                        editingId = null; description = ""; amountStr = ""; note = ""; dateStr = DateUtils.todayYmd()
                    }, modifier = Modifier.weight(1f)) { Text("Cancel") }
                }
                Button(
                    onClick = {
                        val amt = amountStr.toDoubleOrNull() ?: 0.0
                        when (val res = repo.saveOrUpdateExpense(actor, editingId, category, description, amt, method, dateStr, note)) {
                            is RepoResult.Ok -> {
                                editingId = null; description = ""; amountStr = ""; note = ""; dateStr = DateUtils.todayYmd()
                                onFeedback(res.message, false); onChanged()
                            }
                            is RepoResult.Err -> onFeedback(res.message, true)
                        }
                    },
                    modifier = Modifier.weight(1f)
                ) { Text(if (editingId != null) "Save Changes" else "Save Expense →") }
            }
        }

        if (breakdown.isNotEmpty()) {
            PanelCard(title = "This Month by Category") {
                breakdown.forEach { (cat, amt) ->
                    Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween) {
                        Text(cat)
                        Text(DateUtils.money(amt, sym), fontWeight = FontWeight.Bold)
                    }
                }
            }
        }

        PanelCard(title = "Expense History") {
            if (expenses.isEmpty()) {
                Text("No expenses recorded yet.", color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    expenses.forEach { e ->
                        Row(Modifier.fillMaxWidth(), Arrangement.SpaceBetween, Alignment.CenterVertically) {
                            Column(Modifier.weight(1f)) {
                                Text("${e.description} · ${DateUtils.money(e.amount, sym)}", fontWeight = FontWeight.SemiBold, fontSize = 13.sp)
                                Text("${e.expenseDate} · ${e.category} · ${ExpenseMethod.fromDb(e.paymentMethod).label}", fontSize = 11.sp, color = TextMuted)
                            }
                            if (canManage) {
                                IconButton(onClick = {
                                    editingId = e.id
                                    category = e.category
                                    description = e.description
                                    amountStr = e.amount.toString()
                                    method = ExpenseMethod.fromDb(e.paymentMethod)
                                    dateStr = e.expenseDate
                                    note = e.note
                                }) { Icon(Icons.Default.Edit, contentDescription = "Edit") }
                                IconButton(onClick = { deletingExpense = e }) {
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

    if (deletingExpense != null) {
        val e = deletingExpense!!
        ReasonDeleteDialog(
            title = "Delete Expense",
            message = "Delete \"${e.description}\" (${DateUtils.money(e.amount, sym)})? A copy is kept in Deleted Records.",
            onDismiss = { deletingExpense = null },
            onConfirm = { reason ->
                when (val res = repo.deleteExpense(actor, e.id, reason)) {
                    is RepoResult.Ok -> { onFeedback(res.message, false); onChanged() }
                    is RepoResult.Err -> onFeedback(res.message, true)
                }
                deletingExpense = null
            }
        )
    }
}
