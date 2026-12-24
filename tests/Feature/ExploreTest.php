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
    $this->get($this->prefix.'/settings?tab=alerts&section=integrations')->assertInertia(fn (AssertableInertia $page) => $page->has('alert_rules.0.integrations', 0));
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
    $id = DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $this->project->id)->value('id');
    $foreign = DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $this->other->id)->value('id');
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 1)->has('results.data', 1));
    $this->patch($path.'/'.$foreign, ['read' => true])->assertNotFound();
    $this->patch($path.'/'.$id, ['read' => true])->assertRedirect();
    $this->get($path.'?unread=1')->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 0)->has('results.data', 0));
    $peer = User::factory()->create();
    $this->member->currentTeam->members()->attach($peer, ['role' => TeamRole::Owner->value]);
    $this->actingAs($peer)->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 1));
    $this->actingAs($this->member)->patch($path.'/'.$id, ['read' => false])->assertSessionHasErrors('read');
    $this->get($path)->assertInertia(fn (AssertableInertia $p) => $p->where('unread', 0));
});

test('header search previews and full results honor the project and the inclusive date range', function () {
    $day = now()->subDays(9)->startOfDay();
    foreach ([$this->project, $this->other] as $project) {
        foreach ([$day->copy()->subSecond(), $day, $day->copy()->endOfDay(), $day->copy()->addDay()] as $time) {
            $project->records()->create(['type' => 'custom-event', 'message' => 'order.paid', 'payload' => ['name' => 'order.paid'], 'created_at' => $time]);
        }
    }
    $date = $day->toDateString();
    $range = "?period=custom&from=$date&to=$date";
    $this->getJson($this->prefix.'/search'.$range.'&q=order')->assertOk()->assertJsonCount(2, 'records');
    $this->get($this->prefix.'/events'.$range)->assertInertia(fn (AssertableInertia $p) => $p->has('results.data', 2));
    $this->get($this->prefix.'/storage'.$range)->assertInertia(fn (AssertableInertia $p) => $p->where('storage.0.entries', fn ($n) => (int) $n === 2));
    $this->getJson($this->prefix.'/search?period=14d&q=order')->assertJsonCount(4, 'records');
    $this->getJson($this->prefix.'/search?period=custom&q=order')->assertUnprocessable();
});

test('header alert actions only update the active member and project through the last loaded notice', function () {
    $path = $this->prefix.'/inbox';
    $create = fn ($project) => DB::table('alert_deliveries')->insertGetId([
        'project_id' => $project->id, 'title' => 'Order alert', 'message' => 'Delayed', 'created_at' => now(),
    ]);
    $other = $create($this->other);
    $first = $create($this->project);
    $last = $create($this->project);
    $this->getJson($path.'?count=1')->assertExactJson(['unread' => 2]);
    $this->patchJson($path.'/'.$other, ['read' => true])->assertNotFound();
    $this->patchJson($path.'/'.$first, ['read' => true])->assertOk();
    $this->getJson($path.'?unread=1')->assertJsonCount(1, 'results.data')->assertJsonPath('results.data.0.id', $last);
    $create($this->project);
    $this->patchJson($path.'/read-all', ['through' => $last])->assertOk();
    $this->getJson($path.'?count=1')->assertExactJson(['unread' => 1]);
    expect(DB::table('alert_reads')->where('notice_id', $other)->exists())->toBeFalse();
    $this->patchJson($path.'/'.$first, ['read' => false])->assertUnprocessable()->assertJsonValidationErrors('read');
    $this->getJson($path.'?count=1')->assertExactJson(['unread' => 1]);
    $peer = User::factory()->create();
    $this->member->currentTeam->members()->attach($peer, ['role' => TeamRole::Owner->value]);
    $this->actingAs($peer)->getJson($path.'?count=1')->assertExactJson(['unread' => 3]);
});

test('the alert preview provides both tabs including unread notices outside the latest batch', function () {
    $create = fn () => DB::table('alert_deliveries')->insertGetId([
        'project_id' => $this->project->id, 'title' => 'Order alert', 'message' => 'Delayed', 'created_at' => now(),
    ]);
    $old = $create();
    for ($n = 0; $n < 12; $n++) {
        DB::table('alert_reads')->insert(['notice_id' => $create(), 'user_id' => $this->member->id, 'read_at' => now()]);
    }
    $latest = $create();
    $this->getJson($this->prefix.'/inbox?preview=1')->assertOk()->assertJsonCount(12, 'items')
        ->assertJsonPath('unread', 2)->assertJsonCount(2, 'pending')
        ->assertJsonPath('pending.0.id', $latest)->assertJsonPath('pending.1.id', $old);
});

test('alert links open the exact issue and mark just that notice for this member', function () {
    $path = $this->prefix.'/inbox';
    $this->project->alertRules()->create(['name' => 'Errors', 'event_type' => 'new_exception', 'settings' => [], 'is_enabled' => true]);
    app(IngestService::class)->ingest($this->project, [
        ['t' => 'exception', 'class' => 'CheckoutFailure', 'message' => 'other', 'file' => 'Order.php', 'line' => 25],
    ]);
    $issue = $this->project->issues()->sole();
    $url = $this->prefix.'/issues/'.$issue->issue_number;
    $id = DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $this->project->id)->sole()->id;
    $this->getJson($path.'?preview=1')->assertJsonPath('items.0.href', $url)->assertJsonPath('pending.0.href', $url);
    $this->get($path)->assertInertia(fn ($page) => $page->where('results.data.0.href', $url));
    $this->patch($path.'/'.$id, ['read' => true, 'open' => true, 'href' => 'https://other.invalid'])->assertStatus(303)->assertRedirect($url);
    $this->getJson($path.'?count=1')->assertJsonPath('unread', 0);
    $this->getJson($path.'?preview=1')->assertJsonPath('items.0.href', $url);
    DB::table('alert_deliveries')->where('transport', 'inbox')->where('id', $id)->update(['target_id' => null, 'target_type' => null]);
    $this->getJson($path.'?preview=1')->assertJsonPath('items.0.href', $url);
    $issue->delete();
    $this->getJson($path.'?preview=1')->assertJsonPath('items.0.href', $this->prefix.'/issues?status=all');
});

test('destinations only resolve in the active project and never accept arbitrary URLs', function () {
    $foreign = $this->other->issues()->create(['title' => 'Other', 'hash' => 'foreign', 'message' => 'Private']);
    foreach (['issue' => 'issues?status=all', 'flow' => 'flows', 'uptime_down' => 'uptime',
        'storage' => 'storage', 'performance_anomaly' => 'insights', 'error_spike' => 'exceptions',
        'https://other.invalid' => 'dashboard'] as $type => $destination) {
        DB::table('alert_deliveries')->insert(['project_id' => $this->project->id, 'title' => 'Test',
            'message' => 'Test', 'target_type' => $type, 'target_id' => $foreign->id, 'created_at' => now()]);
        $this->getJson($this->prefix.'/inbox?preview=1')->assertJsonPath('items.0.href', $this->prefix.'/'.$destination);
    }
});
