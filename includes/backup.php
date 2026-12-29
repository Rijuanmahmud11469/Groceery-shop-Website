<?php
/**
 * Rayan's Grocery — Phase 8 backup, restore and storage protection.
 */
declare(strict_types=1);
if (!defined('RG_APP')) { http_response_code(403); exit; }

const AUTO_BACKUP_KEEP = 30;   // daily automatic snapshots kept on this computer

/** Stops the web server from handing out the database file or backups (Apache/XAMPP). */
function protect_storage(): void {
    foreach ([STORAGE_DIR, BACKUP_DIR] as $dir) {
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $ht = $dir . '/.htaccess';
        if (is_dir($dir) && !is_file($ht)) {
            @file_put_contents($ht, "# Never serve the shop database or backups over HTTP\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        }
        if (is_dir($dir) && !is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    }
}

/** storage/backups/<prefix>-<timestamp>.sqlite, never overwriting an existing file. */
function unique_backup_path(string $prefix): string {
    if (!is_dir(BACKUP_DIR)) @mkdir(BACKUP_DIR, 0775, true);
    $base = BACKUP_DIR . '/' . $prefix . '-' . date('Ymd-His');
    $path = $base . '.sqlite';
    for ($n = 2; is_file($path); $n++) $path = $base . '-' . $n . '.sqlite';
    return $path;
}

/** Restoring a backup changes this value, which signs out every open session (see enforce_session). */
function session_epoch(): string {
    $f = STORAGE_DIR . '/session_epoch';
    return is_file($f) ? trim((string)file_get_contents($f)) : '0';
}
function new_session_epoch(): void { @file_put_contents(STORAGE_DIR . '/session_epoch', bin2hex(random_bytes(8))); }

/** Consistent copy of the live database. VACUUM INTO is used when available, otherwise a file copy. */
function sqlite_snapshot(PDO $pdo, string $dest): bool {
    if (is_file($dest)) return false;
    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($dest));
        if (is_file($dest) && filesize($dest) > 0) return true;
    } catch (Throwable $e) { /* older SQLite: fall back below */ }
    return @copy(DB_FILE, $dest);
}

function log_backup(PDO $pdo, string $file, string $type): void {
    $pdo->prepare('INSERT INTO backup_log(filename,backup_type) VALUES(?,?)')->execute([basename($file), $type]);
}

/** Daily automatic snapshot on the first signed-in request of the day, keeping the newest AUTO_BACKUP_KEEP. */
function daily_snapshot(PDO $pdo): void {
    $daily = BACKUP_DIR . '/auto-' . date('Y-m-d') . '.sqlite';
    if (is_file($daily)) return;
    if (!is_dir(BACKUP_DIR)) @mkdir(BACKUP_DIR, 0775, true);   // fresh install: the scheduler may run before any page is opened
    try {
        if (sqlite_snapshot($pdo, $daily)) log_backup($pdo, $daily, 'automatic');
        else $_SESSION['backup_warning'] = 'Today\'s automatic backup could not be created. Check that the storage/backups folder is writable.';
    } catch (Throwable $e) { $_SESSION['backup_warning'] = 'Automatic backup failed: ' . $e->getMessage(); }
    $autos = glob(BACKUP_DIR . '/auto-*.sqlite') ?: [];
    rsort($autos);   // names sort by date
    foreach (array_slice($autos, AUTO_BACKUP_KEEP) as $old) @unlink($old);
}

/** '' when the file is a usable Rayan's Grocery database, otherwise the reason it is not. */
function backup_file_problem(string $path): string {
    if (!is_file($path) || filesize($path) < 512) return 'The file is empty or missing.';
    if (file_get_contents($path, false, null, 0, 16) !== "SQLite format 3\0") return 'This is not an SQLite database file.';
    try {
        $check = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok = $check->query('PRAGMA integrity_check')->fetchColumn();
        if ($ok !== 'ok') return 'The database file is damaged (integrity check: ' . $ok . ').';
        $tables = $check->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['users', 'settings', 'products', 'sales'] as $required) {
            if (!in_array($required, $tables, true)) return 'This is not a Rayan\'s Grocery backup (missing ' . $required . ' table).';
        }
        $admins = (int)$check->query("SELECT COUNT(*) FROM users WHERE role='admin' OR role IS NULL")->fetchColumn();
        if ($admins < 1) return 'The backup has no administrator account.';
        $check = null;
    } catch (Throwable $e) {
        return 'The file could not be opened as a database.';
    }
    return '';
}

/**
 * Replace the live database with a validated backup. A safety copy of the current database is
 * written first; if anything fails the live database is left untouched.
 */
function restore_database_from(string $uploaded): string {
    $problem = backup_file_problem($uploaded);
    if ($problem !== '') return $problem;
    $safety = unique_backup_path('before-restore');
    if (!sqlite_snapshot(db(), $safety)) return 'Could not save a safety copy of the current database, so nothing was restored.';
    log_backup(db(), $safety, 'pre-restore');
    $staging = DB_FILE . '.restoring';
    if (!@copy($uploaded, $staging)) return 'Could not write the restored database (check folder permissions).';
    db_close();
    if (!@rename($staging, DB_FILE)) {
        @unlink($staging);
        return 'Could not replace the database file. Close other programs using it and try again. Your current data was not changed.';
    }
    new_session_epoch();   // everyone signs in again against the restored accounts
    return '';
}

function last_backup(PDO $pdo, ?string $type = null): ?array {
    $sql = 'SELECT * FROM backup_log' . ($type ? ' WHERE backup_type=?' : " WHERE backup_type IN ('manual','automatic')") . ' ORDER BY id DESC LIMIT 1';
    $q = $pdo->prepare($sql); $q->execute($type ? [$type] : []);
    return $q->fetch() ?: null;
}
