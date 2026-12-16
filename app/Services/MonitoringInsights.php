<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;

final class MonitoringInsights
{
    private const STAGES = ['bootstrap', 'before_middleware', 'action', 'render', 'after_middleware', 'sending', 'terminating'];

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
        $timeline = $trace === null ? [] : $project->records()->where('trace_id', $trace)->oldest('id')->limit(200)
            ->cursor()->map(function (Record $row) {
                $p = $row->payload;

                return ['time' => (float) ($p['timestamp'] ?? $row->created_at->timestamp), 'event' => $row->type,
                    'server' => $this->label($p['server'] ?? ''), 'operation' => $this->label($p['route_path'] ?? $p['name'] ?? $row->fingerprint),
                    'ms' => round((float) ($p['duration'] ?? 0) / 1000, 2), 'execution' => $this->label($p['execution_id'] ?? $p['attempt_id'] ?? ''),
                    'span' => $this->label($p['span'] ?? ''), 'parent' => $this->label($p['parent_span'] ?? '')];
            })->collect()->sortBy('time')->values()->all();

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
