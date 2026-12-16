<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Team;
use App\Services\MonitoringInsights;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class InsightsController
{
    public function __invoke(Request $request, Team $current_team, Project $project, MonitoringInsights $insights): Response
    {
        $filters = $request->validate(['hours' => ['integer', 'in:1,24,168,720'], 'trace' => ['nullable', 'string', 'max:64']]);
        $hours = (int) ($filters['hours'] ?? 24);

        return Inertia::render('dashboard/insights', [
            'report' => fn () => $insights->report($project, $filters['trace'] ?? null),
            'history' => fn () => $insights->history($project, $hours),
            'hours' => $hours,
            'backlog' => fn () => $insights->backlog($project),
        ]);
    }
}
