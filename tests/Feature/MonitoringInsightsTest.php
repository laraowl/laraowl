<?php

use App\Http\Middleware\SetTeamUrlDefaults;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\IntegrationService;
use App\Services\MonitoringInsights;
use App\Services\RecordService;
use App\Services\RequestDays;
use App\Services\RollupWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;

test('insights isolate projects and distinguish repeats from independent executions', function () {
    $project = Project::factory()->create();
    $query = ['t' => 'query', 'trace_id' => 'shared', 'sql' => 'select * from orders where id = ?', 'duration' => 100000];
    $ingest = app(IngestService::class);
    $ingest->ingest(Project::factory()->create(), [$query]);
    $ingest->ingest($project, [
        ...array_fill(0, 5, $query + ['execution_id' => 'one']),
        ...array_fill(0, 4, $query + ['execution_id' => 'two']),
        $query,
    ]);
    $sections = app(MonitoringInsights::class)->report($project, 'shared')['sections'];
    expect($sections['repeated'])->toHaveCount(1)
        ->and($sections['repeated'][0]['count'])->toBe(5)
        ->and($sections['slow'][0]['total_ms'])->toEqual(1000)
        ->and($sections['timeline'])->toHaveCount(10)
        ->and($sections['timeline'][0])->not->toHaveKey('sql');
});

test('health combines stage timing, scores, deployments, worker trends and queue attempts', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $events = array_map(fn ($i) => [
        't' => 'request', 'deploy' => 'release', 'worker_id' => 'w1', 'timestamp' => time() + $i,
        'memory_bytes' => $i * 524288, 'duration' => $i < 20 ? 100000 : 900000, 'action' => 10000,
        'status_code' => $i === 29 ? 503 : 200,
    ], range(0, 29));
    $job = ['job_id' => 'job', 'queue' => 'orders', 'connection' => 'redis'];
    app(IngestService::class)->ingest($project, [...$events,
        $job + ['t' => 'queued-job', 'timestamp' => 100],
        $job + ['t' => 'job-attempt', 'timestamp' => 101, 'status' => 'failed'],
    ]);
    $url = route('insights', ['current_team' => $user->currentTeam->slug, 'project' => $project->slug]);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('dashboard/insights')
        ->where('history.totals.errors', 1)
        ->where('report.score', 82)
        ->where('report.sections.endpoints.0.action', 10)
        ->where('report.sections.queues.0.wait_p95_ms', 1000)
        ->where('report.sections.queues.0.failed', 1)
        ->where('report.sections.releases.0.errors', 1)
        ->where('report.sections.memory.0.growth_mib', 10)
        ->where('report.sections.anomalies.0.recent_ms', 900));
});

test('scanner logs a latency change once per project in the cooldown', function () {
    $project = Project::factory()->create();
    $request = ['t' => 'request', 'route_path' => '/orders'];
    app(IngestService::class)->ingest($project, [
        ...array_fill(0, 20, $request + ['duration' => 30000]),
        ...array_fill(0, 10, $request + ['duration' => 500000]),
    ]);
    $rule = $project->alertRules()->create(['name' => 'Latency', 'event_type' => 'performance_anomaly', 'is_enabled' => true, 'settings' => []]);
    foreach ([$project, Project::factory()->create()] as $owner) {
        $integration = $owner->integrations()->create(['name' => 'Test', 'type' => 'slack', 'data' => [], 'is_enabled' => true]);
        $rule->integrations()->attach($integration);
    }
    $this->mock(IntegrationService::class)->shouldReceive('send')->once()
        ->withArgs(fn ($integration) => $integration->project_id === $project->id)->andReturn(true);
    Log::spy();
    $this->artisan('laraowl:scan-anomalies')->assertSuccessful();
    $this->artisan('laraowl:scan-anomalies')->assertSuccessful();
    Log::shouldHaveReceived('warning')->once()->with('LaraOwl performance anomaly', Mockery::on(fn ($context) => $context['project_id'] === $project->id));
});

