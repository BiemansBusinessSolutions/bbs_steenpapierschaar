<?php
declare(strict_types=1);

/*
 * The test suite: php tests/run.php. No framework; tests use an in-memory SQLite database. Each
 * tests/*_test.php file calls test() for its cases. Exits 1 when any test fails.
 */

if (PHP_SAPI !== 'cli') exit;

putenv('RPS_ENV_FILE=' . __DIR__ . '/no-such-file.env');
foreach (glob(dirname(__DIR__) . '/src/*.php') as $file) require_once $file;

$GLOBALS['tests'] = [0, []];

function test(string $name, callable $body): void
{
    $GLOBALS['tests'][0]++;
    try {
        $body();
    } catch (Throwable $ex) {
        $GLOBALS['tests'][1][] = "$name\n    " . get_class($ex) . ': ' . $ex->getMessage()
            . ' (' . basename($ex->getFile()) . ':' . $ex->getLine() . ')';
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what ? "$what: " : '') . 'expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

function truthy(mixed $actual, string $what): void
{
    if (!$actual) throw new RuntimeException("$what: expected true");
}

/** Asserts that $body throws a GameError with this reason. */
function throws(string $reason, callable $body): void
{
    try {
        $body();
    } catch (Throwable $ex) {
        if ($ex instanceof GameError && $ex->reason === $reason) return;
        throw new RuntimeException("expected GameError($reason), got " . get_class($ex) . ': ' . $ex->getMessage());
    }
    throw new RuntimeException("expected GameError($reason), nothing was thrown");
}

/** A fresh in-memory database with the schema. */
function test_db(): PDO
{
    $db = new PDO('sqlite::memory:', null, null, PDO_OPTIONS);
    ensure_schema($db);
    return $db;
}

/** Creates a battleground at t=1000 with the first name, joins the others; returns their member rows. */
function room_with(PDO $db, array $names): array
{
    $open = open_room($db, array_shift($names), 'red', 1000);
    $members = [member_by_token($db, $open['room'], $open['token'])];
    foreach ($names as $name) {
        $join = join_room($db, $open['room'], $name, 'blue', null, 1000);
        $members[] = member_by_token($db, $open['room'], $join['token']);
    }
    return $members;
}

foreach (glob(__DIR__ . '/*_test.php') as $file) require $file;

[$count, $failures] = $GLOBALS['tests'];
foreach ($failures as $failure) echo "FAIL: $failure\n";
echo ($count - count($failures)) . "/$count tests passed\n";
exit($failures ? 1 : 0);
