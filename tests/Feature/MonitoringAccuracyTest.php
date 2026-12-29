<?php

use App\Enums\TeamRole;
use App\Http\Middleware\CheckOnboarding;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertService;
use App\Services\IngestService;
use App\Services\RecordService;
use App\Services\Releases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('a full UTC day includes the final minute, distinguishes people from requests and sorts by percentile', function () {
    $project = Project::factory()->create();
    $this->travelTo(now()->setTime(23, 59, 30));
    $date = today()->toDateString();
    $rows = [];
    foreach (range(1, 100) as $i) {
        $rows[] = ['t' => 'request', 'method' => 'GET', 'route_path' => '/fast', 'status_code' => 200,
            'duration' => $i === 1 ? 4000000 : 10000, 'user' => 'returning'];
    }
    $rows[] = ['t' => 'request', 'method' => 'GET', 'route_path' => '/slow', 'status_code' => 500, 'duration' => 250000];
    app(IngestService::class)->ingest($project, $rows);
    $this->travel(1)->minute();
    app(IngestService::class)->ingest($project, [['t' => 'request', 'duration' => 50]]);
    $service = app(RecordService::class);
    $data = $service->dashboard($project, 'custom', $date, $date);
    expect($data['total_requests'])->toBe(101)
        ->and($data['timeSeries'])->toHaveCount(24)
        ->and($data['timeSeries'][23]['total'])->toBe(101)
        ->and($data['auth_users_count'])->toBe(1)
        ->and($data['auth_requests'])->toBe(100)
        ->and($data['guest_users_count'])->toBe(1)
        ->and($data['duration_stats']['p95'])->toEqual(10000)
        ->and($data['duration_stats']['max'])->toEqual(4000000);
    $requests = $service->getRequestStats($project, 'custom', $date, $date, 'p95_duration', 'desc')['requests'];
    expect($requests->first()->path)->toBe('/slow');
});

test('exception impact count is independent of the five previews', function () {
    $project = Project::factory()->create();
    app(IngestService::class)->ingest($project, array_map(fn ($i) => [
        't' => 'exception', 'class' => 'Example', 'message' => 'Example', 'user' => (string) $i,
    ], range(1, 9)));
    $data = app(RecordService::class)->dashboard($project, '1h');
    expect($data['impacted_count'])->toBe(9)->and($data['impacted_users'])->toHaveCount(5);
});

test('issues ignore the global time range and bulk changes are atomic and manager only', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $base = "/$team->slug/$project->slug/issues";
    foreach ([now(), now()->subHours(3)] as $i => $when) {
        $project->issues()->create(['type' => 'exception', 'title' => 'Example', 'message' => 'Example', 'hash' => "demo-$i", 'last_seen_at' => $when]);
    }
    $this->actingAs($user)->get($base.'?period=1h')->assertInertia(fn ($p) => $p->where('counts.all', 2)->has('issues.data', 2)->where('performance.open_issues', 2));
    $this->get($base.'?period=24h')->assertInertia(fn ($p) => $p->where('counts.all', 2));
    $this->patchJson($base.'/bulk-status', ['numbers' => [1, 3], 'status' => 'resolved'])->assertNotFound();
    expect($project->issues()->where('status', 'open')->count())->toBe(2);
    $this->patchJson($base.'/bulk-status', ['numbers' => [1, 2], 'status' => 'resolved'])->assertRedirect();
    expect($project->issues()->where('status', 'resolved')->count())->toBe(2);
    $this->actingAs(User::factory()->create())->patchJson($base.'/bulk-status', ['numbers' => [1], 'status' => 'open'])->assertStatus(403);
});

