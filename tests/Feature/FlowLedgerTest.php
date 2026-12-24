<?php

use App\Models\Project;
use App\Models\User;
use App\Services\FlowLedger;
use App\Services\TelemetryPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->freezeTime();
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->project = Project::factory()->for($this->owner->currentTeam)->create();
    $this->start = FlowLedger::nowMs();
    $this->withToken($this->project->api_token);
    $this->event = ['definition' => 'fulfilment', 'version' => 1, 'run_id' => 'demo-3', 'environment' => 'test', 'service' => 'nextjs', 'event_id' => 'a', 'step' => 'started', 'occurred_ms' => $this->start];
});

test('flow evidence tolerates reordered transitions and distinguishes conflicts, retries and separate projects', function () {
    $this->travel(10)->seconds();
    $paid = ['event_id' => 'b', 'step' => 'paid', 'attempt' => 2, 'occurred_ms' => $this->start + 1000] + $this->event;
    $this->postJson('/api/flows/events', $paid)->assertOk();
    expect(DB::table('flow_runs')->sole()->state)->toBe('awaiting_start');
    $this->postJson('/api/flows/events', $this->event)->assertOk();
    $this->postJson('/api/flows/events', $paid)->assertOk();
    $this->postJson('/api/flows/events', ['attempt' => 3] + $paid)->assertConflict();
    $this->assertDatabaseCount('flow_events', 2);
    $run = DB::table('flow_runs')->sole();
    expect($run->step)->toBe('paid')->and((int) $run->attempt)->toBe(2)->and($run->next_owner)->toBe('laravel');
    $this->postJson('/api/flows/events', ['environment' => 'stage'] + $this->event)->assertOk();
    $other = Project::factory()->create();
    $this->withToken($other->api_token)->postJson('/api/flows/events', $this->event)->assertOk();
    $this->assertDatabaseCount('flow_runs', 3);
    $base = '/'.$this->owner->currentTeam->slug.'/'.$this->project->slug.'/flows';
    $this->actingAs($this->owner)->get($base)->assertOk()->assertSee('demo-3');
    $this->get($base.'/'.$run->id)->assertOk();
    $this->get($base.'/'.DB::table('flow_runs')->where('project_id', $other->id)->value('id'))->assertNotFound();
});

test('a deadline is observed once and corrected by business time', function (bool $late) {
    $this->postJson('/api/flows/events', $this->event)->assertOk();
    $this->travel(310)->seconds();
    $ledger = app(FlowLedger::class);
    $ledger->scan();
    expect(DB::table('flow_runs')->sole()->state)->toBe('telemetry_gap');
    $this->postJson('/api/flows/health', ['environment' => 'test', 'service' => 'laravel', 'healthy' => true, 'occurred_ms' => FlowLedger::nowMs()])->assertOk();
    $this->travel(61)->seconds();
    $ledger->scan();
    $ledger->scan();
    expect(DB::table('flow_runs')->sole()->state)->toBe('overdue_unconfirmed');
    $done = ['event_id' => 'z', 'step' => 'delivered', 'occurred_ms' => $this->start + ($late ? 331000 : 240000)] + $this->event;
    $this->postJson('/api/flows/events', $done)->assertOk();
    $this->postJson('/api/flows/events', $done)->assertOk();
    $ledger->scan();
    expect(DB::table('flow_runs')->sole()->state)->toBe($late ? 'completed_late' : 'completed')
        ->and(DB::table('flow_observations')->orderBy('id')->pluck('kind')->all())->toBe(['telemetry_gap', 'overdue_unconfirmed', $late ? 'completed_late' : 'corrected_on_time']);
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->count())->toBe(3);
})->with([true, false]);

test('critical flow admission is independent and failure requires explicit evidence', function () {
    config(['laraowl.flow_per_minute' => 2, 'laraowl.intake.max_bytes' => 4]);
    $this->postJson('/api/records', ['t' => 'log'])->assertStatus(413);
    $this->postJson('/api/flows/events', $this->event)->assertOk();
    $this->postJson('/api/flows/events', ['step' => 'failed', 'event_id' => 'b'] + $this->event)->assertOk();
    expect(DB::table('flow_runs')->sole()->state)->toBe('reported_failed');
    $this->postJson('/api/flows/events', $this->event)->assertStatus(429);
});

test('contradictory terminal evidence is retained, notified and pruned by policy', function () {
    $target = $this->project->integrations()->create(['type' => 'webhook', 'name' => 'fixture', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    $this->project->alertRules()->create(['name' => 'Flow', 'event_type' => 'flow_observation', 'settings' => [], 'is_enabled' => true])->integrations()->attach($target);
    Http::fake(['*' => Http::response('', 200)]);
    $this->postJson('/api/flows/events', ['step' => 'delivered', 'event_id' => 'end', 'service' => 'node'] + $this->event)->assertOk();
    $this->postJson('/api/flows/events', $this->event)->assertOk();
    $this->postJson('/api/flows/events', ['step' => 'failed', 'event_id' => 'fail'] + $this->event)->assertOk();
    $this->assertDatabaseHas('flow_runs', ['state' => 'conflicting_evidence']);
    Http::assertSentCount(1);
    $this->travel(91)->days();
    app(TelemetryPolicy::class)->prune();
    foreach (['flow_runs', 'flow_events', 'flow_observations'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

test('flow lists filter starts and pending evidence by period without losing direct access to older runs', function () {
    $ledger = app(FlowLedger::class);
    $old = $ledger->record($this->project, ['occurred_ms' => $this->start - 86400000] + $this->event);
    $ledger->record($this->project, ['run_id' => 'recent'] + $this->event);
    $ledger->record($this->project, ['run_id' => 'pending', 'step' => 'paid', 'service' => 'laravel'] + $this->event);
    $base = '/'.$this->owner->currentTeam->slug.'/'.$this->project->slug.'/flows';
    $this->actingAs($this->owner)->get($base.'?period=1h&state=waiting')->assertInertia(fn ($page) => $page
        ->component('projects/flows/index')->missing('flowVersion')->where('runs.total', 1)->where('runs.data.0.run_key', 'recent')
        ->has('counts.awaiting_start')->missing('events')->missing('selected'));
    $date = now()->subDay()->toDateString();
    $this->get($base."?period=custom&from=$date&to=$date")->assertInertia(fn ($page) => $page
        ->where('runs.total', 1)->where('runs.data.0.run_key', 'demo-3'));
    $this->get($base.'/'.$old->id.'?period=1h')->assertInertia(fn ($page) => $page
        ->component('projects/flows/show')->missing('selected.version')->where('selected.run_key', 'demo-3')->has('events', 1)->missing('runs'));
});

test('flow versions stay internal when displaying saved inbox messages', function () {
    $ledger = app(FlowLedger::class);
    $run = $ledger->record($this->project, $this->event);
    $ledger->record($this->project, ['step' => 'failed', 'event_id' => 'failed'] + $this->event);
    $path = '/'.$this->owner->currentTeam->slug.'/'.$this->project->slug.'/inbox';
    $this->actingAs($this->owner)->getJson($path.'?preview=1')->assertJsonPath('items.0.message', 'Fulfilment · test · demo-3')
        ->assertJsonPath('items.0.href', dirname($path).'/flows/'.$run->id);
    $this->get($path)->assertInertia(fn ($page) => $page->where('results.data.0.message', 'Fulfilment · test · demo-3'));
    $this->assertDatabaseHas('flow_runs', ['id' => $run->id, 'version' => FlowLedger::VERSION]);
});
