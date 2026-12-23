<?php

namespace App\Services;

use App\Events\RideNoLongerAvailable;
use App\Events\RideStatusUpdated;
use App\Events\NewRideRequested;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManualTaxiAssignment
{
    public const DECLINED = 'Driver declined';
    public const EXPIRED = 'Offer expired';

    public static function timeoutSeconds(): int
    {
        // A manual assignment can arrive while the driver app is resuming.
        return max(90, DispatchSettingsService::offerAcceptanceTimeoutSeconds());
    }

    public static function isManualTaxi(Ride $ride): bool
    {
        return $ride->ride_type === 'ride' && (bool) $ride->created_by;
    }

    public static function expiresAt(Ride $ride): ?Carbon
    {
        return $ride->requested_at?->copy()->addSeconds(self::timeoutSeconds());
    }

    public static function appendOfferDetails(Ride $ride): Ride
    {
        $expiry = self::isManualTaxi($ride) ? self::expiresAt($ride) : null;
        $ride->passenger_name = $ride->booking_passenger_name;
        $ride->boost_multiplier = 1.0;
        $ride->is_boost = false;
        $ride->final_fare = $ride->total_fare;
        $ride->offer_expires_at = $expiry?->toIso8601String();
        $ride->offer_seconds_remaining = $expiry ? max(0, $expiry->timestamp - now()->timestamp) : null;

        return $ride;
    }

    public static function announce(Ride $ride, User $driver): void
    {
        $current = $ride->fresh();
        if (!$current || $current->status !== 'requested'
            || (int) $current->driver_id !== (int) $driver->id
            || self::expiresAt($current)?->isPast()) {
            return;
        }

        $context = ['ride_id' => $current->id, 'driver_id' => $driver->id];
        try {
            if (in_array(config('broadcasting.default'), ['null', null], true)) {
                Log::warning('Manual ride request broadcast disabled', $context);
            } else {
                event(new NewRideRequested($current, $driver->id));
                Log::info('Manual ride request published', $context + ['broadcaster' => config('broadcasting.default')]);
            }
        } catch (\Throwable $e) {
            Log::error('Manual ride request broadcast failed', $context + ['error' => $e->getMessage()]);
        }

        try {
            app('notificationService')->notifyUsers(
                [$driver],
                'New Ride Request',
                'A new ride has been assigned to you. Tap to accept.',
                'rides',
                $current->id,
                'ride_details',
                true,
                [
                    'event' => 'ride.requested',
                    'ride_id' => (string) $current->id,
                    'manual_assignment' => '1',
                ],
                true
            );
        } catch (\Throwable $e) {
            Log::warning('Manual ride request FCM notification failed', $context + ['error' => $e->getMessage()]);
        }

        try {
            // The driver receives the offer event; ride subscribers receive the status separately.
            event(new RideStatusUpdated($current, includeDriver: false));
        } catch (\Throwable $e) {
            Log::error('RideStatusUpdated broadcast failed', $context + ['error' => $e->getMessage()]);
        }

    }

    public static function release(int $rideId, int $driverId, string $reason): bool
    {
        return DB::transaction(function () use ($rideId, $driverId, $reason) {
            $ride = Ride::lockForUpdate()->find($rideId);
            if (!$ride || $ride->ride_type !== 'ride' || !$ride->created_by
                || $ride->status !== 'requested' || (int) $ride->driver_id !== $driverId
                || ($reason === self::EXPIRED && !self::expiresAt($ride)?->isPast())) {
                return false;
            }

            $ride->forceFill([
                'status' => 'no_driver_found',
                'no_driver_found_at' => now(),
                'driver_id' => null,
                'cancel_reason' => $reason,
                'status_updated_by' => $reason === self::DECLINED ? $driverId : null,
                'status_updated_by_role' => $reason === self::DECLINED ? 'driver' : null,
            ])->save();
            $ride->rideOffers()->where('driver_id', $driverId)->where('status', 'pending')
                ->update(['status' => $reason === self::DECLINED ? 'rejected' : 'expired']);
            self::publish($ride, $driverId, $reason === self::DECLINED ? 'declined' : 'expired');

            return true;
        });
    }

    public static function publish(Ride $ride, int $driverId, string $reason = 'driver_cancelled'): void
    {
        DB::afterCommit(function () use ($ride, $driverId, $reason) {
            $current = $ride->fresh();
            if (!$current || $current->status !== $ride->status || $current->driver_id !== $ride->driver_id) {
                return;
            }
            try {
                broadcast(new RideNoLongerAvailable($ride->id, $driverId, $reason));
                broadcast(new RideStatusUpdated($current));
            } catch (\Throwable $e) {
                Log::warning('Manual taxi assignment update failed to broadcast', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
