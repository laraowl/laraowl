<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Record;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * Every request a project received, one row per request, newest first.
 *
 * Where the Requests page groups traffic by route, this reads the individual
 * request records so the live view can show the site's traffic as it lands.
 */
class RequestFeedService
{
    /**
     * Rows in each page of history.
     */
    public const PAGE_SIZE = 50;

    /**
     * Rows in each page of a "what's new" poll.
     *
     * A burst bigger than this comes back over several pages, linked by the
     * same (created_at, id) cursor as history, so none of it is skipped.
     */
    public const NEWER_PAGE_SIZE = 100;

    /**
     * How far before the client's newest row a poll looks again.
     *
     * Two queue workers can commit their batches out of order: a record with
     * an earlier timestamp can become visible just after the client polled
     * past it. Looking back a little and letting the client drop the rows it
     * already holds means such a record is still picked up.
     */
    public const LOOKBACK_SECONDS = 10;

    /**
     * How close to the shown requests a user record has to be to name them.
     */
    protected const USER_LOOKUP_WINDOW_SECONDS = 60;

    /**
     * @var list<string>
     */
    public const STATUS_CLASSES = ['2xx', '3xx', '4xx', '5xx'];

    /**
     * @var list<string>
     */
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    /**
     * Reduce raw query input to filters the feed understands.
     *
     * Anything unrecognised is dropped rather than rejected, the way the other
     * monitoring listings treat their sort and filter parameters.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: string|null, method: string|null, search: string|null}
     */
    public function filters(array $input): array
    {
        $status = is_string($input['status'] ?? null) ? Str::lower($input['status']) : null;
        $method = is_string($input['method'] ?? null) ? Str::upper($input['method']) : null;
        $search = is_string($input['search'] ?? null) ? Str::limit(trim($input['search']), 200, '') : '';

        return [
            'status' => in_array($status, self::STATUS_CLASSES, true) ? $status : null,
            'method' => in_array($method, self::METHODS, true) ? $method : null,
            'search' => $search === '' ? null : $search,
        ];
    }

    /**
     * The newest requests, or the page that follows the given cursor.
     *
     * @param  array{status: string|null, method: string|null, search: string|null}  $filters
     * @return array{requests: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function page(Project $project, array $filters, ?string $period, ?string $from, ?string $to, ?string $cursor = null): array
    {
        return $this->paginate(
            $project,
            $this->query($project, $filters, $period, $from, $to),
            self::PAGE_SIZE,
            $cursor,
        );
    }

    /**
     * Requests recorded from the given moment on, newest first, a page at a time.
     *
     * The next cursor is null once the page reaches the start of the look back
     * window. Its cursor also works with page(), so the client can carry on
     * into history from wherever it stopped walking.
     *
     * @param  array{status: string|null, method: string|null, search: string|null}  $filters
     * @return array{requests: list<array<string, mixed>>, next_cursor: string|null}
     */
    public function since(Project $project, array $filters, ?string $period, ?string $from, ?string $to, int $since, ?string $cursor = null): array
    {
        return $this->paginate(
            $project,
            $this->query($project, $filters, $period, $from, $to)
                ->where('created_at', '>=', Date::createFromTimestamp($since - self::LOOKBACK_SECONDS, config('app.timezone'))),
            self::NEWER_PAGE_SIZE,
            $cursor,
        );
    }

