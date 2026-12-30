<?php

namespace App\Http\Middleware;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\UpdateService;
use App\Support\CloudPromotion;
use App\Support\Version;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $user,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'currentTeam' => function () use ($request, $user) {
                $team = $request->route('current_team');
                if (is_string($team)) {
                    $team = Team::where('slug', $team)->first();
                }

                $team = $team instanceof Team ? $team : $user?->currentTeam;
                if (! $user || ! $team) {
                    return null;
                }

                $navigation = $user->toUserTeam($team);
                $offer = CloudPromotion::forRole($navigation->role, $request->routeIs('project.storage'));

                return $offer ? [...(array) $navigation, 'cloudPromotion' => $offer] : $navigation;
            },
            'teams' => fn () => $user?->toUserTeams(includeCurrent: true) ?? [],
            'projects' => function () use ($user) {
                if (! $user) {
                    return [];
                }

                $teamIds = $user->teams()->pluck('teams.id');

                return Project::whereIn('team_id', $teamIds)
                    ->get(['id', 'team_id', 'name', 'slug']) ?? [];
            },
            'currentProject' => function () use ($request, $user) {
                $teamParam = $request->route('current_team');
                $team = null;
                if ($teamParam instanceof Team) {
                    $team = $teamParam;
                } elseif (is_string($teamParam)) {
                    $team = Team::where('slug', $teamParam)->first();
                }

                $team = $team ?: $user?->currentTeam;

                $projectParam = $request->route('project');
                if ($projectParam instanceof Project) {
                    return $this->projectNavigationPayload($projectParam);
                }

                if (is_string($projectParam)) {
                    $project = $team?->projects()->where('slug', $projectParam)->first();

                    return $project ? $this->projectNavigationPayload($project) : null;
                }

                $project = $team?->projects()->first();

                return $project ? $this->projectNavigationPayload($project) : null;
            },
            'period' => fn () => $request->query('period', '1h'),
            'from' => fn () => $request->query('from'),
            'to' => fn () => $request->query('to'),
            'version' => Version::current(),
            'update' => fn () => $this->pendingUpdate($user),
            'flash' => [
                'mcpToken' => fn () => $request->routeIs('mcp-tokens.index') ? $request->session()->pull('mcpToken') : null,
            ],
        ];
    }

    /**
     * Keep the globally shared project prop small. A full Eloquent model can
     * carry loaded attributes/relations and is serialized on every Inertia
     * response, including the dashboard.
     */
    protected function projectNavigationPayload(Project $project): array
    {
        return $project->only([
            'id',
            'team_id',
            'name',
            'slug',
            'uptime_monitoring_enabled',
        ]);
    }

    /**
     * Get the release this instance should update to, for the operator.
     *
     * Only the instance operator is shown the update banner, since nobody else
     * can act on it. This reads from cache only and never blocks the request.
     *
     * @return array{version: string, name: string, url: string, notes: string|null, publishedAt: string|null}|null
     */
    protected function pendingUpdate(?User $user): ?array
    {
        if (! $user?->isInstanceOperator()) {
            return null;
        }

        return app(UpdateService::class)->pendingUpdate()?->toArray();
    }
}
