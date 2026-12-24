<?php

use App\Models\Project;
use App\Models\User;
use App\Services\AlertService;
use App\Services\MemberMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $team = $this->owner->currentTeam;
    $this->project = Project::factory()->create(['team_id' => $team->id]);
    $this->base = "/$team->slug/{$this->project->slug}";
    $this->prefs = $this->base.'/alerts/preferences';
    $this->personal = $this->base.'/settings?tab=alerts&section=preferences';
    $this->flags = array_fill_keys(array_keys(MemberMail::TYPES), false);
    $this->actingAs($this->owner);
});

test('self-hosted alerts share one page without leaking destination secrets', function () {
    $this->project->integrations()->create(['type' => 'telegram', 'name' => 'Bot', 'is_enabled' => true,
        'data' => ['bot_token' => 'secret-not-for-browser', 'chat_id' => 'test']]);
    config(['mail.default' => 'log']);
    foreach (['/alerts' => 'alerts', '/integrations' => 'integrations', '/alerts/preferences' => 'alerts&section=preferences'] as $uri => $section) {
        $target = $this->base.'/settings?tab='.$section;
        $this->get($this->base.$uri)->assertRedirect($target);
        $this->get($target)->assertOk()->assertDontSee('secret-not-for-browser')
            ->assertInertia(fn (Assert $page) => $page->component('projects/settings/index')->has('project')->has('ingest_keys')
                ->where('managed_mail', false)->where('smtp_ready', false)->where('manage', true)
                ->where('preferences.flags', $this->flags)->where('integrations_base', $this->base.'/integrations')->missing('integrations.0.data'));
    }
    $this->get('/settings/notifications?project='.$this->project->id)->assertRedirect($this->personal);
    $this->post($this->prefs.'/test')->assertSessionHasErrors('email');
    $this->assertDatabaseMissing('alert_deliveries', ['transport' => 'email']);
});

test('members can only subscribe themselves and only with a verified address', function () {
    $reader = User::factory()->unverified()->create();
    $this->project->team->members()->attach($reader->id, ['role' => 'member']);
    $this->actingAs($reader)->get($this->personal)->assertInertia(fn (Assert $page) => $page
        ->where('preferences.verified', false)->where('manage', false)->missing('integrations')->missing('alert_rules')
        ->missing('project')->missing('ingest_keys')->missing('legacy_key_active'));
    $this->get($this->base.'/settings?tab=integrations')->assertForbidden();
    $this->get($this->base.'/settings?tab=alerts')->assertForbidden();
    $this->get($this->base.'/settings?tab=alerts&section=integrations')->assertForbidden();
    $this->putJson($this->prefs, ['flags' => $this->flags])->assertNotFound();
    $reader->markEmailAsVerified();
    $this->putJson($this->prefs, ['flags' => ['uptime_down' => true]])->assertUnprocessable();
    $this->putJson($this->prefs, ['flags' => $this->flags + ['weekly' => true]])->assertUnprocessable();
    $this->flags['uptime_down'] = true;
    $this->put($this->prefs, ['flags' => $this->flags, 'user_id' => $this->owner->id])->assertRedirect($this->personal);
    $this->actingAs($this->owner)->get($this->personal)->assertInertia(fn (Assert $page) => $page
        ->where('preferences.flags.uptime_down', false));
    $this->actingAs(User::factory()->create())->get('/settings/notifications?project='.$this->project->id)->assertNotFound();
});

test('an inbox rule and a mail rule respect opt-out even with an existing email integration', function () {
    config(['mail.default' => 'array']);
    $legacy = $this->project->integrations()->create(['type' => 'email', 'name' => 'Old email', 'is_enabled' => true,
        'data' => ['email' => $this->owner->email]]);
    $rule = ['name' => 'Outage', 'event_type' => 'uptime_down', 'is_enabled' => true];
    $this->postJson($this->base.'/alerts', $rule + ['settings' => ['inbox_enabled' => false, 'email_enabled' => false]])->assertUnprocessable();
    $this->post($this->base.'/alerts', $rule + ['settings' => ['email_enabled' => false]])->assertSessionHasNoErrors();
    $this->post($this->base.'/alerts', $rule + ['settings' => ['inbox_enabled' => false], 'integration_ids' => [$legacy->id]])->assertSessionHasNoErrors();
    $this->get($this->personal)->assertInertia(fn (Assert $page) => $page->where('preferences.flags.uptime_down', true));
    $this->flags['uptime_down'] = true;
    $this->put($this->prefs, ['flags' => $this->flags])->assertSessionHasNoErrors();
    $alerts = app(AlertService::class);
    $alerts->notifyUptimeDown($this->project, 502);
    $this->artisan('laraowl:deliver-alerts')->assertSuccessful();
    $this->flags['uptime_down'] = false;
    $this->put($this->prefs, ['flags' => $this->flags])->assertSessionHasNoErrors();
    $alerts->notifyUptimeDown($this->project, 503);
    $this->artisan('laraowl:deliver-alerts')->assertSuccessful();
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->count())->toBe(2);
    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1)
        ->and($messages->first()->getOriginalMessage()->getTextBody())->not->toContain($this->personal, 'Email preferences', 'Unsubscribe');
});

test('rules cannot link another project’s destination or change its rules', function () {
    $second = Project::factory()->create(['team_id' => $this->project->team_id]);
    $channel = $second->integrations()->create(['type' => 'email', 'name' => 'Other', 'is_enabled' => true,
        'data' => ['email' => 'other@example.test']]);
    $payload = ['name' => 'Outage', 'event_type' => 'uptime_down', 'is_enabled' => true];
    $foreign = $second->alertRules()->create($payload);
    $this->postJson($this->base.'/alerts', $payload + ['integration_ids' => [$channel->id]])->assertUnprocessable();
    $this->patchJson($this->base.'/alerts/'.$foreign->id, $payload)->assertNotFound();
    $this->deleteJson($this->base.'/alerts/'.$foreign->id)->assertNotFound();
    expect($foreign->fresh())->not->toBeNull();
});
