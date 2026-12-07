<?php
declare(strict_types=1);

/*
 * The JSON API, as one function: request in, answer out. index.php turns real requests into a call
 * and the answer into headers. A player is known by the cookie rps_<battleground key>.
 *
 * POST needs the header "x-rps: 1": a cross-site form or image cannot send it, and together with
 * SameSite=Strict cookies that stops other sites acting on a visitor's behalf.
 */

function member_cookie_name(string $roomKey): string
{
    return 'rps_' . $roomKey;
}

/** @return array{status: int, json: ?array, cookie: ?array{name: string, value: string}} */
function handle_api(PDO $db, string $method, string $path, array $query, array $body, array $cookies, array $headers, int $now): array
{
    try {
        if ($method === 'POST' && ($headers['x-rps'] ?? '') !== '1') throw new GameError('bad_request');
        $route = "$method $path";

        if ($route === 'POST /api/open') {
            $r = open_room($db, text($body, 'name'), text($body, 'color'), $now);
            return answer(200, ['room' => $r['room']], member_cookie($r['room'], $r['token']));
        }
        if ($route === 'POST /api/join') {
            $key = normalize_room_key(text($body, 'room')) ?? throw new GameError('room');
            $r = join_room($db, $key, text($body, 'name'), text($body, 'color'), $cookies[member_cookie_name($key)] ?? null, $now);
            return answer(200, ['room' => $r['room']], member_cookie($r['room'], $r['token']));
        }

        if (!in_array($route, ['POST /api/pick', 'POST /api/game', 'POST /api/leave', 'POST /api/ping', 'GET /state'], true)) {
            return answer(404, ['error' => 'not_found']);
        }
        $member = request_member($db, $method === 'GET' ? text($query, 'room') : text($body, 'room'), $cookies, $now);
        switch ($route) {
            case 'POST /api/pick':
                $choice = $body['choice'] ?? null;
                if ($choice !== null && !is_string($choice)) throw new GameError('choice');
                $round = $body['round'] ?? null;
                if (!is_int($round)) throw new GameError('bad_request');
                cast_pick($db, $member, $choice, $round, $now);
                return answer(204);
            case 'POST /api/game':
                $target = $body['target'] ?? null;
                if (!is_int($target)) throw new GameError('target');
                new_game($db, $member, $target);
                return answer(204);
            case 'POST /api/leave':
                $closing = ($body['closing'] ?? false) === true;
                leave($db, $member, $closing, $now);
                return answer(204, null, $closing ? null : ['name' => member_cookie_name($member['room_key']), 'value' => '']);
            case 'POST /api/ping':
                return answer(204);
            default: // GET /state
                $state = room_state($db, $member) ?? throw new GameError('room');
                if ((string)$state['version'] === text($query, 'since')) return answer(204);
                return answer(200, $state);
        }
    } catch (GameError $ex) {
        return answer(ERROR_STATUS[$ex->reason], ['error' => $ex->reason]);
    }
}

/**
 * The member a request speaks for. Sweeps the battleground and counts the request as a heartbeat.
 * Throws room when it is gone (so the page can say it closed), not_member without a cookie.
 */
function request_member(PDO $db, string $roomInput, array $cookies, int $now): array
{
    $key = normalize_room_key($roomInput) ?? throw new GameError('room');
    $roomId = q($db, 'SELECT id FROM rooms WHERE room_key = ?', [$key])->fetchColumn();
    if ($roomId === false) throw new GameError('room');
    sweep_room($db, (int)$roomId, $now);
    $token = $cookies[member_cookie_name($key)] ?? '';
    $member = member_by_token($db, $key, is_string($token) ? $token : '');
    if ($member === null) {
        if (room_version($db, (int)$roomId) === null) throw new GameError('room');
        throw new GameError('not_member');
    }
    touch_member($db, $member, $now);
    return $member;
}

/** A string field, or '' when missing or not a string. */
function text(array $fields, string $name): string
{
    $value = $fields[$name] ?? '';
    return is_string($value) ? $value : '';
}

function member_cookie(string $key, string $token): array
{
    return ['name' => member_cookie_name($key), 'value' => $token];
}

function answer(int $status, ?array $json = null, ?array $cookie = null): array
{
    return ['status' => $status, 'json' => $json, 'cookie' => $cookie];
}
