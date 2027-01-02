<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use App\Services\IngestService;
use App\Services\RequestFeedService;
use Illuminate\Support\Facades\DB;

/**
 * A user, the team they own, and a project in it.
 *
 * @return array{0: User, 1: Team, 2: Project}
 */
function liveFeedTenant(): array
{
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $project = Project::factory()->create(['team_id' => $team->id]);

    return [$user, $team, $project];
}

/**
 * Store a request record the way the client reports one.
 *
 * @param  array<string, mixed>  $payload
 */
function liveFeedRequest(Project $project, array $payload = [], ?DateTimeInterface $at = null): Record
{
    return Record::factory()->create([
        'project_id' => $project->id,
        'type' => 'request',
        'payload' => array_merge([
            't' => 'request',
            'method' => 'GET',
            'url' => 'https://shop.test/',
            'route_path' => '/',
            'status_code' => 200,
            'duration' => 12_000,
        ], $payload),
        'ip' => $payload['ip'] ?? null,
        'user_key' => is_scalar($payload['user'] ?? null) ? (string) $payload['user'] : null,
        'created_at' => $at ?? now(),
    ]);
}

/**
 * @param  array<string, mixed>  $query
 */
function liveFeedUrl(string $name, Team $team, Project $project, array $query = []): string
{
    return route($name, ['current_team' => $team->slug, 'project' => $project->slug, ...$query]);
}

test('the live page lists every request individually, newest first', function () {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/products/1', 'route_path' => '/products/{product}'], now()->subMinutes(3));
    liveFeedRequest($project, ['url' => 'https://shop.test/products/2', 'route_path' => '/products/{product}'], now()->subMinutes(2));
    liveFeedRequest($project, [
        'method' => 'post',
        'url' => 'https://shop.test/checkout/pay?retry=1',
        'route_path' => '/checkout/pay',
        'status_code' => 500,
        'duration' => 1_250_000,
        'ip' => '203.0.113.9',
        'server' => 'web-1',
    ], now()->subMinute());

    $this->actingAs($user)
        ->get(liveFeedUrl('requests.live', $team, $project))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('projects/requests/live')
            // Two hits on the same route stay two rows instead of one group.
            ->has('requests', 3)
            ->where('requests.0.method', 'POST')
            ->where('requests.0.path', '/checkout/pay?retry=1')
            ->where('requests.0.route', '/checkout/pay')
            ->where('requests.0.status_code', 500)
            ->where('requests.0.duration', 1250000)
            ->where('requests.0.ip', '203.0.113.9')
            ->where('requests.0.server', 'web-1')
            ->where('requests.1.path', '/products/2')
            ->where('requests.2.path', '/products/1')
            ->where('next_cursor', null)
            ->where('filters', ['status' => null, 'method' => null, 'search' => null])
        );
});

test('the feed only shows this projects requests', function () {
    [$user, $team, $project] = liveFeedTenant();
    [, , $otherProject] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/mine']);
    liveFeedRequest($otherProject, ['url' => 'https://shop.test/theirs']);

    app(IngestService::class)->ingest($project, [
        ['t' => 'query', 'sql' => 'select 1', 'duration' => 10],
        ['t' => 'log', 'level' => 'info', 'message' => 'not a request'],
    ]);

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project))
        ->assertOk()
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', '/mine');
});

test('requests outside the selected period are left out', function () {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/recent'], now()->subMinutes(30));
    liveFeedRequest($project, ['url' => 'https://shop.test/old'], now()->subHours(3));

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['period' => '1h']))
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', '/recent');

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['period' => '24h']))
        ->assertJsonCount(2, 'requests');
});

test('the feed filters by status class', function (string $status, string $expectedPath) {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/ok', 'status_code' => 200]);
    liveFeedRequest($project, ['url' => 'https://shop.test/moved', 'status_code' => 302]);
    liveFeedRequest($project, ['url' => 'https://shop.test/missing', 'status_code' => 404]);
    liveFeedRequest($project, ['url' => 'https://shop.test/broken', 'status_code' => 503]);

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['status' => $status]))
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', $expectedPath);
})->with([
    '2xx' => ['2xx', '/ok'],
    '3xx' => ['3xx', '/moved'],
    '4xx' => ['4xx', '/missing'],
    '5xx' => ['5xx', '/broken'],
]);

