<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\RecordService;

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
