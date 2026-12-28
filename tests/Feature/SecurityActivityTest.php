<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestService;
use App\Services\SecurityActivity;

test('issue activity is private, paged and excludes credentials and unlinked requests', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create();
    $project->team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $issue = $project->issues()->create(['hash' => 'activity', 'type' => 'security', 'title' => 'Scan', 'message' => 'test', 'status' => 'open', 'priority' => 'high']);
    foreach (range(1, 25) as $n) {
        $project->records()->create(['type' => 'request', 'created_at' => now(), 'issue_id' => $issue->id, 'payload' => [
            'status_code' => $n === 1 ? 200 : ($n === 2 ? 500 : 404), 'method' => 'GET', 'ip' => '192.0.2.8',
            'url' => $n === 24 ? '/reset-password/CANARY' : 'https://CANARY@example.org/path/'.$n.'?code=CANARY#secret',
            'user_agent' => 'curl/1 CANARY',
        ]]);
    }
    $project->records()->create(['type' => 'request', 'created_at' => now(), 'payload' => ['url' => '/CANARY']]);
    $url = route('issues.security-activity', [$project->team->slug, $project->slug, $issue]);
    $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
    $page = $this->actingAs($user)->getJson($url)->assertOk()->assertJsonCount(20, 'items')
        ->assertJsonPath('items.0.path', '/path/25')->assertJsonPath('items.0.agent', 'curl')
        ->assertJsonPath('summary.sample', 25)->assertJsonPath('summary.success', 1)->assertJsonPath('summary.errors', 1)
        ->assertJsonPath('items.0.ip', '192.0.2.8')->assertDontSee('CANARY');
    $this->getJson($url.'?before='.$page->json('next'))->assertJsonCount(5, 'items')->assertJsonPath('next', null)->assertJsonPath('items.0.path', '/path/5');
    $this->getJson($url.'?before=-1')->assertUnprocessable();
    expect(SecurityActivity::read($project, $issue, 0, false)['items'][0]['ip'])->toBeNull();
    $issue->update(['type' => 'exception']);
    $this->getJson($url)->assertNotFound();
});

test('the scan window includes retained precursors without creating extra occurrences', function () {
    $p = Project::factory()->create();
    $traffic = [];
    foreach (range(1, 10) as $i) {
        $traffic[] = ['t' => 'request', 'status_code' => 404, 'url' => "/sample/$i", 'timestamp' => microtime(true), 'trace_id' => bin2hex(random_bytes(16)),
            'headers' => ['User-Agent' => ['Nikto']], 'ip' => '192.0.2.55'];
    }
    app(IngestService::class)->ingest($p, $traffic);
    $issue = $p->issues()->sole();
    $activity = SecurityActivity::read($p, $issue, 0, false);
    expect($activity['window'])->toHaveCount(10)->and($activity['items'])->toHaveCount(1)->and($activity['summary']['unique'])->toBe(10);
    $p->records()->oldest('id')->first()->delete();
    expect(SecurityActivity::read($p, $issue, 0, false)['window'])->toHaveCount(9);
});
