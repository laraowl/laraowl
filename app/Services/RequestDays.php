<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RequestDays
{
    public static function invalidate(int $project, ?array $dates = null): void
    {
        DB::table('request_days')->where('project_id', $project)
            ->when($dates !== null, fn ($q) => $q->whereIn('day', $dates))
            ->whereNotNull('revision')->update(['revision' => null, 'payload' => null]);
    }

    // Replace whole affected days, never increment counters on a replay.
    public static function refresh(Project $project, string $scope, callable $source): int
    {
        $query = DB::table('request_days')->where('project_id', $project->id);
        $start = now()->startOfDay()->subDays(30);
        $rows = (clone $query)->whereNotNull('payload')->get(['day', 'scope', 'revision'])->keyBy('day');
        $dates = [];
        $token = (string) Str::uuid();
        for ($offset = 0; $offset <= 30; $offset++) {
            $day = $start->copy()->addDays($offset);
            $key = $day->toDateString();
            $row = $rows->get($key);
            if (! $row || ! $row->revision || $row->scope !== $scope) {
                $dates[] = ['project_id' => $project->id, 'day' => $key, 'scope' => $scope, 'revision' => $token, 'payload' => null];
            }
        }
        if (! $dates) {
            return 0;
        }
        // A concurrent writer clears our token. A crashed builder is retried.
        (clone $query)->upsert($dates, ['project_id', 'day'], ['scope', 'revision', 'payload']);
        $written = 0;
        try {
            $keys = array_column($dates, 'day');
            $data = $source($keys[0].' 00:00:00', end($keys).' 23:59:59', $keys);
            if ($data === null) {
                return 0;
            }
            foreach ($keys as $key) {
                $value = $data[$key] ?? [];
                $json = json_encode(self::compact($value), JSON_THROW_ON_ERROR);
                if (strlen($json) > 262144) {
                    continue;
                }
                $written += (clone $query)->where('day', $key)->where('revision', $token)
                    ->update(['payload' => Crypt::encryptString(base64_encode(gzcompress($json, 1)))]);
            }
        } finally {
            (clone $query)->where('revision', $token)->whereNull('payload')->update(['revision' => null]);
        }

        return $written;
    }

    public static function read(Project $project, string $scope, string $period, callable $source): ?array
    {
        $start = Record::monitoringStart($period);
        $end = now();
        $days = DB::table('request_days')->where('project_id', $project->id)->where('scope', $scope)
            ->whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->orderBy('day')->get(['day', 'payload']);
        $expected = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        if ($days->count() !== $expected || $days->whereNull('payload')->count() > 2) {
            return null;
        }
        // Read both edges in one snapshot, including any invalidated interior day.
        $missing = $days->filter(fn ($row) => ! $row->payload
            || ($row->day === $start->toDateString() && ! $start->isStartOfDay()))
            ->pluck('day')->all();
        $data = [];
        if ($missing) {
            $data = $source(max($start->toDateTimeString(), $missing[0].' 00:00:00'),
                min($end->toDateTimeString(), end($missing).' 23:59:59'), $missing);
            if ($data === null) {
                return null;
            }
        }
        $parts = [];
        $bytes = 0;
        foreach ($days as $row) {
            $date = $row->day;
            if (in_array($date, $missing, true)) {
                $day = $data[$date] ?? [];
            } else {
                try {
                    $json = gzuncompress(base64_decode(Crypt::decryptString($row->payload), true), 262144);
                    if (($bytes += strlen($json)) > 2097152) {
                        return null;
                    }
                    $day = self::expand(json_decode($json, true, 32, JSON_THROW_ON_ERROR));
                } catch (DecryptException|\JsonException) {
                    return null;
                }
            }
            $parts[substr($date, 5)] = $day;
        }

        return self::combine($parts);
    }

    // Only elide zero-valued additive counters. Keep labels, identity
    // sets, min/max and nullable fields intact, including a zero minimum.
    public static function compact(array $part): array
    {
        if (isset($part['hour'])) {
            $part['hour'] = self::compact($part['hour']);
        }
        $columns = RollupWriter::additiveColumns();
        foreach ($part['groups'] ?? [] as $i => $row) {
            foreach ($columns as $key) {
                if (in_array($row[$key] ?? null, [0, 0.0, '0'], true)) {
                    unset($part['groups'][$i][$key]);
                }
            }
        }

        return $part;
    }

    public static function expand(array $part): array
    {
        static $defaults;
        $defaults ??= array_fill_keys(RollupWriter::additiveColumns(), 0);
        foreach ($part['groups'] ?? [] as $i => $row) {
            $part['groups'][$i] = $row + $defaults;
        }

        return $part;
    }

    public static function combine(array $parts): array
    {
        $series = $groups = $users = [];
        foreach ($parts as $slot => $day) {
            if (isset($day['total'])) {
                $series[] = $day['total'] + ['slot' => $slot];
            }
            foreach ($day['groups'] ?? [] as $group) {
                $hash = $group['hash'];
                if (isset($group['users'])) {
                    $users[$hash] = ($users[$hash] ?? []) + array_fill_keys($group['users'], true);
                    unset($group['users']);
                    $group['affected'] = count($users[$hash]);
                }
                $groups[$hash] = self::merge($groups[$hash] ?? [], $group);
            }
        }

        return [$series, $groups];
    }

    public static function merge(array $previous, array $next): array
    {
        if (! $previous) {
            return $next;
        }
        if (isset($previous['stable_route']) || isset($next['stable_route'])) {
            $next['stable_route'] = in_array($previous['stable_route'] ?? null, [true, 1, '1'], true)
                && in_array($next['stable_route'] ?? null, [true, 1, '1'], true)
                && $previous['label'] === $next['label'] && $previous['sublabel'] === $next['sublabel'];
        }
        static $columns;
        $columns ??= RollupWriter::additiveColumns();
        foreach ($columns as $key) {
            $next[$key] += $previous[$key];
        }
        foreach (['max_duration', 'last_seen', 'label', 'sublabel'] as $key) {
            if (isset($previous[$key]) && (! isset($next[$key]) ||
                (in_array($key, ['label', 'sublabel'], true) ? strcmp($previous[$key], $next[$key]) > 0 : $previous[$key] > $next[$key]))) {
                $next[$key] = $previous[$key];
            }
        }
        if (isset($previous['min_duration'])) {
            $next['min_duration'] = min($previous['min_duration'], $next['min_duration'] ?? PHP_INT_MAX);
        }

        return $next;
    }
}
