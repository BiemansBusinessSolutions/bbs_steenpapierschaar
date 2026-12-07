<?php
declare(strict_types=1);

/*
 * Battlegrounds, players and the game rules. A player is known by a random token kept in a cookie;
 * only its sha256 is stored. Every change that browsers should see raises rooms.version (bump),
 * which the long poll and the polling endpoint watch. Anything that reads and then writes the game
 * locks the room row first, so two picks at the same moment cannot score a round twice.
 */

/** @return array{room: string, token: string} */
function open_room(PDO $db, string $name, string $color, int $now): array
{
    $name = clean_name($name) ?? throw new GameError('name');
    if (!in_array($color, COLORS, true)) throw new GameError('color');
    sweep_all($db, $now);
    if ((int)q($db, 'SELECT COUNT(*) FROM rooms')->fetchColumn() >= MAX_ROOMS) throw new GameError('busy');
    // One transaction: other requests never see the battleground before it has its master.
    return in_transaction($db, function () use ($db, $name, $color, $now): array {
        for ($try = 0; ; $try++) {
            $key = new_room_key();
            try {
                q($db, 'INSERT INTO rooms (room_key, created_at) VALUES (?, ?)', [$key, $now]);
                break;
            } catch (PDOException $ex) {
                if ($try >= 5 || !is_unique_violation($ex)) throw $ex;
            }
        }
        $roomId = (int)$db->lastInsertId();
        [$memberId, $token] = add_member($db, $roomId, $name, $color, $now);
        q($db, 'UPDATE rooms SET master_id = ? WHERE id = ?', [$memberId, $roomId]);
        return ['room' => $key, 'token' => $token];
    });
}

/** @return array{room: string, token: string} */
function join_room(PDO $db, string $key, string $name, string $color, ?string $existingToken, int $now): array
{
    $key = normalize_room_key($key) ?? throw new GameError('room');
    return in_transaction($db, function () use ($db, $key, $name, $color, $existingToken, $now): array {
        $roomId = q($db, 'SELECT id FROM rooms WHERE room_key = ?' . for_update($db), [$key])->fetchColumn();
        if ($roomId === false) throw new GameError('room');
        $roomId = (int)$roomId;

        if ($existingToken !== null && member_by_token($db, $key, $existingToken)) {
            return ['room' => $key, 'token' => $existingToken];
        }
        $name = clean_name($name) ?? throw new GameError('name');
        if (!in_array($color, COLORS, true)) throw new GameError('color');
        if ((int)q($db, 'SELECT COUNT(*) FROM members WHERE room_id = ?', [$roomId])->fetchColumn() >= MAX_MEMBERS) {
            throw new GameError('full');
        }
        if (q($db, 'SELECT 1 FROM members WHERE room_id = ? AND name_key = ?', [$roomId, name_key($name)])->fetchColumn()) {
            throw new GameError('name_taken');
        }
        [, $token] = add_member($db, $roomId, $name, $color, $now);
        bump($db, $roomId);
        return ['room' => $key, 'token' => $token];
    });
}

/** @return array{0: int, 1: string} member id and token */
function add_member(PDO $db, int $roomId, string $name, string $color, int $now): array
{
    $token = bin2hex(random_bytes(32));
    q($db, 'INSERT INTO members (room_id, name, name_key, color, token_hash, last_seen) VALUES (?, ?, ?, ?, ?, ?)',
        [$roomId, $name, name_key($name), $color, hash('sha256', $token), $now]);
    return [(int)$db->lastInsertId(), $token];
}

/** The member with this token in this battleground, or null. */
function member_by_token(PDO $db, string $key, string $token): ?array
{
    $key = normalize_room_key($key);
    if ($key === null || $token === '') return null;
    return member_row($db, 'r.room_key = ? AND m.token_hash = ?', [$key, hash('sha256', $token)]);
}

function member_row(PDO $db, string $where, array $params): ?array
{
    $row = q($db, "SELECT m.*, r.room_key, r.master_id FROM members m JOIN rooms r ON r.id = m.room_id WHERE $where", $params)->fetch();
    if (!$row) return null;
    $row['is_master'] = (int)$row['master_id'] === (int)$row['id'];
    return $row;
}

/** The choice that beats the others, or null for a tie (all the same, or all three on the table). */
function winning_choice(array $picks): ?string
{
    $on = array_values(array_unique($picks));
    if (count($on) !== 2) return null;
    $beats = ['rock' => 'scissors', 'paper' => 'rock', 'scissors' => 'paper'];
    return $beats[$on[0]] === $on[1] ? $on[0] : $on[1];
}