test('the feed filters by method', function () {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['method' => 'GET', 'url' => 'https://shop.test/cart']);
    liveFeedRequest($project, ['method' => 'DELETE', 'url' => 'https://shop.test/cart/items/4']);

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['method' => 'delete']))
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', '/cart/items/4');
});

test('the feed searches the url, route, ip and user', function (string $search, string $expectedPath) {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/search?q=lamp', 'route_path' => '/search']);
    liveFeedRequest($project, ['url' => 'https://shop.test/orders/77', 'route_path' => '/orders/{order}']);
    liveFeedRequest($project, ['url' => 'https://shop.test/login', 'route_path' => '/login', 'ip' => '198.51.100.7']);
    liveFeedRequest($project, ['url' => 'https://shop.test/account', 'route_path' => '/account', 'user' => '4242']);

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['search' => $search]))
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', $expectedPath);
})->with([
    'query string' => ['lamp', '/search?q=lamp'],
    'route pattern' => ['{order}', '/orders/77'],
    'ip prefix' => ['198.51.100', '/login'],
    'user id' => ['4242', '/account'],
]);

test('unknown filter values are ignored instead of emptying the feed', function () {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project);

    $this->actingAs($user)
        ->get(liveFeedUrl('requests.live', $team, $project, ['status' => '9xx', 'method' => 'BREW', 'search' => '   ']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('requests', 1)
            ->where('filters', ['status' => null, 'method' => null, 'search' => null])
        );
});

test('signed in users are named from the user record sent alongside the request', function () {
    [$user, $team, $project] = liveFeedTenant();

    app(IngestService::class)->ingest($project, [
        ['t' => 'user', 'id' => '42', 'name' => 'Ada Lovelace', 'username' => 'ada@example.com'],
        ['t' => 'request', 'method' => 'GET', 'url' => 'https://shop.test/account', 'route_path' => '/account', 'status_code' => 200, 'user' => '42'],
        ['t' => 'request', 'method' => 'GET', 'url' => 'https://shop.test/', 'route_path' => '/', 'status_code' => 200, 'user' => 'guest_9f8e7d'],
        ['t' => 'request', 'method' => 'GET', 'url' => 'https://shop.test/orders', 'route_path' => '/orders', 'status_code' => 200, 'user' => '77'],
    ]);

    $requests = collect(
        $this->actingAs($user)->getJson(liveFeedUrl('requests.live.feed', $team, $project))->json('requests')
    )->keyBy('path');

    expect($requests['/account']['user'])->toBe(['id' => '42', 'name' => 'Ada Lovelace'])
        // Guests are not users, and a user with no details keeps just the id.
        ->and($requests['/']['user'])->toBeNull()
        ->and($requests['/orders']['user'])->toBe(['id' => '77', 'name' => null]);
});

test('older requests load a page at a time without repeating rows', function () {
    [$user, $team, $project] = liveFeedTenant();

    $pageSize = RequestFeedService::PAGE_SIZE;

    // Several share a timestamp, so the cursor has to break ties on the id.
    foreach (range(1, $pageSize + 5) as $i) {
        liveFeedRequest($project, ['url' => "https://shop.test/items/{$i}"], now()->subSeconds(intdiv($i, 3)));
    }

    $first = $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project))
        ->assertJsonCount($pageSize, 'requests');

    $cursor = $first->json('next_cursor');
    expect($cursor)->toBeString();

    $second = $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['cursor' => $cursor]))
        ->assertJsonCount(5, 'requests')
        ->assertJsonPath('next_cursor', null);

    $ids = collect($first->json('requests'))->merge($second->json('requests'))->pluck('id');

    expect($ids->unique())->toHaveCount($pageSize + 5)
        ->and($ids->all())->toBe(Record::where('project_id', $project->id)->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all());
});

