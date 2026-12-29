<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Team;
use App\Services\Dependencies\Overview;
use App\Services\MonitoringInsights;
use App\Services\Releases;
use App\Services\SecurityPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

final class InsightsController
{
    public function __invoke(Request $request, Team $current_team, Project $project, MonitoringInsights $insights): Response
    {
        $identity = ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'];
        $filters = $request->validate([
            'tab' => ['sometimes', 'in:overview,releases,comparisons,regressions,dependencies'],
            'hours' => ['integer', 'in:1,24,168,720'],
            'trace' => ['nullable', 'string', 'max:64'],
            'scope' => $identity, 'release' => $identity, 'base' => $identity,
            'mode' => ['sometimes', 'in:versions,periods'],
            'days' => ['integer', 'in:1,7,30'],
            'baseline_end' => ['date_format:Y-m-d', 'before:today', 'after_or_equal:1970-02-01'],
            'target_end' => ['date_format:Y-m-d', 'before:today', 'after_or_equal:1970-02-01'],
        ]);
        $tab = $filters['tab'] ?? 'overview';
        $hours = (int) ($filters['hours'] ?? 24);
        $props = ['securitySummary' => fn () => SecurityPolicy::summary($project), 'tab' => $tab, 'hours' => $hours, 'trace' => $filters['trace'] ?? null];
        $props += ['scope' => $filters['scope'] ?? null, 'release' => $filters['release'] ?? null, 'base' => $filters['base'] ?? null];
        if ($tab === 'dependencies') {
            return Inertia::render('dashboard/insights', $props + ['dependencies' => Overview::page($project, $request)]);
        }
        if ($tab === 'overview') {
            return Inertia::render('dashboard/insights', $props + [
                'report' => fn () => $insights->report($project, $filters['trace'] ?? null),
                'history' => fn () => $insights->history($project, $hours),
                'backlog' => fn () => $insights->backlog($project),
            ]);
        }

        if ($tab === 'comparisons' && ($filters['mode'] ?? '') === 'periods') {
            $days = (int) ($filters['days'] ?? 1);
            $today = Carbon::today('UTC');
            $end = isset($filters['target_end']) ? Carbon::parse($filters['target_end'], 'UTC') : $today->copy()->subDay();
            $start = isset($filters['baseline_end']) ? Carbon::parse($filters['baseline_end'], 'UTC') : $end->copy()->subDays($days);

            return Inertia::render('dashboard/insights', $props + [
                'periods' => [
                    'days' => $days, 'max' => $today->subDay()->toDateString(),
                    'before' => $insights->periodTotals($project, $start, $days),
                    'after' => $insights->periodTotals($project, $end, $days),
                ],
            ]);
        }

        $versions = Releases::report($project, $props['scope']);
        if ($tab === 'regressions') {
            $versions['returned'] = $project->issues()->whereIn('regressed_release', array_column($versions['items'], 'identity'))
                ->latest('last_seen_at')->limit(50)->get(['issue_number', 'title', 'status', 'regressed_release']);
        }

        return Inertia::render('dashboard/insights', $props + ['versions' => $versions]);
    }
}
