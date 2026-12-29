<?php

use App\Models\Project;
use App\Services\IngestService;
use App\Services\IssueContext;
use Illuminate\Support\Str;

it('opens one issue per terminal failure, reopens on regression and ignores replays', function () {
    $p = Project::factory()->create();
    $svc = app(IngestService::class);
    $rows = [
        ['t' => 'request', 'status_code' => 503, 'route_name' => 'orders', 'url' => 'https://example.test/?secret=hidden'],
        ['t' => 'command', 'name' => 'export', 'exit_code' => 1],
        ['t' => 'scheduled-task', 'name' => 'billing', 'status' => 'failed'],
        ['t' => 'job-attempt', 'name' => 'RetryJob', 'status' => 'failed'],
    ];
    $batch = (string) Str::uuid();
    $svc->ingest($p, $rows, $batch);
    $svc->ingest($p, $rows, $batch);
    expect($p->issues()->count())->toBe(4)->and($p->records()->count())->toBe(4)
        ->and($p->issues()->get()->toJson())->not->toContain('hidden');
    $issue = $p->issues()->where('type', 'failure')->oldest('id')->first();
    $issue->update(['status' => 'resolved']);
    $svc->ingest($p, [$rows[0]]);
    expect($issue->refresh()->occurrences_count)->toBe(2)->and($issue->status)->toBe('open');
});

it('retains expected failures and nonterminal events without opening issues', function () {
    $p = Project::factory()->create(['settings' => ['expected_failures' => ['exception' => ['Planned'], 'request' => ['orders@503']]]]);
    $rows = [
        ['t' => 'request', 'status_code' => 503, 'route_name' => 'orders'],
        ['t' => 'request', 'status_code' => 404],
        ['t' => 'exception', 'class' => 'Planned', 'message' => 'test'],
        ['t' => 'command', 'exit_code' => 0],
        ['t' => 'scheduled-task', 'status' => 'skipped'],
        ['t' => 'job-attempt', 'status' => 'failed', 'will_retry' => true],
        ['t' => 'job-attempt', 'status' => 'failed', 'final' => false],
        ['t' => 'request', 'status_code' => 500, 'expected_failure' => true],
        ['t' => 'log', 'level' => 'error', 'message' => 'test'],
    ];
    app(IngestService::class)->ingest($p, $rows);
    expect($p->issues()->count())->toBe(0)->and($p->records()->count())->toBe(count($rows));
});

it('correlates failures with exception evidence in either delivery order', function (bool $split, bool $reverse) {
    $p = Project::factory()->create();
    $trace = ['trace_id' => str_repeat('a', 32), 'execution_id' => 'one'];
    $rows = [['t' => 'request', 'status_code' => 500] + $trace, ['t' => 'exception', 'class' => 'Fault', 'message' => 'test'] + $trace];
    foreach (array_chunk($reverse ? array_reverse($rows) : $rows, $split ? 1 : 2) as $batch) {
        app(IngestService::class)->ingest($p, $batch);
    }
    $issue = $p->issues()->sole();
    $context = IssueContext::forIssue($p, $issue, $issue->records()->latest('id')->first());
    expect(array_sum(array_column($context['days'], 'count')))->toBe(1);
    expect($issue->occurrences_count)->toBe(1)->and($issue->records()->latest('id')->first()->type)->toBe('exception')
        ->and($p->records()->count())->toBe(2);
})->with([[true, true], [true, false], [false, true], [false, false]]);

it('keeps separate executions on a shared trace independent', function () {
    $p = Project::factory()->create();
    $trace = ['trace_id' => str_repeat('c', 32)];
    app(IngestService::class)->ingest($p, [
        ['t' => 'request', 'status_code' => 500, 'execution_id' => 'one'] + $trace,
        ['t' => 'exception', 'class' => 'Fault', 'message' => 'test', 'execution_id' => 'two'] + $trace,
    ]);
    expect($p->issues()->count())->toBe(2);
});

it('limits expected failure configuration to an exact route, status and project', function () {
    $project = Project::factory()->create(['settings' => ['keep' => true]]);
    $args = ['project' => (string) $project->id, 'type' => 'request', 'name' => 'cart.add@503'];
    $command = 'laraowl:expected-failure';
    $this->artisan($command, ['name' => '*@503'] + $args)->assertFailed();
    $this->artisan($command, $args)->assertSuccessful();
    $row = ['t' => 'request', 'route_name' => 'cart.add', 'status_code' => 503];
    $svc = app(IngestService::class);
    $svc->ingest($project->refresh(), [$row, ['status_code' => 500] + $row]);
    expect($project->issues()->count())->toBe(1)->and($project->settings['keep'])->toBeTrue();
    $this->artisan($command, $args + ['--remove' => true])->assertSuccessful();
    $svc->ingest($project->refresh(), [$row]);
    expect($project->issues()->count())->toBe(2);
});
