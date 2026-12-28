<?php

namespace App\Services;

use App\Models\AlertIncident;
use App\Models\Issue;
use App\Models\IssueAlert;
use App\Models\Project;
use App\Models\Record;

final class IssueImpact
{
    public function record(Project $project, Record $record, string $hash, ?string $root, string $type, string $title, string $message): Issue
    {
        // Serialize transitions and impact counters per fingerprint, including concurrent inserts.
        $issue = $project->issues()->firstOrCreate(['hash' => $hash], [
            'type' => $type, 'title' => mb_substr($title, 0, 250), 'message' => $message,
            'status' => 'open', 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $new = $issue->wasRecentlyCreated;
        $issue = $project->issues()->lockForUpdate()->findOrFail($issue->id);
        $issue->wasRecentlyCreated = $new;
        $release = Releases::metadata($project->id, $record->payload)['identity'] ?? null;
        if ($new) {
            $issue->first_release = $release;
        }
        $issue->last_release = $release;
        if ($issue->status === 'resolved') {
            $issue->regressed_release = $release;
            $issue->status = 'open';
            $issue->resolved_at = null;
            $issue->regressions++;
            $issue->episode_start = $record->id;
            $issue->episode_count = $issue->users_count = $issue->traces_count = 0;
            $issue->activities()->create(['type' => 'regression', 'content' => 'Reopened after a new occurrence.']);
        }
        $issue->episode_start ??= $record->id;
        $issue->root_key = $root;
        $issue->type = $type;
        $issue->occurrences_count++;
        $issue->episode_count++;
        $issue->last_seen_at = now();
        $issue->title = mb_substr($title, 0, 250);
        $issue->message = $message;
        foreach (['user_key' => 'users_count', 'trace_hex' => 'traces_count'] as $key => $counter) {
            $value = $record->$key;
            if ($value !== null && $value !== '' && ! str_starts_with($value, 'guest_')
                && ! $issue->records()->where('id', '>=', $issue->episode_start)->where($key, $value)->exists()) {
                $issue->$counter = $issue->$counter + 1;
            }
        }
        if (! $issue->manual_priority && $type === 'security') {
            $issue->priority = $record->payload['_security_risk'] ?? 'medium';
        } elseif (! $issue->manual_priority) {
            $issue->priority = match (true) {
                $issue->users_count >= 50 || $issue->traces_count >= 100 => 'critical',
                ($issue->priority === 'high' && $issue->episode_count > 1) || $issue->users_count >= 10 || $issue->traces_count >= 20 || $issue->episode_count >= 100 => 'high',
                $issue->users_count >= 3 || $issue->traces_count >= 5 || $issue->episode_count >= 10 => 'medium',
                default => 'low',
            };
        }
        if ($issue->episode_count > 1 && $issue->status === 'open') {
            IssueAlert::query()->where('issue_id', $issue->id)->whereNull('escalate_at')
                ->where('waiting_for_repeat', true)->update(['escalate_at' => now(), 'waiting_for_repeat' => false]);
        }
        $issue->alertEnvironment = $record->environment_name;
        $issue->save();
        if ($issue->episode_count > 1) {
            AlertIncident::query()->where('issue_id', $issue->id)->whereNull('resolved_at')
                ->whereIn('kind', ['high_latency', 'new_exception', 'security'])
                ->update(['last_seen_at' => now(), 'hits' => $issue->episode_count, 'affected' => $issue->users_count]);
        }
        $record->update(['issue_id' => $issue->id]);

        return $issue;
    }
}
