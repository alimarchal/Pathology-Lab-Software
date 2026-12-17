<?php

namespace App\Events\Lab;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Real-time twin of a stored notification (Laravel Reverb / any Pusher-compatible server). Only fired when config('lab.realtime') is on;
 * the stored row is always written, so a client that is offline or running without websockets simply polls /lab/notifications/unread-count.
 * Private channel per user: `company.{companyId}.user.{userId}` (authorised in routes/lab.php). Payload carries ids/labels, never PHI.
 */
class NotificationPushed implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** @param  array<string, mixed>  $data */
    public function __construct(public string $companyId, public string $userId, public string $event, public array $data, public int $unread) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("company.{$this->companyId}.user.{$this->userId}")];
    }

    public function broadcastAs(): string
    {
        return 'lab.notification';
    }
}
