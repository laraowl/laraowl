<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class LimitIngestPayload
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->is('api/ingest', 'api/records')) {
            return $next($request);
        }

        $encoding = strtolower(trim((string) $request->header('Content-Encoding')));
        if (! in_array($encoding, ['', 'identity'], true)) {
            return response()->json(['message' => 'Unsupported content encoding.'], 415);
        }

        $bytes = max(1, (int) config('laraowl.intake.max_bytes'));
        if ((int) $request->header('Content-Length') > $bytes || strlen($request->getContent()) > $bytes) {
            return response()->json(['message' => 'Ingest payload is too large.'], 413);
        }

        return $next($request);
    }
}
