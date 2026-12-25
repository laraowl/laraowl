<?php

use App\Mail\AlertNotification;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\Teams\TeamInvitation as Invitation;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

test('account notifications use the shared HTML and text footer without alert controls', function (string $kind) {
    $this->travelTo(now()->setYear(2031));
    $user = User::factory()->unverified()->create(['email' => 'test+account@example.test']);
    config(['auth.passwords.'.config('auth.defaults.passwords').'.expire' => 37]);
    $notification = match ($kind) {
        'reset' => new ResetPassword('example-token'),
        'verification' => new VerifyEmail,
        'invitation' => new Invitation(TeamInvitation::factory()->create()),
    };
    $user->notifyNow($notification);
    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    $action = $notification->toMail($user);
    $html = $mail->getHtmlBody();
    $text = $mail->getTextBody();
    expect($html)->toContain('href="'.e($action->actionUrl).'"', '#18181b')
        ->and($text)->toContain($action->actionUrl)->not->toContain('<table')
        ->and($mail->getHeaders()->has('List-Unsubscribe'))->toBeFalse();

    foreach ([$text, html_entity_decode($html, ENT_QUOTES, 'UTF-8')] as $body) {
        expect(substr_count($body, '© 2031 LaraOwl. All rights reserved.'))->toBe(1)
            ->and($body)->toContain($action->actionText, $action->subject)
            ->not->toContain('Email preferences', 'Unsubscribe', 'laravel.com');
        if ($kind === 'reset') {
            expect($body)->toContain('37 minutes', 'example-token', 'test%2Baccount%40example.test');
        }
    }
    if ($kind === 'verification') {
        expect(URL::hasValidSignature(Request::create($action->actionUrl)))->toBeTrue();
    }
})->with(['reset', 'verification', 'invitation']);

test('legacy alerts escape details and keep a working dashboard link', function () {
    Mail::to('test@example.test')->sendNow(new AlertNotification('<script>raw</script>', ['order_id' => 42], 'foo <bar>'));
    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
    expect($mail->getHtmlBody())->toContain('href="'.config('app.url').'"', '&lt;script&gt;', 'foo &lt;bar&gt;', 'Order id', '42')
        ->and($mail->getTextBody())->toContain('View in Dashboard', 'foo <bar>', 'LaraOwl. All rights reserved.');
});
