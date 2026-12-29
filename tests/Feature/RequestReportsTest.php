<?php

use App\Events\ProjectDataIngested;
use App\Models\Project;
use App\Services\IngestService;
use App\Services\RequestReports;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

test('report versions change before broadcast and delayed readers cannot restore stale data', function () {
    $this->freezeTime();
    $project = Project::factory()->create();
    $open = fn ($p) => RequestReports::open($p, 'community', '30d', 'total', 'desc');
    $other = Project::factory()->create();
    $before = $open($project);
    $untouched = $open($other);
    $observed = null;
    Event::listen(ProjectDataIngested::class, function ($event) use (&$observed, $open) {
        $observed = $open($event->project)->revision;
    });

    RequestReports::materialize($before, now()->startOfMinute()->toDateTimeString(), function () use ($project) {
        app(IngestService::class)->ingest($project, [['t' => 'request', 'status_code' => 200]]);

        return ['total' => 0];
    });

    expect($observed)->not->toBeNull()->not->toBe($before->revision)
        ->and($open($project)->payload)->toBeNull()
        ->and($open($other)->revision)->toBe($untouched->revision);
});

test('hourly buckets distinguish exact windows and expire at a minute boundary', function () {
    $this->freezeTime();
    $project = Project::factory()->create();
    $read = fn ($end, $value) => RequestReports::hourly($project, 'community', '2026-12-25 10:03', $end,
        fn () => [['count' => $value]])[0]['count'];
    expect($read('2026-12-25 10:30', 1))->toBe(1)
        ->and($read('2026-12-25 10:30', 2))->toBe(1)
        ->and($read('2026-12-25 10:31', 3))->toBe(3);
    $this->travel(1)->minute();
    expect($read('2026-12-25 10:31', 4))->toBe(4);
    $this->travel(16)->minutes();
    RequestReports::warm();
    expect(DB::table('request_reports')->where('project_id', $project->id)->count())->toBe(0);
});
