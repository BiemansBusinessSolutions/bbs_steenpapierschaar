<?php
declare(strict_types=1);

/* What comes from outside: battleground keys, names, colours, and the refusals. */

/** The HTTP status for each reason a request can be refused. */
const ERROR_STATUS = [
    'bad_request' => 400,
    'not_member'  => 401,
    'not_master'  => 403,
    'room'        => 404,
    'name_taken'  => 409,
    'full'        => 409,
    'busy'        => 409,
    'stale'       => 409,
    'sitting_out' => 409,
    'game_over'   => 409,
    'name'        => 422,
    'color'       => 422,
    'choice'      => 422,
    'target'      => 422,
];

/** A refusal the visitor can act on, sent to the browser as {"error": reason}. */
final class GameError extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}

// 8 characters from 31 that cannot be mistaken for each other (no 0 o 1 l i), about 40 bits, so a
// battleground cannot be found by guessing. Shown as xxxx-xxxx; accepted however typed.
const KEY_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

function new_room_key(): string
{
    $key = '';
    for ($i = 0; $i < 8; $i++) $key .= KEY_ALPHABET[random_int(0, strlen(KEY_ALPHABET) - 1)];
    return $key;
}

function normalize_room_key(string $input): ?string
{
    $key = strtolower((string)preg_replace('/[\s-]+/u', '', $input));
    return preg_match('/^[' . KEY_ALPHABET . ']{8}$/', $key) ? $key : null;
}

/** A player's name, trimmed (Unicode whitespace too), or null when empty, too long or not valid text. */
function clean_name(string $input): ?string
{
    if (!mb_check_encoding($input, 'UTF-8')) return null;
    $name = (string)preg_replace('/^[\s\p{Z}\p{C}]+|[\s\p{Z}\p{C}]+$/u', '', $input);
    if ($name === '' || mb_strlen($name) > NAME_MAX || preg_match('/\p{Cc}/u', $name)) return null;
    return $name;
}

/** Names are unique within a battleground regardless of case. */
function name_key(string $name): string
{
    return mb_strtolower($name);
}
