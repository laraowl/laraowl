<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class SetTeamUrlDefaults
{
    /**
     * Set the default URL parameters for team-based routes.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Overwrite all defaults, including guest requests on a reused worker.
        $currentTeam = $request->user()?->currentTeam;
        URL::defaults([
            'current_team' => $currentTeam?->slug,
            'team' => $currentTeam?->slug,
            'project' => $currentTeam?->projects()->first()?->slug,
        ]);

        return $next($request);
    }
}
