<?php

namespace App\Services;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Support\Collection;

final class SecurityActivity
{
    private const PAGE = 20;

    private const SAMPLE = 200;

    private const FIELDS = ['method', 'url', 'path', 'route_path', 'status_code', 'ip', 'user_agent', 'agent_family', 'timestamp', 'environment', 'service_name', '_security_scan_traces'];

    public static function read(Project $project, Issue $issue, int $before, bool $manage): array
    {
        abort_unless($issue->type === 'security' && (int) $issue->project_id === (int) $project->id, 404);
        $rows = self::rows($project, $issue, $before, $before ? self::PAGE + 1 : self::SAMPLE + 1);
        $page = $rows->take(self::PAGE);
        $data = [
            'items' => $page->map(fn ($r) => self::item($r, $manage))->values()->all(),
            'next' => $rows->count() > self::PAGE ? (string) $page->last()->id : null,
        ];
        if ($before) {
            return $data;
        }

        $latest = $rows->first();
        $traces = $latest->_security_scan_traces ?? [];
        if (is_string($traces)) {
            $traces = json_decode($traces, true);
        }
        $window = collect();
        if (is_array($traces)) {
            $traces = array_values(array_filter(array_slice($traces, -20), static fn ($t) => is_string($t) && preg_match('/^[a-f0-9]{32}$/D', $t)));
            if ($traces) {
                $window = self::rows($project, $issue, 0, 40, $traces)
                    ->filter(fn ($r) => (int) $r->status_code === 404 && $r->service_name === $latest->service_name && $r->environment === $latest->environment
                        && is_numeric($r->timestamp) && is_numeric($latest->timestamp) && abs($latest->timestamp - $r->timestamp) <= 60)
                    ->take(20)->values();
            }
        }
        $data['window'] = $window->map(fn ($r) => self::item($r, $manage))->all();
        $sample = $rows->take(self::SAMPLE)->concat($window)->unique('id')->map(fn ($r) => self::item($r, false));
        $groups = $sample->filter(fn ($r) => $r['path'] !== null)->groupBy('path');
        $data['summary'] = [
            'sample' => $sample->count(), 'limited' => $rows->count() > self::SAMPLE,
            'unique' => $groups->keys()->reject(fn ($path) => str_contains($path, '[hidden]'))->count(),
            'masked' => $sample->filter(fn ($r) => ! $r['path'] || str_contains($r['path'], '[hidden]'))->count(),
            'success' => $sample->whereBetween('status', [200, 299])->count(),
            'errors' => $sample->whereBetween('status', [500, 599])->count(),
            'paths' => $groups->map(fn ($group) => [
                'path' => $group->first()['path'], 'id' => $group->first()['id'],
                'statuses' => $group->pluck('status')->filter()->unique()->sort()->values()->all(),
                'count' => $group->count(),
            ])->sortByDesc('count')->values()->all(),
        ];

        return $data;
    }

    private static function rows(Project $project, Issue $issue, int $before, int $limit, array $traces = []): Collection
    {
        $query = $project->records()->where('type', 'request');
        if ($traces) {
            $query->whereIn('trace_hex', $traces);
        } else {
            $query->where('issue_id', $issue->id);
        }
        if ($before) {
            $query->where('id', '<', $before);
        }
        $fields = array_map(fn ($field) => "payload->$field as $field", self::FIELDS);

        return $query->toBase()->orderByDesc('id')->limit($limit)->get(['id', 'created_at', ...$fields]);
    }

    private static function item(object $row, bool $manage): array
    {
        $status = (int) $row->status_code;
        $agent = self::agent($row->agent_family ?: $row->user_agent);
        $time = is_numeric($row->timestamp) && $row->timestamp > 0 && $row->timestamp < 4102444800
            ? (int) $row->timestamp : strtotime($row->created_at.' UTC');

        return [
            'id' => (string) $row->id, 'time' => $time ?: null,
            'method' => in_array($row->method, ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD'], true) ? $row->method : 'HTTP',
            'path' => self::path($row->url) ?? self::path($row->path) ?? self::path($row->route_path),
            'status' => $status >= 100 && $status <= 599 ? $status : null,
            'ip' => $manage && filter_var($row->ip, FILTER_VALIDATE_IP) ? $row->ip : null,
            'agent' => $agent,
        ];
    }

    public static function agent(mixed $value): ?string
    {
        if (is_string($value)) {
            foreach (['Nikto', 'Googlebot', 'bingbot', 'curl', 'Wget', 'Postman', 'Edg', 'Firefox', 'Chrome', 'Safari'] as $family) {
                if (preg_match('~\b'.$family.'\b~i', substr($value, 0, 512))) {
                    return $family;
                }
            }
        }

        return null;
    }

    private static function path(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 2048) {
            return null;
        }
        $path = parse_url($value, PHP_URL_PATH);
        if (! is_string($path) || ! str_starts_with($path, '/') || str_contains($path, '//')) {
            return null;
        }
        $parts = [];
        foreach (explode('/', substr($path, 1)) as $part) {
            if (preg_match('~(?:code$|key$|sign[-_]?in|password|passwd|secret|token|signature|reset|verify|invite|oauth|webhook|otp|api[-_]?key|session|magic[-_]?link|bearer|owl_ing_|auth|callback|activate|confirm|unsubscribe|credential)~i', $part)
                || ! preg_match('~^[a-zA-Z0-9._{}-]{0,48}$~D', $part) || preg_match('~[A-Za-z0-9_-]{24,}|[a-f0-9]{16,}|[0-9]{6,}~i', $part)) {
                $parts[] = '[hidden]';
                break;
            }
            $parts[] = $part;
        }

        return substr('/'.implode('/', $parts), 0, 240);
    }
}
