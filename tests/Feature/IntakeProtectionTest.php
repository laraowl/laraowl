<?php

use App\Events\TelemetryBatchRecorded;
use App\Mcp\Servers\LaraowlServer;
use App\Mcp\Tools\QueryTelemetry;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

test('intake limits reject entire batches without dispatch or destination changes', function (array $limits, array $input, int $status) {
    Queue::fake();
    foreach ($limits as $key => $value) {
        config(["laraowl.intake.$key" => $value]);
    }
    $project = Project::factory()->create(['url' => null]);
    $this->withToken($project->api_token)->postJson('/api/records', $input + ['app_url' => 'https://fixture.invalid/PRIVATE_SENTINEL'])
        ->assertStatus($status)->assertDontSee('PRIVATE_SENTINEL');
    Queue::assertNothingPushed();
    expect($project->fresh()->url)->toBeNull();
})->with([
    'count' => [['max_records' => 1], ['records' => [['t' => 'log'], ['t' => 'log']]], 413],
    'size' => [['max_bytes' => 64], ['t' => 'log', 'message' => str_repeat('x', 80)], 413],
    'depth' => [['max_depth' => 4], ['t' => 'log', 'context' => ['a' => ['b' => ['c' => ['d' => 'x']]]]], 422],
    'version' => [[], ['t' => 'log', 'v' => 3], 422],
    'exception version' => [[], ['t' => 'exception', 'v' => 4, 'class' => 'Sample', 'message' => 'test'], 422],
    'missing exception fields' => [[], ['t' => 'exception'], 422],
    'invalid version' => [[], ['t' => 'log', 'v' => []], 422],
]);

test('a valid write cannot configure the project uptime target', function () {
    $project = Project::factory()->create(['url' => null]);
    $this->withToken($project->api_token)->postJson('/api/ingest', ['records' => [['t' => 'log', 'v' => 1]], 'app_url' => 'https://fixture.invalid'])->assertOk();
    expect($project->fresh()->url)->toBeNull();
});

test('unsupported encoding and malformed JSON never queue records', function () {
    Queue::fake();
    $project = Project::factory()->create();
    $this->withToken($project->api_token)->postJson('/api/ingest', ['t' => 'log'], ['Content-Encoding' => 'gzip'])->assertStatus(415);
    $this->call('POST', '/api/records', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$project->api_token], '{')->assertUnprocessable();
    Queue::assertNothingPushed();
});

test('structured secrets are removed before queue serialization and on database, alert and MCP paths', function () {
    config(['queue.default' => 'database']);
    Http::fake();
    $user = User::factory()->create();
    $project = Project::factory()->for($user->currentTeam)->create();
    $destination = $project->integrations()->create(['name' => 'Test', 'type' => 'webhook', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    $project->alertRules()->create(['name' => 'Alerts', 'event_type' => 'new_exception', 'settings' => [], 'is_enabled' => true])->integrations()->attach($destination);
    $event = ['t' => 'exception', 'v' => 3, 'class' => 'Sample', 'message' => 'operation failed password=PRIVATE_SENTINEL',
        'context' => json_encode(['x' => ['apiKey' => 'PRIVATE_SENTINEL', 'region' => 'south']]),
        'headers' => '{"X-Laraowl-Token":["PRIVATE_SENTINEL"],"Accept":["application/json"]}',
        'extra' => ['client_secret' => 'PRIVATE_SENTINEL', 'authorization' => 'PRIVATE_SENTINEL'],
        'url' => 'https://user:PRIVATE_SENTINEL@fixture.invalid/path?token=PRIVATE_SENTINEL&page=2',
    ];
    Event::listen(TelemetryBatchRecorded::class, function ($batch) {
        expect(json_encode($batch->records))->not->toContain('PRIVATE_SENTINEL');
    });
    $this->withToken($project->api_token)->postJson('/api/records', ['records' => [$event]])->assertOk();
    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->not->toContain('PRIVATE_SENTINEL');
    $job = Queue::connection('database')->pop();
    $job->fire();
    $job->delete();
    $record = $project->records()->sole();
    expect(json_encode($record))->not->toContain('PRIVATE_SENTINEL')
        ->and($record->payload['url'])->toContain('page=2')
        ->and(json_decode($record->payload['context'], true)['x']['region'])->toBe('south')
        ->and($project->issues()->sole()->message)->not->toContain('PRIVATE_SENTINEL');
    Http::assertSent(fn ($r) => $r->url() === 'https://fixture.invalid/hook' && ! str_contains($r->body(), 'PRIVATE_SENTINEL'));
    LaraowlServer::actingAs($user)->tool(QueryTelemetry::class, ['project' => $project->slug, 'type' => 'exception'])
        ->assertOk()->assertSee('south')->assertDontSee('PRIVATE_SENTINEL');
});

test('failed queue storage uses the same protected payload including configured keys', function () {
    config(['queue.default' => 'database', 'laraowl.intake.redact_keys' => ['customer_ref']]);
    $project = Project::factory()->create();
    $event = ['t' => 'log', 'context' => '{"customerRef":"PRIVATE_SENTINEL","region":"south"}',
        'headers' => '{"Cookie":"PRIVATE_SENTINEL"', 'message' => 'Bearer PRIVATE_SENTINEL'];
    $this->withToken($project->api_token)->postJson('/api/records', $event)->assertOk();
    $job = Queue::connection('database')->pop();
    app('queue.failer')->log('database', 'default', $job->getRawBody(), new RuntimeException('Synthetic failure'));
    $job->delete();
    $failed = DB::table('failed_jobs')->sole();
    expect($failed->payload)->not->toContain('PRIVATE_SENTINEL')->not->toContain('south');
    expect(DB::table('delivery_inbox')->sole()->body)->toContain('south')->not->toContain('PRIVATE_SENTINEL');
});

test('a native exception may have an empty message', function () {
    $project = Project::factory()->create();
    $this->withToken($project->api_token)->postJson('/api/records', ['t' => 'exception', 'v' => 3, 'class' => 'Sample', 'message' => ''])->assertOk();
    expect($project->issues()->sole()->message)->toBe('');
});
