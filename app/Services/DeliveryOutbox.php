<?php

namespace App\Services;

use App\Events\ProjectDataIngested;
use App\Models\Integration;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class DeliveryOutbox
{
    // A gate is committed or rolled back with the alert it protects.
    public static function gate(int $ruleId, string $key, ?int $seconds): bool
    {
        $data = ['gate' => $key, 'rule_id' => $ruleId, 'until_at' => $seconds === null ? null : now()->addSeconds($seconds)];

        return DB::table('alert_gates')->insertOrIgnore($data) === 1 ||
            DB::table('alert_gates')->where('gate', $key)->where('until_at', '<=', now())->update(['until_at' => $data['until_at']]) === 1;
    }

    public static function stage(int $projectId, ?int $integrationId = null, array $body = [], ?IntegrationService $service = null): void
    {
        $id = DB::table('delivery_outbox')->insertGetId([
            'project_id' => $projectId, 'integration_id' => $integrationId,
            'body' => json_encode($body, JSON_THROW_ON_ERROR), 'created_at' => now(), 'available_at' => now(),
        ]);
        DB::afterCommit(fn () => self::deliver($id, $service));
    }

    public static function recover(): void
    {
        foreach (DB::table('delivery_outbox')->where('available_at', '<=', now())->orderBy('available_at')->limit(100)->pluck('id') as $id) {
            self::deliver($id);
        }
    }

    private static function deliver(int $id, ?IntegrationService $service = null): void
    {
        $lease = (string) Str::uuid();
        $query = fn () => DB::table('delivery_outbox')->where('id', $id);
        try {
            if (! $query()->where('available_at', '<=', now())->update(['lease' => $lease, 'available_at' => now()->addMinutes(2)])) {
                return;
            }
            $row = $query()->where('lease', $lease)->first();
            if (! $row) {
                return;
            }
            $ok = true;
            if ($row->integration_id === null) {
                if ($project = Project::find($row->project_id)) {
                    ProjectDataIngested::dispatch($project);
                }
            } else {
                $target = Integration::where('project_id', $row->project_id)->where('is_enabled', true)->find($row->integration_id);
                if ($target) {
                    ($service ?? app(IntegrationService::class))->send($target, ...json_decode($row->body, true, 512, JSON_THROW_ON_ERROR));
                    $ok = $target->status !== 'failing';
                }
            }
            if ($ok) {
                $query()->where('lease', $lease)->delete();

                return;
            }
        } catch (Throwable $failure) {
            Log::warning('Delivery deferred.', ['delivery_id' => $id, 'cause' => $failure::class]);
        }
        if (isset($row)) {
            $attempt = $row->attempts + 1;
            $query()->where('lease', $lease)->update(['attempts' => $attempt, 'lease' => null,
                'available_at' => $attempt >= 5 ? null : now()->addSeconds(15 * 2 ** $attempt)]);
        }
    }
}
