<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class NoticeLinks
{
    // Store identifiers, never a submitted URL. Rebuild paths with the current slugs.
    public static function decorate(Collection $rows, Team $team, Project $project): void
    {
        $params = ['current_team' => $team, 'project' => $project];
        $legacy = [];
        foreach ($rows as $row) {
            if ($row->target_type === null) {
                $row->target_type = self::legacyType($row->title);
                if ($row->target_type === 'issue') {
                    $legacy[$row->id] = preg_replace('/^(?:🚨 New Exception: |⏱️ High Latency: |(?:Resolved|Regression|Escalated) · )/u', '', $row->title);
                }
            }
        }
        // Older rows have no IDs. Only resolve an exact, unambiguous project match.
        if ($legacy) {
            $matches = $project->issues()->whereIn('title', array_values($legacy))
                ->selectRaw('title, min(id) as id, min(created_at) as created_at')
                ->groupBy('title')->havingRaw('count(*) = 1')->get()->keyBy('title');
            foreach ($rows as $row) {
                if (isset($legacy[$row->id]) && ($match = $matches->get($legacy[$row->id]))
                    && $match->created_at?->lte($row->time)) {
                    $row->target_id = $match->id;
                }
            }
        }

        $targets = fn (string $type) => $rows->where('target_type', $type)->pluck('target_id')->filter()->unique();
        $issues = $targets('issue');
        $runs = $targets('flow');
        $issueNumbers = $issues->isEmpty() ? [] : $project->issues()->whereIn('id', $issues)->pluck('issue_number', 'id');
        $flows = $runs->isEmpty() ? [] : DB::table('flow_runs')->where('project_id', $project->id)
            ->whereIn('id', $runs)->pluck('id')->flip();
        foreach ($rows as $row) {
            $id = $row->target_id;
            $row->href = match ($row->target_type) {
                'issue' => isset($issueNumbers[$id])
                    ? route('issues.show', $params + ['issue' => $issueNumbers[$id]], false)
                    : route('issues', $params + ['status' => 'all'], false),
                'flow' => route('flows', $params + ['run' => isset($flows[$id]) ? $id : null], false),
                'storage' => route('project.storage', $params, false),
                'job_failed' => route('jobs', $params, false),
                'error_spike' => route('exceptions', $params, false),
                'vulnerable_dependency' => route('insights', $params + ['tab' => 'dependencies'], false),
                'releases' => route('insights', $params + ['tab' => 'regressions'], false),
                'performance_anomaly' => route('insights', $params, false),
                'uptime_down', 'heartbeat_failed' => route('uptime', $params, false),
                default => route('dashboard', $params, false),
            };
            unset($row->target_type, $row->target_id);
        }
    }

    private static function legacyType(string $title): string
    {
        return match (true) {
            str_starts_with($title, 'Flow · ') => 'flow',
            str_starts_with($title, 'Team storage at ') => 'storage',
            str_starts_with($title, '🔥 Error Spike') => 'error_spike',
            preg_match('/^(🚨 New Exception: |⏱️ High Latency: |(Resolved|Regression|Escalated) · )/u', $title) === 1 => 'issue',
            preg_match('/^(🚨 Uptime Alert|💓 Heartbeat Failure|Recovered · )/u', $title) === 1 => 'uptime_down',
            in_array($title, ['Latency anomaly', 'Possible worker memory leak', 'Unusual server error rate'], true) => 'performance_anomaly',
            default => 'dashboard',
        };
    }
}