test('uptime availability and latency use the same selected day as the check list', function () {
    $project = Project::factory()->create(['url' => 'https://example.org', 'uptime_monitoring_enabled' => true]);
    foreach ([[0, 'up', 50], [0, 'down', 150], [1, 'up', 999]] as [$days, $state, $ms]) {
        $project->uptimeChecks()->create(['status' => $state, 'checked_at' => today()->subDays($days)->setTime(18, 0), 'response_time' => $ms]);
    }
    $day = today()->toDateString();
    $data = app(RecordService::class)->getUptimeStats($project, 'custom', $day, $day);
    expect($data['checks']->total())->toBe(2)->and($data['uptime_stats']['uptime_percentage'])->toEqual(50)
        ->and($data['uptime_stats']['avg_response_time'])->toEqual(100);
});

test('a regular team member cannot bulk edit or access threshold actions', function () {
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $base = "/$team->slug/$project->slug";
    $this->actingAs($member)->get($base.'/dashboard')->assertInertia(fn ($p) => $p->where('canManageProject', false));
    $this->get($base.'/issues')->assertInertia(fn ($p) => $p->where('canBulkEdit', false));
    $this->patchJson($base.'/issues/bulk-status', ['numbers' => [1], 'status' => 'resolved'])->assertForbidden();
});

test('chart compaction preserves totals and weighted duration and rejects reversed ranges', function () {
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $this->freezeTime();
    $ingest = app(IngestService::class);
    $ingest->ingest($project, [['t' => 'request', 'duration' => 1000]]);
    $this->travel(1)->minute();
    $ingest->ingest($project, array_fill(0, 3, ['t' => 'request', 'duration' => 3000]));
    $base = "/$team->slug/$project->slug/dashboard";
    $this->actingAs($owner)->get($base.'?period=24h')->assertInertia(fn ($p) => $p
        ->has('timeSeries', 240)->where('timeSeries.239.total', 4)->where('timeSeries.239.avg_duration', 2500));
    $this->getJson($base.'?period=custom&from=2026-12-27&to=2026-12-26')->assertUnprocessable();
});

test('issues default to open and respect explicit all regardless of the global date filter', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    foreach (['open', 'ignored', 'resolved'] as $state) {
        $project->issues()->create(['type' => 'exception', 'title' => 'Example', 'message' => 'Example', 'status' => $state, 'hash' => $state, 'last_seen_at' => now()->subYear()]);
    }
    $params = [$user->currentTeam, $project, 'period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-02'];
    $this->actingAs($user)->get(route('issues', $params))
        ->assertInertia(fn ($p) => $p->where('filters.status', 'open')->has('issues.data', 1)
            ->where('issues.data.0.status', 'open')->where('counts.all', 3)->missing('filters.period'));
    $this->get(route('issues', $params + ['status' => 'all']))
        ->assertInertia(fn ($p) => $p->where('filters.status', 'all')->has('issues.data', 3)->where('counts.all', 3)->missing('filters.period'));
});

test('release measurements distinguish missing values and replayed requests', function () {
    $project = Project::factory()->create();
    $key = (string) Str::uuid();
    $rows = array_map(fn ($n) => ['t' => 'request', 'deploy' => 'build17', 'status_code' => 200, 'duration' => $n * 1000]
        + ($n === 3 ? [] : ['queries' => $n === 1 ? 0 : 4, 'peak_memory_usage' => 2097152]), [1, 2, 3]);
    foreach ([1, 2] as $_) {
        app(IngestService::class)->ingest($project, $rows, $key);
    }
    $r = Releases::report($project, null)['items'][0];
    expect($r['requests'])->toBe(3)->and($r['timed'])->toBe(3)->and($r['p50'])->toEqual(2)
        ->and($r['p99'])->toEqual(3)->and($r['queries_samples'])->toBe(2)->and($r['queries'])->toEqual(2)
        ->and($r['peak_memory_usage'])->toEqual(2);
});

