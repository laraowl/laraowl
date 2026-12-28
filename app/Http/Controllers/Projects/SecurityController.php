<?php

namespace App\Http\Controllers\Projects;

use App\Models\Issue;
use App\Models\Project;
use App\Models\Team;
use App\Services\IssueService;
use App\Services\SecurityPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SecurityController
{
    public function legacy(Team $current_team, Project $project, ?string $hash = null)
    {
        return redirect()->route('issues', [$current_team, $project, 'type' => 'security', 'status' => 'all']);
    }

    public function settings(Request $request, Team $current_team, Project $project)
    {
        $data = $request->validate([
            'sensitivity' => ['required', 'in:balanced,strict,conservative,shadow'],
            'recovery_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'notifications' => ['required', 'boolean'],
            'disabled_rules' => ['present', 'array', 'max:32'],
            'disabled_rules.*' => ['string', 'distinct', Rule::in(array_keys(SecurityPolicy::RULES))],
        ]);
        $data['notifications'] = (bool) $data['notifications'];
        $data['recovery_minutes'] = (int) $data['recovery_minutes'];
        DB::transaction(function () use ($project, $data) {
            $p = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $p->update(['settings' => array_replace($p->settings ?? [], ['security' => $data])]);
        });

        return back();
    }

    public function falsePositive(Request $request, Team $current_team, Project $project, Issue $issue)
    {
        abort_unless($issue->project_id == $project->id && $issue->type === 'security', 404);
        $data = $request->validate(['scope' => 'required|in:issue,route,field', 'days' => 'required|integer|in:1,7,30']);
        DB::transaction(function () use ($project, $issue, $data, $request) {
            $p = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $issue = $p->issues()->whereKey($issue->id)->lockForUpdate()->firstOrFail();
            $targets = SecurityPolicy::targets($issue->hash, $issue->security_context ?? []);
            $scope = $data['scope'];
            abort_unless(isset($targets[$scope]), 422, 'Scope unavailable for this issue.');
            $settings = $p->settings ?? [];
            $active = array_filter($settings['security_exceptions'] ?? [], fn ($until) => $until > now()->timestamp);
            $until = now()->addDays((int) $data['days']);
            $active[$targets[$scope]] = $until->timestamp;
            abort_if(count($active) > 250, 422, 'Too many active exclusions.');
            $settings['security_exceptions'] = $active;
            $p->update(['settings' => $settings]);
            app(IssueService::class)->updateIssue($issue, ['status' => 'resolved']);
            $issue->activities()->create(['type' => 'false_positive', 'user_id' => $request->user()->id,
                'content' => 'Marked as a false positive. Scope '.$scope.' until '.$until->toIso8601String().'.']);
        }, 3);

        return back();
    }
}
