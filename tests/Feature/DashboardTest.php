<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestKeys;
use App\Services\IngestService;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;

test('guests are redirected to the login page', function () {
    $response = $this->get('/dashboard');
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);

    $response = $this
        ->actingAs($user)
        ->get(route('dashboard', ['current_team' => $team->slug, 'project' => $project->slug]));

    $response
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('currentProject', [
                'id' => $project->id,
                'team_id' => $team->id,
                'name' => $project->name,
                'slug' => $project->slug,
                'uptime_monitoring_enabled' => $project->uptime_monitoring_enabled,
            ]));
});

test('the SDK card shows the server and key status only to project managers', function () {
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id, 'legacy_token_revoked_at' => now()]);
    $url = "/$team->slug/$project->slug/dashboard";

    $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('sdkSetup', ['hasKey' => false, 'serverUrl' => url('/')]));
    $key = IngestKeys::issue($project, 'Test', 1);
    $this->get($url)->assertDontSee($key['token'])->assertInertia(fn (Assert $page) => $page
        ->where('sdkSetup.hasKey', true));
    $this->travel(2)->days();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('sdkSetup.hasKey', false));

    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $this->actingAs($member)->get($url)->assertInertia(fn (Assert $page) => $page->where('sdkSetup', null));
});

test('first telemetry hides SDK setup even when the selected time range has no requests', function () {
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $url = "/$team->slug/$project->slug/dashboard?period=1h";
    $this->actingAs($user)->get($url)->assertInertia(fn (Assert $page) => $page->where('sdkSetup.hasKey', true));
    app(IngestService::class)->ingest($project, [['t' => 'request', 'status_code' => 200]]);
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('total_requests', 1)->where('sdkSetup', null));
    $this->travel(2)->hours();
    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('total_requests', 0)->where('sdkSetup', null));
    $project->records()->delete();
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('sdkSetup', null));
});

test('dashboard lists survive initial and partial Inertia loads from the snapshot store', function () {
    $this->freezeTime();
    config([
        'cache.stores.serialized' => ['driver' => 'array', 'serialize' => true],
        'laraowl.dashboard_cache_store' => getenv('OWL_TEST_REDIS') === '1' ? 'redis' : 'serialized',
        'laraowl.dashboard_cache_seconds' => 30,
    ]);
    $user = User::factory()->create();
    $team = $user->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    app(IngestService::class)->ingest($project, [
        ['t' => 'request', 'user' => '9'],
        ['t' => 'exception', 'user' => '9', 'class' => 'RuntimeException', 'message' => 'Failed'],
    ]);
    $url = "/$team->slug/$project->slug/dashboard?period=1h";
    $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('active_users', 1)->has('impacted_users', 1)->has('recent_issues', 1));

    DB::enableQueryLog();
    $response = $this->get($url, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) Inertia::getVersion(),
        'X-Inertia-Partial-Component' => 'dashboard/index',
        'X-Inertia-Partial-Data' => 'active_users,impacted_users,recent_issues',
    ])->assertOk();
    $props = json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->props;
    foreach (['active_users', 'impacted_users', 'recent_issues'] as $field) {
        expect($props->$field)->toBeArray()->toHaveCount(1);
    }
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn ($sql) => str_contains($sql, 'record_rollups')))->toBeEmpty();
});
