<?php

namespace App\Http\Middleware;

use App\Services\ThemeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    public function __construct(public ThemeService $themeService) {}

    /**
     * Handle an incoming request.
     *
     * Resets request-scoped theme memoization at the start of every request
     * (supporting long-running workers and multi-request tests). Root Blade
     * view variables are populated lazily by the `app` view composer so
     * Inertia XHR requests skip unnecessary CSS rendering.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->themeService->resetMemo();

        return $next($request);
    }
}
