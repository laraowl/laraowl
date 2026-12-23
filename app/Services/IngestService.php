<?php

namespace App\Services;

use App\Events\TelemetryBatchRecorded;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordRollup;
use App\Models\Threshold;
use App\Support\NativeBatch;
use App\Support\TelemetryPrivacy;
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
            $exceptions = 0;

            foreach ($records as $data) {
                $type = $data['t'] ?? null;
                if (! $type) {
                    continue;
                }

                $record = new Record([
                    'project_id' => $project->id,
                    'type' => $type,
                    'payload' => $data,
                    'fingerprint' => $this->calculateFingerprint($type, $data),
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

                $threshold = $this->exceededThreshold($project, $type, $data);
                $finding = $type === 'request' ? $this->securityService->inspectRequest($project, $data) : null;

                // Keep insertion order and obtain IDs for records with side effects.
                if (! $threshold && $finding === null && ! in_array($type, ['exception', 'security-audit', 'heartbeat'], true)) {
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

                if ($type === 'exception') {
                    $exceptions++;
                    $this->handleException($project, $record);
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
                    $heartbeat->update([
                        'name' => $beat['name'] ?? $heartbeat->name,
                        'interval_minutes' => $beat['interval'] ?? $heartbeat->interval_minutes,
                        'last_seen_at' => $seenAt,
                        'status' => 'active',
                    ]);
                }

                if ($threshold) {
                    $this->handleSlowPerformance($project, $record, $threshold);
                }
            }

            $flush();

            $this->rollupWriter->record($project, $batch);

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
        $hash = md5('slow_performance_'.$threshold->type.'_'.$threshold->key);
        $title = 'Slow '.ucfirst($threshold->type).': '.$threshold->key;
        $durationMs = round($record->payload['duration'] / 1000, 2);
        $message = 'Duration: '.$durationMs.'ms (Threshold: '.$threshold->value.'ms)';

        $issue = $project->issues()->firstOrCreate(
            ['hash' => $hash],
            [
                'title' => $title,
                'message' => $message,
                'status' => 'open',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]
        );

        $issue->increment('occurrences_count');
        $issue->update([
            'last_seen_at' => now(),
            'message' => $message, // Update with latest duration
        ]);

        $record->update(['issue_id' => $issue->id]);

        $this->alertService->notifySlowPerformance($issue);
    }

    /**
     * Group exceptions into unique issues based on hash.
     */
    protected function handleException(Project $project, Record $record): void
    {
        $payload = $record->payload;
        $hash = $payload['_group'] ?? md5($payload['class'].$payload['message'].($payload['file'] ?? '').($payload['line'] ?? ''));

        $issue = $project->issues()->firstOrCreate(
            ['hash' => $hash],
            [
                'title' => $payload['class'],
                'message' => $payload['message'],
                'status' => 'open',
                'first_seen_at' => now(),
                'last_seen_at' => now(),
            ]
        );

        $issue->increment('occurrences_count');
        $issue->update(['last_seen_at' => now()]);

        $record->update(['issue_id' => $issue->id]);

        $this->alertService->notifyNewIssue($issue);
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
            if (! $lastAlert || now()->diffInMinutes($lastAlert) >= $windowMinutes) {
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
