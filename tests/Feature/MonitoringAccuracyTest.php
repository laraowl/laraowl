<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\RecordService;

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

test('all issue statuses survive a custom global date filter', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id]);
    foreach (['open', 'ignored', 'resolved'] as $state) {
        $project->issues()->create(['type' => 'exception', 'title' => 'Example', 'message' => 'Example', 'status' => $state, 'hash' => $state, 'last_seen_at' => now()->subYear()]);
    }
    $this->actingAs($user)->get(route('issues', [$user->currentTeam, $project, 'period' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-02']))
        ->assertInertia(fn ($p) => $p->where('filters.status', 'all')->has('issues.data', 3)->where('counts.all', 3)->missing('filters.period'));
});

test('release measurements distinguish missing values and replayed requests', function () {
    $project = Project::factory()->create();
    $key = (string) Illuminate\Support\Str::uuid();
    $rows = array_map(fn ($n) => ['t' => 'request', 'deploy' => 'build17', 'status_code' => 200, 'duration' => $n * 1000]
        + ($n === 3 ? [] : ['queries' => $n === 1 ? 0 : 4, 'peak_memory_usage' => 2097152]), [1, 2, 3]);
    foreach ([1, 2] as $_) {
        app(IngestService::class)->ingest($project, $rows, $key);
    }
    $r = App\Services\Releases::report($project, null)['items'][0];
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
        app(App\Services\AlertService::class)->notifyNewIssue($issue);
    };
    $send(1);
    $send(2);
    $inbox = fn () => Illuminate\Support\Facades\DB::table('alert_deliveries')->where('transport', 'inbox')->count();
    expect($inbox())->toBe(1)->and($project->issues()->count())->toBe(2);
    $this->assertDatabaseHas('alert_deliveries', ['channel' => 'Grouped']);
    $send(3, 'critical');
    $send(4, 'medium', 'v2');
    $this->travel(61)->seconds();
    $send(5);
    expect($inbox())->toBe(4);
});
