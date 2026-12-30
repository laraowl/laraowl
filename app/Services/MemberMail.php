<?php

namespace App\Services;

use App\Events\ProjectAlert;
use App\Mail\AlertMessage;
use App\Models\AlertDelivery;
use App\Models\AlertIncident;
use App\Models\AlertPreference;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MemberMail
{
    public const PREFERENCES = 'alert_preferences';

    public const DELIVERIES = 'alert_deliveries';

    protected const OWNER_DEFAULT = false;

    public const TYPES = [
        'vulnerable_dependency' => 'Vulnerable dependencies',
        'security' => 'Security incident',
        'new_exception' => 'New exceptions',
        'regression' => 'Regressions',
        'escalation' => 'Ongoing issues',
        'resolved' => 'Resolved issues',
        'uptime_down' => 'Site outages',
        'heartbeat_failed' => 'Missed heartbeats',
        'recovered' => 'Service recovery',
        'error_spike' => 'Error spikes',
        'high_latency' => 'High latency',
        'performance_anomaly' => 'Performance anomalies',
        'job_failed' => 'Failed jobs',
        'deployment_error' => 'Release exceptions',
        'daily' => 'Daily alert digest',
        'flow_observation' => 'Flow observations',
    ];

    public function members()
    {
        return User::query()->from('users as u')->toBase()
            ->join('team_members as m', 'm.user_id', '=', 'u.id')
            ->join('teams as t', 't.id', '=', 'm.team_id')
            ->join('projects as p', 'p.team_id', '=', 't.id')
            ->leftJoin(static::PREFERENCES.' as f', fn ($join) => $join
                ->on('f.project_id', '=', 'p.id')->on('f.membership_id', '=', 'm.id'))
            ->whereNull('t.deleted_at')->whereNotNull('u.email_verified_at')
            ->select('m.id as membership', 'm.role', 'p.id as project', 'p.name', 't.name as team',
                'p.slug', 't.slug as team_slug', 'u.email', 'f.flags');
    }

    public function flags(object $member): array
    {
        return $member->flags === null ? array_fill_keys(array_keys(static::TYPES), static::OWNER_DEFAULT && $member->role === 'owner')
            : array_replace(array_fill_keys(array_keys(static::TYPES), false), json_decode($member->flags, true, 32, JSON_THROW_ON_ERROR));
    }

    public function save(object $member, array $flags): void
    {
        AlertPreference::query()->upsert([[
            'membership_id' => $member->membership, 'project_id' => $member->project,
            'flags' => json_encode($flags, JSON_THROW_ON_ERROR),
        ]], ['membership_id', 'project_id'], ['flags']);
    }

    public function preview(string $address): bool
    {
        return false;
    }

    public function ready(): bool
    {
        return AlertMessage::ready();
    }

    public function hasPreference(int $project, string $address): bool
    {
        return $this->members()->where('p.id', $project)->whereNotNull('f.flags')
            ->whereRaw('lower(u.email) = ?', [strtolower(trim($address))])->exists();
    }

    public function handle(ProjectAlert $alert): void
    {
        if (! isset(static::TYPES[$alert->category])) {
            return;
        }
        foreach ($this->members()->where('p.id', $alert->projectId)->get() as $member) {
            if ((! $alert->adminsOnly || in_array($member->role, ['owner', 'admin'], true)) && $this->flags($member)[$alert->category]) {
                $this->enqueue($member, $alert);
            }
        }
    }

    public function enqueue(object $member, ProjectAlert $alert): void
    {
        $scope = $alert->category === 'storage' ? 'team' : $member->project;
        $identity = $alert->identity ?? $alert->title.'|'.$alert->message.'|'.intdiv(time(), 60);
        $key = hash('sha256', implode('|', [$member->membership, $scope, $alert->category, $identity]));
        $payload = [mb_substr($alert->title, 0, 160), mb_substr($alert->message, 0, 1000),
            $alert->fields, $alert->url ?? rtrim(config('app.url'), '/')."/{$member->team_slug}/{$member->slug}/dashboard"];
        AlertDelivery::query()->insertOrIgnore([
            'transport' => 'email', 'channel' => 'Email · '.$alert->category, 'incident_id' => $alert->incident, 'status' => 'queued',
            'project_id' => $member->project, 'membership_id' => $member->membership,
            'category' => $alert->category, 'dedupe_key' => $key,
            'recipient_hash' => hash('sha256', strtolower(trim($member->email))),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => now(), 'available_at' => now(),
        ]);
    }

    public function daily(): void
    {
        $end = now('UTC')->startOfDay();
        $start = $end->copy()->subDay();
        foreach ($this->members()->orderBy('p.id')->orderBy('m.id')->lazy(200) as $member) {
            if (! $this->flags($member)['daily'] || AlertCenter::paused($member->project)) {
                continue;
            }
            $summary = AlertIncident::query()->where('project_id', $member->project)
                ->where('last_seen_at', '>=', $start)->where('last_seen_at', '<', $end)
                ->selectRaw('count(*) as total, sum(hits) as hits, sum(case when resolved_at is null then 1 else 0 end) as active')->first();
            if (! $summary->total) {
                continue;
            }
            $this->enqueue($member, new ProjectAlert($member->project, 'daily', 'Daily alert digest · '.$member->name,
                'Incidents last active on '.$start->toDateString().' UTC. Counts include repeat observations across each incident.',
                ['Incidents' => $summary->total, 'Still open' => $summary->active, 'Observations' => $summary->hits],
                rtrim(config('app.url'), '/')."/{$member->team_slug}/{$member->slug}/inbox", identity: $start->toDateString()));
        }
    }

    public function drain(): void
    {
        $due = AlertDelivery::query()->email()->where('available_at', '<=', now())
            ->orderBy('available_at')->orderBy('id')->limit(100)->pluck('id');
        foreach ($due as $id) {
            $lease = (string) Str::uuid();
            $row = AlertDelivery::query()->email()->where('id', $id);
            if (! (clone $row)->where('available_at', '<=', now())->update([
                'lease' => $lease, 'available_at' => now()->addMinutes(3),
            ])) {
                continue;
            }
            $delivery = $row->where('lease', $lease)->first();
            if (! $delivery) {
                continue;
            }
            try {
                $member = $this->members()->where('p.id', $delivery->project_id)->where('m.id', $delivery->membership_id)->first();
                $enabled = $member && hash_equals($delivery->recipient_hash, hash('sha256', strtolower(trim($member->email))))
                    && ($delivery->category === 'test' || ($this->flags($member)[$delivery->category] ?? false));
                $status = 'skipped';
                if ($enabled && AlertCenter::hold($delivery)) {
                    $enabled = false;
                }
                if ($enabled) {
                    $preview = $this->preview($member->email);
                    if (! $preview && (! $this->ready() || (config('laraowl.managed_mail') && ! app()->runningUnitTests()
                        && str_ends_with(strtolower($member->email), '.test')))) {
                        throw new \RuntimeException('SMTP unavailable');
                    }
                    [$title, $summary, $metrics, $url] = json_decode($delivery->payload, true, 32, JSON_THROW_ON_ERROR);
                    AlertMessage::deliver($member->email, $member->name,
                        ['membership' => $member->membership, 'project' => $member->project],
                        $title, $summary, $metrics, $url, $preview);
                    $status = $preview ? 'captured' : 'accepted';
                }
                $row->update(['status' => $status, 'sent_at' => $enabled ? now() : null,
                    'lease' => null, 'available_at' => null, 'payload' => null]);
            } catch (Throwable $e) {
                $attempt = $delivery->attempts + 1;
                $retry = $attempt < 5;
                $row->update(['status' => $retry ? 'retry' : 'failed', 'attempts' => $attempt,
                    'available_at' => $retry ? now()->addSeconds(15 * 2 ** $attempt) : null,
                    'lease' => null, 'payload' => $retry ? $delivery->payload : null]);
                Log::warning('Member email delivery failed', ['id' => $id, 'attempt' => $attempt, 'cause' => $e::class]);
            }
        }
    }
}
