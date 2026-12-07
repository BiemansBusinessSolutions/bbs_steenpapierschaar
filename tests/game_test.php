<?php
declare(strict_types=1);

/** One pick per member (null: no pick) for the round the room is in or about to start. */
function play_round(PDO $db, array $members, array $picks, int $now): array
{
    $before = room_state($db, $members[0]);
    $round = $before['round'] + ($before['revealed'] ? 1 : 0);
    foreach ($picks as $i => $choice) {
        if ($choice !== null) cast_pick($db, $members[$i], $choice, $round, $now);
    }
    return room_state($db, $members[0]);
}

function wins(array $state): array
{
    return array_column($state['members'], 'wins');
}

test('who beats whom, and the ties', function () {
    same('rock', winning_choice(['rock', 'scissors']));
    same('rock', winning_choice(['scissors', 'rock', 'scissors']));
    same('paper', winning_choice(['rock', 'paper']));
    same('scissors', winning_choice(['paper', 'scissors', 'scissors']));
    same(null, winning_choice(['rock', 'rock', 'rock']));
    same(null, winning_choice(['rock', 'paper', 'scissors']));
});

test('the round reveals only when everyone has picked, and picks stay hidden until then', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b', 'c']);
    $s = play_round($db, $ms, ['rock', 'rock', null], 1000);
    same(false, $s['revealed']);
    same([null, null, null], array_column($s['members'], 'pick'));
    same([true, true, false], array_column($s['members'], 'chosen'));
    cast_pick($db, $ms[2], 'scissors', 1, 1000);
    $s = room_state($db, $ms[0]);
    same(true, $s['revealed']);
    same('rock', $s['winning']);
    same([1, 1, 0], wins($s));
    same([true, true, false], array_column($s['members'], 'crown'));
});

test('a lone player is never revealed', function () {
    $db = test_db();
    $ms = room_with($db, ['a']);
    same(false, play_round($db, $ms, ['rock'], 1000)['revealed']);
});

test('the next round starts with a pick, but not before the hold and not for a stale round', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b']);
    play_round($db, $ms, ['rock', 'paper'], 1000);
    throws('stale', fn() => cast_pick($db, $ms[0], 'rock', 2, 1000 + REVEAL_HOLD - 1));
    throws('stale', fn() => cast_pick($db, $ms[0], 'rock', 1, 2000));
    cast_pick($db, $ms[0], 'rock', 2, 1000 + REVEAL_HOLD);
    $s = room_state($db, $ms[0]);
    same([2, false, [true, false], [0, 1]], [$s['round'], $s['revealed'], array_column($s['members'], 'chosen'), wins($s)]);
});

test('first to the target wins the game; a new game resets', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b']);
    new_game($db, $ms[0], 2);
    same(null, play_round($db, $ms, ['rock', 'scissors'], 1000)['champion']);
    $s = play_round($db, $ms, ['paper', 'rock'], 2000);
    same((int)$ms[0]['id'], $s['champion']);
    throws('game_over', fn() => cast_pick($db, $ms[1], 'rock', 3, 3000));
    new_game($db, $ms[0], 2);
    $s = room_state($db, $ms[0]);
    same([null, 1, false, [0, 0]], [$s['champion'], $s['round'], $s['revealed'], wins($s)]);
});

test('two reaching the target together play bonus rounds until one wins', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b', 'c']);
    new_game($db, $ms[0], 1);
    $s = play_round($db, $ms, ['rock', 'rock', 'scissors'], 1000);
    same([true, null, [true, true, false]], [$s['bonus'], $s['champion'], array_column($s['members'], 'finalist')]);
    throws('sitting_out', fn() => cast_pick($db, $ms[2], 'rock', 2, 2000));
    $s = play_round($db, $ms, ['paper', 'paper', null], 2000);
    same([true, null, null], [$s['revealed'], $s['winning'], $s['champion']]);
    $s = play_round($db, $ms, ['paper', 'rock', null], 3000);
    same([false, (int)$ms[0]['id']], [$s['bonus'], $s['champion']]);
});

test('a finalist leaving hands the game to the other', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b', 'c']);
    new_game($db, $ms[0], 1);
    play_round($db, $ms, ['rock', 'rock', 'scissors'], 1000);
    leave($db, $ms[1], false, 2000);
    same((int)$ms[0]['id'], room_state($db, $ms[0])['champion']);
});

test('the one still to pick leaving completes the round', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b', 'c']);
    play_round($db, $ms, ['paper', 'rock', null], 1000);
    leave($db, $ms[2], false, 1000);
    $s = room_state($db, $ms[0]);
    same([true, 'paper', [1, 0]], [$s['revealed'], $s['winning'], wins($s)]);
});

test('names, colours and targets are checked', function () {
    $db = test_db();
    throws('name', fn() => open_room($db, 'elevenchars', 'red', 1000));
    throws('name', fn() => open_room($db, "  \t ", 'red', 1000));
    throws('color', fn() => open_room($db, 'a', 'beige', 1000));
    $ms = room_with($db, ['tenletters', 'b']);
    throws('not_master', fn() => new_game($db, $ms[1], 3));
    throws('target', fn() => new_game($db, $ms[0], MAX_TARGET + 1));
    throws('name_taken', fn() => join_room($db, $ms[0]['room_key'], 'B', 'red', null, 1000));
});

test('the API wants its header, and hides nothing it should not', function () {
    $db = test_db();
    same(400, handle_api($db, 'POST', '/api/open', [], ['name' => 'a', 'color' => 'red'], [], [], 1000)['status']);
    $o = handle_api($db, 'POST', '/api/open', [], ['name' => 'a', 'color' => 'red'], [], ['x-rps' => '1'], 1000);
    same(200, $o['status']);
    $cookies = [$o['cookie']['name'] => $o['cookie']['value']];
    $room = $o['json']['room'];
    same(401, handle_api($db, 'GET', '/state', ['room' => $room], [], [], [], 1000)['status']);
    same(204, handle_api($db, 'POST', '/api/pick', [], ['room' => $room, 'round' => 1, 'choice' => 'rock'], $cookies, ['x-rps' => '1'], 1000)['status']);
    same(422, handle_api($db, 'POST', '/api/pick', [], ['room' => $room, 'round' => 1, 'choice' => 'lizard'], $cookies, ['x-rps' => '1'], 1000)['status']);
});

test('waiting requests are capped site-wide', function () {
    $db = test_db();
    $ms = room_with($db, ['a', 'b']);
    truthy(stream_admit($db, (int)$ms[0]['id'], 1000, 1) !== null, 'first');
    same(null, stream_admit($db, (int)$ms[1]['id'], 1000, 1));
});

test('the long poll answers at once on news, 204 when quiet, and says poll above the cap', function () {
    $db = test_db();
    $o = open_room($db, 'a', 'red', time());
    $cookies = ['rps_' . $o['room'] => $o['token']];
    $state = wait_for_change($db, $o['room'], '0', $cookies, 1, 0.1);
    same(200, $state['status']);
    same(204, wait_for_change($db, $o['room'], (string)$state['json']['version'], $cookies, 1, 0.4)['status']);
    same(['poll' => true], wait_for_change($db, $o['room'], (string)$state['json']['version'], $cookies, 0, 0.4)['json']);
});