/**
 * Picks (or with null takes back) a hand for round $round. A revealed round stays on the table
 * until somebody picks for the next one, at least REVEAL_HOLD seconds after the reveal.
 */
function cast_pick(PDO $db, array $member, ?string $choice, int $round, int $now): void
{
    if ($choice !== null && !in_array($choice, CHOICES, true)) throw new GameError('choice');
    in_transaction($db, function () use ($db, $member, $choice, $round, $now): void {
        $roomId = (int)$member['room_id'];
        $room = q($db, 'SELECT * FROM rooms WHERE id = ?' . for_update($db), [$roomId])->fetch() ?: throw new GameError('room');
        $me = q($db, 'SELECT finalist FROM members WHERE id = ?', [(int)$member['id']])->fetch() ?: throw new GameError('not_member');
        if ($room['champion_id'] !== null) throw new GameError('game_over');

        $next = (int)$room['revealed'] && $round === (int)$room['round'] + 1 && $now - (int)$room['revealed_at'] >= REVEAL_HOLD;
        if (!$next && ((int)$room['revealed'] || $round !== (int)$room['round'])) throw new GameError('stale');
        $bonus = (bool)q($db, 'SELECT 1 FROM members WHERE room_id = ? AND finalist = 1', [$roomId])->fetchColumn();
        if ($bonus && !(int)$me['finalist']) throw new GameError('sitting_out');

        if ($next) next_round($db, $roomId);
        q($db, 'UPDATE members SET pick = ? WHERE id = ?', [$choice, (int)$member['id']]);
        bump($db, $roomId);
        settle($db, $roomId, $now);
    });
}

function next_round(PDO $db, int $roomId): void
{
    q($db, 'UPDATE members SET pick = NULL WHERE room_id = ?', [$roomId]);
    q($db, 'UPDATE rooms SET revealed = 0, revealed_at = NULL, winning = NULL, round = round + 1 WHERE id = ?', [$roomId]);
}

/**
 * Reveals and scores the round once everyone who plays it has picked (two players at least). Called
 * after every change that can complete a round: a pick, or someone leaving.
 */
function settle(PDO $db, int $roomId, int $now): void
{
    in_transaction($db, function () use ($db, $roomId, $now): void {
        $room = q($db, 'SELECT * FROM rooms WHERE id = ?' . for_update($db), [$roomId])->fetch();
        if (!$room || (int)$room['revealed'] || $room['champion_id'] !== null) return;
        $members = q($db, 'SELECT id, pick, wins, finalist FROM members WHERE room_id = ?', [$roomId])->fetchAll();
        $finalists = array_filter($members, fn($m) => (int)$m['finalist'] === 1);
        $playing = $finalists ?: $members;
        if (count($playing) < 2 || in_array(null, array_column($playing, 'pick'), true)) return;

        $winning = winning_choice(array_column($playing, 'pick'));
        q($db, 'UPDATE rooms SET revealed = 1, revealed_at = ?, winning = ? WHERE id = ?', [$now, $winning, $roomId]);
        bump($db, $roomId);
        if ($winning === null) return;

        $winners = array_filter($playing, fn($m) => $m['pick'] === $winning);
        foreach ($winners as $m) q($db, 'UPDATE members SET wins = wins + 1 WHERE id = ?', [(int)$m['id']]);

        if ($finalists) {
            decide($db, $roomId, array_column($winners, 'id'));
        } elseif ((int)$room['target'] > 0) {
            $reached = q($db, 'SELECT id FROM members WHERE room_id = ? AND wins >= ?', [$roomId, (int)$room['target']])->fetchAll(PDO::FETCH_COLUMN);
            if ($reached) decide($db, $roomId, $reached);
        }
    });
}

/** One contender left: they won the game. More: they, and only they, play on for it. */
function decide(PDO $db, int $roomId, array $contenders): void
{
    q($db, 'UPDATE members SET finalist = 0 WHERE room_id = ?', [$roomId]);
    if (count($contenders) === 1) {
        q($db, 'UPDATE rooms SET champion_id = ? WHERE id = ?', [(int)$contenders[0], $roomId]);
        return;
    }
    foreach ($contenders as $id) q($db, 'UPDATE members SET finalist = 1 WHERE id = ?', [(int)$id]);
}

/** After players left: a lone finalist has won, a departed champion is forgotten, the round may be complete. */
function after_departure(PDO $db, int $roomId, int $now): void
{
    q($db, 'UPDATE rooms SET champion_id = NULL WHERE id = ? AND champion_id NOT IN (SELECT id FROM members WHERE room_id = ?)', [$roomId, $roomId]);
    $finalists = q($db, 'SELECT id FROM members WHERE room_id = ? AND finalist = 1', [$roomId])->fetchAll(PDO::FETCH_COLUMN);
    if (count($finalists) === 1) decide($db, $roomId, $finalists);
    settle($db, $roomId, $now);
}

