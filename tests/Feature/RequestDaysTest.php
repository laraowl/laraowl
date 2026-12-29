<?php

use App\Models\Project;
use App\Services\RequestDays;
use App\Services\RollupWriter;
use Illuminate\Support\Facades\DB;

test('incremental request days survive replay, partial periods, late writes and scope changes', function () {
    $this->travelTo(now()->setTime(23, 59));
    $project = Project::factory()->create();
    $today = today()->toDateString();
    $previous = today()->subDay()->toDateString();
    $calls = [];
    $source = function ($start, $end, $days) use (&$calls) {
        $calls[] = [$start, $end, $days];
        $data = [];
        foreach ($days as $day) {
            $row = array_fill_keys(RollupWriter::additiveColumns(), 0);
            $row['count'] = $row['count_duration'] = $row['lat_le_10000'] = 3;
            $data[$day] = ['total' => $row, 'groups' => [$row + ['hash' => 'x', 'users' => ['a', 'b']]]];
        }

        return $data;
    };
    expect(RequestDays::refresh($project, 'one', $source))->toBe(31)
        ->and(RequestDays::refresh($project, 'one', $source))->toBe(0)
        ->and(RequestDays::read($project, 'two', '7d', $source))->toBeNull();
    [$series, $groups] = RequestDays::read($project, 'one', '7d', $source);
    expect($calls)->toHaveCount(1)->and($series)->toHaveCount(7)
        ->and($groups['x']['count'])->toBe(21)->and($groups['x']['affected'])->toBe(2)
        ->and($groups['x']['lat_le_10000'])->toBe(21);
    RequestDays::invalidate($project->id, [$previous]);
    RequestDays::invalidate($project->id, [$previous]);
    $live = RequestDays::read($project, 'one', '7d', $source);
    expect($live)->toBe([$series, $groups])->and($calls[1][2])->toBe([$previous])
        ->and(RequestDays::refresh($project, 'one', $source))->toBe(1);
    $this->travelTo(today()->setTime(11, 44));
    RequestDays::read($project, 'one', '7d', $source);
    expect(end($calls)[0])->toBe(today()->subDays(7)->toDateString().' 11:45:00');
    RequestDays::invalidate($project->id, [$today]);
    $mixed = RequestDays::read($project, 'one', '7d', $source);
    expect(end($calls)[2])->toBe([today()->subDays(7)->toDateString(), $today])
        ->and($mixed[1]['x']['count'])->toBe(24);
    $n = RequestDays::refresh($project, 'one', function () use ($project, $today) {
        RequestDays::invalidate($project->id, [$today]);

        return [];
    });
    expect($n)->toBe(0)->and(DB::table('request_days')->where('day', $today)->value('payload'))->toBeNull()
        ->and(RequestDays::refresh($project, 'one', $source))->toBe(1);
});
