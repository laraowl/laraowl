<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordGroupRollup;
use App\Models\RecordGroupUserBucket;
use App\Models\RecordIpBucket;
use App\Models\RecordRollup;
use App\Models\RecordUserBucket;
use Carbon\Carbon;
use Cron\CronExpression;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Predis\Connection\ConnectionException;

class RecordService
{
    public function dashboard(Project $project, string $period, ?string $from = null, ?string $to = null): array
    {
        $build = fn () => $this->getDashboardStats($project, $period, $from, $to) + [
            'stats' => $this->getQuickStats($project, $period, $from, $to),
        ];

        $ttl = (int) config('laraowl.dashboard_cache_seconds', 0);
        if ($ttl <= 0 || $from !== null || $to !== null || ! in_array($period, ['1h', '24h', '7d', '14d', '30d'], true)) {
            return $build();
        }

        if (($scope = $this->requestCacheScope($project)) === null) {
            return $build();
        }
        $report = RequestReports::open($project, $scope, $period, 'dashboard', 'desc');
        $key = "laraowl:dashboard:v8:{$report->id}:{$report->revision}:".now()->format('YmdHi');
        $result = null;
        try {
            $cache = Cache::store(config('laraowl.dashboard_cache_store', 'redis'));
            // Cache the wire format. PHP collections cannot be restored with serializable_classes disabled.
            $read = static function () use ($cache, $key): ?array {
                $raw = $cache->get($key);
                $data = is_string($raw) ? json_decode($raw, true) : null;
                if (! is_array($data) || ! isset($data['total_requests'], $data['stats'])) {
                    return null;
                }
                foreach (['active_users', 'impacted_users', 'recent_issues'] as $field) {
                    if (! is_array($data[$field] ?? null) || ! array_is_list($data[$field])) {
                        return null;
                    }
                }

                return $data;
            };
            if (($hit = $read()) !== null) {
                return $hit;
            }

            $lock = $cache->lock($key.':refresh', 30);
            $lock->betweenBlockedAttemptsSleepFor(random_int(35, 80));

            return $lock->block(5, function () use ($cache, $key, $ttl, $build, $read, &$result) {
                $result = $read();
                if ($result === null) {
                    $result = $build();
                    $encoded = json_encode($result);
                    if ($encoded !== false) {
                        $cache->put($key, $encoded, $ttl);
                    }
                }

                return $result;
            });
        } catch (\RedisException|ConnectionException|LockTimeoutException $e) {
            return $result ?? $build();
        }
    }

    /**
     * Get aggregated stats for various record types.
     */
    public function getQuickStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $types = ['request', 'exception', 'query', 'queued-job', 'job-attempt', 'scheduled-task', 'cache-event', 'log', 'mail', 'notification', 'outgoing-request'];

        $counts = RecordRollup::query()
            ->where('project_id', $project->id)
            ->whereIn('type', $types)
            ->forPeriod($period, $from, $to)
            ->select('type', DB::raw('SUM('.$this->col('count').') as total'))
            ->groupBy('type')
            ->pluck('total', 'type');

        $stats = [];

        foreach ($types as $type) {
            $stats[str_replace('-', '_', $type).'s'] = (int) ($counts[$type] ?? 0);
        }

        // Aggregate jobs
        $stats['jobs'] = $stats['queued_jobs'] + $stats['job_attempts'];

