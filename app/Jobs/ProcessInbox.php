<?php

namespace App\Jobs;

use App\Services\DeliveryInbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessInbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $inboxId) {}

    public function handle(DeliveryInbox $inbox): void
    {
        $inbox->process($this->inboxId);
    }
}
