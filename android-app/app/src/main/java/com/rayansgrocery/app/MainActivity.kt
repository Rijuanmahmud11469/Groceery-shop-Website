package com.rayansgrocery.app

import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ExitToApp
import androidx.compose.material.icons.filled.AccountBalanceWallet
import androidx.compose.material.icons.filled.AccountCircle
import androidx.compose.material.icons.filled.Analytics
import androidx.compose.material.icons.filled.Assessment
import androidx.compose.material.icons.filled.AssignmentReturn
import androidx.compose.material.icons.filled.Backup
import androidx.compose.material.icons.filled.Dashboard
import androidx.compose.material.icons.filled.DeleteSweep
import androidx.compose.material.icons.filled.HealthAndSafety
import androidx.compose.material.icons.filled.Inventory
import androidx.compose.material.icons.filled.Inventory2
import androidx.compose.material.icons.filled.LocalOffer
import androidx.compose.material.icons.filled.Menu
import androidx.compose.material.icons.filled.People
import androidx.compose.material.icons.filled.PointOfSale
import androidx.compose.material.icons.filled.QrCode2
import androidx.compose.material.icons.filled.Receipt
import androidx.compose.material.icons.filled.Settings
import androidx.compose.material.icons.filled.ShoppingBag
import androidx.compose.material.icons.filled.SupervisorAccount
import androidx.compose.material3.DrawerValue
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalDrawerSheet
import androidx.compose.material3.ModalNavigationDrawer
import androidx.compose.material3.NavigationDrawerItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Snackbar
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.TopAppBarDefaults
import androidx.compose.material3.rememberDrawerState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.rayansgrocery.app.data.AppConstants
import com.rayansgrocery.app.data.AppPage
import com.rayansgrocery.app.data.GroceryRepository
import com.rayansgrocery.app.data.I18n
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.UserAccount
import com.rayansgrocery.app.ui.screens.AccountScreen
import com.rayansgrocery.app.ui.screens.AnalyticsScreen
import com.rayansgrocery.app.ui.screens.BackupsScreen
import com.rayansgrocery.app.ui.screens.BarcodeScreen
import com.rayansgrocery.app.ui.screens.CashbookScreen
import com.rayansgrocery.app.ui.screens.CustomersScreen
import com.rayansgrocery.app.ui.screens.DashboardScreen
import com.rayansgrocery.app.ui.screens.DeletedRecordsScreen
import com.rayansgrocery.app.ui.screens.ExpensesScreen
import com.rayansgrocery.app.ui.screens.HealthScreen
import com.rayansgrocery.app.ui.screens.InventoryScreen
import com.rayansgrocery.app.ui.screens.InvoiceScreen
import com.rayansgrocery.app.ui.screens.LoginScreen
import com.rayansgrocery.app.ui.screens.PosScreen
import com.rayansgrocery.app.ui.screens.PricingScreen
import com.rayansgrocery.app.ui.screens.ProductsScreen
import com.rayansgrocery.app.ui.screens.PurchasesScreen
import com.rayansgrocery.app.ui.screens.ReportsScreen
import com.rayansgrocery.app.ui.screens.ReturnsScreen
import com.rayansgrocery.app.ui.screens.SettingsScreen
import com.rayansgrocery.app.ui.screens.StaffScreen
import com.rayansgrocery.app.ui.theme.BrandDanger
import com.rayansgrocery.app.ui.theme.BrandGreen
import com.rayansgrocery.app.ui.theme.BrandGreenLight
import com.rayansgrocery.app.ui.theme.RayansGroceryTheme
import com.rayansgrocery.app.ui.theme.TextMuted
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

class MainActivity : ComponentActivity() {
    private lateinit var repo: GroceryRepository

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        repo = GroceryRepository(this)
        setContent {
            RayansGroceryTheme {
                RayansGroceryApp(repo)
            }
        }
    }
}

