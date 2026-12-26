<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Team;
use App\Services\IssueContext;
use App\Services\IssueService;
use App\Support\ExceptionTrace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class IssueController extends Controller
{
    protected IssueService $issueService;

    public function __construct(IssueService $issueService)
    {
        $this->issueService = $issueService;
    }

    /**
     * Display a listing of project issues.
     */
    public function index(Request $request, Team $current_team, Project $project): Response
    {
        $filters = $request->validate([
            'status' => 'sometimes|in:open,all,unassigned,mine,resolved,ignored',
            'search' => 'nullable|string|max:250',
        ]);

        return Inertia::render('projects/issues/index', [
            'issues' => $this->issueService->getPaginatedIssues($project, $filters),
            'filters' => array_merge(['status' => 'open'], $filters),
            'counts' => $this->issueService->getIssueCounts($project, $filters),
            'performance' => $this->issueService->getPerformanceStats($project),
            'team_members' => $current_team->members,
        ]);
    }

    /**
     * Display the specified issue.
     */
    public function show(Team $current_team, Project $project, Issue $issue): Response
    {
        $issue->load(['assignee', 'records' => fn ($q) => $q->latest('id')->limit(1), 'activities.user']);

        if ($record = $issue->records->first()) {
            $record->payload = ExceptionTrace::normalize(IssueContext::payload($record->payload));
        }

        $incident = $issue->records()->where('id', '>=', $issue->episode_start ?? 0)->whereNotNull('trace_hex');
        $issue->requests_count = $project->records()->where('type', 'request')
            ->whereIn('trace_hex', (clone $incident)->select('trace_hex'))->count();
        $traces = $incident->latest('id')->limit(20)->pluck('trace_hex')->unique();
        $related = $project->issues()->where('id', '!=', $issue->id)
            ->where(function ($q) use ($issue, $project, $traces) {
                $q->whereIn('id', $project->records()->whereIn('trace_hex', $traces)->whereNotNull('issue_id')->select('issue_id'));
                if ($issue->root_key) {
                    $q->orWhere('root_key', $issue->root_key);
                }
            })->latest('last_seen_at')->limit(6)->get(['issue_number', 'title', 'root_key', 'status'])
            ->map(fn ($other) => ['issue_number' => $other->issue_number, 'title' => $other->title, 'status' => $other->status,
                'reason' => $other->root_key && $other->root_key === $issue->root_key ? 'Same call site' : 'Shared trace']);

        $issue->makeHidden('id');
        $issue->records->makeHidden('issue_id');
        $issue->activities->makeHidden('issue_id');

        return Inertia::render('projects/issues/show', [
            'diagnostics' => fn () => IssueContext::forIssue($project, $issue, $issue->records->first()),
            'releaseInfo' => \App\Services\Releases::issue($project, $issue),
            'related' => $related,
            'issue' => $issue,
            'team_members' => $current_team->members,
        ]);
    }

    /**
     * Update the specified issue (status, priority, assignment).
     */
    public function update(Request $request, Team $current_team, Project $project, Issue $issue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:open,resolved,ignored',
            'fixed_release' => ['nullable', 'prohibited_unless:status,resolved', 'string', 'size:64',
                Rule::exists('project_releases','identity')->where('project_id',$project->id)
                    ->where('scope', \Illuminate\Support\Facades\DB::table('project_releases')->where('project_id',$project->id)
                        ->where('identity',$issue->last_release)->value('scope') ?? '')],
            'priority' => 'sometimes|string|in:none,low,medium,high,critical',
            'assigned_to' => ['sometimes', 'nullable', 'integer', Rule::exists('team_members', 'user_id')->where('team_id', $current_team->id)],
        ]);

        $this->issueService->updateIssue($issue, $validated);

        return back()->with('success', 'Issue updated successfully.');
    }

    /**
     * Add a comment/activity to the issue.
     */
    public function comment(Request $request, Team $current_team, Project $project, Issue $issue): RedirectResponse
    {
        $validated = $request->validate(['comment' => 'required|string']);

        $this->issueService->addComment($issue, $validated['comment']);

        return back()->with('success', 'Comment added.');
    }
}
