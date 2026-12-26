<?php

use App\Models\Project;

test('compressed records are decoded once with the normal intake limits', function () {
    $project = Project::factory()->create();
    $send = fn ($raw, $encoding = 'gzip') => $this->call('POST', '/api/records', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_CONTENT_ENCODING' => $encoding,
        'HTTP_AUTHORIZATION' => 'Bearer '.$project->api_token,
    ], $raw);
    $batch = gzencode(json_encode(['records' => [['t' => 'log'], ['t' => 'log']]]));
    $send('bad')->assertStatus(400);
    $send(substr($batch, 0, -3))->assertStatus(400);
    $send($batch.$batch)->assertStatus(400);
    $send($batch, 'br')->assertStatus(415);
    $send(gzencode('{'))->assertStatus(422);
    config(['laraowl.intake.max_bytes' => 128]);
    $send(gzencode(str_repeat('x', 2048)))->assertStatus(413);
    config(['laraowl.intake.max_records' => 1]);
    $send($batch)->assertStatus(413);
    config(['laraowl.intake.max_records' => 2]);
    $send($batch)->assertOk();
    expect($project->records()->count())->toBe(2);
});
