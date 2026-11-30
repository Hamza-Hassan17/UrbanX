<?php

namespace App\Services;

use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\RideDriverLog;
use App\Models\RideOffer;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Food delivery jobs go to one rider at a time, nearest to the restaurant
 * first. Each rider has a time limit to accept; a rejection or no answer
 * passes the job to the next nearest rider. When every nearby rider has
 * been tried, admins are alerted and a new round starts from the nearest
 * again, up to the configured number of rounds.
 *
 * Nearby riders must have recent location activity.
 */
class FoodDispatchService
{
    private const ACTIVE_SECONDS = 90;
    /** Stop offering a job this long after the restaurant accepted it. */
    private const MAX_AGE_MINUTES = 60;
    private const ORDER_STATUSES = ['accepted', 'preparing', 'ready_for_pickup'];

    public static function timeoutSeconds(): int
    {
        return max(10, (int) (SystemSetting::first()?->rider_offer_timeout_seconds ?? 60));
    }

    public static function maxRounds(): int
    {
        return max(1, (int) (SystemSetting::first()?->rider_offer_rounds ?? 3));
    }

    private static function radiusKm(): float
    {
        return (float) FareBreakdownService::foodDeliveryFeeSettings()['max_distance_km'];
    }

    /** Read the current offer without changing rider presence or dispatch state. */
    public static function currentOfferFor(User $rider, int $vehicleTypeId): ?Ride
    {
        $timeout = self::timeoutSeconds();
        $ride = self::openJobs()
            ->where('vehicle_type_id', $vehicleTypeId)
            ->join('ride_driver_logs', function ($join) use ($rider, $timeout) {
                $join->on('ride_driver_logs.ride_id', '=', 'rides.id')
                    ->on('ride_driver_logs.round', '=', 'rides.offer_round')
                    ->where('ride_driver_logs.driver_id', $rider->id)
                    ->where('ride_driver_logs.action', 'sent')
                    ->where('ride_driver_logs.updated_at', '>', now()->subSeconds($timeout));
            })
            ->latest('ride_driver_logs.updated_at')
            ->first(['rides.*', 'ride_driver_logs.updated_at as offer_updated_at']);

        if ($ride) {
            $ride->offer_expires_at = \Illuminate\Support\Carbon::parse($ride->offer_updated_at)->addSeconds($timeout);
            unset($ride->offer_updated_at);
        }

        return $ride;
    }

    public static function dispatch(?int $rideId): ?RideDriverLog
    {
        if (!$rideId) {
            return null;
        }

        return DB::transaction(function () use ($rideId) {
            $ride = self::openJobs()->lockForUpdate()->find($rideId);
            if (!$ride) {
                return null;
            }

            $state = self::state($ride);
            if (!$state['active'] && $state['pool']->isEmpty() && $state['tried']->isNotEmpty() && self::endRound($ride)) {
                $state = self::state($ride);
            }

            if ($state['active']) {
                return $state['active'];
            }

            $rider = $state['pool']->first(function (User $candidate) {
                User::whereKey($candidate->id)->lockForUpdate()->first(['id']);

                return !RideDriverLog::where('driver_id', $candidate->id)
                    ->where('action', 'sent')
                    ->where('updated_at', '>', now()->subSeconds(self::timeoutSeconds()))
                    ->whereIn('ride_id', self::openJobs()->select('id'))
                    ->lockForUpdate()
                    ->first(['id']);
            });
            if (!$rider) {
                return null;
            }

            $offer = RideDriverLog::create([
                'ride_id' => $ride->id,
                'driver_id' => $rider->id,
                'action' => 'sent',
                'round' => $ride->offer_round,
                'note' => "Offered (round {$ride->offer_round})",
            ]);
            DB::afterCommit(function () use ($offer) {
                try {
                    broadcast(new \App\Events\FoodDeliveryOffered($offer));
                } catch (\Throwable $e) {
                    Log::error('Food delivery offer broadcast failed', ['ride_id' => $offer->ride_id, 'error' => $e->getMessage()]);
                }
            });

            return $offer;
        }, 3);
    }

