<?php
/**
 * Rayan's Grocery — scheduled tasks. The desktop app runs this every few minutes:
 *   php automation.php            run whatever is due (daily backup, Telegram alert, Google Sheets copy)
 *   php automation.php --digest   send the Telegram alert now
 *   php automation.php --sheets   send the Google Sheets copy now
 * Command line only: the router never serves this file over HTTP.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('RG_APP', true);
require __DIR__ . '/includes/bootstrap.php';
if (!is_dir(STORAGE_DIR)) @mkdir(STORAGE_DIR, 0700, true);   // fresh install: nothing has created the data folder yet
$force = ['digest' => in_array('--digest', $argv, true), 'sheets' => in_array('--sheets', $argv, true)];
$force = array_filter($force);
try {
    $pdo = db();
    $results = run_automation($pdo, $force);
    echo json_encode(['ok' => true, 'time' => date('c'), 'results' => $results], JSON_UNESCAPED_UNICODE), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Automation failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