test('polling since a moment returns the newer requests and a short look back', function () {
    [$user, $team, $project] = liveFeedTenant();

    $seen = now()->subMinute();

    liveFeedRequest($project, ['url' => 'https://shop.test/long-ago'], $seen->copy()->subSeconds(RequestFeedService::LOOKBACK_SECONDS + 20));
    // Committed late by a slower worker, just before the newest row the client holds.
    liveFeedRequest($project, ['url' => 'https://shop.test/late-commit'], $seen->copy()->subSeconds(3));
    liveFeedRequest($project, ['url' => 'https://shop.test/new'], now());

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['since' => $seen->getTimestamp()]))
        ->assertOk()
        ->assertJsonCount(2, 'requests')
        ->assertJsonPath('requests.0.path', '/new')
        ->assertJsonPath('requests.1.path', '/late-commit')
        ->assertJsonPath('next_cursor', null);
});

test('a burst bigger than one poll comes back over several pages without gaps or repeats', function (int $rowsPerSecond) {
    [$user, $team, $project] = liveFeedTenant();

    $seen = now()->subMinutes(5)->startOfSecond();
    $burst = RequestFeedService::NEWER_PAGE_SIZE + 50;

    // The newest row the client holds, and one from before the look back.
    liveFeedRequest($project, ['url' => 'https://shop.test/held'], $seen);
    liveFeedRequest($project, ['url' => 'https://shop.test/long-ago'], $seen->copy()->subSeconds(RequestFeedService::LOOKBACK_SECONDS + 20));

    // Rows sharing a second straddle the page boundary, so the cursor has to
    // break ties on the id.
    foreach (range(1, $burst) as $i) {
        liveFeedRequest($project, ['url' => "https://shop.test/burst/{$i}"], $seen->copy()->addSeconds(1 + intdiv($i - 1, $rowsPerSecond)));
    }

    $pages = [];
    $cursor = null;

    do {
        $response = $this->actingAs($user)
            ->getJson(liveFeedUrl('requests.live.feed', $team, $project, array_filter([
                'since' => $seen->getTimestamp(),
                'cursor' => $cursor,
            ])))
            ->assertOk();

        $pages[] = $response->json('requests');
        $cursor = $response->json('next_cursor');
    } while ($cursor !== null && count($pages) < 10);

    $ids = collect($pages)->flatten(1)->pluck('id');

    $expected = Record::where('project_id', $project->id)
        ->where('created_at', '>=', $seen->copy()->subSeconds(RequestFeedService::LOOKBACK_SECONDS))
        ->orderByDesc('created_at')
        ->orderByDesc('id')
        ->pluck('id');

    expect($pages)->toHaveCount(2)
        ->and($pages[0])->toHaveCount(RequestFeedService::NEWER_PAGE_SIZE)
        ->and($ids->duplicates())->toBeEmpty()
        ->and($ids)->toHaveCount($burst + 1)
        ->and($ids->all())->toBe($expected->all());
})->with([
    'a few rows per second' => [70],
    'all in the same second' => [1_000],
]);

test('a poll cursor carries on into older history', function () {
    [$user, $team, $project] = liveFeedTenant();

    $seen = now()->subMinutes(5)->startOfSecond();

    // Older than the look back, so only history reaches these.
    foreach (range(1, 5) as $i) {
        liveFeedRequest($project, ['url' => "https://shop.test/older/{$i}"], $seen->copy()->subMinute());
    }

    foreach (range(1, RequestFeedService::NEWER_PAGE_SIZE + 10) as $i) {
        liveFeedRequest($project, ['url' => "https://shop.test/burst/{$i}"], $seen->copy()->addSecond());
    }

    $poll = $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['since' => $seen->getTimestamp()]))
        ->assertJsonCount(RequestFeedService::NEWER_PAGE_SIZE, 'requests');

    $history = $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['cursor' => $poll->json('next_cursor')]))
        ->assertJsonCount(15, 'requests')
        ->assertJsonPath('next_cursor', null);

    $ids = collect($poll->json('requests'))->merge($history->json('requests'))->pluck('id');

    expect($ids->all())->toBe(
        Record::where('project_id', $project->id)->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all()
    );
});

