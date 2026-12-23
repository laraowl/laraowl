<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Services\FlowLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class FlowController
{
    public function __invoke(Request $request, Team $current_team, Project $project, ?string $run = null): Response
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'in:1h,24h,7d,14d,30d,custom'],
            'from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d'],
            'to' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'state' => ['nullable', 'string', 'max:32'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]) + ['period' => '24h'];
        $base = route('flows', ['current_team' => $current_team, 'project' => $project], false);
        $shared = [
            'base' => $base, 'filters' => $filters, 'period' => $filters['period'],
            'nowMs' => FlowLedger::nowMs(), 'deadlineMinutes' => FlowLedger::DEADLINE_MS / 60000,
        ];

        // A bookmarked run remains accessible even when it falls outside the list window.
        if ($run !== null) {
            return $this->show($project, $run, $shared);
        }

        $custom = $filters['period'] === 'custom';
        $start = $custom ? CarbonImmutable::parse($filters['from']) : Record::periodStartsAt($filters['period']);
        $end = $custom ? CarbonImmutable::parse($filters['to'])->addDay() : null;
        $query = DB::table('flow_runs')->where('project_id', $project->id)
            ->where(function ($window) use ($start, $end) {
                $window->where(function ($started) use ($start, $end) {
                    $started->where('start_ms', '>=', $start->getTimestampMs())
                        ->when($end, fn ($q) => $q->where('start_ms', '<', $end->getTimestampMs()));
                })->orWhere(function ($pending) use ($start, $end) {
                    // Out-of-order events can arrive before the start is known.
                    $pending->whereNull('start_ms')->where('created_at', '>=', $start)
                        ->when($end, fn ($q) => $q->where('created_at', '<', $end));
                });
            });
        $counts = (clone $query)->selectRaw('state, count(*) as total')->groupBy('state')->pluck('total', 'state');
        $state = $filters['state'] ?? '';
        $total = $state === '' ? $counts->sum() : $counts->get($state, 0);
        $runs = $query->when($state !== '', fn ($q) => $q->where('state', $state))->orderByDesc('id')
            ->paginate(25, ['id', 'run_key', 'environment', 'state', 'step', 'next_owner', 'start_ms', 'finish_ms'], total: (int) $total)
            ->appends($filters)->onEachSide(1);

        return Inertia::render('projects/flows/index', $shared + [
            'runs' => $runs, 'counts' => $counts,
        ]);
    }

    private function show(Project $project, string $run, array $shared): Response
    {
        $selected = DB::table('flow_runs')->where('project_id', $project->id)->where('id', $run)
            ->first(['id', 'run_key', 'definition', 'environment', 'state', 'step', 'next_owner',
                'start_ms', 'finish_ms', 'deadline_ms', 'attempt']);
        abort_unless($selected, 404);
        $events = DB::table('flow_events')->where('run_id', $selected->id)->orderBy('occurred_ms')->orderBy('id')
            ->get(['id', 'step', 'service', 'attempt', 'occurred_ms', 'trace_hex', 'release_name']);
        $references = $project->records()->whereIn('trace_hex', $events->pluck('trace_hex')->filter()->unique())
            ->selectRaw('trace_hex,min(id) as record_id')->groupBy('trace_hex')->pluck('record_id', 'trace_hex');
        foreach ($events as $event) {
            $event->record_id = $references[$event->trace_hex] ?? null;
        }
        $observations = DB::table('flow_observations')->where('run_id', $selected->id)->orderBy('id')
            ->get(['kind', 'created_at'])->map(fn ($row) => [
                'kind' => $row->kind, 'time' => CarbonImmutable::parse($row->created_at)->getTimestampMs(),
            ]);

        return Inertia::render('projects/flows/show', $shared + [
            'selected' => $selected, 'events' => $events, 'observations' => $observations,
        ]);
    }
}
