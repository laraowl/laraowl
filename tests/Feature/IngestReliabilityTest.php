<?php

use App\Jobs\ProcessIngestedRecords;
use App\Models\Project;
use App\Services\IngestService;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Log;

test('large ingest batches survive queue serialization without altering records', function () {
    config(['queue.default' => 'redis']);
    $project = Project::factory()->create();
    $records = array_fill(0, 100, ['t' => 'query', 'sql' => str_repeat('select ? ', 20), 'duration' => 100.0, 'user' => '١']);
    $payload = serialize(new ProcessIngestedRecords($project, $records));
    config(['laraowl.compress_ingest' => false]);
    if (function_exists('gzencode')) {
        expect(strlen($payload))->toBeLessThan(strlen(serialize(new ProcessIngestedRecords($project, $records))));
    }
    $service = Mockery::mock(IngestService::class);
    $service->shouldReceive('ingest')->once()->withArgs(fn ($model, $batch) => $model->is($project) && $batch === $records);
    unserialize($payload)->handle($service);
});

test('queue backlog warning includes the connection queue and size', function () {
    Log::spy();
    event(new QueueBusy('redis', 'default', 501));
    Log::shouldHaveReceived('warning')->with('Queue backlog threshold reached', [
        'connection' => 'redis', 'queue' => 'default', 'size' => 501,
    ])->once();
});
