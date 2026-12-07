<?php
/*
 * Local development only:  php -S localhost:8080 dev-router.php
 * PHP's built-in server ignores .htaccess; this mirrors its rules: /assets, /robots.txt and
 * /favicon.svg are served as files, everything else goes to index.php. In production it is
 * unreachable, because .htaccess sends a request for this file to index.php like any other address.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ((str_starts_with($path, '/assets/') || $path === '/robots.txt' || $path === '/favicon.svg') && is_file(__DIR__ . $path)) return false;
require __DIR__ . '/index.php';
