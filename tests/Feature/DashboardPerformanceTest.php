<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\RecordService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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

test('dashboard snapshots refresh on ingest, isolate projects and bypass custom dates', function () {
    config(['laraowl.dashboard_cache_store' => 'array', 'laraowl.dashboard_cache_seconds' => 5]);
    $project = Project::factory()->create();
    $records = app(RecordService::class);
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(0);
    app(IngestService::class)->ingest($project, [['t' => 'request', 'user' => '9']]);
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(1)
        ->and($records->dashboard($project, '24h')['total_requests'])->toBe(1)
        ->and($records->dashboard(Project::factory()->create(), '24h')['total_requests'])->toBe(0)
        ->and($records->dashboard($project, '1h', '2025-01-01')['total_requests'])->toBe(1);
    $this->travel(6)->seconds();
    expect($records->dashboard($project, '1h')['total_requests'])->toBe(1);
});

test('a cached dashboard sends the browser the same data as a fresh one', function () {
    // Serialize like Redis does. config/cache.php sets serializable_classes => false, so a cached
    // object comes back incomplete and the browser gets {...} where it expects a list.
    config([
        'cache.stores.serialized' => ['driver' => 'array', 'serialize' => true],
        'laraowl.dashboard_cache_store' => 'serialized',
        'laraowl.dashboard_cache_seconds' => 5,
    ]);
    $this->freezeTime();
    $project = Project::factory()->create();
    app(IngestService::class)->ingest($project, [
        ['t' => 'request', 'user' => '9'],
        ['t' => 'exception', 'user' => '9', 'class' => 'RuntimeException', 'message' => 'Failed'],
    ]);
    $records = app(RecordService::class);
    $fresh = json_decode(json_encode($records->dashboard($project, '1h')), true);

    DB::enableQueryLog();
    $cached = json_decode(json_encode($records->dashboard($project, '1h')), true);

    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'record_rollups')))->toBeEmpty()
        ->and($fresh['active_users'])->toHaveCount(1)
        ->and($fresh['impacted_users'])->toHaveCount(1)
        ->and($fresh['recent_issues'])->toHaveCount(1)
        ->and($cached)->toBe($fresh);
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

test('both dashboard windows quote the signal alias for the current database', function () {
    $project = Project::factory()->create();
    $db = DB::connection();
    $db->enableQueryLog();
    app(RecordService::class)->getDashboardStats($project, '1h');
    $queries = collect($db->getQueryLog())->pluck('query')
        ->filter(fn ($sql) => str_contains($sql, "THEN 'jobs' ELSE type END AS"));
    expect($queries)->toHaveCount(2);
    foreach ($queries as $sql) {
        expect($sql)->toContain('END AS '.$db->getQueryGrammar()->wrap('signal'));
    }
});

test('dashboard comparison includes the running minute and preserves custom day boundaries', function () {
    $this->travelTo(now()->setDate(2026, 12, 31)->setTime(23, 59, 30));
    $project = Project::factory()->create();
    $records = app(RecordService::class);
    expect($records->chartContext($project, 'dashboard', '1h', null, null)['baseline'])
        ->toBe('2026-12-31 22:00 – 2026-12-31 22:59')
        ->and($records->chartContext($project, 'dashboard', 'custom', '2026-12-31', '2027-01-01')['baseline'])
        ->toBe('2026-12-29 00:00 – 2026-12-30 23:59');
});

test('dashboard cache preserves lists across serialized reads and recovers from corrupt entries', function (bool $populated) {
    config([
        'cache.stores.serialized' => ['driver' => 'array', 'serialize' => true],
        'laraowl.dashboard_cache_store' => 'serialized',
        'laraowl.dashboard_cache_seconds' => 5,
    ]);
    $this->freezeTime();
    $project = Project::factory()->create();
    if ($populated) {
        app(IngestService::class)->ingest($project, [
            ['t' => 'request', 'user' => '9'],
            ['t' => 'exception', 'user' => '9', 'class' => 'RuntimeException', 'message' => 'Failed'],
        ]);
    }
    $records = app(RecordService::class);
    $read = fn () => json_encode($records->dashboard($project, '1h'), JSON_THROW_ON_ERROR);
    $fresh = $read();
    DB::enableQueryLog();
    $cached = $read();
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'record_rollups')))->toBeEmpty();
    $payload = json_decode($cached);
    foreach (['active_users', 'impacted_users', 'recent_issues'] as $field) {
        expect($payload->$field)->toBeArray()->toHaveCount((int) $populated);
    }
    expect($cached)->toBe($fresh);
    $cache = Cache::store('serialized');
    $key = array_key_first($cache->getStore()->all());
    $cache->put($key, '{invalid', 5);
    expect($read())->toBe($fresh)->and($read())->toBe($fresh);
})->with([true, false]);
