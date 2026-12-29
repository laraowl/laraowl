<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Services\Dependencies\Overview;
use App\Services\IngestKeys;
use App\Services\RecordService;
use App\Services\TelemetryStore;
use App\Support\ExceptionTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class RecordController extends Controller
{
    protected RecordService $recordService;

    public function __construct(RecordService $recordService)
    {
        $this->recordService = $recordService;
    }

    /**
     * Unified Entry Point for Monitoring Dashboards.
     */
    public function index(Request $request, Team $current_team, Project $project): Response
    {
        $routeName = $request->route()->getName();
        [$period, $from, $to] = $this->range($request);

        if ($routeName === 'dashboard') {
            return $this->renderDashboardIndex($project, $period, $from, $to);
        }

        $method = 'render'.Str::studly(str_replace('-', '_', $routeName)).'Index';

        if (method_exists($this, $method)) {
            return $this->{$method}($project, $period, $from, $to);
        }

        // Fallback for generic record lists (Logs, Cache, etc.)
        $type = $this->resolveTypeFromRoute($routeName);

        return Inertia::render($this->resolveComponentPath($routeName), [
            'records' => $this->recordService->getPaginatedRecords($project, $type, $request->search, $period, $from, $to),
            'filters' => $request->only(['search', 'period', 'from', 'to']),
            'stats' => $this->recordService->getQuickStats($project, $period, $from, $to),
            'period' => $period,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Specialized Domain Renderers
     */
    protected function renderDashboardIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        $data = $this->chartData($this->recordService->dashboard($project, $period, $from, $to));
        $canManage = request()->user()->can('manage', $project);

        return Inertia::render('dashboard/index', $data + [
            'dependencyCount' => fn () => Overview::banner($project),
            'canManageProject' => $canManage,
            // An empty filter window does not mean the project needs to be connected.
            'sdkSetup' => fn () => $canManage && $data['total_requests'] === 0
                && ! $project->records()->exists() && ! $project->rollups()->exists()
                ? ['hasKey' => IngestKeys::hasActive($project), 'serverUrl' => url('/')]
                : null,
            'from' => $from,
            'to' => $to,
        ]);
    }

    protected function renderRequestsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        $sort = request()->query('sort') ?? 'total';
        $direction = request()->query('direction') ?? 'desc';

        return $this->renderWithStats('projects/requests', $this->recordService->getRequestStats($project, $period, $from, $to, $sort, $direction), $project, $period, $from, $to);
    }

    protected function renderUsersIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/users', $this->recordService->getUserStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderJobsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/jobs', $this->recordService->getJobStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderExceptionsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/exceptions', $this->recordService->getExceptionStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderCommandsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/commands', $this->recordService->getCommandStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderQueriesIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        $sort = request()->string('sort', 'calls')->toString();
        $direction = request()->string('direction', 'desc')->toString();

        return $this->renderWithStats('projects/queries', $this->recordService->getQueryStats($project, $period, $from, $to, $sort, $direction), $project, $period, $from, $to);
    }

    protected function renderScheduledTasksIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/scheduled-tasks', $this->recordService->getScheduledTaskStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderNotificationsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/notifications', $this->recordService->getNotificationStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderMailIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/mail', $this->recordService->getMailStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderOutgoingRequestsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/outgoing-requests', $this->recordService->getOutgoingRequestStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderUptimeIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/uptime', $this->recordService->getUptimeStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderCacheIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return $this->renderWithStats('projects/cache', $this->recordService->getCacheStats($project, $period, $from, $to), $project, $period, $from, $to);
    }

    protected function renderLogsIndex(Project $project, string $period, ?string $from, ?string $to): Response
    {
        return Inertia::render('projects/logs/index', [
            'records' => $this->recordService->getLogRecords($project, request('search'), $period, $from, $to),
            'filters' => request()->only(['search', 'period', 'from', 'to']),
            'stats' => $this->recordService->getQuickStats($project, $period, $from, $to),
            'period' => $period,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Drill-down Detail Handlers (Hashed)
     */
    public function showDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/requests/show');
    }

    public function showJobDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/jobs/show');
    }

    public function showExceptionDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/exceptions/show');
    }

    public function showQueryDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/queries/show');
    }

    public function showCommandDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/commands/show');
    }

    public function showScheduledTaskDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/scheduled-tasks/show');
    }

    public function showNotificationDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/notifications/show');
    }

    public function showMailDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/mail/show');
    }

    public function showOutgoingRequestDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        return $this->renderHistory($project, $hash, 'projects/outgoing-requests/show');
    }

    private function range(Request $request): array
    {
        $filters = $request->validate([
            'period' => 'sometimes|string|in:1h,24h,7d,14d,30d,custom',
            'from' => 'exclude_unless:period,custom|required|date_format:Y-m-d',
            'to' => 'exclude_unless:period,custom|required|date_format:Y-m-d|after_or_equal:from',
            'sort' => 'sometimes|nullable|string|max:64',
            'direction' => 'sometimes|nullable|string|in:asc,desc',
            'search' => 'sometimes|nullable|string|max:500',
        ]);
        if (isset($filters['from'])) {
            abort_if($request->date('from')->diffInDays($request->date('to')) > 365, 422);
        }

        return [$filters['period'] ?? '1h', $filters['from'] ?? null, $filters['to'] ?? null];
    }

    public function showUserDetails(Request $request, Team $current_team, Project $project, string $hash): Response
    {
        [$period, $from, $to] = $this->range($request);

        return Inertia::render('projects/users/show', $this->recordService->getUserHistory($project, $hash, $period, $from, $to));
    }

    /**
     * Helpers
     */
    protected function renderHistory(Project $project, string $hash, string $component): Response
    {
        [$period, $from, $to] = $this->range(request());
        $history = $this->recordService->getHistoryByHash($project, $hash, $period, $from, $to);

        // Find the best record to use for meta (one that has identifying info)
        $first = $history->firstWhere(function ($r) {
            return ! empty($r->payload['name']) ||
                   ! empty($r->payload['job']) ||
                   ! empty($r->payload['command']) ||
                   ! empty($r->payload['route_path']) ||
                   ! empty($r->payload['class']);
        }) ?: $history->first();

        return Inertia::render($component, [
            'hash' => $hash,
            'meta' => $first ? ExceptionTrace::normalize($first->payload) : [],
            'records' => $history,
            'period' => $period,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /** Compact long series for the UI only. Never average the averages without weights. */
    private function chartData(array $data): array
    {
        foreach (['timeSeries', 'exceptionTimeSeries'] as $key) {
            $points = $data[$key] ?? [];
            // Preserve distinct hourly counts before a compacted bin can straddle two hours.
            if ($key === 'timeSeries' && count($points) > 240 && isset($points[0]['at'])
                && $points[0]['end'] - $points[0]['at'] === 60
                && (isset($data['auth_users_count']) || isset($data['users']))) {
                $hours = [];
                foreach ($points as $row) {
                    $at = intdiv($row['at'], 3600) * 3600;
                    $hours[$at] = ['at' => $at, 'end' => $at + 3600,
                        'active_users' => max($hours[$at]['active_users'] ?? 0, $row['active_users'])];
                }
                $data['hourlyUsers'] = array_values($hours);
            }
            if (count($points) <= 240) {
                continue;
            }
            $width = (int) ceil(count($points) / 240);
            $data[$key] = [];
            foreach (array_chunk($points, $width) as $chunk) {
                $point = $chunk[0];
                foreach (['total', 'ok', 'client_error', 'server_error', 'hits', 'misses', 'writes', 'total_requests', 'authed', 'guest'] as $field) {
                    $point[$field] = array_sum(array_column($chunk, $field));
                }
                $point['minute'] .= ' – '.end($chunk)['minute'];
                $point['active_users'] = max(array_column($chunk, 'active_users'));
                $n = array_sum(array_column($chunk, 'duration_count'));
                $point['avg_duration'] = $n ? round(array_sum(array_column($chunk, 'duration_sum')) / $n, 2) : 0;
                $point['end'] = end($chunk)['end'] ?? null;
                $point['duration_count'] = $n;
                unset($point['duration_sum']);
                $data[$key][] = $point;
            }
        }

        return $data;
    }

    protected function renderWithStats(string $component, array $data, Project $project, string $period, ?string $from = null, ?string $to = null): Response
    {
        return Inertia::render($component.'/index', array_merge($this->chartData($data), [
            'chartContext' => fn () => $this->recordService->chartContext($project, $component, $period, $from, $to),
            'stats' => $this->recordService->getQuickStats($project, $period, $from, $to),
            'period' => $period,
            'from' => $from,
            'to' => $to,
        ]));
    }

    protected function resolveTypeFromRoute(string $routeName): string
    {
        $map = ['dashboard' => 'request', 'users' => 'user'];

        return $map[$routeName] ?? Str::singular($routeName);
    }

    protected function resolveComponentPath(string $routeName): string
    {
        return $routeName === 'dashboard' ? 'dashboard' : 'projects/'.$routeName.'/index';
    }

    public function showOccurrence(Team $current_team, Project $project, Record $record): Response
    {
        // The record is bound by global id, so verify it belongs to the project
        // in the URL — otherwise any member of any team could read another
        // team's telemetry by guessing record ids.
        abort_if($record->project_id !== $project->id, 404);

        $record->load('issue');
        $relatedRecords = [];
        $traceId = $record->trace_id ?? ($record->payload['trace_id'] ?? null);

        if ($traceId) {
            $relatedRecords = app(TelemetryStore::class)->trace($project, $traceId, $record->id);
        }

        return Inertia::render('projects/records/show', [
            'record' => $record,
            'relatedRecords' => $relatedRecords,
        ]);
    }
}