private data class NavEntry(val page: AppPage, val labelKey: String, val icon: ImageVector)

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun RayansGroceryApp(repo: GroceryRepository) {
    var currentUser by remember { mutableStateOf<UserAccount?>(null) }
    var currentPage by remember { mutableStateOf(AppPage.DASHBOARD) }
    var activeInvoiceId by remember { mutableLongStateOf(0L) }
    var refreshTick by remember { mutableIntStateOf(0) }
    var lastInteractionMs by remember { mutableLongStateOf(System.currentTimeMillis()) }
    var lastSnackbarIsError by remember { mutableStateOf(false) }

    val settings = remember(refreshTick) { repo.getSettings() }
    val snackbarHostState = remember { SnackbarHostState() }
    val scope = rememberCoroutineScope()
    val drawerState = rememberDrawerState(DrawerValue.Closed)

    fun notify(msg: String, isError: Boolean) {
        lastSnackbarIsError = isError
        scope.launch {
            snackbarHostState.currentSnackbarData?.dismiss()
            snackbarHostState.showSnackbar(msg)
        }
    }

    fun navigateTo(page: AppPage) {
        val user = currentUser ?: return
        val fresh = repo.refreshUser(user.id)
        if (fresh == null || !fresh.active) {
            currentUser = null
            notify("Your account is no longer active.", true)
            return
        }
        currentUser = fresh
        if (fresh.mustChangePassword && page != AppPage.ACCOUNT) {
            currentPage = AppPage.ACCOUNT
            notify("Please choose a new password before continuing.", true)
            return
        }
        if (!Permissions.canPage(fresh.role, page)) {
            repo.logEvent(fresh, "Access refused: page ${page.route}")
            currentPage = AppPage.DASHBOARD
            notify("Your role (${fresh.role.label}) cannot open that page.", true)
            return
        }
        currentPage = page
        refreshTick++
    }

    // 30-minute idle timeout check
    LaunchedEffect(currentUser) {
        while (currentUser != null) {
            delay(30_000L)
            if (System.currentTimeMillis() - lastInteractionMs > AppConstants.SESSION_IDLE_MS) {
                currentUser?.let { repo.logEvent(it, "Signed out (idle timeout)") }
                currentUser = null
                notify("Signed out after 30 minutes without activity.", true)
            }
        }
    }

    val navItems = remember {
        listOf(
            NavEntry(AppPage.DASHBOARD, "dashboard", Icons.Default.Dashboard),
            NavEntry(AppPage.SALES, "sales", Icons.Default.PointOfSale),
            NavEntry(AppPage.CUSTOMERS, "customers", Icons.Default.People),
            NavEntry(AppPage.CASHBOOK, "cashbook", Icons.Default.AccountBalanceWallet),
            NavEntry(AppPage.PRODUCTS, "products", Icons.Default.Inventory2),
            NavEntry(AppPage.INVENTORY, "inventory", Icons.Default.Inventory),
            NavEntry(AppPage.PURCHASES, "purchases", Icons.Default.ShoppingBag),
            NavEntry(AppPage.RETURNS, "returns", Icons.Default.AssignmentReturn),
            NavEntry(AppPage.EXPENSES, "expenses", Icons.Default.Receipt),
            NavEntry(AppPage.BARCODE, "barcode", Icons.Default.QrCode2),
            NavEntry(AppPage.PRICING, "pricing", Icons.Default.LocalOffer),
            NavEntry(AppPage.REPORTS, "reports", Icons.Default.Assessment),
            NavEntry(AppPage.ANALYTICS, "analytics", Icons.Default.Analytics),
            NavEntry(AppPage.STAFF, "staff", Icons.Default.SupervisorAccount),
            NavEntry(AppPage.BACKUPS, "backups", Icons.Default.Backup),
            NavEntry(AppPage.DELETED, "deleted", Icons.Default.DeleteSweep),
            NavEntry(AppPage.HEALTH, "health", Icons.Default.HealthAndSafety),
            NavEntry(AppPage.SETTINGS, "settings", Icons.Default.Settings),
            NavEntry(AppPage.ACCOUNT, "account", Icons.Default.AccountCircle)
        )
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .pointerInput(Unit) {
                awaitPointerEventScope {
                    while (true) {
                        awaitPointerEvent(PointerEventPass.Initial)
                        lastInteractionMs = System.currentTimeMillis()
                    }
                }
            }
    ) {
        if (currentUser == null) {
            Scaffold(
                snackbarHost = {
                    SnackbarHost(snackbarHostState) { data ->
                        Snackbar(
                            snackbarData = data,
                            containerColor = if (lastSnackbarIsError) BrandDanger else BrandGreen,
                            contentColor = Color.White
                        )
                    }
                }
            ) { innerPadding ->
                Box(Modifier.padding(innerPadding)) {
                    LoginScreen(
                        repo = repo,
                        settings = settings,
                        onLoginSuccess = { loggedIn ->
                            currentUser = loggedIn
                            lastInteractionMs = System.currentTimeMillis()
                            currentPage = if (loggedIn.mustChangePassword) AppPage.ACCOUNT else AppPage.DASHBOARD
                            refreshTick++
                        }
                    )
                }
            }
        } else {
            val user = currentUser!!
            val t = { k: String -> I18n.t(settings.language, k) }

            ModalNavigationDrawer(
                drawerState = drawerState,
                drawerContent = {
                    ModalDrawerSheet(modifier = Modifier.width(290.dp)) {
                        Column(
                            modifier = Modifier
                                .fillMaxSize()
                                .verticalScroll(rememberScrollState())
                                .padding(12.dp)
                        ) {
                            Text(settings.shopName, fontWeight = FontWeight.Bold, fontSize = 18.sp, color = BrandGreen)
                            Text("${user.username} · ${user.role.label}", fontSize = 12.sp, color = TextMuted)
                            Spacer(Modifier.height(10.dp))
                            HorizontalDivider()
                            Spacer(Modifier.height(6.dp))

                            navItems.forEach { item ->
                                if (Permissions.canPage(user.role, item.page)) {
                                    NavigationDrawerItem(
                                        label = { Text(t(item.labelKey)) },
                                        selected = currentPage == item.page || (item.page == AppPage.SALES && currentPage == AppPage.INVOICE),
                                        icon = { Icon(item.icon, contentDescription = null) },
                                        onClick = {
                                            scope.launch { drawerState.close() }
                                            navigateTo(item.page)
                                        }
                                    )
                                }
                            }

                            HorizontalDivider(modifier = Modifier.padding(vertical = 8.dp))
                            NavigationDrawerItem(
                                label = { Text(t("logout")) },
                                selected = false,
                                icon = { Icon(Icons.AutoMirrored.Filled.ExitToApp, contentDescription = null) },
                                onClick = {
                                    scope.launch { drawerState.close() }
                                    repo.logEvent(user, "Signed out")
                                    currentUser = null
                                }
                            )
                        }
                    }
                }
            ) {
                Scaffold(
                    topBar = {
                        TopAppBar(
                            title = {
                                Column {
                                    Text(settings.shopName, fontSize = 16.sp, fontWeight = FontWeight.Bold)
                                    Text(
                                        "${user.username} (${user.role.label})",
                                        fontSize = 11.sp,
                                        color = TextMuted
                                    )
                                }
                            },
                            navigationIcon = {
                                IconButton(onClick = { scope.launch { drawerState.open() } }) {
                                    Icon(Icons.Default.Menu, contentDescription = "Menu")
                                }
                            },
                            actions = {
                                Surface(color = BrandGreenLight, shape = MaterialTheme.shapes.small) {
                                    TextButton(onClick = {
                                        repo.toggleLanguage(user)
                                        refreshTick++
                                    }) {
                                        Text(
                                            if (settings.language == "en") "বাংলা" else "English",
                                            color = BrandGreen,
                                            fontWeight = FontWeight.Bold,
                                            fontSize = 12.sp
                                        )
                                    }
                                }
                                Spacer(Modifier.width(8.dp))
                            },
                            colors = TopAppBarDefaults.topAppBarColors(
                                containerColor = MaterialTheme.colorScheme.surface
                            )
                        )
                    },
                    snackbarHost = {
                        SnackbarHost(snackbarHostState) { data ->
                            Snackbar(
                                snackbarData = data,
                                containerColor = if (lastSnackbarIsError) BrandDanger else BrandGreen,
                                contentColor = Color.White
                            )
                        }
                    }
                ) { innerPadding ->
                    Box(modifier = Modifier.padding(innerPadding).fillMaxSize()) {
                        when (currentPage) {
                            AppPage.DASHBOARD -> DashboardScreen(repo, user, settings, refreshTick) { navigateTo(it) }
                            AppPage.SALES -> PosScreen(
                                repo = repo, actor = user, settings = settings, refreshTick = refreshTick,
                                onOpenInvoice = { id -> activeInvoiceId = id; navigateTo(AppPage.INVOICE) },
                                onFeedback = ::notify, onChanged = { refreshTick++ }
                            )
                            AppPage.INVOICE -> InvoiceScreen(
                                repo = repo, actor = user, settings = settings, saleId = activeInvoiceId, refreshTick = refreshTick,
                                onBack = { navigateTo(AppPage.SALES) }, onFeedback = ::notify, onChanged = { refreshTick++ }
                            )
                            AppPage.CUSTOMERS -> CustomersScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.CASHBOOK -> CashbookScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.PRODUCTS -> ProductsScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.INVENTORY -> InventoryScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.PURCHASES -> PurchasesScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.RETURNS -> ReturnsScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.EXPENSES -> ExpensesScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.BARCODE -> BarcodeScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.PRICING -> PricingScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.REPORTS -> ReportsScreen(repo, user, settings, refreshTick)
                            AppPage.ANALYTICS -> AnalyticsScreen(repo, settings, refreshTick)
                            AppPage.STAFF -> StaffScreen(repo, user, refreshTick, ::notify) { refreshTick++ }
                            AppPage.BACKUPS -> BackupsScreen(
                                repo = repo, actor = user, refreshTick = refreshTick,
                                onFeedback = ::notify, onRestoredLogout = { currentUser = null }, onChanged = { refreshTick++ }
                            )
                            AppPage.DELETED -> DeletedRecordsScreen(repo, refreshTick)
                            AppPage.HEALTH -> HealthScreen(repo, user, settings, refreshTick, ::notify) { refreshTick++ }
                            AppPage.SETTINGS -> SettingsScreen(repo, user, settings, ::notify) { refreshTick++ }
                            AppPage.ACCOUNT -> AccountScreen(
                                repo = repo, actor = user,
                                onPasswordChanged = { updated ->
                                    currentUser = updated
                                    currentPage = AppPage.DASHBOARD
                                    refreshTick++
                                },
                                onFeedback = ::notify
                            )
                        }
                    }
                }
            }
        }
    }
}
