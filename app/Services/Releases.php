<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

final class Releases
{
    public static function metadata(int $project, array $data): ?array
    {
        $label = static fn ($v, $max = 128) => is_string($v) && strlen($v) <= $max && preg_match('~\A[A-Za-z0-9_./+-]+\z~', $v) ? $v : null;
        $name = $label($data['deploy'] ?? null);
        if ($name === null) {
            return null;
        }
        $service = $label($data['service_name'] ?? null) ?? '';
        $environment = $label($data['environment'] ?? null, 64) ?? '';
        $branch = $label($data['branch'] ?? null);
        $repository = $label($data['repository'] ?? null);
        if (! preg_match('~\A[\w-]+/[\w-][\w.-]*\z~', (string) $repository)) {
            $repository = null;
        }
        $sha = $label($data['commit_sha'] ?? null, 64);
        $commit_sha = preg_match('/\A[a-f0-9]{7,64}\z/i', (string) $sha) ? strtolower($sha) : null;
        $scope = hash('sha256', json_encode([$project, $service, $environment]));
        $identity = hash('sha256', json_encode([$scope, $name, $commit_sha]));

        return compact('identity', 'scope', 'name', 'service', 'environment', 'branch', 'repository', 'commit_sha');
    }

    // Called inside the intake transaction, after replay and event ID filtering.
    public static function ingest(Project $project, array $records): void
    {
        $groups = [];
        foreach ($records as $r) {
            if (! in_array($r['t'] ?? null, ['exception', 'request', 'command', 'job-attempt'], true) || ! ($meta = self::metadata($project->id, $r))) {
                continue;
            }
            $id = $meta['identity'];
            $groups[$id] ??= ['meta' => $meta, 'requests' => 0, 'errors' => 0, 'times' => []];
            if ($r['t'] !== 'request') {
                continue;
            }
            $groups[$id]['requests']++;
            $status = $r['status_code'] ?? null;
            if (is_numeric($status) && $status >= 500 && $status < 600) {
                $groups[$id]['errors']++;
            }
            $us = $r['duration'] ?? null;
            if (is_numeric($r['duration_ns'] ?? null)) {
                $us = $r['duration_ns'] / 1000;
            }
            if (is_numeric($us) && $us >= 0 && $us <= 86400000000) {
                // Three significant digits bound storage even for long-lived releases.
                $bin = (int) round($us, min(0, 2 - (int) floor(log10(max(1, $us)))));
                $groups[$id]['times'][$bin] = ($groups[$id]['times'][$bin] ?? 0) + 1;
            }
        }
        if (! $groups) {
            return;
        }
        $now = now();
        $rows = [];
        foreach ($groups as $group) {
            $rows[] = $group['meta'] + ['project_id' => $project->id, 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('project_releases')->insertOrIgnore($rows);
        $locked = self::query($project)->whereIn('identity', array_keys($groups))->orderBy('id')->lockForUpdate()->get();
        foreach ($locked as $row) {
            $group = $groups[$row->identity];
            $times = json_decode($row->latencies ?? '[]', true);
            foreach ($group['times'] as $bin => $count) {
                $times[$bin] = ($times[$bin] ?? 0) + $count;
            }
            ksort($times, SORT_NUMERIC);
            $rank = ceil(array_sum($times) * 0.95);
            $p95 = null;
            foreach ($times as $bin => $count) {
                $rank -= $count;
                if ($rank <= 0) {
                    $p95 = $bin / 1000;
                    break;
                }
            }
            $row->requests += $group['requests'];
            $row->errors += $group['errors'];
            $row->p95_ms = $p95;
            self::query($project)->where('id', $row->id)->update([
                'requests' => $row->requests, 'errors' => $row->errors, 'p95_ms' => $p95,
                'latencies' => json_encode($times, JSON_THROW_ON_ERROR), 'updated_at' => $now,
            ]);
            if ($group['requests'] && $row->requests >= 20) {
                self::alert($project, $row);
            }
        }
    }

    private static function query(Project $project)
    {
        return DB::table('project_releases')->where('project_id', $project->id);
    }

    private static function rate(object $row): ?float
    {
        return $row->requests ? 100 * $row->errors / $row->requests : null;
    }

    private static function compare(object $row, ?object $base): ?array
    {
        if (! $base || ! $base->requests || ! $row->requests) {
            return null;
        }
        $diff = self::rate($row) - self::rate($base);
        $change = $base->p95_ms > 0 && $row->p95_ms !== null ? 100 * ($row->p95_ms / $base->p95_ms - 1) : null;
        $ready = min($row->requests, $base->requests) >= 20;
        $signals = [];
        if ($ready && $diff >= 2 && $row->errors >= 3) {
            $signals[] = 'Error rate';
        }
        if ($ready && $change >= 30 && $row->p95_ms - $base->p95_ms >= 50) {
            $signals[] = 'P95 latency';
        }

        return ['base_id' => $base->identity, 'baseline' => $base->name, 'base_sha' => $base->commit_sha, 'previous_rate' => round(self::rate($base), 2),
            'previous_p95' => $base->p95_ms, 'previous_requests' => $base->requests, 'points' => round($diff, 2),
            'latency_change' => $change === null ? null : round($change, 1), 'ready' => $ready, 'signals' => $signals];
    }

    private static function alert(Project $project, object $row): void
    {
        $scope = self::query($project)->where('scope', $row->scope)->where('requests', '>', 0);
        if ((clone $scope)->where('id', '>', $row->id)->exists()) {
            return;
        }
        $base = $scope->where('id', '<', $row->id)->latest('id')->first();
        $comparison = self::compare($row, $base);
        if (empty($comparison['signals'])) {
            return;
        }
        $rules = $project->alertRules()->where('event_type', 'performance_anomaly')->where('is_enabled', true)
            ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])->get();
        foreach ($rules as $rule) {
            if (! AlertCenter::matches($rule->settings ?? [], $row->environment)) {
                continue;
            }
            $subject = 'release:'.$row->identity;
            if (! DeliveryOutbox::gate($rule->id, 'release-regression:'.$rule->id.':'.$row->identity, null)) {
                continue;
            }
            $url = route('insights', ['current_team' => $project->team, 'project' => $project, 'tab' => 'comparisons',
                'scope' => $row->scope, 'release' => $row->identity, 'base' => $base->identity]);
            app(AlertService::class)->dispatchAlert($rule, 'Release regression · '.$row->name,
                implode(' and ', $comparison['signals']).' increased compared with '.$base->name.'.', [
                    'Environment' => $row->environment, 'Service' => $row->service, 'Release' => $row->name, 'Previous' => $base->name,
                    '5xx rate' => round(self::rate($row), 2).'%', 'P95' => ($row->p95_ms ?? '—').' ms',
                    'Requests' => $row->requests], $url, subject: $subject);
        }
    }

