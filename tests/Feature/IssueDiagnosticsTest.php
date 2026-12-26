<?php

use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;

test('issue detail shows the matching request and filtered SDK frames within its project', function (string $runtime, string $file) {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id, 'api_token' => 'diag-test']);
    $common = ['trace_id' => str_repeat('a', 32), 'execution_id' => 'checkout', 'diagnostics_version' => 1,
        'runtime' => $runtime, 'service_name' => 'checkout', 'deploy' => 'v1.2'];
    $request = ['t' => 'request', 'method' => 'POST', 'route_path' => '/test', 'status_code' => 500,
        'headers' => ['accept' => ['application/json'], 'authorization' => ['do not copy']],
        'payload' => ['quantity' => 3, 'password' => 8], 'response_size' => 55] + $common;
    $frames = [
        ['file' => $file, 'line' => 8, 'function' => 'checkout', 'code' => [6 => 'token = hidden', 7 => '', 8 => '    fail()']],
        ['file' => 'vendor/library.php', 'line' => 2, 'code' => [2 => 'private()']],
    ];
    $error = ['t' => 'exception', 'class' => 'TestError', 'message' => 'test',
        ($runtime === 'php' ? 'trace' : 'stack') => $frames] + $common;
    app(IngestService::class)->ingest(Project::factory()->create(), [['route_path' => '/unrelated'] + $request, $error]);
    $this->withToken('diag-test')->postJson('/api/records', ['records' => [$request, $error]])->assertOk();
    $issue = $project->issues()->sole();
    expect(json_encode($issue->records()->sole()->payload))->not->toContain('hidden', 'private()');
    $this->actingAs($user)->get($issue->url())->assertOk()->assertInertia(fn ($p) => $p
        ->where('issue.records.0.payload.runtime', $runtime)
        ->where('issue.records.0.payload.stack.0.source', 'checkout')
        ->where('issue.records.0.payload.stack.0.preview.6', '[redacted]')
        ->where('issue.records.0.payload.stack.0.preview.7', '')
        ->where('issue.records.0.payload.stack.0.preview.8', '    fail()')
        ->where('issue.records.0.payload.stack.1.vendor', true)
        ->where('diagnostics.request.route_path', '/test')
        ->where('diagnostics.request.response_size', 55)
        ->where('diagnostics.request.input.quantity', 3)
        ->missing('diagnostics.request.input.password')
        ->missing('diagnostics.request.headers.authorization')
        ->where('diagnostics.request.headers.accept.0', 'application/json')
        ->has('diagnostics.events', 1)->has('diagnostics.days', 14)
        ->where('diagnostics.days.13.count', 1));
})->with([['php', 'app/Checkout.php'], ['go', 'cmd/checkout.go'], ['rust', 'src/checkout.rs']]);

test('issue counters use the same search and open assignment filters as the table', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    foreach (['open', 'open', 'ignored', 'resolved', 'open'] as $i => $status) {
        $project->issues()->create(['hash' => "sample-$i", 'title' => $i === 4 ? 'Other' : 'Checkout',
            'message' => 'Example', 'status' => $status, 'assigned_to' => $i === 0 ? null : $user->id, 'last_seen_at' => now()]);
    }
    $this->actingAs($user);
    foreach (['open' => 2, 'all' => 4, 'mine' => 1, 'unassigned' => 1, 'ignored' => 1, 'resolved' => 1] as $status => $count) {
        $this->get(route('issues', [$user->currentTeam, $project, 'status' => $status, 'search' => 'Checkout']))
            ->assertOk()->assertInertia(fn ($p) => $p->where("counts.$status", $count)->has('issues.data', $count));
    }
});
