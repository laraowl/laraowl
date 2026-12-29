<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class IssueService
{
    /**
     * Get paginated issues with advanced filters.
     */
    public function getPaginatedIssues(Project $project, array $filters = []): LengthAwarePaginator
    {
        $status = $filters['status'] ?? 'open';

        $query = $this->matchingIssues($project, $filters)
            ->with(['assignee', 'project'])
            ->withCount('records')
            ->when($status !== 'all' && $status !== 'unassigned' && $status !== 'mine', function ($q) use ($status) {
                return $q->where('status', $status);
            })
            ->when($status === 'unassigned', function ($q) {
                return $q->where('status', 'open')->whereNull('assigned_to');
            })
            ->when($status === 'mine', function ($q) {
                return $q->where('status', 'open')->where('assigned_to', auth()->id());
            });

        return $query->latest('last_seen_at')->latest('id')->paginate(20)->appends($filters)
            ->through(fn (Issue $issue) => $issue->makeHidden('id'));
    }

    /**
     * Get real performance metrics for the project.
     */
    public function getPerformanceStats(Project $project, array $filters = []): array
    {
        $total = $this->matchingIssues($project, $filters)->count();
        $resolved = $this->matchingIssues($project, $filters)->where('status', 'resolved')->count();
        $driver = DB::connection()->getDriverName();

        $resolutionRate = $total > 0 ? round(($resolved / $total) * 100, 1) : 0;
        $avgResolutionExpression = match ($driver) {
            'pgsql' => 'AVG(EXTRACT(EPOCH FROM (resolved_at - created_at))) as avg_time',
            'sqlite' => 'AVG((julianday(resolved_at) - julianday(created_at)) * 86400) as avg_time',
            default => 'AVG(TIMESTAMPDIFF(SECOND, created_at, resolved_at)) as avg_time',
        };

        $avgResolutionTime = $this->matchingIssues($project, $filters)
            ->whereNotNull('resolved_at')
            ->select(DB::raw($avgResolutionExpression))
            ->first()
            ->avg_time ?? 0;

        return [
            'resolution_rate' => $resolutionRate,
            'avg_resolution_time' => round($avgResolutionTime / 3600, 1), // in hours
            'total_resolved' => $resolved,
            'open_issues' => $this->matchingIssues($project, $filters)->where('status', 'open')->count(),
            'daily_trend' => $this->matchingIssues($project, $filters)
                ->select(DB::raw('DATE(COALESCE(last_seen_at, created_at)) as date'), DB::raw('count(*) as count'))
                ->orderBy('date')
                ->groupBy('date')
                ->get(),
        ];
    }

    /**
     * Update issue attributes and log activity.
     */
    public function updateIssue(Issue $issue, array $data): Issue
    {
        return DB::transaction(function () use ($issue, $data) {
            $issue = Issue::whereKey($issue->id)->lockForUpdate()->firstOrFail();

            return $this->applyUpdate($issue, $data);
        }, 3);
    }

    private function applyUpdate(Issue $issue, array $data): Issue
    {
        if (($data['status'] ?? null) === 'resolved') {
            $issue->fixed_release = $data['fixed_release'] ?? null;
        }
        unset($data['fixed_release']);
        $oldStatus = $issue->status;
        $oldPriority = $issue->priority;
        $oldAssignee = $issue->assigned_to;

        if (isset($data['priority'])) {
            $issue->manual_priority = $data['priority'] !== 'none';
        }
        if (isset($data['status']) && $oldStatus !== $data['status']) {
            $issue->resolved_at = $data['status'] === 'resolved' ? now() : null;
        }
        $issue->update($data);

        // Track Status Change
        if (isset($data['status']) && $oldStatus !== $data['status']) {
            $this->logActivity($issue, 'status_change', "changed status from {$oldStatus} to {$data['status']}", ['from' => $oldStatus, 'to' => $issue->status]);
            if ($data['status'] !== 'open') {
                app(AlertService::class)->closeIssue($issue);
            }
        }

        // Track Assignee Change
        if (array_key_exists('assigned_to', $data) && (int) $oldAssignee !== (int) $data['assigned_to']) {
            $newAssigneeId = $data['assigned_to'];
            $assigneeName = 'Unassigned';

            if ($newAssigneeId) {
                $user = User::find($newAssigneeId);
                $assigneeName = $user ? $user->name : 'Unknown User';
            }

            $this->logActivity($issue, 'assignment', "assigned this issue to {$assigneeName}");
        }

        // Track Priority Change
        if (isset($data['priority']) && $oldPriority !== $data['priority']) {
            $this->logActivity($issue, 'priority_change', "changed priority from {$oldPriority} to {$data['priority']}");
        }

        return $issue;
    }

    /**
     * Add a comment to an issue.
     */
    public function addComment(Issue $issue, string $content): void
    {
        $this->logActivity($issue, 'comment', $content);
    }

    /**
     * Internal helper to record activity.
     */
    protected function logActivity(Issue $issue, string $type, string $content, ?array $metadata = null): void
    {
        $issue->activities()->create([
            'user_id' => auth()->id(),
            'type' => $type,
            'content' => $content, 'metadata' => $metadata,
        ]);
    }

    private function matchingIssues(Project $project, array $filters)
    {
        $query = $project->issues();

        return $query
            ->when($filters['priority'] ?? null, fn ($q, $priority) => $q->where('priority', $priority))
            ->when(($filters['type'] ?? null) === 'security', fn ($q) => $q->where('type', 'security'))
            ->when(isset($filters['search']), function ($q) use ($filters) {
                if (preg_match('/^#([1-9][0-9]{0,17})$/', trim($filters['search']), $match)) {
                    return $q->where('issue_number', $match[1]);
                }

                return $q->where(function ($sq) use ($filters) {
                    $sq->where('title', 'like', '%'.$filters['search'].'%')
                        ->orWhere('message', 'like', '%'.$filters['search'].'%');
                });
            });
    }

    public function getIssueCounts(Project $project, array $filters = []): array
    {
        $query = $this->matchingIssues($project, $filters);
        $states = (clone $query)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $open = $query->where('status', 'open');

        return [
            'open' => (int) ($states['open'] ?? 0),
            'resolved' => (int) ($states['resolved'] ?? 0),
            'ignored' => (int) ($states['ignored'] ?? 0),
            'all' => (int) $states->sum(),
            'unassigned' => (clone $open)->whereNull('assigned_to')->count(),
            'mine' => auth()->id() ? (clone $open)->where('assigned_to', auth()->id())->count() : 0,
        ];
    }
}
