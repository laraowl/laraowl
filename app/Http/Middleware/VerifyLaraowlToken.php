<?php

namespace App\Http\Middleware;

use App\Services\IngestKeys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyLaraowlToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->header('X-Laraowl-Token') ?? $request->bearerToken();

        if (! $token) {
            abort(401, 'API Token is missing.');
        }

        $project = IngestKeys::resolve($token);

        if (! $project) {
            abort(401, 'Invalid API Token.');
        }

        $request->attributes->set('project', $project);

        return $next($request);
    }
}
