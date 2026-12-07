<?php
declare(strict_types=1);

/*
 * Front controller: every address except /assets, /robots.txt, /favicon.svg and /deploy-hook comes
 * here (.htaccess). GET / is the page, GET /events the live updates (long poll), /api/* and /state
 * the JSON API.
 */

foreach (glob(__DIR__ . '/src/*.php') as $file) require_once $file;

// Outside dev a warning must not corrupt a JSON answer or show server paths; PHP still logs it.
if (config('APP_ENV') !== 'dev') ini_set('display_errors', '0');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/' && $method === 'GET') {
    render_page();
    exit;
}
if ($path === '/events' && $method === 'GET') {
    send_answer(wait_for_change(db(), text($_GET, 'room'), text($_GET, 'since'), $_COOKIE, stream_cap(), STREAM_LIFETIME));
}
if ($path === '/state' || str_starts_with($path, '/api/')) {
    $body = [];
    if ($method === 'POST') {
        $body = json_decode((string)file_get_contents('php://input', false, null, 0, 4096), true);
        if (!is_array($body)) send_answer(answer(400, ['error' => 'bad_request']));
    }
    $headers = ['x-rps' => (string)($_SERVER['HTTP_X_RPS'] ?? '')];
    send_answer(handle_api(db(), $method, $path, $_GET, $body, $_COOKIE, $headers, time()));
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';

/** Sends an answer from handle_api() and stops. Cookies are session cookies; an empty value deletes. */
function send_answer(array $answer): never
{
    http_response_code($answer['status']);
    header('Cache-Control: no-store');
    if ($answer['cookie'] !== null) {
        setcookie($answer['cookie']['name'], $answer['cookie']['value'], [
            'expires'  => $answer['cookie']['value'] === '' ? time() - 3600 : 0,
            'path'     => '/',
            'secure'   => config('APP_ENV') !== 'dev',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
    if ($answer['json'] !== null) {
        header('Content-Type: application/json');
        echo json_encode($answer['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}
