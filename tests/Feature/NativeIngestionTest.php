<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Support\TelemetryPrivacy;

test('both native routes retain single, list and wrapped submissions', function (string $endpoint, bool $wrapped, bool $list) {
    $project = Project::factory()->create();
    $event = ['t' => 'custom-event', 'v' => 1, 'name' => 'payment.received', 'properties' => ['items' => 2]];
    $records = $list ? [$event, ['t' => 'exception', 'v' => 3, 'class' => 'RuntimeException', 'message' => 'Synthetic']] : $event;
    $body = $wrapped ? ['records' => $records] : $records;
    $headers = $wrapped ? ['X-Laraowl-Token' => $project->api_token] : ['Authorization' => 'Bearer '.$project->api_token];

    $this->postJson($endpoint, $body, $headers)->assertOk()->assertExactJson(['message' => 'Data ingested successfully.']);
    expect(Record::where('project_id', $project->id)->orderBy('id')->get()->pluck('payload')->all())
        ->toEqual($list ? $records : [$event]);
})->with(['/api/records', '/api/ingest'])->with([true, false])->with([true, false]);

test('flat heartbeat fields take priority and partial updates keep the previous interval', function () {
    $project = Project::factory()->create();
    $this->withToken($project->api_token);
    $nested = ['t' => 'heartbeat', 'v' => 1, 'payload' => ['slug' => 'shipping', 'name' => 'Shipping', 'interval' => 7]];
    $this->postJson('/api/records', ['records' => [$nested]])->assertOk();
    $this->assertDatabaseHas('heartbeats', ['project_id' => $project->id, 'slug' => 'shipping', 'interval_minutes' => 7]);
    $this->postJson('/api/ingest', ['slug' => 'shipping', 'interval' => 12] + $nested)->assertOk();
    $this->postJson('/api/records', ['t' => 'heartbeat', 'slug' => 'shipping'])->assertOk();
    $beat = $project->heartbeats()->sole();
    expect($beat->name)->toBe('Shipping')->and((int) $beat->interval_minutes)->toBe(12)
        ->and($beat->last_seen_at)->not->toBeNull()
        ->and(Record::orderBy('id')->first()->payload)->toEqual($nested);
});

test('invalid batches are rejected before scheduling any records', function (array $record) {
    $project = Project::factory()->create();
    $this->withToken($project->api_token)
        ->postJson('/api/records', ['records' => [['t' => 'log', 'message' => 'valid'], $record]])
        ->assertUnprocessable();
    $this->assertDatabaseCount('records', 0);
})->with([
    'missing type' => [[]],
    'invalid type' => [['t' => ['log']]],
    'bad heartbeat interval' => [['t' => 'heartbeat', 'payload' => ['interval' => -1]]],
    'malformed heartbeat' => [['t' => 'heartbeat', 'slug' => ['invalid']]],
]);

test('query and task thresholds support the native and previous keys', function (string $type, string $field, string $key) {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $this->actingAs($user)->post(route('thresholds.store', ['current_team' => $team, 'project' => $project]), [
        'type' => $type, 'key' => $key, 'value' => 50,
    ])->assertSessionHasNoErrors()->assertRedirect();

    $record = ['t' => $type, $field => $key];
    $this->withToken($project->api_token)->postJson('/api/records', ['records' => [
        $record + ['duration' => 50_000], $record + ['duration' => 50_001],
    ]])->assertOk();

    $issue = $project->issues()->sole();
    expect($issue->title)->toBe('Slow '.ucfirst($type).': '.$key)
        ->and($issue->records()->count())->toBe(1)
        ->and($issue->records()->sole()->fingerprint)->not->toBeNull();
})->with([
    ['query', 'sql', 'select total from orders where id = ?'],
    ['scheduled-task', 'name', 'billing:sync'],
    ['scheduled-task', 'command', 'billing:sync'],
]);

test('an invalid heartbeat body returns JSON even without an Accept header', function () {
    $project = Project::factory()->create();
    $this->withToken($project->api_token)
        ->post('/api/ingest', ['t' => 'heartbeat', 'payload' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['records.0.payload']);
    $this->assertDatabaseCount('heartbeats', 0);
    $this->assertDatabaseCount('ingest_receipts', 0);
});

test('native activity retains readable SDK labels and strips credentials', function () {
    $project = Project::factory()->create();
    $records = [
        ['t' => 'request', 'url' => 'https://user:secret@example.test/orders/42?token=private&page=2#private', 'route_path' => '/orders/{order}'],
        ['t' => 'outgoing-request', 'url' => 'https://api.example.test/products?signature=private'],
        ['t' => 'query', 'sql' => "select * from orders where user = 'private' and id = ?", 'connection' => 'pgsql'],
        ['t' => 'cache-event', 'key' => 'catalog:42', 'store' => 'redis', 'type' => 'hit'],
        ['t' => 'cache-event', 'key' => 'session:private', 'store' => 'redis', 'type' => 'miss'],
    ];
    $this->withToken($project->api_token)->postJson('/api/records', array_map(fn ($r) => $r + ['v' => 1], $records))->assertOk();
    $rows = $project->records()->orderBy('id')->get()->pluck('payload');
    expect($rows->toJson())->not->toContain('private', 'user:secret')
        ->and($rows[0]['url'])->toBe('https://example.test/orders/42?token=[REDACTED]&page=2')
        ->and($rows[0]['route_path'])->toBe('/orders/{order}')
        ->and($rows[1]['host'])->toBe('api.example.test')
        ->and($rows[2]['sql'])->toBe('select * from orders where user = ? and id = ?')
        ->and($rows[2]['connection'])->toBe('pgsql')
        ->and($rows[3]['key'])->toBe('catalog:42')
        ->and($rows[4]['key'])->toBe('[REDACTED]');
});

test('custom properties are filtered before storage', function () {
    $props = ['currency' => 'USD', 'card_number' => 'example', 'cardCvv' => 123, 'verificationCode' => 'sample', 'otp_code' => 'sample', 'otp' => '123456', 'passphrase' => 'example', 'nested' => ['other' => 4242424242424242]];
    $clean = (new TelemetryPrivacy)->clean([['t' => 'custom-event', 'properties' => $props]]);
    $expected = ['currency' => 'USD', 'card_number' => '[REDACTED]', 'cardCvv' => '[REDACTED]', 'verificationCode' => '[REDACTED]', 'otp_code' => '[REDACTED]', 'otp' => '[REDACTED]', 'passphrase' => '[REDACTED]', 'nested' => ['other' => '[REDACTED]']];
    expect($clean[0]['properties'])->toBe($expected);
});
