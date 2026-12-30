<?php

use App\Actions\Projects\CreateProject;
use App\Models\Project;
use App\Models\User;
use App\Services\Dependencies\Feed;
use App\Services\Dependencies\Inventory;
use App\Services\Dependencies\Monitor;
use App\Services\Dependencies\Policy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->actor = User::factory()->create();
    $this->proj = Project::factory()->create(['team_id' => $this->actor->currentTeam->id]);
    $this->rule = $this->proj->alertRules()->create(['event_type' => Policy::EVENT, 'name' => 'Dependency', 'settings' => ['email_enabled' => false], 'is_enabled' => true]);
    $this->proj->alertRules()->create(['event_type' => 'security', 'name' => 'Security', 'settings' => ['email_enabled' => false], 'is_enabled' => true]);
    $this->notices = fn () => DB::table('alert_deliveries')->where('transport', 'inbox')->where('project_id', $this->proj->id)->count();
    $this->feed = function ($level) {
        Feed::import('Go', [['id' => 'GO-TEST', 'modified' => now()->toAtomString(), 'database_specific' => ['severity' => $level],
            'affected' => [['package' => ['ecosystem' => 'Go', 'name' => 'test.invalid/example'], 'versions' => ['1.0.0']]]]], true);
    };
    $this->tick = time() - 80;
    $this->send = function ($version = '1.0.0', $environment = 'production') {
        $data = ['instance' => hash('sha256', 'test'), 'digest' => hash('sha256', $version), 'ecosystem' => 'Go', 'source' => 'binary', 'items' => [['test.invalid/example', $version, 'linked']]];
        Inventory::receive($this->proj->fresh(), ['timestamp' => ++$this->tick, 'environment' => $environment, 'payload' => ['inventory_v1' => $data]]);
        app(Monitor::class)->run();
    };
});
test('a new project reports all severities but only high and critical notify and open issues by default', function ($severity, $expected) {
    $this->proj = app(CreateProject::class)->handle($this->actor->currentTeam, 'Shop', null, 'owner@example.com');
    $rule = $this->proj->alertRules()->where('event_type', Policy::EVENT)->sole();
    expect($rule->settings['inbox_enabled'])->toBeTrue()
        ->and($rule->settings['email_enabled'])->toBeFalse()
        ->and($rule->integrations()->count())->toBe(0);

    ($this->feed)($severity);
    ($this->send)();
    expect(DB::table('dependency_findings')->sole()->severity)->toBe($severity)
        ->and($this->proj->issues()->count())->toBe($expected)
        ->and(($this->notices)())->toBe($expected);

    ($this->feed)($severity);
    ($this->send)();
    expect(($this->notices)())->toBe($expected);
    ($this->send)('1.0.1');
    ($this->send)('1.0.1');
    expect(($this->notices)())->toBe(2 * $expected)
        ->and(DB::table('alert_deliveries')->where('project_id', $this->proj->id)->where('title', 'like', 'Resolved · %')->count())->toBe($expected);
})->with([['unknown', 0], ['low', 0], ['medium', 0], ['high', 1], ['critical', 1]]);

test('the inherited default reaches project settings and explicit server choices still win', function () {
    $team = $this->actor->currentTeam;
    $this->actingAs($this->actor)->get(route('project.settings', [$team, $this->proj, 'tab' => 'dependencies']))
        ->assertOk()->assertInertia(fn ($p) => $p->where('dependencySettings.alerts', null)
            ->where('dependencySettings.inherited', 'high')->where('dependencySettings.issues', 'high'));

    config(['dependencies.alert_level' => 'critical']);
    ($this->feed)('high');
    ($this->send)();
    expect($this->proj->issues()->count())->toBe(1)->and(($this->notices)())->toBe(0);
});

