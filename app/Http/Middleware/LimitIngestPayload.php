<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Response;

final class LimitIngestPayload
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! $request->is('api/ingest', 'api/records')) {
            return $next($request);
        }

        $encoding = strtolower(trim((string) $request->header('Content-Encoding')));
        $gzip = $encoding === 'gzip' && $request->is('api/records') && $request->isJson();
        if (! $gzip && ! in_array($encoding, ['', 'identity'], true)) {
            return response()->json(['message' => 'Unsupported content encoding.'], 415);
        }

        $bytes = max(1, (int) config('laraowl.intake.max_bytes'));
        if ((int) $request->header('Content-Length') > $bytes || strlen($request->getContent()) > $bytes) {
            return response()->json(['message' => 'Ingest payload is too large.'], 413);
        }

        if ($gzip) {
            // Limit the expanded JSON as well as the bytes on the wire.
            $raw = $request->getContent();
            $stream = inflate_init(ZLIB_ENCODING_GZIP);
            $json = '';
            for ($i = 0; $i < strlen($raw); $i += 1024) {
                $part = @inflate_add($stream, substr($raw, $i, 1024), $i + 1024 >= strlen($raw) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                if ($part === false) {
                    return response()->json(['message' => 'Invalid gzip body.'], 400);
                }
                if (strlen($json) + strlen($part) > $bytes) {
                    return response()->json(['message' => 'Ingest payload is too large.'], 413);
                }
                $json .= $part;
                if (inflate_get_status($stream) === ZLIB_STREAM_END) {
                    break;
                }
            }
            if (inflate_get_status($stream) !== ZLIB_STREAM_END || inflate_get_read_len($stream) !== strlen($raw)) {
                return response()->json(['message' => 'Invalid gzip body.'], 400);
            }
            $input = json_decode($json, true, 64);
            if (! is_array($input) || $input === []) {
                return response()->json(['message' => 'Invalid ingest structure.'], 422);
            }
            $request->request = new InputBag($input);
            $request->setJson($request->request);
        }

        return $next($request);
    }
}
