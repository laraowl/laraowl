<?php

namespace App\Services;

use App\Models\AlertDelivery;
use App\Models\AlertIncident;
use App\Models\AlertRule;
use App\Models\AlertSchedule;
use App\Models\Project;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AlertCenter
{
    public static function settings(AlertRule $rule): array
    {
        $s = $rule->settings ?? [];
        if ($rule->event_type === 'new_exception' && $rule->name === 'Critical Exceptions') {
            $s['min_priority'] ??= 'critical';
        }
        if ($rule->event_type === 'error_spike') {
            $s['spike_threshold'] ??= $s['threshold'] ?? 50;
            $s['spike_window'] ??= $s['period'] ?? 5;
        }

        return $s;
    }

    public static function matches(array $s, ?string $environment, ?string $priority = null, int $users = 0): bool
    {
        if (! empty($s['environment']) && strcasecmp($s['environment'], $environment ?? '') !== 0) {
            return false;
        }
        $levels = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

        return $priority === null || ($users >= ($s['min_users'] ?? 0) &&
            ($levels[$priority] ?? 0) >= ($levels[$s['min_priority'] ?? 'low'] ?? 0));
    }

    public static function paused(int $project): ?string
    {
        $p = AlertSchedule::query()->where('project_id', $project)->first();
        if (! $p) {
            return null;
        }
        if ($p->maintenance_until && Carbon::parse($p->maintenance_until)->isFuture()) {
            return 'Maintenance';
        }
        if (! $p->quiet_from || ! $p->quiet_to) {
            return null;
        }
        $time = now($p->timezone)->format('H:i');
        $quiet = $p->quiet_from < $p->quiet_to ? $time >= $p->quiet_from && $time < $p->quiet_to
            : $time >= $p->quiet_from || $time < $p->quiet_to;

        return $quiet ? 'Quiet hours' : null;
    }

    public static function log(int $project, ?int $incident, string $channel, string $result): void
    {
        AlertDelivery::query()->insert(['project_id' => $project, 'incident_id' => $incident,
            'transport' => 'activity', 'channel' => mb_substr($channel, 0, 100), 'status' => mb_substr($result, 0, 100),
            'created_at' => now()]);
    }

    public static function hold(object $delivery): bool
    {
        return self::paused($delivery->project_id) !== null;
    }

    // Only the current episode owns the key. Recovery releases it for the next outage.
    public static function track(AlertRule $rule, string $subject, string $title, ?int $issue, bool $closing): ?object
    {
        $key = hash('sha256', json_encode([$rule->project_id, $rule->event_type, $subject]));
        $query = AlertIncident::query()->where('active_key', $key);
        if (! $closing || ! $query->exists()) {
            AlertIncident::query()->insertOrIgnore(['active_key' => $key, 'project_id' => $rule->project_id,
                'kind' => $rule->event_type, 'title' => mb_substr($title, 0, 250), 'issue_id' => $issue,
                'opened_at' => now(), 'last_seen_at' => now()]);
        }
        $row = $query->lockForUpdate()->first();
        if (! $row) {
            return null;
        }

        return $row;
    }

    public static function finish(int $project, string $kind, string $subject): void
    {
        $key = hash('sha256', json_encode([$project, $kind, $subject]));
        AlertIncident::query()->where('active_key', $key)->update(['active_key' => null, 'state' => 'resolved', 'resolved_at' => now()]);
    }

    public static function report(Project $project, int $page): array
    {
        $events = AlertDelivery::query()->from('alert_deliveries as a')->toBase()->leftJoin('alert_incidents as i', 'a.incident_id', '=', 'i.id')
            ->where('a.project_id', $project->id)->where(function ($q) {
                $q->where('a.transport', '!=', 'activity')->orWhereNotIn('a.channel', ['Schedule', 'Lifecycle']);
            })->orderByDesc('a.created_at')->orderByDesc('a.id')
            ->simplePaginate(30, ['a.id', 'a.channel', 'a.status as result', 'a.created_at', 'a.attempts', DB::raw('coalesce(i.title,a.title) as title')], 'history', $page);

        foreach ($events->items() as $event) {
            $event->result = ucfirst($event->result).($event->result === 'retry' ? ' '.$event->attempts : '');
            unset($event->attempts);
        }

        return ['events' => $events->items(), 'page' => $page, 'more' => $events->hasMorePages(),
            'schedule' => AlertSchedule::query()->where('project_id', $project->id)->first()];
    }
}