        return $stats;
    }

    /**
     * Aggregate Request Data
     */
    public function getRequestStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null, string $sort = 'total', string $direction = 'desc'): array
    {
        $sample = (int) config('laraowl.report_sample_percent', 0);
        if ($sample <= 0 || random_int(1, 100) > $sample) {
            return $this->requestStats($project, $period, $from, $to, $sort, $direction);
        }

        $started = hrtime(true);
        $cpu = self::cpuTime();
        try {
            return $this->requestStats($project, $period, $from, $to, $sort, $direction);
        } finally {
            logger()->info('Request report resources', [
                'project_id' => $project->id,
                'period' => in_array($period, ['1h', '24h', '7d', '14d', '30d', 'custom'], true) ? $period : 'default',
                'background' => app()->bound('reports.warming'),
                'elapsed_ms' => round((hrtime(true) - $started) / 1e6, 2),
                'php_cpu_ms' => $cpu === null ? null : round(self::cpuTime() - $cpu, 2),
                'process_peak_bytes' => memory_get_peak_usage(true),
            ]);
        }
    }

    private static function cpuTime(): ?float
    {
        if (! function_exists('getrusage')) {
            return null;
        }
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1000
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000;
    }

    private function requestStats(Project $project, ?string $period, ?string $from, ?string $to, string $sort, string $direction): array
    {
        $allowedSorts = ['method', 'path', 'total', 'ok_count', 'client_error_count', 'server_error_count', 'avg_duration', 'p95_duration'];
        $sort = in_array($sort, $allowedSorts) ? $sort : 'total';
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        if ($period === 'custom' && $from && $to && $this->supportsDays()
            && in_array($sort, ['total', 'ok_count', 'client_error_count', 'server_error_count', 'p95_duration'], true)
            && ($scope = $this->requestCacheScope($project))) {
            $start = Carbon::parse($from)->utc();
            $end = Carbon::parse($to)->utc();
            if (strlen($to) === 10) {
                $end = $end->endOfDay();
            }
            if ($start <= $end && $start->second === 0 && $start->diffInHours($end) <= 48) {
                $dates = [];
                for ($day = $start->copy()->startOfDay(); $day <= $end; $day = $day->addDay()) {
                    $dates[] = $day->toDateString();
                }
                $parts = RequestSlices::read($project, $scope.':'.$project->team_id,
                    $start->toDateTimeString(), $end->toDateTimeString(), $dates,
                    fn (...$args) => $this->sliceSource($project, ...$args), true);
                if ($parts !== null) {
                    return $this->combinedReport($project, $period, $from, $to, $sort, $direction,
                        RequestDays::combine($parts));
                }
            }
        }

        $build = fn () => $this->dailyReport($project, $period, $from, $to, $sort, $direction)
            ?? $this->requestReport($project, $period, $from, $to, $sort, $direction);
        if ($period === 'custom' && $this->isPgsql() && ! DB::transactionLevel()) {
            return DB::transaction(function () use ($build) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

                return $build();
            });
        }
        $ttl = min(30, (int) config('laraowl.requests_cache_seconds', 5));
        if ($ttl <= 0 || DB::transactionLevel() || $from || $to || ! in_array($period, ['7d', '14d', '30d'], true)) {
            return $build();
        }

        $page = Paginator::resolveCurrentPage();
        $scope = $this->requestCacheScope($project);
        if ($scope === null) {
            return $build();
        }
        if ($page !== 1) {
            return $build();
        }
        $report = RequestReports::open($project, $scope, $period, $sort, $direction);
        $slot = now()->startOfMinute();
        $minute = $slot->toDateTimeString();
        $key = "laraowl:requests:v3:{$report->id}:{$report->revision}:".$slot->format('YmdHi');
        $result = null;
        try {
            $cache = Cache::store();
            $data = RequestReports::snapshot($report, $minute) ?? $cache->get($key);
            if ($data === null) {
                $lock = $cache->lock($key.':refresh', 35);
                $lock->betweenBlockedAttemptsSleepFor(random_int(35, 80));
                $data = $lock->block(15, function () use ($cache, $key, $ttl, $build, $report, $minute, &$result) {
                    // A different worker may have finished while we waited for the lease.
                    $fresh = DB::table('request_reports')->where('id', $report->id)->first();
                    if ($fresh && $fresh->revision === $report->revision && ($stored = RequestReports::snapshot($fresh, $minute)) !== null) {
                        return $stored;
                    }

                    return $cache->remember($key, $ttl, fn () => RequestReports::materialize($report, $minute, function () use ($build, &$result) {
                        $result = $build();
                        $rows = $result['requests'];

                        // Share only scalar data. Rebuild pagination for the current request.
                        return [
                            'requests' => array_map(static fn ($row) => $row instanceof RecordGroupRollup
                                ? $row->getAttributes() : (array) $row, $rows->items()),
                            'total' => $rows->total(),
                        ] + $result;
                    }));
                });
            }
        } catch (LockTimeoutException $e) {
            // A second full scan would amplify the load while the first is still running.
            abort(503, 'Report is still being calculated.', ['Retry-After' => '2']);
        } catch (\RedisException|ConnectionException $e) {
            return $result ?? $build();
        }
        $data['requests'] = new LengthAwarePaginator(array_map(static fn ($row) => (object) $row, $data['requests']), $data['total'], 20, $page,
            ['path' => Paginator::resolveCurrentPath(), 'query' => request()->query()]);
        unset($data['total']);

        return $data;
    }

    protected function requestCacheScope(Project $project): ?string
    {
        return 'community';
    }

    // Aggregate the selected minutes once. Merge histogram counts, never averages or percentiles.
    protected function requestBuckets(Project $project, string $period, ?string $from, ?string $to): Collection
    {
        $slot = $this->timeBucketSql($period, 'bucket');
        $fields = [DB::raw("$slot as slot"), DB::raw('MAX(max_duration) as max_duration')];
        foreach (RollupWriter::additiveColumns() as $key) {
            $fields[] = DB::raw('SUM('.$this->col($key).') as '.$this->col($key));
        }
        $users = RecordUserBucket::query()->where('project_id', $project->id)->where('type', 'request')
            ->forPeriod($period, $from, $to)->selectRaw("$slot as slot, COUNT(DISTINCT user_key) AS active_users")
            ->groupBy('slot')->pluck('active_users', 'slot');

        return RecordRollup::query()->where('project_id', $project->id)->where('type', 'request')
            ->forPeriod($period, $from, $to)->select($fields)->groupBy('slot')->toBase()->get()
            ->each(function ($row) use ($users) {
                $row->active_users = $users[$row->slot] ?? 0;
            });
    }

    public function insightWindow(Project $project, string $start, string $end): ?array
    {
        if (! $this->supportsDays() || ! ($scope = $this->requestCacheScope($project))) {
            return null;
        }
        $dates = [];
        $last = Carbon::parse($end)->startOfDay();
        for ($day = Carbon::parse($start)->startOfDay(); $day <= $last; $day = $day->addDay()) {
            if (count($dates) >= 2) {
                return null;
            }
            $dates[] = $day->toDateString();
        }

        return RequestSlices::read($project, $scope.':'.$project->team_id, $start, $end, $dates,
            fn (...$args) => $this->sliceSource($project, ...$args), true);
    }

    public function refreshRequestDays(Project $project): int
    {
        if (! $this->supportsDays() || ! ($scope = $this->requestCacheScope($project))) {
            return 0;
        }

        RequestSlices::refresh($project, $scope.':'.$project->team_id,
            fn (...$args) => $this->sliceSource($project, ...$args));

        return RequestDays::refresh($project, $scope.':'.$project->team_id,
            fn (...$args) => $this->dailySource($project, ...$args));
    }

    private function supportsDays(): bool
    {
        return DB::getDriverName() === 'pgsql' && ! DB::transactionLevel() && function_exists('gzcompress')
            && config('app.timezone') === 'UTC';
    }

    protected function dailySource(Project $project, string $start, string $end, array $dates): ?array
    {
        return DB::transaction(function () use ($project, $start, $end, $dates) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');

            // Keep sparse edges as independent index ranges in the same snapshot.
            // An OR across weeks can otherwise scan every intervening minute.
            if (count($dates) <= 3) {
                DB::statement('SET LOCAL max_parallel_workers_per_gather = 0');
                $parts = [];
                foreach ($dates as $date) {
                    $part = $this->readRequestDays($project, max($start, $date.' 00:00:00'),
                        min($end, $date.' 23:59:59'), [$date]);
                    if ($part === null) {
                        return null;
                    }
                    $parts += $part;
                }

                return $parts;
            }

            return $this->readRequestDays($project, $start, $end, $dates);
        });
    }

    protected function sliceSource(Project $project, string $start, string $end, array $dates, ?array $live): ?array
    {
        return DB::transaction(function () use ($project, $start, $end, $live) {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }
            DB::statement('SET LOCAL max_parallel_workers_per_gather = 0');
            $pieces = [];
            foreach ($live ?? [[$start, $end]] as [$from, $to]) {
                $part = $this->readRequestDays($project, $from, $to, [], true);
                if ($part === null) {
                    return null;
                }
                $pieces += $part;
            }

            return $pieces;
        });
    }

    private function readRequestDays(Project $project, string $start, string $end, array $dates, bool $slices = false): ?array
    {
        $result = [];
        $base = fn ($table) => DB::table($table)->where('project_id', $project->id)->where('type', 'request')
            ->whereBetween('bucket', [$start, $end])
            ->when(count($dates) > 1, fn ($query) => $query->whereIn(DB::raw('bucket::date'), $dates));
        $bucket = $slices
            ? "date_trunc('hour', bucket) + (extract(minute from bucket)::int / 10) * interval '10 minutes'"
            : 'bucket::date';
        $fields = ["$bucket AS day", 'max(max_duration) AS max_duration', 'min(min_duration) AS min_duration'];
        foreach (RollupWriter::additiveColumns() as $key) {
            $fields[] = "sum($key) AS $key";
        }
        $metric = $slices ? 'array_to_json(array_agg(distinct user_key))' : 'count(distinct user_key)';
        $users = $base('record_user_buckets')->selectRaw("$bucket AS day, $metric AS n")
            ->groupBy('day')->pluck('n', 'day');
        $select = implode(', ', $fields);
        foreach ($base('record_rollups')->selectRaw($select)->groupBy('day')->get() as $row) {
            $active = $users[$row->day] ?? 0;
            if ($slices) {
                $keys = $active ? json_decode($active, true, flags: JSON_THROW_ON_ERROR) : [];
                if (count($keys) > 1000) {
                    return null;
                }
                $result[$row->day]['users'] = $keys;
                $active = count($keys);
            }
            $result[$row->day]['total'] = (array) $row + ['active_users' => $active];
        }
        // Only reuse a fingerprint aggregate in Insights if it represents one endpoint.
        if ($slices) {
            $select .= ', (min(label) = max(label) AND min(sublabel) = max(sublabel)
                AND count(label) = count(*) AND count(sublabel) = count(*)) AS stable_route';
        }
        $rows = $base('record_group_rollups')
            ->selectRaw($select.', group_key AS hash, max(label) AS label, max(sublabel) AS sublabel, max(last_seen_at) AS last_seen')
            ->groupBy('day', 'group_key')->limit(5001)->get();
        if ($rows->count() > 5000) {
            return null;
        }
        foreach ($rows as $row) {
            $result[$row->day]['groups'][] = (array) $row;
        }

        return $result;
    }

    protected function dailyReport(Project $project, ?string $period, ?string $from, ?string $to, string $sort, string $direction): ?array
    {
        if ($from || $to || ! in_array($period, ['7d', '14d', '30d'], true)
            || ! in_array($sort, ['total', 'ok_count', 'client_error_count', 'server_error_count', 'p95_duration'], true)
            || ! $this->supportsDays() || ! ($scope = $this->requestCacheScope($project))) {
            return null;
        }
        $days = RequestDays::read($project, $scope.':'.$project->team_id, $period,
            fn ($from, $to, $dates) => RequestSlices::read($project, $scope.':'.$project->team_id,
                $from, $to, $dates, fn (...$args) => $this->sliceSource($project, ...$args))
                ?? $this->dailySource($project, $from, $to, $dates));
        if ($days === null) {
            return null;
        }

        return $this->combinedReport($project, $period, null, null, $sort, $direction, $days);
    }

    protected function combinedReport(Project $project, string $period, ?string $from, ?string $to, string $sort, string $direction, array $days): array
    {
        [$series, $groups] = $days;
        $rows = [];
        foreach ($groups as $group) {
            $row = (object) $group;
            $row->total = $row->count;
            $row->avg_duration = $row->count_duration ? round($row->sum_duration / $row->count_duration, 2) : 0.0;
            $row->p95_duration = $this->p95Duration($row);
            unset($row->count, $row->day, $row->stable_route);
            $rows[] = $row;
        }
        usort($rows, static fn ($a, $b) => (($a->$sort <=> $b->$sort) * ($direction === 'asc' ? 1 : -1)) ?: strcmp($a->hash, $b->hash));
        $page = Paginator::resolveCurrentPage();
        $list = new LengthAwarePaginator(array_slice($rows, ($page - 1) * 20, 20), count($rows), 20, $page,
            ['path' => Paginator::resolveCurrentPath(), 'query' => request()->query()]);

        return $this->requestReport($project, $period, $from, $to, $sort, $direction, $series, $list);
    }

    private function requestSummary(Project $project, string $period, ?string $from, ?string $to, ?array $days = null): array
    {
        $keys = RollupWriter::additiveColumns();
        $totals = (object) array_fill_keys($keys, 0);
        $totals->max_duration = 0;
        $points = collect();
        $read = fn () => $this->requestBuckets($project, $period, $from, $to);
        if ($days !== null) {
            $buckets = $days;
        } elseif ($period === 'custom' && $from && $to && ! DB::transactionLevel()
            && (int) config('laraowl.requests_cache_seconds', 5) > 0
            && Carbon::parse($from)->diffInHours(Carbon::parse($to), true) <= 48
            && ($scope = $this->requestCacheScope($project)) !== null) {
            $buckets = RequestReports::hourly($project, $scope, $from, $to,
                fn () => $read()->map(static fn ($row) => (array) $row)->all());
        } else {
            $buckets = $read();
        }
        foreach ($buckets as $bucket) {
            $row = (object) $bucket;
            foreach ($keys as $key) {
                $totals->$key += $row->$key;
            }
            $totals->max_duration = max($totals->max_duration, $row->max_duration ?? 0);
            $points[$row->slot] = [
                'duration_count' => (int) $row->count_duration, 'duration_sum' => (float) $row->sum_duration,
                'minute' => $row->slot, 'total' => (int) $row->count, 'ok' => (int) $row->ok_count,
                'client_error' => (int) $row->client_error_count, 'server_error' => (int) $row->server_error_count,
                'avg_duration' => round($this->avgDuration($row), 2), 'hits' => (int) $row->hits,
                'misses' => (int) $row->misses, 'writes' => (int) $row->writes, 'active_users' => (int) $row->active_users,
                'total_requests' => (int) $row->count, 'authed' => (int) $row->authed_count,
                'guest' => max(0, (int) $row->count - (int) $row->authed_count),
            ];
        }
        $totals->ok = $totals->ok_count;
        $totals->server_error = $totals->server_error_count;
        $totals->client_error = $totals->client_error_count;

        return [$totals, $this->fillTimeSeriesGaps($points, $period, $from, $to)];
    }

    protected function requestReport(Project $project, ?string $period, ?string $from, ?string $to, string $sort, string $direction, ?array $days = null, ?LengthAwarePaginator $list = null): array
    {
        if (in_array($period, ['7d', '14d', '30d', 'custom'], true)) {
            [$overview, $series] = $this->requestSummary($project, $period, $from, $to, $days);
        } else {
            $overview = $this->rollupTotals($project, 'request', $period, $from, $to);
        }

        $requests = ($list ?? $this->groupList(
            $project, 'request', $period, $from, $to,
            sort: $sort,
            direction: $direction,
            sortMap: ['method' => 'label', 'path' => 'sublabel'],
        ))->through(function ($row) {
            $row->method = $row->label;
            $row->path = $row->sublabel;

            return $row;
        });

        return [
            'requests' => $requests,
            'latency' => ['p50' => $this->p95Duration($overview, 0.50), 'p95' => $this->p95Duration($overview), 'p99' => $this->p95Duration($overview, 0.99)],
            'timeSeries' => $series ?? $this->getDetailedTimeSeries($project, 'request', $period, $from, $to),
            'overview' => [
                'ok' => (int) $overview->ok,
                'client_error' => (int) $overview->client_error,
                'server_error' => (int) $overview->server_error,
                'avg_duration' => round($this->avgDuration($overview), 2),
                'max_duration' => round((float) ($overview->max_duration ?? 0), 2),
                'min_duration' => round((float) ($overview->min_duration ?? 0), 2),
            ],
            'sort' => $sort,
            'direction' => $direction,
        ];
    }

    protected function dashboardQueries(Project $project, $start, $end): iterable
    {
        return $project->records()->where('type', 'query')->whereBetween('created_at', [$start, $end])
            ->latest('created_at')->latest('id')->limit(100)->cursor();
    }

    // Limit inspection to a small sample. Never return SQL or source paths to the dashboard.
    private function repeatedSelect(Project $project, $start, $end): ?string
    {
        $counts = [];
        foreach ($this->dashboardQueries($project, $start, $end) as $row) {
            $p = $row->payload;
            if (! $row->trace_id || ! $row->fingerprint || empty($p['execution_id']) || empty($p['file'])
                || empty($p['line']) || ! is_string($p['sql'] ?? null) || ! preg_match('/^\s*select\b/i', $p['sql'])) {
                continue;
            }
            $key = serialize([$row->trace_id, $p['execution_id'], $row->fingerprint, $p['connection'] ?? null, $p['file'], $p['line']]);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($counts[$key] >= 5) {
                return $row->trace_id;
            }
        }

        return null;
    }

    /**
     * Get comprehensive dashboard metrics.
     */
    public function getDashboardStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $current = $this->dashboardTotals($project, $period, $from, $to);
        $requestStats = $current['request'];
        $start = $period === 'custom' ? Carbon::parse($from) : Record::monitoringStart($period);
        $finish = $period === 'custom' ? Carbon::parse($to)->endOfDay()->addMicrosecond() : now()->startOfMinute()->addMinute();
        $priorStart = $start->copy()->subSeconds((int) $start->diffInSeconds($finish))->toDateTimeString();
        $priorEnd = $start->copy()->subSecond()->toDateTimeString();
        $prior = $this->dashboardTotals($project, 'custom', $priorStart, $priorEnd, true);
        $previous = $prior['request'];
        $exceptionStats = $current['exception'];
        $jobStats = $current['jobs'];

        $healthInsights = null;
        if ($requestStats->total > 0) {
            $end = $period === 'custom' ? $finish->copy()->subSecond() : now();
            $queries = $current['query'];
            // A previous jobs signal can disappear completely in the current window.
            $priorJobs = $previous->total >= 20 || $previous->count_duration >= 20 || $jobStats->total >= 20
                ? $prior['jobs']
                : null;
            $healthInsights = [
                'previous' => [
                    'requests' => (int) $previous->total, 'errors' => (int) $previous->server_error,
                    'timed' => (int) $previous->count_duration, 'p95' => $this->p95Duration($previous),
                    'jobs' => $priorJobs ? (int) ($priorJobs->ok + $priorJobs->server_error + $priorJobs->neutral) : 0,
                    'failed' => (int) ($priorJobs->server_error ?? 0),
                ],
                'querySamples' => (int) $queries->count_duration,
                'queryPeak' => $queries->max_duration === null ? null : (float) $queries->max_duration,
                'repeatedTrace' => $queries->total >= 5 ? $this->repeatedSelect($project, $start, $end) : null,
                'comparison' => Releases::dashboardComparison($project, $start, $end),
            ];
        }

        $hasExceptions = (int) $exceptionStats->total > 0;
        $impactedUsers = $hasExceptions
            ? $this->topUsers($project, 'exception', 'error_count', $period, $from, $to)
            : collect();
        $activeUsers = $this->topUsers($project, 'request', 'request_count', $period, $from, $to);

        $authCount = (int) ($activeUsers->first()?->distinct_total ?? 0);
        $impactCount = (int) ($impactedUsers->first()?->distinct_total ?? 0);
        $activeUsers->concat($impactedUsers)->each(function ($row) {
            unset($row->distinct_total);
        });
        $this->enrichUserRows($project, $impactedUsers->concat($activeUsers));

        return [
            'healthInsights' => $healthInsights,
            'previous_requests' => (int) $previous->total,
            'chartContext' => $this->chartContext($project, 'dashboard', $period ?? '1h', $from, $to, $previous, (int) $prior['exception']->total),
            'total_requests' => (int) $requestStats->total,
            'request_breakdown' => [
                'ok' => (int) $requestStats->ok,
                'client_error' => (int) $requestStats->client_error,
                'server_error' => (int) $requestStats->server_error,
            ],
            'duration_stats' => [
                'samples' => (int) ($requestStats->count_duration ?? 0),
                'p50' => $this->p95Duration($requestStats, 0.50),
                'p95' => $this->p95Duration($requestStats),
                'p99' => $this->p95Duration($requestStats, 0.99),
                'avg' => round($this->avgDuration($requestStats), 2),
                'max' => round((float) ($requestStats->max_duration ?? 0), 2),
                'min' => round((float) ($requestStats->min_duration ?? 0), 2),
            ],
            'total_exceptions' => (int) $exceptionStats->total,
            'recent_issues' => $project->issues()
                ->where('status', 'open')
                ->latest('last_seen_at')
                ->limit(5)
                ->get([
                    'issue_number',
                    'project_id',
                    'hash',
                    'type',
                    'title',
                    'message',
                    'status',
                    'priority',
                    'occurrences_count',
                    'users_count',
                    'first_seen_at',
                    'last_seen_at',
                ]),
            'timeSeries' => $this->getDetailedTimeSeries($project, 'request', $period, $from, $to),
            'exceptionTimeSeries' => $hasExceptions
                ? $this->getDetailedTimeSeries($project, 'exception', $period, $from, $to)
                : $this->fillTimeSeriesGaps(collect(), $period ?: '1h', $from, $to),
            'job_stats' => [
                'total' => (int) $jobStats->total,
                'processed' => (int) $jobStats->ok,
                'failed' => (int) $jobStats->server_error,
                'released' => (int) $jobStats->neutral,
                'avg_duration' => round($this->avgDuration($jobStats) / 1000, 2),
                'p95_duration' => round($this->p95Duration($jobStats) / 1000, 2),
            ],
            'impacted_users' => $impactedUsers,
            'impacted_count' => $impactCount,
            'auth_requests' => (int) $requestStats->authed,
            'active_users' => $activeUsers,
            'auth_users_count' => $authCount,
            'guest_users_count' => (int) $requestStats->total - (int) $requestStats->authed,
            'period' => $period,
            'uptime_status' => [
                'current' => $project->last_uptime_status ?? 'unknown',
                'last_check' => $project->last_uptime_check_at ? $project->last_uptime_check_at->toIso8601String() : null,
                'url' => $project->url,
            ],
        ];
    }

    /**
     * Aggregate User Data
     */
    public function getUserStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $user = $this->jsonValue('user');
        $statusCode = $this->jsonNumeric('status_code');
        $userHash = "MD5(COALESCE({$this->jsonText('user')}, 'Anonymous'))";

        $requestTotals = $this->rollupTotals($project, 'request', $period, $from, $to);
        $authCount = $this->distinctUsers($project, 'request', $period, $from, $to);
        $totalAuthRequests = (int) $requestTotals->authed;
        $guestCount = (int) $requestTotals->total - $totalAuthRequests;

        $userKey = $this->col('user_key');
        $isRequest = $this->col('type')." = 'request'";
        $isException = $this->col('type')." = 'exception'";

        $users = RecordUserBucket::query()
            ->where('project_id', $project->id)
            ->forPeriod($period, $from, $to)
            ->select([
                DB::raw("{$userKey} as user_id"),
                DB::raw("{$userKey} as user_name"),
                DB::raw("'' as user_email"),
                DB::raw("MD5({$userKey}) as hash"),
                DB::raw("SUM(CASE WHEN {$isRequest} THEN ".$this->col('count').' ELSE 0 END) as total_requests'),
                DB::raw("SUM(CASE WHEN {$isRequest} THEN ".$this->col('error_count').' ELSE 0 END) as error_count'),
                DB::raw("SUM(CASE WHEN {$isException} THEN ".$this->col('count').' ELSE 0 END) as exception_count'),
                DB::raw('MAX('.$this->col('last_seen_at').') as last_seen'),
            ])
            ->groupBy('user_key')
            ->orderBy('last_seen', 'desc');

        // Counted as distinct users rather than by asking the database how
        // many rows the grouping produces: `paginate()` answers that by
        // running the whole aggregate a second time inside a subquery.
        $users = $this->paginateWithKnownTotal(
            $users,
            $this->distinctUsers($project, null, $period, $from, $to),
            perPage: 20,
        );

        return [
            'users' => $this->enrichUserPaginator($project, $users),
            'timeSeries' => $this->getDetailedTimeSeries($project, 'request', $period, $from, $to),
            'overview' => [
                'auth_users' => $authCount,
                'guest_requests' => $guestCount,
                'auth_requests' => $totalAuthRequests,
            ],
        ];
    }

    /**
     * Aggregate Job Data
     */
    public function getJobStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $types = ['job-attempt', 'queued-job'];

        $overview = $this->rollupTotals($project, 'job-attempt', $period, $from, $to);

        $jobs = $this->groupList($project, $types, $period, $from, $to)
            ->through(function ($row) {
                $row->job_class = $row->label ?? 'Unknown Job';
                $row->processed_count = (int) $row->ok_count;
                $row->failed_count = (int) $row->server_error_count;

                return $row;
            });

        return [
            'jobs' => $jobs,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'job-attempt', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'processed' => (int) $overview->ok,
                'failed' => (int) $overview->server_error,
                'avg_duration' => round($this->avgDuration($overview), 2),
                'max_duration' => round((float) ($overview->max_duration ?? 0), 2),
            ],
        ];
    }

    /**
     * Exceptions Aggregation
     */
    public function getExceptionStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $userDistinct = $this->jsonDistinct('user');

        $overview = $this->rollupTotals($project, 'exception', $period, $from, $to);

        $uniqueTypes = $this->distinctGroups($project, 'exception', $period, $from, $to);

        $exceptions = $this->groupList($project, 'exception', $period, $from, $to, sort: 'last_seen');

        $userCounts = RecordGroupUserBucket::query()
            ->where('project_id', $project->id)
            ->where('type', 'exception')
            ->whereIn('group_key', collect($exceptions->items())->pluck('hash')->all())
            ->forPeriod($period, $from, $to)
            ->select('group_key', DB::raw('COUNT(DISTINCT '.$this->col('user_key').') as users'))
            ->groupBy('group_key')
            ->pluck('users', 'group_key');

        $exceptions->through(function ($row) use ($userCounts) {
            $row->class = $row->label;
            $row->message = $row->sublabel;
            $row->total_count = (int) $row->total;
            $row->user_count = (int) ($userCounts[$row->hash] ?? 0);

            return $row;
        });

        return [
            'exceptions' => $exceptions,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'exception', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'unique' => $uniqueTypes,
            ],
        ];
    }

    /**
     * Commands Aggregation
     */
    public function getCommandStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $exitCode = $this->jsonNumeric('exit_code');
        $duration = $this->jsonNumeric('duration');

        $overview = $this->rollupTotals($project, 'command', $period, $from, $to);

        $commands = $this->groupList($project, 'command', $period, $from, $to)
            ->through(function ($row) {
                $row->command_name = $row->label ?? 'Unknown Command';
                $row->success_count = (int) $row->ok_count;
                $row->failed_count = (int) $row->server_error_count;

                return $row;
            });

        return [
            'commands' => $commands,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'command', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'success' => (int) $overview->ok,
                'failed' => (int) $overview->server_error,
                'avg_duration' => round($this->avgDuration($overview), 2),
            ],
        ];
    }

    /**
     * Scheduled Tasks Aggregation
     */
    public function getScheduledTaskStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $exitCode = $this->jsonNumeric('exit_code');
        $exitCodeValue = $this->jsonValue('exit_code');
        $duration = $this->jsonNumeric('duration');
        $status = $this->jsonText('status');

        $overview = $this->rollupTotals($project, 'scheduled-task', $period, $from, $to);

        $tasks = $this->groupList($project, 'scheduled-task', $period, $from, $to)
            ->through(function ($task) {
                $task->command = $task->label ?? 'Unknown Task';
                $task->schedule = $task->sublabel;
                $task->processed_count = (int) $task->ok_count;
                $task->failed_count = (int) $task->server_error_count;
                $task->skipped_count = (int) $task->neutral_count;

                try {
                    if ($task->schedule) {
                        $cron = new CronExpression($task->schedule);
                        $task->next_run = $cron->getNextRunDate()->format('Y-m-d H:i:s');
                    } else {
                        $task->next_run = 'N/A';
                    }
                } catch (\Exception $e) {
                    $task->next_run = 'Invalid Schedule';
                }

                return $task;
            });

        return [
            'tasks' => $tasks,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'scheduled-task', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'success' => (int) $overview->ok,
                'failed' => (int) $overview->server_error,
                'avg_duration' => round($this->avgDuration($overview), 2),
            ],
        ];
    }

    /**
     * Query Aggregation
     */
    public function getQueryStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null, string $sort = 'calls', string $direction = 'desc'): array
    {
        $sortMap = ['calls' => 'total', 'total' => 'sum_duration', 'avg' => 'avg_duration'];
        $sort = isset($sortMap[$sort]) ? $sort : 'calls';
        $direction = $direction === 'asc' ? 'asc' : 'desc';

        $overview = $this->rollupTotals($project, 'query', $period, $from, $to);

        $queries = $this->groupList($project, 'query', $period, $from, $to, sort: $sort, direction: $direction, sortMap: $sortMap)
            ->withQueryString()
            ->through(function ($row) {
                $row->sql_query = $row->sublabel;
                $row->db_connection = $row->label ?? 'mysql';
                $row->total_calls = (int) $row->total;
                $row->total_duration = (float) $row->sum_duration;

                return $row;
            });

        return [
            'queries' => $queries,
            'sort' => $sort,
            'direction' => $direction,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'query', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'avg_duration' => round($this->avgDuration($overview), 2),
            ],
        ];
    }

    /**
     * Outgoing Requests Aggregation
     */
    public function getOutgoingRequestStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $statusCode = $this->jsonNumeric('status_code');
        $status = $this->jsonNumeric('status');
        $resolvedStatus = "COALESCE({$statusCode}, {$status})";
        $duration = $this->jsonNumeric('duration');

        $overview = $this->rollupTotals($project, 'outgoing-request', $period, $from, $to);

        $order = request()->query('rank');
        $hosts = $this->groupList($project, 'outgoing-request', $period, $from, $to,
            sort: in_array($order, ['avg_duration', 'server_error_count', 'client_error_count'], true) ? $order : 'total')
            ->through(function ($row) {
                $row->host = $row->label;

                return $row;
            });

        return [
            'hosts' => $hosts,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'outgoing-request', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'ok' => (int) $overview->ok,
                'failed' => (int) $overview->client_error + (int) $overview->server_error,
                'avg_duration' => round($this->avgDuration($overview), 2),
            ],
        ];
    }

    /**
     * Cache Aggregation
     */
    public function getCacheStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $cacheType = $this->jsonText('type');

        $overview = $this->rollupTotals($project, 'cache-event', $period, $from, $to);

        $keys = $this->groupList($project, 'cache-event', $period, $from, $to)
            ->through(function ($row) {
                $row->cache_key = $row->label;
                $row->hit_rate = $row->total > 0 ? round(((int) $row->hits / (int) $row->total) * 100, 2) : 0;

                return $row;
            });

        return [
            'keys' => $keys,
            'timeSeries' => $this->getDetailedTimeSeries($project, 'cache-event', $period, $from, $to),
            'overview' => [
                'total' => (int) $overview->total,
                'hits' => (int) $overview->hits,
                'misses' => (int) $overview->misses,
                'hit_rate' => $overview->total > 0 ? round(((int) $overview->hits / (int) $overview->total) * 100, 2) : 0,
            ],
        ];
    }

    /**
     * Notification Aggregation
     */
    public function getNotificationStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $channel = $this->jsonDistinct('channel');
        $status = $this->jsonText('status');

        $overview = $this->rollupTotals($project, 'notification', $period, $from, $to);

        $channelsCount = $this->distinctGroups($project, 'notification', $period, $from, $to, 'sublabel');

        $notifications = $this->groupList($project, 'notification', $period, $from, $to)
            ->through(function ($row) {
                $row->notification_class = $row->label;
                $row->channel = $row->sublabel;
                $row->failed_count = (int) $row->server_error_count;
                $row->sent_count = (int) $row->total - $row->failed_count;

                return $row;
            });

        return [
            'notifications' => $notifications,
            'overview' => [
                'total' => (int) $overview->total,
                'channels' => $channelsCount,
            ],
        ];
    }

    /**
     * Mail Aggregation
     */
    public function getMailStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $mailer = $this->jsonText('mailer');

        $overview = $this->rollupTotals($project, 'mail', $period, $from, $to);

        $uniqueMailables = $this->distinctGroups($project, 'mail', $period, $from, $to);

        $mailables = $this->groupList($project, 'mail', $period, $from, $to)
            ->through(function ($row) {
                $row->mailable_class = $row->label;
                $row->queued_count = (int) $row->ok_count;

                return $row;
            });

        return [
            'mailables' => $mailables,
            'overview' => [
                'total' => (int) $overview->total,
                'unique' => $uniqueMailables,
            ],
        ];
    }

    /**
     * Unified History Retriever via Fingerprint
     */
    public function getHistoryByHash(Project $project, string $hash, ?string $period = null, ?string $from = null, ?string $to = null): LengthAwarePaginator
    {
        return $project->records()
            ->where('fingerprint', $hash)
            ->forPeriod($period, $from, $to)
            ->latest()
            ->paginate(50)
            ->withQueryString()
            ->through(function ($record) {
                if (isset($record->payload['payload']) && is_array($record->payload['payload'])) {
                    $record->payload = array_merge($record->payload, $record->payload['payload']);
                }

                return $record;
            });
    }

    /**
     * Get specific user history with additional stats
     */
    public function getUserHistory(Project $project, string $hash, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $userKey = $this->resolveUserKeyFromHash($project, $hash);

        $records = $project->records()
            ->whereNotNull('user_key')->where('user_key', $userKey)
            ->forPeriod($period, $from, $to)
            ->latest()
            ->paginate(50)
            ->withQueryString();

        $first = $records->first();
        $user_name = 'Anonymous';
        $user_email = '';
        $user_id = 'Anonymous';

        if ($first) {
            $p = $first->payload;
            $user_name = $p['user']['name'] ?? $p['user_name'] ?? $p['user'] ?? 'Anonymous';
            $user_email = $p['user']['email'] ?? $p['user_email'] ?? '';
            $user_id = $p['user']['id'] ?? $p['user'] ?? 'Anonymous';
        }

        $details = $this->userDetailsByIds($project, [$user_id]);

        if (isset($details[(string) $user_id])) {
            $user_name = $details[(string) $user_id]['name'] ?: $user_name;
            $user_email = $details[(string) $user_id]['email'] ?: $user_email;
        }

        return [
            'user_name' => $user_name,
            'user_email' => $user_email,
            'user_id' => $user_id,
            'user_identifier' => $user_name, // legacy support
            'records' => $records,
            'stats' => $project->records()->forPeriod($period, $from, $to)
                ->whereNotNull('user_key')->where('user_key', $userKey)
                ->select([
                    DB::raw("SUM(CASE WHEN type = 'request' THEN 1 ELSE 0 END) AS requests"),
                    DB::raw("SUM(CASE WHEN type = 'exception' THEN 1 ELSE 0 END) AS exceptions"),
                    DB::raw('COUNT(*) as total'),
                    DB::raw('MIN(created_at) as first_seen'),
                    DB::raw('MAX(created_at) as last_seen'),
                ])->first(),
        ];
    }

    /**
     * Searched over `record_user_buckets`, which holds one row per user per
     * hour rather than one per record.
     */
    protected function resolveUserKeyFromHash(Project $project, string $hash): ?string
    {
        return RecordUserBucket::query()
            ->where('project_id', $project->id)
            ->whereRaw('MD5('.$this->col('user_key').') = ?', [$hash])
            ->value('user_key');
    }

    /**
     * Get general stats methods for other types (Mails, Notifications, etc.)
     */
    public function getMonitoringStats(Project $project, string $type, array $fields, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $select = ['fingerprint as hash', DB::raw('COUNT(*) as total')];
        $groupBy = ['fingerprint'];

        foreach ($fields as $alias => $path) {
            $select[] = DB::raw("{$this->jsonText($path)} as {$alias}");
            $groupBy[] = $alias;
        }

        $key = Str::plural(str_replace('-', '_', $type));

        return [
            $key => $project->records()
                ->ofType($type)
                ->forPeriod($period, $from, $to)
                ->select($select)
                ->groupBy($groupBy)
                ->paginate(20)->withQueryString(),
        ];
    }

    /**
     * Get paginated logs with flattened payload if needed.
     */
    public function getLogRecords(Project $project, ?string $search = null, ?string $period = null, ?string $from = null, ?string $to = null): LengthAwarePaginator
    {
        return $this->paginateRawRecords($project, 'log', $search, $period, $from, $to, searchMessage: true)
            ->through(function ($record) {
                if (isset($record->payload['payload']) && is_array($record->payload['payload'])) {
                    $record->payload = array_merge($record->payload, $record->payload['payload']);
                }

                return $record;
            });
    }

    /**
     * Common method to paginate records for a specific type.
     */
    public function getPaginatedRecords(Project $project, string $type, ?string $search = null, ?string $period = null, ?string $from = null, ?string $to = null): LengthAwarePaginator
    {
        return $this->paginateRawRecords($project, $this->resolveRecordType($type), $search, $period, $from, $to);
    }

    /**
     * A page of raw records, counted by the rollups rather than by the database.
     */
    protected function paginateRawRecords(Project $project, string $type, ?string $search, ?string $period, ?string $from, ?string $to, bool $searchMessage = false): LengthAwarePaginator
    {
        $query = $project->records()
            ->ofType($type)
            ->forPeriod($period, $from, $to)
            ->latest();

        if ($search) {
            if ($searchMessage) {
                $this->applyMessageSearch($query, $search);
            } else {
                $query->where('payload', 'like', '%'.$search.'%');
            }

            return $query->paginate(50)->withQueryString();
        }

        return $this->paginateWithKnownTotal($query, $this->rollupCount($project, $type, $period, $from, $to));
    }

    /**
     * Search the FULLTEXT-indexed `message` column.
     *
     * Uses the index on MySQL/MariaDB and PostgreSQL. FULLTEXT ignores tokens
     * shorter than its minimum length, and SQLite has no such index, so those
     * cases fall back to a LIKE over the same narrow column — still far cheaper
     * than scanning the JSON payload.
     *
     * @param  Builder<Record>|HasMany<Record, Project>  $query
     */
    protected function applyMessageSearch($query, string $search): void
    {
        $term = trim($search);
        $driver = DB::connection()->getDriverName();

        if ($term !== '' && mb_strlen($term) >= 3 && in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $query->whereFullText('message', $term);

            return;
        }

        $query->where('message', 'like', '%'.$term.'%');
    }

    /**
     * Map a route segment onto the record type the client emits.
     */
    protected function resolveRecordType(string $type): string
    {
        return [
            'job' => 'job-attempt',
            'cache' => 'cache-event',
        ][$type] ?? $type;
    }

    /**
     * Security Threats Aggregation
     */
    public function getSecurityStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $records = $project->records()->ofType('request')->forPeriod($period, $from, $to);
        $status = $this->jsonText('status');

        $uniqueIps = RecordIpBucket::query()
            ->where('project_id', $project->id)
            ->where('type', 'request')
            ->forPeriod($period, $from, $to)
            ->distinct()
            ->count('ip');

        $totalRequests = $this->rollupCount($project, 'request', $period, $from, $to);

        $overview = (object) [
            'unique_ips' => $uniqueIps,
            'total_requests' => $totalRequests,
        ];

        // Failed logins (last 24h or selected period)
        $failedLogins = $project->records()
            ->ofType('auth-event')
            ->forPeriod($period, $from, $to)
            ->whereRaw("{$status} = 'failed'")
            ->count();

        // Recent suspicious auth events
        $recentAuthEvents = $project->records()
            ->ofType('auth-event')
            ->forPeriod($period, $from, $to)
            ->whereRaw("{$status} = 'failed'")
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn ($r) => [
                'user' => $r->payload['user'] ?? $r->payload['email'] ?? 'Anonymous',
                'ip' => $r->payload['ip'] ?? 'Unknown',
                'type' => $r->payload['event_type'] ?? 'Login Failure',
                'location' => $r->payload['location'] ?? 'Unknown',
                'time' => $r->created_at->diffForHumans(),
            ]);

        return [
            'threats' => $project->issues()
                ->where('type', 'security')
                ->where('project_id', $project->id)
                ->select([
                    'issue_number',
                    'hash',
                    'title',
                    'message',
                    'occurrences_count',
                    'last_seen_at',
                ])
                ->orderBy('last_seen_at', 'desc')
                ->paginate(20)->withQueryString(),
            'overview' => [
                'unique_ips' => (int) ($overview->unique_ips ?? 0),
                'total_scanned' => (int) ($overview->total_requests ?? 0),
                'failed_logins' => $failedLogins,
                'recent_auth_events' => $recentAuthEvents,
            ],
        ];
    }

    /** Compare adjacent windows through the same rollup provider as the page. */
    public function chartContext(Project $project, string $page, string $period, ?string $from, ?string $to, ?object $prior = null, ?int $priorExceptions = null): array
    {
        $type = match ($page) {
            'dashboard', 'projects/users', 'projects/requests' => 'request',
            'projects/commands' => 'command',
            'projects/scheduled-tasks' => 'scheduled-task',
            'projects/jobs' => 'job-attempt',
            'projects/queries' => 'query',
            'projects/exceptions' => 'exception',
            'projects/cache' => 'cache-event',
            'projects/outgoing-requests' => 'outgoing-request',
            'projects/uptime' => 'uptime',
            default => null,
        };
        if (! $type || ! in_array($period, ['1h', '24h', '7d', '14d', '30d', 'custom'], true)) {
            return [];
        }
        if ($period === 'custom') {
            $start = Carbon::parse($from)->startOfDay();
            $end = Carbon::parse($to)->startOfDay()->addDay();
        } else {
            $end = now()->startOfMinute();
            if ($type !== 'uptime') {
                $end = $end->addMinute();
            }
            $start = $end->copy()->subMinutes(['1h' => 60, '24h' => 1440, '7d' => 10080, '14d' => 20160, '30d' => 43200][$period]);
        }
        $before = $start->copy()->subSeconds($end->timestamp - $start->timestamp);
        $until = $start->copy()->subSecond();
        $releases = Releases::markers($project, $start, $period === 'custom' ? $end->copy()->subSecond() : now());
        $previous = [];
        if ($type === 'uptime') {
            if ($project->hasUptimeMonitoring()) {
                $previous['response_time'] = $this->previousUptime($project, $before->timestamp, $until->timestamp);
            }
        } else {
            $row = $prior ?? $this->comparisonTotals($project, $type, $before->toDateTimeString(), $until->toDateTimeString());
            if ($row->total > 0) {
                $previous = ['total' => (int) $row->total,
                    'avg_duration' => $row->count_duration ? $this->avgDuration($row) / 1000 : null,
                    'hit_rate' => 100 * $row->hits / $row->total];
                if (in_array($page, ['dashboard', 'projects/users'], true)) {
                    $previous['active_users'] = $this->distinctUsers($project, $type, 'custom', $before->toDateTimeString(), $until->toDateTimeString());
                }
            }
        }

        if ($page === 'dashboard') {
            $previous['exceptions'] = $priorExceptions ?? $this->rollupCount($project, 'exception', 'custom', $before->toDateTimeString(), $until->toDateTimeString());
        } elseif ($type === 'exception') {
            $previous['exceptions'] = $previous['total'] ?? null;
        }

        return ['releases' => $releases, 'previous' => $previous,
            'baseline' => $before->format('Y-m-d H:i').' – '.$until->format('Y-m-d H:i')];
    }

    // Chart comparisons do not consume the latency histogram or route metadata.
    protected function comparisonTotals(Project $project, string $type, string $from, string $to): object
    {
        return DB::table('record_rollups')->where('project_id', $project->id)
            ->where('type', $type)->whereBetween('bucket', [$from, $to])
            ->selectRaw('COALESCE(SUM('.$this->col('count').'), 0) AS total,
                SUM(sum_duration) AS sum_duration, SUM(count_duration) AS count_duration, SUM(hits) AS hits')
            ->first();
    }

    protected function previousUptime(Project $project, int $since, int $until): ?float
    {
        return $project->uptimeChecks()->whereBetween('checked_at', [Carbon::createFromTimestamp($since), Carbon::createFromTimestamp($until)])->avg('response_time');
    }

    /**
     * Time series aggregation for dashboards
     */
    protected function getDetailedTimeSeries(Project $project, string $type, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        $period = $period ?: '1h';

        $groupsByMinute = ! in_array($period, ['7d', '14d', '30d', 'custom'], true);
        $bucket = $groupsByMinute ? $this->col('bucket') : $this->timeBucketSql($period, 'bucket');

        $sum = fn (string $column, string $alias) => DB::raw('SUM('.$this->col($column).') as '.$alias);

        $results = RecordRollup::query()
            ->where('project_id', $project->id)
            ->where('type', $type)
            ->forPeriod($period, $from, $to)
            ->select([
                DB::raw("{$bucket} as minute"),
                $sum('count_duration', 'duration_count'),
                $sum('sum_duration', 'duration_sum'),
                $sum('count', 'total'),
                $sum('ok_count', 'ok'),
                $sum('client_error_count', 'client_error'),
                $sum('server_error_count', 'server_error'),
                $sum('hits', 'hits'),
                $sum('misses', 'misses'),
                $sum('writes', 'writes'),
                $sum('authed_count', 'authed'),
                DB::raw('SUM('.$this->col('sum_duration').') / NULLIF(SUM('.$this->col('count_duration').'), 0) as avg_duration'),
            ])
            ->groupBy('minute')
            ->toBase()->get();

        $userBucket = $groupsByMinute ? $this->col('bucket') : $bucket;

        // PostgreSQL request buckets are stored per minute. Count each user
        // once per chart hour even if they were present in many minutes.
        $minuteUsers = $type === 'request' && $this->isPgsql();
        if ($minuteUsers && $groupsByMinute) {
            $userBucket = "date_trunc('hour', bucket)";
        }
        $activeUsers = RecordUserBucket::query()
            // The unique key covers the full hourly count without reading user payloads.
            ->when(DB::connection()->getDriverName() === 'mysql', fn ($query) => $query->forceIndex('record_user_buckets_unique'))
            ->where('project_id', $project->id)
            ->where('type', $type)
            ->when($minuteUsers && $period !== 'custom',
                fn ($q) => $q->where('bucket', '>=', Record::monitoringStart($period)),
                fn ($q) => $q->forPeriod($period, $from, $to))
            ->select([
                DB::raw("{$userBucket} as slot"),
                // One row per project, type, hour and user. Longer slots can repeat users.
                DB::raw($groupsByMinute && ! $minuteUsers ? 'COUNT(*) as active_users' : 'COUNT(DISTINCT '.$this->col('user_key').') as active_users'),
            ])
            ->groupBy('slot')
            ->toBase()->get()
            ->mapWithKeys(fn ($row) => [
                $groupsByMinute ? substr($row->slot, 0, 13) : $row->slot => (int) $row->active_users,
            ]);

        $results = $results->mapWithKeys(function ($row) use ($activeUsers, $groupsByMinute) {
            $key = $this->seriesKey($row->minute, $groupsByMinute);
            $userSlot = $groupsByMinute ? substr($row->minute, 0, 13) : $row->minute;
            $authed = (int) $row->authed;

            return [$key => [
                'duration_count' => (int) $row->duration_count,
                'duration_sum' => (float) $row->duration_sum,
                'minute' => $key,
                'total' => (int) $row->total,
                'ok' => (int) $row->ok,
                'client_error' => (int) $row->client_error,
                'server_error' => (int) $row->server_error,
                'avg_duration' => round((float) $row->avg_duration, 2),
                'hits' => (int) $row->hits,
                'misses' => (int) $row->misses,
                'writes' => (int) $row->writes,
                'active_users' => $activeUsers[$userSlot] ?? 0,
                'total_requests' => (int) $row->total,
                'authed' => $authed,
                'guest' => max((int) $row->total - $authed, 0),
            ]];
        });

        return $this->fillTimeSeriesGaps($results, $period, $from, $to);
    }

    /**
     * The chart key a grouped row belongs to.
     */
    private function seriesKey(string $value, bool $groupedByMinute): string
    {
        // Minute buckets are stored as SQL timestamps (YYYY-MM-DD HH:MM:SS).
        return $groupedByMinute ? substr($value, 11, 5) : $value;
    }

    /**
     * Fill missing time slots with zeroed data.
     */
    protected function fillTimeSeriesGaps($results, string $period, ?string $from = null, ?string $to = null): array
    {
        $data = [];
        $now = now();

        if ($period === 'custom') {
            $start = Carbon::parse($from)->startOfHour();
            $end = Carbon::parse($to)->startOfHour();
            if ($to && strlen($to) === 10) {
                $end->setHour(23);
            }
            abort_if($start->gt($end) || $start->diffInHours($end) >= 366 * 24, 422);
        }

        $iterations = match ($period) {
            'custom' => (int) $start->diffInHours($end) + 1,
            '1h' => 60,
            '24h' => 1440,
            // A rolling week can span two partial days and six whole ones.
            '7d', '14d', '30d' => (int) Record::monitoringStart($period)->startOfDay()->diffInDays($now->copy()->startOfDay()) + 1,
            default => 60,
        };

        $unit = match ($period) {
            'custom' => 'hour',
            '7d', '14d', '30d' => 'day',
            default => 'minute',
        };

        $dateFormat = match ($period) {
            'custom' => 'Y-m-d H:00',
            '7d', '14d', '30d' => 'm-d',
            '24h' => 'H:i',
            default => 'H:i',
        };

        $step = new \DateInterval($unit === 'day' ? 'P1D' : ($unit === 'hour' ? 'PT1H' : 'PT1M'));
        $time = ($start ?? $now->copy()->sub($unit, $iterations - 1))->toDateTimeImmutable();
        for ($i = 0; $i < $iterations; $i++, $time = $time->add($step)) {
            $key = $time->format($dateFormat);

            if ($results->has($key)) {
                $data[] = $results->get($key);
            } else {
                $data[] = [
                    'minute' => $key,
                    'total' => 0,
                    'ok' => 0,
                    'client_error' => 0,
                    'server_error' => 0,
                    'avg_duration' => 0,
                    'hits' => 0,
                    'misses' => 0,
                    'writes' => 0,
                    'active_users' => 0,
                    'total_requests' => 0,
                    'authed' => 0,
                    'guest' => 0,
                ];
            }
            $data[$i]['at'] = $time->setTime(
                $unit === 'day' ? 0 : (int) $time->format('H'),
                $unit === 'minute' ? (int) $time->format('i') : 0,
            )->getTimestamp();
            $data[$i]['end'] = $data[$i]['at'] + match ($unit) {
                'day' => 86400, 'hour' => 3600, default => 60
            };
        }

        return $data;
    }

    private function enrichUserPaginator(Project $project, LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $this->enrichUserRows($project, $paginator->getCollection());

        return $paginator;
    }

    private function enrichUserRows(Project $project, iterable $rows): void
    {
        $ids = collect($rows)
            ->map(fn ($row) => (string) ($row->user_id ?? $row->user_identifier ?? $row->user_name ?? ''))
            ->filter(fn (string $id) => $id !== '' && $id !== 'Anonymous')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $details = $this->userDetailsByIds($project, $ids->all());

        foreach ($rows as $row) {
            $id = (string) ($row->user_id ?? $row->user_identifier ?? $row->user_name ?? '');
            $detail = $details[$id] ?? null;

            if (! $detail) {
                continue;
            }

            if (($row->user_name ?? $row->user_identifier ?? '') === $id && $detail['name'] !== '') {
                $row->user_name = $detail['name'];
                $row->user_identifier = $detail['name'];
            }

            if (($row->user_email ?? '') === '' && $detail['email'] !== '') {
                $row->user_email = $detail['email'];
            }
        }
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<string, array{name: string, email: string}>
     */
    private function userDetailsByIds(Project $project, array $ids): array
    {
        $ids = collect($ids)
            ->map(fn (int|string $id): string => (string) $id)
            ->filter(fn (string $id): bool => $id !== '' && $id !== 'Anonymous')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $details = [];

        $userId = $this->jsonText('id');
        $ranked = $project->records()
            ->ofType('user')
            ->whereIn(DB::raw($userId), $ids->all())
            ->select('id')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY {$userId} ORDER BY created_at DESC, id DESC) AS profile_rank");

        Record::query()
            ->whereIn('id', DB::query()->fromSub($ranked->toBase(), 'profiles')
                ->select('id')->where('profile_rank', 1))
            ->get(['payload'])
            ->each(function ($record) use (&$details): void {
                $payload = $record->payload;
                $id = (string) ($payload['id'] ?? '');

                if ($id === '' || isset($details[$id])) {
                    return;
                }

                $username = (string) ($payload['username'] ?? '');

                $details[$id] = [
                    'name' => (string) ($payload['name'] ?? ''),
                    'email' => filter_var($payload['email'] ?? $username, FILTER_VALIDATE_EMAIL) ? (string) ($payload['email'] ?? $username) : '',
                ];
            });

        return $details;
    }

    public function getUptimeStats(Project $project, ?string $period = null, ?string $from = null, ?string $to = null): array
    {
        if (! $project->hasUptimeMonitoring()) {
            return [
                'checks' => new LengthAwarePaginator([], 0, 50),
                'uptime_stats' => [
                    'uptime_percentage' => 0,
                    'avg_response_time' => 0,
                    'last_check' => null,
                    'total_checks' => 0,
                ],
            ];
        }

        $query = $project->uptimeChecks()
            ->orderBy('checked_at', 'desc');

        if ($period === 'custom' && $from && $to) {
            $query->whereBetween('checked_at', [$from, strlen($to) === 10 ? $to.' 23:59:59.999999' : $to]);
        } elseif ($period && $period !== 'all') {
            $query->where('checked_at', '>=', Record::periodStartsAt($period));
        }

        $checks = (clone $query)->paginate(50)->withQueryString();
        $totalChecks = $checks->total();
        $upChecks = (clone $query)->where('status', 'up')->count();

        $stats = [
            'uptime_percentage' => $totalChecks > 0 ? round(($upChecks / $totalChecks) * 100, 2) : 100,
            'avg_response_time' => round((clone $query)->avg('response_time') ?? 0, 2),
            'last_check' => (clone $query)->first(),
            'total_checks' => $totalChecks,
        ];

        return [
            'checks' => $checks,
            'uptime_stats' => $stats,
        ];
    }

    public function getSecurityHistoryByHash(Project $project, string $hash, ?string $period = '24h', ?string $from = null, ?string $to = null): array
    {
        $issue = $project->issues()
            ->where('hash', $hash)
            ->firstOrFail();

        $records = $project->records()
            ->where(function ($q) use ($hash, $issue) {
                $q->where('issue_id', $issue->id)
                    ->orWhere(function ($sq) use ($hash) {
                        $sq->where('type', 'request')
                            ->where(function ($ssq) use ($hash) {
                                $ssq->whereJsonContains('payload->_security_threats', [['hash' => $hash]])
                                    ->orWhereJsonContains('payload->_security_changes', [['hash' => $hash]]);
                            });
                    });
            })
            ->forPeriod($period, $from, $to)
            ->orderBy('created_at', 'desc')
            ->paginate(50)
            ->withQueryString();

        return [
            'hash' => $hash,
            'meta' => [
                'title' => $issue->title,
                'message' => $issue->message,
                'occurrences' => $issue->occurrences_count,
                'last_seen_at' => $issue->last_seen_at,
            ],
            'records' => $records,
            'period' => $period,
        ];
    }

    private function isPgsql(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    private function jsonPathSegments(string $path): array
    {
        return explode('.', $path);
    }

    private function quoteLiteral(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function jsonValue(string $path): string
    {
        if ($this->isPgsql()) {
            $segments = array_map([$this, 'quoteLiteral'], $this->jsonPathSegments($path));

            return 'payload #> ARRAY['.implode(', ', $segments).']';
        }

        return "JSON_EXTRACT(payload, '$.".$path."')";
    }

    private function jsonText(string $path): string
    {
        if ($this->isPgsql()) {
            $segments = array_map([$this, 'quoteLiteral'], $this->jsonPathSegments($path));

            return 'payload #>> ARRAY['.implode(', ', $segments).']';
        }

        return "JSON_UNQUOTE(JSON_EXTRACT(payload, '$.".$path."'))";
    }

    private function jsonNumeric(string $path): string
    {
        $text = $this->jsonText($path);

        if ($this->isPgsql()) {
            $trimmed = "NULLIF(BTRIM({$text}), '')";

            return "CASE WHEN {$trimmed} ~ '^[+-]?([0-9]+([.][0-9]+)?|[.][0-9]+)$' THEN ({$trimmed})::numeric ELSE NULL END";
        }

        return "CAST(NULLIF({$text}, '') AS DECIMAL(20,6))";
    }

    private function jsonDistinct(string $path): string
    {
        if ($this->isPgsql()) {
            return '('.$this->jsonValue($path).')::text';
        }

        return 'CAST('.$this->jsonValue($path).' AS CHAR)';
    }

    private function timeBucketSql(string $period, string $column = 'created_at'): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return $period === 'custom' ? "strftime('%Y-%m-%d %H:00', {$column})" : "strftime('%m-%d', {$column})";
        }

        if ($this->isPgsql()) {
            return match ($period) {
                '7d', '14d', '30d' => "to_char({$column}, 'MM-DD')",
                'custom' => "to_char(date_trunc('hour', {$column}), 'YYYY-MM-DD HH24:00')",
                default => "to_char({$column}, 'HH24:MI')",
            };
        }

        return match ($period) {
            '7d', '14d', '30d' => "DATE_FORMAT({$column}, '%m-%d')",
            'custom' => "DATE_FORMAT({$column}, '%Y-%m-%d %H:00')",
            default => "DATE_FORMAT({$column}, '%H:%i')",
        };
    }

    /**
     * Quote an identifier for the active driver.
     */
    private function col(string $name): string
    {
        return DB::connection()->getQueryGrammar()->wrap($name);
    }

    /**
     * Paginate raw records without asking the database to count them.
     *
     * @param  Builder<Record>|HasMany<Record, Project>  $query
     */
    protected function paginateWithKnownTotal($query, int $total, int $perPage = 50): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();

        $items = $total === 0
            ? collect()
            : $query->forPage($page, $perPage)->get();

        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'query' => request()->query(),
        ]);
    }

    /**
     * How many records of these types the rollups counted over the period.
     *
     * @param  string|list<string>  $types
     */
    protected function rollupCount(Project $project, string|array $types, ?string $period, ?string $from, ?string $to): int
    {
        return (int) RecordRollup::query()
            ->where('project_id', $project->id)
            ->whereIn('type', (array) $types)
            ->forPeriod($period, $from, $to)
            ->sum('count');
    }

    /**
     * Distinct groups of a type over the period, straight off the group rollups.
     */
    protected function distinctGroups(Project $project, string|array $types, ?string $period, ?string $from, ?string $to, string $column = 'group_key'): int
    {
        return RecordGroupRollup::query()
            ->where('project_id', $project->id)
            ->whereIn('type', (array) $types)
            ->forPeriod($period, $from, $to)
            ->distinct()
            ->count($column);
    }

    /**
     * Sum the pre-aggregated counters for the given record types over a period.
     *
     * @param  string|list<string>  $types
     */
    private function totalColumns(): array
    {
        $sum = fn (string $column, string $alias) => DB::raw('COALESCE(SUM('.$this->col($column).'), 0) as '.$alias);

        $columns = [
            $sum('count', 'total'),
            $sum('ok_count', 'ok'),
            $sum('client_error_count', 'client_error'),
            $sum('server_error_count', 'server_error'),
            $sum('neutral_count', 'neutral'),
            $sum('hits', 'hits'),
            $sum('misses', 'misses'),
            $sum('writes', 'writes'),
            $sum('authed_count', 'authed'),
            $sum('sum_duration', 'sum_duration'),
            $sum('count_duration', 'count_duration'),
            DB::raw('MAX('.$this->col('max_duration').') as max_duration'),
            DB::raw('MIN('.$this->col('min_duration').') as min_duration'),
        ];

        foreach (RollupWriter::latencyColumns() as $column) {
            $columns[] = $sum($column, $column);
        }

        return $columns;
    }

    protected function rollupTotals(Project $project, string|array $types, ?string $period = null, ?string $from = null, ?string $to = null): object
    {
        return RecordRollup::query()
            ->where('project_id', $project->id)
            ->whereIn('type', (array) $types)
            ->forPeriod($period, $from, $to)
            ->select($this->totalColumns())
            ->first();
    }

    protected function dashboardTotals(Project $project, ?string $period, ?string $from, ?string $to, bool $previous = false): array
    {
        $types = ['request', 'job-attempt', 'queued-job', 'exception'];
        if (! $previous) {
            $types[] = 'query';
        }
        $group = "CASE WHEN type IN ('job-attempt', 'queued-job') THEN 'jobs' ELSE type END";
        $rows = RecordRollup::query()->where('project_id', $project->id)
            ->whereIn('type', $types)->forPeriod($period, $from, $to)
            ->select($this->totalColumns())->selectRaw("$group AS ".$this->col('signal'))
            ->groupByRaw($group)->toBase()->get();

        return $this->dashboardSignals($rows);
    }

    protected function dashboardSignals(Collection $rows): array
    {
        $empty = (object) (array_fill_keys(['total', 'ok', 'client_error', 'server_error', 'neutral',
            'authed', 'sum_duration', 'count_duration'], 0) + ['min_duration' => null, 'max_duration' => null]);

        return $rows->keyBy('signal')->all() + array_fill_keys(['request', 'jobs', 'query', 'exception'], $empty);
    }

    /**
     * The mean duration. Averages are not additive, so they are recomputed from
     */
    protected function avgDuration(object $totals): float
    {
        $count = (int) ($totals->count_duration ?? 0);

        return $count > 0 ? ((float) $totals->sum_duration) / $count : 0.0;
    }

    /** Sort before pagination using the same non-cumulative bins as the labels. */
    protected function percentileOrder(float $percentile = 0.95): string
    {
        $count = 'SUM(count_duration)';
        $case = "CASE WHEN $count = 0 THEN 0";
        $bins = [];
        foreach (RollupWriter::LATENCY_BOUNDARIES as $boundary) {
            $bins[] = "SUM(lat_le_$boundary)";
            $case .= ' WHEN ('.implode(' + ', $bins).") >= $percentile * $count THEN $boundary";
        }

        return $case.' ELSE MAX(max_duration) END';
    }

    /**
     * An approximate 95th percentile, read off the latency histogram.
     */
    protected function p95Duration(object $totals, float $percentile = 0.95): float
    {
        $samples = (int) ($totals->count_duration ?? 0);

        if ($samples === 0) {
            return 0.0;
        }

        $target = $percentile * $samples;
        $cumulative = 0;

        foreach (RollupWriter::LATENCY_BOUNDARIES as $boundary) {
            $cumulative += (int) ($totals->{'lat_le_'.$boundary} ?? 0);

            if ($cumulative >= $target) {
                return (float) $boundary;
            }
        }

        return (float) ($totals->max_duration ?? 0);
    }

    /**
     * The grouped list behind a type's top-N page, read from the group rollups.
     *
     * @param  string|list<string>  $types
     * @param  array<string, string>  $extraColumns  alias => SQL aggregate
     * @param  array<string, string>  $sortMap  request sort key => SQL alias
     */
    protected function groupList(
        Project $project,
        string|array $types,
        ?string $period,
        ?string $from,
        ?string $to,
        array $extraColumns = [],
        string $sort = 'total',
        string $direction = 'desc',
        array $sortMap = [],
    ): LengthAwarePaginator {
        $sum = fn (string $column, string $alias) => DB::raw('SUM('.$this->col($column).') as '.$alias);

        $columns = [
            DB::raw($this->col('group_key').' as hash'),
            DB::raw('MAX('.$this->col('label').') as label'),
            DB::raw('MAX('.$this->col('sublabel').') as sublabel'),
            $sum('count', 'total'),
            $sum('ok_count', 'ok_count'),
            $sum('client_error_count', 'client_error_count'),
            $sum('server_error_count', 'server_error_count'),
            $sum('neutral_count', 'neutral_count'),
            $sum('hits', 'hits'),
            $sum('misses', 'misses'),
            $sum('writes', 'writes'),
            $sum('deletes', 'deletes'),
            $sum('sum_duration', 'sum_duration'),
            $sum('count_duration', 'count_duration'),
            DB::raw('MAX('.$this->col('max_duration').') as max_duration'),
            DB::raw('MIN('.$this->col('min_duration').') as min_duration'),
            DB::raw('MAX('.$this->col('last_seen_at').') as last_seen'),
            DB::raw('SUM('.$this->col('sum_duration').') / NULLIF(SUM('.$this->col('count_duration').'), 0) as avg_duration'),
        ];

        foreach (RollupWriter::latencyColumns() as $column) {
            $columns[] = $sum($column, $column);
        }

        foreach ($extraColumns as $alias => $expression) {
            $columns[] = DB::raw($expression.' as '.$alias);
        }

        $orderBy = $sortMap[$sort] ?? $sort;

        $groups = RecordGroupRollup::query()
            ->where('project_id', $project->id)
            ->whereIn('type', (array) $types)
            ->when($types === 'request' && $this->isPgsql() && $period !== 'custom',
                fn ($q) => $q->where('bucket', '>=', Record::monitoringStart($period)),
                fn ($q) => $q->forPeriod($period, $from, $to))
            ->select($columns)
            ->groupBy('group_key')
            ->when($orderBy === 'p95_duration',
                fn ($q) => $q->orderByRaw($this->percentileOrder().' '.($direction === 'asc' ? 'asc' : 'desc')),
                fn ($q) => $q->orderBy($orderBy, $direction))
            ->orderBy('group_key');

        $page = Paginator::resolveCurrentPage();
        $items = $groups->addSelect(DB::raw('COUNT(*) OVER () AS group_total'))->forPage($page, 20)->get();
        $total = $items->isEmpty()
            ? ($page === 1 ? 0 : $this->distinctGroups($project, $types, $period, $from, $to))
            : (int) $items->first()->group_total;

        return (new LengthAwarePaginator($items, $total, 20, $page, [
            'path' => Paginator::resolveCurrentPath(), 'query' => request()->query(),
        ]))
            ->through(function ($row) {
                unset($row->group_total);
                $row->p95_duration = $this->p95Duration($row);
                $row->avg_duration = round((float) $row->avg_duration, 2);

                return $row;
            });
    }

    /**
     * The five users producing the most records of a type over a period.
     *
     * @return Collection<int, object>
     */
    protected function topUsers(Project $project, string $type, string $countAlias, ?string $period = null, ?string $from = null, ?string $to = null)
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $users = RecordUserBucket::query()
            ->where('project_id', $project->id)
            ->where('type', $type)
            ->when($type === 'request' && $this->isPgsql() && $period !== 'custom',
                fn ($q) => $q->where('bucket', '>=', Record::monitoringStart($period)),
                fn ($q) => $q->forPeriod($period, $from, $to))
            ->select([
                DB::raw($this->col('user_key').' as user_id'),
                DB::raw($this->col('user_key').' as user_identifier'),
                DB::raw("'' as user_email"),
                DB::raw('SUM('.$this->col('count').') as '.$countAlias),
                DB::raw('MAX('.$this->col('bucket').') as last_seen'),
            ])
            ->groupBy('user_key');

        if ($mysql) {
            // Group first so MySQL can stream the aggregation before ranking the smaller result.
            $users = RecordUserBucket::query()->fromSub($users->toBase(), 'totals')->select('totals.*');
        }

        return $users
            ->selectRaw('COUNT(*) OVER () as distinct_total')
            ->orderByDesc($countAlias)
            ->when($mysql, fn ($query) => $query->orderByRaw('CAST(user_id AS BINARY)'), fn ($query) => $query->orderBy('user_key'))
            ->limit(5)
            ->get();
    }

    /**
     * Distinct users seen for a type over a period.
     */
    protected function distinctUsers(Project $project, string|array|null $types = null, ?string $period = null, ?string $from = null, ?string $to = null): int
    {
        return RecordUserBucket::query()
            ->where('project_id', $project->id)
            ->when($types !== null, fn ($query) => $query->whereIn('type', (array) $types))
            ->forPeriod($period, $from, $to)
            ->distinct()
            ->count('user_key');
    }
}
