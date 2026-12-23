<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Services\TelemetryStore;
use Illuminate\Support\Collection;

test('a regrouped event is counted once and normalized without replacing native fields', function () {
    $a = Project::factory()->create();
    $b = Project::factory()->create();
    $event = ['t' => 'request', 'trace_id' => '00000000-0000-0000-0000-000000000001', 'event_id' => 'work-1', 'span' => 'abcdabcdabcdabcd', 'duration' => 123, 'timestamp' => 1700000000.5, 'service_name' => 'orders', 'environment' => 'stage', 'deploy' => 'r1'];
    $this->withToken($a->api_token)->postJson('/api/records', $event)->assertOk();
    $this->postJson('/api/records', [$event, ['t' => 'log']])->assertOk();
    $this->postJson('/api/records', ['duration' => 999] + $event)->assertConflict();
    $this->withToken($b->api_token)->postJson('/api/records', $event)->assertOk();
    $trace = app(TelemetryStore::class)->trace($a, str_replace('-', '', $event['trace_id']));
    $row = $a->records()->where('type', 'request')->sole();
    expect($trace->sole()->id)->toBe($row->id)->and($row->duration_ns)->toBe(123000)
        ->and($row->event_ns)->toBe(1700000000500000000)->and($row->payload)->toEqual($event)
        ->and($row->environment_name)->toBe('stage')->and($row->release_name)->toBe('r1');
    $this->assertDatabaseCount('records', 3);
});

test('typed backfill is scoped and does not create rollup effects', function () {
    $project = Project::factory()->create();
    $record = Record::factory()->for($project)->create(['payload' => ['t' => 'query', 'duration' => 25]]);
    $store = app(TelemetryStore::class);
    expect($store->backfill($project->id, 0, 1))->toBe($record->id)
        ->and($record->fresh()->duration_ns)->toBe(25000)->and(TelemetryStore::hex(str_repeat('0', 32)))->toBeNull();
    $this->assertDatabaseCount('record_rollups', 0);
});

test('the occurrence reader can be replaced and receives only the authorized project', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $record = Record::factory()->for($project)->create(['trace_id' => 'scope-test']);
    $fake = new class extends TelemetryStore
    {
        public array $calls = [];

        public function trace(Project $project, string $traceId, int $except = 0, int $after = 0): Collection
        {
            $this->calls[] = [$project->id, $traceId, $except];

            return collect();
        }
    };
    $this->app->instance(TelemetryStore::class, $fake);
    $this->actingAs($user)->get(route('records.show', [$user->currentTeam->slug, $project->slug, $record->id]))->assertOk();
    $this->actingAs(User::factory()->create())->get(route('records.show', [$user->currentTeam->slug, $project->slug, $record->id]))->assertStatus(403);
    expect($fake->calls)->toBe([[$project->id, 'scope-test', $record->id]]);
});