test('related notifications retain issues and respect priority, release and expiry', function () {
    $project = Project::factory()->create();
    $project->alertRules()->create(['name' => 'Exceptions', 'event_type' => 'new_exception', 'is_enabled' => true, 'settings' => ['email_enabled' => false]]);
    $send = function ($n, $priority = 'medium', $release = 'v1') use ($project) {
        $issue = $project->issues()->create(['hash' => "error-$n", 'title' => 'Database exception', 'type' => 'exception', 'message' => 'Connection refused', 'status' => 'open', 'occurrences_count' => 1]);
        $issue->forceFill(['root_key' => hash('sha256', 'root'), 'last_release' => hash('sha256', $release), 'priority' => $priority])->save();
        app(AlertService::class)->notifyNewIssue($issue);
    };
    $send(1);
    $send(2);
    $inbox = fn () => DB::table('alert_deliveries')->where('transport', 'inbox')->count();
    expect($inbox())->toBe(1)->and($project->issues()->count())->toBe(2);
    $this->assertDatabaseHas('alert_deliveries', ['channel' => 'Grouped']);
    $send(3, 'critical');
    $send(4, 'medium', 'v2');
    $this->travel(61)->seconds();
    $send(5);
    expect($inbox())->toBe(4);
});

test('charts compare the adjacent UTC period and only mark releases in this project and window', function () {
    $project = Project::factory()->create();
    $this->travelTo(now()->startOfDay()->addHour());
    $service = app(RecordService::class);
    $day = today()->toDateString();
    app(IngestService::class)->ingest($project, [['t' => 'request', 'duration' => 10000, 'deploy' => 'previous', 'user' => 'alice']]);
    $this->travel(1)->day();
    $date = today()->toDateString();
    app(IngestService::class)->ingest(Project::factory()->create(), [['t' => 'request', 'deploy' => 'other']]);
    app(IngestService::class)->ingest($project, [['t' => 'request', 'duration' => 30000, 'deploy' => 'current']]);
    $context = $service->chartContext($project, 'projects/users', 'custom', $date, $date);
    expect($context['previous']['total'])->toBe(1)
        ->and($context['previous']['avg_duration'])->toEqual(10)
        ->and($context['previous']['active_users'])->toBe(1)
        ->and($context['baseline'])->toBe("$day 00:00 – $day 23:59")
        ->and($context['releases'])->toHaveCount(1)
        ->and($context['releases'][0]['label'])->toContain('current');
    $series = $service->dashboard($project, 'custom', $date, $date)['timeSeries'];
    expect($series[1]['at'])->toEqual(today()->addHour()->timestamp)
        ->and($series[1]['end'])->toEqual($series[2]['at'])
        ->and($series[1]['duration_count'])->toBe(1);
});

test('health insights isolate repeated selects by execution, project and period', function () {
    $project = Project::factory()->create();
    $other = Project::factory()->create();
    $ingest = app(IngestService::class);
    $service = app(RecordService::class);
    $read = fn () => $service->getDashboardStats($project, '1h')['healthInsights'];
    $trace = str_repeat('a', 32);
    $query = ['t' => 'query', 'trace_id' => $trace, 'execution_id' => 'order-run', 'sql' => 'select * from orders where id = ?',
        'file' => 'OrderController.php', 'line' => 17, 'duration' => 130000];
    $request = ['t' => 'request', 'duration' => 50000, 'method' => 'GET', 'route_path' => '/orders', 'status_code' => 200];
    $ingest->ingest($project, array_fill(0, 25, $request));
    $ingest->ingest($project, array_fill(0, 5, $query));
    $this->travel(70)->minutes();
    $ingest->ingest($other, array_fill(0, 5, $query));
    $ingest->ingest($project, [$request, $query, $query, $query, $query, ['execution_id' => 'other'] + $query]);
    expect($read()['previous']['requests'])->toBe(25)
        ->and($read()['repeatedTrace'])->toBeNull();
    $ingest->ingest($project, [$query]);
    $result = $read();
    expect($result['repeatedTrace'])->toBe($trace)
        ->and($result['querySamples'])->toBe(6)
        ->and($result['queryPeak'])->toEqual(130000)
        ->and(json_encode($result))->not->toContain('OrderController', 'select *');
});