test('dependency rule sends once, resolves once, reopens and respects ignored status', function () {
    ($this->feed)('critical');
    ($this->send)();
    ($this->feed)('critical');
    ($this->send)();
    expect(($this->notices)())->toBe(1);
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->value('category'))->toBe(Policy::EVENT);
    ($this->send)('1.0.1');
    expect(($this->notices)())->toBe(2);
    ($this->send)();
    $issue = $this->proj->issues()->sole();
    expect($issue->regressions)->toBe(1)->and(($this->notices)())->toBe(3);
    $issue->update(['status' => 'ignored']);
    ($this->send)('1.0.1');
    ($this->send)();
    expect($issue->refresh()->status)->toBe('ignored')->and(($this->notices)())->toBe(3);
});
test('notification and issue thresholds are independent', function ($issues, $alerts, $severity, $count, $notices) {
    $this->proj->update(['settings' => ['dependencies' => compact('issues', 'alerts')]]);
    ($this->feed)($severity);
    ($this->send)();
    expect(DB::table('dependency_findings')->count())->toBe(1)
        ->and($this->proj->issues()->count())->toBe($count)->and(($this->notices)())->toBe($notices);
})->with([['none', 'low', 'low', 0, 1], ['low', 'none', 'critical', 1, 0], ['high', 'critical', 'high', 1, 0], ['medium', 'medium', 'medium', 1, 1], ['critical', 'high', 'medium', 0, 0]]);
test('team defaults, project overrides and pause require permission', function () {
    $team = $this->actor->currentTeam;
    $url = route('projects.dependencies.update', [$team, $this->proj]);
    $data = ['alerts' => 'critical', 'issues' => 'none', 'enabled' => true];
    expect(Policy::alerts($this->proj))->toBe('high');
    $this->actingAs(User::factory()->create())->patch($url, $data)->assertForbidden();
    $this->actingAs($this->actor)->patch(route('teams.update', $team), ['name' => $team->name, 'dependency_alert_level' => 'medium'])->assertSessionHasNoErrors();
    expect(Policy::alerts($this->proj->fresh()))->toBe('medium');
    $this->patch($url, ['alerts' => 'invalid'] + $data)->assertSessionHasErrors('alerts');
    $this->patch($url, $data)->assertSessionHasNoErrors();
    expect(Policy::alerts($this->proj->fresh()))->toBe('critical');
    $this->patch($url, ['enabled' => false] + $data)->assertSessionHasNoErrors();
    ($this->feed)('critical');
    ($this->send)();
    expect(DB::table('dependency_instances')->count())->toBe(0);
    $this->patch($url, ['alerts' => null] + $data)->assertSessionHasNoErrors();
    expect(Policy::alerts($this->proj->fresh()))->toBe('medium');
});
test('new advisory without a new inventory, environmental filters, silence and suppressed recovery', function () {
    $this->rule->update(['settings' => ['environment' => 'production', 'email_enabled' => false]]);
    ($this->send)();
    expect($this->proj->issues()->count())->toBe(0);
    ($this->feed)('critical');
    app(Monitor::class)->run();
    ($this->send)('1.0.0', 'staging');
    expect($this->proj->issues()->count())->toBe(2)->and(($this->notices)())->toBe(1);
    $this->proj->update(['settings' => ['dependencies' => ['alerts' => 'none']]]);
    ($this->send)('1.0.1');
    expect(($this->notices)())->toBe(1);
    DB::table('dependency_instances')->update(['seen_at' => now()->subDays(4), 'dirty' => true]);
    app(Monitor::class)->run();
    expect($this->proj->issues()->where('status', 'open')->count())->toBe(1);
});

test('alert simulation uses the inherited level and never sends a notification', function () {
    $team = $this->actor->currentTeam;
    $this->actingAs($this->actor);
    $url = route('alerts.preview', [$team, $this->proj]);
    $sample = ['priority' => 'high', 'environment' => 'production', 'count' => 1, 'users' => 0];
    $body = ['name' => 'Dependency', 'event_type' => Policy::EVENT, 'sample' => $sample, 'settings' => ['email_enabled' => false]];
    $this->postJson($url, $body)->assertOk()->assertJsonPath('matches', true);
    $body['sample']['priority'] = 'medium';
    $this->postJson($url, $body)->assertOk()->assertJsonPath('matches', false);
    $team->forceFill(['dependency_alert_level' => 'medium'])->save();
    $this->postJson($url, $body)->assertOk()->assertJsonPath('matches', true);
    $this->proj->update(['settings' => ['dependencies' => ['alerts' => 'none']]]);
    $this->postJson($url, $body)->assertOk()->assertJsonPath('matches', false);
    expect(($this->notices)())->toBe(0);
});

test('disabled rules keep findings, and enabling them does not flood existing findings', function () {
    $this->rule->update(['is_enabled' => false]);
    ($this->feed)('critical');
    ($this->send)();
    expect($this->proj->issues()->count())->toBe(1)->and(($this->notices)())->toBe(0);
    $this->rule->update(['is_enabled' => true]);
    ($this->feed)('critical');
    app(Monitor::class)->run();
    ($this->send)('1.0.1');
    expect(($this->notices)())->toBe(0);
});

test('updating project settings preserves other settings and no duplicate rule is added', function () {
    $team = $this->actor->currentTeam;
    $this->proj->update(['settings' => ['security' => ['notifications' => false]]]);
    $this->actingAs($this->actor)->patch(route('projects.dependencies.update', [$team, $this->proj]), ['alerts' => 'none', 'issues' => 'medium', 'enabled' => true])->assertRedirect();
    expect($this->proj->refresh()->settings['security']['notifications'])->toBeFalse();
    $this->get(route('project.settings', [$team, $this->proj, 'tab' => 'dependencies']))->assertOk()->assertInertia(fn ($p) => $p->where('dependencySettings.alerts', 'none')->where('dependencySettings.issues', 'medium')->where('event_types.vulnerable_dependency', 'Vulnerable dependency'));
    expect($this->proj->alertRules()->where('event_type', Policy::EVENT)->count())->toBe(1);
});
