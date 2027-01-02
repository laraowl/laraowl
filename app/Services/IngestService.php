<?php

namespace App\Services;

use App\Events\TelemetryBatchRecorded;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordRollup;
use App\Models\Threshold;
use App\Support\ExceptionIdentity;
use App\Support\NativeBatch;
use App\Support\TelemetryPrivacy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class IngestService
{
    protected AlertService $alertService;

    protected SecurityService $securityService;

    protected RollupWriter $rollupWriter;

    /**
     * Cached for the lifetime of one ingest call.
     *
     * @var array<string, Threshold>|null
     */
    protected ?array $thresholds = null;

    public function __construct(AlertService $alertService, SecurityService $securityService, RollupWriter $rollupWriter)
    {
        $this->alertService = $alertService;
        $this->securityService = $securityService;
        $this->rollupWriter = $rollupWriter;
    }

    /**
     * Process incoming records and handle issue grouping.
     */
    public function ingest(Project $project, array $records, ?string $batchId = null): void
    {
        $this->thresholds = null;
        if ($batchId === null) {
            // Legacy serialized jobs and direct callers bypass job construction.
            $records = (new TelemetryPrivacy(config('laraowl.intake.redact_keys', [])))->clean($records);
        }

        DB::transaction(function () use ($project, $records, $batchId): bool {
            if ($batchId !== null && ! IngestReceipts::claim($project->id, $batchId, $records)) {
                return false;
            }

            // Keep the original receipt digest. Only real events reach usage,
            // storage, rollups and delivery listeners.
            $records = array_values(array_filter($records, fn ($data) => ! $this->isFrameworkCacheBookkeeping($data)));
            $store = app(TelemetryStore::class);
            $records = $store->freshEvents($project->id, $records);
            if (! $records) {
                return false;
            }
            if ($batchId !== null) {
                app(TelemetryPolicy::class)->recordUsage($project->id, $batchId, count($records));
            }

            $batch = [];
            $pending = [];
            $bytes = 0;
            $flush = static function () use (&$pending, &$bytes): void {
                if ($pending) {
                    Record::query()->insert($pending);
                    $pending = [];
                    $bytes = 0;
                }
            };
            // Keep all chunks in the same minute even when a batch crosses a boundary.
            $seenAt = now();
            $findings = $this->securityService->prepare($project, $records, false);
            Releases::ingest($project, $records);
            $exceptions = 0;
            $failedJobs = [];
            $paired = FailureIssues::paired($records);

            foreach ($records as $index => $data) {
                $type = $data['t'] ?? null;
                if (! $type) {
                    continue;
                }

                $terminal = FailureIssues::terminal($data);
                $expected = ($terminal || $type === 'exception') && FailureIssues::expected($project, $data);
                $failure = $terminal && ! $expected;
                [$group, $root] = $type === 'exception' ? $this->exceptionKeys($data) : [null, null];
                $record = new Record([
                    'project_id' => $project->id,
                    'type' => $type,
                    'payload' => $data,
                    'fingerprint' => $group === null ? $this->calculateFingerprint($type, $data)
                        : $this->exceptionFingerprint($data, $group),
                    'user_key' => $this->rollupWriter->rawUserKeyFor($data),
                    'ip' => $this->rollupWriter->ipFor($data),
                    'trace_id' => $this->rollupWriter->traceIdFor($data),
                    'message' => $this->rollupWriter->messageFor($type, $data),
                    'created_at' => $seenAt,
                ]);

                $record->forceFill($store->columns($data));

                if (count($batch) >= 500) {
                    $flush();
                    $this->rollupWriter->record($project, $batch);
                    $batch = [];
                }

                $batch[] = [
                    'type' => $type,
                    'payload' => $data,
                    'fingerprint' => $record->fingerprint,
                    'created_at' => $seenAt,
                ];

                if ($type === 'job-attempt' && $failure) {
                    $key = json_encode([$record->environment_name, is_string($data['name'] ?? null) ? mb_substr($data['name'], 0, 150) : null]);
                    $failedJobs[$key] ??= [$record, 0];
                    $failedJobs[$key][1]++;
                }
                $threshold = $this->exceededThreshold($project, $type, $data);
                $finding = $findings[$index] ?? null;

                // Keep insertion order and obtain IDs for records with side effects.
                if (! $failure && ! $threshold && $finding === null && ! in_array($type, ['exception', 'security-audit', 'heartbeat'], true)) {
                    $attributes = $record->getAttributes();
                    $pending[] = $attributes;
                    $bytes += strlen($attributes['payload']);
                    if (count($pending) >= 100 || $bytes >= 1048576) {
                        $flush();
                    }

                    continue;
                }

                $flush();
                $record->save();

                if ($type === 'exception' && ! $expected) {
                    $exceptions++;
                }
                if (($type === 'exception' && ! $expected) || ($failure && $finding === null && ! isset($paired[$index]))) {
                    FailureIssues::record($project, $record, $group, $root, $this->handleException(...));
                }

                if ($finding !== null) {
                    $this->securityService->applyFinding($project, $record, $finding);
                }

                if ($type === 'security-audit') {
                    $this->securityService->audit($project, $record);
                }

                if ($type === 'heartbeat') {
                    $beat = NativeBatch::heartbeat($data);
                    $heartbeat = $project->heartbeats()->firstOrCreate(
                        ['slug' => $beat['slug']],
                        ['name' => $beat['name'] ?? ucfirst($beat['slug']), 'interval_minutes' => $beat['interval'] ?? 15]
                    );
                    $recovered = $heartbeat->status === 'failing';
                    $heartbeat->update([
                        'name' => $beat['name'] ?? $heartbeat->name,
                        'interval_minutes' => $beat['interval'] ?? $heartbeat->interval_minutes,
                        'last_seen_at' => $seenAt,
                        'status' => 'active',
                    ]);
                    if ($recovered) {
                        $this->alertService->recovered($project, 'heartbeat_failed', 'Heartbeat restored: '.$heartbeat->name, (string) $heartbeat->id);
                    }
                }

                if ($threshold && $finding === null && ! $terminal) {
                    $this->handleSlowPerformance($project, $record, $threshold);
                }
            }

            $flush();

            $this->rollupWriter->record($project, $batch);

            foreach ($failedJobs as [$job, $count]) {
                $this->alertService->failedJob($project, $job, $count);
            }

            // After the rollups, so the batch that just arrived is counted,
            // and once for the batch rather than once per exception in it.
            if ($exceptions > 0) {
                $this->detectErrorSpike($project);
            }

            TelemetryBatchRecorded::dispatch($project->id, $batchId ?? (string) Str::uuid(), array_values($records), $seenAt, array_keys($records));

            DeliveryOutbox::stage($project->id);

            return true;
        }, 3);
    }

    /**
     * Laravel's Cache::flexible() reads and writes a second key next to each value (`illuminate:cache:flexible:created:…`,
     * the time it was stored), so every flexible lookup arrived as two events: one miss looked like two, and hits and
     * writes doubled too. Only the value's own event is kept.
     */
    protected function isFrameworkCacheBookkeeping(array $data): bool
    {
        return in_array($data['t'] ?? null, ['cache-event', 'cache'], true)
            && is_string($data['key'] ?? null)
            && str_starts_with($data['key'], 'illuminate:cache:flexible:created:');
    }

    /**
     * Check if a record exceeds any performance thresholds.
     */
    protected function exceededThreshold(Project $project, string $type, array $payload): ?Threshold
    {
        $duration = $payload['duration'] ?? null;

        if ($duration === null) {
            return null;
        }

        $thresholdType = match ($type) {
            'request' => 'route',
            'job-attempt', 'queued-job' => 'job',
            'command' => 'command',
            'scheduled-task' => 'scheduled-task',
            'query' => 'query',
            default => null,
        };

        if (! $thresholdType) {
            return null;
        }

        $key = match ($thresholdType) {
            'route' => $payload['route_path'] ?? $payload['path'] ?? '/',
            'job' => $payload['name'] ?? $payload['job'] ?? 'Unknown',
            'command' => $payload['command'] ?? 'Unknown',
            'scheduled-task' => $payload['command'] ?? $payload['name'] ?? 'Unknown',
            'query' => $payload['sql'] ?? 'Unknown',
            default => null,
        };

        if (! $key) {
            return null;
        }

        $threshold = $this->enabledThresholds($project)[$thresholdType.'|'.$key] ?? null;

        // Durations arrive in microseconds; thresholds are authored in
        // milliseconds (the UI shows "{value}ms"). Without the conversion a
        // 500ms threshold fired at 500µs — a thousand times too eagerly.
        return $threshold && $duration > $threshold->value * 1000 ? $threshold : null;
    }

    /**
     * The project's enabled thresholds, keyed by type and key.
     *
     * @return array<string, Threshold>
     */
    protected function enabledThresholds(Project $project): array
    {
        return $this->thresholds ??= $project->thresholds()
            ->where('is_enabled', true)
            ->get()
            ->keyBy(fn ($threshold) => $threshold->type.'|'.$threshold->key)
            ->all();
    }

    /**
     * Handle performance threshold violations by creating issues and notifying.
     */
    protected function handleSlowPerformance(Project $project, Record $record, $threshold): void
    {
        $hash = md5('slow_performance_'.$threshold->type.'_'.$threshold->key.($record->environment_name ? '|'.$record->environment_name : ''));
        $title = 'Slow '.ucfirst($threshold->type).': '.$threshold->key;
        $durationMs = round($record->payload['duration'] / 1000, 2);
        $message = 'Duration: '.$durationMs.'ms (Threshold: '.$threshold->value.'ms)';

        $issue = app(IssueImpact::class)->record($project, $record, $hash, null, 'performance', $title, $message);
        $this->alertService->notifySlowPerformance($issue);
    }

    private function exceptionFingerprint(array $data, string $group): string
    {
        // Preserve legacy named links. Native SDK hashes include the absolute release path.
        $alias = $data['_group'] ?? null;
        if (empty($data['file']) && empty($data['line']) && is_string($alias)
            && preg_match('/^[a-zA-Z0-9._:-]{1,64}$/D', $alias) && ! preg_match('/^[a-f0-9]{32,64}$/iD', $alias)) {
            return $alias;
        }

        return $group;
    }

    protected function exceptionKeys(array $data): array
    {
        return ExceptionIdentity::keys($data);
    }

    protected function handleException(Project $project, Record $record, string $group, ?string $root): Issue
    {
        $issue = app(IssueImpact::class)->record($project, $record, $group, $root,
            'exception', $record->payload['class'], (string) $record->payload['message']);
        $this->alertService->notifyNewIssue($issue);
        if ($record->release_name && $issue->status === 'open') {
            $this->alertService->deployment($issue, $record->release_name);
        }

        return $issue;
    }

    /**
     * Detect sudden surge in errors.
     *
     * Counted off the rollups, which already hold one row per minute per
     * type: the window is a handful of small rows on the
     * `(project_id, type, bucket)` index instead of a `COUNT(*)` over every
     * exception the project recorded in it. That matters most exactly when
     * this fires — during a storm, where counting the raw rows grows more
     * expensive with each error it is trying to detect.
     *
     * Because the rollups are bucketed per minute, the window starts at the
     * top of its first minute and so can reach up to a minute further back
     * than the raw count did. For "N errors in the last few minutes" that is
     * the same question.
     */
    protected function detectErrorSpike(Project $project): void
    {
        $rules = $project->alertRules()->where('event_type', 'error_spike')->where('is_enabled', true)->with('integrations')->get();
        if ($rules->isNotEmpty()) {
            $counts = [];
            foreach ($rules as $rule) {
                $settings = AlertCenter::settings($rule);
                $window = max(1, (int) $settings['spike_window']);
                $environment = $settings['environment'] ?? '';
                $since = now()->subMinutes($window)->startOfMinute();
                $count = $counts[$window.'|'.$environment] ??= $environment === ''
                    ? (int) RecordRollup::where('project_id', $project->id)->where('type', 'exception')->where('bucket', '>=', $since)->sum('count')
                    : $project->records()->where('type', 'exception')->whereRaw('lower(environment_name) = ?', [strtolower($environment)])->where('created_at', '>=', $since)->count();
                if ($count >= $settings['spike_threshold'] && DeliveryOutbox::gate($rule->id, 'spike:'.$rule->id, $window * 60)) {
                    $this->alertService->notifyErrorSpike($project, $count, $window, $rule);
                }
            }

            return;
        }
        if (! isset($project->settings['spike_threshold'])) {
            return;
        }
        $windowMinutes = $project->settings['spike_window'] ?? 5;
        $threshold = $project->settings['spike_threshold'] ?? 50;

        $count = (int) RecordRollup::query()
            ->where('project_id', $project->id)
            ->where('type', 'exception')
            ->where('bucket', '>=', now()->subMinutes($windowMinutes)->startOfMinute())
            ->sum('count');

        if ($count >= $threshold) {
            // Avoid spamming - only alert once every window
            $lastAlert = $project->settings['last_spike_alert_at'] ?? null;
            if (! $lastAlert || Carbon::parse($lastAlert)->addMinutes($windowMinutes)->lte(now())) {
                $this->alertService->notifyErrorSpike($project, $count, $windowMinutes);

                // Update last alert time
                $settings = $project->settings ?? [];
                $settings['last_spike_alert_at'] = now();
                $project->update(['settings' => $settings]);
            }
        }
    }

    /**
     * Calculate a unique fingerprint for grouping and fast lookup.
     */
    protected function calculateFingerprint(string $type, array $payload): ?string
    {
        if (isset($payload['_group'])) {
            return $payload['_group'];
        }

        $id = match ($type) {
            'request' => ($payload['method'] ?? 'GET').($payload['route_path'] ?? $payload['path'] ?? '/'),
            'exception' => ($payload['class'] ?? '').($payload['message'] ?? ''),
            'query' => $payload['sql'] ?? '',
            'job', 'job-attempt', 'queued-job' => $payload['job'] ?? $payload['name'] ?? $payload['job_class'] ?? '',
            'scheduled-task' => $payload['command'] ?? $payload['name'] ?? '',
            'mail' => $payload['mailable'] ?? '',
            'notification' => ($payload['notification'] ?? '').($payload['channel'] ?? ''),
            default => null,
        };

        return $id ? md5($id) : null;
    }
}
