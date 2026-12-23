<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Http;

test('members can read telemetry but cannot read configuration or change the project', function () {
    Http::preventStrayRequests();
    $project = Project::factory()->create();
    $user = User::factory()->create();
    $project->team->members()->attach($user, ['role' => TeamRole::Member->value]);
    $params = ['current_team' => $project->team, 'project' => $project];
    $this->actingAs($user)->get(route('dashboard', $params))->assertOk()->assertDontSee($project->api_token);
    foreach (['project.settings', 'integrations.index', 'alerts.index', 'firewall.rules'] as $name) {
        $this->get(route($name, $params))->assertForbidden()->assertDontSee($project->api_token);
    }
    foreach (['integrations.store', 'alerts.store', 'thresholds.store', 'firewall.attack-mode.toggle'] as $name) {
        $this->postJson(route($name, $params))->assertForbidden();
    }
    $this->patchJson(route('projects.update', $params), ['name' => 'Changed'])->assertForbidden();
    $this->patchJson(route('projects.cloudflare', $params))->assertForbidden();
    $this->deleteJson(route('projects.destroy', $params))->assertForbidden();
    expect($project->fresh()->name)->toBe($project->name);
});

test('administrators can configure a project but only the owner can delete it', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $team = $owner->currentTeam;
    $team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $params = ['current_team' => $team, 'project' => $project];
    $this->actingAs($admin)->post(route('thresholds.store', $params), [
        'type' => 'query', 'key' => 'select 1', 'value' => 50,
    ])->assertRedirect()->assertSessionHasNoErrors();
    $this->delete(route('projects.destroy', $params))->assertForbidden();
    $this->actingAs($owner)->delete(route('projects.destroy', $params))->assertRedirect();
    $this->assertDatabaseMissing('projects', ['id' => $project->id]);
});

test('issue assignment requires current team membership and supports unassigning', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $team = $owner->currentTeam;
    $project = Project::factory()->create(['team_id' => $team->id]);
    $issue = $project->issues()->create(['hash' => 'sample', 'title' => 'Sample', 'message' => 'Example', 'type' => 'exception']);
    $url = route('issues.update', ['current_team' => $team, 'project' => $project, 'issue' => $issue]);
    $this->actingAs($owner)->patchJson($url, ['assigned_to' => $other->id])->assertUnprocessable();
    $team->members()->attach($other, ['role' => TeamRole::Member->value]);
    $this->patch($url, ['assigned_to' => $other->id])->assertRedirect()->assertSessionHasNoErrors();
    expect((int) $issue->fresh()->assigned_to)->toBe($other->id);
    $this->patch($url, ['assigned_to' => null])->assertRedirect()->assertSessionHasNoErrors();
    expect($issue->fresh()->assigned_to)->toBeNull()
        ->and($issue->activities()->where('type', 'assignment')->count())->toBe(2);
});
