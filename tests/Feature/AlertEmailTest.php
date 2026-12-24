<?php

use App\Actions\Projects\CreateProject;
use App\Events\ProjectAlert;
use App\Mail\AlertMessage;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Services\IntegrationService;
use App\Services\MemberMail;
use Illuminate\Support\Facades\Mail;

function localEmailDestination()
{
    $project = app(CreateProject::class)->handle(Team::factory()->create(), 'Alert fixture', null, 'notify@example.test');

    return $project->integrations()->firstOrFail();
}

test('community emails require configured delivery and contain safe HTML and text', function () {
    $integration = localEmailDestination();
    $sender = app(IntegrationService::class);
    config(['mail.default' => 'log']);
    $sender->send($integration, 'Test', 'Ignored');
    expect($integration->refresh()->status)->toBe('failing');
    config(['mail.default' => 'array']);
    $sender->send($integration, "Hello\r\nBcc: value", '<strong>Raw</strong>', ['Count' => 4], 'https://untrusted.invalid');
    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($mail->getHtmlBody())->toContain('&lt;strong&gt;Raw&lt;/strong&gt;')->not->toContain('https://untrusted.invalid')
        ->and($mail->getSubject())->not->toContain("\n")
        ->and($mail->getTextBody())->toContain('Count')->not->toContain('Unsubscribe', 'Email preferences')
        ->and($integration->refresh()->status)->toBe('healthy');
});

test('unsubscribe requires a valid signature, explicit confirmation and matching recipient', function () {
    $integration = localEmailDestination();
    $url = AlertMessage::link('mail.unsubscribe', ['destination' => $integration->id], $integration->data['email']);
    $this->get($url)->assertOk();
    $this->post($url.'x')->assertForbidden();
    expect($integration->refresh()->is_enabled)->toBeTrue();
    $this->post($url)->assertOk();
    expect($integration->refresh()->is_enabled)->toBeFalse();
    $integration->update(['data' => ['email' => 'changed@example.test'], 'is_enabled' => true]);
    $this->post($url)->assertForbidden();
    expect($integration->refresh()->is_enabled)->toBeTrue();
    $this->travel(91)->days();
    $this->get($url)->assertForbidden();
});

test('managed projects do not create an arbitrary email integration', function () {
    config(['laraowl.managed_mail' => true]);
    $project = app(CreateProject::class)->handle(Team::factory()->create(), 'Managed', null, 'external@example.test');
    expect($project->alertRules()->count())->toBe(6)->and(DB::table('integrations')->where('project_id', $project->id)->count())->toBe(0);
});

test('one-click headers are only emitted for HTTPS and never appear in either body', function () {
    $target = localEmailDestination();
    $transport = Mail::mailer('array')->getSymfonyTransport();
    $send = function ($origin) use ($target, $transport) {
        config(['app.url' => $origin]);
        app(IntegrationService::class)->send($target, 'Test', 'Sample');

        return $transport->messages()->last()->getOriginalMessage();
    };
    $insecure = $send('http://example.test');
    expect($insecure->getHeaders()->has('List-Unsubscribe'))->toBeFalse()
        ->and($insecure->getHeaders()->has('List-Unsubscribe-Post'))->toBeFalse();

    $message = $send('https://example.test');
    $headers = $message->getHeaders();
    $url = trim($headers->get('List-Unsubscribe')->getBodyAsString(), '<>');
    expect($url)->toStartWith('https://example.test/api/mail/unsubscribe/')
        ->and($headers->get('List-Unsubscribe-Post')->getBodyAsString())->toBe('List-Unsubscribe=One-Click')
        ->and($message->getHtmlBody().$message->getTextBody())->not->toContain('Unsubscribe', 'Email preferences', '/mail/', 'signature=');

    $form = ['List-Unsubscribe' => 'One-Click'];
    $this->get($url)->assertStatus(405);
    $this->postJson($url, $form)->assertStatus(415);
    $this->withHeader('Content-Type', 'application/x-www-form-urlencoded');
    $this->post($url, [])->assertStatus(400);
    $this->post($url, ['List-Unsubscribe' => 'no'])->assertStatus(400);
    $this->post($url.'x', $form)->assertForbidden();
    expect($target->refresh()->is_enabled)->toBeTrue();
    $this->post($url, $form)->assertNoContent()->assertHeaderMissing('Set-Cookie');
    $this->post($url, $form)->assertNoContent();
    expect($target->refresh()->is_enabled)->toBeFalse();
    $target->update(['data' => ['email' => 'changed@example.test'], 'is_enabled' => true]);
    $this->post($url, $form)->assertForbidden();
    expect($target->refresh()->is_enabled)->toBeTrue();
});

test('a signed one-click form unsubscribes only its verified member in that project', function () {
    config(['app.url' => 'https://example.test']);
    $owner = User::factory()->create();
    $team = $owner->currentTeam;
    $team->members()->attach(User::factory()->create()->id, ['role' => 'member']);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $other = Project::factory()->create(['team_id' => $team->id]);
    $mail = app(MemberMail::class);
    $members = fn () => $mail->members()->where('t.id', $team->id);
    $ownerRow = fn () => $members()->where('p.id', $project->id)->where('u.id', $owner->id)->sole();
    $on = array_fill_keys(array_keys($mail::TYPES), true);
    foreach ($members()->get() as $row) {
        $mail->save($row, $on);
    }
    $mail->enqueue($ownerRow(), new ProjectAlert($project->id, 'new_exception', 'Failure', 'Sample'));
    $mail->drain();
    $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    $url = trim($message->getHeaders()->get('List-Unsubscribe')->getBodyAsString(), '<>');
    $this->withHeader('Content-Type', 'multipart/form-data; boundary=mail');
    $form = ['List-Unsubscribe' => 'One-Click'];
    $this->post(str_replace("/$project->id?", "/$other->id?", $url), $form)->assertForbidden();
    $this->post($url, $form)->assertNoContent();
    $this->post($url, $form)->assertNoContent();
    foreach ($members()->get() as $row) {
        $expected = $row->email === $owner->email && $row->project === $project->id ? array_map(fn () => false, $on) : $on;
        expect($mail->flags($row))->toBe($expected);
    }
    $mail->save($ownerRow(), $on);
    $this->travel(91)->days();
    $this->post($url, $form)->assertForbidden();
    expect($mail->flags($ownerRow()))->toBe($on);
});
