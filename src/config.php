<?php
declare(strict_types=1);

/*
 * Settings and timing rules (seconds unless named otherwise). Values come from the real environment
 * first, then from rps.env one folder above the site folder: never in the repository, never served,
 * never touched by a deploy. RPS_ENV_FILE points elsewhere, for tests and local runs.
 */

const PRESENCE_TIMEOUT  = 120;   // a silent player is removed
const MASTER_AWAY_AFTER = 120;   // a silent master is shown as away
const MASTER_TIMEOUT    = 600;   // a silent master closes the battleground
const LEAVING_GRACE     = 5;     // a closed tab ends membership unless it comes back (a reload)
const ROOM_MAX_AGE      = 43200; // battlegrounds close after 12 hours regardless
const STREAM_LIFETIME   = 20;    // a waiting request (long poll) answers 204 and the browser asks again
const STREAM_CHECK_MS   = 300;   // how often a waiting request looks for changes
const STREAM_HEARTBEAT  = 5;     // how often a waiting request renews presence and its place
const STREAM_MARK_TTL   = 15;    // a waiting request's place expires unless renewed
const REVEAL_HOLD       = 3;     // a revealed round stays at least this long
const MAX_MEMBERS       = 16;
const MAX_ROOMS         = 500;   // open battlegrounds at the same time, site-wide
const MAX_TARGET        = 20;    // the most wins a master can ask for
const NAME_MAX          = 10;
const CHOICES           = ['rock', 'paper', 'scissors'];
const COLORS            = ['red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink'];

function config(string $name, string $default = ''): string
{
    $value = getenv($name);
    if ($value !== false && $value !== '') return $value;
    return config_file()[$name] ?? $default;
}

function env_file(): string
{
    return getenv('RPS_ENV_FILE') ?: dirname(__DIR__, 2) . '/rps.env';
}

/** @return array<string, string> */
function config_file(): array
{
    static $values;
    if ($values !== null) return $values;
    $values = [];
    $path = env_file();
    if (!is_readable($path)) return $values;
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim($value);
    }
    return $values;
}

/** How many requests may wait for changes at once (long polling), site-wide; above it browsers poll. */
function stream_cap(): int
{
    return (int)config('STREAM_CAP', '10');
}
