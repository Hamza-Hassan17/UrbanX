<?php

namespace App\Http\Controllers\API\Frontend\Driver;

use App\Http\Controllers\Controller;
use App\Models\DriverPayout;
use App\Models\DriverVehicle;
use App\Models\Ride;
use App\Models\RestaurantOrder;
use App\Models\RideDriverLog;
use App\Models\RideLocationPing;
use App\Models\RideOffer;
use App\Services\ManualTaxiAssignment;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\FareBreakdownService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RideController extends Controller
{
    // public function getLatestRides(Request $request)
    // {
    //     try {
    //         $driver = $request->user();
    //         // if ($driver->driver_status !== 'available') {
    //         //     return response()->json([
    //         //         'rides' => [],
    //         //         'message' => 'Driver is currently busy'
    //         //     ], Response::HTTP_OK);
    //         // }

    //         $tenMinutesAgo = now()->subMinutes(10);

    //         $driverVehicleType = DriverVehicle::where('driver_id', $driver->id)
    //             ->value('vehicle_type_id');

    //         if (!$driverVehicleType) {
    //             return response()->json([
    //                 'message' => 'Driver vehicle not found.'
    //             ], Response::HTTP_BAD_REQUEST);
    //         }

    //         $offeredRideIds = RideOffer::where('driver_id', $driver->id)
    //             ->pluck('ride_id');

    //         // Fetch rides
    //         $rides = Ride::where('status', 'requested')
    //             ->where('requested_at', '>=', $tenMinutesAgo)
    //             ->where('vehicle_type_id', $driverVehicleType)
    //             ->whereNotIn('id', $offeredRideIds)
    //             ->orderBy('requested_at', 'desc')
    //             ->get();

    //         // Get current busy hour multiplier
    //         $now = now()->format('H:i');
    //         $busyHour = DB::table('boost_hours')
    //             ->where('start', '<=', $now)
    //             ->where('end', '>=', $now)
    //             ->first();

    //         $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
    //         $isBoost = $multiplier > 1 ? true : false;

    //         // Append boost info to each ride
    //         $rides->transform(function ($ride) use ($multiplier, $isBoost) {
    //             $ride->boost_multiplier = $multiplier;
    //             $ride->is_boost = $isBoost;

    //             // Optional: calculate fare with multiplier if total_fare exists
    //             if (isset($ride->total_fare)) {
    //                 $ride->final_fare = $ride->total_fare * $multiplier;
    //             }

    //             return $ride;
    //         });

    //         return response()->json([
    //             'rides' => $rides,
    //         ], Response::HTTP_OK);
    //     } catch (\Throwable $th) {
    //         Log::error('API Get Rides failed', ['error' => $th->getMessage()]);
    //         return response()->json([
    //             'message' => 'Something went wrong!'
    //         ], Response::HTTP_INTERNAL_SERVER_ERROR);
    //     }
    // }

    public function getLatestRides(Request $request)
    {
        try {
            $driver = $request->user();

            // See DispatchSettingsService::driverVerificationEnabled(),
            // the single switch for every verification gate in the app.
            if (\App\Services\DispatchSettingsService::driverVerificationEnabled() && $driver->driverVerification?->status !== 'approved') {
                return response()->json(['rides' => []], 200);
            }

            // A job already on this driver (accepted .. started), e.g. a ride
            // or parcel the admin assigned: the app polls this endpoint, so
            // return it here as active_ride (and no new offers on top of it).
            $active = Ride::with('stops')
                ->where('driver_id', $driver->id)
                ->whereIn('ride_type', ['ride', 'parcel'])
                ->whereIn('status', ['accepted', 'en_route', 'arrived', 'started'])
                ->latest('accepted_at')
                ->first();
            if ($active) {
                $active->passenger_name = $active->booking_passenger_name;
                $active->assigned_by_admin = $active->status_updated_by_role === 'admin' && $active->status === 'accepted';
                $active->type = $active->ride_type === 'parcel' ? 'parcel' : 'taxi_ride';
                return response()->json(['rides' => [], 'active_ride' => $active], 200);
            }

            // Batch 3 Part 4 -- offline drivers see no jobs. NULL (never used
            // the toggle) still counts as online.
            if ($driver->isOffline()) {
                return response()->json(['rides' => [], 'online_status' => 'offline'], 200);
            }

            // -------------------------
            // Time windows
            // -------------------------
            $tenMinutesAgo   = now()->subMinutes(10);   // ride life

            // -------------------------
            // Driver vehicle type
            // -------------------------
            $driverVehicleType = DriverVehicle::where('driver_id', $driver->id)
                ->value('vehicle_type_id');

            if (!$driverVehicleType) {
                return response()->json(['rides' => []], 200);
            }

            $assignedRide = Ride::where('status', 'requested')
                ->where('driver_id', $driver->id)
                ->where('requested_at', '>=', $tenMinutesAgo)
                ->latest('requested_at')->latest('id')->first();
            if ($assignedRide && ManualTaxiAssignment::isManualTaxi($assignedRide)
                && ManualTaxiAssignment::expiresAt($assignedRide)?->isPast()) {
                ManualTaxiAssignment::release($assignedRide->id, $driver->id, ManualTaxiAssignment::EXPIRED);
                $assignedRide = null;
            }

            $isDeliveryVehicle = !($assignedRide && ManualTaxiAssignment::isManualTaxi($assignedRide))
                && VehicleType::where('id', $driverVehicleType)->where('is_delivery', '1')->exists();

            // Batch 1 Part 8 -- riders at or above their cash-in-hand limit
            // get no new offers until they settle with Admin/Finance.
            if ($isDeliveryVehicle && \App\Services\RiderCashService::isOverLimit($driver->id)) {
                return response()->json([
                    'rides' => [],
                    'message' => 'Your cash-in-hand balance is over the limit. Please settle with the office before accepting new deliveries.',
                ], 200);
            }

            // Batch 2 Part 5 -- taxi drivers at or above their outstanding
            // balance (commission+SST owed on cash fares) OR on weekly
            // Tuesday 12:00 PM payment hold get no new offers until they settle.
            if (!$isDeliveryVehicle) {
                $paymentHold = \App\Services\TaxiBalanceService::paymentHoldStatus($driver);
                if ($paymentHold['is_on_hold']) {
                    return response()->json([
                        'rides' => [],
                        'message' => 'Clear your dues/payment',
                        'offer_block_reason' => 'weekly_payment_hold',
                        'payment_hold' => $paymentHold,
                        'outstanding_balance' => $paymentHold['amount_due'],
                    ], 200);
                }

                $balance = \App\Services\TaxiBalanceService::currentBalance($driver->id);
                $limit = \App\Services\DispatchSettingsService::taxiOutstandingLimit();
                if ($balance >= $limit) {
                    return response()->json([
                        'rides' => [],
                        'message' => 'Your outstanding balance is over the limit. Please settle with the office before accepting new rides.',
                        'offer_block_reason' => 'taxi_balance_limit',
                        'outstanding_balance' => $balance,
                        'outstanding_limit' => $limit,
                    ], 200);
                }
            }

            // -------------------------
            // Ride pre-assigned directly to this driver (e.g. admin "Assign Trip")
            // bypasses proximity/vehicle-type/log filters below — it's already
            // locked to this driver regardless of distance or vehicle match.
            // -------------------------
            if ($assignedRide) {
                ManualTaxiAssignment::appendOfferDetails($assignedRide);

                return response()->json([
                    'rides' => collect([$assignedRide]),
                ], 200);
            }

            // -------------------------
            // Batch 2 Part 2 -- does this driver already hold an active
            // (unexpired, pending) offer? If so, that's the ride to show
            // them -- no new offer gets created on top of it.
            // -------------------------
            $myActiveOffer = RideOffer::current()->where('driver_id', $driver->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->latest('offered_at')
                ->first();

            $ride = null;

            if ($myActiveOffer) {
                $ride = Ride::where('id', $myActiveOffer->ride_id)->where('status', 'requested')->first();
                if (!$ride) {
                    // Ride moved on without this offer being cleaned up
                    // (shouldn't normally happen -- defensive only).
                    $myActiveOffer = null;
                }
            }

            if (!$myActiveOffer) {
                // Rides this driver has already been offered before, in
                // any status -- never re-offer the same job to them twice.
                $offeredToMe = RideOffer::where('driver_id', $driver->id)->current()->pluck('ride_id');

                // Rides currently out on an active offer to someone else.
                $activelyOfferedToOthers = RideOffer::where('status', 'pending')
                    ->where('expires_at', '>', now())
                    ->pluck('ride_id');

                $candidate = Ride::selectRaw("
                        rides.*,
                        (6371 * acos(
                            cos(radians(?)) *
                            cos(radians(pickup_latitude)) *
                            cos(radians(pickup_longitude) - radians(?)) +
                            sin(radians(?)) *
                            sin(radians(pickup_latitude))
                        )) AS distance
                    ", [
                        $driver->lat,
                        $driver->lang,
                        $driver->lat
                    ])
                    ->where('status', 'requested')
                    ->where('requested_at', '>=', $tenMinutesAgo)
                    ->where('vehicle_type_id', $driverVehicleType)
                    ->whereNotIn('id', $offeredToMe)
                    ->whereNotIn('id', $activelyOfferedToOthers)
                    ->orderBy('distance')
                    ->limit(1)
                    ->first();

                if ($candidate) {
                    // Re-check under lock -- two drivers could poll at the
                    // same instant and both see the same candidate ride.
                    DB::beginTransaction();
                    try {
                        $lockedRide = Ride::where('id', $candidate->id)
                            ->where('status', 'requested')
                            ->lockForUpdate()
                            ->first();

                        $stillUnoffered = $lockedRide && !RideOffer::where('ride_id', $lockedRide->id)
                            ->where('status', 'pending')
                            ->where('expires_at', '>', now())
                            ->exists();

                        if ($lockedRide && $stillUnoffered) {
                            $myActiveOffer = \App\Services\OfferDispatchService::createOffer($lockedRide, $driver);
                            $ride = $lockedRide;
                        }

                        DB::commit();
                    } catch (\Throwable $e) {
                        DB::rollBack();
                        Log::error('getLatestRides offer creation failed', ['ride_id' => $candidate->id, 'error' => $e->getMessage()]);
                    }
                }
            }

            if (!$ride) {
                return response()->json(['rides' => []], 200);
            }

            // -------------------------
            // Boost logic
            // -------------------------
            $now = now('Asia/Karachi')->format('H:i');
            $boostServiceType = $ride->ride_type === 'delivery' ? 'delivery' : 'ride';
            $busyHour = DB::table('boost_hours')
                ->where('service_type', $boostServiceType)
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->first();

            $multiplier = $busyHour ? (float)$busyHour->multiplier : 1.0;

            $ride->boost_multiplier = $multiplier;
            $ride->is_boost = $multiplier > 1;
            $ride->final_fare = isset($ride->total_fare)
                ? $ride->total_fare * $multiplier
                : null;

            // Batch 2 Part 2 -- countdown info for the app.
            $ride->offer_expires_at = $myActiveOffer->expires_at?->toIso8601String();
            $ride->offer_seconds_remaining = $myActiveOffer->expires_at
                ? max(0, $myActiveOffer->expires_at->getTimestamp() - now()->getTimestamp())
                : null;

            return response()->json([
                'rides' => collect([$ride])
            ], 200);

        } catch (\Throwable $e) {
            Log::error('getLatestRides failed', ['error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    public function getSingleRideDetails($ride_id)
    {
        try {
            $ride = Ride::with('stops')
                ->where('id', $ride_id)
                ->where('status', 'requested')
                ->first();

            if (!$ride) {
                return response()->json([
                    'message' => 'Ride not found or no longer available.'
                ], Response::HTTP_NOT_FOUND);
            }

            if (ManualTaxiAssignment::isManualTaxi($ride) && $ride->driver_id) {
                if ((int) $ride->driver_id !== (int) request()->user()->id) {
                    return response()->json(['message' => 'Ride not found or no longer available.'], 404);
                }
                if (ManualTaxiAssignment::expiresAt($ride)?->isPast()) {
                    ManualTaxiAssignment::release($ride->id, (int) $ride->driver_id, ManualTaxiAssignment::EXPIRED);
                    return response()->json(['message' => 'This offer has expired.'], 410);
                }

                return response()->json(['ride' => ManualTaxiAssignment::appendOfferDetails($ride)]);
            }

            // Get current busy hour multiplier
            $now = now('Asia/Karachi')->format('H:i');
            $boostServiceType = $ride->ride_type === 'delivery' ? 'delivery' : 'ride';
            $busyHour = DB::table('boost_hours')
                ->where('service_type', $boostServiceType)
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->first();

            $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
            $isBoost = $multiplier > 1 ? true : false;

            // Append boost info to the ride
            $ride->boost_multiplier = $multiplier;
            $ride->is_boost = $isBoost;

            // Optional: calculate final fare if total_fare exists
            if (isset($ride->total_fare)) {
                $ride->final_fare = $ride->total_fare * $multiplier;
            }

            return response()->json([
                'ride' => $ride,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Single Ride Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getCurrentRide(Request $request)
    {
        try {
            $driver = $request->user();

            $ride = Ride::with('stops')
                ->where('driver_id', $driver->id)
                ->whereIn('status', ['accepted', 'en_route', 'arrived', 'started'])
                ->latest()
                ->first();

            if (!$ride) {
                return response()->json([
                    'ride' => null,
                ], Response::HTTP_OK);
            }

            return response()->json([
                'ride' => $ride,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Current Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getRideDetails($ride_id)
    {
        try {
            $user = request()->user();
            $ride = Ride::with('stops')
                ->where('id', $ride_id)
                ->first();

            if (!$ride) {
                return response()->json([
                    'message' => 'Ride not found or no longer available.'
                ], Response::HTTP_NOT_FOUND);
            }
            if ($ride->status === 'requested' && $ride->driver_id && ManualTaxiAssignment::isManualTaxi($ride)) {
                if ((int) $ride->driver_id !== (int) $user->id) {
                    return response()->json(['message' => 'Ride not found or no longer available.'], 404);
                }
                if (ManualTaxiAssignment::expiresAt($ride)?->isPast()) {
                    ManualTaxiAssignment::release($ride->id, (int) $ride->driver_id, ManualTaxiAssignment::EXPIRED);
                    return response()->json(['message' => 'This offer has expired.'], 410);
                }
                ManualTaxiAssignment::appendOfferDetails($ride);
            }

            $ride->passenger_name = $ride->booking_passenger_name;
            $isRideAccepted = $ride->status == 'accepted' ? true : false;

            return response()->json([
                'ride' => $ride,
                'is_ride_accepted' => $isRideAccepted,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Ride Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function OfferToRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'proposed_price' => 'required|numeric|min:0',
            'eta_minutes' => 'required|integer|min:0',
            'note' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        $transactionLevel = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $ride = Ride::whereKey($request->ride_id)->lockForUpdate()->firstOrFail();
            if ($ride->status !== 'requested') {
                return response()->json([
                    'message' => 'Ride is no longer available for offer.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Ride was pre-locked to this driver by the admin (Custom Ride "Assign Trip").
            // There is no passenger on the other end to accept a counter-offer, so accepting
            // here finalizes the ride immediately instead of creating a pending offer.
            if ($ride->driver_id && (int) $ride->driver_id === (int) auth()->id()) {
                $rideOffer = new RideOffer();
                $rideOffer->ride_id = $ride->id;
                $rideOffer->driver_id = auth()->id();
                $rideOffer->proposed_price = $request->proposed_price;
                $rideOffer->eta_minutes = $request->eta_minutes;
                $rideOffer->note = $request->note ?? 'Auto Accepted (Pre-Assigned by Admin)';
                $rideOffer->offered_at = now();
                $rideOffer->accepted_at = now();
                $rideOffer->status = 'accepted';
                $rideOffer->save();

                $ride->total_fare = $rideOffer->proposed_price;
                $ride->status = 'accepted';
                $ride->accepted_at = now();
                $ride->save();
                DB::commit();

                try {
                    broadcast(new \App\Events\RideStatusUpdated($ride));
                } catch (\Throwable $e) {
                    Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
                }

                try {
                    broadcast(new \App\Events\RideOfferCreated($rideOffer));
                    broadcast(new \App\Events\RideOfferStatusUpdated($rideOffer));
                } catch (\Throwable $e) {
                    Log::error('RideOffer broadcast failed', ['offer_id' => $rideOffer->id, 'error' => $e->getMessage()]);
                }

                return response()->json([
                    'message' => 'Ride accepted successfully.',
                    'ride' => $ride,
                ], Response::HTTP_OK);
            }

            // Create a new ride offer
            $rideOffer = new RideOffer();
            $rideOffer->ride_id = $ride->id;
            $rideOffer->driver_id = auth()->id();
            $rideOffer->proposed_price = $request->proposed_price;
            $rideOffer->eta_minutes = $request->eta_minutes;
            $rideOffer->note = $request->note;
            $rideOffer->offered_at = now();
            $rideOffer->status = 'pending';
            $rideOffer->save();

            RideDriverLog::updateOrCreate(
                [
                    'ride_id' => $ride->id,
                    'driver_id' => auth()->id(),
                ],
                [
                    'action' => 'sent',
                    'note'   => $request->note ?? 'Ride offer Pending by driver',
                ]
            );
            DB::commit();

            try {
                broadcast(new \App\Events\RideOfferCreated($rideOffer));
            } catch (\Throwable $e) {
                Log::error('RideOfferCreated broadcast failed', ['offer_id' => $rideOffer->id, 'error' => $e->getMessage()]);
            }


            $passenger = $ride->passenger;
            app('notificationService')->notifyUsers(
                [$passenger],
                'New Ride Offer',
                'A driver has offered a ride for your request.',
                'ride_offers',
                $rideOffer->id,
                'ride_offer_details'
            );

            return response()->json([
                'message' => 'Ride offered successfully.',
                'ride' => $ride,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Offer to Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
        }
    }

    /**
     * Fixed-price direct-accept: the app is Uber-style, not a bidding
     * marketplace, so there is no proposed_price/counter-offer step here --
     * the driver simply claims the ride at the fare already shown to the
     * passenger at request time. Locks the row so that if two drivers who
     * both got the NewRideRequested push tap Accept at the same moment,
     * only the first commits and the second gets a clean "no longer
     * available" instead of silently overwriting the assignment.
     */
    public function acceptRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        // See DispatchSettingsService::driverVerificationEnabled(),
        // the single switch for every verification gate in the app.
        if (\App\Services\DispatchSettingsService::driverVerificationEnabled() && auth()->user()->driverVerification?->status !== 'approved') {
            return response()->json([
                'message' => 'Your account is not verified yet.'
            ], Response::HTTP_FORBIDDEN);
        }

        if (auth()->user()->isOffline()) {
            return response()->json([
                'message' => 'You are offline. Go online to accept jobs.'
            ], Response::HTTP_FORBIDDEN);
        }

        // Batch 1 Part 8 / Batch 2 Part 5 -- second line of defense
        // against the cash/outstanding-limit gates in getLatestRides():
        // a ride already fetched before the limit was hit shouldn't
        // still be acceptable.
        $acceptingDriverVehicleType = DriverVehicle::where('driver_id', auth()->id())->value('vehicle_type_id');
        $requestedRide = Ride::find($request->ride_id);
        $isDeliveryVehicle = !($requestedRide && ManualTaxiAssignment::isManualTaxi($requestedRide))
            && $acceptingDriverVehicleType && VehicleType::where('id', $acceptingDriverVehicleType)->where('is_delivery', '1')->exists();

        if ($isDeliveryVehicle && \App\Services\RiderCashService::isOverLimit(auth()->id())) {
            return response()->json([
                'message' => 'Your cash-in-hand balance is over the limit. Please settle with the office before accepting new deliveries.'
            ], Response::HTTP_FORBIDDEN);
        }

        if (!$isDeliveryVehicle) {
            $paymentHold = \App\Services\TaxiBalanceService::paymentHoldStatus(auth()->id());
            if ($paymentHold['is_on_hold']) {
                return response()->json([
                    'message' => 'Clear your dues/payment',
                    'offer_block_reason' => 'weekly_payment_hold',
                    'payment_hold' => $paymentHold,
                ], Response::HTTP_FORBIDDEN);
            }

            if (\App\Services\TaxiBalanceService::isOverLimit(auth()->id())) {
                return response()->json([
                    'message' => 'Your outstanding balance is over the limit. Please settle with the office before accepting new rides.'
                ], Response::HTTP_FORBIDDEN);
            }
        }

        DB::beginTransaction();

        try {
            $ride = Ride::where('id', $request->ride_id)->lockForUpdate()->first();

            if ($ride && (int) $ride->driver_id === (int) auth()->id()
                && in_array($ride->status, ['accepted', 'en_route', 'arrived', 'started'], true)) {
                DB::commit();
                return response()->json(['message' => 'Ride accepted successfully.', 'ride' => $ride]);
            }

            if (!$ride || $ride->status !== 'requested') {
                DB::rollBack();
                return response()->json([
                    'message' => 'Ride is no longer available.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Review follow-up -- an admin-pre-assigned ride (driver_id set
            // ahead of time, before this driver ever called accept) is a
            // deliberate human choice, not the broadcast/poll race -- it
            // never gets a RideOffer row (see Dashboard\RideController's
            // "Assign Trip") and is unaffected by allowLegacyDirectAccept()
            // either way.
            $wasPreAssignedToThisDriver = (int) $ride->driver_id === (int) auth()->id();
            if ($ride->driver_id && !$wasPreAssignedToThisDriver) {
                DB::rollBack();
                return response()->json(['message' => 'This ride is assigned to another driver.'], 403);
            }
            if ($wasPreAssignedToThisDriver && $ride->ride_type === 'ride' && $ride->created_by
                && ManualTaxiAssignment::expiresAt($ride)?->isPast()) {
                DB::rollBack();
                ManualTaxiAssignment::release($ride->id, auth()->id(), ManualTaxiAssignment::EXPIRED);
                return response()->json(['message' => 'This offer has expired.'], 410);
            }

            // Batch 2 Part 2 -- a driver who polled getLatestRides holds a
            // formal pending offer with an expiry; honor/enforce that here.
            // A driver who tapped Accept straight from the NewRideRequested
            // push (no poll, no offer row) falls through to the direct
            // accepted-record creation below, same as before this change,
            // as long as allowLegacyDirectAccept() is still on (the default).
            $existingOffer = RideOffer::current()->where('ride_id', $ride->id)
                ->where('driver_id', auth()->id())
                ->where('status', 'pending')
                ->first();

            if ($existingOffer && $existingOffer->expires_at && $existingOffer->expires_at->isPast()) {
                DB::rollBack();
                \App\Services\OfferDispatchService::expireOffer($existingOffer);
                return response()->json([
                    'message' => 'This offer has expired.'
                ], 410);
            }

            if (!$existingOffer && !$wasPreAssignedToThisDriver && !\App\Services\DispatchSettingsService::allowLegacyDirectAccept()) {
                DB::rollBack();
                return response()->json([
                    'message' => 'You were not offered this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            if ($existingOffer) {
                $existingOffer->status = 'accepted';
                $existingOffer->accepted_at = now();
                $existingOffer->save();
                $rideOffer = $existingOffer;
            } else {
                $rideOffer = new RideOffer();
                $rideOffer->ride_id = $ride->id;
                $rideOffer->driver_id = auth()->id();
                $rideOffer->proposed_price = $ride->total_fare;
                $rideOffer->eta_minutes = 0;
                $rideOffer->note = 'Direct accept (fixed price)';
                $rideOffer->offered_at = now();
                $rideOffer->accepted_at = now();
                $rideOffer->status = 'accepted';
                $rideOffer->save();
            }

            $ride->driver_id = auth()->id();
            $ride->status = 'accepted';
            $ride->accepted_at = now();
            $ride->status_updated_by = auth()->id();
            $ride->status_updated_by_role = 'driver';
            $ride->save();

            RideDriverLog::updateOrCreate(
                [
                    'ride_id' => $ride->id,
                    'driver_id' => auth()->id(),
                ],
                [
                    'action' => 'accepted',
                    'note'   => 'Ride accepted by driver',
                ]
            );

            DB::commit();

            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
                broadcast(new \App\Events\RideOfferCreated($rideOffer));
                broadcast(new \App\Events\RideOfferStatusUpdated($rideOffer));
            } catch (\Throwable $e) {
                Log::error('Ride accept broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            $acceptingDriver = $ride->driver;
            if ($acceptingDriver && $acceptingDriver->lat !== null && $acceptingDriver->lang !== null) {
                $this->broadcastRoute(
                    $ride,
                    'to_pickup',
                    'accept',
                    (float) $acceptingDriver->lat,
                    (float) $acceptingDriver->lang,
                    (float) $ride->pickup_latitude,
                    (float) $ride->pickup_longitude
                );
            }

            if (!$wasPreAssignedToThisDriver) {
                $this->notifyRideNoLongerAvailable($ride, auth()->id());
            }

            $passenger = $ride->passenger;
            try {
                app('notificationService')->notifyUsers(
                    [$passenger],
                    'Driver Assigned',
                    'A driver has accepted your ride request.',
                    'rides',
                    $ride->id,
                    'ride_details'
                );
            } catch (\Throwable $e) {
                Log::warning('Ride acceptance push failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            return response()->json([
                'message' => 'Ride accepted successfully.',
                'ride' => $ride,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('API Accept Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Tells the other drivers who received NewRideRequested for this ride
     * (same vehicle-type + 5km eligibility query used to send it) that it's
     * been claimed, so their popups dismiss. Best-effort: failure here must
     * never undo the accept that already committed.
     */
    private function notifyRideNoLongerAvailable(Ride $ride, int $acceptedByDriverId): void
    {
        try {
            $radiusKm = 5;

            // See DispatchSettingsService::driverVerificationEnabled(),
            // the single switch for every verification gate in the app.
            $driverIds = DriverVehicle::where('vehicle_type_id', $ride->vehicle_type_id)
                ->join('users', 'users.id', '=', 'driver_vehicles.driver_id')
                ->when(\App\Services\DispatchSettingsService::driverVerificationEnabled(), function ($q) {
                    $q->join('driver_verifications', function ($join) {
                        $join->on('driver_verifications.driver_id', '=', 'driver_vehicles.driver_id')
                            ->where('driver_verifications.status', '=', 'approved');
                    });
                })
                ->whereNotNull('users.lat')
                ->whereNotNull('users.lang')
                ->where('driver_vehicles.driver_id', '!=', $acceptedByDriverId)
                ->selectRaw("
                    driver_vehicles.driver_id,
                    (6371 * acos(
                        cos(radians(?)) *
                        cos(radians(users.lat)) *
                        cos(radians(users.lang) - radians(?)) +
                        sin(radians(?)) *
                        sin(radians(users.lat))
                    )) AS distance
                ", [
                    $ride->pickup_latitude,
                    $ride->pickup_longitude,
                    $ride->pickup_latitude,
                ])
                ->havingRaw('distance <= ?', [$radiusKm])
                ->pluck('driver_id');

            foreach ($driverIds as $driverId) {
                broadcast(new \App\Events\RideNoLongerAvailable($ride->id, (int) $driverId));
            }
        } catch (\Throwable $e) {
            Log::error('RideNoLongerAvailable broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
        }
    }

    public function rejectRide(Request $request)
    {
        if (ManualTaxiAssignment::release((int) $request->ride_id, auth()->id(), ManualTaxiAssignment::DECLINED)) {
            return response()->json(['message' => 'Offer rejected successfully']);
        }

        $rideDriverLog = RideDriverLog::where('ride_id', $request->ride_id)
            ->where('driver_id', auth()->id())
            ->first();

        if (!$rideDriverLog) {
            return response()->json([
                'message' => 'Ride offer not found or not accessible.'
            ], Response::HTTP_BAD_REQUEST);
        }

        // Mark offer rejected
        $rideDriverLog->action = 'rejected';
        $rideDriverLog->note = 'Driver rejected the ride offer';
        $rideDriverLog->save();

        // Batch 2 Part 2 -- mark the formal pending offer rejected too
        // (if one exists -- it might not, for a push-only accept flow that
        // never went through getLatestRides) and move the job on to the
        // next eligible driver immediately, rather than waiting for this
        // offer to merely expire.
        $pendingOffer = RideOffer::current()->where('ride_id', $request->ride_id)
            ->where('driver_id', auth()->id())
            ->where('status', 'pending')
            ->first();

        if ($pendingOffer) {
            \App\Services\OfferDispatchService::rejectOffer($pendingOffer);
        }

        return response()->json([
            'message' => 'Offer rejected successfully'
        ]);
    }

    /**
     * Batch 1 Part 7 -- a rider may upload a photo INSTEAD of the delivery
     * code only when marking the receiver unreachable (e.g. no answer at
     * the door) -- this never completes the parcel; it flags the job for
     * admin review, same as any other stuck-job escalation.
     */
    public function markParcelReceiverUnreachable(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'photo' => 'required|image|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $ride = Ride::find($request->ride_id);

            if (!$ride->delivery_code) {
                return response()->json([
                    'message' => 'This is not a parcel delivery.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ((int) $ride->driver_id !== (int) auth()->id()) {
                return response()->json([
                    'message' => 'You are not assigned to this parcel.'
                ], Response::HTTP_FORBIDDEN);
            }

            $ride->receiver_unreachable_photo = $request->file('photo')->store('uploads/parcel-unreachable', 'public');
            $ride->flagged_for_review = true;
            // Review follow-up -- previously left on whatever status the
            // rider was at (usually 'started'), which kept the ride
            // permanently "in progress" and the rider stuck with it,
            // unable to take new jobs, until an admin happened to notice.
            // 'delivery_failed' is its own holding state: the parcel sits
            // here (effectively "returned to sender" until admin acts --
            // nothing re-attempts delivery on its own) and the rider is
            // released immediately so they're free for new offers.
            $ride->status = 'delivery_failed';
            $ride->driver_id = null;
            $ride->save();

            Log::warning('Parcel receiver unreachable, flagged for review', [
                'ride_id' => $ride->id,
                'driver_id' => auth()->id(),
            ]);

            return response()->json([
                'message' => 'Flagged for admin review. You have been released from this parcel and are now available for new offers.',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('markParcelReceiverUnreachable failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 1 Part 8 -- rider confirms COD cash collected on a parcel,
     * with the amount. Parcel equivalent of
     * Restaurant\DeliveryController::confirmCashCollected().
     */
    public function confirmParcelCashCollected(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'amount' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $ride = Ride::find($request->ride_id);

            if (!$ride->delivery_code) {
                return response()->json([
                    'message' => 'This is not a parcel delivery.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ((int) $ride->driver_id !== (int) auth()->id()) {
                return response()->json([
                    'message' => 'You are not assigned to this parcel.'
                ], Response::HTTP_FORBIDDEN);
            }

            if ($ride->payment_method !== 'cod') {
                return response()->json([
                    'message' => 'This parcel is not cash on delivery.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($ride->payment_status === 'collected') {
                return response()->json([
                    'message' => 'Cash already confirmed for this parcel.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Review follow-up -- same amount-due integrity check as the
            // inline path in updateRideStatus().
            $amountDue = (float) $ride->total_fare;
            $amountEntered = (float) $request->amount;
            $mismatch = abs($amountDue - $amountEntered) > 0.01;

            $ride->payment_status = 'collected';
            if ($mismatch) {
                $ride->cash_discrepancy_flagged = true;
                $ride->cash_entered_amount = $amountEntered;
                $ride->cash_due_amount = $amountDue;
            }
            $ride->save();

            // Taxi-driver parcels owe their commission through the
            // outstanding balance at completion instead.
            if ($ride->ride_type !== 'parcel') {
                \App\Services\RiderCashService::recordCollected(auth()->id(), $amountDue, Ride::class, $ride->id);
            }

            return response()->json([
                'message' => 'Cash collection confirmed.',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('confirmParcelCashCollected failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Review follow-up -- per-job earnings breakdown for the Driver and
     * Delivery apps (one shared endpoint; a delivery rider is a driver
     * account same as a taxi driver, same auth guard). Reads exclusively
     * from the Part 2 fare_breakdown snapshot, same principle as
     * Dashboard\PayrollController -- never recalculated from current
     * commission rates.
     *
     * Taxi rides and parcels both live on `rides`; a food delivery's
     * money breakdown instead lives on its `restaurant_orders` row (its
     * own `rides` row only ever carries routing/offer state, not the
     * food-leg commission split), so it's queried separately and the
     * underlying ride excluded from the rides side to avoid double
     * counting the same job twice.
     */
    public function earnings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'type' => 'nullable|in:taxi_ride,parcel,food_delivery',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $driverId = auth()->id();
            $start = $request->filled('start_date') ? $request->start_date . ' 00:00:00' : null;
            $end = $request->filled('end_date') ? $request->end_date . ' 23:59:59' : null;

            $foodRideIds = RestaurantOrder::whereNotNull('ride_id')->pluck('ride_id');

            $rideRows = collect();
            if ($request->type !== 'food_delivery') {
                $ridesQuery = Ride::where('driver_id', $driverId)
                    ->where('status', 'completed')
                    ->whereNotNull('fare_breakdown')
                    ->whereNotIn('id', $foodRideIds);

                if ($start && $end) {
                    $ridesQuery->whereBetween('completed_at', [$start, $end]);
                }
                if ($request->type === 'taxi_ride') {
                    $ridesQuery->where('ride_type', 'ride');
                } elseif ($request->type === 'parcel') {
                    $ridesQuery->whereIn('ride_type', ['delivery', 'parcel']);
                }

                $rideRows = $ridesQuery->get()->map(function ($ride) {
                    $fb = $ride->fare_breakdown ?? [];
                    return [
                        'type' => $ride->ride_type === 'ride' ? 'taxi_ride' : 'parcel',
                        'id' => $ride->id,
                        'completed_at' => $ride->completed_at?->toIso8601String(),
                        'gross' => (float) ($fb['rider_gross'] ?? 0),
                        'commission_rate' => $fb['commission_rate'] ?? null,
                        'commission_flat_pkr' => $fb['commission_flat_pkr'] ?? null,
                        'commission_amount' => (float) ($fb['commission_amount'] ?? 0),
                        'sst_rate' => $fb['sst_rate'] ?? null,
                        'sst_method' => $fb['sst_method'] ?? null,
                        'sst_amount' => (float) ($fb['sst_amount'] ?? 0),
                        'net' => (float) ($fb['rider_net'] ?? 0),
                    ];
                });
            }

            $orderRows = collect();
            if ($request->type === null || $request->type === 'food_delivery') {
                $deliveredRideIds = Ride::where('driver_id', $driverId)->where('ride_type', 'delivery')->pluck('id');

                $ordersQuery = RestaurantOrder::whereIn('ride_id', $deliveredRideIds)
                    ->where('status', 'delivered')
                    ->whereNotNull('fare_breakdown');

                if ($start && $end) {
                    $ordersQuery->whereBetween('updated_at', [$start, $end]);
                }

                $orderRows = $ordersQuery->get()->map(function ($order) {
                    $fb = $order->fare_breakdown ?? [];
                    $customerPays = ($fb['delivery_charges_paid_by'] ?? null) === 'customer';
                    return [
                        'type' => 'food_delivery',
                        'id' => $order->id,
                        'order_number' => $order->order_number,
                        'completed_at' => $order->updated_at?->toIso8601String(),
                        'gross' => (float) ($fb['rider_gross'] ?? 0),
                        'commission_flat_pkr' => $customerPays ? null : ($fb['platform_share_flat_pkr'] ?? null),
                        'commission_amount' => $customerPays ? 0.0 : (float) ($fb['platform_share_amount'] ?? 0),
                        'sst_rate' => $fb['sst_rate'] ?? null,
                        'sst_method' => $fb['sst_method'] ?? null,
                        'sst_amount' => $customerPays && ($fb['delivery_fare_sst_paid_by'] ?? null) !== 'rider'
                            ? 0.0 : (float) ($fb['sst_amount'] ?? 0),
                        'net' => (float) ($fb['rider_net'] ?? 0),
                        // Customer tip: 100% the rider's, kept from the cash.
                        'tip' => round((float) $order->tip_amount, 2),
                        'earned' => round((float) ($fb['rider_net'] ?? 0) + (float) $order->tip_amount, 2),
                    ];
                });
            }

            $rows = $rideRows->concat($orderRows)->sortByDesc('completed_at')->values();

            $totals = [
                'gross' => round($rows->sum('gross'), 2),
                'commission' => round($rows->sum('commission_amount'), 2),
                'sst' => round($rows->sum('sst_amount'), 2),
                'net' => round($rows->sum('net'), 2),
                'tips' => round($rows->sum('tip'), 2),
                // net + tips: everything the rider made.
                'earned' => round($rows->sum('net') + $rows->sum('tip'), 2),
                'count' => $rows->count(),
            ];

            $paidAmountQuery = DriverPayout::where('driver_id', $driverId);
            if ($request->filled('start_date') && $request->filled('end_date')) {
                $paidAmountQuery->where('period_start', '>=', $request->start_date)
                    ->where('period_end', '<=', $request->end_date);
            }
            $paidAmount = round((float) $paidAmountQuery->sum('amount'), 2);

            // Batch 2 Part 5 -- cash-in-hand (delivery) and outstanding
            // balance (taxi) both read from the same rider_cash_ledgers
            // table; only one will ever be non-zero for a given driver in
            // practice, but both are always returned so the app doesn't
            // need to know in advance which kind of driver it's showing.
            $cashBalance = \App\Services\RiderCashService::currentBalance($driverId);
            $cashLimit = \App\Services\FareBreakdownService::riderCashLimit();
            $outstandingBalance = \App\Services\TaxiBalanceService::currentBalance($driverId);
            $outstandingLimit = \App\Services\DispatchSettingsService::taxiOutstandingLimit();
            $owedBreakdown = \App\Services\TaxiBalanceService::owedBreakdown($driverId);
            $offlineEnabled = \App\Services\DispatchSettingsService::offlineSettlementEnabled();

            return response()->json([
                'rows' => $rows,
                'totals' => $totals,
                'payout_status' => [
                    'paid_amount' => $paidAmount,
                    'is_fully_paid' => $totals['net'] > 0 && $paidAmount >= $totals['net'],
                ],
                'cash_balance' => $cashBalance,
                'cash_limit' => $cashLimit,
                'cash_over_limit' => $cashBalance >= $cashLimit,
                'outstanding_balance' => $outstandingBalance,
                'outstanding_limit' => $outstandingLimit,
                'outstanding_over_limit' => $outstandingBalance >= $outstandingLimit,
                'sst_owed' => $owedBreakdown['sst_owed'],
                'commission_owed' => $owedBreakdown['commission_owed'],
                'delivery_sst_owed' => $owedBreakdown['delivery_sst_owed'],
                'total_owed' => $owedBreakdown['total_owed'],
                'offline_settlement_enabled' => $offlineEnabled,
                'offline_settlement_locked' => !$offlineEnabled,
                'payment_hold' => ($request->user()->hasRole('driver') && !$request->user()->hasRole('rider'))
                    ? \App\Services\TaxiBalanceService::paymentHoldStatus($request->user())
                    : null,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('Driver Earnings Failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updateRideStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'status' => 'required|in:en_route,arrived,started,completed,cancelled',
            'cancel_reason' => 'nullable|string|max:255',
            // Batch 1 Part 7 -- required only for a parcel marked completed
            // (a parcel ride has its own delivery_code; a taxi ride doesn't).
            'delivery_code' => 'nullable|string|size:4',
            // Batch 1 Part 8 follow-up -- required when completing a
            // still-uncollected COD parcel (checked below, since "still
            // uncollected" depends on the ride's own payment fields).
            'cash_collected_amount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        $transactionLevel = DB::transactionLevel();
        DB::beginTransaction();
        try {
            $ride = Ride::whereKey($request->ride_id)->lockForUpdate()->firstOrFail();

            if (in_array($ride->status, ['cancelled', 'completed', 'no_driver_found'], true)) {
                return response()->json(['message' => 'Ride is no longer active.'], Response::HTTP_CONFLICT);
            }
            if ($ride->driver_id && (int) $ride->driver_id !== (int) auth()->id()) {
                return response()->json([
                    'message' => 'You are not assigned to this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            if ($ride->status === 'requested' && $ride->ride_type === 'ride' && $ride->created_by
                && $ride->driver_id && ManualTaxiAssignment::expiresAt($ride)?->isPast()) {
                DB::rollBack();
                ManualTaxiAssignment::release($ride->id, auth()->id(), ManualTaxiAssignment::EXPIRED);
                return response()->json(['message' => 'This offer has expired.'], 410);
            }

            if ($request->status === 'cancelled') {
                if ($ride->ride_type !== 'ride' || !$ride->created_by || (int) $ride->driver_id !== (int) auth()->id()
                    || !in_array($ride->status, ['accepted', 'en_route', 'arrived', 'started'], true)) {
                    return response()->json(['message' => 'You cannot cancel this ride.'], Response::HTTP_CONFLICT);
                }

                $ride->forceFill([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                    'cancel_reason' => $request->input('cancel_reason') ?: 'Driver cancelled',
                    'status_updated_by' => auth()->id(),
                    'status_updated_by_role' => 'driver',
                ])->save();
                ManualTaxiAssignment::publish($ride, auth()->id());
                DB::commit();
                return response()->json(['message' => 'Ride cancelled. Dispatch can reassign it.']);
            }

            if (!$ride->driver_id) {
                $ride->driver_id = auth()->id();
            }

            // Batch 1 Part 7 -- proof of delivery for a parcel (identified
            // by having its own delivery_code; a food-delivery ride's code
            // lives on its restaurant_orders row instead, checked in
            // Restaurant\DeliveryController::updateDeliveryStatus). Capped
            // at 5 attempts before the ride locks and needs an admin
            // override (Dashboard\DeliveryController::overrideParcelDelivery).
            if ($request->status === 'completed' && $ride->delivery_code) {
                if ($ride->delivery_code_locked) {
                    return response()->json([
                        'message' => 'Too many incorrect codes -- this parcel needs an admin override to mark delivered.'
                    ], Response::HTTP_FORBIDDEN);
                }

                // No code sent at all (e.g. tapped Complete before the
                // code box): ask for it, without using up an attempt.
                if (!$request->filled('delivery_code')) {
                    return response()->json([
                        'message' => 'Enter the 4-digit delivery code from the receiver to complete this parcel.',
                        'code_required' => true,
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                if ($request->delivery_code !== $ride->delivery_code) {
                    $ride->delivery_code_attempts++;
                    if ($ride->delivery_code_attempts >= 5) {
                        $ride->delivery_code_locked = true;
                    }
                    $ride->save();
                    DB::commit();

                    Log::warning('Parcel delivery code attempt failed', [
                        'ride_id' => $ride->id,
                        'driver_id' => auth()->id(),
                        'attempts' => $ride->delivery_code_attempts,
                    ]);

                    return response()->json([
                        'message' => $ride->delivery_code_locked
                            ? 'Too many incorrect codes -- this parcel now needs an admin override to mark delivered.'
                            : 'Incorrect delivery code. ' . (5 - $ride->delivery_code_attempts) . ' attempt(s) remaining.'
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                // Batch 1 Part 8 follow-up -- a COD parcel can no longer be
                // completed without the cash amount in this same request,
                // unless it was already confirmed separately via
                // confirmParcelCashCollected() (kept for backward
                // compatibility with app builds that still call it as a
                // separate step).
                if ($ride->payment_method === 'cod' && $ride->payment_status !== 'collected' && !$request->filled('cash_collected_amount')) {
                    return response()->json([
                        'message' => 'cash_collected_amount is required to complete a cash-on-delivery parcel.'
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $ride->status = $request->status;

            if ($request->status === 'arrived') {
                $ride->arrived_at = now();
            } elseif ($request->status === 'started') {
                $ride->started_at = now();

                // Freeze the late-wait penalty the moment the ride starts,
                // so it stops accruing once the passenger is in the car.
                $waitPenalty = $ride->calculateWaitPenalty($ride->started_at);
                if ($waitPenalty > 0) {
                    $ride->wait_penalty = $waitPenalty;
                    $ride->extra_charges += $waitPenalty;
                    $ride->total_fare += $waitPenalty;
                }
            } elseif ($request->status === 'completed') {
                $ride->completed_at = now();

                // Batch 1 Part 2 -- snapshot the final money breakdown now,
                // not at creation, since total_fare can still change before
                // this point (wait penalty). Stored on fare_breakdown so
                // later Pricing & Fees changes never alter this ride's
                // history; payroll/exports/admin views read this instead
                // of recalculating from current settings.
                if ($ride->distance_km !== null) {
                    $ride->distance_charged_km = FareBreakdownService::roundUpToKm((float) $ride->distance_km);
                }

                $taxiRates = $ride->fare_breakdown['taxi_charge_rates'] ?? null;
                $ride->fare_breakdown = $ride->ride_type === 'ride' && $taxiRates
                    ? FareBreakdownService::taxiFare((float) $ride->total_fare, $taxiRates, ($ride->fare_breakdown['taxi_charges_paid_by'] ?? null) === 'driver') + [
                        'distance_actual_km' => $ride->distance_km,
                        'distance_charged_km' => $ride->distance_charged_km,
                        'calculated_at' => now()->toDateTimeString(),
                    ]
                    : FareBreakdownService::buildRideSnapshot([
                    'subtotal' => $ride->total_fare,
                    'is_delivery' => $ride->ride_type === 'delivery',
                    'distance_actual_km' => $ride->distance_km,
                    'distance_charged_km' => $ride->distance_charged_km,
                ]);

                if ($ride->delivery_code && $ride->payment_method === 'cod' && $ride->payment_status !== 'collected') {
                    $ride->payment_status = 'collected';
                }

                // Batch 2 Part 5 -- a cash-paid taxi fare means the driver
                // collects the customer's total, including any customer-paid
                // platform fee and SST. The collected charges are remitted
                // separately from driver earnings. Older rides use their
                // original driver-paid commission and SST.
                // Recorded as its own
                // ledger entry (reusing Batch 1 Part 8's rider cash
                // ledger -- see TaxiBalanceService). Parcels/food
                // deliveries are excluded (ride_type === 'ride' only):
                // their commission is already settled differently (the
                // delivery fee itself, not kept by the driver at all).
                // Parcels done by taxi drivers (ride_type 'parcel') work
                // the same way: the driver keeps the COD fee and owes the
                // commission+SST.
                $driverKeepsCash = ($ride->ride_type === 'ride' && $ride->payment_method === 'cash')
                    || ($ride->ride_type === 'parcel' && $ride->payment_method === 'cod');
                $taxiCashFareOwed = $driverKeepsCash
                    ? round(
                        ($ride->fare_breakdown['customer_platform_fee'] ?? 0) + $ride->fare_breakdown['commission_amount']
                        + ($ride->fare_breakdown['customer_sst'] ?? 0) + $ride->fare_breakdown['sst_amount'], 2
                    )
                    : null;
            }

            $ride->status_updated_by = auth()->id();
            $ride->status_updated_by_role = 'driver';

            if ($request->status === 'completed' && $ride->delivery_code && $request->filled('cash_collected_amount') && $ride->getOriginal('payment_status') !== 'collected') {
                // Review follow-up -- amount due is computed server-side
                // (never trusted from the rider's entry). A mismatch
                // doesn't block completion -- it still completes -- but
                // the ledger always records what was actually due, and
                // the ride is flagged with both numbers for admin review.
                $amountDue = (float) $ride->total_fare;
                $amountEntered = (float) $request->cash_collected_amount;
                $mismatch = abs($amountDue - $amountEntered) > 0.01;

                if ($mismatch) {
                    $ride->cash_discrepancy_flagged = true;
                    $ride->cash_entered_amount = $amountEntered;
                    $ride->cash_due_amount = $amountDue;
                }

                DB::transaction(function () use ($ride, $amountDue) {
                    $ride->save();

                    // Taxi-driver parcels settle through the outstanding
                    // balance (recorded below), not the rider cash-in-hand.
                    if ($ride->ride_type !== 'parcel') {
                        \App\Services\RiderCashService::recordCollected(
                            auth()->id(),
                            $amountDue,
                            Ride::class,
                            $ride->id
                        );
                    }
                });
            } else {
                $ride->save();
            }

            if (!empty($taxiCashFareOwed) && $taxiCashFareOwed > 0) {
                \App\Services\TaxiBalanceService::recordOwed(
                    $ride->driver_id,
                    $taxiCashFareOwed,
                    Ride::class,
                    $ride->id
                );
            }

            DB::commit();
            $passenger = $ride->passenger;
            if ($request->status === 'en_route') {
                $title = 'Driver En Route';
                $message = "Your driver is en route to the pickup location.";
            } elseif ($request->status === 'arrived') {
                $title = 'Driver Arrived';
                $message = "Your driver has arrived at the pickup location.";
            } elseif ($request->status === 'started') {
                $title = 'Ride Started';
                $message = "Your ride has started.";
            } else {
                $title = 'Ride Completed';
                $message = "Your ride has been completed.";
            }
            $extraData = [];
            $highPriority = false;
            if ($request->status === 'arrived') {
                $extraData = [
                    'call_type' => 'driver_arrived',
                    'audio_url' => env('DRIVER_ARRIVED_AUDIO_URL') ?: (rtrim((string) config('app.url', 'https://urbanv2.hawkhorizon.com'), '/') . '/audio/driver-arrived.mp3'),
                    'voice_message_en' => 'Your driver has arrived.',
                    'voice_message_ur' => 'Apka driver apki location pa pohonch chuka ha.',
                    'driver_name' => $ride->driver?->name ?? 'Your Driver',
                ];
                $highPriority = true;
            }
            app('notificationService')->notifyUsers(
                [$passenger],
                $title,
                $message,
                'rides',
                $ride->id,
                'ride_details',
                false,
                $extraData,
                $highPriority
            );

            // Update status so the passenger can see live
            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            if ($request->status === 'started'
                && $ride->pickup_latitude !== null
                && $ride->dropoff_latitude !== null
            ) {
                $this->broadcastRoute(
                    $ride,
                    'to_dropoff',
                    'start',
                    (float) $ride->pickup_latitude,
                    (float) $ride->pickup_longitude,
                    (float) $ride->dropoff_latitude,
                    (float) $ride->dropoff_longitude
                );
            }

            return response()->json([
                'message' => 'Ride status updated successfully.',
                'ride' => $ride,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Update Ride Status failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
        }
    }

    // public function getRideHistory(Request $request)
    // {
    //     try {
    //         $driverId = $request->user()->id;

    //         $rides = Ride::where('driver_id', $driverId)
    //             ->whereIn('status', ['completed', 'cancelled'])
    //             ->orderBy('created_at', 'desc')
    //             ->get();

    //         return response()->json([
    //             'ride_history' => $rides,
    //         ], Response::HTTP_OK);
    //     } catch (\Throwable $th) {
    //         Log::error('API Get Ride History failed', ['error' => $th->getMessage()]);
    //         return response()->json([
    //             'message' => 'Something went wrong!'
    //         ], Response::HTTP_INTERNAL_SERVER_ERROR);
    //     }
    // }

    public function getRideHistory(Request $request)
    {
        try {
            $user = $request->user();
            $driverId = $user->id;

            // Every job this driver did -- taxi rides, parcels and
            // deliveries. (Riders are driver-role accounts too, so the old
            // role-based ride_type filter only ever returned taxi rides.)
            $rides = Ride::where('driver_id', $driverId)
                ->whereIn('status', ['completed', 'cancelled'])
                ->orderBy('created_at', 'desc')
                ->get();

            // Attach the commission/SST breakdown so the driver app can show
            // how the gross fare splits into platform fees vs. their net
            // take-home, matching the same figures shown in admin payroll.
            $rideHistory = $rides->map(function (Ride $ride) {
                $data = $ride->toArray();
                // Deliveries use the flat platform share (and their saved
                // snapshot), not the taxi commission percent.
                $isDelivery = in_array($ride->ride_type, ['delivery', 'parcel'], true);
                $data['fare_breakdown'] = $ride->status === 'completed' && $ride->total_fare > 0
                    ? ($isDelivery
                        ? FareBreakdownService::calculate((float) $ride->total_fare, null, FareBreakdownService::platformShareAmount())
                        : FareBreakdownService::calculate((float) $ride->total_fare))
                    : null;
                if ($ride->status === 'completed' && isset($ride->fare_breakdown['taxi_charge_rates'])) {
                    $data['fare_breakdown'] = $ride->fare_breakdown + [
                        'gross_fare' => (float) $ride->total_fare,
                        'commission' => $ride->fare_breakdown['commission_amount'],
                        'sst_on_commission' => 0.0,
                        'sst_on_ride_fare' => 0.0,
                        'remaining' => round((float) $ride->total_fare - $ride->fare_breakdown['commission_amount']
                            - ($ride->fare_breakdown['sst_on_commission'] ?? 0), 2),
                        'driver_income' => $ride->fare_breakdown['rider_net'],
                        'income_percent' => $ride->total_fare > 0
                            ? round(100 * $ride->fare_breakdown['rider_net'] / $ride->total_fare, 2) : 0,
                    ];
                }

                return $data;
            });

            return response()->json([
                'ride_history' => $rideHistory,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Ride History failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Per-ride PDF receipt for the driver -- fare + the same commission/SST
     * breakdown shown in Ride History and admin payroll, so a driver can
     * keep/share a record of exactly how their net income was calculated.
     */
    public function downloadRideReceipt(Request $request, $id)
    {
        try {
            $driver = $request->user();
            $ride = Ride::find($id);

            if (!$ride || (int) $ride->driver_id !== (int) $driver->id) {
                return response()->json([
                    'message' => 'Ride not found.'
                ], Response::HTTP_NOT_FOUND);
            }

            if ($ride->status !== 'completed' || $ride->total_fare <= 0) {
                return response()->json([
                    'message' => 'No fare breakdown available for this ride.'
                ], Response::HTTP_BAD_REQUEST);
            }

            $rates = $ride->fare_breakdown['taxi_charge_rates'] ?? null;
            $breakdown = FareBreakdownService::calculate((float) $ride->total_fare, $rates['commission'] ?? null, null, $rates);

            $geocoder = app(\App\Services\GeocodingService::class);

            $pdf = Pdf::loadView('pdf.ride-receipt', [
                'ride' => $ride,
                'pickupAddress' => $geocoder->reverseGeocode($ride->pickup_latitude, $ride->pickup_longitude)
                    ?? $ride->pickup_latitude . ', ' . $ride->pickup_longitude,
                'dropoffAddress' => $geocoder->reverseGeocode($ride->dropoff_latitude, $ride->dropoff_longitude)
                    ?? $ride->dropoff_latitude . ', ' . $ride->dropoff_longitude,
                'breakdown' => $breakdown,
                'commissionPercent' => $rates['commission'] ?? FareBreakdownService::commissionPercent(),
                'sstCommissionPercent' => $rates['sst_commission'] ?? FareBreakdownService::sstCommissionPercent(),
                'sstRideFarePercent' => $rates['sst_fare'] ?? FareBreakdownService::sstRideFarePercent(),
            ])->setPaper('a4');

            return $pdf->download('URBAN_RIDE_RECEIPT_' . $ride->id . '.pdf');

        } catch (\Throwable $th) {
            Log::error('API Download Ride Receipt failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Continuous GPS ping while a taxi ride is active -- previously the only
     * write to users.lat/lang happened at login/registration, so a taxi
     * driver's position on the admin's live-tracking map was a one-time
     * snapshot, not a real trail. This is the taxi-side counterpart to
     * DeliveryController::updateRiderLocation(), and feeds
     * RideAnomalyDetector for wrong-direction / stale-GPS flags. The app
     * should call this every ~15-30s while status is en_route/started, and
     * every ~10-15s while online and idle (omit ride_id in that case) --
     * idle pings drive nearby.drivers for anyone currently searching nearby,
     * and keep driver-matching's "last known position" fresh instead of
     * stale from login time.
     */
    public function pingLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'nullable|exists:rides,id',
            'latitude' => 'required|numeric',
            'longitude' => 'required|numeric',
            'heading' => 'nullable|numeric|min:0|max:359',
            'speed_kmh' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $driver = $request->user();
            $ride = $request->filled('ride_id') ? Ride::find($request->ride_id) : null;

            if ($ride && (int) $ride->driver_id !== (int) $driver->id) {
                return response()->json([
                    'message' => 'You are not assigned to this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            $latitude = (float) $request->latitude;
            $longitude = (float) $request->longitude;
            $heading = $request->filled('heading') ? (float) $request->heading : null;
            $speedKmh = $request->filled('speed_kmh') ? (float) $request->speed_kmh : null;

            // Keep users.lat/lang current too, since other code (nearby-driver
            // matching, dispatch map's "last known" fallback) already reads it.
            $driver->lat = $latitude;
            $driver->lang = $longitude;
            // Batch 3 Part 4 -- sign of life for auto-offline.
            $driver->last_location_at = now();
            $driver->save();

            if ($ride) {
                app(\App\Services\RideAnomalyDetector::class)->recordPing(
                    $ride,
                    $driver,
                    $latitude,
                    $longitude,
                    $heading,
                    $speedKmh
                );

                // Live position for whoever's watching this ride (rider + admin).
                broadcast(new \App\Events\DriverLocationUpdated($ride, $latitude, $longitude, $heading, $speedKmh));

                // Auto-detect arrival at pickup so the driver doesn't have to
                // remember to tap "Arrived" -- mirrors updateRideStatus()'s
                // en_route -> arrived transition and its notify/broadcast calls.
                if ($ride->status === 'en_route'
                    && $ride->pickup_latitude !== null
                    && $ride->pickup_longitude !== null
                ) {
                    $distanceMeters = $this->haversineMeters(
                        $latitude,
                        $longitude,
                        (float) $ride->pickup_latitude,
                        (float) $ride->pickup_longitude
                    );

                    if ($distanceMeters <= 200) {
                        $ride->status = 'arrived';
                        $ride->arrived_at = now();
                        $ride->status_updated_by = $driver->id;
                        $ride->status_updated_by_role = 'driver';
                        $updated = Ride::whereKey($ride->id)->where('status', 'en_route')->where('driver_id', $driver->id)
                            ->update($ride->getDirty());
                        if (!$updated) {
                            return response()->json(['message' => 'Ride is no longer active.'], Response::HTTP_CONFLICT);
                        }
                        \App\Events\DispatchDashboardChanged::publish('jobs');

                        app('notificationService')->notifyUsers(
                            [$ride->passenger],
                            'Driver Arrived',
                            'Your driver has arrived at the pickup location.',
                            'rides',
                            $ride->id,
                            'ride_details',
                            false,
                            [
                                'call_type' => 'driver_arrived',
                                'audio_url' => env('DRIVER_ARRIVED_AUDIO_URL') ?: (rtrim((string) config('app.url', 'https://urbanv2.hawkhorizon.com'), '/') . '/audio/driver-arrived.mp3'),
                                'voice_message_en' => 'Your driver has arrived.',
                                'voice_message_ur' => 'Apka driver apki location pa pohonch chuka ha.',
                                'driver_name' => $driver->name ?? 'Your Driver',
                            ],
                            true
                        );

                        try {
                            broadcast(new \App\Events\RideStatusUpdated($ride));
                        } catch (\Throwable $th) {
                            Log::error('Broadcast RideStatusUpdated (auto-arrived) failed', ['error' => $th->getMessage()]);
                        }
                    }
                }

                if (in_array($ride->status, ['en_route', 'started'], true)) {
                    $this->broadcastProgress($ride, $latitude, $longitude);
                }
            } else {
                // Idle ping (no active ride) -- update nearby.drivers for
                // anyone currently searching nearby in this driver's vehicle
                // type, throttled per-ride so a burst of idle pings from many
                // drivers doesn't spam the channel faster than ~every 8s.
                // Also updates anyone still just browsing vehicle options
                // (pre-ride, no ride row exists yet) via the watch registry.
                $vehicleTypeId = DriverVehicle::where('driver_id', $driver->id)->value('vehicle_type_id');
                if ($vehicleTypeId) {
                    $this->broadcastNearbyDriversForSearchingRides($latitude, $longitude, $vehicleTypeId);
                    $this->broadcastNearbyDriversForPreRideWatches($latitude, $longitude, $vehicleTypeId);
                }
            }

            return response()->json([
                'message' => 'Location updated successfully.',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Ping Location failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Finds any ride currently searching (status='requested', unassigned)
     * within 5km of this idle ping that wants the same vehicle type, and
     * (throttled to ~once per 8s per ride, via cache) broadcasts an
     * anonymized, capped, rounded snapshot of nearby drivers for it.
     */
    private function broadcastNearbyDriversForSearchingRides(float $driverLat, float $driverLng, int $vehicleTypeId): void
    {
        try {
            $radiusKm = 5;

            $searchingRides = Ride::where('status', 'requested')
                ->whereNull('driver_id')
                ->where('vehicle_type_id', $vehicleTypeId)
                ->selectRaw("
                    rides.*,
                    (6371 * acos(
                        cos(radians(?)) *
                        cos(radians(pickup_latitude)) *
                        cos(radians(pickup_longitude) - radians(?)) +
                        sin(radians(?)) *
                        sin(radians(pickup_latitude))
                    )) AS distance
                ", [$driverLat, $driverLng, $driverLat])
                ->havingRaw('distance <= ?', [$radiusKm])
                ->get();

            $finder = app(\App\Services\NearbyDriversFinder::class);

            foreach ($searchingRides as $ride) {
                $cacheKey = "nearby_drivers_broadcast_ride_{$ride->id}";
                if (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
                    continue;
                }
                \Illuminate\Support\Facades\Cache::put($cacheKey, true, 8);

                $result = $finder->find((float) $ride->pickup_latitude, (float) $ride->pickup_longitude, $ride->vehicle_type_id);
                if (!$result) {
                    continue;
                }

                broadcast(new \App\Events\NearbyDriversUpdated($ride, $result['points'], $result['nearest_eta_min']));
            }
        } catch (\Throwable $e) {
            Log::error('NearbyDriversUpdated broadcast failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Same idea as broadcastNearbyDriversForSearchingRides() but for
     * passengers browsing the "choose a trip" screen before any ride
     * exists -- matched against the pre_ride_driver_watches registry
     * instead of a Ride row, broadcast on rider.{id} instead of ride.{id}.
     */
    private function broadcastNearbyDriversForPreRideWatches(float $driverLat, float $driverLng, int $vehicleTypeId): void
    {
        try {
            $radiusKm = 5;

            $watches = \App\Models\PreRideDriverWatch::active()
                ->where(function ($q) use ($vehicleTypeId) {
                    $q->whereNull('vehicle_type_id')->orWhere('vehicle_type_id', $vehicleTypeId);
                })
                ->selectRaw("
                    pre_ride_driver_watches.*,
                    (6371 * acos(
                        cos(radians(?)) *
                        cos(radians(pickup_latitude)) *
                        cos(radians(pickup_longitude) - radians(?)) +
                        sin(radians(?)) *
                        sin(radians(pickup_latitude))
                    )) AS distance
                ", [$driverLat, $driverLng, $driverLat])
                ->havingRaw('distance <= ?', [$radiusKm])
                ->get();

            $finder = app(\App\Services\NearbyDriversFinder::class);

            foreach ($watches as $watch) {
                $cacheKey = "nearby_drivers_broadcast_watch_{$watch->passenger_id}";
                if (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
                    continue;
                }
                \Illuminate\Support\Facades\Cache::put($cacheKey, true, 8);

                $result = $finder->find((float) $watch->pickup_latitude, (float) $watch->pickup_longitude, $vehicleTypeId);
                if (!$result) {
                    continue;
                }

                broadcast(new \App\Events\NearbyDriversPreview($watch->passenger_id, $result['points'], $result['nearest_eta_min']));
            }
        } catch (\Throwable $e) {
            Log::error('NearbyDriversPreview broadcast failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Recalculates and broadcasts ETA/remaining-distance/travelled-distance/
     * elapsed-time for an active ride, throttled to ~once per 20s per ride
     * (routing-provider calls are relatively expensive; the brief specifies
     * 20-30s as the recalculation cadence, with apps interpolating locally
     * between updates). Travelled distance for the to_dropoff phase is
     * computed server-side by summing haversine distances between accepted
     * GPS pings since the ride started -- never trusts a client-reported
     * distance.
     */
    private function broadcastProgress(Ride $ride, float $currentLat, float $currentLng): void
    {
        $cacheKey = "ride_progress_throttle_ride_{$ride->id}";
        if (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
            return;
        }
        \Illuminate\Support\Facades\Cache::put($cacheKey, true, 20);

        try {
            $phase = $ride->status === 'started' ? 'to_dropoff' : 'to_pickup';
            $targetLat = $phase === 'to_dropoff' ? $ride->dropoff_latitude : $ride->pickup_latitude;
            $targetLng = $phase === 'to_dropoff' ? $ride->dropoff_longitude : $ride->pickup_longitude;

            if ($targetLat === null || $targetLng === null) {
                return;
            }

            $routingService = app(\App\Services\RoutingService::class);
            $route = $routingService->route($currentLat, $currentLng, (float) $targetLat, (float) $targetLng);

            if (!$route) {
                $route = $routingService->fallbackEstimate($currentLat, $currentLng, (float) $targetLat, (float) $targetLng);
            }

            $travelledKm = 0.0;
            $elapsedMin = 0;

            if ($phase === 'to_dropoff' && $ride->started_at) {
                $elapsedMin = (int) $ride->started_at->diffInMinutes(now());

                $pings = RideLocationPing::where('ride_id', $ride->id)
                    ->where('created_at', '>=', $ride->started_at)
                    ->orderBy('id')
                    ->get(['latitude', 'longitude']);

                for ($i = 1; $i < $pings->count(); $i++) {
                    $travelledKm += $this->haversineMeters(
                        (float) $pings[$i - 1]->latitude,
                        (float) $pings[$i - 1]->longitude,
                        (float) $pings[$i]->latitude,
                        (float) $pings[$i]->longitude
                    ) / 1000;
                }
            }

            broadcast(new \App\Events\RideProgressUpdated(
                $ride,
                $phase,
                (int) $route['duration_min'],
                (float) $route['distance_km'],
                round($travelledKm, 2),
                $elapsedMin
            ));
        } catch (\Throwable $e) {
            Log::error('RideProgressUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Fetches and broadcasts the planned route polyline for one leg of the
     * ride (driver->pickup on accept, pickup->dropoff on start). A routing
     * failure is logged and swallowed -- the accept/start action itself must
     * never fail just because the map polyline couldn't be fetched.
     */
    private function broadcastRoute(Ride $ride, string $phase, string $reason, float $fromLat, float $fromLng, float $toLat, float $toLng): void
    {
        try {
            $route = app(\App\Services\RoutingService::class)->route($fromLat, $fromLng, $toLat, $toLng);

            if ($route) {
                broadcast(new \App\Events\RideRouteUpdated($ride, $phase, $route['polyline'], $reason));
            }
        } catch (\Throwable $e) {
            Log::error('RideRouteUpdated broadcast failed', ['ride_id' => $ride->id, 'phase' => $phase, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Great-circle distance in meters -- used to auto-detect arrival at
     * pickup from a continuous GPS ping, distinct from the SQL-side
     * haversine used for driver-matching queries elsewhere in this class.
     */
    private function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadiusMeters = 6371000;
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lonDelta / 2) ** 2;

        return $earthRadiusMeters * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * REST fallback for GET /api/rides/{id}/live -- used when the socket is
     * disconnected, and once on reconnect/app-resume to resync state. Mirrors
     * the shape of driver.location + RideStatusUpdated's payload so the app
     * can render the same UI from either source.
     */
    /**
     * Marks one "Add Stop" waypoint as arrived (driver taps it in sequence
     * while navigating the multi-stop route). Doesn't change the ride's own
     * status -- that still only moves through the normal
     * accepted/en_route/arrived/started/completed flow via
     * updateRideStatus(); this just tracks progress through the
     * intermediate stops along the way.
     */
    public function markStopArrived(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'stop_id' => 'required|exists:ride_stops,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $driver = $request->user();
            $ride = Ride::find($request->ride_id);

            if (!$ride || (int) $ride->driver_id !== (int) $driver->id) {
                return response()->json([
                    'message' => 'You are not assigned to this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            $stop = \App\Models\RideStop::where('id', $request->stop_id)
                ->where('ride_id', $ride->id)
                ->first();

            if (!$stop) {
                return response()->json(['message' => 'Stop not found on this ride.'], Response::HTTP_NOT_FOUND);
            }

            if (!$stop->arrived_at) {
                $stop->arrived_at = now();
                $stop->save();

                try {
                    broadcast(new \App\Events\RideStopArrived($stop));
                } catch (\Throwable $e) {
                    Log::error('RideStopArrived broadcast failed', ['stop_id' => $stop->id, 'error' => $e->getMessage()]);
                }
            }

            return response()->json(['message' => 'Stop marked as arrived.'], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Mark Stop Arrived failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function liveStatus(Request $request, $id)
    {
        try {
            $user = $request->user();
            $ride = Ride::with('stops')->find($id);

            if (!$ride) {
                return response()->json(['message' => 'Ride not found.'], Response::HTTP_NOT_FOUND);
            }

            $isPassenger = (int) $ride->passenger_id === (int) $user->id;
            $isDriver = (int) $ride->driver_id === (int) $user->id;

            if (!$isPassenger && !$isDriver) {
                return response()->json(['message' => 'Not authorized to view this ride.'], Response::HTTP_FORBIDDEN);
            }

            $lastPing = RideLocationPing::where('ride_id', $ride->id)
                ->orderByDesc('id')
                ->first();

            $driver = $ride->driver;
            $statusOut = $ride->status;

            // Food delivery: the customer only sees the rider once the food
            // is picked up (same rule as the order details screen).
            if ($isPassenger && $ride->ride_type === 'delivery') {
                $foodOrderStatus = \App\Models\RestaurantOrder::where('ride_id', $ride->id)->value('status');
                if ($foodOrderStatus !== null && !in_array($foodOrderStatus, \App\Services\FoodOrderFlowService::RIDER_VISIBLE_STATUSES, true)) {
                    $driver = null;
                    $lastPing = null;
                    $statusOut = in_array($foodOrderStatus, ['cancelled', 'rejected'], true) ? 'cancelled' : 'waiting_for_pickup';
                }
            }

            // Wait-time meter: live while the driver is waiting at pickup,
            // frozen (from wait_penalty) once the ride has started.
            if ($ride->status === 'arrived' && $ride->arrived_at) {
                $waitSeconds = $ride->arrived_at->diffInSeconds(now());
                $extraCharge = $ride->calculateWaitPenalty();
            } else {
                $waitSeconds = 0;
                $extraCharge = (float) $ride->wait_penalty;
            }

            return response()->json([
                'status' => $statusOut,
                'wait_seconds' => $waitSeconds,
                'wait_grace_seconds' => Ride::waitGraceMinutes() * 60,
                'extra_charge' => (float) $extraCharge,
                'driver_location' => $lastPing ? [
                    'lat' => (float) $lastPing->latitude,
                    'lng' => (float) $lastPing->longitude,
                    'heading' => $lastPing->heading !== null ? (float) $lastPing->heading : null,
                    'speed_kmh' => $lastPing->speed_kmh !== null ? (float) $lastPing->speed_kmh : null,
                    'ts' => $lastPing->created_at->timestamp,
                ] : ($driver ? [
                    'lat' => $driver->lat !== null ? (float) $driver->lat : null,
                    'lng' => $driver->lang !== null ? (float) $driver->lang : null,
                    'heading' => null,
                    'speed_kmh' => null,
                    'ts' => null,
                ] : null),
                'pickup' => [
                    'latitude' => $ride->pickup_latitude,
                    'longitude' => $ride->pickup_longitude,
                ],
                'dropoff' => [
                    'latitude' => $ride->dropoff_latitude,
                    'longitude' => $ride->dropoff_longitude,
                ],
                'stops' => $ride->stops->map(fn ($stop) => [
                    'sequence' => $stop->sequence,
                    'latitude' => $stop->latitude,
                    'longitude' => $stop->longitude,
                    'address' => $stop->address,
                    'arrived_at' => $stop->arrived_at?->toIso8601String(),
                ]),
                'distance_km' => $ride->distance_km,
                'duration_minutes' => $ride->duration_minutes,
                'total_fare' => $ride->total_fare !== null ? (float) $ride->total_fare : null,
                'driver' => $driver ? [
                    'id' => $driver->id,
                    'name' => $driver->name,
                ] : null,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Ride Live Status failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
