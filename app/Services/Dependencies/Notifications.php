<?php

namespace App\Services\Dependencies;

use App\Models\Issue;
use App\Models\Project;
use App\Services\AlertCenter;
use App\Services\AlertService;
use Illuminate\Support\Facades\DB;

final class Notifications
{
    public function __construct(private AlertService $alerts) {}

    public function send(Project $project, string $fingerprint, array $data, ?Issue $issue, bool $resolved = false): void
    {
        $subject = 'dependency:'.$fingerprint;
        $allowed = Policy::allows(Policy::alerts($project), $data['severity']);
        $sent = $data['notified_rules'] ?? [];
        if ($allowed && (! $resolved || $sent)) {
            $rules = $project->alertRules()->where('is_enabled', true)->where('event_type', Policy::EVENT)
                ->when($resolved, fn ($q) => $q->whereIn('id', $sent))
                ->with(['integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)])->get();
            foreach ($rules as $rule) {
                if (! AlertCenter::matches($rule->settings ?? [], $data['environment'])) {
                    continue;
                }
                $title = ($resolved ? 'Resolved' : 'Vulnerable dependency').' · '.$data['package'].' · '.$data['ref'];
                $message = $data['service'].' · '.$data['environment'].' · '.($resolved ? 'No active reporting instance still matches this advisory.' : $data['summary']);
                $url = $issue?->url() ?? route('insights', [$project->team, $project, 'tab' => 'dependencies']);
                if ($this->alerts->dispatchAlert($rule, $title, $message, [
                    'Priority' => strtoupper($data['severity']), 'Versions' => implode(', ', $data['versions']),
                    'Environment' => $data['environment'], 'Service' => $data['service'],
                ], $url, transition: $resolved, category: $resolved ? 'resolved' : null, issueId: $issue?->id, subject: $subject)) {
                    $sent[] = $rule->id;
                }
            }
        }
        if ($resolved) {
            AlertCenter::finish($project->id, Policy::EVENT, $subject);
        } elseif ($sent) {
            DB::table('dependency_findings')->where('project_id', $project->id)->where('fingerprint', $fingerprint)
                ->whereNull('resolved')->update(['data->notified_rules' => array_values(array_unique($sent))]);
        }
    }
}
