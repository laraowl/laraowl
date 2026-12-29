<?php

use App\Models\Project;
use App\Models\User;
use App\Services\Dependencies\Feed;
use App\Services\Dependencies\Matcher;
use App\Services\Dependencies\Monitor;
use App\Services\Dependencies\Overview;
use Illuminate\Support\Facades\Http;

test('project inventory is isolated from records, visible on insights and muted only by managers', function () {
    $user = User::factory()->create();
    $project = Project::factory()->create(['team_id' => $user->currentTeam->id, 'api_token' => 'dep-test']);
    $data = ['ecosystem' => 'Go', 'source' => 'binary', 'instance' => hash('sha256', 'instance'), 'digest' => hash('sha256', 'demo'), 'items' => [['example.org/demo', '1.3.0', 'linked']]];
    $event = ['t' => 'custom-event', 'timestamp' => microtime(true), 'payload' => ['inventory_v1' => $data]];
    $this->withToken('dep-test')->postJson('/api/records', ['records' => [$event, $event]])->assertOk();
    expect($project->records()->count())->toBe(0);
    Feed::import('Go', [['id' => 'GO-TEST', 'modified' => now()->toAtomString(), 'database_specific' => ['severity' => 'high'], 'affected' => [['package' => ['ecosystem' => 'Go', 'name' => 'example.org/demo'], 'ranges' => [['type' => 'SEMVER', 'events' => [['introduced' => '0'], ['fixed' => '1.3.1']]]]]]]], true);
    expect(app(Monitor::class)->run())->toBe(1);
    $issue = $project->issues()->sole();
    expect(Overview::banner($project))->toBe(1);
    $this->actingAs($user)->get($issue->url())->assertOk()->assertInertia(fn ($p) => $p->where('dependency.fixed', '1.3.1'));
    $this->get(route('insights', [$user->currentTeam, $project, 'tab' => 'dependencies']))->assertOk()->assertInertia(fn ($p) => $p->where('dependencies.items.0.name', 'example.org/demo'));
    $url = route('issues.dependency-mute', [$user->currentTeam, $project, $issue]);
    $this->actingAs(User::factory()->create())->post($url, ['days' => 7, 'reason' => 'test'])->assertStatus(403);
    $this->actingAs($user)->post($url, ['days' => 7, 'reason' => 'reviewing'])->assertRedirect();
    expect(Overview::banner($project))->toBe(0);
});
test('packagist constraints include prerelease versions and do not upload package lists', function () {
    Http::preventStrayRequests();
    Http::fake(['https://packagist.org/api/security-advisories/*' => Http::response(['advisories' => ['qa/demo' => [['advisoryId' => 'PKSA-qa-only', 'title' => 'fixture', 'affectedVersions' => '<1.2.0', 'severity' => 'moderate']]]])]);
    Feed::packagist();
    $report = (new Matcher)->scan('Packagist', [['qa/demo', '1.1.9', 'direct'], ['qa/demo', '1.2.0', 'transitive']]);
    expect($report[0]['findings']['PKSA-qa-only']['severity'])->toBe('medium')->and($report[1]['findings'])->toBe([]);
    Http::assertSent(fn ($r) => $r->url() === 'https://packagist.org/api/security-advisories/?updatedSince=1');
});
