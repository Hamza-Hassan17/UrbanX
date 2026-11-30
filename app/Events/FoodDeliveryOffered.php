<?php

namespace App\Events;

use App\Models\RideDriverLog;
use App\Services\FoodDispatchService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class FoodDeliveryOffered implements ShouldBroadcastNow
{
    public function __construct(private RideDriverLog $offer)
    {
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('driver.' . $this->offer->driver_id);
    }

    public function broadcastAs(): string
    {
        return 'delivery.offer.created';
    }

    public function broadcastWith(): array
    {
        return [
            'ride_id' => (int) $this->offer->ride_id,
            'round' => (int) $this->offer->round,
            'expires_at' => $this->offer->updated_at->copy()->addSeconds(FoodDispatchService::timeoutSeconds())->toIso8601String(),
        ];
    }
}
