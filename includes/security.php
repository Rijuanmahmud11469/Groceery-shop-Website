<?php
/**
 * Rayan's Grocery — Phase 8 security layer.
 *
 * Everything that decides "who may do what" lives here so it can be audited in one place:
 *   - the role/permission matrix for every page and every action (default: deny),
 *   - session cookie hardening, idle and absolute timeouts,
 *   - login throttling,
 *   - the audit-log helper that records the acting user.
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const ROLES = ['admin', 'cashier', 'inventory'];
const ROLE_LABELS = ['admin' => 'Administrator', 'cashier' => 'Cashier', 'inventory' => 'Inventory'];
const SESSION_IDLE_SECONDS = 1800;      // sign out after 30 minutes without activity
const SESSION_MAX_SECONDS = 43200;      // and always after 12 hours
const LOGIN_MAX_FAILURES = 5;           // failed attempts per username ...
const LOGIN_LOCK_MINUTES = 15;          // ... within this window lock that username
const MIN_PASSWORD_LENGTH = 10;
const DEFAULT_ADMIN_PASSWORD = 'ChangeMe123!';

const ALL_ROLES = ['admin', 'cashier', 'inventory'];

/** Pages. Anything not listed is refused. */
const PAGE_PERMISSIONS = [
    'dashboard' => ALL_ROLES,
    'account'   => ALL_ROLES,
    'products'  => ALL_ROLES,
    'barcode'   => ALL_ROLES,
    'returns'   => ALL_ROLES,
    'sales'     => ['admin', 'cashier'],
    'invoice'   => ['admin', 'cashier'],
    'customers' => ['admin', 'cashier'],
    'expenses'  => ['admin', 'cashier'],
    'cashbook'  => ['admin', 'cashier'],
    'purchases' => ['admin', 'inventory'],
    'inventory' => ['admin', 'inventory'],
    'reports'   => ['admin'],
    'analytics' => ['admin'],
    'pricing'   => ['admin'],
    'backups'   => ['admin'],
    'staff'     => ['admin'],
    'settings'  => ['admin'],
    'health'    => ['admin'],
    'deleted'   => ['admin'],
    'reminders' => ['admin', 'cashier'],
    'loans'     => ['admin'],
    'automation'=> ['admin'],
    'import'    => ['admin'],
    'stockcount'=> ['admin', 'inventory'],
];

/** Actions (form submissions and downloads). Anything not listed is refused. */
const ACTION_PERMISSIONS = [
    'logout'                  => ALL_ROLES,
    'change_password'         => ALL_ROLES,
    // Counter work
    'checkout'                => ['admin', 'cashier'],
    'record_customer_payment' => ['admin', 'cashier'],
    'send_due_whatsapp'       => ['admin', 'cashier'],
    'save_expense'            => ['admin', 'cashier'],
    'save_cash_close'         => ['admin', 'cashier'],   // re-closing an already closed day: admin only (checked in handler)
    'save_cash_movement'      => ['admin', 'cashier'],
    'sales_return'            => ['admin', 'cashier'],
    // Stock work
    'save_product'            => ['admin', 'inventory'], // price fields: admin only (checked in handler)
    'save_category'           => ['admin', 'inventory'],
    'stock_adjustment'        => ['admin', 'inventory'],
    'save_supplier'           => ['admin', 'inventory'],
    'save_purchase'           => ['admin', 'inventory'],
    'purchase_return'         => ['admin', 'inventory'],
    'generate_barcodes'       => ['admin', 'inventory'],
    // Owner / administrator only
    'delete_product'          => ['admin'],
    'supplier_payment'        => ['admin'],
    'save_pricing'            => ['admin'],
    'export_report'           => ['admin'],
    'backup'                  => ['admin'],
    'manual_backup'           => ['admin'],
    'restore_backup'          => ['admin'],
    'restore'                 => ['admin'],
    'download_backup_file'    => ['admin'],
    'save_settings'           => ['admin'],
    'save_print_settings'     => ['admin'],
    'save_staff'              => ['admin'],
    'update_staff'            => ['admin'],
    'reset_staff_password'    => ['admin'],
    'fix_sale_balance'        => ['admin'],
    'update_expense'          => ['admin'],
    'delete_expense'          => ['admin'],
    // Phase 8.2 corrections: every delete undoes its effects and is archived in deleted_records
    'delete_sale'             => ['admin'],
    'edit_sale'               => ['admin'],
    'delete_customer_receipt' => ['admin'],
    'rename_customer'         => ['admin'],
    'delete_purchase'         => ['admin'],
    'edit_purchase'           => ['admin'],
    'delete_supplier_payment' => ['admin'],
    'update_supplier'         => ['admin'],
    'delete_supplier'         => ['admin'],
    'delete_sales_return'     => ['admin'],
    'delete_purchase_return'  => ['admin'],
    'delete_stock_adjustment' => ['admin'],
    'update_cash_movement'    => ['admin'],
    'delete_cash_movement'    => ['admin'],
    'delete_cash_closing'     => ['admin'],
    'update_category'         => ['admin'],
    'delete_category'         => ['admin'],
    'restore_product'         => ['admin'],
    // v9: loans, important dates, automation
    'save_reminder'           => ['admin', 'cashier'],   // editing someone else's reminder: admin only (checked in handler)
    'reminder_done'           => ['admin', 'cashier'],
    'delete_reminder'         => ['admin'],
    'save_loan'               => ['admin'],
    'record_loan_payment'     => ['admin'],
    'delete_loan_payment'     => ['admin'],
    'delete_loan'             => ['admin'],
    'save_automation'         => ['admin'],
    'telegram_connect'        => ['admin'],
    'telegram_test'           => ['admin'],
    'run_automation_now'      => ['admin'],
    'new_sheets_secret'       => ['admin'],
    // products import (prices are admin-only)
    'import_check'            => ['admin'],
    'import_commit'           => ['admin'],
    'import_cancel'           => ['admin'],
    'save_stock_count'        => ['admin', 'inventory'],
];

