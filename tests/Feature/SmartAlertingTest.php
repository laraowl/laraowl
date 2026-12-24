<?php

use App\Enums\TeamRole;
use App\Events\AlertRaised;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertService;
use App\Services\DeliveryInbox;
use App\Support\ExceptionIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('groups, escalates and recovers across separate incidents', function () {
    $project = Project::factory()->create();
    $run = require base_path('tests/Fixtures/SmartAlerting.php');
    expect($run($project, fn ($rows, $id = null) => app(DeliveryInbox::class)->accept($project, $rows, $id)))->toBe(7);
});

it('uses client stack frames, separates services and excludes payloads from broadcasts', function () {
    $event = ['class' => 'OrderError', 'trace' => '[{"file":"/vendor/lib.php:73"},{"file":"/releases/1/app/Order.php:17"}]'];
    $keys = ExceptionIdentity::keys($event);
    expect(ExceptionIdentity::keys(['class' => 'OrderError', 'stack' => [['file' => 'app/Order.php', 'line' => 17]]]))->toBe($keys)
        ->and(ExceptionIdentity::keys($event + ['service_name' => 'other']))->not->toBe($keys)
        ->and((new AlertRaised(9, 2))->broadcastWith())->toBe(['id' => 2])
        ->and((new AlertRaised(9, 2))->broadcastOn()[0]->name)->toBe('private-project.9');
});

it('keeps identical errors isolated and counts requests on the current incident', function () {
    $owner = User::factory()->create();
    $project = Project::factory()->create();
    $project->team->members()->attach($owner, ['role' => TeamRole::Owner->value]);
    $other = Project::factory()->create();
    $row = ['t' => 'exception', 'trace_id' => str_repeat('a', 32), 'file' => '/releases/1/app/Orders.php', 'line' => 9,
        'class' => 'Timeout', 'message' => 'timeout', 'user' => 'one', '_group' => str_repeat('a', 32)];
    $request = ['t' => 'request', 'trace_id' => $row['trace_id'], 'status_code' => 503];
    $second = array_replace($row, ['file' => '/releases/2/app/Orders.php', 'user' => 'two', '_group' => str_repeat('b', 32)]);
    app(DeliveryInbox::class)->accept($project, [$row, $request, $second]);
    app(DeliveryInbox::class)->accept($other, [$row, $request]);
    $issue = $project->issues()->sole();
    expect($issue->users_count)->toBe(2)->and($other->issues()->sole()->users_count)->toBe(1)
        ->and($issue->records()->distinct()->count('fingerprint'))->toBe(1);
    $args = ['current_team' => $project->team->slug, 'project' => $project->slug];
    $this->actingAs($owner)->get(route('issues', $args))->assertOk()
        ->assertInertia(fn ($page) => $page->where('issues.data.0.users_count', 2));
    $this->get(route('issues.show', $args + ['issue' => $issue->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('issue.requests_count', 1)->where('related', []));
});

it('sends recovery only on a failed to healthy transition', function () {
    $project = Project::factory()->create([
        'url' => 'https://service.example.test', 'uptime_monitoring_enabled' => true, 'last_uptime_status' => 'down',
        'last_uptime_check_at' => null, 'uptime_check_interval' => 60,
    ]);
    foreach (['uptime_down', 'heartbeat_failed'] as $kind) {
        $project->alertRules()->create(['name' => $kind, 'event_type' => $kind, 'is_enabled' => true, 'settings' => []]);
    }
    Http::fake(['*' => Http::response('healthy', 200)]);
    $project->heartbeats()->create(['slug' => 'backup', 'name' => 'Backup', 'status' => 'failing', 'interval_minutes' => 30, 'last_seen_at' => now()->subHour()]);
    $this->artisan('projects:check-health')->assertSuccessful();
    $row = ['t' => 'heartbeat', 'slug' => 'backup', 'interval' => 30];
    app(DeliveryInbox::class)->accept($project, [$row, $row]);
    $this->travel(2)->minutes();
    $this->artisan('projects:check-health')->assertSuccessful();
    expect($project->refresh()->last_uptime_status)->toBe('up')
        ->and($project->heartbeats()->sole()->status)->toBe('active')
        ->and(DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $project->id)->where('title', 'like', 'Recovered%')->count())->toBe(2);
});

it('waits for a repeat after a quiet interval and respects disabled escalation', function () {
    $project = Project::factory()->create();
    foreach ([0, 10] as $delay) {
        $project->alertRules()->create(['name' => 'Rule '.$delay, 'event_type' => 'new_exception', 'is_enabled' => true, 'settings' => ['escalate_after' => $delay]]);
    }
    $row = ['t' => 'exception', 'class' => 'TemporaryError', 'message' => 'Timed out'];
    $send = fn () => app(DeliveryInbox::class)->accept($project, [$row]);
    $escalate = fn () => app(AlertService::class)->escalate();
    $send();
    $send();
    $issue = $project->issues()->sole();
    $this->travel(11)->minutes();
    $escalate();
    expect($issue->activities()->count())->toBe(0);
    $send();
    $escalate();
    $send();
    $escalate();
    expect($issue->activities()->where('type', 'escalation')->count())->toBe(1)
        ->and($issue->refresh()->priority)->toBe('high');
});

it('ignores release and line drift without merging unrelated failures', function () {
    $first = ['file' => '/releases/1/app/Order.php', 'line' => 17, 'class' => 'RuntimeException',
        'message' => 'Order 34 timed out', '_group' => str_repeat('a', 32),
        'trace' => '[{"file":"app/Service.php:26","source":"Orders->pay()"}]'];
    $moved = array_replace($first, ['file' => '/releases/2/app/Order.php', 'line' => 88,
        'message' => 'Order 765 timed out', '_group' => str_repeat('b', 32),
        'trace' => '[{"file":"app/Service.php:127","source":"Orders->pay()"}]']);
    [$key, $root] = ExceptionIdentity::keys($first);
    expect(ExceptionIdentity::keys($moved))->toBe([$key, $root]);
    foreach (['code' => 10, 'environment' => 'prod', 'service_name' => 'other', 'class' => 'Other',
        'message' => 'Missing stock', 'trace' => '[{"file":"app/Service.php:26","source":"Orders->ship()"}]'] as $field => $value) {
        expect(ExceptionIdentity::keys(array_replace($moved, [$field => $value]))[0])->not->toBe($key);
    }
});