    /**
     * One page of requests in (created_at, id) order, and the cursor to the next.
     *
     * @param  HasMany<Record, Project>  $query
     * @return array{requests: list<array<string, mixed>>, next_cursor: string|null}
     */
    protected function paginate(Project $project, HasMany $query, int $perPage, ?string $cursor): array
    {
        $paginator = $query->cursorPaginate($perPage, cursor: $cursor);

        // Encoded before presenting, since the cursor is read off the models.
        $nextCursor = $paginator->nextCursor()?->encode();

        return [
            'requests' => $this->present($project, new Collection($paginator->items())),
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * @param  array{status: string|null, method: string|null, search: string|null}  $filters
     * @return HasMany<Record, Project>
     */
    protected function query(Project $project, array $filters, ?string $period, ?string $from, ?string $to): HasMany
    {
        return $project->records()
            ->ofType('request')
            ->forPeriod($period, $from, $to)
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('payload->status_code', 'like', $status[0].'%'))
            ->when($filters['method'], fn (Builder $query, string $method) => $query->where('payload->method', $method))
            ->when($filters['search'], fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('payload->url', 'like', '%'.$search.'%')
                ->orWhere('payload->route_path', 'like', '%'.$search.'%')
                ->orWhere('ip', 'like', $search.'%')
                ->orWhere('user_key', $search)))
            ->select(['id', 'payload', 'ip', 'user_key', 'created_at'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Shape request records into the lean rows the feed renders.
     *
     * @param  Collection<int, Record>  $records
     * @return list<array{id: int, created_at: string, method: string, path: string, route: string|null, status_code: int|null, duration: float|null, ip: string|null, server: string|null, user: array{id: string, name: string|null}|null}>
     */
    public function present(Project $project, Collection $records): array
    {
        $names = $this->userNames($project, $records);

        return $records->map(function (Record $record) use ($names): array {
            $payload = $record->payload;
            $userId = $this->userIdFor($payload);

            return [
                'id' => $record->id,
                'created_at' => $record->created_at->toIso8601String(),
                'method' => Str::upper($this->stringFrom($payload, 'method') ?? 'GET'),
                'path' => $this->pathFor($payload),
                'route' => $this->stringFrom($payload, 'route_path'),
                'status_code' => is_numeric($payload['status_code'] ?? null) ? (int) $payload['status_code'] : null,
                'duration' => is_numeric($payload['duration'] ?? null) ? (float) $payload['duration'] : null,
                'ip' => $record->ip,
                'server' => $this->stringFrom($payload, 'server'),
                'user' => $userId === null ? null : [
                    'id' => $userId,
                    'name' => $this->userNameFrom($payload) ?? $names[$userId] ?? null,
                ],
            ];
        })->values()->all();
    }

    /**
     * The path that was requested, query string included.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function pathFor(array $payload): string
    {
        $url = $this->stringFrom($payload, 'url');

        if ($url !== null) {
            $path = parse_url($url, PHP_URL_PATH);
            $query = parse_url($url, PHP_URL_QUERY);

            if (is_string($path) || is_string($query)) {
                return '/'.ltrim((string) $path, '/').(is_string($query) ? '?'.$query : '');
            }
        }

        return '/'.ltrim($this->stringFrom($payload, 'path') ?? $this->stringFrom($payload, 'route_path') ?? '', '/');
    }

    /**
     * The id of the signed-in user behind a request; guests have none.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function userIdFor(array $payload): ?string
    {
        $user = $payload['user'] ?? null;

        if (is_array($user)) {
            $user = $user['id'] ?? null;
        }

        if (! is_scalar($user) || $user === '' || str_starts_with((string) $user, RollupWriter::GUEST_ID_PREFIX)) {
            return null;
        }

        return (string) $user;
    }

    /**
     * A name the request itself carries for its user, if any.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function userNameFrom(array $payload): ?string
    {
        $user = $payload['user'] ?? null;

        if (is_array($user)) {
            return $this->stringFrom($user, 'name') ?? $this->stringFrom($user, 'email');
        }

        return $this->stringFrom($payload, 'user_name');
    }

    /**
     * Names for the users behind these requests, keyed by user id.
     *
     * The client reports who is signed in as a separate `user` record in the
     * same batch as the request, so only user records recorded around the
     * shown requests are read — never a project's whole user history.
     *
     * @param  Collection<int, Record>  $records
     * @return array<string, string>
     */
    protected function userNames(Project $project, Collection $records): array
    {
        $ids = $records
            ->filter(fn (Record $record): bool => $this->userNameFrom($record->payload) === null)
            ->map(fn (Record $record): ?string => $this->userIdFor($record->payload))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return $project->records()
            ->ofType('user')
            ->whereBetween('created_at', [
                $records->min('created_at')->copy()->subSeconds(self::USER_LOOKUP_WINDOW_SECONDS),
                $records->max('created_at')->copy()->addSeconds(self::USER_LOOKUP_WINDOW_SECONDS),
            ])
            ->whereIn('payload->id', $ids->all())
            ->latest()
            ->get(['payload'])
            ->reduce(function (array $names, Record $user): array {
                $id = $this->stringFrom($user->payload, 'id');
                $name = $this->stringFrom($user->payload, 'name') ?? $this->stringFrom($user->payload, 'username');

                if ($id !== null && $name !== null && ! isset($names[$id])) {
                    $names[$id] = $name;
                }

                return $names;
            }, []);
    }

    /**
     * A non-empty string value from a payload, or null.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function stringFrom(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
