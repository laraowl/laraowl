<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Services\RequestFeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LiveRequestController extends Controller
{
    public function __construct(protected RequestFeedService $requestFeed) {}

    /**
     * Every request the project received, in one live view.
     */
    public function index(Request $request, Team $current_team, Project $project): Response
    {
        $period = $request->query('period', '1h');
        $from = $request->query('from');
        $to = $request->query('to');
        $filters = $this->requestFeed->filters($request->only(['status', 'method', 'search', 'user']));

        return Inertia::render('projects/requests/live', [
            'as_of' => now()->timestamp,
            ...$this->requestFeed->page($project, $filters, $period, $from, $to),
            'filters' => $filters,
            'period' => $period,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * Requests newer than `since` for the live view, or the page after `cursor`.
     *
     * With both, `cursor` pages on through the requests newer than `since`.
     */
    public function feed(Request $request, Team $current_team, Project $project): JsonResponse
    {
        $period = $request->query('period', '1h');
        $from = $request->query('from');
        $to = $request->query('to');
        $filters = $this->requestFeed->filters($request->only(['status', 'method', 'search', 'user']));
        $since = $request->integer('since');
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) ? $cursor : null;

        $now = now()->timestamp;
        $data = $since > 0
            ? $this->requestFeed->poll($project, $filters, $period, $from, $to, min($since, $now), $cursor, $now)
            : $this->requestFeed->page($project, $filters, $period, $from, $to, $cursor);

        return response()->json($data + ['as_of' => $now])->header('Cache-Control', 'private, no-store');
    }
}
