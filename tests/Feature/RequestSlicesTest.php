<?php

use App\Services\RequestDays;
use App\Services\RequestSlices;
use App\Services\RollupWriter;

test('ten minute slices merge exact counters, histograms and distinct users across hours', function () {
    $part = function ($users, $latency) {
        $row = ['count' => count($users), 'lat_le_'.$latency => count($users),
            'sum_duration' => count($users) * $latency, 'count_duration' => count($users),
            'max_duration' => $latency, 'min_duration' => $latency] + array_fill_keys(RollupWriter::additiveColumns(), 0);

        return ['total' => $row, 'users' => $users, 'groups' => [$row + ['hash' => 'route', 'users' => $users]]];
    };
    $data = [
        '2026-12-31 10:50:00' => $part(['a', 'b'], 10000),
        '2026-12-31 10:40:00' => $part(['a', 'c'], 250000),
        '2026-12-31 11:00:00' => $part(['b', 'd'], 10000),
    ];
    $hours = RequestSlices::collapse($data, true);
    [$series, $groups] = RequestDays::combine($hours);
    expect(array_column($series, 'active_users'))->toBe([3, 2])
        ->and($groups['route'])->toMatchArray(['affected' => 4, 'count' => 6, 'lat_le_10000' => 4,
            'lat_le_250000' => 2, 'max_duration' => 250000, 'min_duration' => 10000])
        ->and(RequestSlices::collapse($data, false)['2026-12-31']['total']['active_users'])->toBe(4);
});

test('slice boundary timestamps round down across midnight', function () {
    expect(RequestSlices::floor('2026-12-31 23:59:59'))->toBe('2026-12-31 23:50:00')
        ->and(RequestSlices::floor('2027-01-01 00:00:00'))->toBe('2027-01-01 00:00:00');
});

test('a partial, missing or revised slice prevents use of the full hour', function () {
    $check = new ReflectionMethod(RequestSlices::class, 'wholeHour');
    $start = '2026-12-31 10:00:00';
    $end = '2026-12-31 10:59:59';
    $rows = collect();
    foreach (range(0, 5) as $i) {
        $rows["2026-12-31 10:{$i}0:00"] = (object) ['revision' => 'v1', 'payload' => 'valid'];
    }
    expect($check->invoke(null, $rows, $start, $end, 'v1'))->toBeTrue()
        ->and($check->invoke(null, $rows, $start, '2026-12-31 10:59:58', 'v1'))->toBeFalse();
    $rows['2026-12-31 10:30:00']->revision = 'v2';
    expect($check->invoke(null, $rows, $start, $end, 'v1'))->toBeFalse();
    $rows->forget('2026-12-31 10:30:00');
    expect($check->invoke(null, $rows, $start, $end, 'v1'))->toBeFalse();
});

test('sparse request metrics preserve zero minima, identifiers and user sets', function () {
    $row = ['min_duration' => 0, 'label' => '0', 'users' => ['0'], 'count' => 2, 'lat_le_5000' => 2]
        + array_fill_keys(RollupWriter::additiveColumns(), 0);
    $part = ['groups' => ['a' => $row]];
    $packed = RequestDays::compact($part + ['hour' => $part]);
    expect($packed['groups']['a'])->not->toHaveKey('server_error_count')
        ->and(RequestDays::expand($packed['hour']))->toEqual($part);
});
