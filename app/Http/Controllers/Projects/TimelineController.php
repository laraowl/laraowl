<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Services\MonitoringInsights;
use App\Services\TelemetryStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

final class TimelineController
{
    public function events(Request $request, Team $current_team, Project $project, TelemetryStore $store, MonitoringInsights $insights): JsonResponse
    {
        $params = $request->validate([
            'trace' => ['required', 'string', 'max:128'],
            'after' => ['required', 'integer', 'min:0'],
            'except' => ['sometimes', 'integer', 'min:0'],
            'summary' => ['sometimes', 'boolean'],
        ]);
        $rows = $store->trace($project, $params['trace'], (int) ($params['except'] ?? 0), (int) $params['after']);
        $events = $request->boolean('summary')
            ? $rows->map($insights->timelineSummary(...))
            : $rows->map($this->event(...));

        return response()->json([
            'events' => $events->values(),
            'next' => $rows->count() === 200 ? (string) $rows->last()->id : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function requests(Request $request, Team $current_team, Project $project, TelemetryStore $store): JsonResponse
    {
        $params = $request->validate(['id' => ['sometimes', 'integer', 'min:1']]);
        $rows = $store->timelineRequests($project, isset($params['id']) ? (int) $params['id'] : null);
        abort_if(isset($params['id']) && $rows->isEmpty(), 404);

        return response()->json($rows->map(fn (Record $row) => $this->event($row) + [
            'trace_id' => $row->trace_id ?? $row->payload['trace_id'] ?? null,
        ])->values())->header('Cache-Control', 'private, no-store');
    }

    // Keep secondary reads small and exclude headers, bodies, bindings and user context.
    private function event(Record $row): array
    {
        $keys = ['timestamp', 'duration', 'event_ns', 'duration_ns', 'span', 'parent_span',
            'execution_id', 'execution_stage', 'attempt_id', 'service_name', 'server', 'file', 'line',
            'method', 'route_path', 'host', 'status_code', 'name', 'class', 'job', 'command', 'type',
            'key', 'message', 'subject', 'sql', 'connection', 'bootstrap', 'before_middleware',
            'action', 'render', 'after_middleware', 'sending', 'terminating'];
        $payload = array_filter(Arr::only($row->payload ?? [], $keys), 'is_scalar');
        if ($row->type === 'outgoing-request' && ! isset($payload['host']) && is_string($row->payload['url'] ?? null)) {
            $payload['host'] = parse_url($row->payload['url'], PHP_URL_HOST);
        }

        return ['id' => (string) $row->id, 'type' => $row->type, 'payload' => $payload,
            'span_hex' => $row->span_hex, 'parent_hex' => $row->parent_hex,
            'service_name' => $row->service_name, 'duration_ns' => $row->duration_ns];
    }
}
