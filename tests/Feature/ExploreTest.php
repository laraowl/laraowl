<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertService;
use App\Services\IngestService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->member = User::factory()->create();
    $this->project = Project::factory()->create(['team_id' => $this->member->currentTeam->id]);
    $this->other = Project::factory()->create();
    $this->prefix = '/'.$this->member->currentTeam->slug.'/'.$this->project->slug;
    $this->actingAs($this->member);
});

test('alert rules reject integrations outside their project on create and edit', function () {
    $channel = $this->other->integrations()->create(['name' => 'Other', 'type' => 'slack', 'data' => []]);
    $data = ['name' => 'Test', 'event_type' => 'error_spike', 'settings' => ['throttle_period' => 10], 'is_enabled' => true];
    $bad = $data + ['integration_ids' => [$channel->id]];
    $this->postJson($this->prefix.'/alerts', $bad)->assertUnprocessable()->assertJsonValidationErrors('integration_ids.0');
    $rule = $this->project->alertRules()->create($data);
    $this->patchJson($this->prefix.'/alerts/'.$rule->id, $bad)->assertUnprocessable()->assertJsonValidationErrors('integration_ids.0');
    expect($rule->integrations()->count())->toBe(0);
    $rule->integrations()->attach($channel);
    $this->get($this->prefix.'/integrations')->assertInertia(fn (AssertableInertia $page) => $page->has('alert_rules.0.integrations', 0));
});

test('search, storage and event details only include matching project records', function () {
    foreach ([$this->project, $this->other] as $project) {
        app(IngestService::class)->ingest($project, [
            ['t' => 'request', 'route_path' => '/checkout', 'duration' => 5000, 'trace_id' => 'abc'],
            ['t' => 'custom-event', 'name' => 'checkout.done', 'properties' => ['cart' => 71]],
            ['t' => 'log', 'message' => '100% complete'],
        ]);
    }
    $this->get($this->prefix.'/search?q=CHECKOUT')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('results.data', 2));
    $this->get($this->prefix.'/search?q=%25')->assertInertia(fn (AssertableInertia $p) => $p->has('results.data', 1));
    $this->get($this->prefix.'/events?q=checkout')->assertInertia(fn (AssertableInertia $p) => $p->has('results.data', 1)->where('results.data.0.properties.cart', 71));
    $this->get($this->prefix.'/storage')->assertInertia(fn (AssertableInertia $p) => $p->has('storage', 3)->where('storage.0.entries', fn ($count) => (int) $count === 1)->where('storage.0.bytes', fn ($bytes) => (int) $bytes > 0));
    $this->travel(2)->hours();
    $this->get($this->prefix.'/events?period=1h')->assertInertia(fn (AssertableInertia $p) => $p->has('results.data', 0));
});

test('inbox honors throttling, scopes notices and keeps read state per member', function () {
    foreach ([$this->project, $this->other] as $project) {
        $project->alertRules()->create(['name' => 'Errors', 'event_type' => 'error_spike', 'settings' => ['throttle_period' => 60], 'is_enabled' => true]);
        app(AlertService::class)->notifyErrorSpike($project, 10, 5);
        app(AlertService::class)->notifyErrorSpike($project, 10, 5);
    }
    $path = $this->prefix.'/inbox';
    $id = DB::table('project_notices')->where('project_id', $this->project->id)->value('id');
    $foreign = DB::table('project_notices')->where('project_id', $this->other->id)->value('id');
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 1)->has('results.data', 1));
    $this->patch($path.'/'.$foreign, ['read' => true])->assertNotFound();
    $this->patch($path.'/'.$id, ['read' => true])->assertRedirect();
    $this->get($path.'?unread=1')->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 0)->has('results.data', 0));
    $peer = User::factory()->create();
    $this->member->currentTeam->members()->attach($peer, ['role' => TeamRole::Owner->value]);
    $this->actingAs($peer)->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 1));
    $this->actingAs($this->member)->patch($path.'/'.$id, ['read' => false])->assertRedirect();
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 1));
});
