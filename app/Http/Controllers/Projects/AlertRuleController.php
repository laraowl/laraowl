<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\AlertRule;
use App\Models\Project;
use App\Models\Team;
use App\Services\AlertCenter;
use App\Services\Dependencies\Policy;
use App\Services\MemberMail;
use App\Services\SecurityPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AlertRuleController extends Controller
{
    public const EVENTS = [
        'vulnerable_dependency' => 'Vulnerable dependency',
        'security' => 'Security incident',
        'new_exception' => 'New exception', 'high_latency' => 'High latency',
        'error_spike' => 'Error spike', 'performance_anomaly' => 'Performance anomaly',
        'uptime_down' => 'Site outage', 'heartbeat_failed' => 'Missed heartbeat',
        'flow_observation' => 'Flow observation', 'job_failed' => 'Failed job', 'deployment_error' => 'Release exception',
    ];

    public const SETTINGS = ['occurrence_threshold', 'time_window', 'throttle_period', 'escalate_after', 'email_enabled', 'inbox_enabled', 'min_priority', 'min_users', 'environment', 'spike_threshold', 'spike_window', 'admin_escalation'];

    private function save(Request $request, Project $project, ?AlertRule $rule = null)
    {
        $target = Rule::exists('integrations', 'id')->where('project_id', $project->id);
        if (config('laraowl.managed_mail')) {
            $target->whereNot('type', 'email');
        }
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'event_type' => $rule ? ['sometimes', Rule::in([$rule->event_type])] : ['required', Rule::in(array_keys(self::EVENTS))],
            'is_enabled' => $rule ? 'required|boolean' : 'sometimes|boolean',
            'settings' => ['sometimes', 'array:'.implode(',', self::SETTINGS)],
            'settings.environment' => 'nullable|string|max:64|regex:/^[A-Za-z0-9_.-]+$/',
            'settings.min_priority' => 'sometimes|in:low,medium,high,critical',
            'settings.min_users' => 'sometimes|integer|min:0|max:1000000',
            'settings.spike_threshold' => 'sometimes|integer|min:1|max:10000000',
            'settings.spike_window' => 'sometimes|integer|min:1|max:1440',
            'settings.admin_escalation' => 'sometimes|boolean',
            'settings.inbox_enabled' => 'sometimes|boolean',
            'settings.email_enabled' => 'sometimes|boolean',
            'settings.escalate_after' => 'sometimes|integer|min:0|max:10080',
            'settings.time_window' => 'sometimes|integer|min:0|max:525600',
            'settings.throttle_period' => 'sometimes|integer|min:0|max:31536000',
            'settings.occurrence_threshold' => 'sometimes|integer|min:1|max:1000000',
            'integration_ids' => 'sometimes|array',
            'integration_ids.*' => ['integer', 'distinct', $target],
        ]);
        $settings = array_replace($rule?->settings ?? [], $data['settings'] ?? []);
        $type = $data['event_type'] ?? $rule->event_type;
        if ($type === 'vulnerable_dependency') {
            unset($settings['min_priority'], $settings['min_users'], $settings['occurrence_threshold'], $settings['time_window'], $settings['escalate_after'], $settings['admin_escalation']);
        }
        if ($type === 'new_exception' && $data['name'] === 'Critical Exceptions') {
            $settings['min_priority'] ??= 'critical';
        }
        if (isset($settings['environment'])) {
            $settings['environment'] = strtolower($settings['environment']);
        }
        $ids = $data['integration_ids'] ?? $rule?->integrations()->where('integrations.project_id', $project->id)->pluck('integrations.id')->all() ?? [];
        if (! ($settings['email_enabled'] ?? true) && $ids) {
            $ids = $project->integrations()->whereKey($ids)->where('type', '!=', 'email')->pluck('id')->all();
        }
        if (! ($settings['email_enabled'] ?? true) && ! ($settings['inbox_enabled'] ?? true) && ! $ids && ($data['is_enabled'] ?? true)) {
            throw ValidationException::withMessages(['integration_ids' => 'Choose at least one notification channel.']);
        }
        if ($request->routeIs('alerts.preview')) {
            $sample = $request->validate(['sample.users' => 'required|integer|min:0', 'sample.count' => 'required|integer|min:0',
                'sample.priority' => 'required|in:low,medium,high,critical', 'sample.environment' => 'nullable|string|max:64'])['sample'];
            $issue = in_array($data['event_type'], ['new_exception', 'high_latency', 'security'], true);
            $spike = $data['event_type'] === 'error_spike';
            $count = $spike ? ($settings['spike_threshold'] ?? 50) : ($issue ? ($settings['occurrence_threshold'] ?? 1) : 1);
            $match = $sample['count'] >= $count && AlertCenter::matches($settings, $sample['environment'] ?? null,
                $issue ? $sample['priority'] : null, $sample['users']);
            if ($type === 'vulnerable_dependency') {
                $match = $match && Policy::allows(Policy::alerts($project), $sample['priority']);
            }
            $channels = $project->integrations()->whereKey($ids)->where('is_enabled', true)->pluck('name')->all();
            if ($settings['inbox_enabled'] ?? true) {
                $channels[] = 'Inbox';
            }
            if ($settings['email_enabled'] ?? true) {
                $mail = app(MemberMail::class);
                $n = $mail->members()->where('p.id', $project->id)->get()->filter(fn ($m) => $mail->flags($m)[$data['event_type']] ?? false)->count();
                $channels[] = $mail->ready() ? "Email ($n subscribers)" : 'Email unavailable';
            }

            $paused = ! ($data['is_enabled'] ?? true) ? 'Rule disabled' : AlertCenter::paused($project->id);
            if ($data['event_type'] === 'security' && ! SecurityPolicy::notifies($project)) {
                $paused = 'Security notifications paused';
            }

            return response()->json(['matches' => $match, 'paused' => $paused, 'channels' => $channels]);
        }
        DB::transaction(function () use ($rule, $project, $data, $settings, $ids) {
            $model = $rule ?? $project->alertRules()->make(['event_type' => $data['event_type']]);
            $model->fill(['name' => $data['name'], 'settings' => $settings, 'is_enabled' => $data['is_enabled'] ?? true])->save();
            $model->integrations()->sync($ids);
        });

        return back()->with('success', 'Alert rule saved.');
    }

    public function store(Request $request, Team $current_team, Project $project)
    {
        return $this->save($request, $project);
    }

    public function update(Request $request, Team $current_team, Project $project, AlertRule $rule)
    {
        return $this->save($request, $project, $rule);
    }

    public function destroy(Team $current_team, Project $project, AlertRule $rule)
    {
        $rule->delete();

        return back()->with('success', 'Alert rule deleted successfully.');
    }
}
