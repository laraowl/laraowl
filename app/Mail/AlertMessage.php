<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Symfony\Component\Mime\Email;

final class AlertMessage extends Mailable
{
    public static function link(string $route, array $parameters, string $email): string
    {
        $parameters['recipient'] = hash('sha256', strtolower(trim($email)));

        return rtrim(config('app.url'), '/').URL::temporarySignedRoute($route, now()->addDays(90), $parameters, false);
    }

    public static function ready(): bool
    {
        return (app()->runningUnitTests() && config('mail.default') === 'array')
            || (config('mail.default') === 'smtp' && filled(config('mail.mailers.smtp.host'))
                && filled(config('mail.from.address')));
    }

    /** @param array{membership: int, project: int}|array{destination: int} $subscription */
    public static function deliver(string $email, string $project, array $subscription, string $title,
        string $message, array $fields = [], ?string $url = null, bool $preview = false): void
    {
        if (! self::ready() && ! $preview) {
            throw new RuntimeException('Configure SMTP before sending alerts.');
        }
        $origin = rtrim(config('app.url'), '/');
        $route = isset($subscription['destination']) ? 'mail.unsubscribe' : 'alerts.unsubscribe';
        $details = $url && str_starts_with($url, $origin.'/') ? $url : $origin.'/dashboard';
        $heading = mb_substr(preg_replace('/[[:cntrl:]]+/', ' ', $title), 0, 160);
        $summary = mb_substr($message, 0, 1000);
        $metrics = [];
        foreach (array_slice($fields, 0, 12, true) as $key => $value) {
            if (is_scalar($value)) {
                $metrics[mb_substr((string) $key, 0, 60)] = mb_substr((string) $value, 0, 180);
            }
        }
        $mail = (new self)->subject('[LaraOwl] '.$heading)
            ->view('emails.html.notification')->text('emails.text.notification')
            ->with([
                'section' => $project,
                'heading' => $heading,
                'introLines' => [$summary],
                'metrics' => $metrics,
                'actionText' => 'Open in LaraOwl →',
                'actionUrl' => $details,
            ]);

        // RFC 8058 requires HTTPS. Do not send signed URLs over plain HTTP.
        if (str_starts_with($origin, 'https://')) {
            $oneClick = self::link($route.'.one-click', $subscription, $email);
            $mail->withSymfonyMessage(static function (Email $message) use ($oneClick) {
                $headers = $message->getHeaders();
                $headers->addTextHeader('List-Unsubscribe', '<'.$oneClick.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
        }
        if (! Mail::mailer($preview ? 'preview' : null)->to($email)->send($mail)) {
            throw new RuntimeException('Alert delivery cancelled.');
        }
    }
}