/** Read-only actions that may be triggered by a link (GET). Everything else must be a POST with a CSRF token. */
const GET_ACTIONS = ['send_due_whatsapp', 'export_report', 'backup', 'download_backup_file'];

function start_secure_session(): void {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string)SESSION_MAX_SECONDS);
    session_name('RGSESSID');
    session_set_cookie_params([
        // Lax (not Strict) so the session survives the redirect back from the Cloudflare Access login page.
        // Forged cross-site POSTs are still refused: Lax cookies are not sent on them, and every POST needs the CSRF token.
        'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
        'secure' => request_is_https(),
    ]);
    session_start();
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
}

/**
 * True for direct HTTPS, and for HTTPS that reached this PC through Cloudflare Tunnel (cloudflared
 * connects from this same computer and sets X-Forwarded-Proto). The header is trusted only from 127.0.0.1/::1.
 */
function request_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    return $local && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function current_user_id(): ?int { return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null; }
function current_role(): string { return (string)($_SESSION['role'] ?? ''); }
function current_username(): string { return (string)($_SESSION['username'] ?? ''); }
function is_admin(): bool { return current_role() === 'admin'; }

function can_page(string $page): bool {
    return in_array(current_role(), PAGE_PERMISSIONS[$page] ?? [], true);
}
function can_action(string $action): bool {
    return in_array(current_role(), ACTION_PERMISSIONS[$action] ?? [], true);
}

/** Write an audit entry that always records who did it. */
function log_event(string $event): void {
    try {
        db()->prepare('INSERT INTO activity_log(event,user_id,username) VALUES(?,?,?)')
            ->execute([$event, current_user_id(), current_username()]);
    } catch (Throwable $e) { /* never let logging break the request */ }
}

function end_session(string $flash = ''): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Strict']);
    }
    session_destroy();
    session_start();
    session_regenerate_id(true);
    if ($flash !== '') $_SESSION['login_error'] = $flash;
}

/**
 * Called on every request for a signed-in user: applies idle/absolute timeouts and re-reads the
 * user row so that deactivation or a role change takes effect immediately, not at next login.
 */
