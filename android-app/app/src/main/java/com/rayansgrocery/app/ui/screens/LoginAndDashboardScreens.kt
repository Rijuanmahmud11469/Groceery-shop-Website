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
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.AddShoppingCart
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.Payments
import androidx.compose.material.icons.filled.ReceiptLong
import androidx.compose.material.icons.filled.Warning
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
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
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.AppConstants
import com.rayansgrocery.app.data.AppPage
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.I18n
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.RepoResult
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.data.ShopSettings
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.ui.components.MetricCard
import com.rayansgrocery.app.ui.components.PanelCard
import com.rayansgrocery.app.ui.theme.BrandBorder
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandGreenLight
import com.rayansgrocery.app.ui.theme.BrandLavender
import com.rayansgrocery.app.ui.theme.BrandMint
import com.rayansgrocery.app.ui.theme.BrandPeach
import com.rayansgrocery.app.ui.theme.BrandSky
import com.rayansgrocery.app.ui.theme.TextMuted

@Composable
fun LoginScreen(
    repo: GroceryRepository,
    settings: ShopSettings,
    onLoginSuccess: (UserAccount) -> Unit
) {
    var username by remember { mutableStateOf("") }
    var password by remember { mutableStateOf("") }
    var errorMsg by remember { mutableStateOf<String?>(null) }
    var lang by remember(settings.language) { mutableStateOf(settings.language) }
    val showDefaultHint = remember { repo.showDefaultAdminHint() }
    val t = { k: String -> I18n.t(lang, k) }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .verticalScroll(rememberScrollState())
            .padding(20.dp),
        contentAlignment = Alignment.Center
    ) {
        Card(
            modifier = Modifier.fillMaxWidth(),
            shape = RoundedCornerShape(20.dp),
            colors = CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.surface),
            border = BorderStroke(1.dp, BrandBorder)
        ) {
            Column(
                modifier = Modifier.padding(24.dp),
                verticalArrangement = Arrangement.spacedBy(12.dp)
            ) {
                Row(
                    modifier = Modifier.fillMaxWidth(),
                    horizontalArrangement = Arrangement.SpaceBetween,
                    verticalAlignment = Alignment.CenterVertically
                ) {
                    Box(
                        modifier = Modifier
                            .size(44.dp)
                            .background(BrandGreen, RoundedCornerShape(12.dp)),
                        contentAlignment = Alignment.Center
                    ) {
                        Text("R", color = Color.White, fontWeight = FontWeight.Bold, fontSize = 22.sp)
                    }
                    Row(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                        TextButton(onClick = { lang = "en" }) {
                            Text("English", fontWeight = if (lang == "en") FontWeight.Bold else FontWeight.Normal)
                        }
                        TextButton(onClick = { lang = "bn" }) {
                            Text("বাংলা", fontWeight = if (lang == "bn") FontWeight.Bold else FontWeight.Normal)
                        }
                    }
                }

                Text("GROCERY MANAGEMENT", fontSize = 11.sp, fontWeight = FontWeight.SemiBold, color = BrandGreen)
                Text(settings.shopName, style = MaterialTheme.typography.headlineSmall, fontWeight = FontWeight.Bold)
                if (settings.tagline.isNotBlank()) {
                    Text(settings.tagline, style = MaterialTheme.typography.bodyMedium, color = TextMuted)
                }

                HorizontalDivider(color = BrandBorder)
                Text(t("login_title"), style = MaterialTheme.typography.titleMedium, fontWeight = FontWeight.SemiBold)
                Text(t("login_hint"), style = MaterialTheme.typography.bodySmall, color = TextMuted)

                if (errorMsg != null) {
                    Surface(
                        color = Color(0xFFFEE2E2),
                        shape = RoundedCornerShape(10.dp),
                        modifier = Modifier.fillMaxWidth()
                    ) {
                        Text(errorMsg!!, color = Color(0xFF991B1B), modifier = Modifier.padding(12.dp), fontSize = 13.sp)
                    }
                }

                OutlinedTextField(
                    value = username,
                    onValueChange = { username = it },
                    label = { Text(t("username")) },
                    placeholder = { Text("admin") },
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth()
                )
                OutlinedTextField(
                    value = password,
                    onValueChange = { password = it },
                    label = { Text(t("password")) },
                    visualTransformation = PasswordVisualTransformation(),
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth()
                )

                Button(
                    onClick = {
                        when (val res = repo.login(username, password)) {
                            is RepoResult.Ok -> {
                                errorMsg = null
                                onLoginSuccess(res.data)
                            }
                            is RepoResult.Err -> errorMsg = res.message
                        }
                    },
                    modifier = Modifier.fillMaxWidth().height(48.dp)
                ) {
                    Text("${t("sign_in")} →", fontWeight = FontWeight.SemiBold)
                }

                if (showDefaultHint) {
                    Surface(color = BrandGreenLight, shape = RoundedCornerShape(10.dp), modifier = Modifier.fillMaxWidth()) {
                        Column(modifier = Modifier.padding(12.dp)) {
                            Text(
                                "First login: admin / ${AppConstants.DEFAULT_ADMIN_PASSWORD}",
                                fontWeight = FontWeight.SemiBold,
                                color = BrandGreen,
                                fontSize = 13.sp
                            )
                            Text(
                                "You will be asked to choose a new password straight away.",
                                fontSize = 12.sp,
                                color = TextMuted
                            )
                        }
                    }
                }
            }
        }
    }
}