test('dashboard only compares adequately sampled releases within the same service', function () {
    $project = Project::factory()->create();
    $read = fn () => app(RecordService::class)->getDashboardStats($project, '1h')['healthInsights']['comparison'];
    $send = function ($service, $deploy, $count, $status) use ($project) {
        app(IngestService::class)->ingest($project, array_fill(0, $count, [
            't' => 'request', 'service_name' => $service, 'deploy' => $deploy,
            'method' => 'GET', 'route_path' => '/home', 'status_code' => $status, 'duration' => 10000,
        ]));
    };
    $send('shop', 'v1', 20, 200);
    $send('billing', 'v1', 20, 200);
    expect($read())->toBeNull();
    $send('shop', 'v2', 17, 200);
    expect($read())->toBeNull();
    $send('shop', 'v2', 3, 500);
    expect($read()['signals'])->toBe(['Error rate']);
});

test('rolling charts and health compare disjoint windows including the current minute', function (string $period, int $minutes) {
    $project = Project::factory()->create();
    $end = now()->startOfDay()->addHours(12)->addSeconds(30);
    foreach ([$minutes, $minutes - 1, 0] as $age) {
        $this->travelTo($end->copy()->subMinutes($age));
        app(IngestService::class)->ingest($project, [[
            't' => 'request', 'method' => 'GET', 'route_path' => '/sample',
            'duration' => 20000, 'status_code' => $age === $minutes ? 500 : 200,
        ]]);
    }
    $data = app(RecordService::class)->getDashboardStats($project, $period);
    expect($data['total_requests'])->toBe(2)
        ->and(array_sum(array_column($data['timeSeries'], 'total')))->toBe(2)
        ->and($data['request_breakdown']['server_error'])->toBe(0)
        ->and($data['healthInsights']['previous']['requests'])->toBe(1)
        ->and($data['healthInsights']['previous']['errors'])->toBe(1);
})->with([['1h', 60], ['24h', 1440], ['7d', 10080], ['14d', 20160], ['30d', 43200]]);

test('list and detail filters reject malformed inputs and oversized custom periods', function () {
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->for($team)->create();
    $this->actingAs($owner);
    foreach (['requests', 'requests/routes/demo', 'users/identifiers/demo', 'logs'] as $path) {
        $url = "/$team->slug/$project->slug/$path";
        foreach (['period=forever', 'period=custom&from=2025-01-01&to=2026-12-01', 'sort[]=total', 'period=custom&from=2026-12-02&to=2026-12-01'] as $query) {
            $this->getJson("$url?$query")->assertUnprocessable();
        }
    }
});

test('a project link checks the destination team even if the current team is empty', function () {
    $team = User::factory()->create()->currentTeam;
    $project = Project::factory()->for($team)->create();
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $url = "/$team->slug/$project->slug/dashboard";
    $this->withMiddleware(CheckOnboarding::class);
    $this->actingAs($member)->get($url)->assertOk();
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
});

test('a missing current queue does not erase the previous health signal', function () {
    $project = Project::factory()->create();
    $ingest = app(IngestService::class);
    $requests = array_fill(0, 25, ['t' => 'request', 'status_code' => 200, 'method' => 'GET', 'route_path' => '/orders', 'duration' => 20000]);
    $ingest->ingest($project, array_merge($requests, array_fill(0, 25, ['t' => 'job-attempt', 'name' => 'Test', 'status' => 'failed'])));
    $this->travel(75)->minutes();
    $ingest->ingest($project, $requests);
    $data = app(RecordService::class)->getDashboardStats($project, '1h');
    expect($data['healthInsights']['previous']['jobs'])->toBe(25)
        ->and($data['job_stats']['total'])->toBe(0);
});
