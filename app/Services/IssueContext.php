<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Project;
use App\Models\Record;
use Illuminate\Support\Arr;

final class IssueContext
{
    public static function payload(array $payload): array
    {
        // Only the SDK's opted-in numeric and boolean fields belong in a report.
        unset($payload['input']);
        if (($payload['diagnostics_version'] ?? null) === 1 && is_array($payload['payload'] ?? null)) {
            $payload['input'] = array_filter(array_slice($payload['payload'], 0, 16, true),
                static fn ($value) => is_int($value) || is_bool($value));
        }
        foreach (['headers', 'response_headers'] as $key) {
            $headers = $payload[$key] ?? null;
            if (is_string($headers)) {
                $headers = json_decode($headers, true, 5);
            }
            unset($payload[$key]);
            if (is_array($headers)) {
                $payload[$key] = Arr::only(array_change_key_case($headers), [
                    'accept', 'content-type', 'content-length', 'accept-encoding', 'content-encoding',
                ]);
            }
        }

        return $payload;
    }

    public static function forIssue(Project $project, Issue $issue, ?Record $record): array
    {
        $since = now()->startOfDay()->subDays(13);
        $previous = $since->copy()->subDays(14);
        // A delayed exception is evidence for the original failure, not another occurrence.
        $failure = $issue->type === 'failure';
        $counts = $issue->records()->where('created_at', '>=', $previous)
            ->when($failure, fn ($query) => $query->where('type', '!=', 'exception'))
            ->selectRaw('DATE(created_at) as day, count(*) as n')->groupByRaw('DATE(created_at)')->pluck('n', 'day');
        $days = [];
        for ($i = 0; $i < 14; $i++) {
            $date = $since->copy()->addDays($i)->toDateString();
            $days[] = ['date' => $date, 'count' => (int) ($counts[$date] ?? 0)];
        }

        $priorCount = $counts->filter(fn ($n, $date) => $date < $since->toDateString())->sum();
        $data = ['previousCount' => (int) $priorCount, 'days' => $days, 'request' => null, 'events' => [], 'limited' => false];
        $payload = $record?->payload ?? [];
        $trace = $record?->trace_hex ?? TelemetryStore::hex($payload['trace_id'] ?? null);
        if ($trace === null) {
            return $data;
        }
        $rows = $project->records()->where('trace_hex', $trace)->oldest('id')->limit(101)->get();
        $data['limited'] = $rows->count() > 100;
        $candidates = [];
        foreach ($rows->take(100) as $row) {
            $p = $row->payload;
            if ($row->type === 'request') {
                $candidates[] = $row;

                continue;
            }
            if (! in_array($row->type, ['query', 'log', 'cache', 'cache-event', 'outgoing-request', 'queued-job', 'exception', 'mail', 'notification', 'custom-event', 'security-event'], true)) {
                continue;
            }
            $label = $p['security_event'] ?? $p['sql'] ?? $p['message'] ?? $p['name'] ?? $p['host'] ?? $p['key'] ?? $p['class'] ?? '';
            $data['events'][] = [
                'type' => $row->type, 'time' => $p['timestamp'] ?? $row->created_at?->getTimestamp(),
                'label' => is_string($label) ? mb_substr($label, 0, 512) : '',
                'level' => $p['level'] ?? null, 'duration' => $p['duration'] ?? null, 'current' => $record->is($row),
            ];
        }
        usort($data['events'], fn ($a, $b) => $a['time'] <=> $b['time']);
        $best = 0;
        foreach ($candidates as $candidate) {
            $p = self::payload($candidate->payload);
            $score = ! empty($payload['execution_id']) && $payload['execution_id'] === ($p['execution_id'] ?? null) ? 4 : 0;
            if (! empty($p['span']) && in_array($p['span'], [$payload['span'] ?? null, $payload['parent_span'] ?? null], true)) {
                $score += 2;
            }
            if (count($candidates) === 1 && ! $data['limited'] && ($payload['service_name'] ?? null) === ($p['service_name'] ?? null)) {
                $score++;
            }
            if ($score <= $best) {
                continue;
            }
            $best = $score;
            $data['request'] = ['id' => (string) $candidate->id] + Arr::only($p, [
                'method', 'route_path', 'status_code', 'duration', 'request_size', 'response_size', 'peak_memory_usage',
                'memory_scope', 'server', 'headers', 'response_headers', 'input', 'user', 'queries', 'logs', 'exceptions',
            ]);
        }

        return $data;
    }
}
