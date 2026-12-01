<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class StaffChatMessageSent implements ShouldBroadcastNow
{
    public function __construct(private array $message)
    {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('staff-chat');
    }

    public function broadcastAs(): string
    {
        return 'staff.message';
    }

    public function broadcastWith(): array
    {
        return $this->message;
    }
}
