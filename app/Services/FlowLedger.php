<?php

namespace App\Services;

use App\Models\AlertDelivery;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class FlowLedger
{
    // Existing definitions are immutable. Add a new version to change deadlines or owners.
    public const VERSION = 1;

    public const STEPS = ['started' => 'nextjs', 'paid' => 'laravel', 'queued' => 'laravel', 'prepared' => 'python', 'delivered' => 'node'];

    public const DEADLINE_MS = 300000;

    public static function nowMs(): int
    {
        return (int) now()->format('Uv');
    }

    public function health(Project $project, array $data): void
    {
        $key = ['project_id' => $project->id, 'environment' => $data['environment'], 'service' => $data['service']];
        $values = ['healthy' => $data['healthy'], 'observed_ms' => $data['occurred_ms']];
        DB::table('flow_health')->insertOrIgnore($key + $values);
        DB::table('flow_health')->where($key)->where('observed_ms', '<', $data['occurred_ms'])->update($values);
    }

    public function record(Project $project, array $event): object
    {
        $identity = hash('sha256', json_encode([$project->id, $event['environment'], $event['definition'], $event['version'], $event['run_id']], JSON_THROW_ON_ERROR));
        $fact = [
            'event_id' => $event['event_id'], 'step' => $event['step'], 'service' => $event['service'],
            'attempt' => (int) ($event['attempt'] ?? 1), 'occurred_ms' => (int) $event['occurred_ms'],
            'trace_hex' => TelemetryStore::hex($event['trace_id'] ?? null), 'release_name' => $event['release'] ?? null,
        ];
        $digest = hash('sha256', json_encode($fact, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($project, $identity, $event, $fact, $digest) {
            DB::table('flow_runs')->insertOrIgnore(['project_id' => $project->id, 'identity' => $identity,
                'definition' => $event['definition'], 'version' => $event['version'], 'environment' => $event['environment'],
                'run_key' => $event['run_id'], 'created_at' => now(), 'updated_at' => now()]);
            $run = DB::table('flow_runs')->where('identity', $identity)->lockForUpdate()->sole();
            $events = DB::table('flow_events')->where('run_id', $run->id);
            $existing = (clone $events)->where('event_id', $fact['event_id'])->value('digest');
            if ($existing !== null) {
                if ($existing !== $digest) {
                    throw new ConflictHttpException('Flow event identity conflict.');
                }

                return $run;
            }
            if ($events->count() >= 1000) {
                throw ValidationException::withMessages(['run_id' => 'Run event limit reached.']);
            }
            DB::table('flow_events')->insert($fact + ['run_id' => $run->id, 'created_at' => now(), 'digest' => $digest]);

            return $this->projectRun($run);
        }, 3);
    }

    public function scan(): void
    {
        $now = self::nowMs();
        $ids = DB::table('flow_runs')->where('check_ms', '<=', $now)->orderBy('check_ms')->limit(500)->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $now) {
                $run = DB::table('flow_runs')->where('id', $id)->where('check_ms', '<=', $now)->lockForUpdate()->first();
                if ($run) {
                    $this->projectRun($run);
                }
            }, 3);
        }
    }

    private function projectRun(object $run): object
    {
        $events = DB::table('flow_events')->where('run_id', $run->id)->orderBy('occurred_ms')->orderBy('id')->get();
        $start = $events->firstWhere('step', 'started')?->occurred_ms;
        $done = $events->firstWhere('step', 'delivered')?->occurred_ms;
        $failure = $events->firstWhere('step', 'failed')?->occurred_ms;
        $deadline = $start !== null ? $start + self::DEADLINE_MS : null;
        $next = $last = $check = null;
        $seen = $events->pluck('step')->flip();
        foreach (self::STEPS as $step => $owner) {
            if (! $seen->has($step)) {
                $next = $owner;
                break;
            }
            $last = $step;
        }
        $now = self::nowMs();
        $finish = $done ?? $failure;
        if (($done !== null && $failure !== null) || ($start !== null && $finish !== null && $finish < $start)) {
            $state = 'conflicting_evidence';
        } elseif ($failure !== null) {
            $state = 'reported_failed';
            $last = 'failed';
        } elseif ($start === null) {
            $state = 'awaiting_start';
        } elseif ($done !== null) {
            $state = $done > $deadline ? 'completed_late' : 'completed';
            $last = 'delivered';
        } elseif ($now < $deadline) {
            $state = 'waiting';
            $check = $deadline;
        } else {
            $healthy = DB::table('flow_health')->where('project_id', $run->project_id)->where('environment', $run->environment)
                ->where('service', $next)->where('healthy', true)->where('observed_ms', '>=', $now - 90000)->exists();
            $state = $healthy ? 'overdue_unconfirmed' : 'telemetry_gap';
            $check = $now + 60000;
        }
        if (! in_array($state, ['awaiting_start', 'waiting', 'telemetry_gap', 'overdue_unconfirmed'], true)) {
            $next = null;
        }
        $fields = ['state' => $state, 'step' => $last, 'next_owner' => $next, 'start_ms' => $start, 'deadline_ms' => $deadline,
            'finish_ms' => $finish, 'attempt' => $events->max('attempt'), 'check_ms' => $check, 'updated_at' => now()];
        DB::table('flow_runs')->where('id', $run->id)->update($fields);
        if (! in_array($state, ['waiting', 'awaiting_start'], true) && $state !== $run->state) {
            $kind = $state;
            if ($state === 'completed' && DB::table('flow_observations')->where('run_id', $run->id)->whereIn('kind', ['overdue_unconfirmed', 'telemetry_gap'])->exists()) {
                $kind = 'corrected_on_time';
            }
            $this->observe($run, $kind);
        }

        return (object) array_replace((array) $run, $fields);
    }

    private function observe(object $run, string $kind): void
    {
        if (! DB::table('flow_observations')->insertOrIgnore(['run_id' => $run->id, 'kind' => $kind, 'created_at' => now()])) {
            return;
        }
        if ($kind === 'completed') {
            return;
        }
        $title = 'Flow · '.str_replace('_', ' ', $kind);
        $message = "Fulfilment · {$run->environment} · {$run->run_key}";
        $project = Project::findOrFail($run->project_id);
        $rules = $project->alertRules()->where('event_type', 'flow_observation')->with('integrations')->get();
        if ($rules->isEmpty()) {
            if (! AlertCenter::paused($project->id)) {
                AlertDelivery::query()->insert(['target_type' => 'flow', 'target_id' => $run->id,
                    'project_id' => $run->project_id, 'title' => $title, 'message' => $message, 'created_at' => now()]);
            }

            return;
        }
        $url = rtrim(config('app.url'), '/').route('flows', ['current_team' => $project->team, 'project' => $project, 'run' => $run->id], false);
        foreach ($rules as $rule) {
            if ($rule->is_enabled && AlertCenter::matches($rule->settings ?? [], $run->environment)) {
                app(AlertService::class)->dispatchAlert($rule, $title, $message, ['Observation' => $kind], $url,
                    subject: "flow:{$run->id}:{$kind}", flow: $run->id);
            }
        }
    }
}