function enforce_session(PDO $pdo): void {
    if (empty($_SESSION['user_id'])) return;
    $now = time();
    $idle = $now - (int)($_SESSION['last_seen'] ?? $now);
    $age = $now - (int)($_SESSION['login_at'] ?? $now);
    if (($_SESSION['epoch'] ?? '') !== session_epoch()) {
        end_session('The database was restored from a backup. Please sign in again.');
        header('Location: ?page=login'); exit;
    }
    if ($idle > SESSION_IDLE_SECONDS || $age > SESSION_MAX_SECONDS) {
        end_session('You were signed out after a period of inactivity. Please sign in again.');
        header('Location: ?page=login'); exit;
    }
    $q = $pdo->prepare('SELECT id,username,role,active,must_change_password FROM users WHERE id=?');
    $q->execute([(int)$_SESSION['user_id']]);
    $u = $q->fetch();
    if (!$u || (int)$u['active'] !== 1) {
        end_session('This account is not active. Ask the shop administrator.');
        header('Location: ?page=login'); exit;
    }
    $_SESSION['username'] = $u['username'];
    $_SESSION['role'] = in_array($u['role'], ROLES, true) ? $u['role'] : 'cashier';
    $_SESSION['must_change_password'] = (int)$u['must_change_password'] === 1;
    $_SESSION['last_seen'] = $now;
}

function deny(string $message, bool $asPage = true): never {
    log_event('Access refused: ' . $message);
    http_response_code(403);
    if ($asPage && empty($_POST) && isset($_GET['page'])) {
        $_SESSION['flash_error'] = 'You do not have permission to open that page.';
        header('Location: ?page=dashboard'); exit;
    }
    echo '<!doctype html><meta charset="utf-8"><title>Not allowed</title><link rel="stylesheet" href="assets/style.css">'
       . '<div style="max-width:520px;margin:12vh auto;padding:24px" class="panel"><h2>Not allowed</h2><p class="muted">'
       . h($message) . '</p><p><a class="btn secondary" href="?page=dashboard">← Back to dashboard</a></p></div>';
    exit;
}

/**
 * Single gate for every action, run before any handler. Order:
 * unknown action → refused; not signed in → login; forced password change → account page;
 * role check; POST-only check; CSRF check.
 */
function gate_action(string $action): void {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($action === 'login') {
        if ($method !== 'POST') { header('Location: ?page=login'); exit; }
        verify_csrf();
        return;
    }
    if (!array_key_exists($action, ACTION_PERMISSIONS)) {
        if (empty($_SESSION['user_id'])) { header('Location: ?page=login'); exit; }
        deny('Unknown action "' . $action . '".', false);
    }
    if (empty($_SESSION['user_id'])) { header('Location: ?page=login'); exit; }
    if (!empty($_SESSION['must_change_password']) && !in_array($action, ['change_password', 'logout'], true)) {
        $_SESSION['flash_error'] = 'Please set a new password before continuing.';
        header('Location: ?page=account'); exit;
    }
    if (!can_action($action)) deny('Your role (' . (ROLE_LABELS[current_role()] ?? current_role()) . ') cannot perform "' . $action . '".', false);
    if ($method !== 'POST' && !in_array($action, GET_ACTIONS, true)) { http_response_code(405); exit('This action must be submitted from its form.'); }
    if ($method === 'POST') verify_csrf();
}

function login_locked(PDO $pdo, string $username): bool {
    $q = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE username=? COLLATE NOCASE AND success=0 AND created_at>=datetime('now',?)");
    $q->execute([$username, '-' . LOGIN_LOCK_MINUTES . ' minutes']);
    return (int)$q->fetchColumn() >= LOGIN_MAX_FAILURES;
}
function record_login_attempt(PDO $pdo, string $username, bool $success): void {
    $pdo->prepare('INSERT INTO login_attempts(username,success) VALUES(?,?)')->execute([mb_substr($username, 0, 64), $success ? 1 : 0]);
    if ($success) $pdo->prepare('DELETE FROM login_attempts WHERE username=? COLLATE NOCASE AND success=0')->execute([$username]);
    $pdo->exec("DELETE FROM login_attempts WHERE created_at<datetime('now','-30 days')");
}

function password_problem(string $password): string {
    if (strlen($password) < MIN_PASSWORD_LENGTH) return 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters.';
    if ($password === DEFAULT_ADMIN_PASSWORD) return 'Choose a password other than the default one.';
    return '';
}

/** Never leave the shop without an active administrator. */
function active_admin_count(PDO $pdo, ?int $excludingId = null): int {
    $q = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?");
    $q->execute([$excludingId ?? 0]);
    return (int)$q->fetchColumn();
}
