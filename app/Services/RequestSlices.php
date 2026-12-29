<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RequestSlices
{
    public static function floor(string $stamp): string
    {
        return substr($stamp, 0, 15).'0:00';
    }

    private static function rows(int $id)
    {
        return DB::table('request_slices')->where('project_id', $id);
    }

    // A delayed event can have an acceptance time outside the original range.
    public static function dirty(int $id, array $ranges): void
    {
        ksort($ranges);
        foreach ($ranges as $slot => [$low, $high]) {
            self::rows($id)->where('bucket', $slot)->update([
                'payload' => null, 'revision' => null,
                'first_ms' => DB::raw('CASE WHEN first_ms IS NOT NULL THEN LEAST(first_ms, '.(int) $low.') END'),
                'last_ms' => DB::raw('CASE WHEN last_ms IS NOT NULL THEN GREATEST(last_ms, '.(int) $high.') END'),
            ]);
        }
    }

    public static function refresh(Project $project, string $scope, callable $source): void
    {
        $scope = 'v3:'.$scope;
        $base = today();
        $days = [];
        foreach ([0, 1, 2, 7, 14, 30] as $offset) {
            $days[] = $base->copy()->subDays($offset)->toDateString();
        }
        $query = self::rows($project->id);
        (clone $query)->whereNotIn(DB::raw('bucket::date'), $days)->delete();
        $ready = (clone $query)->where('scope', $scope)->whereNotNull('payload')->pluck('bucket')->flip();
        foreach ($days as $day) {
            $slots = [];
            $token = (string) Str::uuid();
            for ($i = 0; $i < 144; $i++) {
                $slot = sprintf('%s %02d:%02d:00', $day, intdiv($i, 6), ($i % 6) * 10);
                if (! isset($ready[$slot])) {
                    $slots[$slot] = ['project_id' => $project->id, 'scope' => $scope, 'bucket' => $slot,
                        'revision' => $token, 'payload' => null, 'first_ms' => null, 'last_ms' => null];
                }
            }
            if (! $slots) {
                continue;
            }
            (clone $query)->upsert(array_values($slots), ['project_id', 'bucket'],
                ['scope', 'revision', 'payload', 'first_ms', 'last_ms']);
            $from = array_key_first($slots);
            $to = substr(array_key_last($slots), 0, 15).'9:59';
            $parts = $source($from, $to, [$day], null);
            if ($parts === null) {
                continue;
            }
            // Embed a complete hour only when all six slices share this revision.
            $hours = self::collapse(array_intersect_key($parts, $slots), true);
            DB::transaction(function () use ($query, $token, $slots, $parts, $hours) {
                foreach ($slots as $slot => $_) {
                    $part = $parts[$slot] ?? [];
                    $prefix = substr($slot, 0, 14);
                    if (str_ends_with($slot, ':00:00')) {
                        $hour = $hours[$prefix.'00'] ?? [];
                        $unique = [];
                        for ($m = 0; $m < 6; $m++) {
                            $unique += array_fill_keys($parts[$prefix.$m.'0:00']['users'] ?? [], true);
                        }
                        $hour['users'] = array_keys($unique);
                        $part['hour'] = $hour;
                    }
                    // A complete empty slot needs no source query even for a partial range.
                    // A writer invalidates the marker along with the payload.
                    if (! isset($part['total'])) {
                        $part['empty'] = true;
                    }
                    $part = RequestDays::compact($part);
                    $json = json_encode($part, JSON_THROW_ON_ERROR);
                    if (strlen($json) > 131072 && isset($part['hour'])) {
                        unset($part['hour']);
                        $json = json_encode($part, JSON_THROW_ON_ERROR);
                    }
                    if (strlen($json) > 131072) {
                        continue;
                    }
                    (clone $query)->where('bucket', $slot)->where('revision', $token)->update([
                        'revision' => str_ends_with($slot, ':00:00') && ! isset($part['hour']) ? (string) Str::uuid() : $token,
                        'payload' => Crypt::encryptString(base64_encode(gzcompress($json, 1))),
                        'first_ms' => $part['lo'] ?? null, 'last_ms' => $part['hi'] ?? null,
                    ]);
                }
            }, 3);
        }
    }

    public static function read(Project $project, string $scope, string $start, string $end, array $dates,
        callable $source, bool $hourly = false): ?array
    {
        // Pull a single encrypted payload for a complete hour. The other
        // five slots still participate in the revision check in this snapshot.
        $rows = self::rows($project->id)->where('scope', 'v3:'.$scope)
            ->whereBetween('bucket', [self::floor($start), self::floor($end)])
            ->whereIn(DB::raw('bucket::date'), $dates)
            ->selectRaw(<<<'SQL'
                bucket, revision, first_ms, last_ms,
                CASE WHEN extract(minute from bucket) <> 0
                     AND date_trunc('hour', bucket) >= ?::timestamp
                     AND date_trunc('hour', bucket) + interval '59 minutes 59 seconds' <= ?::timestamp
                     AND count(payload) OVER (PARTITION BY date_trunc('hour', bucket)) = 6 AND count(revision) OVER (PARTITION BY date_trunc('hour', bucket)) = 6
                     AND min(revision) OVER (PARTITION BY date_trunc('hour', bucket)) = max(revision) OVER (PARTITION BY date_trunc('hour', bucket))
                THEN 'skip' ELSE payload END AS payload
                SQL, [$start, $end])
            ->orderBy('bucket')->get()->keyBy('bucket');
        $pieces = $live = [];
        $bytes = 0;
        foreach ($dates as $day) {
            $from = max($start, $day.' 00:00:00');
            $to = min($end, $day.' 23:59:59');
            for ($i = 0; $i < 144; $i++) {
                $slot = sprintf('%s %02d:%02d:00', $day, intdiv($i, 6), ($i % 6) * 10);
                $last = substr($slot, 0, 15).'9:59';
                if ($last < $from || $slot > $to) {
                    continue;
                }
                $row = $rows->get($slot);
                if (! $row) {
                    return null;
                }
                if ($row->payload === 'skip') {
                    // A large hourly aggregate may have been omitted at build time.
                    return null;
                }
                if (! $row->payload) {
                    $live[$slot] = [max($slot, $from), min($last, $to), $row->first_ms, $row->last_ms];

                    continue;
                }
                try {
                    $raw = gzuncompress(base64_decode(Crypt::decryptString($row->payload), true), 131072);
                    if ($raw === false || ($bytes += strlen($raw)) > 4194304) {
                        return null;
                    }
                    $piece = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
                    if ($slot < $from || $last > $to) {
                        if (empty($piece['empty'])) {
                            $live[$slot] = [max($slot, $from), min($last, $to), $row->first_ms, $row->last_ms];
                        }

                        continue;
                    }
                    if (isset($piece['hour']) && self::wholeHour($rows, $slot, $to, $row->revision)) {
                        $pieces[$slot] = RequestDays::expand($piece['hour']);
                        $i += 5;
                    } else {
                        unset($piece['hour']);
                        $pieces[$slot] = RequestDays::expand($piece);
                    }
                } catch (DecryptException|\JsonException) {
                    return null;
                }
            }
        }
        if ($live) {
            if (count($live) > 6 || ($extra = $source($start, $end, $dates, $live)) === null) {
                return null;
            }
            $pieces += array_intersect_key($extra, $live);
        }

        return self::collapse($pieces, $hourly);
    }

    private static function wholeHour($rows, string $slot, string $end, ?string $revision): bool
    {
        $prefix = substr($slot, 0, 14);
        if (! $revision || $end < $prefix.'59:59') {
            return false;
        }
        for ($m = 1; $m < 6; $m++) {
            $row = $rows->get($prefix.$m.'0:00');
            if (! $row || ! $row->payload || $row->revision !== $revision) {
                return false;
            }
        }

        return true;
    }

    public static function collapse(array $pieces, bool $hourly): array
    {
        $result = $users = $affected = [];
        ksort($pieces);
        foreach ($pieces as $stamp => $piece) {
            if (! isset($piece['total'])) {
                continue;
            }
            $key = $hourly ? substr($stamp, 0, 13).':00' : substr($stamp, 0, 10);
            $users[$key] = ($users[$key] ?? []) + array_fill_keys($piece['users'], true);
            $result[$key]['total'] = RequestDays::merge($result[$key]['total'] ?? [], $piece['total']);
            $result[$key]['total']['active_users'] = count($users[$key]);
            foreach ($piece['groups'] ?? [] as $row) {
                $hash = $row['hash'];
                if (isset($row['users'])) {
                    $affected[$key][$hash] = ($affected[$key][$hash] ?? []) + array_fill_keys($row['users'], true);
                    $row['users'] = array_keys($affected[$key][$hash]);
                }
                $result[$key]['groups'][$hash] = RequestDays::merge($result[$key]['groups'][$hash] ?? [], $row);
            }
        }

        return $result;
    }
}
