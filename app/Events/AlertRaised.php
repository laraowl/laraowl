<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

final class AlertRaised implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(private int $projectId, private int $noticeId) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('project.'.$this->projectId)];
    }

    public function broadcastAs(): string
    {
        return 'AlertRaised';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->noticeId];
    }
}
