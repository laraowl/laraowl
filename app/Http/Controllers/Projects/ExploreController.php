<?php

namespace App\Http\Controllers\Projects;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Services\RollupWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class ExploreController
{
    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'period' => ['sometimes', 'in:1h,24h,7d,30d'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]) + ['q' => '', 'period' => '24h'];
    }

    public function search(Request $request, Team $current_team, Project $project): Response
    {
        return $this->find($request, $project, false);
    }

    public function events(Request $request, Team $current_team, Project $project): Response
    {
        return $this->find($request, $project, true);
    }

    private function find(Request $request, Project $project, bool $events): Response
    {
        $filters = $this->filters($request);
        $term = trim((string) $filters['q']);
        $since = Record::periodStartsAt($filters['period']);
        $records = $project->records()->where('created_at', '>=', $since);
        $issues = [];
        if ($events) {
            $records->where('type', 'custom-event');
        } elseif ($term === '') {
            return Inertia::render('dashboard/explore', ['mode' => 'search', 'filters' => $filters]);
        }
        if ($term !== '') {
            $like = '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $match = static fn ($column) => "LOWER($column) LIKE ? ESCAPE '!'";
            if ($events) {
                $records->whereRaw($match('message'), [$like]);
            } else {
                $issues = $project->issues()->where('last_seen_at', '>=', $since)
                    ->where(fn ($q) => $q->whereRaw($match('title'), [$like])->orWhereRaw($match('message'), [$like]))
                    ->latest('last_seen_at')->limit(10)->get(['id', 'title', 'status']);
                $records->where(function ($q) use ($term, $match, $like, $project, $since) {
                    $q->where('trace_id', $term)->orWhere('fingerprint', $term)->orWhere('user_key', $term)
                        ->orWhereRaw($match('type'), [$like])->orWhereRaw($match('message'), [$like])
                        ->orWhereIn('fingerprint', DB::table('record_group_rollups')->select('group_key')
                            ->where('project_id', $project->id)->where('bucket', '>=', $since->copy()->startOfHour())
                            ->where(fn ($labels) => $labels->whereRaw($match('label'), [$like])->orWhereRaw($match('sublabel'), [$like])));
                });
            }
        }
        $writer = app(RollupWriter::class);
        $results = $records->latest('id')->simplePaginate(25)->withQueryString()->through(function ($row) use ($writer, $events) {
            $labels = $writer->groupLabelsFor($row->type, $row->payload);

            return [
                'id' => $row->id, 'type' => $row->type, 'time' => $row->created_at,
                'title' => mb_substr($row->message ?: (implode(' ', array_filter($labels)) ?: $row->type), 0, 240),
                'trace' => $row->trace_id,
                'properties' => $events ? ($row->payload['properties'] ?? []) : null,
            ];
        });

        return Inertia::render('dashboard/explore', ['mode' => $events ? 'events' : 'search', 'filters' => $filters, 'results' => $results, 'issues' => $issues]);
    }

    public function storage(Request $request, Team $current_team, Project $project): Response
    {
        $filters = $this->filters($request);
        $size = match (DB::getDriverName()) {
            'pgsql' => 'octet_length(payload::text)',
            'sqlite' => 'length(cast(payload as blob))',
            default => 'octet_length(payload)',
        };
        $rows = $project->records()->where('created_at', '>=', Record::periodStartsAt($filters['period']))
            ->selectRaw("type, COUNT(*) AS entries, SUM($size) AS bytes, MAX($size) AS largest")
            ->groupBy('type')->orderByDesc('bytes')->toBase()->get();

        return Inertia::render('dashboard/explore', ['mode' => 'storage', 'filters' => $filters,
            'storage' => $rows, 'retention' => $project->retention_days]);
    }

    public function inbox(Request $request, Team $current_team, Project $project): Response
    {
        $user = $request->user()->id;
        $query = DB::table('project_notices as n')->where('n.project_id', $project->id)
            ->leftJoin('project_notice_reads as r', fn ($join) => $join->on('n.id', '=', 'r.notice_id')->where('r.user_id', $user));
        $unread = (clone $query)->whereNull('r.read_at')->count();
        if ($request->boolean('unread')) {
            $query->whereNull('r.read_at');
        }

        return Inertia::render('dashboard/explore', ['mode' => 'inbox', 'unread' => $unread,
            'onlyUnread' => $request->boolean('unread'),
            'results' => $query->select('n.id', 'n.title', 'n.message', 'n.created_at as time', 'r.read_at')
                ->orderByDesc('n.id')->simplePaginate(25)->withQueryString()]);
    }

    public function read(Request $request, Team $current_team, Project $project, int $notice): RedirectResponse
    {
        $request->validate(['read' => 'required|boolean']);
        abort_unless(DB::table('project_notices')->where('project_id', $project->id)->where('id', $notice)->exists(), 404);
        $key = ['notice_id' => $notice, 'user_id' => $request->user()->id];
        if ($request->boolean('read')) {
            DB::table('project_notice_reads')->upsert([$key + ['read_at' => now()]], ['notice_id', 'user_id'], ['read_at']);
        } else {
            DB::table('project_notice_reads')->where($key)->delete();
        }

        return back();
    }
}
