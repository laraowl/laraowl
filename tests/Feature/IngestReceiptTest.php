<?php

use App\Events\ProjectDataIngested;
use App\Events\TelemetryBatchRecorded;
use App\Jobs\ProcessIngestedRecords;
use App\Models\Project;
use App\Models\RecordRollup;
use App\Services\IngestReceipts;
use App\Services\IngestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('batch receipts isolate projects and preserve legitimate identical occurrences', function () {
    Event::fake([ProjectDataIngested::class, TelemetryBatchRecorded::class]);
    $a = Project::factory()->create();
    $b = Project::factory()->create();
    $event = ['t' => 'query', 'sql' => 'select 1'];
    $headers = ['X-Laraowl-Batch-Id' => (string) Str::uuid()];
    $batch = ['records' => [$event, $event]];
    $this->withToken($a->api_token)->postJson('/api/records', $batch, $headers)->assertOk();
    $this->postJson('/api/ingest', $batch, $headers)->assertOk();
    $this->withToken($b->api_token)->postJson('/api/records', $batch, $headers)->assertOk();
    $this->assertDatabaseCount('records', 4);
    $this->assertDatabaseCount('ingest_receipts', 2);
    expect((int) RecordRollup::where('project_id', $a->id)->sum('count'))->toBe(2);
    Event::assertDispatchedTimes(ProjectDataIngested::class, 2);
    Event::assertDispatchedTimes(TelemetryBatchRecorded::class, 2);
    Event::assertDispatched(TelemetryBatchRecorded::class, fn ($e) => $e->projectId === $a->id
        && $e->batchId === $headers['X-Laraowl-Batch-Id'] && $e->records === $batch['records']);
});

test('a failed transactional listener rolls back effects and the serialized job can resume once', function () {
    $project = Project::factory()->create();
    $payload = serialize(new ProcessIngestedRecords($project, [['t' => 'log', 'message' => 'fixture']]));
    $attempts = 0;
    Event::listen(TelemetryBatchRecorded::class, function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new RuntimeException('stage failed');
        }
    });
    $process = fn () => unserialize($payload)->handle(app(IngestService::class));
    expect($process)->toThrow(RuntimeException::class, 'stage failed');
    $this->assertDatabaseCount('ingest_receipts', 0);
    $this->assertDatabaseCount('records', 0);
    $this->assertDatabaseCount('record_rollups', 0);
    $process();
    $process();
    $this->assertDatabaseCount('records', 1);
    expect($attempts)->toBe(2);
});

test('independent legacy posts remain distinct and invalid receipt keys are rejected', function () {
    $project = Project::factory()->create();
    $this->withToken($project->api_token);
    $event = ['t' => 'log', 'message' => 'identical'];
    $this->postJson('/api/records', $event)->assertOk();
    $this->postJson('/api/records', $event)->assertOk();
    $this->postJson('/api/records', $event, ['X-Laraowl-Batch-Id' => 'bad'])->assertUnprocessable();
    $this->assertDatabaseCount('records', 2);
});

test('reusing a committed batch identity with different data never overwrites the original', function () {
    $project = Project::factory()->create();
    $this->withToken($project->api_token)->withHeader('X-Laraowl-Batch-Id', (string) Str::uuid());
    $this->postJson('/api/records', ['t' => 'log', 'message' => 'one'])->assertOk();
    $this->postJson('/api/records', ['t' => 'log', 'message' => 'two'])->assertConflict();
    $this->assertDatabaseCount('records', 1);
    expect(DB::table('ingest_receipts')->count())->toBe(1);
});

test('receipt cleanup preserves current replay protection and leaves telemetry intact', function () {
    $this->freezeTime();
    $project = Project::factory()->create();
    $this->withToken($project->api_token);
    $body = ['t' => 'log', 'message' => 'same'];
    $old = ['X-Laraowl-Batch-Id' => (string) Str::uuid()];
    $current = ['X-Laraowl-Batch-Id' => (string) Str::uuid()];
    $this->postJson('/api/records', $body, $old)->assertOk();
    $this->travel(25)->hours();
    $this->postJson('/api/records', $body, $current)->assertOk();
    IngestReceipts::prune();
    $this->assertDatabaseCount('ingest_receipts', 1);
    $this->postJson('/api/records', $body, $current)->assertOk();
    $this->assertDatabaseCount('records', 2);
    $this->postJson('/api/records', $body, $old)->assertOk();
    $this->assertDatabaseCount('records', 3);
});

test('a job serialized before batch identities still runs', function () {
    $project = Project::factory()->create();
    $job = new ProcessIngestedRecords($project, [['t' => 'log', 'message' => 'legacy']]);
    $data = $job->__serialize();
    unset($data["\0*\0batchId"]);
    $legacy = (new ReflectionClass(ProcessIngestedRecords::class))->newInstanceWithoutConstructor();
    $legacy->__unserialize($data);
    $legacy->handle(app(IngestService::class));
    $this->assertDatabaseCount('records', 1);
    $this->assertDatabaseCount('ingest_receipts', 0);
});

test('two submissions share a queue job and apply rollups once', function () {
    config(['queue.default' => 'database', 'laraowl.compress_ingest' => true]);
    $project = Project::factory()->create();
    $this->withToken($project->api_token)->withHeader('X-Laraowl-Batch-Id', (string) Str::uuid());
    $body = ['records' => array_fill(0, 510, ['t' => 'query', 'sql' => 'select name from items where id = ?', 'duration' => 100])];
    $this->postJson('/api/records', $body)->assertOk();
    $this->postJson('/api/ingest', $body)->assertOk();
    $this->assertDatabaseCount('records', 0);
    $this->assertDatabaseCount('jobs', 1);
    $job = Queue::connection('database')->pop();
    $job->fire();
    $job->delete();
    $this->assertDatabaseCount('ingest_receipts', 1);
    $this->assertDatabaseCount('records', 510);
    expect((int) RecordRollup::where('project_id', $project->id)->sum('count'))->toBe(510);
});

test('transactional staging preserves original ordinals after regrouping', function () {
    $project = Project::factory()->create();
    $batches = [];
    Event::listen(TelemetryBatchRecorded::class, function ($batch) use (&$batches) {
        $batches[] = $batch;
    });
    $event = ['t' => 'log', 'event_id' => 'abc'];
    $this->withToken($project->api_token)->postJson('/api/records', $event)->assertOk();
    $this->postJson('/api/records', [$event, ['t' => 'log'], ['t' => 'log']])->assertOk();
    expect($batches[0]->occurrenceId(0))->toBe($project->id.':event:abc')
        ->and($batches[1]->ordinals)->toBe([1, 2])
        ->and($batches[1]->occurrenceId(0))->toBe($project->id.':batch:'.$batches[1]->batchId.':1')
        ->and($batches[1]->occurrenceId(1))->not->toBe($batches[1]->occurrenceId(0));
});
