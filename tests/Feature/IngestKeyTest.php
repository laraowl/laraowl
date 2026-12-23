<?php

use App\Actions\Projects\CreateProject;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->team = $this->owner->currentTeam;
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->params = ['current_team' => $this->team, 'project' => $this->project];
    $this->path = '/'.$this->team->slug.'/'.$this->project->slug.'/ingest-keys';
});

test('settings exclude credentials even inside alert rules and leave stored destinations intact on rename', function () {
    $this->project->update(['settings' => ['cloudflare' => ['api_token' => 'CF_PRIVATE']]]);
    $integration = $this->project->integrations()->create([
        'type' => 'gotify', 'name' => 'Ops', 'is_enabled' => true,
        'data' => ['app_token' => 'GOTIFY_PRIVATE', 'server_url' => 'https://private.example.test'],
        'last_error' => 'PROVIDER_PRIVATE',
    ]);
    $this->project->alertRules()->create(['name' => 'Alerts', 'event_type' => 'new_exception', 'settings' => []])
        ->integrations()->attach($integration);
    $this->actingAs($this->owner)->get(route('project.settings', $this->params))
        ->assertOk()->assertDontSee($this->project->api_token)
        ->assertDontSee('GOTIFY_PRIVATE')->assertDontSee('CF_PRIVATE')->assertDontSee('PROVIDER_PRIVATE')
        ->assertDontSee('private.example.test');
    $this->patch(route('integrations.update', [...$this->params, 'integration' => $integration]), [
        'name' => 'Renamed', 'is_enabled' => true, 'data' => ['app_token' => ''],
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($integration->fresh()->data)->toBe($integration->data);
    $this->patchJson(route('integrations.update', [...$this->params, 'integration' => $integration]), [
        'name' => 'Renamed', 'is_enabled' => true, 'data' => ['server_url' => 'https://other.example.test'],
    ])->assertUnprocessable();
    expect($integration->fresh()->data)->toBe($integration->data);
});

test('write-only keys support overlap and explicit revocation without disclosing prior values', function () {
    $old = $this->project->api_token;
    $issue = fn () => $this->actingAs($this->owner)->postJson($this->path, ['name' => 'Worker'])
        ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json();
    $a = $issue();
    $b = $issue();
    expect($a['token'])->not->toBe($b['token']);
    expect(json_encode(DB::table('project_ingest_keys')->get()))->not->toContain($a['token']);
    $this->get(route('project.settings', $this->params))->assertOk()->assertDontSee($a['token'])->assertDontSee($b['token'])->assertSee($a['prefix']);
    $send = fn ($token) => $this->postJson('/api/records', ['t' => 'log'], ['X-Laraowl-Token' => $token]);
    foreach ([$a['token'], $b['token'], $old] as $token) {
        $send($token)->assertOk();
    }
    $this->deleteJson($this->path.'/'.$a['id'])->assertNoContent();
    $send($a['token'])->assertUnauthorized();
    $this->deleteJson($this->path.'/legacy')->assertNoContent();
    $send($old)->assertUnauthorized();
    $send($b['token'])->assertOk();
    $this->assertDatabaseCount('records', 4);
});

test('key management is restricted to project administrators and never crosses project boundaries', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $this->actingAs($member)->postJson($this->path, ['name' => 'Worker'])->assertForbidden();
    $this->deleteJson($this->path.'/legacy')->assertForbidden();
    $admin = User::factory()->create();
    $this->team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $key = $this->actingAs($admin)->postJson($this->path, ['name' => 'Worker'])->assertCreated()->json();
    $other = Project::factory()->create(['team_id' => $this->team->id]);
    $this->deleteJson('/'.$this->team->slug.'/'.$other->slug.'/ingest-keys/'.$key['id'])->assertNotFound();
    $this->withToken($key['token'])->postJson('/api/ingest', ['t' => 'log', 'project_id' => $other->id])->assertOk();
    expect($this->project->records()->count())->toBe(1)->and($other->records()->count())->toBe(0);
});

test('keys expire and never authorize the web dashboard or MCP', function () {
    $key = $this->actingAs($this->owner)->postJson($this->path, ['name' => 'Short', 'expires_in_days' => 1])->assertCreated()->json();
    auth()->logout();
    $this->app['auth']->forgetGuards();
    $this->withToken($key['token']);
    $this->getJson(route('dashboard', $this->params))->assertUnauthorized();
    $this->postJson('/mcp', [])->assertUnauthorized();
    $this->postJson('/api/records', ['t' => 'query'])->assertOk();
    $this->travel(25)->hours();
    $this->postJson('/api/records', ['t' => 'query'])->assertUnauthorized();
});

test('new projects have no working legacy credential', function () {
    $project = app(CreateProject::class)->handle($this->team, 'New project', null, 'alerts@example.test');
    $this->withToken($project->api_token)->postJson('/api/records', ['t' => 'log'])->assertUnauthorized();
    expect($project->fresh()->legacy_token_revoked_at)->not->toBeNull();
});

test('unsuccessful integration delivery never exposes the provider body', function () {
    Http::fake(['https://fixture.invalid/*' => Http::response('PRIVATE_PROVIDER_BODY', 503)]);
    $integration = $this->project->integrations()->create(['name' => 'Test', 'type' => 'webhook', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    $this->actingAs($this->owner)->post(route('integrations.test', [...$this->params, 'integration' => $integration]))->assertSessionHasErrors('integration');
    expect($integration->fresh()->status)->toBe('failing')->and($integration->fresh()->last_error)->not->toContain('PRIVATE_PROVIDER_BODY');
});
