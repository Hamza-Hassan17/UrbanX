<?php

namespace App\Services;

use App\Events\RideNoLongerAvailable;
use App\Events\RideStatusUpdated;
use App\Models\Ride;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManualTaxiAssignment
{
    public const DECLINED = 'Driver declined';
    public const EXPIRED = 'Offer expired';

    public static function expiresAt(Ride $ride): ?Carbon
    {
        return $ride->requested_at?->copy()->addSeconds(DispatchSettingsService::offerAcceptanceTimeoutSeconds());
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
            self::publish($ride, $driverId);

            return true;
        });
    }

    public static function publish(Ride $ride, int $driverId): void
    {
        DB::afterCommit(function () use ($ride, $driverId) {
            try {
                broadcast(new RideNoLongerAvailable($ride->id, $driverId));
                broadcast(new RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::warning('Manual taxi assignment update failed to broadcast', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }
        });
    }
}
