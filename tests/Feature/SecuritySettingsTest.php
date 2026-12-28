<?php

use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\User;
use App\Services\AlertService;
use App\Services\SecurityPolicy;
use App\Services\SecurityService;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    $this->freezeTime();
    $this->actingAs($this->owner = User::factory()->create());
    $this->project = Project::factory()->create([
        'team_id' => $this->owner->currentTeam->id,
        'settings' => ['unrelated' => true],
    ]);
    $this->base = '/'.$this->owner->currentTeam->slug.'/'.$this->project->slug;
    $this->settings = ['sensitivity' => 'balanced', 'notifications' => true, 'recovery_minutes' => 60, 'disabled_rules' => []];

    // Supply deterministic detector output. These tests exercise the downstream policy and HTTP routes.
    $this->finding = function (string $route = '/orders', string $field = 'item', int $score = 70, string $rule = 'access_burst') {
        $project = $this->project->fresh();
        $record = $project->records()->create([
            'type' => 'request', 'created_at' => now(),
            'payload' => ['method' => 'GET', 'route_path' => $route, 'status_code' => 403],
        ]);
        app(SecurityService::class)->applyFinding($project, $record, [
            'score' => $score, 'confidence' => 'high', 'reasons' => ['Repeated restricted access.'],
            'threats' => [['type' => $rule, 'source' => 'query', 'field' => $field]],
        ]);

        return $record->refresh();
    };
});

test('project managers can tune security without replacing other project settings', function () {
    $page = $this->base.'/settings?tab=security';
    $this->get($page)->assertOk()->assertInertia(fn ($p) => $p
        ->where('canManageSecurity', true)->where('securitySettings.sensitivity', 'balanced')
        ->where('securitySettings.notifications', true)->where('securitySettings.recovery_minutes', 60)
        ->where('securitySettings.disabled_rules', [])->has('securitySettings.rules.login_burst')
        ->has('event_types.security'));

    $admin = User::factory()->create();
    $this->project->team->members()->attach($admin, ['role' => TeamRole::Admin->value]);
    $settings = ['sensitivity' => 'conservative', 'notifications' => false, 'recovery_minutes' => 0, 'disabled_rules' => ['login_burst']];
    $this->actingAs($admin)->from($page)->patchJson($this->base.'/settings/security', $settings + ['rules' => ['fake']])
        ->assertRedirect($page)->assertSessionHasNoErrors();
    $this->get($page)->assertInertia(fn ($p) => $p->where('securitySettings.sensitivity', 'conservative')
        ->where('securitySettings.notifications', false)->where('securitySettings.recovery_minutes', 0)
        ->where('securitySettings.disabled_rules', ['login_burst'])->has('securitySettings.rules.login_burst'));
    expect($this->project->refresh()->settings)->toEqual(['unrelated' => true, 'security' => $settings]);
});

