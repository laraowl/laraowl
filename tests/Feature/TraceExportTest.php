<?php

use App\Models\Project;

function traceFixture(): array
{
    return ['resourceSpans' => [['resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => 'checkout']]]],
        'scopeSpans' => [['scope' => ['name' => 'fixture'], 'spans' => [[
            'traceId' => str_repeat('ab', 16), 'spanId' => str_repeat('cd', 8), 'name' => 'POST /orders', 'kind' => 2,
            'startTimeUnixNano' => '1700000000000000123', 'endTimeUnixNano' => '1700000000000001456',
            'attributes' => [['key' => 'http.request.header.authorization', 'value' => ['stringValue' => 'PRIVATE_SENTINEL']]],
        ]]]]]]];
}
test('OTLP is opt in, authenticated, isolated and accepts partial success', function () {
    $project = Project::factory()->create();
    $fixture = traceFixture();
    $this->postJson('/v1/traces', $fixture)->assertNotFound();
    config(['laraowl.otlp.enabled' => true]);
    $this->postJson('/v1/traces', $fixture)->assertUnauthorized();
    $this->withToken($project->api_token);
    $fixture['resourceSpans'][0]['scopeSpans'][0]['spans'][] = ['name' => 'bad'];
    $this->postJson('/v1/traces', $fixture)->assertOk()->assertJsonPath('partialSuccess.rejectedSpans', '1');
    $this->postJson('/v1/traces', traceFixture())->assertOk();
    $span = $project->records()->sole();
    expect($span->service_name)->toBe('checkout')->and($span->event_ns)->toBe(1700000000000000123)
        ->and($span->duration_ns)->toBe(1333)->and(json_encode($span->payload))->not->toContain('PRIVATE_SENTINEL');
    $other = Project::factory()->create();
    $this->withToken($other->api_token)->postJson('/v1/traces', traceFixture())->assertOk();
    expect($other->records()->count())->toBe(1);
});
test('binary Protobuf from protoc decodes identically through gzip', function () {
    config(['laraowl.otlp.enabled' => true]);
    $project = Project::factory()->create();
    $send = fn ($body, $encoding = 'identity') => $this->call('POST', '/v1/traces', [], [], [], [
        'CONTENT_TYPE' => 'application/x-protobuf', 'HTTP_AUTHORIZATION' => 'Bearer '.$project->api_token, 'HTTP_CONTENT_ENCODING' => $encoding,
    ], $body);
    $bytes = base64_decode(trim(file_get_contents(base_path('tests/Fixtures/trace.pb.base64'))));
    $send($bytes)->assertOk()->assertHeader('Content-Type', 'application/x-protobuf')->assertContent('');
    $send(gzencode($bytes), 'gzip')->assertOk();
    $row = $project->records()->sole();
    expect($row->span_hex)->toBe(str_repeat('cd', 8))->and($row->event_ns)->toBe(1700000000000000123)->and($row->payload['name'])->toBe('POST /orders');
    $send("\x0a\x80")->assertStatus(400);
    $send('bad', 'gzip')->assertStatus(400);
    config(['laraowl.intake.max_bytes' => 128]);
    $send(gzencode(str_repeat('x', 10000)), 'gzip')->assertStatus(413);
});
test('trace receiver rejects invalid identifiers and throttles within project', function () {
    config(['laraowl.otlp.enabled' => true, 'laraowl.otlp.per_minute' => 1]);
    $project = Project::factory()->create();
    $bad = traceFixture();
    $bad['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['traceId'] = str_repeat('0', 32);
    $this->withToken($project->api_token)->postJson('/v1/traces', $bad)->assertStatus(400);
    $this->postJson('/v1/traces', traceFixture())->assertStatus(429)->assertHeader('Retry-After');
    $this->assertDatabaseCount('records', 0);
});
