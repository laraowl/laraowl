<?php

namespace App\Services;

use App\Events\AlertRaised;
use App\Events\ProjectAlert;
use App\Models\AlertDelivery;
use App\Models\AlertIncident;
use App\Models\AlertRule;
use App\Models\Issue;
use App\Models\IssueAlert;
use App\Models\Project;
use App\Models\Record;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AlertService
{
    protected IntegrationService $integrationService;

    public function __construct(IntegrationService $integrationService)
    {
        $this->integrationService = $integrationService;
    }

    /**
     * Notify about an exception issue occurrence.
     *
     * Called on every occurrence; each rule decides whether its occurrence
     * threshold and time window are satisfied before an alert is dispatched.
     */
    public function notifyNewIssue(Issue $issue)
    {
        $project = $issue->project;
        $rules = $this->rulesMatchingIssue($project, 'new_exception', $issue);

        $title = '🚨 New Exception: '.$issue->title;
        $message = $issue->message;
        $url = $issue->url();
        $fields = [
            'Project' => $project->name,
            'Type' => $issue->type,
            'Priority' => strtoupper($issue->priority),
        ];

        $this->sendIssue($issue, $rules, $title, $message, $fields, $url);
    }

    public function notifySecurity(Issue $issue): void
    {
        $rules = $this->rulesMatchingIssue($issue->project, 'security', $issue);
        if ($rules->isNotEmpty()) {
            $this->sendIssue($issue, $rules, 'Security · '.$issue->title, $issue->message,
                ['Priority' => strtoupper($issue->priority)], $issue->url());
        }
    }

    public function failedJob(Project $project, Record $record, int $count = 1): void
    {
        $first = true;
        $job = is_string($record->payload['name'] ?? null) ? mb_substr($record->payload['name'], 0, 150) : 'Unknown job';
        foreach ($project->alertRules()->where('event_type', 'job_failed')->where('is_enabled', true)->with('integrations')->get() as $rule) {
            if (! AlertCenter::matches($rule->settings ?? [], $record->environment_name)) {
                continue;
            }
            $this->dispatchAlert($rule, 'Job failed · '.$job, 'The worker reported a failed attempt.',
                ['Failed attempts' => $count, 'Environment' => $record->environment_name ?? 'Unknown'], rtrim(config('app.url'), '/').route('jobs', ['current_team' => $project->team, 'project' => $project], false),
                subject: $record->environment_name.'|'.$job, observations: $first ? $count : 0);
            $first = false;
        }
    }

    public function deployment(Issue $issue, string $release): void
    {
        foreach ($issue->project->alertRules()->where('event_type', 'deployment_error')->where('is_enabled', true)->with('integrations')->get() as $rule) {
            if (! AlertCenter::matches($rule->settings ?? [], $issue->alertEnvironment)) {
                continue;
            }
            $subject = 'release:'.$issue->id.':'.$release.':'.$issue->regressions;
            if (! DeliveryOutbox::gate($rule->id, 'release:'.$rule->id.':'.hash('sha256', $subject), 86400)) {
                continue;
            }
            $this->dispatchAlert($rule, 'Release '.$release.' · '.$issue->title, 'Exception observed on this release.',
                ['Release' => $release, 'Environment' => $issue->alertEnvironment ?? 'Unknown'], $issue->url(), issueId: $issue->id, subject: $subject);
        }
    }

    public function notifyAnomaly(Project $project, string $kind, string $subject, array $finding): void
    {
        $rules = $project->alertRules()->where('event_type', 'performance_anomaly')
            ->where('is_enabled', true)
            ->with(['integrations' => fn ($query) => $query->where('integrations.project_id', $project->id)])
            ->get();

        $title = match ($kind) {
            'memory' => 'Possible worker memory leak',
            'error_rate' => 'Unusual server error rate',
            default => 'Latency anomaly',
        };
        foreach ($rules as $rule) {
            $this->dispatchAlert($rule, $title, $subject, ['Project' => $project->name] + $finding, $project->dashboardUrl(), subject: $kind.'|'.$subject);
        }
    }

    /**
     * Notify about a slow performance issue occurrence.
     *
     * Called on every occurrence; each rule decides whether its occurrence
     * threshold and time window are satisfied before an alert is dispatched.
     */
    public function notifySlowPerformance(Issue $issue)
    {
        $project = $issue->project;
        $rules = $this->rulesMatchingIssue($project, 'high_latency', $issue);

        $title = '⏱️ High Latency: '.$issue->title;
        $message = $issue->message;
        $url = $issue->url();
        $fields = [
            'Project' => $project->name,
            'Priority' => strtoupper($issue->priority),
        ];

        $this->sendIssue($issue, $rules, $title, $message, $fields, $url);
    }

    /**
     * Notify about uptime down.
     */
    public function notifyUptimeDown(Project $project, int $statusCode, ?string $error = null)
    {
        $rules = $project->alertRules()
            ->where('event_type', 'uptime_down')
            ->where('is_enabled', true)
            ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])
            ->get();

        $title = '🚨 Uptime Alert: Site is DOWN!';
        $message = "The site returned a {$statusCode} status code.".($error ? "\nError: {$error}" : '');
        $url = $project->dashboardUrl();
        $fields = [
            'Project' => $project->name,
            'URL' => $project->url,
            'Status' => $statusCode,
        ];

        foreach ($rules as $rule) {
            $this->dispatchAlert($rule, $title, $message, $fields, $url);
        }
    }

    /**
     * Notify about heartbeat failure.
     */
    public function notifyHeartbeatFailed($heartbeat)
    {
        $project = $heartbeat->project;
        $rules = $project->alertRules()
            ->where('event_type', 'heartbeat_failed')
            ->where('is_enabled', true)
            ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])
            ->get();

        $title = '💓 Heartbeat Failure: '.$heartbeat->name;
        $message = "The heartbeat '{$heartbeat->name}' has stopped checking in.";
        $url = $project->dashboardUrl();
        $fields = [
            'Project' => $project->name,
            'Last Seen' => $heartbeat->last_seen_at ? $heartbeat->last_seen_at->diffForHumans() : 'Never',
        ];

        foreach ($rules as $rule) {
            $this->dispatchAlert($rule, $title, $message, $fields, $url, subject: (string) $heartbeat->id);
        }
    }

    /**
     * Notify about an error spike.
     */
    public function notifyErrorSpike(Project $project, int $count, int $windowMinutes, ?AlertRule $matched = null)
    {
        $rules = $matched ? [$matched] : $project->alertRules()
            ->where('event_type', 'error_spike')
            ->where('is_enabled', true)
            ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])
            ->get();

        $title = '🔥 Error Spike Detected!';
        $message = "Detected {$count} errors in the last {$windowMinutes} minutes.";
        $url = $project->dashboardUrl();
        $fields = [
            'Project' => $project->name,
            'Spike Count' => $count,
            'Time Window' => "{$windowMinutes}m",
        ];

        foreach ($rules as $rule) {
            $this->dispatchAlert($rule, $title, $message, $fields, $url, subject: $rule->settings['environment'] ?? 'all');
        }
    }

    /**
     * The enabled rules of the given event type whose occurrence threshold and
     * time window are satisfied by the current state of the issue.
     *
     * @return Collection<int, AlertRule>
     */
    protected function rulesMatchingIssue(Project $project, string $eventType, Issue $issue)
    {
        $rules = $project->alertRules()
            ->where('event_type', $eventType)
            ->where('is_enabled', true)
            ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])
            ->get();

        if ($rules->isEmpty()) {
            return $rules;
        }

        $occurrencesInWindow = [];

        return $rules->filter(function (AlertRule $rule) use ($issue, &$occurrencesInWindow) {
            return $this->issueSatisfiesRule($rule, $issue, $occurrencesInWindow);
        });
    }

    /**
     * Decide whether an issue occurrence should trigger the rule.
     *
     * Settings:
     *  - `occurrence_threshold` (default 1): alert only after this many occurrences.
     *  - `time_window` (minutes, default 0): count occurrences within this window.
     *    With no window the current incident count is used.
     *
     * A rule fires once when the threshold is crossed. With a window it may fire
     * again once the window has elapsed; without a window it fires only once
     * per incident.
     *
     * @param  array<int, int>  $occurrencesInWindow  Per-window occurrence counts, shared across rules to avoid repeated queries.
     */
    protected function issueSatisfiesRule(AlertRule $rule, Issue $issue, array &$occurrencesInWindow): bool
    {
        $settings = AlertCenter::settings($rule);
        if (! AlertCenter::matches($settings, $issue->alertEnvironment, $issue->priority ?? 'low', (int) $issue->users_count)) {
            return false;
        }
        $threshold = max(1, (int) ($settings['occurrence_threshold'] ?? 1));
        $windowMinutes = max(0, (int) ($settings['time_window'] ?? 0));

        if ($issue->status !== 'open') {
            return false;
        }
        if ($threshold === 1 && empty($settings['min_users']) && ($settings['min_priority'] ?? 'low') === 'low') {
            return $issue->wasRecentlyCreated || ($issue->regressions > 0 && $issue->episode_count == 1);
        }

        if ($windowMinutes === 0) {
            $occurrences = (int) ($issue->episode_count ?: $issue->occurrences_count);
        } else {
            $occurrences = $occurrencesInWindow[$windowMinutes] ??= $issue->records()
                ->where('id', '>=', $issue->episode_start ?? 0)
                ->where('created_at', '>=', now()->subMinutes($windowMinutes))
                ->count();
        }

        if ($occurrences < $threshold) {
            return false;
        }

        $thresholdKey = "alert_rule_{$rule->id}_issue_{$issue->id}_{$issue->regressions}_threshold_reached";

        return DeliveryOutbox::gate($rule->id, $thresholdKey, $windowMinutes === 0 ? null : $windowMinutes * 60);
    }

    private function sendIssue(Issue $issue, Collection $rules, string $title, string $message, array $fields, string $url): void
    {
        $fields += ['Users' => $issue->users_count, 'Traces' => $issue->traces_count, 'Occurrences' => $issue->episode_count ?: $issue->occurrences_count];
        foreach ($rules as $rule) {
            $key = ['issue_id' => $issue->id, 'rule_id' => $rule->id];
            $active = IssueAlert::query()->where($key)->exists();
            $label = $issue->regressions && ! $active ? 'Regression · '.$issue->title : $title;
            if (! $this->dispatchAlert($rule, $label, $message, $fields, $url, "issue:{$issue->id}:{$issue->regressions}", correlate: $issue, category: $issue->regressions && ! $active ? 'regression' : null, issueId: $issue->id)) {
                continue;
            }
            $delay = min(10080, max(0, (int) ($rule->settings['escalate_after'] ?? 15)));
            IssueAlert::query()->insertOrIgnore($key + [
                'opened_at' => now(), 'escalate_at' => $delay ? now()->addMinutes($delay) : null, 'escalated_at' => null,
            ]);
        }
    }

    public function closeIssue(Issue $issue): void
    {
        $pending = IssueAlert::query()->where('issue_id', $issue->id);
        if ($issue->status === 'resolved') {
            $rules = $issue->project->alertRules()->where('is_enabled', true)
                ->whereIn('id', (clone $pending)->select('rule_id'))->get();
            foreach ($rules as $rule) {
                $this->dispatchAlert($rule, 'Resolved · '.$issue->title, 'Issue marked resolved.',
                    ['Occurrences' => $issue->episode_count ?: $issue->occurrences_count], $issue->url(), "resolved:{$issue->id}:{$issue->regressions}", transition: true, category: 'resolved', issueId: $issue->id);
            }
        }
        AlertIncident::query()->where('issue_id', $issue->id)->whereNull('resolved_at')
            ->update(['state' => 'resolved', 'active_key' => null, 'resolved_at' => now()]);
        $pending->delete();
    }

    public function escalate(): void
    {
        IssueAlert::query()->where('escalate_at', '<=', now())->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row) {
                    $issue = Issue::lockForUpdate()->find($row->issue_id);
                    $due = IssueAlert::query()->where('id', $row->id)->where('escalate_at', '<=', now());
                    if (! $issue || ! (clone $due)->lockForUpdate()->first()) {
                        return;
                    }
                    $rule = $issue->project->alertRules()->where('is_enabled', true)->find($row->rule_id);
                    if (! $rule || $issue->status !== 'open' || (int) ($rule->settings['escalate_after'] ?? 15) <= 0) {
                        $due->update(['escalate_at' => null]);

                        return;
                    }
                    if (($issue->episode_count ?: $issue->occurrences_count) < 2 || $issue->last_seen_at->lt(now()->subMinutes(5))) {
                        // Retain the original alert and recheck only after the next occurrence.
                        $due->update(['escalate_at' => null, 'waiting_for_repeat' => true]);

                        return;
                    }
                    if (AlertCenter::paused($issue->project_id)) {
                        $due->update(['escalate_at' => now()->addMinute()]);

                        return;
                    }
                    $due->update(['escalate_at' => null, 'escalated_at' => now()]);
                    if ($issue->type !== 'security' && ! $issue->manual_priority && $issue->priority !== 'critical') {
                        $issue->update(['priority' => 'high']);
                    }
                    if (! IssueAlert::query()->where('issue_id', $issue->id)->where('id', '!=', $row->id)
                        ->whereNotNull('escalated_at')->exists()) {
                        $issue->activities()->create(['type' => 'escalation', 'content' => 'Escalated an ongoing issue.']);
                    }
                    $this->dispatchAlert($rule, 'Escalated · '.$issue->title, 'The issue is still occurring.',
                        ['Users' => $issue->users_count, 'Traces' => $issue->traces_count,
                            'Occurrences' => $issue->episode_count ?: $issue->occurrences_count], $issue->url(), "escalated:{$issue->id}:{$issue->regressions}", transition: true, category: 'escalation', issueId: $issue->id);
                }, 3);
            }
        });
    }

    public function recovered(Project $project, string $type, string $message, string $subject = 'default'): void
    {
        foreach ($project->alertRules()->where('event_type', $type)->where('is_enabled', true)->get() as $rule) {
            $this->dispatchAlert($rule, 'Recovered · '.$project->name, $message, [], $project->dashboardUrl(), transition: true, category: 'recovered', subject: $subject);
        }
        AlertCenter::finish($project->id, $type, $subject);
    }

    /**
     * Dispatch alert to all integrations of a rule.
     */
    public function dispatchAlert(AlertRule $rule, string $title, string $message, array $fields = [], ?string $url = null, ?string $identity = null, bool $transition = false, ?string $category = null, ?int $issueId = null, ?string $subject = null, ?int $flow = null, ?int $observations = null, ?Issue $correlate = null): bool
    {
        if ($rule->event_type === 'security' && ! SecurityPolicy::notifies($rule->project)) {
            return false;
        }
        $settings = $rule->settings ?? [];
        $closing = in_array($category, ['resolved', 'recovered'], true);
        $subject ??= $issueId ? 'issue:'.$issueId : 'default';
        $incident = AlertCenter::track($rule, $subject, $title, $issueId, $closing);
        if (! $incident) {
            return false;
        }
        $row = AlertIncident::query()->where('id', $incident->id);
        $identity = 'incident:'.$incident->id.':'.($category ?? 'open').':'.($fields['Status'] ?? '');
        $gate = fn ($key, $seconds) => DeliveryOutbox::gate($rule->id, 'alert:'.hash('sha256', $identity.'|'.$key), $seconds);
        if (! $transition && ($observations ?? $gate('observation', 1))) {
            $row->update(['hits' => $issueId ? max($incident->hits, (int) ($fields['Occurrences'] ?? 1)) : $incident->hits + ($observations ?? 1),
                'affected' => (int) ($fields['Users'] ?? 0), 'last_seen_at' => now()]);
        }
        if ($reason = AlertCenter::paused($rule->project_id)) {
            if ($gate('muted', 300)) {
                AlertCenter::log($rule->project_id, $incident->id, 'Suppressed', $reason);
            }

            return true;
        }
        $cooldown = (int) ($settings['throttle_period'] ?? 3600);
        if (! $transition && $cooldown > 0 && ! $gate('rule:'.$rule->id, $cooldown)) {
            return false;
        }
        if ($correlate && ! $transition && $category === null && $this->groupRelated($rule, $correlate, $incident->id)) {
            return false;
        }
        $deliver = static fn (string $target): bool => $gate('destination:'.$target, 60);
        if ($gate('sent', 60)) {
            $row->increment('notifications');
        }
        if (($settings['inbox_enabled'] ?? true) && $deliver('inbox')) {
            $this->publishNotice($rule, $title, $message, $issueId, $flow, $incident->id);
        }
        if (($settings['email_enabled'] ?? true) && $deliver('member-email')) {
            event(new ProjectAlert($rule->project_id, $category ?? $rule->event_type,
                $title, $message, $fields, $url, $identity.':'.intdiv(now()->timestamp, 60), $incident->id,
                $category === 'escalation' && ($settings['admin_escalation'] ?? false)));
        }
        foreach ($rule->integrations as $integration) {
            if ($integration->type === 'email' && (config('laraowl.managed_mail') || ! ($settings['email_enabled'] ?? true))) {
                continue;
            }
            if ($integration->project_id !== $rule->project_id || ! $integration->is_enabled || ! $deliver((string) $integration->id)) {
                continue;
            }
            DeliveryOutbox::stage($rule->project_id, $integration->id, [$title, $message, $fields, $url], $this->integrationService, $incident->id, $integration->name);
        }

        return true;
    }

    // Group notifications only. Each fingerprint retains its own history.
    private function groupRelated(AlertRule $rule, Issue $issue, int $incident): bool
    {
        if ($rule->event_type !== 'new_exception' || $issue->type !== 'exception' || ! $issue->root_key
            || $issue->regressions || $issue->priority === 'critical' || ! trim((string) $issue->message)
            || (! ($rule->settings['inbox_enabled'] ?? true) && ! ($rule->settings['email_enabled'] ?? true) && $rule->integrations->isEmpty())) {
            return false;
        }
        $key = 'related:'.hash('sha256', json_encode([$issue->project_id, $rule->id, $issue->root_key,
            $issue->last_release, $issue->priority, $issue->title, $issue->message], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($key, $rule, $issue, $incident) {
            $gates = DB::table('alert_gates');
            $owner = ['owner_issue_id' => $issue->id, 'until_at' => now()->addMinute()];
            if ((clone $gates)->insertOrIgnore(['gate' => $key, 'rule_id' => $rule->id] + $owner)) {
                return false;
            }
            $gate = $gates->where('gate', $key)->lockForUpdate()->first();
            if (! $gate) {
                return false;
            }
            $primary = Issue::query()->where('project_id', $issue->project_id)->where('status', 'open')
                ->whereKey($gate->owner_issue_id)->first();
            if (! $primary || now()->gte($gate->until_at)) {
                $gates->update($owner);

                return false;
            }
            if ($primary->id === $issue->id) {
                return false;
            }
            AlertCenter::log($issue->project_id, $incident, 'Grouped', 'Issue #'.$issue->issue_number.' linked to #'.$primary->issue_number);

            return true;
        });
    }

    private function publishNotice(AlertRule $rule, string $title, string $message, ?int $issueId, ?int $flow, int $incident): void
    {
        $id = AlertDelivery::query()->insertGetId([
            'incident_id' => $incident, 'category' => $rule->event_type,
            'target_type' => $issueId ? 'issue' : ($flow ? 'flow' : (str_starts_with($title, 'Release regression · ') ? 'releases' : $rule->event_type)), 'target_id' => $issueId ?? $flow,
            'project_id' => $rule->project_id, 'title' => mb_substr($title, 0, 300),
            'message' => mb_substr($message, 0, 1000), 'created_at' => now(),
        ]);

        DB::afterCommit(static function () use ($rule, $id) {
            try {
                AlertRaised::dispatch($rule->project_id, $id);
            } catch (\Throwable) {
                logger()->warning('Live alert deferred to inbox refresh.', ['notice' => $id]);
            }
        });
    }
}
