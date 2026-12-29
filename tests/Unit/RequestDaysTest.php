<?php

use App\Services\RequestDays;
use App\Services\RollupWriter;

test('request windows merge counters and distinct users within each endpoint', function () {
    $group = fn ($hash, $users, $duration) => [
        'hash' => $hash, 'users' => $users, 'count' => count($users),
        'min_duration' => $duration, 'max_duration' => $duration,
        'sum_duration' => $duration * count($users),
        'lat_le_10000' => count($users),
    ] + array_fill_keys(RollupWriter::additiveColumns(), 0);

    [$series, $groups] = RequestDays::combine([
        '10:00' => ['total' => ['count' => 2], 'groups' => [$group('a', ['0', '1'], 200)]],
        '11:00' => [],
        '12:00' => ['total' => ['count' => 3], 'groups' => [
            $group('a', ['1', '2'], 100), $group('b', ['1'], 500),
        ]],
    ]);

    expect(array_column($series, 'slot'))->toBe(['10:00', '12:00'])
        ->and(array_sum(array_column($series, 'count')))->toBe(5)
        ->and($groups['a'])->toMatchArray([
            'count' => 4, 'affected' => 3, 'min_duration' => 100,
            'max_duration' => 200, 'sum_duration' => 600, 'lat_le_10000' => 4,
        ])->not->toHaveKey('users')
        ->and($groups['b']['affected'])->toBe(1);
});
