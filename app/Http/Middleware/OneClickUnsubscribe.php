<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class OneClickUnsubscribe
{
    public function handle(Request $request, Closure $next): Response
    {
        // Mail providers submit a signed form without a browser session or cookies.
        abort_unless($request->getContentTypeFormat() === 'form', 415);
        abort_unless($request->post('List-Unsubscribe') === 'One-Click', 400);

        $response = $next($request);

        return $response->isSuccessful()
            ? response()->noContent(204, ['Cache-Control' => 'no-store'])
            : $response;
    }
}