@Composable
fun DashboardScreen(
    repo: GroceryRepository,
    actor: UserAccount,
    settings: ShopSettings,
    refreshTick: Int,
    onNavigate: (AppPage) -> Unit
) {
    val overview = remember(refreshTick, actor.id) { repo.getDashboardOverview(actor) }
    val sym = settings.currencySymbol
    val t = { k: String -> I18n.t(settings.language, k) }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .verticalScroll(rememberScrollState())
            .padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text(DateUtils.dayNameUpper(), fontSize = 11.sp, fontWeight = FontWeight.SemiBold, color = BrandGreen)
        Text(
            "${t("welcome")}, ${settings.ownerName.ifBlank { actor.username }}",
            style = MaterialTheme.typography.headlineSmall,
            fontWeight = FontWeight.Bold
        )

        // Hero Banner
        Card(
            shape = RoundedCornerShape(18.dp),
            colors = CardDefaults.cardColors(containerColor = BrandGreen)
        ) {
            Column(modifier = Modifier.fillMaxWidth().padding(18.dp)) {
                Text("YOUR BUSINESS, IN ONE PLACE", fontSize = 11.sp, color = Color(0xFFA7F3D0), fontWeight = FontWeight.SemiBold)
                Spacer(Modifier.height(4.dp))
                Text(settings.shopName, fontSize = 22.sp, fontWeight = FontWeight.Bold, color = Color.White)
                if (settings.tagline.isNotBlank()) {
                    Text(settings.tagline, fontSize = 14.sp, color = Color(0xFFD1FAE5))
                }
                Spacer(Modifier.height(10.dp))
                Surface(color = Color.White.copy(alpha = 0.16f), shape = RoundedCornerShape(20.dp)) {
                    Text(
                        "✦ ${t("local_badge")} · v${AppConstants.APP_VERSION}",
                        color = Color.White,
                        fontSize = 12.sp,
                        modifier = Modifier.padding(horizontal = 12.dp, vertical = 5.dp)
                    )
                }
            }
        }

        if (overview.backupNotice != null) {
            Surface(
                color = Color(0xFFFEF3C7),
                shape = RoundedCornerShape(12.dp),
                border = BorderStroke(1.dp, Color(0xFFF59E0B)),
                modifier = Modifier
                    .fillMaxWidth()
                    .clickable { onNavigate(AppPage.BACKUPS) }
            ) {
                Row(modifier = Modifier.padding(12.dp), verticalAlignment = Alignment.CenterVertically) {
                    Icon(Icons.Default.Warning, contentDescription = null, tint = Color(0xFFB45309))
                    Spacer(Modifier.width(10.dp))
                    Column(modifier = Modifier.weight(1f)) {
                        Text(overview.backupNotice, fontSize = 13.sp, color = Color(0xFF78350F))
                        Text("Tap to Backup now →", fontSize = 12.sp, fontWeight = FontWeight.Bold, color = Color(0xFF92400E))
                    }
                }
            }
        }

        // KPI Grid (2x2)
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            MetricCard(
                title = t("today_sales"),
                value = DateUtils.money(overview.todaySales, sym),
                subtitle = "Completed today",
                accentColor = BrandMint,
                modifier = Modifier.weight(1f)
            )
            if (actor.role == Role.ADMIN) {
                MetricCard(
                    title = t("today_profit"),
                    value = DateUtils.money(overview.todayProfit, sym),
                    subtitle = "Est. net operating",
                    accentColor = BrandLavender,
                    modifier = Modifier.weight(1f)
                )
            } else {
                MetricCard(
                    title = t("stock_items"),
                    value = overview.stockItems.toString(),
                    subtitle = "Active products",
                    accentColor = BrandPeach,
                    modifier = Modifier.weight(1f)
                )
            }
        }

        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            if (actor.role == Role.ADMIN) {
                MetricCard(
                    title = t("stock_items"),
                    value = overview.stockItems.toString(),
                    subtitle = "Active products",
                    accentColor = BrandPeach,
                    modifier = Modifier.weight(1f)
                )
            }
            MetricCard(
                title = t("customer_due"),
                value = DateUtils.money(overview.customerDue, sym),
                subtitle = "Total receivables",
                accentColor = BrandSky,
                modifier = Modifier.weight(1f)
            )
        }

        // Quick Actions
        PanelCard(title = t("quick_actions"), subtitle = "Shortcuts to your everyday work") {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    if (Permissions.canPage(actor.role, AppPage.SALES)) {
                        QuickActionTile(t("new_sale"), "POS billing", Icons.Default.AddShoppingCart, BrandMint, Modifier.weight(1f)) {
                            onNavigate(AppPage.SALES)
                        }
                    }
                    QuickActionTile(t("add_product"), "Manage stock", Icons.Default.Inventory2, BrandPeach, Modifier.weight(1f)) {
                        onNavigate(AppPage.PRODUCTS)
                    }
                }
                Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    if (Permissions.canPage(actor.role, AppPage.PURCHASES)) {
                        QuickActionTile(t("add_purchase"), "Suppliers", Icons.Default.ReceiptLong, BrandSky, Modifier.weight(1f)) {
                            onNavigate(AppPage.PURCHASES)
                        }
                    }
                    if (Permissions.canPage(actor.role, AppPage.EXPENSES)) {
                        QuickActionTile(t("record_expense"), "Daily costs", Icons.Default.Payments, BrandLavender, Modifier.weight(1f)) {
                            onNavigate(AppPage.EXPENSES)
                        }
                    }
                }
            }
        }

        // Recent Activity
        PanelCard(title = t("recent_activity"), subtitle = "Latest updates") {
            if (overview.recentActivities.isEmpty()) {
                Text(t("no_activity"), color = TextMuted)
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    overview.recentActivities.forEach { a ->
                        Row(verticalAlignment = Alignment.Top) {
                            Box(
                                modifier = Modifier
                                    .padding(top = 6.dp)
                                    .size(8.dp)
                                    .background(BrandGreen, CircleShape)
                            )
                            Spacer(Modifier.width(10.dp))
                            Column {
                                Text(a.event, fontSize = 13.sp, fontWeight = FontWeight.Medium)
                                Text(
                                    "${DateUtils.formatUtcToDhaka(a.createdAt)}${if (a.username.isNotBlank()) " · ${a.username}" else ""}",
                                    fontSize = 11.sp,
                                    color = TextMuted
                                )
                            }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun QuickActionTile(
    title: String,
    subtitle: String,
    icon: ImageVector,
    tint: Color,
    modifier: Modifier = Modifier,
    onClick: () -> Unit
) {
    OutlinedButton(
        onClick = onClick,
        shape = RoundedCornerShape(12.dp),
        border = BorderStroke(1.dp, BrandBorder),
        modifier = modifier
    ) {
        Row(
            modifier = Modifier.fillMaxWidth().padding(vertical = 6.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            Box(
                modifier = Modifier.size(32.dp).background(tint.copy(alpha = 0.14f), RoundedCornerShape(8.dp)),
                contentAlignment = Alignment.Center
            ) {
                Icon(icon, contentDescription = null, tint = tint, modifier = Modifier.size(18.dp))
            }
            Spacer(Modifier.width(8.dp))
            Column {
                Text(title, fontSize = 13.sp, fontWeight = FontWeight.SemiBold, color = MaterialTheme.colorScheme.onSurface)
                Text(subtitle, fontSize = 11.sp, color = TextMuted)
            }
        }
    }
}