/** The master sets the wins needed (0: play forever). Always starts a new game: scores back to zero. */
function new_game(PDO $db, array $member, int $target): void
{
    if (!$member['is_master']) throw new GameError('not_master');
    if ($target < 0 || $target > MAX_TARGET) throw new GameError('target');
    $roomId = (int)$member['room_id'];
    in_transaction($db, function () use ($db, $roomId, $target): void {
        q($db, 'SELECT id FROM rooms WHERE id = ?' . for_update($db), [$roomId]);
        q($db, 'UPDATE members SET wins = 0, finalist = 0 WHERE room_id = ?', [$roomId]);
        next_round($db, $roomId);
        q($db, 'UPDATE rooms SET target = ?, champion_id = NULL, round = 1 WHERE id = ?', [$target, $roomId]);
        bump($db, $roomId);
    });
}

function close_room(PDO $db, int $roomId): void
{
    in_transaction($db, function () use ($db, $roomId): void {
        if (q($db, 'SELECT id FROM rooms WHERE id = ?' . for_update($db), [$roomId])->fetchColumn() === false) return;
        q($db, 'DELETE FROM members WHERE room_id = ?', [$roomId]);
        q($db, 'DELETE FROM rooms WHERE id = ?', [$roomId]);
    });
}

/** Runs $work in a transaction (or inside the one already open); rolls back when it throws. */
function in_transaction(PDO $db, callable $work): mixed
{
    if ($db->inTransaction()) return $work();
    $db->beginTransaction();
    try {
        $result = $work();
        $db->commit();
        return $result;
    } catch (Throwable $ex) {
        $db->rollBack();
        throw $ex;
    }
}

/** Row lock for MariaDB; SQLite locks the whole database on write and has no FOR UPDATE. */
function for_update(PDO $db): string
{
    return $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
}

function bump(PDO $db, int $roomId): void
{
    q($db, 'UPDATE rooms SET version = version + 1 WHERE id = ?', [$roomId]);
}

function room_version(PDO $db, int $roomId): ?int
{
    $v = q($db, 'SELECT version FROM rooms WHERE id = ?', [$roomId])->fetchColumn();
    return $v === false ? null : (int)$v;
}

/**
 * Everything a member's browser shows, or null when the battleground or the member is gone. Other
 * players' picks are never sent before the reveal.
 */
function room_state(PDO $db, array $member): ?array
{
    $me = member_row($db, 'm.id = ?', [(int)$member['id']]);
    if (!$me) return null;
    $room = q($db, 'SELECT * FROM rooms WHERE id = ?', [(int)$me['room_id']])->fetch();
    if (!$room) return null; // closed between the two queries
    $rows = q($db, 'SELECT id, name, color, pick, wins, finalist FROM members WHERE room_id = ? ORDER BY id', [(int)$room['id']])->fetchAll();
    $revealed = (bool)$room['revealed'];
    $most = $rows ? max(array_map('intval', array_column($rows, 'wins'))) : 0;

    return [
        'room'       => $room['room_key'],
        'version'    => (int)$room['version'],
        'round'      => (int)$room['round'],
        'revealed'   => $revealed,
        'winning'    => $room['winning'],
        'target'     => (int)$room['target'],
        'champion'   => $room['champion_id'] === null ? null : (int)$room['champion_id'],
        'bonus'      => in_array(1, array_map('intval', array_column($rows, 'finalist')), true),
        'masterAway' => (bool)$room['master_away'],
        'you'        => ['id' => (int)$me['id'], 'isMaster' => $me['is_master'], 'pick' => $me['pick']],
        'members'    => array_map(fn($m) => [
            'id'       => (int)$m['id'],
            'name'     => $m['name'],
            'color'    => $m['color'],
            'isMaster' => (int)$m['id'] === (int)$room['master_id'],
            'chosen'   => $m['pick'] !== null,
            'pick'     => $revealed ? $m['pick'] : null,
            'wins'     => (int)$m['wins'],
            'crown'    => $most > 0 && (int)$m['wins'] === $most,
            'finalist' => (bool)$m['finalist'],
        ], $rows),
    ];
}

function q(PDO $db, string $sql, array $params = []): PDOStatement
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st;
}

function is_unique_violation(PDOException $ex): bool
{
    return ($ex->errorInfo[0] ?? '') === '23000';
}
