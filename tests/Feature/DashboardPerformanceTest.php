<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\RecordService;
use Illuminate\Support\Facades\Cache;

test('dashboard counts all unique users across hours without exposing the window count', function () {
    $project = Project::factory()->create();
    $batch = array_map(fn ($i) => ['t' => 'request', 'user' => (string) $i], range(1, 8));
    app(IngestService::class)->ingest($project, $batch);
    $this->travel(2)->hours();
    app(IngestService::class)->ingest($project, $batch);
    $data = app(RecordService::class)->dashboard($project, '24h');
    expect($data['auth_users_count'])->toBe(8)
        ->and($data['stats']['requests'])->toBe(16)
        ->and($data['active_users'])->toHaveCount(5)
        ->and($data['active_users']->first()->toArray())->not->toHaveKey('distinct_total');
});

test('dashboard snapshots isolate projects and periods, expire and bypass custom dates', function () {
    config(['laraowl.dashboard_cache_store' => 'array', 'laraowl.dashboard_cache_seconds' => 5]);
    $project = Project::factory()->create();
    $records = app(RecordService::class);
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(0);
    app(IngestService::class)->ingest($project, [['t' => 'request', 'user' => '9']]);
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(0)
        ->and($records->dashboard($project, '24h')['total_requests'])->toBe(1)
        ->and($records->dashboard(Project::factory()->create(), '24h')['total_requests'])->toBe(0)
        ->and($records->dashboard($project, '1h', '2025-01-01')['total_requests'])->toBe(1);
    $this->travel(6)->seconds();
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(1);
});

test('a Redis outage falls back to the live dashboard', function () {
    if (! class_exists(RedisException::class)) {
        $this->markTestSkipped('Requires phpredis');
    }
    $project = Project::factory()->create();
    config(['laraowl.dashboard_cache_seconds' => 5]);
    Cache::shouldReceive('store')->once()->with('redis')
        ->andThrow(new RedisException('offline'));
    expect(app(RecordService::class)->dashboard($project, '1h')['total_requests'])->toBe(0);
});

test('uncached dashboard preserves minute keys across midnight and separates project users', function () {
    $this->travelTo(now()->setTime(23, 59, 30));
    $project = Project::factory()->create();
    $ingest = app(IngestService::class);
    $ingest->ingest($project, [['t' => 'request', 'user' => 'a']]);
    $this->travel(1)->minute();
    $ingest->ingest($project, [['t' => 'request', 'user' => 'a'], ['t' => 'request', 'user' => 'b']]);
    $ingest->ingest(Project::factory()->create(), [['t' => 'request', 'user' => 'c']]);

    $data = app(RecordService::class)->getDashboardStats($project, '24h');
    $last = array_slice($data['timeSeries'], -2);
    expect($data['timeSeries'])->toHaveCount(1440)
        ->and(array_column($last, 'minute'))->toBe(['23:59', '00:00'])
        ->and(array_column($last, 'active_users'))->toBe([1, 2])
        ->and($data['auth_users_count'])->toBe(2)
        ->and($data['active_users']->first()->user_id)->toBe('a')
        ->and((int) $data['active_users']->first()->request_count)->toBe(2);
});
