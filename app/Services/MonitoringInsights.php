<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class MonitoringInsights
{
    private const STAGES = ['bootstrap', 'before_middleware', 'action', 'render', 'after_middleware', 'sending', 'terminating'];

    private const METRICS = 'SUM(count) AS requests, SUM(server_error_count) AS errors, SUM(sum_duration) AS duration_total, SUM(count_duration) AS timed, MAX(max_duration) AS peak';

    private static function formatTotals(object $row): array
    {
        return [
            'requests' => (int) $row->requests, 'errors' => (int) $row->errors,
            'mean_ms' => $row->timed ? round($row->duration_total / $row->timed / 1000, 2) : null,
            'max_ms' => $row->peak === null ? null : round($row->peak / 1000, 2),
        ];
    }

    private function totals(Project $project, CarbonInterface $start, CarbonInterface $end): array
    {
        $row = DB::table('record_rollups')->where('project_id', $project->id)
            ->where('type', 'request')->whereBetween('bucket', [$start, $end])
            ->selectRaw(self::METRICS)->first();

        return self::formatTotals($row);
    }

    public function periodTotals(Project $project, CarbonInterface $lastDay, int $days): array
    {
        $start = $lastDay->copy()->subDays($days - 1)->startOfDay();
        $end = $lastDay->copy()->endOfDay();

        return ['start' => $start->toDateString(), 'end' => $end->toDateString()]
            + $this->totals($project, $start, $end);
    }

    public function history(Project $project, int $hours): array
    {
        $end = now();
        $range = [$end->copy()->startOfHour()->subHours($hours - 1), $end];
        if ($hours > 0 && $hours <= 24) {
            $parts = app(RecordService::class)->insightWindow($project, $range[0]->toDateTimeString(), $end->toDateTimeString());
            if ($parts !== null && ($history = self::summarizeWindow($parts)) !== null) {
                return ['since' => $range[0]->toIso8601String()] + $history;
            }
        }
        $base = DB::table('record_group_rollups')->where('project_id', $project->id)
            ->where('type', 'request')->whereBetween('bucket', $range);

        return [
            'since' => $range[0]->toIso8601String(),
            'totals' => $this->totals($project, $range[0], $end),
            'routes' => $base->select('label', 'sublabel')->selectRaw(self::METRICS)
                ->groupBy('label', 'sublabel')->orderByDesc('requests')->orderBy('label')->orderBy('sublabel')
                ->limit(25)->get()->map(fn ($row) => ['endpoint' => trim($row->label.' '.$row->sublabel)] + self::formatTotals($row))->all(),
        ];
    }

    // Missing metadata (including old slices) must fall back to the exact query.
    private static function summarizeWindow(array $parts): ?array
    {
        $total = $routes = [];
        foreach ($parts as $part) {
            $total = RequestDays::merge($total, $part['total']);
            foreach ($part['groups'] ?? [] as $row) {
                if (! in_array($row['stable_route'] ?? null, [true, 1, '1'], true)) {
                    return null;
                }
                $key = json_encode([$row['label'], $row['sublabel']], JSON_THROW_ON_ERROR);
                $routes[$key] = RequestDays::merge($routes[$key] ?? [], $row);
            }
        }
        $format = static fn (array $row) => self::formatTotals((object) [
            'requests' => $row['count'] ?? 0, 'errors' => $row['server_error_count'] ?? 0,
            'duration_total' => $row['sum_duration'] ?? 0, 'timed' => $row['count_duration'] ?? 0,
            'peak' => $row['max_duration'] ?? null,
        ]);
        usort($routes, static fn ($a, $b) => ($b['count'] <=> $a['count'])
            ?: strcmp($a['label'], $b['label']) ?: strcmp($a['sublabel'], $b['sublabel']));

        return [
            'totals' => $format($total),
            'routes' => array_map(static fn ($row) => [
                'endpoint' => trim($row['label'].' '.$row['sublabel']),
            ] + $format($row), array_slice($routes, 0, 25)),
        ];
    }

    // Compare the last five complete minutes with the previous hour at this project's traffic level.
    public function errorRate(Project $project): ?array
    {
        $end = now()->startOfMinute();
        $start = $end->copy()->subMinutes(5);
        $read = fn ($from, $to) => DB::table('record_rollups')->where('project_id', $project->id)
            ->where('type', 'request')->where('bucket', '>=', $from)->where('bucket', '<', $to)
            ->selectRaw('sum(count) as requests, sum(server_error_count) as errors')->first();
        $current = $read($start, $end);
        $baseline = $read($start->copy()->subHour(), $start);
        if ($current->requests < 20 || $baseline->requests < 100 || $current->errors < 5) {
            return null;
        }
        $rate = $current->errors / $current->requests;
        $normal = $baseline->errors / $baseline->requests;
        $deviation = sqrt($normal * max(0, 1 - $normal) / $current->requests);

        return $rate >= max($normal + 0.05, $normal * 2, $normal + 3 * $deviation)
            ? ['previous_percent' => round(100 * $normal, 2), 'recent_percent' => round(100 * $rate, 2),
                'requests' => (int) $current->requests, 'errors' => (int) $current->errors] : null;
    }

    public function seasonalErrorRate(Project $project): ?array
    {
        return null;
    }

    public function backlog(Project $project): array
    {
        $record = $project->records()->where('type', 'queue-depth')->latest('created_at')->latest('id')->first();
        $snapshot = $record?->payload['payload'] ?? [];
        $queues = $snapshot['queues'] ?? [];
        if (! is_array($queues)) {
            return [];
        }
        $timestamp = $record?->payload['timestamp'] ?? null;
        $time = is_numeric($timestamp) ? (float) $timestamp : $record?->created_at?->timestamp;
        $rows = [];
        foreach (array_slice($queues, 0, 100) as $queue) {
            if (! is_array($queue)) {
                continue;
            }
            $rows[] = ['connection' => $this->label($snapshot['connection'] ?? ''), 'queue' => $this->label($queue['queue'] ?? ''),
                'pending' => is_numeric($queue['pending'] ?? null) ? (int) $queue['pending'] : null,
                'total' => is_numeric($queue['total'] ?? null) ? (int) $queue['total'] : null,
                'time' => $time, 'status' => ! is_numeric($queue['total'] ?? null) ? 'Unavailable' : ($time < now()->timestamp - 120 ? 'Stale' : 'Current')];
        }

        return $rows;
    }

    public function report(Project $project, ?string $trace = null, bool $includeTrace = true): array
    {
        $routes = $calls = $slow = $workers = $deploys = $queues = $traces = $starts = [];
        $count = 0;
        $satisfied = 0;
        $requests = 0;
        $rows = $project->records()->latest('id')->limit(2000)->cursor();
        foreach ($rows as $row) {
            $count++;
            $p = $row->payload;
            $ms = max(0, (float) ($p['duration'] ?? 0) / 1000);
            $time = is_numeric($p['timestamp'] ?? null) ? (float) $p['timestamp'] : $row->created_at->timestamp;
            $deploy = $this->label($p['deploy'] ?? '');
            $server = $this->label($p['server'] ?? '');
            if ($row->trace_id && count($traces) < 20) {
                $traces[$row->trace_id] = $row->trace_id;
            }

            if ($row->type === 'request') {
                $name = $this->label($p['method'] ?? 'GET').' '.$this->label($p['route_path'] ?? '/');
                $failed = ($p['status_code'] ?? 0) >= 500;
                $points = $failed ? 0 : ($ms <= 300 ? 1 : ($ms <= 1200 ? .5 : 0));
                $satisfied += $points;
                $requests++;
                $routes[$name] ??= ['endpoint' => $name, 'errors' => 0, 'points' => 0, 'times' => [], 'stages' => array_fill_keys(self::STAGES, 0)];
                $routes[$name]['errors'] += (int) $failed;
                $routes[$name]['points'] += $points;
                $routes[$name]['times'][] = $ms;
                foreach (self::STAGES as $stage) {
                    $routes[$name]['stages'][$stage] += (float) ($p[$stage] ?? 0) / 1000;
                }
                if ($deploy !== '') {
                    $deploys[$deploy] ??= ['release' => $deploy, 'first' => $time, 'last' => $time, 'requests' => 0, 'errors' => 0, 'times' => []];
                    $deploys[$deploy]['first'] = min($time, $deploys[$deploy]['first']);
                    $deploys[$deploy]['last'] = max($time, $deploys[$deploy]['last']);
                    $deploys[$deploy]['requests']++;
                    $deploys[$deploy]['errors'] += (int) $failed;
                    $deploys[$deploy]['times'][] = $ms;
                }
                $worker = $this->label($p['worker_id'] ?? '');
                if ($worker !== '' && is_numeric($p['memory_bytes'] ?? null)) {
                    $workers["$server / $deploy / $worker"][] = [$time, (int) $p['memory_bytes']];
                }
            } elseif ($row->type === 'query' && $row->fingerprint) {
                $id = $row->fingerprint;
                $source = basename($this->label($p['file'] ?? '')).':'.(int) ($p['line'] ?? 0);
                $base = ['query' => substr($id, 0, 12), 'source' => $source, 'trace' => $row->trace_id, 'count' => 0, 'total_ms' => 0, 'max_ms' => 0];
                $execution = $this->label($p['execution_id'] ?? '');
                if ($execution !== '' && preg_match('/^\s*select\b/i', $this->label($p['sql'] ?? ''))) {
                    $key = json_encode([$row->trace_id, $execution, $id, $source]);
                    $calls[$key] ??= $base;
                    $this->addQuery($calls[$key], $ms);
                }
                if ($ms >= 100) {
                    $slow[$id] ??= $base;
                    $this->addQuery($slow[$id], $ms);
                }
            } elseif (in_array($row->type, ['queued-job', 'job-attempt'], true)) {
                $queue = $this->label($p['connection'] ?? '').' / '.$this->label($p['queue'] ?? 'default');
                $queues[$queue] ??= ['queue' => $queue, 'queued' => 0, 'attempts' => 0, 'failed' => 0, 'released' => 0, 'retries' => 0, 'times' => [], 'waits' => []];
                $job = $this->label($p['job_id'] ?? '');
                if ($row->type === 'queued-job') {
                    $queues[$queue]['queued']++;
                    if ($job !== '') {
                        $starts[$job]['queued'] = $time;
                    }
                } else {
                    $queues[$queue]['attempts']++;
                    $queues[$queue]['times'][] = $ms;
                    $queues[$queue]['failed'] += (int) (($p['status'] ?? '') === 'failed');
                    $queues[$queue]['released'] += (int) (($p['status'] ?? '') === 'released');
                    if (($p['attempt'] ?? 1) > 1) {
                        $queues[$queue]['retries']++;
                    } elseif ($job !== '') {
                        $starts[$job]['start'] = [$time, $queue];
                    }
                }
            }
        }

        foreach ($starts as $job) {
            if (isset($job['queued'], $job['start']) && $job['start'][0] >= $job['queued']) {
                $queues[$job['start'][1]]['waits'][] = 1000 * ($job['start'][0] - $job['queued']);
            }
        }

        $endpoints = $anomalies = $memory = [];
        foreach ($routes as $name => $route) {
            $times = $route['times'];
            $n = count($times);
            $stages = array_map(fn ($v) => round($v / $n, 2), $route['stages']);
            $endpoints[] = ['endpoint' => $name, 'requests' => $n, 'errors' => $route['errors'], 'score' => round(100 * $route['points'] / $n), 'p95_ms' => $this->p95($times)] + $stages;
            if ($n >= 30) {
                $recent = array_sum(array_slice($times, 0, 10)) / 10;
                $baseline = array_sum(array_slice($times, 10, 20)) / 20;
                if ($recent >= max(2 * $baseline, $baseline + 100)) {
                    $anomalies[] = ['endpoint' => $name, 'previous_ms' => round($baseline, 2), 'recent_ms' => round($recent, 2)];
                }
            }
        }
        foreach ($workers as $worker => $samples) {
            if (count($samples) < 30) {
                continue;
            }
            sort($samples);
            $means = array_map(fn ($group) => array_sum(array_column($group, 1)) / 10, array_chunk(array_slice($samples, -30), 10));
            if ($means[0] < $means[1] && $means[1] < $means[2] && $means[2] - $means[0] >= 4194304) {
                $memory[] = ['worker' => $worker, 'growth_mib' => round(($means[2] - $means[0]) / 1048576, 2)];
            }
        }

        if ($includeTrace) {
            $trace ??= $traces ? reset($traces) : null;
        }
        $timeline = $trace === null ? [] : app(TelemetryStore::class)->trace($project, $trace)
            ->map($this->timelineSummary(...))->sortBy(fn ($event) => $event['time'] ?? INF)->values()->all();

        return [
            'sample' => $count, 'score' => $requests ? round(100 * $satisfied / $requests) : null,
            'traces' => array_values($traces), 'selected' => $trace,
            'sections' => [
                'endpoints' => $this->top($endpoints, 'p95_ms'),
                'anomalies' => $this->top($anomalies, 'recent_ms'),
                'repeated' => $this->top(array_filter($calls, fn ($q) => $q['count'] >= 5), 'count'),
                'slow' => $this->top($slow, 'total_ms'),
                'memory' => $this->top($memory, 'growth_mib'),
                'releases' => $this->top($this->summarize($deploys), 'last'),
                'queues' => $this->top($this->summarize($queues), 'failed'),
                'timeline' => $timeline,
            ],
        ];
    }

    public function timelineSummary(Record $row): array
    {
        $p = $row->payload;

        // Ingestion time does not locate an operation within the trace.
        $time = is_numeric($p['timestamp'] ?? null) && $p['timestamp'] >= 0 ? (float) $p['timestamp'] : null;
        if ($time === null && is_numeric($p['event_ns'] ?? null) && $p['event_ns'] >= 0) {
            $time = $p['event_ns'] / 1e9;
        }
        $ms = is_numeric($p['duration_ns'] ?? null) && $p['duration_ns'] >= 0
            ? $p['duration_ns'] / 1e6
            : (is_numeric($p['duration'] ?? null) && $p['duration'] >= 0 ? $p['duration'] / 1000 : null);

        $group = null;
        if ($row->type === 'query' && is_string($p['sql'] ?? null) && preg_match('/^\s*select\b/i', $p['sql'])) {
            $group = hash('sha256', json_encode([$p['connection'] ?? '', $p['file'] ?? '', $p['line'] ?? null, trim($p['sql'])], JSON_THROW_ON_ERROR));
        }

        return ['id' => (string) $row->id, 'query_group' => $group, 'time' => $time, 'event' => $row->type, 'service' => $this->label($p['service_name'] ?? ''),
            'server' => $this->label($p['server'] ?? ''), 'operation' => $this->label($p['route_path'] ?? $p['name'] ?? $row->fingerprint),
            'ms' => $ms, 'execution' => $this->label($p['execution_id'] ?? $p['attempt_id'] ?? ''),
            'span' => $this->label($p['span'] ?? ''), 'parent' => $this->label($p['parent_span'] ?? '')];
    }

    private function label(mixed $value): string
    {
        return is_scalar($value) ? mb_substr((string) $value, 0, 180) : '';
    }

    private function addQuery(array &$stats, float $ms): void
    {
        $stats['count']++;
        $stats['total_ms'] = round($stats['total_ms'] + $ms, 3);
        $stats['max_ms'] = max($stats['max_ms'], $ms);
    }

    private function summarize(array $groups): array
    {
        return array_map(function ($row) {
            $row['p95_ms'] = $this->p95($row['times']);
            if (isset($row['waits'])) {
                $row['wait_p95_ms'] = $this->p95($row['waits']);
            }
            unset($row['times'], $row['waits']);

            return $row;
        }, $groups);
    }

    private function top(array $rows, string $column): array
    {
        return collect($rows)->sortByDesc($column)->take(25)->values()->all();
    }

    private function p95(array $times): ?float
    {
        sort($times);

        return $times ? round($times[(int) ceil(count($times) * .95) - 1], 2) : null;
    }
}
