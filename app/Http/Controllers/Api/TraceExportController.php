<?php

namespace App\Http\Controllers\Api;

use App\Services\DeliveryInbox;
use App\Services\IngestKeys;
use App\Support\OtlpProto;
use App\Support\SpanDecoder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use JsonException;
use LengthException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class TraceExportController
{
    public function __invoke(Request $request, DeliveryInbox $inbox): Response
    {
        abort_unless(config('laraowl.otlp.enabled'), 404);
        $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
        $json = $type === 'application/json';
        if (! $json && $type !== 'application/x-protobuf') {
            return response()->json(['code' => 3, 'message' => 'Unsupported trace format.'], 415);
        }
        $project = IngestKeys::resolve($request->header('X-Laraowl-Token') ?? $request->bearerToken() ?? '');
        if (! $project) {
            return $this->reply($json, 401, 16, 'Invalid ingestion key.');
        }
        $rate = 'otlp:'.$project->id;
        if (! RateLimiter::attempt($rate, (int) config('laraowl.otlp.per_minute'), fn () => true, 60)) {
            return $this->reply($json, 429, 8, 'Trace intake busy.')->header('Retry-After', (string) max(1, RateLimiter::availableIn($rate)));
        }
        $body = $request->getContent();
        $max = config('laraowl.intake.max_bytes');
        $encoding = strtolower(trim((string) $request->header('Content-Encoding')));
        try {
            if (strlen($body) > $max) {
                throw new LengthException;
            }
            if ($encoding === 'gzip') {
                $body = $this->expand($body, $max);
            } elseif (! in_array($encoding, ['', 'identity'], true)) {
                return $this->reply($json, 415, 3, 'Unsupported content encoding.');
            }
            if ($json && ! str_starts_with(ltrim($body), '{')) {
                throw new InvalidArgumentException;
            }
            $data = $json ? json_decode($body, true, 32, JSON_THROW_ON_ERROR) : (new OtlpProto)->decode($body);
            [$records,$count] = (new SpanDecoder)->records($data);
            if (! $records && $count) {
                return $this->reply($json, 400, 3, 'No valid spans.');
            }
            if ($records) {
                $inbox->accept($project, $records);
            }

            return $this->reply($json, 200, $count, $count ? 'Invalid spans omitted.' : '');
        } catch (LengthException) {
            return $this->reply($json, 413, 8, 'Trace export exceeds limits.');
        } catch (InvalidArgumentException|JsonException|ConflictHttpException) {
            return $this->reply($json, 400, 3, 'Invalid trace export.');
        } catch (QueryException) {
            return $this->reply($json, 503, 14, 'Storage unavailable.')->header('Retry-After', '5');
        }
    }

    private function expand(string $raw, int $max): string
    {
        $stream = inflate_init(ZLIB_ENCODING_GZIP);
        $out = '';
        for ($i = 0; $i < strlen($raw); $i += 1024) {
            $chunk = @inflate_add($stream, substr($raw, $i, 1024), $i + 1024 >= strlen($raw) ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
            if ($chunk === false) {
                throw new InvalidArgumentException;
            }
            if (strlen($out) + strlen($chunk) > $max) {
                throw new LengthException;
            }
            $out .= $chunk;
            if (inflate_get_status($stream) === ZLIB_STREAM_END) {
                break;
            }
        }
        if (inflate_get_status($stream) !== ZLIB_STREAM_END || inflate_get_read_len($stream) !== strlen($raw)) {
            throw new InvalidArgumentException;
        }

        return $out;
    }

    private function reply(bool $json, int $status, int $count, string $message): Response
    {
        if (! $json) {
            return response(OtlpProto::reply($count, $message, $status !== 200), $status, ['Content-Type' => 'application/x-protobuf']);
        }
        $body = $status !== 200 ? ['code' => $count, 'message' => $message] : ($count ? ['partialSuccess' => ['rejectedSpans' => (string) $count, 'errorMessage' => $message]] : (object) []);

        return response()->json($body, $status);
    }
}
