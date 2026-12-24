<?php

use App\Events\TelemetryBatchRecorded;
use App\Models\Project;
use App\Services\DeliveryInbox;
use App\Services\DeliveryOutbox;
use App\Services\TelemetryPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('an accepted batch survives a missing queue job and a transaction failure', function () {
    config(['queue.default' => 'database']);
    $project = Project::factory()->create();
    $this->withToken($project->api_token)->withHeader('X-Laraowl-Batch-Id', (string) Str::uuid());
    $this->postJson('/api/records', ['t' => 'log', 'message' => 'ok'])->assertOk();
    $this->postJson('/api/records', ['t' => 'log', 'message' => 'ok'])->assertOk();
    $this->assertDatabaseCount('jobs', 1);
    $this->postJson('/api/records', ['t' => 'log', 'message' => 'changed'])->assertConflict();
    DB::table('jobs')->delete();
    $this->travel(3)->minutes();
    $inbox = app(DeliveryInbox::class);
    $inbox->recover();
    $inbox->recover();
    $this->assertDatabaseCount('jobs', 1);
    $attempt = 0;
    Event::listen(TelemetryBatchRecorded::class, function () use (&$attempt) {
        if (++$attempt === 1) {
            throw new RuntimeException('roll back');
        }
    });
    $job = Queue::connection('database')->pop();
    $job->fire();
    $job->delete();
    $this->assertDatabaseCount('records', 0);
    $this->assertDatabaseCount('ingest_receipts', 0);
    $row = DB::table('delivery_inbox')->sole();
    expect((int) $row->attempts)->toBe(1);
    $this->travel(2)->minutes();
    $inbox->recover();
    $job = Queue::connection('database')->pop();
    $job->fire();
    $job->delete();
    $inbox->process($row->id);
    $this->assertDatabaseCount('delivery_inbox', 0);
    $this->assertDatabaseCount('records', 1);
    $this->assertDatabaseCount('ingest_receipts', 1);
});

test('a failed alert retries outside ingestion without double counting', function () {
    $project = Project::factory()->create();
    $target = $project->integrations()->create(['type' => 'webhook', 'name' => 'fixture', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    $project->alertRules()->create(['name' => 'Errors', 'event_type' => 'new_exception', 'settings' => [], 'is_enabled' => true])->integrations()->attach($target);
    $levels = [];
    Http::fake(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response('', count($levels) === 1 ? 503 : 200);
    });
    $start = DB::transactionLevel();
    $body = ['t' => 'exception', 'class' => 'Example', 'message' => 'Test'];
    $this->withToken($project->api_token)->withHeader('X-Laraowl-Batch-Id', (string) Str::uuid());
    $this->postJson('/api/records', $body)->assertOk();
    expect(DB::table('alert_deliveries')->where('transport', 'integration')->whereNotNull('available_at')->count())->toBe(1);
    $this->postJson('/api/ingest', $body)->assertOk();
    $this->travel(3)->minutes();
    DeliveryOutbox::recover();
    DeliveryOutbox::recover();
    expect($levels)->toBe([$start, $start]);
    $this->assertDatabaseHas('alert_deliveries', ['transport' => 'integration', 'status' => 'sent', 'payload' => null, 'available_at' => null]);
    $this->assertDatabaseCount('records', 1);
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->count())->toBe(1);
});

test('expired leases recover a committed notification once and active leases survive cleanup', function () {
    $project = Project::factory()->create();
    $target = $project->integrations()->create(['type' => 'webhook', 'name' => 'fixture', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    Http::fake(['*' => Http::response('', 200)]);
    $intent = ['project_id' => $project->id, 'integration_id' => $target->id, 'transport' => 'integration', 'status' => 'queued', 'payload' => json_encode(['Title', 'Message']), 'created_at' => now()->subDays(9), 'lease' => (string) Str::uuid()];
    DB::table('alert_deliveries')->insert([['available_at' => now()->addMinute()] + $intent, ['available_at' => null] + $intent]);
    app(TelemetryPolicy::class)->prune();
    DeliveryOutbox::recover();
    Http::assertNothingSent();
    expect(DB::table('alert_deliveries')->where('transport', 'integration')->whereNotNull('available_at')->count())->toBe(1);
    $this->travel(2)->minutes();
    DeliveryOutbox::recover();
    DeliveryOutbox::recover();
    Http::assertSentCount(1);
    $this->assertDatabaseHas('alert_deliveries', ['transport' => 'integration', 'status' => 'sent', 'payload' => null, 'available_at' => null]);
});

test('quarantined inbox work can be retried without changing its original identity', function () {
    config(['queue.default' => 'database']);
    $project = Project::factory()->create();
    $inbox = app(DeliveryInbox::class);
    $inbox->accept($project, [['t' => 'log', 'event_id' => 'e']]);
    $row = DB::table('delivery_inbox')->sole();
    $fail = true;
    Event::listen(TelemetryBatchRecorded::class, function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('failed');
        }
    });
    for ($i = 0; $i < 5; $i++) {
        $this->travel(10)->minutes();
        $inbox->process($row->id);
    }
    $this->assertDatabaseHas('delivery_inbox', ['id' => $row->id, 'available_at' => null, 'attempts' => 5]);
    $this->assertDatabaseCount('event_receipts', 0);
    $fail = false;
    $this->artisan('laraowl:retry-delivery', ['direction' => 'inbox', 'id' => $row->id])->assertSuccessful();
    $inbox->process($row->id);
    $this->assertDatabaseHas('ingest_receipts', ['batch_id' => $row->batch_id, 'accepted_count' => 1]);
    $this->travel(25)->hours();
    app(TelemetryPolicy::class)->prune();
    $this->assertDatabaseCount('event_receipts', 0);
    $this->assertDatabaseCount('ingest_receipts', 0);
    $this->assertDatabaseCount('records', 1);
});
