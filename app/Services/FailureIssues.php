<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Illuminate\Support\Facades\DB;

final class FailureIssues
{
    public static function terminal(array $data): bool
    {
        if (($data['will_retry'] ?? false) === true || ($data['final'] ?? true) === false) {
            return false;
        }
        $status = $data['status_code'] ?? null;

        return match ($data['t'] ?? null) {
            'request' => is_numeric($status) && (int) $status == $status && $status >= 500 && $status <= 599,
            'job-attempt', 'scheduled-task' => ($data['status'] ?? null) === 'failed',
            'command' => is_int($data['exit_code'] ?? null) && $data['exit_code'] !== 0,
            default => false,
        };
    }

    public static function expected(Project $project, array $data): bool
    {
        if (($data['expected_failure'] ?? false) === true) {
            return true;
        }
        $key = match ($data['t']) {
            'exception' => $data['class'] ?? null,
            'request' => isset($data['route_name'], $data['status_code']) && is_string($data['route_name']) && is_numeric($data['status_code'])
                ? $data['route_name'].'@'.$data['status_code'] : null,
            default => $data['name'] ?? null,
        };

        return is_string($key) && $key !== '' && in_array($key,
            (array) ($project->settings['expected_failures'][$data['t']] ?? []), true);
    }

    private static function digest(array $fields): string
    {
        return hash('sha256', json_encode($fields, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    private static function identity(array $data): array
    {
        $scope = [$data['environment'] ?? '', $data['service_name'] ?? ''];
        $id = $data['execution_id'] ?? $data['attempt_id'] ?? null;
        $execution = is_scalar($id) && (string) $id !== '' ? self::digest([(string) $id]) : null;
        $trace = $data['trace_id'] ?? null;
        $trace = is_string($trace) && preg_match('/^[a-f0-9]{32}$/iD', $trace) && trim($trace, '0') !== '' ? strtolower($trace) : null;

        return [$scope, $trace, $execution];
    }

    // Prefer exception diagnostics regardless of wire order. Keep the request
    // in the trace without turning it into a second exception occurrence.
    public static function paired(array $records): array
    {
        $exceptions = $failures = $paired = [];
        foreach ($records as $index => $data) {
            $exception = ($data['t'] ?? null) === 'exception';
            if (! $exception && ! self::terminal($data)) {
                continue;
            }
            [$scope, $trace, $execution] = self::identity($data);
            if (! $trace && ! $execution) {
                continue;
            }
            $key = self::digest([$scope, $trace ?? $execution]);
            if ($exception) {
                $exceptions[$key][$execution ?? ''] = true;
            } else {
                $failures[$index] = [$key, $execution];
            }
        }
        foreach ($failures as $index => [$key, $execution]) {
            if (isset($exceptions[$key]) && (! $execution || isset($exceptions[$key]['']) || isset($exceptions[$key][$execution]))) {
                $paired[$index] = true;
            }
        }

        return $paired;
    }

    // Always called inside the ingest transaction. A trace may span multiple
    // executions, so two known, distinct execution IDs must never be paired.
    public static function record(Project $project, Record $record, ?string $group, ?string $root, callable $exception): void
    {
        $data = $record->payload;
        $kind = $record->type === 'exception' ? 'exception' : 'failure';
        [$scope, $trace, $execution] = self::identity($data);
        $query = null;
        if ($trace || $execution) {
            $key = ['project_id' => $project->id, 'operation' => self::digest([$scope, $trace ?? $execution])];
            $values = ['execution' => $execution, 'kind' => $kind, 'created_at' => now()];
            DB::table('failure_links')->insertOrIgnore($key + $values);
            $query = DB::table('failure_links')->where($key);
            $prior = $query->lockForUpdate()->first();
            if ($prior && $prior->issue_id && $prior->kind !== $kind
                && (! $execution || ! $prior->execution || $execution === $prior->execution)
                && $prior->created_at >= now()->subDay()->toDateTimeString()) {
                if ($kind === 'exception') {
                    $record->update(['issue_id' => $prior->issue_id]);
                }
                $query->delete();

                return;
            }
        }

        if ($kind === 'exception') {
            $issue = $exception($project, $record, $group, $root);
        } else {
            $code = (int) ($data['status_code'] ?? $data['exit_code'] ?? 0);
            $type = $record->type;
            $label = $type === 'request' ? ($data['route_name'] ?? $data['route_path'] ?? '')
                : ($data['name'] ?? $data['command'] ?? '');
            $label = is_string($label) ? explode('?', $label, 2)[0] : '';
            $method = in_array($data['method'] ?? null, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'], true) ? $data['method'] : 'HTTP';
            $title = match ($type) {
                'request' => "HTTP $code · $method request failed",
                'job-attempt' => 'Job failed',
                'scheduled-task' => 'Scheduled task failed',
                'command' => "Command failed · exit $code",
            };
            $hash = self::digest(['failure', $scope, $type, $method, $code, $label]);
            // Keep arbitrary URLs, command arguments and input out of issue text.
            $safe = preg_match('~^[a-zA-Z_][a-zA-Z0-9_.:\\\\-]{0,119}$~D', $label)
                && ! preg_match('/token|secret|password|bearer|owl_ing_|[a-z0-9]{32}/i', $label);
            $issue = app(IssueImpact::class)->record($project, $record, $hash, null,
                'failure', $title, $safe ? $label : 'See the related trace for details.');
        }
        if ($query) {
            $query->update($values + ['issue_id' => $issue->id]);
        }
    }
}
