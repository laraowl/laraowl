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
        $trace = $request->validate(['trace' => ['nullable', 'string', 'max:64']])['trace'] ?? null;

        return Inertia::render('dashboard/insights', $insights->report($project, $trace));
    }
}