    public static function report(Project $project, ?string $scope): array
    {
        $scopes = self::query($project)->select('scope', 'service', 'environment')->selectRaw('max(id) as recent')
            ->groupBy('scope', 'service', 'environment')->orderByDesc('recent')->limit(100)->get();
        $scope ??= $scopes->first()?->scope;
        $rows = self::query($project)->where('scope', $scope)->latest('id')->limit(51)->get();
        $issues = $project->issues()->whereIn('first_release', $rows->pluck('identity'))->select('first_release')
            ->selectRaw('count(*) as n')->groupBy('first_release')->pluck('n', 'first_release');
        $base = null;
        $items = [];
        foreach ($rows->reverse() as $row) {
            $rate = self::rate($row);
            $items[] = ['identity' => $row->identity, 'name' => $row->name, 'branch' => $row->branch, 'repository' => $row->repository,
                'commit_sha' => $row->commit_sha, 'first_seen' => $row->created_at, 'last_seen' => $row->updated_at,
                'requests' => $row->requests, 'errors' => $row->errors, 'rate' => $rate === null ? null : round($rate, 2),
                'p95' => $row->p95_ms, 'issues' => $issues[$row->identity] ?? 0,
                'comparison' => self::compare($row, $base)];
            if ($row->requests) {
                $base = $row;
            }
        }

        return ['scopes' => $scopes, 'scope' => $scope, 'items' => array_slice(array_reverse($items), 0, 50)];
    }

    public static function issue(Project $project, Issue $issue): array
    {
        $ids = array_filter($issue->only(['first_release', 'last_release', 'regressed_release', 'fixed_release']));
        $known = self::query($project)->whereIn('identity', $ids)->get(['identity', 'scope', 'name', 'commit_sha', 'repository', 'branch'])->keyBy('identity');
        $last = $known->get($issue->last_release);

        return ['history' => array_map(fn ($key) => $known->get($key), $ids),
            'options' => $last ? self::query($project)->where('scope',$last->scope)->latest('id')->limit(50)->get(['identity', 'name', 'commit_sha']) : []];
    }
}
