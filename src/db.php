<?php
declare(strict_types=1);

/*
 * The database holds only battlegrounds that are open right now. Everything goes when one closes.
 * MariaDB in production; SQLite in tests and local runs (DB_DSN). SQL stays portable for that.
 * All times are Unix seconds.
 */

const PDO_OPTIONS = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

/** The connection, or a 503 answer: the visitor gets a short JSON error, the log gets the reason. */
function db(): PDO
{
    static $pdo;
    if ($pdo) return $pdo;
    $dsn = config('DB_DSN') ?: sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        config('DB_HOST', '127.0.0.1'), config('DB_PORT', '3306'), config('DB_NAME')
    );
    try {
        $pdo = new PDO($dsn, config('DB_USER') ?: null, config('DB_PASSWORD') ?: null, PDO_OPTIONS);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') $pdo->exec('PRAGMA busy_timeout = 3000');
        ensure_schema($pdo);
    } catch (PDOException $ex) {
        error_log('rps db: ' . $ex->getMessage());
        http_response_code(503);
        header('Content-Type: application/json');
        header('Retry-After: 60');
        exit('{"error":"unavailable"}');
    }
    return $pdo;
}

/** Creates the tables on the first request; afterwards one cheap query. */
function ensure_schema(PDO $db): void
{
    try {
        $db->query('SELECT (SELECT id FROM rooms LIMIT 1), (SELECT id FROM members LIMIT 1)');
        return;
    } catch (PDOException) {
        // No tables yet.
    }
    $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $table = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';

    // target: wins needed (0: play forever). winning: the choice that won the revealed round
    // (NULL: a tie). champion_id: who won the game.
    $db->exec("CREATE TABLE IF NOT EXISTS rooms (
        id $id,
        room_key CHAR(8) NOT NULL UNIQUE,
        version INT NOT NULL DEFAULT 1,
        round INT NOT NULL DEFAULT 1,
        revealed SMALLINT NOT NULL DEFAULT 0,
        revealed_at INT NULL,
        winning VARCHAR(8) NULL,
        target SMALLINT NOT NULL DEFAULT 0,
        champion_id INT NULL,
        master_id INT NULL,
        master_away SMALLINT NOT NULL DEFAULT 0,
        created_at INT NOT NULL
    )$table");
    // finalist: plays the bonus rounds after several players reached the target together.
    $db->exec("CREATE TABLE IF NOT EXISTS members (
        id $id,
        room_id INT NOT NULL,
        name VARCHAR(10) NOT NULL,
        name_key VARCHAR(20) NOT NULL,
        color VARCHAR(8) NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        pick VARCHAR(8) NULL,
        wins INT NOT NULL DEFAULT 0,
        finalist SMALLINT NOT NULL DEFAULT 0,
        last_seen INT NOT NULL,
        leaving_since INT NULL,
        streaming_until INT NULL,
        stream_id CHAR(16) NULL,
        UNIQUE (room_id, name_key)
    )$table");
    try {
        $db->exec('CREATE INDEX members_streaming ON members (streaming_until)');
    } catch (PDOException) {
        // Already there (made by a request running at the same moment).
    }
}
