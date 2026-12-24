<?php

namespace App\Http\Controllers\Projects;

use App\Models\AlertDelivery;
use App\Models\AlertRead;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Services\NoticeLinks;
use App\Services\RollupWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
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
            'period' => ['sometimes', 'in:1h,24h,7d,14d,30d,custom'],
            'from' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d'],
            'to' => ['exclude_unless:period,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]) + ['q' => '', 'period' => '24h'];
    }

    private function window(array $filters): array
    {
        if ($filters['period'] === 'custom') {
            // The date picker includes the entire final day.
            return [CarbonImmutable::parse($filters['from']), CarbonImmutable::parse($filters['to'])->addDay()];
        }

        return [Record::periodStartsAt($filters['period']), null];
    }

    public function search(Request $request, Team $current_team, Project $project): Response|JsonResponse
    {
        return $this->find($request, $project, false);
    }

    public function events(Request $request, Team $current_team, Project $project): Response
    {
        return $this->find($request, $project, true);
    }

    private function find(Request $request, Project $project, bool $events): Response|JsonResponse
    {
        $filters = $this->filters($request);
        $preview = ! $events && $request->wantsJson();
        $term = trim((string) $filters['q']);
        [$since, $until] = $this->window($filters);
        $records = $project->records()->where('created_at', '>=', $since)
            ->when($until, fn ($query) => $query->where('created_at', '<', $until));
        $issues = [];
        if ($events) {
            $records->where('type', 'custom-event');
        } elseif ($term === '') {
            if ($preview) {
                return response()->json(['records' => [], 'issues' => []]);
            }

            return Inertia::render('dashboard/explore', ['mode' => 'search', 'period' => $filters['period'], 'filters' => $filters]);
        }
        if ($term !== '') {
            $like = '%'.strtr(mb_strtolower($term), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $match = static fn ($column) => "LOWER($column) LIKE ? ESCAPE '!'";
            if ($events) {
                $records->whereRaw($match('message'), [$like]);
            } else {
                $issues = $project->issues()->where('last_seen_at', '>=', $since)
                    ->when($until, fn ($query) => $query->where('last_seen_at', '<', $until))
                    ->where(function ($query) use ($term, $match, $like) {
                        if (preg_match('/^#([1-9][0-9]{0,17})$/', $term, $number)) {
                            return $query->where('issue_number', $number[1]);
                        }

                        return $query->whereRaw($match('title'), [$like])->orWhereRaw($match('message'), [$like]);
                    })
                    ->latest('last_seen_at')->limit($preview ? 3 : 10)->get(['issue_number', 'title', 'status']);
                $records->where(function ($q) use ($term, $match, $like, $project, $since, $until) {
                    $q->where('trace_id', $term)->orWhere('fingerprint', $term)->orWhere('user_key', $term)
                        ->orWhereRaw($match('type'), [$like])->orWhereRaw($match('message'), [$like])
                        ->orWhereIn('fingerprint', DB::table('record_group_rollups')->select('group_key')
                            ->where('project_id', $project->id)->where('bucket', '>=', $since->copy()->startOfHour())
                            ->when($until, fn ($query) => $query->where('bucket', '<', $until))
                            ->where(fn ($labels) => $labels->whereRaw($match('label'), [$like])->orWhereRaw($match('sublabel'), [$like])));
                });
            }
        }
        $writer = app(RollupWriter::class);
        $results = $records->latest('id')->simplePaginate($preview ? 8 : 25)->withQueryString()->through(function ($row) use ($writer, $events) {
            $labels = $writer->groupLabelsFor($row->type, $row->payload);

            return [
                'id' => $row->id, 'type' => $row->type, 'time' => $row->created_at,
                'title' => mb_substr($row->message ?: (implode(' ', array_filter($labels)) ?: $row->type), 0, 240),
                'trace' => $row->trace_id,
                'properties' => $events ? ($row->payload['properties'] ?? []) : null,
            ];
        });

        if ($preview) {
            return response()->json(['records' => $results->items(), 'issues' => $issues]);
        }

        return Inertia::render('dashboard/explore', ['mode' => $events ? 'events' : 'search', 'period' => $filters['period'], 'filters' => $filters, 'results' => $results, 'issues' => $issues]);
    }

    public function storage(Request $request, Team $current_team, Project $project): Response
    {
        $filters = $this->filters($request);
        $size = match (DB::getDriverName()) {
            'pgsql' => 'octet_length(payload::text)',
            'sqlite' => 'length(cast(payload as blob))',
            default => 'octet_length(payload)',
        };
        [$since, $until] = $this->window($filters);
        $rows = $project->records()->where('created_at', '>=', $since)
            ->when($until, fn ($query) => $query->where('created_at', '<', $until))
            ->selectRaw("type, COUNT(*) AS entries, SUM($size) AS bytes, MAX($size) AS largest")
            ->groupBy('type')->orderByDesc('bytes')->toBase()->get();

        return Inertia::render('dashboard/explore', ['mode' => 'storage', 'period' => $filters['period'], 'filters' => $filters,
            'storage' => $rows, 'retention' => $project->retention_days]);
    }

    public function inbox(Request $request, Team $current_team, Project $project): Response|JsonResponse
    {
        $user = $request->user()->id;
        $query = AlertDelivery::query()->from('alert_deliveries as n')->toBase()->where('n.transport', 'inbox')->where('n.project_id', $project->id)
            ->leftJoin('alert_reads as r', fn ($join) => $join->on('n.id', '=', 'r.notice_id')->where('r.user_id', $user));
        $unread = (clone $query)->whereNull('r.read_at')->count();
        if ($request->wantsJson() && $request->boolean('count')) {
            return response()->json(['unread' => $unread]);
        }
        $query->select('n.id', 'n.target_type', 'n.target_id', 'n.title', 'n.message', 'n.created_at as time', 'r.read_at')->orderByDesc('n.id');
        $format = static function ($notice) {
            $notice->time = CarbonImmutable::parse($notice->time)->toISOString();
            if (str_starts_with($notice->title, 'Flow · ')) {
                $notice->message = preg_replace('/^Fulfilment v[0-9]+ · /', 'Fulfilment · ', $notice->message);
            }

            return $notice;
        };

        if ($request->wantsJson() && $request->boolean('preview')) {
            // Include older unread notices even if the newest page is entirely read.
            $limit = 12;
            $items = (clone $query)->limit($limit)->get()->map($format);
            $pending = $items->whereNull('read_at')->values();
            $remaining = min($unread, $limit) - $pending->count();
            if ($remaining > 0 && $items->isNotEmpty()) {
                $older = $query->whereNull('r.read_at')->where('n.id', '<', $items->last()->id)
                    ->limit($remaining)->get()->map($format);
                $pending = $pending->concat($older);
            }

            NoticeLinks::decorate($items->merge($pending)->unique('id'), $current_team, $project);

            return response()->json(['unread' => $unread, 'items' => $items, 'pending' => $pending]);
        }

        if ($request->boolean('unread')) {
            $query->whereNull('r.read_at');
        }

        $inbox = ['unread' => $unread,
            'onlyUnread' => $request->boolean('unread'),
            'results' => $query->simplePaginate(25)->withQueryString()->through($format),
        ];

        NoticeLinks::decorate($inbox['results']->getCollection(), $current_team, $project);

        return $request->wantsJson() ? response()->json($inbox) : Inertia::render('dashboard/explore', ['mode' => 'inbox'] + $inbox);
    }

    public function readAll(Request $request, Team $current_team, Project $project): JsonResponse
    {
        $data = $request->validate(['through' => ['required', 'integer', 'min:1']]);
        $notices = AlertDelivery::query()->inbox()->toBase()->where('project_id', $project->id)
            ->where('id', '<=', $data['through'])
            ->selectRaw('id, ?, ?', [$request->user()->id, now()]);

        AlertRead::query()->insertOrIgnoreUsing(['notice_id', 'user_id', 'read_at'], $notices);

        return response()->json(['ok' => true]);
    }

    public function read(Request $request, Team $current_team, Project $project, int $notice): RedirectResponse|JsonResponse
    {
        $request->validate(['read' => 'required|accepted', 'open' => 'sometimes|boolean']);
        $row = AlertDelivery::query()->inbox()->toBase()->where('project_id', $project->id)->where('id', $notice)
            ->first(['id', 'title', 'target_type', 'target_id', 'created_at as time']);
        abort_unless($row, 404);
        $key = ['notice_id' => $notice, 'user_id' => $request->user()->id];
        AlertRead::query()->insertOrIgnore($key + ['read_at' => now()]);

        if ($request->boolean('open')) {
            NoticeLinks::decorate(collect([$row]), $current_team, $project);

            return redirect($row->href, 303);
        }

        return $request->wantsJson() ? response()->json(['ok' => true]) : back();
    }
}
