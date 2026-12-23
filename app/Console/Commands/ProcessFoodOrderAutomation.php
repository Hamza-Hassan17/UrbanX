<?php

namespace App\Console\Commands;

use App\Events\RestaurantOrderUpdated;
use App\Events\RideStatusUpdated;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Services\DeliveryAssignmentService;
use App\Services\FoodDispatchService;
use App\Services\FoodOrderFlowService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ProcessFoodOrderAutomation extends Command
{
    protected $signature = 'app:process-food-order-automation';

    protected $description = 'Automatically dispatch delivery riders ahead of ready time and transition preparing food orders to ready.';

    public function handle(): int
    {
        $dispatchedCount = 0;
        $readyCount = 0;

        // 1. Timed rider dispatch: trigger dispatch when rider_dispatch_at is reached.
        $toDispatch = RestaurantOrder::where('status', 'preparing')
            ->whereNull('rider_dispatched_at')
            ->whereNotNull('rider_dispatch_at')
            ->where('rider_dispatch_at', '<=', now())
            ->get();

        foreach ($toDispatch as $order) {
            try {
                if ($order->ride_id) {
                    Ride::where('id', $order->ride_id)
                        ->where('status', 'requested')
                        ->update(['requested_at' => now()]);
                }
                DeliveryAssignmentService::assignPreferredRider($order);
                FoodDispatchService::trigger($order->ride_id);

                $order->rider_dispatched_at = now();
                $order->save();
                $dispatchedCount++;

                if ($order->ride_id && ($ride = Ride::find($order->ride_id))) {
                    try {
                        broadcast(new RideStatusUpdated($ride));
                    } catch (\Throwable $e) {
                        Log::warning('Auto-dispatch RideStatusUpdated failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Auto rider dispatch failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }

        // 2. Auto-transition preparing -> ready when estimated_ready_at is reached.
        $toReady = RestaurantOrder::with('restaurant')
            ->where('status', 'preparing')
            ->whereNotNull('estimated_ready_at')
            ->where('estimated_ready_at', '<=', now())
            ->get();

        foreach ($toReady as $order) {
            try {
                $order->status = 'ready';
                $order->save();
                $readyCount++;

                $restaurantName = $order->restaurant?->name ?? 'The restaurant';
                FoodOrderFlowService::notifyCustomer(
                    $order,
                    'Order Ready for Pickup',
                    "{$restaurantName} has finished preparing your order. Waiting for rider pickup."
                );

                $rider = FoodOrderFlowService::rider($order);
                if ($rider) {
                    try {
                        app('notificationService')->notifyUsers(
                            [$rider],
                            'Order Ready for Pickup',
                            "Order #{$order->order_number} at {$restaurantName} is ready for pickup.",
                            'restaurant_orders',
                            $order->id,
                            'delivery_details'
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Auto-ready rider notification failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }
                }

                try {
                    broadcast(new RestaurantOrderUpdated($order));
                } catch (\Throwable $e) {
                    Log::warning('Auto-ready RestaurantOrderUpdated failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                }
            } catch (\Throwable $e) {
                Log::error('Auto-ready transition failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }
        }

        $this->info("Food automation: dispatched={$dispatchedCount}, marked_ready={$readyCount}");
        return self::SUCCESS;
    }
}