    public static function trigger(?int $rideId): void
    {
        try {
            self::dispatch($rideId);
        } catch (\Throwable $e) {
            Log::error('Food delivery dispatch failed', ['ride_id' => $rideId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Riders and drivers who are on an unfinished delivery, parcel or ride
     * (accepted through to picked up). A cancelled or delivered order frees
     * the rider even if its delivery row lags behind.
     *
     * @return int[]
     */
    public static function busyRiderIds(): array
    {
        $active = Ride::whereIn('status', ['accepted', 'en_route', 'arrived', 'started'])
            ->whereNotNull('driver_id')
            ->get(['id', 'driver_id']);
        if ($active->isEmpty()) {
            return [];
        }

        $closed = RestaurantOrder::whereIn('ride_id', $active->pluck('id'))
            ->whereIn('status', ['cancelled', 'rejected', 'delivered', 'completed'])
            ->pluck('ride_id')
            ->all();

        return $active->reject(fn ($r) => in_array($r->id, $closed))
            ->pluck('driver_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * The rider tapped "Go offline": any food job currently offered to them
     * moves to the next nearest rider now instead of after the time limit.
     * Recorded as a skip, so the round logic treats it like a rejection.
     */
    public static function releaseOffersFor(User $rider): int
    {
        return RideDriverLog::where('driver_id', $rider->id)
            ->where('action', 'sent')
            ->where('updated_at', '>', now()->subSeconds(self::timeoutSeconds()))
            ->whereIn('ride_id', Ride::where('ride_type', 'delivery')->where('status', 'requested')->select('id'))
            ->update(['action' => 'rejected', 'note' => 'Rider went offline', 'updated_at' => now()]);
    }

    /**
     * Advance expired offers and dispatch to riders who became available
     * after an order was accepted.
     */
    public static function sweep(): int
    {
        $ended = 0;
        foreach (self::openJobs()->get() as $ride) {
            self::trigger($ride->id);
            $ended += (int) ($ride->fresh()?->offer_round > $ride->offer_round);
        }
        return $ended;
    }

    private static function openJobs()
    {
        return Ride::where('ride_type', 'delivery')
            ->where('status', 'requested')
            ->where('offer_round', '<=', self::maxRounds())
            ->where('requested_at', '>=', now()->subMinutes(self::MAX_AGE_MINUTES))
            ->whereIn('rides.id', RestaurantOrder::whereIn('status', self::ORDER_STATUSES)->whereNotNull('ride_id')->select('ride_id'))
            // A rider has already taken it (the customer side may still be confirming).
            ->whereNotIn('rides.id', RideOffer::where('status', 'accepted')->select('ride_id'));
    }

    /** @return array{active: ?RideDriverLog, tried: Collection, pool: Collection} */
    private static function state(Ride $ride): array
    {
        $logs = RideDriverLog::where('ride_id', $ride->id)->where('round', $ride->offer_round)->get();
        $cutoff = now()->subSeconds(self::timeoutSeconds());

        $active = $logs->first(fn ($l) => $l->action === 'sent' && $l->updated_at->gt($cutoff));
        $tried = $logs->pluck('driver_id')->unique();
        $busy = self::busyRiderIds();

        $pool = User::role('rider')
            ->acceptingJobs()
            ->where('last_location_at', '>=', now()->subSeconds(self::ACTIVE_SECONDS))
            ->whereNotNull('lat')->whereNotNull('lang')
            ->whereNotIn('id', $tried)
            ->whereHas('driverVehicle', fn ($q) => $q->where('vehicle_type_id', $ride->vehicle_type_id))
            ->get(['id', 'lat', 'lang'])
            // Riders already on a delivery are skipped (the job goes straight
            // to the next nearest free rider) unless they may combine it.
            ->filter(fn ($u) => !in_array((int) $u->id, $busy, true) || OrderBatchingService::check((int) $u->id, $ride) === null)
            ->map(function ($u) use ($ride) {
                $u->setAttribute('km', self::km($u->lat, $u->lang, $ride->pickup_latitude, $ride->pickup_longitude));
                return $u;
            })
            ->filter(fn ($u) => $u->km <= self::radiusKm())
            ->sortBy('km')
            ->values();

        return ['active' => $active, 'tried' => $tried, 'pool' => $pool];
    }

    /** Alert admins and start the next round. Returns false once all rounds are used up. */
    private static function endRound(Ride $ride): bool
    {
        $order = RestaurantOrder::where('ride_id', $ride->id)->first();
        $label = $order ? "Order #{$order->order_number}" : "Delivery #{$ride->id}";
        $round = (int) $ride->offer_round;
        $max = self::maxRounds();
        $last = $round >= $max;

        $message = $last
            ? "{$label}: no rider accepted after {$max} round(s). Please assign a rider manually."
            : "{$label}: every nearby rider skipped or rejected it (round {$round} of {$max}). Offering again from the nearest rider.";

        StaleJobAlertService::raise(
            $last ? 'no_rider_after_all_rounds' : "rider_round_{$round}_skipped",
            Ride::class,
            $ride->id,
            'delivery',
            $message
        );

        $ride->offer_round = $round + 1;
        $ride->save();

        return !$last;
    }

    private static function km($lat1, $lng1, $lat2, $lng2): float
    {
        $r = 6371;
        $dLat = deg2rad((float) $lat2 - (float) $lat1);
        $dLng = deg2rad((float) $lng2 - (float) $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad((float) $lat1)) * cos(deg2rad((float) $lat2)) * sin($dLng / 2) ** 2;
        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
