<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Team;
use App\Services\AlertCenter;
use App\Services\Dependencies\Policy;
use App\Services\IngestKeys;
use App\Services\IntegrationService;
use App\Services\MemberMail;
use App\Services\SecurityPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class ProjectSettingsController
{
    public function dependencies(Request $request, Team $current_team, Project $project)
    {
        $data = $request->validate([
            'enabled' => 'required|boolean',
            'alerts' => ['present', 'nullable', Rule::in(Policy::LEVELS)],
            'issues' => ['required', Rule::in(Policy::LEVELS)],
        ]);
        DB::transaction(function () use ($project, $data) {
            $locked = Project::lockForUpdate()->findOrFail($project->id);
            $locked->settings = array_replace($locked->settings ?? [], ['dependencies' => [
                'enabled' => (bool) $data['enabled'], 'alerts' => $data['alerts'], 'issues' => $data['issues'],
            ]]);
            $locked->save();
            DB::table('dependency_instances')->where('project_id', $locked->id)->update(['dirty' => true]);
        }, 3);

        return back()->with('success', 'Dependency settings saved.');
    }

    public function legacy(Request $request, Team $current_team, Project $project)
    {
        $params = ['current_team' => $current_team, 'project' => $project, 'tab' => 'alerts'];
        if ($request->routeIs('alerts.preferences')) {
            $params['section'] = 'preferences';
        } elseif ($request->routeIs('integrations.index')) {
            $params['tab'] = 'integrations';
        }

        return to_route('project.settings', $params);
    }

    public function index(Request $request, Team $current_team, Project $project, IntegrationService $service, AlertPreferencesController $preferences, MemberMail $mail)
    {
        $manage = $request->user()->can('manage', $project);
        abort_unless($manage || ($request->query('tab') === 'alerts' && $request->query('section') === 'preferences'), 403);
        $managed = (bool) config('laraowl.managed_mail');
        $props = [
            'canManageSecurity' => $manage,
            'dependencySettings' => $manage ? Policy::settings($project) : null,
            'securitySettings' => $manage ? SecurityPolicy::settings($project) : null,
            'base' => route('alerts.index', ['current_team' => $current_team, 'project' => $project], false),
            'manage' => $manage, 'managed_mail' => $managed, 'smtp_ready' => $mail->ready(),
            'preferences' => fn () => $preferences->data($request, $project),
        ];
        if ($manage && ! $request->headers->has('X-Inertia-Partial-Data')) {
            $project->load(['integrations', 'alertRules.integrations' => fn ($q) => $q->where('integrations.project_id', $project->id)]);
        }
        if ($manage) {
            $props += [
                'project' => fn () => $project->loadMissing('thresholds')->only([
                    'id', 'slug', 'name', 'url', 'logo_url', 'thresholds', 'uptime_monitoring_enabled', 'uptime_check_interval', 'retention_days',
                ]),
                'center' => fn () => AlertCenter::report($project, min(10000, max(1, $request->integer('history', 1)))),
                'ingest_keys' => fn () => IngestKeys::listing($project),
                'legacy_key_active' => $project->legacy_token_revoked_at === null,
                'integrations_base' => route('integrations.index', ['current_team' => $current_team, 'project' => $project], false),
                'integrations' => fn () => $project->integrations->map->only(['id', 'name', 'type', 'status', 'is_enabled']),
                'alert_rules' => fn () => $project->alertRules->map(fn ($rule) => $rule->only(['id', 'name', 'event_type', 'is_enabled']) + [
                    'integrations' => $rule->integrations->where('project_id', $project->id)->values()->map->only(['id', 'name']),
                    'settings' => array_intersect_key(AlertCenter::settings($rule), array_flip(AlertRuleController::SETTINGS)),
                ]),
                'event_types' => AlertRuleController::EVENTS,
                'available_types' => array_values(array_filter($service->getAvailableTypes(), fn ($type) => ! $managed || $type['id'] !== 'email')),
            ];
        }

        return Inertia::render('projects/settings/index', $props);
    }
}
