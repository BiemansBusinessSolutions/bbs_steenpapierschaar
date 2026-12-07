<?php
declare(strict_types=1);

/*
 * Who is still here. Streams, polls and pings call touch_member(); every request sweeps its own room;
 * opening a room sweeps them all. No cron. Timing values are in config.php.
 *
 * Times are whole seconds, so a leave mark counts as expired only after more than LEAVING_GRACE
 * seconds: a heartbeat that comes exactly LEAVING_GRACE seconds later still wins.
 */

/** The member is here: renews presence, cancels a leave-on-close mark, ends "master away". */
function touch_member(PDO $db, array $member, int $now): void
{
    q($db, 'UPDATE members SET last_seen = ?, leaving_since = NULL WHERE id = ?', [$now, (int)$member['id']]);
    $away = q($db, 'SELECT id FROM rooms WHERE master_id = ? AND master_away = 1', [(int)$member['id']])->fetchColumn();
    if ($away !== false) {
        q($db, 'UPDATE rooms SET master_away = 0 WHERE id = ?', [(int)$away]);
        bump($db, (int)$away);
    }
}

/**
 * Leave button ($closing false): gone at once; the master's leaving closes the room.
 * Tab closing ($closing true): only marked; a reload comes back within LEAVING_GRACE and clears it.
 */
function leave(PDO $db, array $member, bool $closing, int $now): void
{
    $member = member_row($db, 'm.id = ?', [(int)$member['id']]);
    if (!$member) return;
    if ($closing) {
        q($db, 'UPDATE members SET leaving_since = ? WHERE id = ?', [$now, (int)$member['id']]);
    } elseif ($member['is_master']) {
        close_room($db, (int)$member['room_id']);
    } else {
        q($db, 'DELETE FROM members WHERE id = ?', [(int)$member['id']]);
        bump($db, (int)$member['room_id']);
        after_departure($db, (int)$member['room_id'], $now);
    }
}

function sweep_room(PDO $db, int $roomId, int $now): void
{
    $room = q($db, 'SELECT r.created_at, r.master_away, m.id AS master, m.last_seen, m.leaving_since
        FROM rooms r LEFT JOIN members m ON m.id = r.master_id WHERE r.id = ?', [$roomId])->fetch();
    if (!$room) return;

    $masterGone = $room['master'] === null
        || ($room['leaving_since'] !== null && (int)$room['leaving_since'] < $now - LEAVING_GRACE)
        || (int)$room['last_seen'] <= $now - MASTER_TIMEOUT;
    if ((int)$room['created_at'] <= $now - ROOM_MAX_AGE || $masterGone) {
        close_room($db, $roomId);
        return;
    }

    $changed = false;
    if (!(int)$room['master_away'] && (int)$room['last_seen'] <= $now - MASTER_AWAY_AFTER) {
        q($db, 'UPDATE rooms SET master_away = 1 WHERE id = ?', [$roomId]);
        $changed = true;
    }
    $gone = q($db, 'DELETE FROM members WHERE room_id = ? AND id <> ?
        AND ((leaving_since IS NOT NULL AND leaving_since < ?) OR last_seen <= ?)',
        [$roomId, (int)$room['master'], $now - LEAVING_GRACE, $now - PRESENCE_TIMEOUT]);
    if ($changed || $gone->rowCount() > 0) bump($db, $roomId);
    if ($gone->rowCount() > 0) after_departure($db, $roomId, $now);
}

function sweep_all(PDO $db, int $now): void
{
    // Backstop: members whose room was closed while they were joining.
    q($db, 'DELETE FROM members WHERE room_id NOT IN (SELECT id FROM rooms)');
    foreach (q($db, 'SELECT id FROM rooms')->fetchAll(PDO::FETCH_COLUMN) as $roomId) {
        sweep_room($db, (int)$roomId, $now);
    }
}
