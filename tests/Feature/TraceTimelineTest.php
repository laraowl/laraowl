<?php

use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\MonitoringInsights;

test('distributed timeline keeps short operations, unknown timing and service labels without exporting SQL', function () {
    $project = Project::factory()->create();
    $query = ['t' => 'query', 'trace_id' => 'checkout-trace', 'sql' => 'select * from orders', 'service_name' => 'cart'];
    app(IngestService::class)->ingest($project, [
        $query,
        $query + ['timestamp' => 1700000000.000123, 'duration' => 3],
        $query + ['event_ns' => 1700000000000000000, 'duration_ns' => 750],
    ]);
    $rows = app(MonitoringInsights::class)->report($project, 'checkout-trace')['sections']['timeline'];
    expect($rows)->toHaveCount(3)
        ->and($rows[0]['time'])->toEqual(1700000000)
        ->and($rows[0]['ms'])->toEqual(0.00075)
        ->and($rows[1]['ms'])->toEqual(0.003)
        ->and($rows[1]['service'])->toBe('cart')
        ->and($rows[1])->not->toHaveKey('sql')
        ->and($rows[2]['time'])->toBeNull()
        ->and($rows[2]['ms'])->toBeNull();
});

test('trace pages preserve cursor order and restrict requests and details to the current project', function () {
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $foreign = Project::factory()->create();
    $request = ['t' => 'request', 'duration' => 2000, 'route_path' => '/users', 'headers' => ['foo' => 'hidden'], 'trace_id' => 'scope'];
    $query = ['t' => 'query', 'trace_id' => 'scope', 'sql' => 'select * from users', 'execution_id' => 'one', 'bindings' => ['hidden']];
    app(IngestService::class)->ingest($project, [$request, ...array_fill(0, 201, $query)]);
    app(IngestService::class)->ingest($foreign, [$request, $query]);
    $args = [$user->currentTeam->slug, $project->slug];
    $root = $project->records()->where('type', 'request')->sole();
    $list = route('timeline.requests', $args);
    $events = route('timeline.events', $args).'?trace=scope&except='.$root->id;
    $this->getJson($list)->assertUnauthorized();
    $this->actingAs($user)->getJson($list)->assertOk()->assertJsonCount(1)
        ->assertJsonPath('0.id', (string) $root->id)->assertJsonMissingPath('0.payload.headers');
    $this->getJson($list.'?id='.$foreign->records()->where('type', 'request')->value('id'))->assertNotFound();
    $this->getJson($list.'?id='.$project->records()->where('type', 'query')->value('id'))->assertNotFound();
    $this->getJson($events.'&after=-1')->assertUnprocessable();
    $first = $this->getJson($events.'&after=0')->assertOk()->assertJsonCount(200, 'events')
        ->assertJsonMissingPath('events.0.payload.bindings')->json();
    expect($first['next'])->toBe($first['events'][199]['id']);
    $this->getJson($events.'&after='.$first['next'].'&summary=1')->assertOk()->assertJsonCount(1, 'events')
        ->assertJsonMissingPath('events.0.payload')->assertJsonPath('next', null)->assertJsonStructure(['events' => [['query_group']]])
        ->assertDontSee('select * from users');
    $this->actingAs(User::factory()->create())->getJson($events.'&after=0')->assertForbidden();
});
