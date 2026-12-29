<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RequestReports
{
    // Only the first page of a fixed set of rolling reports can be materialized.
    public static function open(Project $project, string $scope, string $period, string $sort, string $direction): object
    {
        $id = hash('sha256', implode(':', ['v1', $scope, $project->team_id, $project->id, $period, $sort, $direction]));
        $query = DB::table('request_reports')->where('id', $id);
        $row = $query->first();
        if (! $row) {
            DB::table('request_reports')->insertOrIgnore([
                'id' => $id, 'project_id' => $project->id, 'period' => $period,
                'ordering' => $sort, 'direction' => $direction,
                'revision' => (string) Str::uuid(), 'requested_at' => now(),
            ]);
            $row = $query->firstOrFail();
        } elseif (! app()->bound('reports.warming') && $row->requested_at < now()->subMinute()->toDateTimeString()) {
            $query->update(['requested_at' => now()]);
        }

        return $row;
    }

    public static function changed(int $project): void
    {
        DB::table('request_reports')->where('project_id', $project)->update([
            'revision' => (string) Str::uuid(), 'built_at' => null, 'payload' => null,
        ]);
    }

    public static function snapshot(object $row, string $minute): ?array
    {
        if (! $row->payload || $row->built_at !== $minute) {
            return null;
        }
        try {
            return json_decode(Crypt::decryptString($row->payload), true, 64, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }
    }

    public static function materialize(object $row, string $minute, callable $build): array
    {
        $data = $build();
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($encoded) <= 131072 && now()->startOfMinute()->toDateTimeString() === $minute) {
            // Ingestion or purge may have committed while the report was being read.
            DB::table('request_reports')->where('id', $row->id)->where('revision', $row->revision)
                ->update(['payload' => Crypt::encryptString($encoded), 'built_at' => $minute]);
        }

        return $data;
    }

    public static function hourly(Project $project, string $scope, string $from, string $to, callable $build): array
    {
        // One replaceable slot per project. Never share a partial hour with a different window.
        $row = self::open($project, $scope, 'day', 'hourly', 'asc');
        $minute = now()->startOfMinute()->toDateTimeString();
        $window = [$from, $to];
        $data = self::snapshot($row, $minute);
        if ($data && $data['window'] === $window) {
            return $data['buckets'];
        }

        return self::materialize($row, $minute, fn () => ['window' => $window, 'buckets' => $build()])['buckets'];
    }

    public static function warm(): void
    {
        DB::table('request_reports')->where('requested_at', '<', now()->subMinutes(15))->delete();
        if ((int) config('laraowl.requests_cache_seconds', 5) <= 0) {
            return;
        }
        $rows = DB::table('request_reports')->where('requested_at', '>=', now()->subMinutes(5))
            ->where(fn ($q) => $q->whereNull('built_at')->orWhere('built_at', '<', now()->startOfMinute()))
            ->whereNotIn('ordering', ['dashboard', 'hourly'])->orderByDesc('requested_at')->limit(10)->get(['project_id', 'period', 'ordering', 'direction']);
        app()->instance('reports.warming', true);
        try {
            foreach ($rows as $row) {
                try {
                    if ($project = Project::find($row->project_id)) {
                        app(RecordService::class)->getRequestStats($project, $row->period, sort: $row->ordering, direction: $row->direction);
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } finally {
            app()->forgetInstance('reports.warming');
        }
    }
}
