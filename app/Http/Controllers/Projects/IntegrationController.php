<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Integration;
use App\Models\Project;
use App\Models\Team;
use App\Services\IntegrationService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class IntegrationController extends Controller
{
    public function store(Request $request, Team $current_team, Project $project)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'in:slack,discord,telegram,webhook,email,gotify'],
            'data' => ['required', 'array'],
        ]);

        $data = $this->destination($request, $request->type);
        $project->integrations()->create([
            'name' => $request->name,
            'type' => $request->type,
            'data' => $data,
            'is_enabled' => true,
        ]);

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
        if (config('laraowl.managed_mail') && $type === 'email') {
            throw ValidationException::withMessages(['type' => 'Use personal email preferences.']);
        }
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
