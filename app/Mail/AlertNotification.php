<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AlertNotification extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $messageContent;

    public ?array $alertMetadata;

    public ?string $stackTrace;

    public ?string $actionUrl;

    /**
     * Create a new message instance.
     */
    public function __construct(string $messageContent, ?array $alertMetadata = [], ?string $stackTrace = null, ?string $actionUrl = null)
    {
        $this->messageContent = $messageContent;
        $this->alertMetadata = $alertMetadata;
        $this->stackTrace = $stackTrace;
        $this->actionUrl = $actionUrl ?? config('app.url');
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: '🦉 LaraOwl Alert: System Notification',
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.html.notification',
            text: 'emails.text.notification',
            with: [
                'heading' => __('Critical System Alert'),
                'introLines' => [$this->messageContent],
                'metrics' => collect($this->alertMetadata)->mapWithKeys(fn ($value, $key) => [
                    ucfirst(str_replace('_', ' ', $key)) => $value,
                ])->all(),
                'actionText' => __('View in Dashboard'),
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
