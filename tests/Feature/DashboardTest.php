<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\IngestKeys;
use App\Services\IngestService;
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
