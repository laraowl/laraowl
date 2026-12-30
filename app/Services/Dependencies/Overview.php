<?php

namespace App\Services\Dependencies;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Overview
{
    public static function banner(Project $project): int
    {
        if (! Policy::enabled($project)) {
            return 0;
        }

        return DB::table('dependency_findings as f')->where('f.project_id', $project->id)->whereNull('resolved')
            ->where(fn ($q) => $q->whereNull('muted_until')->orWhere('muted_until', '<=', now()))
            ->whereIn('severity', ['critical', 'high'])
            ->whereExists(fn ($q) => $q->from('dependency_instances as i')->whereColumn('i.project_id', 'f.project_id')->whereColumn('i.scope', 'f.scope')->where('seen_at', '>=', now()->subHours(config('dependencies.ttl'))))->count();
    }

    public static function detail(Project $project, Issue $issue): ?array
    {
        if (! in_array($issue->type, ['runtime-eol', 'dependency-vulnerability'])) {
            return null;
        }
        $row = DB::table('dependency_findings')->where('project_id', $project->id)->where('issue_id', $issue->id)->first();

        return $row ? json_decode($row->data, true) + ['resolved' => $row->resolved, 'muted' => $row->muted_until, 'reason' => $row->reason] : null;
    }

    public static function page(Project $project, Request $request): array
    {
        $q = DB::table('dependency_instances')->where('project_id', $project->id);
        $list = (clone $q)->orderByDesc('seen_at')->orderByDesc('observed')->orderByDesc('id')->get(['id', 'service', 'environment', 'release', 'seen_at', 'ecosystem']);
        $id = $request->integer('instance') ?: $list->first()?->id;
        $row = $id ? $q->where('id', $id)->first() : null;
        if (! $row) {
            return ['instances' => $list, 'items' => []];
        }
        $inventory = json_decode($row->inventory, true);
        $previous = json_decode($row->previous ?? '[]', true);
        $old = collect($previous['items'] ?? [])->groupBy(fn ($r) => $r[0]);
        $report = json_decode($row->report ?? '[]', true);
        $issues = DB::table('dependency_findings as f')->leftJoin('issues as i', 'f.issue_id', '=', 'i.id')->where('f.project_id', $project->id)->where('f.scope', $row->scope)->whereNull('f.resolved')->pluck('i.issue_number', 'f.fingerprint');
        $items = [];
        foreach ($report as $item) {
            $name = $item['name'];
            $item['previous'] = $old->get($name)?->pluck(1)->all() ?? [];
            foreach ($item['findings'] as $ref => &$finding) {
                $finding['issue'] = $issues->get($finding['fingerprint'] ?? hash('sha256', json_encode([$row->scope, $name, $ref])));
            }
            unset($finding);
            $item['findings'] = array_values($item['findings']);
            $items[] = $item;
        }
        $feed = DB::table('dependency_feeds')->where('ecosystem', $row->ecosystem)->first();

        return ['instances' => $list, 'selected' => $row->id, 'items' => $items, 'omitted' => $inventory['omitted'], 'source' => $inventory['source'], 'pending' => $row->dirty, 'checked' => $row->checked_at, 'synced' => $feed?->synced_at, 'fresh' => Feed::fresh($row->ecosystem), 'stale' => $row->seen_at < now()->subHours(config('dependencies.ttl'))->toDateTimeString(), 'previous' => $previous['release'] ?? null, 'removed' => array_values(array_diff($old->keys()->all(), array_column($report, 'name')))];
    }
}
