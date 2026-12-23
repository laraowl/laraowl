<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Project;
use App\Models\Team;
use App\Services\IngestKeys;
use App\Services\IntegrationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class IntegrationController extends Controller
{
    public function index(Request $request, Team $current_team, Project $project, IntegrationService $service)
    {
        $project->load(['integrations', 'alertRules.integrations' => fn ($q) => $q->where('integrations.project_id', $project->id), 'thresholds']);

        return Inertia::render('projects/settings/index', [
            'ingest_keys' => IngestKeys::listing($project),
            'legacy_key_active' => $project->legacy_token_revoked_at === null,
            'project' => $project->only(['id', 'slug', 'name', 'url', 'logo_url', 'thresholds', 'uptime_monitoring_enabled', 'uptime_check_interval', 'retention_days']),
            'integrations' => $project->integrations->map->only(['id', 'name', 'type', 'status', 'is_enabled']),
            'alert_rules' => $project->alertRules->map(fn ($rule) => $rule->only(['id', 'name', 'event_type', 'is_enabled']) + [
                'integrations' => $rule->integrations->map->only(['id', 'name']),
                'settings' => array_intersect_key($rule->settings ?? [], array_flip(['occurrence_threshold', 'time_window', 'throttle_period'])),
            ]),
            'available_types' => $service->getAvailableTypes(),
        ]);
    }

    public function store(Request $request, Team $current_team, Project $project)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:slack,discord,telegram,webhook,email,gotify'],
            'data' => ['required', 'array'],
        ]);

        $data = $this->destination($request, $request->type);
        $integration = $project->integrations()->create([
            'name' => $request->name,
            'type' => $request->type,
            'data' => $data,
            'is_enabled' => true,
        ]);

        // Automatically attach to all existing alert rules for ease of use
        $rules = $project->alertRules()->get();
        foreach ($rules as $rule) {
            $rule->integrations()->attach($integration->id);
        }

        return back()->with('success', 'Integration added successfully.');
    }

    public function update(Request $request, Team $current_team, Project $project, Integration $integration)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'is_enabled' => ['required', 'boolean'],
            'data' => ['sometimes', 'array'],
            'data.*' => ['nullable', 'string', 'max:4096'],
        ]);

        $integration->update([
            'name' => $request->name,
            'is_enabled' => $request->is_enabled,
            'data' => $this->destination($request, $integration->type, $integration->data ?? []),
        ]);

        return back()->with('success', 'Integration updated successfully.');
    }

    private function destination(Request $request, string $type, array $stored = []): array
    {
        $fields = match ($type) {
            'slack', 'discord' => ['webhook_url' => 'url:http,https'],
            'webhook' => ['url' => 'url:http,https'],
            'email' => ['email' => 'email'],
            'telegram' => ['bot_token' => 'string', 'chat_id' => 'string'],
            'gotify' => ['server_url' => 'url:http,https', 'app_token' => 'string'],
            default => throw ValidationException::withMessages(['data' => 'Unsupported integration.']),
        };

        $changes = array_filter($request->input('data', []), fn ($value) => filled($value));
        if ($type === 'gotify' && isset($changes['server_url'])
            && $changes['server_url'] !== ($stored['server_url'] ?? null) && ! isset($changes['app_token'])) {
            throw ValidationException::withMessages(['data.app_token' => 'Enter a new app token when changing the server.']);
        }

        $data = array_replace($stored, array_intersect_key($changes, $fields));
        $rules = [];
        foreach ($fields as $field => $format) {
            $rules["data.$field"] = ['required', 'string', 'max:4096', $format];
        }
        validator(['data' => $data], $rules)->validate();

        return $data;
    }

    public function destroy(Team $current_team, Project $project, Integration $integration)
    {
        $integration->delete();

        return back()->with('success', 'Integration removed successfully.');
    }

    public function test(Request $request, Team $current_team, Project $project, Integration $integration)
    {
        try {
            app(IntegrationService::class)->send(
                $integration,
                '✅ Test Connection',
                'This is a test notification from Laraowl to verify your integration settings.'
            );

            if ($integration->status === 'failing') {
                return back()->withErrors(['integration' => 'Test notification could not be sent.']);
            }

            return back()->with('success', 'Test notification sent successfully.');
        } catch (\Exception $e) {
            return back()->withErrors(['integration' => 'Test notification could not be sent.']);
        }
    }
}