test('a guest request clears team and project URL defaults on the same worker', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    $middleware = new SetTeamUrlDefaults;
    $member = Request::create('/');
    $member->setUserResolver(fn () => $user);
    $middleware->handle($member, fn () => response('ok'));
    expect(url()->getDefaultParameters()['project'])->toBe($project->slug);
    $middleware->handle(Request::create('/'), fn () => response('ok'));
    expect(url()->getDefaultParameters())->toMatchArray(['team' => null, 'current_team' => null, 'project' => null]);
});

test('history includes more than the latest sample and queue snapshots stay scoped', function () {
    $project = Project::factory()->create();
    $service = app(MonitoringInsights::class);
    $ingest = app(IngestService::class);
    $event = ['t' => 'request', 'method' => 'GET', 'route_path' => '/history', 'duration' => 20000, 'status_code' => 200];
    $this->travelTo(now()->startOfHour()->addMinutes(10));
    $ingest->ingest($project, array_fill(0, 2001, $event));
    $this->travel(2)->hours();
    $snapshot = ['t' => 'queue-depth', 'timestamp' => now()->timestamp, 'payload' => ['connection' => 'redis', 'queues' => [['queue' => 'jobs', 'total' => 8, 'pending' => 3]]]];
    $ingest->ingest($project, [$event, $snapshot]);
    $other = Project::factory()->create();
    $ingest->ingest($other, [$event]);
    expect($service->history($project, 24)['routes'][0]['requests'])->toBe(2002)
        ->and($service->history($project, 1)['totals']['requests'])->toBe(1)
        ->and($service->backlog($other))->toBeEmpty()
        ->and($service->backlog($project)[0])->toMatchArray(['total' => 8, 'pending' => 3, 'status' => 'Current']);
    expect($service->history($project, 24)['totals'])->toEqual(['requests' => 2002, 'errors' => 0, 'mean_ms' => 20, 'max_ms' => 20]);
    $this->travel(3)->minutes();
    expect($service->backlog($project)[0]['status'])->toBe('Stale');
});

test('insight slices combine timings by sample count and fall back for ambiguous or legacy routes', function () {
    $project = Project::factory()->create();
    $service = new class extends RecordService
    {
        public array $parts = [];

        public function insightWindow(Project $project, string $start, string $end): ?array
        {
            return $this->parts;
        }
    };
    app()->instance(RecordService::class, $service);
    $insights = app(MonitoringInsights::class);
    foreach ([[3, 100000, 0], [1, 500000, 1]] as $i => [$count, $duration, $errors]) {
        $row = [
            'count' => $count, 'count_duration' => $count, 'sum_duration' => $duration * $count,
            'max_duration' => $duration, 'server_error_count' => $errors,
        ] + array_fill_keys(RollupWriter::additiveColumns(), 0);
        $service->parts[] = ['total' => $row, 'groups' => [$i => $row + [
            'label' => 'GET', 'sublabel' => '/sample', 'stable_route' => true,
        ]]];
    }
    $expected = ['requests' => 4, 'errors' => 1, 'mean_ms' => 200.0, 'max_ms' => 500.0];
    $result = $insights->history($project, 24);
    expect($result['totals'])->toEqual($expected)
        ->and($result['routes'])->toEqual([['endpoint' => 'GET /sample'] + $expected]);
    $group = $service->parts[0]['groups'][0];
    $mixed = RequestDays::merge($group, ['sublabel' => '/other'] + $group);
    expect($mixed['stable_route'])->toBeFalse();
    $service->parts[0]['groups'][0] = $mixed;
    expect($insights->history($project, 24)['totals']['requests'])->toBe(0);
    unset($service->parts[0]['groups'][0]['stable_route']);
    expect($insights->history($project, 24)['routes'])->toBe([]);
});
