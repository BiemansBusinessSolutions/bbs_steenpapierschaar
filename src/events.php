<?php
declare(strict_types=1);

/*
 * Live updates by long polling: GET /events?room=<key>&since=<version>, the member cookie says who.
 * The request waits until the battleground's version differs from `since` and answers with the whole
 * state, or answers 204 after STREAM_LIFETIME seconds without a change; the browser then asks again
 * at once. Every answer is complete when it is sent, so buffering in between cannot delay it.
 *
 * Wait if you can, poll if you must: stream_cap() limits how many requests wait at once, site-wide.
 * Above it the answer is {"poll": true}: the browser asks /state every 2 s instead, and tries
 * waiting again a minute later.
 *
 * Answers: 200 with the state, 200 {"poll": true}, 204 nothing changed, 404 the battleground is gone
 * or never existed, 401 no valid cookie for it.
 */

/**
 * Takes a place for this member's waiting request, unless the cap is reached by others. A member
 * has one place at a time: a new request takes it over (the old one notices and answers poll), so
 * one visitor cannot hold many PHP processes with one cookie. Returns the place's id, or null.
 */
function stream_admit(PDO $db, int $memberId, int $now, int $cap): ?string
{
    $open = (int)q($db, 'SELECT COUNT(*) FROM members WHERE streaming_until > ? AND id <> ?', [$now, $memberId])->fetchColumn();
    if ($open >= $cap) return null;
    $streamId = bin2hex(random_bytes(8));
    q($db, 'UPDATE members SET streaming_until = ?, stream_id = ? WHERE id = ?', [$now + STREAM_MARK_TTL, $streamId, $memberId]);
    return $streamId;
}

function stream_is_current(PDO $db, int $memberId, string $streamId): bool
{
    return q($db, 'SELECT stream_id FROM members WHERE id = ?', [$memberId])->fetchColumn() === $streamId;
}

/** Frees the place, unless a newer request of this member has taken it over. */
function stream_release(PDO $db, int $memberId, string $streamId): void
{
    q($db, 'UPDATE members SET streaming_until = NULL, stream_id = NULL WHERE id = ? AND stream_id = ?', [$memberId, $streamId]);
}

/**
 * The long poll. Waits at most $lifetime seconds for the room to differ from version $since.
 * @return array{status: int, json: ?array, cookie: null} an answer for send_answer()
 */
function wait_for_change(PDO $db, string $roomInput, string $since, array $cookies, int $cap, float $lifetime): array
{
    try {
        $member = request_member($db, $roomInput, $cookies, time());
    } catch (GameError $ex) {
        return answer(ERROR_STATUS[$ex->reason], ['error' => $ex->reason]);
    }
    $memberId = (int)$member['id'];
    $roomId = (int)$member['room_id'];
    $state = room_state($db, $member);
    if ($state === null) return answer(404, ['error' => 'room']);
    if ((string)$state['version'] !== $since) return answer(200, $state); // newer already: no wait

    $place = stream_admit($db, $memberId, time(), $cap);
    if ($place === null) return answer(200, ['poll' => true]);
    // A disabled function is undefined in PHP 8, so check before calling it.
    if (function_exists('set_time_limit')) set_time_limit((int)$lifetime + 15);

    try {
        $start = $lastBeat = microtime(true);
        while (microtime(true) - $start < $lifetime) {
            usleep(STREAM_CHECK_MS * 1000);
            $row = q($db, 'SELECT r.version, m.stream_id FROM members m JOIN rooms r ON r.id = m.room_id WHERE m.id = ?', [$memberId])->fetch();
            if ($row === false) {
                return room_version($db, $roomId) === null ? answer(404, ['error' => 'room']) : answer(401, ['error' => 'not_member']);
            }
            if ($row['stream_id'] !== $place) return answer(200, ['poll' => true]); // another tab took over
            if ((string)$row['version'] !== $since) {
                $state = room_state($db, $member);
                return $state === null ? answer(401, ['error' => 'not_member']) : answer(200, $state);
            }
            if (microtime(true) - $lastBeat >= STREAM_HEARTBEAT) {
                $now = time();
                touch_member($db, $member, $now);
                sweep_room($db, $roomId, $now);
                q($db, 'UPDATE members SET streaming_until = ? WHERE id = ? AND stream_id = ?', [$now + STREAM_MARK_TTL, $memberId, $place]);
                $lastBeat = microtime(true);
            }
        }
        return answer(204);
    } finally {
        stream_release($db, $memberId, $place);
    }
}
