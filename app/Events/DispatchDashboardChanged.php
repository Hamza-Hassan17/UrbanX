<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DispatchDashboardChanged implements ShouldBroadcastNow
{
    public function __construct(public string $topic)
    {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('dispatch-dashboard');
    }

    public function broadcastAs(): string
    {
        return 'dispatch.changed';
    }

    public static function publish(string $topic): void
    {
        DB::afterCommit(function () use ($topic) {
            try {
                broadcast(new self($topic));
            } catch (\Throwable $e) {
                Log::warning('Dispatch dashboard broadcast failed', ['topic' => $topic, 'error' => $e->getMessage()]);
            }
        });
    }
}
