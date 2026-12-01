<?php
/**
 * Router for PHP's built-in web server (used by start-windows.bat / start-mac.command).
 * Serves only the application and files in /assets. Everything else, including the
 * database in /storage, its backups, /includes and /tests, returns 404.
 */
$path = rawurldecode((string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'));
if ($path === '/' || $path === '/index.php') { require __DIR__ . '/index.php'; return true; }
if (preg_match('#^/assets/[A-Za-z0-9._/-]+\.(css|js|png|jpg|svg|ico|woff2?|ttf)$#', $path) && !str_contains($path, '..') && is_file(__DIR__ . $path)) {
    return false;   // let the built-in server send the static file
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
return true;
