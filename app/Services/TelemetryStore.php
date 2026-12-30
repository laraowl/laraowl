<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TelemetryStore
{
    public static function hex(mixed $id, int $length = 32): ?string
    {
        if (! is_string($id)) {
            return null;
        }
        if ($length === 32 && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id)) {
            $id = str_replace('-', '', $id);
        }

        return strlen($id) === $length && ctype_xdigit($id) && trim($id, '0') !== '' ? strtolower($id) : null;
    }

    public function columns(array $data): array
    {
        $string = static fn ($v, $n) => is_string($v) && $v !== '' ? mb_substr($v, 0, $n) : null;
        $ns = static function ($value, int $factor): ?int {
            if (! is_numeric($value) || $value < 0 || $value > intdiv(PHP_INT_MAX, $factor)) {
                return null;
            }

            return $factor === 1 ? (int) $value : (int) round($value * $factor);
        };
        $native = in_array($data['t'] ?? '', ['request', 'outgoing-request', 'command', 'query', 'queued-job', 'job-attempt', 'scheduled-task', 'mail', 'notification', 'cache'], true);

        return [
            'trace_hex' => self::hex($data['trace_id'] ?? null),
            'span_hex' => self::hex($data['span'] ?? null, 16),
            'parent_hex' => self::hex($data['parent_span'] ?? null, 16),
            'service_name' => $string($data['service_name'] ?? null, 128),
            'environment_name' => $string($data['environment'] ?? null, 64),
            'release_name' => $string($data['deploy'] ?? null, 128),
            'duration_ns' => $native ? $ns($data['duration'] ?? null, 1000) : $ns($data['duration_ns'] ?? null, 1),
            'event_ns' => isset($data['event_ns']) ? $ns($data['event_ns'], 1) : $ns($data['timestamp'] ?? null, 1000000000),
        ];
    }

    public function freshEvents(int $projectId, array $records): array
    {
        $fresh = [];
        foreach (array_values($records) as $ordinal => $data) {
            $id = $data['event_id'] ?? null;
            if (! is_string($id) || $id === '') {
                $fresh[$ordinal] = $data;

                continue;
            }
            $key = ['project_id' => $projectId, 'identity' => hash('sha256', $id)];
            $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            if (DB::table('event_receipts')->insertOrIgnore($key + ['digest' => $digest, 'created_at' => now()]) === 1) {
                $fresh[$ordinal] = $data;
            } elseif (DB::table('event_receipts')->where($key)->sharedLock()->value('digest') !== $digest) {
                throw new ConflictHttpException('Event ID conflict.');
            }
        }

        return $fresh;
    }

    public function trace(Project $project, string $traceId, int $except = 0, int $after = 0): Collection
    {
        $hex = self::hex($traceId);

        return $project->records()->where(function ($q) use ($traceId, $hex) {
            $q->where('trace_id', $traceId);
            if ($hex) {
                $q->orWhere('trace_hex', $hex);
            }
        })->where('id', '!=', $except)->where('id', '>', $after)->orderBy('id')->limit(200)
            ->get(['id', 'type', 'payload', 'created_at', 'span_hex', 'parent_hex', 'duration_ns', 'service_name', 'fingerprint']);
    }

    public function timelineRequests(Project $project, ?int $id): Collection
    {
        return $project->records()->where('type', 'request')
            ->when($id !== null, fn ($query) => $query->whereKey($id))
            ->latest('id')->limit(40)
            ->get(['id', 'type', 'trace_id', 'payload', 'duration_ns', 'service_name']);
    }

    public function backfill(int $projectId, int $after, int $max): int
    {
        $rows = Record::where('project_id', $projectId)->where('id', '>', $after)->orderBy('id')->limit(min(500, max(1, $max)))->get(['id', 'payload']);
        DB::transaction(function () use ($rows, $projectId) {
            foreach ($rows as $row) {
                Record::where('project_id', $projectId)->whereKey($row->id)->update($this->columns($row->payload));
            }
        });

        return $rows->last()?->id ?? $after;
    }
}
