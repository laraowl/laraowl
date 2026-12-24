<?php

use App\Services\AlertService;
use App\Services\IssueService;
use App\Services\MonitoringInsights;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Shared by the test suite and the isolated deployment check. No external integrations.
return static function ($project, Closure $send) {
    $check = static function (bool $ok, string $description) {
        if (! $ok) {
            throw new RuntimeException($description);
        }
    };
    $project->alertRules()->create(['name' => 'Test', 'event_type' => 'new_exception', 'settings' => ['escalate_after' => 1], 'is_enabled' => true]);
    $project->alertRules()->create(['name' => 'Burst', 'event_type' => 'new_exception', 'settings' => ['escalate_after' => 1, 'occurrence_threshold' => 3], 'is_enabled' => true]);
    $count = fn () => DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $project->id)->count();
    $a = ['t' => 'exception', 'class' => 'PrivateMarkerError', 'file' => '/releases/101/app/PrivateMarker.php', 'line' => 42,
        'user' => 'PrivateMarker1', 'trace_id' => str_repeat('a', 32), 'message' => 'PrivateMarker order 12345', '_group' => 'same'];
    $b = array_replace($a, ['line' => 99, 'message' => 'PrivateMarker order 12346', 'user' => 'PrivateMarker2', 'file' => '/releases/102/app/PrivateMarker.php', 'trace_id' => str_repeat('b', 32)]);
    $id = (string) Str::uuid();
    $send([$a, $a, $b, array_replace($b, ['class' => 'OtherError']), array_replace($a, ['file' => 'app/Another.php', 'line' => 43])], $id);
    $send([$a, $a, $b, array_replace($b, ['class' => 'OtherError']), array_replace($a, ['file' => 'app/Another.php', 'line' => 43])], $id);
    $issues = $project->issues()->orderBy('id')->get();
    $issue = $issues->first();
    $check($project->records()->where('type', 'exception')->distinct()->count('fingerprint') === 3, 'exception and issue grouping agree');
    $check(count($issues) === 3 && $count() === 3 && $issue->occurrences_count === 3, 'deduplication and distinct failures');
    $check($issues[1]->root_key === $issue->root_key && $issue->root_key !== $issues[2]->root_key, 'call site correlation');
    $check($issue->users_count === 2 && $issue->traces_count === 2, 'unique impact');
    $advance = fn ($minutes) => Carbon::setTestNow(now()->addMinutes($minutes));
    $alerts = app(AlertService::class);
    $advance(2);
    $alerts->escalate();
    $alerts->escalate();
    $check($count() === 4 && $issue->refresh()->priority === 'high', 'only ongoing incidents escalate once');
    $check($issue->activities()->where('type', 'escalation')->count() === 1, 'overlapping escalations merge');
    $service = app(IssueService::class);
    $service->updateIssue($issue, ['status' => 'resolved', 'priority' => 'critical']);
    $service->updateIssue($issue, ['status' => 'resolved']);
    $check($count() === 5 && $issue->refresh()->resolved_at !== null, 'single recovery');
    $send([$a, $a]);
    $check($count() === 6 && $issue->refresh()->status === 'open' && $issue->resolved_at === null && $issue->regressions === 1 && $issue->episode_count === 2 && $issue->users_count === 1 && $issue->priority === 'critical', 'regression, fresh counters and manual priority');
    $service->updateIssue($issue, ['status' => 'ignored']);
    $send([$a]);
    $advance(2);
    $alerts->escalate();
    $check($count() === 6 && $issue->refresh()->status === 'ignored', 'ignored issue stays quiet');
    $advance(1);
    $request = ['t' => 'request', 'status_code' => 200, 'duration' => 200, 'method' => 'GET', 'route_path' => '/orders'];
    $send(array_fill(0, 100, $request));
    $insights = app(MonitoringInsights::class);
    $advance(10);
    $check($insights->errorRate($project) === null, 'low volume ignored');
    $send(array_fill(0, 20, array_replace($request, ['status_code' => 503])));
    $advance(1);
    $check(($insights->errorRate($project)['errors'] ?? null) === 20, 'HTTP error rate compared with baseline');
    $project->alertRules()->create(['name' => 'Test rate', 'event_type' => 'performance_anomaly', 'settings' => [], 'is_enabled' => true]);
    foreach ([1, 2] as $i) {
        Artisan::call('laraowl:scan-anomalies');
    }
    $check($count() === 7, 'anomaly notification cooldown');

    return $count();
};
