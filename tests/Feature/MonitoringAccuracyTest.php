<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\RecordService;

test('release measurements distinguish missing values and replayed requests', function () {
    $project = Project::factory()->create();
    $key = (string) Illuminate\Support\Str::uuid();
    $rows = array_map(fn ($n) => ['t' => 'request', 'deploy' => 'build17', 'status_code' => 200, 'duration' => $n * 1000]
        + ($n === 3 ? [] : ['queries' => $n === 1 ? 0 : 4, 'peak_memory_usage' => 2097152]), [1, 2, 3]);
    foreach ([1, 2] as $_) {
        app(IngestService::class)->ingest($project, $rows, $key);
    }
    $r = App\Services\Releases::report($project, null)['items'][0];
    expect($r['requests'])->toBe(3)->and($r['timed'])->toBe(3)->and($r['p50'])->toEqual(2)
        ->and($r['p99'])->toEqual(3)->and($r['queries_samples'])->toBe(2)->and($r['queries'])->toEqual(2)
        ->and($r['peak_memory_usage'])->toEqual(2);
});
