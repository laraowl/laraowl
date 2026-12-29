<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Team;
use App\Services\Dependencies\Overview;
use App\Services\IssueContext;
use App\Services\IssueService;
use App\Services\Releases;
use App\Services\SecurityActivity;
use App\Support\ExceptionTrace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'priority' => 'nullable|in:critical,high,medium,low,none',
            'status' => 'sometimes|in:open,all,unassigned,mine,resolved,ignored',
            'type' => 'sometimes|in:security',
            'search' => 'nullable|string|max:250',
        ]);

        $filters += ['status' => 'open'];

        return Inertia::render('projects/issues/index', [
            'chartContext' => fn () => ['releases' => Releases::markers($project)],
            'canBulkEdit' => $request->user()->can('manage', $project),
            'issues' => $this->issueService->getPaginatedIssues($project, $filters),
            'filters' => $filters,
            'counts' => $this->issueService->getIssueCounts($project, $filters),
            'performance' => $this->issueService->getPerformanceStats($project, $filters),
            'team_members' => $current_team->members,
        ]);
    }

    /**
     * Display the specified issue.
     */
    public function muteDependency(Request $request, Team $current_team, Project $project, Issue $issue)
    {
        abort_unless((int) $project->team_id === (int) $current_team->id && (int) $issue->project_id === (int) $project->id, 404);
        $data = $request->validate(['days' => 'required|integer|in:1,7,30', 'reason' => 'required|string|max:180']);
        $updated = DB::table('dependency_findings')->where('project_id', $project->id)->where('issue_id', $issue->id)->whereNull('resolved')
            ->update(['muted_until' => now()->addDays((int) $data['days']), 'reason' => $data['reason']]);
        abort_unless($updated, 404);
        $issue->activities()->create(['type' => 'comment', 'user_id' => $request->user()->id, 'content' => 'Muted for '.$data['days'].' days. '.$data['reason']]);

        return back();
    }

    public function securityActivity(Request $request, Team $current_team, Project $project, Issue $issue): JsonResponse
    {
        abort_unless((int) $project->team_id === (int) $current_team->id, 404);
        $input = $request->validate(['before' => ['sometimes', 'integer', 'min:1']]);
        $activity = SecurityActivity::read($project, $issue, (int) ($input['before'] ?? 0), $request->user()->can('manage', $project));

        return response()->json($activity)->header('Cache-Control', 'private, no-store');
    }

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

        $context = IssueContext::forIssue($project, $issue, $issue->records->first());
        $since = now()->startOfDay()->subDays(13);

        return Inertia::render('projects/issues/show', [
            'dependency' => Overview::detail($project, $issue),
            'canManageSecurity' => auth()->user()?->can('manage', $project) ?? false,
            'diagnostics' => $context,
            'chartContext' => [
                'releases' => Releases::markers($project, $since, now()),
                'previous' => ['count' => $context['previousCount']],
                'baseline' => $since->copy()->subDays(14)->toDateString().' – '.$since->copy()->subDay()->toDateString(),
            ],
            'releaseInfo' => Releases::issue($project, $issue),
            'related' => $related,
            'issue' => $issue,
            'team_members' => $current_team->members,
        ]);
    }

    /**
     * Update the specified issue (status, priority, assignment).
     */
    public function bulkStatus(Request $request, Team $current_team, Project $project): RedirectResponse
    {
        abort_unless((int) $project->team_id === (int) $current_team->id, 404);
        $input = $request->validate([
            'numbers' => 'required|array|min:1|max:20',
            'numbers.*' => 'integer|min:1|distinct',
            'status' => 'required|in:open,resolved,ignored',
        ]);
        DB::transaction(function () use ($input, $project) {
            $issues = $project->issues()->whereIn('issue_number', $input['numbers'])->orderBy('id')->lockForUpdate()->get();
            abort_unless($issues->count() === count($input['numbers']), 404);
            foreach ($issues as $issue) {
                if ($issue->status !== $input['status']) {
                    $this->issueService->updateIssue($issue, ['status' => $input['status']]);
                }
            }
        }, 3);

        return back()->with('success', 'Issue statuses updated.');
    }

    public function update(Request $request, Team $current_team, Project $project, Issue $issue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'sometimes|string|in:open,resolved,ignored',
            'fixed_release' => ['nullable', 'prohibited_unless:status,resolved', 'string', 'size:64',
                Rule::exists('project_releases', 'identity')->where('project_id', $project->id)
                    ->where('scope', DB::table('project_releases')->where('project_id', $project->id)
                        ->where('identity', $issue->last_release)->value('scope') ?? '')],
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