test('polling respects the active filters', function () {
    [$user, $team, $project] = liveFeedTenant();

    liveFeedRequest($project, ['url' => 'https://shop.test/fine', 'status_code' => 200]);
    liveFeedRequest($project, ['url' => 'https://shop.test/failing', 'status_code' => 500]);

    $this->actingAs($user)
        ->getJson(liveFeedUrl('requests.live.feed', $team, $project, ['since' => now()->subMinute()->getTimestamp(), 'status' => '5xx']))
        ->assertJsonCount(1, 'requests')
        ->assertJsonPath('requests.0.path', '/failing');
});

test('someone outside the team cannot open the live view or its feed', function () {
    [, $team, $project] = liveFeedTenant();
    [$outsider] = liveFeedTenant();

    liveFeedRequest($project);

    $this->actingAs($outsider)->get(liveFeedUrl('requests.live', $team, $project))->assertForbidden();
    $this->actingAs($outsider)->getJson(liveFeedUrl('requests.live.feed', $team, $project))->assertForbidden();
});

test('a member cannot read another teams requests through their own team', function () {
    [$attacker, $attackerTeam] = liveFeedTenant();
    [, , $victimProject] = liveFeedTenant();

    liveFeedRequest($victimProject, ['url' => 'https://victim.test/secret']);

    $this->actingAs($attacker)
        ->getJson(route('requests.live.feed', ['current_team' => $attackerTeam->slug, 'project' => $victimProject->slug]))
        ->assertNotFound();
});

test('guests are sent to the login page', function () {
    [, $team, $project] = liveFeedTenant();

    $this->get(liveFeedUrl('requests.live', $team, $project))->assertRedirect(route('login'));
});

test('live user filter is exact and route limits respect disabled thresholds', function () {
    [$user,$team,$p] = liveFeedTenant();
    $p->thresholds()->create(['type' => 'route', 'key' => '/', 'value' => 25, 'is_enabled' => true]);
    $p->thresholds()->create(['type' => 'route', 'key' => '/off', 'value' => 5, 'is_enabled' => false]);
    liveFeedRequest($p, ['user' => '123']);
    liveFeedRequest($p, ['user' => '12', 'route_path' => '/off']);
    liveFeedRequest($p, ['user' => '12']);
    $this->actingAs($user)->getJson(liveFeedUrl('requests.live.feed', $team, $p, ['user' => '12']))
        ->assertOk()->assertJsonCount(2, 'requests')->assertJsonPath('requests.0.threshold_ms', 25)
        ->assertJsonPath('requests.1.threshold_ms', null)->assertJsonStructure(['as_of']);
});

test('live polls share one bounded batch per project, second and filter', function () {
    [,,$p] = liveFeedTenant();
    [,,$other] = liveFeedTenant();
    for ($i = 0; $i < 105; $i++) {
        liveFeedRequest($p, ['user' => (string) $i]);
    }
    $feed = app(RequestFeedService::class);
    $now = time();
    $poll = fn ($project, $filter = [], $t = 0) => $feed->poll($project, $feed->filters($filter), '1h', null, null, $now, null, $now + $t);
    $db = DB::connection();
    $db->enableQueryLog();
    $db->flushQueryLog();
    for ($i = 0; $i < 50; $i++) {
        expect($poll($p)['requests'])->toHaveCount(100);
    }
    expect(count($db->getQueryLog()))->toBeLessThanOrEqual(3);
    expect($poll($other)['requests'])->toBeEmpty();
    expect($poll($p, ['user' => '0'])['requests'])->toHaveCount(1);
    $new = liveFeedRequest($p);
    expect($poll($p, [], 1)['requests'][0]['id'])->toBe($new->id);
    $db->disableQueryLog();
});
