<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Models\Team;
use Illuminate\Support\Str;

class CreateProject
{
    /**
     * Create a project with its default email integration and default alert rules.
     */
    public function handle(Team $team, string $name, ?string $url, string $alertEmail): Project
    {
        $project = $team->projects()->make([
            'name' => $name,
            'url' => $url,
            'api_token' => Str::random(32),
            'uptime_check_interval' => 60,
        ]);

        // New projects use only explicitly issued ingestion keys.
        $project->legacy_token_revoked_at = now();
        $project->save();

        $integration = config('laraowl.managed_mail') ? null : $project->integrations()->create([
            'name' => 'Default Email',
            'type' => 'email',
            'data' => ['email' => $alertEmail],
            'is_enabled' => true,
        ]);

        foreach ($this->defaultAlertRules() as $ruleData) {
            $rule = $project->alertRules()->create($ruleData + ['is_enabled' => true]);
            if ($integration && ($ruleData['settings']['email_enabled'] ?? true)) {
                $rule->integrations()->attach($integration->id);
            }
        }

        return $project;
    }

    /**
     * @return array<int, array{name: string, event_type: string, settings: array<string, mixed>}>
     */
    protected function defaultAlertRules(): array
    {
        return [
            [
                'name' => 'Vulnerable dependency',
                'event_type' => 'vulnerable_dependency',
                'settings' => ['inbox_enabled' => true, 'email_enabled' => false],
            ],
            [
                'name' => 'Critical Exceptions',
                'event_type' => 'new_exception',
                'settings' => ['min_priority' => 'critical'],
            ],
            [
                'name' => 'Unusual performance and error rates',
                'event_type' => 'performance_anomaly',
                'settings' => ['throttle_period' => 900],
            ],
            [
                'name' => 'Site DOWN Alert',
                'event_type' => 'uptime_down',
                'settings' => ['frequency' => 'immediate'],
            ],
            [
                'name' => 'Error Spike Detected',
                'event_type' => 'error_spike',
                'settings' => ['spike_threshold' => 50, 'spike_window' => 5],
            ],
            [
                'name' => 'Background Job Failed',
                'event_type' => 'job_failed',
                'settings' => ['throttle_period' => 900],
            ],
            [
                'name' => 'Missed heartbeat',
                'event_type' => 'heartbeat_failed',
                'settings' => ['frequency' => 'immediate'],
            ],
        ];
    }
}
