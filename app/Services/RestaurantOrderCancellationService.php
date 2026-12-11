<?php

namespace App\Services;

use App\Models\Ride;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Batch 1 Part 6 -- shared cancellation logic for the three call sites
 * (customer, restaurant, admin), each with their own status-gating rules
 * but identical mechanics once allowed: stamp cancelled_by/reason/time,
 * release any assigned rider, notify every party, broadcast the same
 * RestaurantOrderUpdated event the rest of the order lifecycle already
 * uses.
 */
class RestaurantOrderCancellationService
{
    public static function cancel(RestaurantOrder $order, string $cancelledBy, string $reason): void
    {
        if ($order->payment_method === 'card' && $order->payment_status === 'paid') {
            if ($order->refund_status === 'pending') {
                throw new \RuntimeException('A previous Meezan refund attempt needs bank reconciliation before this order can be cancelled.');
            }

            $attempts = \App\Models\MeezanPaymentAttempt::where('payable_type', RestaurantOrder::class)
                ->where('payable_id', $order->id)
                ->whereIn('status', ['succeeded', 'refunded'])
                ->get();
            $successful = $attempts->where('status', 'succeeded');
            if ($successful->isEmpty()) {
                throw new \RuntimeException('Paid card order has no verified Meezan payment to refund.');
            }
            $order->refund_status = 'pending';
            $order->save();
            try {
                foreach ($successful as $attempt) {
                    $refund = app(\App\Services\MeezanEpgService::class)->refund($attempt);
                    $attempt->update([
                        'status' => 'refunded',
                        'gateway_response' => array_merge($attempt->gateway_response ?? [], [
                            'refundErrorCode' => $refund['errorCode'] ?? $refund['ErrorCode'] ?? null,
                            'refundErrorMessage' => $refund['errorMessage'] ?? $refund['ErrorMessage'] ?? null,
                        ]),
                    ]);
                }
            } catch (\Throwable $e) {
                // A timeout can mean the bank processed the refund but the
                // response was lost. Keep the order blocked for reconciliation
                // instead of automatically risking a duplicate refund.
                Log::error('Meezan food order refund needs reconciliation', [
                    'order_id' => $order->id,
                    'attempt_ids' => $successful->pluck('id')->all(),
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }
            $order->refund_status = 'refunded';
        }

        $order->status = 'cancelled';
        $order->cancelled_by = $cancelledBy;
        $order->cancel_reason = $reason;
        $order->cancelled_at = now();
        $order->save();

        $releasedDriver = null;
        if ($order->ride_id) {
            $ride = Ride::find($order->ride_id);
            if ($ride) {
                if ($ride->driver_id) {
                    $releasedDriver = User::find($ride->driver_id);
                    $ride->driver_id = null;
                }
                $ride->status = 'cancelled';
                $ride->cancelled_at = now();
                $ride->cancel_reason = $reason;
                $ride->save();

                // Withdraw the rider's acceptance, so the released rider can
                // no longer act on this order from the app.
                \App\Models\RideOffer::where('ride_id', $ride->id)->where('status', 'accepted')->update(['status' => 'rejected']);
            }
        }

        if ($releasedDriver) {
            app('notificationService')->notifyUsers(
                [$releasedDriver],
                'Order Cancelled',
                "Order #{$order->order_number} was cancelled. You've been released from this delivery.",
                'restaurant_orders',
                $order->id,
                'order_details'
            );

            try {
                broadcast(new \App\Events\AssignedOrderCancelled($releasedDriver->id, $order->id, $cancelledBy, $reason));
            } catch (\Throwable $e) {
                Log::error('AssignedOrderCancelled broadcast failed', ['order_id' => $order->id, 'driver_id' => $releasedDriver->id, 'error' => $e->getMessage()]);
            }
        }

        $partiesToNotify = [];
        if ($cancelledBy !== 'customer' && $order->customer) {
            $partiesToNotify[] = $order->customer;
        }
        if ($cancelledBy !== 'restaurant' && $order->restaurant?->user) {
            $partiesToNotify[] = $order->restaurant->user;
        }
        if (!empty($partiesToNotify)) {
            app('notificationService')->notifyUsers(
                $partiesToNotify,
                'Order Cancelled',
                "Order #{$order->order_number} was cancelled: {$reason}",
                'restaurant_orders',
                $order->id,
                'order_details'
            );
        }

        try {
            broadcast(new \App\Events\RestaurantOrderUpdated($order));
        } catch (\Throwable $e) {
            Log::error('RestaurantOrderUpdated broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
