<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\IngestService;
use App\Services\Releases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('release comparisons are scoped, replay safe, and alert once on a regression', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $project->alertRules()->create(['name' => 'Staging regression', 'event_type' => 'performance_anomaly', 'is_enabled' => true,
        'settings' => ['email_enabled' => false, 'inbox_enabled' => true, 'environment' => 'staging']]);
    $ingest = app(IngestService::class);
    $requests = fn ($version, $time, $service = 'php', $environment = 'staging') => array_fill(0, 20, [
        't' => 'request', 'service_name' => $service, 'environment' => $environment, 'duration' => $time, 'status_code' => 200, 'deploy' => $version, 'route_path' => '/test',
    ]);
    $ingest->ingest($project, $requests('v1.0.0', 100000));
    $ingest->ingest($project, $requests('v1.0.1', 50000, 'go'));
    $ingest->ingest($project, $requests('v1.0.1', 75000, 'php', 'production'));
    $batch = $requests('v1.1.0', 160000);
    foreach ([1, 2, 3] as $i) {
        $batch[$i]['status_code'] = 500;
    }
    $id = (string) Str::uuid();
    $ingest->ingest($project, $batch, $id);
    $ingest->ingest($project, $batch, $id);
    $report = Releases::report($project, null);
    expect($report['scopes'])->toHaveCount(3)
        ->and($report['items'])->toHaveCount(2)
        ->and($report['items'][0]['requests'])->toBe(20)
        ->and($report['items'][0]['comparison']['points'])->toEqual(15)
        ->and($report['items'][0]['comparison']['latency_change'])->toEqual(60)
        ->and($report['items'][0]['comparison']['signals'])->toBe(['Error rate', 'P95 latency']);
    $ingest->ingest($project, $batch);
    expect(DB::table('alert_deliveries')->where('target_type', 'releases')->count())->toBe(1);
    $this->actingAs($user)->get(route('insights', [$team, $project, 'tab' => 'releases']))->assertOk()
        ->assertInertia(fn ($page) => $page->component('dashboard/insights')->has('versions.items', 2));
});

test('issue resolution requires an explicit fix version and follows subsequent regressions', function () {
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $send = fn ($version) => app(IngestService::class)->ingest($project, [
        ['t' => 'exception', 'class' => 'TestFailure', 'message' => 'test', 'file' => 'test.php', 'line' => 2, 'deploy' => $version],
    ]);
    $send('v1.0.0');
    $issue = $project->issues()->firstOrFail();
    $url = route('issues.update', [$team, $project, $issue]);
    $this->actingAs($user)->patch($url, ['status' => 'resolved', 'fixed_release' => str_repeat('a', 64)])->assertSessionHasErrors('fixed_release');
    $this->patch($url, ['status' => 'resolved', 'fixed_release' => $issue->last_release])->assertSessionHasNoErrors();
    $send('v1.1.0');
    $history = Releases::issue($project, $issue->refresh())['history'];
    expect($history['first_release']->name)->toBe('v1.0.0')
        ->and($history['fixed_release']->name)->toBe('v1.0.0')
        ->and($history['last_release']->name)->toBe('v1.1.0')
        ->and($history['regressed_release']->name)->toBe('v1.1.0');
});
