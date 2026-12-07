<?php
declare(strict_types=1);

/*
 * POST /deploy-hook: the site updates itself from GitHub.
 *
 * The Deploy workflow calls this after the checks pass on main, with an HMAC-SHA256 signature of the
 * body made with DEPLOY_SECRET. Nothing in the request is used as input: a valid call can only start
 * the one fixed deploy below (fetch main with the server's read-only deploy key, check it out).
 *
 * DEPLOY_SECRET is read from rps.env, one folder above the site folder. Without it, or for anything
 * but a POST, this is a 404. Error details go to the server log only: the workflow log is public.
 *
 * Needs PHP to be allowed to start programs (proc_open); set_time_limit is used when allowed.
 */

// umask 022: the account's default (077) makes new files unreadable for Apache, which then answers 403.
const DEPLOY_COMMAND = "umask 022 && git fetch -q origin main && git reset -q --hard FETCH_HEAD && git log -1 --format='%H %s'";
const DEPLOY_KEY = 'bbs_rps_github';

function respond(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit;
}

function not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

function deploy_secret(): string
{
    $file = dirname(__DIR__) . '/rps.env';
    if (!is_readable($file)) return '';
    foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (str_starts_with($line, 'DEPLOY_SECRET=')) return trim(substr($line, 14));
    }
    return '';
}

/**
 * The hosting account's home folder, where ~/.ssh lives. Spelled out for ssh, because PHP may run
 * without HOME. The site is ~/sites/<domain>, so home is otherwise two folders up.
 */
function deploy_home(): string
{
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $dir = posix_getpwuid(posix_geteuid())['dir'] ?? '';
        if ($dir !== '' && is_dir("$dir/.ssh")) return $dir;
    }
    return dirname(__DIR__, 2);
}

function can_run_commands(): bool
{
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return function_exists('proc_open') && !in_array('proc_open', $disabled, true);
}

/** Run DEPLOY_COMMAND in the site folder: ['ok' => true, 'live' => sha, 'subject' => …] or ['ok' => false, 'error' => …]. */
function run_deploy(): array
{
    // A slow fetch from GitHub must not be cut off by PHP's time limit halfway through.
    // A disabled function is undefined in PHP 8 (and @ does not catch that), so check first.
    if (function_exists('set_time_limit')) set_time_limit(150);
    // One deploy at a time; a second request while one runs is told so instead of waiting.
    $lock = fopen(sys_get_temp_dir() . '/bbs-rps-deploy-' . md5(__DIR__) . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'error' => 'a deploy is already running'];

    $home = deploy_home();
    $ssh = 'ssh -F ' . escapeshellarg("$home/.ssh/config") . ' -i ' . escapeshellarg("$home/.ssh/" . DEPLOY_KEY)
        . ' -o IdentitiesOnly=yes -o CheckHostIP=no -o BatchMode=yes -o ConnectTimeout=20 -o UserKnownHostsFile=' . escapeshellarg("$home/.ssh/known_hosts");
    $env = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin', 'HOME' => $home, 'GIT_SSH_COMMAND' => $ssh,
            'GIT_TERMINAL_PROMPT' => '0', 'LANG' => 'C'];

    $process = proc_open(['/bin/sh', '-c', DEPLOY_COMMAND], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__, $env);
    if (!is_resource($process)) return ['ok' => false, 'error' => 'could not start git'];
    stream_set_timeout($pipes[1], 90);
    $out = trim((string)stream_get_contents($pipes[1]));
    $err = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    flock($lock, LOCK_UN);

    if ($code !== 0 || !preg_match('/^([0-9a-f]{40}|[0-9a-f]{64}) (.*)$/', $out, $m)) {
        error_log('bbs-rps deploy: git failed (exit ' . $code . '): ' . substr($err !== '' ? $err : $out, 0, 500));
        return ['ok' => false, 'error' => 'git failed, see the server log'];
    }
    return ['ok' => true, 'live' => $m[1], 'subject' => $m[2]];
}

// Not set up, or not a POST: the address does not exist as far as anyone can tell.
$secret = deploy_secret();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || strlen($secret) < 32) not_found();

$body = (string)file_get_contents('php://input', false, null, 0, 4096);
$sent = (string)($_SERVER['HTTP_X_DEPLOY_SIGNATURE'] ?? '');
if (!hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $sent)) {
    error_log('bbs-rps deploy: refused a request with a wrong signature');
    respond(['error' => 'signature does not match'], 403);
}
// A signed request is only good for five minutes, so a recorded one cannot be replayed later.
$request = json_decode($body, true);
$time = is_array($request) ? (int)($request['time'] ?? 0) : 0;
if (abs(time() - $time) > 300) respond(['error' => 'request is too old or the clocks differ'], 403);
if (($request['action'] ?? '') !== 'deploy') respond(['error' => 'unknown action'], 400);

if (!can_run_commands()) {
    respond(['ok' => false, 'error' => 'PHP may not start programs here (proc_open)'], 500);
}
$result = run_deploy();
error_log('bbs-rps deploy: ' . ($result['ok'] ? 'live ' . $result['live'] : 'failed: ' . $result['error']));
respond($result, $result['ok'] ? 200 : 500);
