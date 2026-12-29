<?php

namespace App\Services;

use App\Events\ProjectDataIngested;
use App\Models\AlertDelivery;
use App\Models\AlertGate;
use App\Models\DeliveryOutboxEntry;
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

        return AlertGate::query()->insertOrIgnore($data) === 1 ||
            AlertGate::query()->where('gate', $key)->where('until_at', '<=', now())->update(['until_at' => $data['until_at']]) === 1;
    }

    public static function stage(int $projectId, ?int $integrationId = null, array $body = [], ?IntegrationService $service = null, ?int $incident = null, ?string $channel = null): void
    {
        $data = ['project_id' => $projectId, 'created_at' => now(), 'available_at' => now()];
        $payload = json_encode($body, JSON_THROW_ON_ERROR);
        // Keep realtime data refreshes separate from user-facing alerts.
        $alert = $integrationId !== null;
        $id = $alert ? AlertDelivery::query()->insertGetId($data + [
            'integration_id' => $integrationId, 'incident_id' => $incident, 'transport' => 'integration',
            'channel' => mb_substr($channel ?? 'Integration', 0, 100), 'status' => 'queued', 'payload' => $payload,
        ]) : DeliveryOutboxEntry::query()->insertGetId($data + ['body' => $payload]);
        DB::afterCommit(fn () => self::deliver($id, $alert, $service));
    }

    public static function recover(): void
    {
        foreach ([false, true] as $alert) {
            foreach (self::pending($alert)->where('available_at', '<=', now())->orderBy('available_at')->limit(100)->pluck('id') as $id) {
                self::deliver($id, $alert);
            }
        }
    }

    private static function pending(bool $alert)
    {
        return $alert ? AlertDelivery::query()->integrations() : DeliveryOutboxEntry::query()->whereNull('integration_id');
    }

    private static function deliver(int $id, bool $alert, ?IntegrationService $service = null): void
    {
        $lease = (string) Str::uuid();
        $query = fn () => self::pending($alert)->where('id', $id);
        try {
            if (! $query()->where('available_at', '<=', now())->update(['lease' => $lease, 'available_at' => now()->addMinutes(2)])) {
                return;
            }
            $row = $query()->where('lease', $lease)->first();
            if (! $row) {
                return;
            }
            $ok = true;
            if (! $alert) {
                if ($project = Project::find($row->project_id)) {
                    RequestReports::changed($project->id);
                    ProjectDataIngested::dispatch($project);
                }
            } else {
                $target = Integration::where('project_id', $row->project_id)->where('is_enabled', true)->find($row->integration_id);
                // A member's saved choices supersede any matching legacy email destination.
                if ($target && $target->type === 'email' && app(MemberMail::class)
                    ->hasPreference($row->project_id, $target->data['email'] ?? '')) {
                    $target = null;
                }
                if ($target && AlertCenter::hold($row)) {
                    $target = null;
                }
                if ($target) {
                    ($service ?? app(IntegrationService::class))->send($target, ...json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR));
                    $ok = $target->status !== 'failing';
                }
            }
            if ($ok) {
                $owned = $query()->where('lease', $lease);
                if ($alert) {
                    $owned->update(['status' => $target ? 'sent' : 'skipped', 'sent_at' => $target ? now() : null,
                        'available_at' => null, 'payload' => null, 'lease' => null]);
                } else {
                    $owned->delete();
                }

                return;
            }
        } catch (Throwable $failure) {
            Log::warning('Delivery deferred.', ['delivery_id' => $id, 'cause' => $failure::class]);
        }
        if (isset($row)) {
            $attempt = $row->attempts + 1;
            $failure = $alert ? ['status' => $attempt >= 5 ? 'failed' : 'retry'] : [];
            $query()->where('lease', $lease)->update($failure + ['attempts' => $attempt, 'lease' => null,
                'available_at' => $attempt >= 5 ? null : now()->addSeconds(15 * 2 ** $attempt)]);
        }
    }
}
