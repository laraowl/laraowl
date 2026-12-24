<?php

use App\Models\Project;
use App\Models\User;
use App\Services\AlertCenter;
use App\Services\AlertService;
use App\Services\DeliveryInbox;
use App\Services\IssueService;
use App\Services\MemberMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->actor = User::factory()->create();
    $this->actingAs($this->actor);
    $team = $this->actor->currentTeam;
    $this->project = Project::factory()->create(['team_id' => $team->id]);
    $this->base = "/$team->slug/{$this->project->slug}/alerts";
    $this->rule = fn ($event, $settings = []) => $this->project->alertRules()->create([
        'name' => $event, 'event_type' => $event, 'is_enabled' => true, 'settings' => $settings,
    ]);
    $this->alerts = app(AlertService::class);
    $this->send = fn ($rows) => app(DeliveryInbox::class)->accept($this->project, $rows);
});

test('quiet hours wrap over midnight with an exclusive end and independent maintenance', function () {
    $this->travelTo(now('UTC')->setDate(2026, 12, 24)->setTime(21, 30));
    $this->putJson($this->base.'/schedule', ['quiet_from' => '22:00', 'quiet_to' => '06:00', 'timezone' => 'Africa/Cairo'])->assertRedirect();
    expect(AlertCenter::paused($this->project->id))->toBe('Quiet hours');
    $this->putJson($this->base.'/schedule', ['maintenance' => 15])->assertRedirect();
    expect(AlertCenter::paused($this->project->id))->toBe('Maintenance');
    $this->travel(1)->hours();
    expect(AlertCenter::paused($this->project->id))->toBe('Quiet hours');
    $this->travel(330)->minutes();
    expect(AlertCenter::paused($this->project->id))->toBeNull();
});

test('overlapping uptime and heartbeat rules keep distinct outage cycles and subjects', function () {
    foreach (['uptime_down', 'heartbeat_failed'] as $event) {
        ($this->rule)($event);
        ($this->rule)($event);
    }
    for ($i = 0; $i < 2; $i++) {
        $this->alerts->notifyUptimeDown($this->project, 503);
        $this->alerts->recovered($this->project, 'uptime_down', 'Up');
    }
    foreach ([1, 2] as $id) {
        $this->alerts->notifyHeartbeatFailed((object) ['id' => $id, 'project' => $this->project, 'name' => 'worker', 'last_seen_at' => null]);
        $this->alerts->recovered($this->project, 'heartbeat_failed', 'Back', (string) $id);
    }
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->count())->toBe(8);
    expect(DB::table('alert_incidents')->where('state', 'resolved')->count())->toBe(4);
});

test('issue management stays in Issues and the delivery log has no duplicate incident list', function () {
    ($this->rule)('new_exception', ['escalate_after' => 1, 'min_users' => 2]);
    $event = ['t' => 'exception', 'class' => 'ExampleFailure', 'message' => 'failure', 'user' => 'one'];
    ($this->send)([$event, $event]);
    $this->assertDatabaseCount('alert_incidents', 0);
    ($this->send)([array_replace($event, ['user' => 'two'])]);
    $incident = DB::table('alert_incidents')->sole();
    expect(AlertCenter::report($this->project, 1))->not->toHaveKey('incidents');
    app(IssueService::class)->updateIssue($this->project->issues()->findOrFail($incident->issue_id), ['status' => 'resolved']);
    $this->assertDatabaseHas('issues', ['id' => $incident->issue_id, 'status' => 'resolved']);
    expect(DB::table('alert_deliveries')->where('transport', 'inbox')->count())->toBe(2);
});

test('a daily digest respects consent, deduplicates and records a transport result', function () {
    config(['mail.default' => 'array']);
    $mail = app(MemberMail::class);
    $member = $mail->members()->where('p.id', $this->project->id)->sole();
    ($this->rule)('uptime_down');
    $this->alerts->notifyUptimeDown($this->project, 500);
    $this->travel(1)->day();
    $mail->daily();
    $this->assertDatabaseMissing($mail::DELIVERIES, ['transport' => 'email']);
    $mail->save($member, ['daily' => true]);
    $mail->daily();
    $mail->daily();
    $mail->drain();
    expect(DB::table($mail::DELIVERIES)->where('transport', 'email')->count())->toBe(1);
    $this->assertDatabaseHas('alert_deliveries', ['channel' => 'Email · daily', 'status' => 'accepted']);
});

test('migration upgrades legacy subscriptions and preserves integration targets on rollback', function () {
    $old = ($this->rule)('heartbeat_failed');
    $old->update(['name' => 'Background Job Failed']);
    $target = $this->project->integrations()->create(['type' => 'email', 'name' => 'Receiver', 'data' => ['email' => 'local@example.test']]);
    $old->integrations()->attach($target);
    $migration = require database_path('migrations/2026_12_24_140000_add_smart_alerts.php');
    $migration->down();
    $migration->up();
    $job = $this->project->alertRules()->where('event_type', 'job_failed')->sole();
    expect($job->integrations()->sole()->id)->toEqual($target->id);
    $migration->down();
    expect($old->refresh()->name)->toBe('Background Job Failed');
    $this->assertDatabaseCount('alert_rules', 1);
    $migration->up();
});

test('upgrade from 1.3 preserves inbox reads and integration leases and isolates private channels', function () {
    $project = $this->project;
    $target = $project->integrations()->create(['type' => 'webhook', 'name' => 'fixture', 'data' => ['url' => 'https://fixture.invalid/hook'], 'is_enabled' => true]);
    $migration = require database_path('migrations/2026_12_24_140000_add_smart_alerts.php');
    $migration->down();
    $id = DB::table('project_notices')->insertGetId(['project_id' => $project->id, 'title' => 'Prior incident', 'message' => 'Seen', 'created_at' => now()]);
    DB::table('project_notice_reads')->insert(['notice_id' => $id, 'user_id' => $this->actor->id, 'read_at' => now()]);
    $lease = (string) Str::uuid();
    DB::table('delivery_outbox')->insert(['project_id' => $project->id, 'integration_id' => $target->id, 'body' => '["Title","Body"]',
        'created_at' => now(), 'available_at' => now()->addMinutes(2), 'attempts' => 2, 'lease' => $lease]);
    for ($round = 0; $round < 2; $round++) {
        if ($round) {
            $migration->down();
        }
        $migration->up();
        $this->assertDatabaseHas('alert_reads', ['notice_id' => $id, 'user_id' => $this->actor->id]);
        $this->assertDatabaseHas('alert_deliveries', ['transport' => 'integration', 'attempts' => 2, 'lease' => $lease, 'status' => 'retry']);
        $this->assertDatabaseCount('alert_deliveries', 2);
        $this->assertDatabaseCount('delivery_outbox', 0);
    }
    $prefix = substr($this->base, 0, -7).'/inbox';
    $this->getJson($prefix.'?preview=1')->assertJsonCount(1, 'items')->assertJsonPath('unread', 0);
    $privateId = DB::table('alert_deliveries')->where('transport', 'integration')->value('id');
    $this->patchJson($prefix.'/'.$privateId, ['read' => true])->assertNotFound();
    $this->artisan('laraowl:retry-delivery', ['direction' => 'alert', 'id' => $privateId])->assertFailed();
});