test('invalid settings and feedback are rejected without weakening detection', function () {
    $this->patchJson($this->base.'/settings/security', [
        'sensitivity' => 'off', 'notifications' => 'maybe', 'recovery_minutes' => 1441, 'disabled_rules' => ['unknown', 'mfa', 'mfa'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['sensitivity', 'notifications', 'recovery_minutes', 'disabled_rules.0', 'disabled_rules.1']);
    $record = ($this->finding)('');
    $url = $this->base.'/issues/1/false-positive';
    $this->postJson($url, ['scope' => 'project', 'days' => 365])->assertJsonValidationErrors(['scope', 'days']);
    foreach (['field', 'route'] as $scope) {
        $this->postJson($url, ['scope' => $scope, 'days' => 7])->assertUnprocessable();
    }
    $this->project->issues()->create(['type' => 'exception', 'hash' => 'exception', 'title' => 'Example', 'message' => 'Sample']);
    $this->postJson($this->base.'/issues/2/false-positive', ['scope' => 'issue', 'days' => 1])->assertNotFound();
    expect($record->issue->status)->toBe('open')->and($this->project->refresh()->settings)->toBe(['unrelated' => true]);
});

test('members can inspect evidence but only managers can adjust detection or suppress findings', function () {
    $record = ($this->finding)();
    $member = User::factory()->create();
    $this->project->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $this->actingAs($member)->get($this->base.'/issues/1')->assertOk()->assertInertia(fn ($p) => $p
        ->where('canManageSecurity', false)->where('issue.records.0.payload._security_confidence', 'high')
        ->missing('issue.security_context'));
    $this->get($this->base.'/settings?tab=security')->assertForbidden();
    $this->get($this->base.'/settings?tab=alerts&section=preferences')->assertOk()
        ->assertInertia(fn ($p) => $p->where('canManageSecurity', false)->where('securitySettings', null));
    foreach ([$member, User::factory()->create()] as $user) {
        $this->actingAs($user)->patchJson($this->base.'/settings/security', $this->settings)->assertForbidden();
        $this->postJson($this->base.'/issues/1/false-positive', ['scope' => 'issue', 'days' => 1])->assertForbidden();
    }
    expect($record->issue->status)->toBe('open')->and($this->project->refresh()->settings)->toBe(['unrelated' => true]);
});

test('security issue filters, status counts, insights and historical links stay project scoped', function () {
    $other = Project::factory()->create(['team_id' => $this->project->team_id]);
    $other->issues()->create(['type' => 'security', 'hash' => 'other', 'title' => 'Other', 'message' => 'Sample']);
    $this->project->issues()->create(['type' => 'exception', 'hash' => 'exception', 'title' => 'Example', 'message' => 'Sample']);
    ($this->finding)('/one', 'key', 100);
    ($this->finding)('/two')->issue->update(['status' => 'resolved']);
    $filtered = $this->base.'/issues?type=security&status=all';
    foreach (['/security', '/security/threats/old-id'] as $legacy) {
        $this->get($this->base.$legacy)->assertRedirect($filtered);
    }
    $this->get($filtered)->assertOk()->assertInertia(fn ($p) => $p
        ->where('filters.type', 'security')->where('counts.open', 1)->where('counts.resolved', 1)
        ->where('counts.all', 2)->has('issues.data', 2)->where('issues.data.0.type', 'security')->where('issues.data.1.type', 'security'));
    $this->get($this->base.'/issues?type=security&status=open')->assertInertia(fn ($p) => $p
        ->has('issues.data', 1)->where('issues.data.0.issue_number', 2)->missing('issues.data.0.security_context'));
    $this->get($this->base.'/issues?status=all')->assertInertia(fn ($p) => $p->where('counts.all', 3));
    $this->get($this->base.'/insights')->assertOk()->assertInertia(fn ($p) => $p
        ->where('securitySummary.open', 1)->where('securitySummary.critical', 1)->where('securitySummary.resolved', 1));
});

test('feedback resolves only the selected project issue, keeps requests and expires exactly on time', function (string $scope, int $days) {
    $other = Project::factory()->create(['team_id' => $this->project->team_id]);
    $first = $other->issues()->create(['type' => 'security', 'hash' => 'other', 'title' => 'Other', 'message' => 'Sample']);
    $original = ($this->finding)();
    $issue = $original->issue;
    $url = $this->base.'/issues/'.$issue->issue_number;
    $this->from($url)->postJson($url.'/false-positive', compact('scope', 'days'))->assertRedirect($url)->assertSessionHasNoErrors();
    expect($issue->refresh()->status)->toBe('resolved')->and($first->refresh()->status)->toBe('open')
        ->and($issue->issue_number)->toBe($first->issue_number)
        ->and($original->refresh()->issue_id)->toBe($issue->id)
        ->and($original->payload['_security_mode'])->toBe('active')
        ->and($issue->activities()->where('type', 'false_positive')->sole()->user_id)->toBe($this->owner->id)
        ->and(SecurityPolicy::suppressed($other, $issue->hash, $issue->security_context))->toBeFalse();
    $this->patchJson($this->base.'/settings/security', $this->settings)->assertRedirect();
    expect(($this->finding)('/different')->payload['_security_mode'])->toBe('active')
        ->and(($this->finding)('/orders', 'item', 70, 'scanner')->payload['_security_mode'])->toBe('active')
        ->and(($this->finding)('/orders', 'other')->payload['_security_mode'])->toBe($scope === 'route' ? 'suppressed' : 'active');
    $this->travelTo(now()->addDays($days)->subSecond());
    $quiet = ($this->finding)();
    expect($quiet->payload['_security_mode'])->toBe('suppressed')->and($quiet->issue_id)->toBeNull()
        ->and($issue->refresh()->status)->toBe('resolved');
    $this->travel(1)->second();
    expect(($this->finding)()->issue_id)->toBe($issue->id)->and($issue->refresh()->status)->toBe('open')
        ->and($issue->regressions)->toBe(1)->and($quiet->refresh()->payload['_security_mode'])->toBe('suppressed');
})->with([['issue', 1], ['field', 7], ['route', 30]]);

test('shadow mode keeps request history and shows observations on Insights without opening incidents', function () {
    $this->patchJson($this->base.'/settings/security', ['sensitivity' => 'shadow'] + $this->settings)->assertRedirect();
    $record = ($this->finding)();
    expect($record->payload['_security_mode'])->toBe('shadow')->and($record->issue_id)->toBeNull();
    $this->get($this->base.'/insights')->assertOk()->assertInertia(fn ($p) => $p
        ->where('securitySummary.observed', 1)->where('securitySummary.open', 0));
    $this->assertDatabaseCount('alert_deliveries', 0);
    $this->travel(24)->hours();
    $this->get($this->base.'/insights')->assertInertia(fn ($p) => $p->where('securitySummary.observed', 0));
    expect($record->refresh()->payload['_security_mode'])->toBe('shadow');
});

test('security alerts are opt-in and respect project notification settings and occurrence thresholds', function () {
    ($this->finding)('/no-rule');
    $this->assertDatabaseCount('alert_deliveries', 0);
    $rule = ['name' => 'Security inbox', 'event_type' => 'security', 'settings' => [
        'inbox_enabled' => true, 'email_enabled' => false, 'occurrence_threshold' => 2, 'min_priority' => 'high',
    ]];
    $this->postJson($this->base.'/alerts', $rule)->assertRedirect()->assertSessionHasNoErrors();
    $this->patchJson($this->base.'/settings/security', ['notifications' => false] + $this->settings)->assertRedirect();
    ($this->finding)('/muted');
    ($this->finding)('/muted');
    $this->assertDatabaseCount('alert_deliveries', 0);
    $this->patchJson($this->base.'/settings/security', $this->settings)->assertRedirect();
    $record = ($this->finding)();
    $this->assertDatabaseCount('alert_deliveries', 0);
    ($this->finding)();
    ($this->finding)();
    $this->assertDatabaseCount('alert_deliveries', 1);
    $this->assertDatabaseHas('alert_deliveries', ['transport' => 'inbox', 'target_type' => 'issue', 'target_id' => $record->issue_id]);
    foreach ([[1, 'high', false], [2, 'medium', false], [2, 'high', true]] as [$count, $priority, $matches]) {
        $this->postJson($this->base.'/alerts/preview', $rule + ['sample' => compact('count', 'priority') + ['users' => 1]])
            ->assertOk()->assertJsonPath('matches', $matches);
    }
});

test('muting security silences pending escalation and recovery while preserving the original incident', function () {
    $this->postJson($this->base.'/alerts', [
        'name' => 'Security inbox', 'event_type' => 'security',
        'settings' => ['inbox_enabled' => true, 'email_enabled' => false, 'escalate_after' => 1],
    ])->assertRedirect();
    $record = ($this->finding)();
    ($this->finding)();
    $this->assertDatabaseCount('alert_deliveries', 1);
    $this->patchJson($this->base.'/settings/security', ['notifications' => false] + $this->settings)->assertRedirect();
    $this->travel(1)->minute();
    app(AlertService::class)->escalate();
    $this->patchJson($this->base.'/issues/1', ['status' => 'resolved'])->assertRedirect();
    $this->assertDatabaseCount('alert_deliveries', 1);
    $this->assertDatabaseHas('alert_incidents', ['issue_id' => $record->issue_id, 'state' => 'resolved']);
});

test('project recovery only closes quiet transient issues without an assignee or manual priority', function () {
    $this->patchJson($this->base.'/settings/security', ['recovery_minutes' => 0] + $this->settings)->assertRedirect();
    $transient = ($this->finding)()->issue;
    $assigned = ($this->finding)('/assigned')->issue;
    $manual = ($this->finding)('/manual')->issue;
    $persistent = ($this->finding)('/important', 'name', 80, 'exposure')->issue;
    $this->patchJson($this->base.'/issues/'.$assigned->issue_number, ['assigned_to' => $this->owner->id])->assertRedirect();
    $this->patchJson($this->base.'/issues/'.$manual->issue_number, ['priority' => 'critical'])->assertRedirect();
    $this->travel(2)->hours();
    SecurityPolicy::recover();
    expect($transient->refresh()->status)->toBe('open');
    $this->patchJson($this->base.'/settings/security', ['sensitivity' => 'shadow'] + $this->settings)->assertRedirect();
    SecurityPolicy::recover();
    expect($transient->refresh()->status)->toBe('open');
    $this->patchJson($this->base.'/settings/security', $this->settings)->assertRedirect();
    SecurityPolicy::recover();
    SecurityPolicy::recover();
    expect($transient->refresh()->status)->toBe('resolved')
        ->and($transient->activities()->where('type', 'security_recovered')->count())->toBe(1)
        ->and($assigned->refresh()->status)->toBe('open')
        ->and($manual->refresh()->status)->toBe('open')
        ->and($persistent->refresh()->status)->toBe('open');
});
