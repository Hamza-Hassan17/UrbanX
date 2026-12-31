<?php

namespace App\Http\Controllers\API\Frontend\Customer;

use App\Http\Controllers\Controller;
use App\Models\DriverReview;
use App\Models\DriverVehicle;
use App\Models\PromoCode;
use App\Models\RideExtraCharge;
use App\Models\Ride;
use App\Models\User;
use App\Models\RideOffer;
use App\Models\VehicleType;
use App\Services\FareBreakdownService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RideController extends Controller
{
    // public function calculateDistanceFare(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'vehicle_type_id' => 'nullable|exists:vehicle_types,id',
    //         'distance_km' => 'required|numeric|min:1',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'message' => 'Validation failed',
    //             'errors' => $validator->errors()
    //         ], Response::HTTP_BAD_REQUEST);
    //     }

    //     try {
    //         $distance = $request->distance_km;

    //         // Default prices if vehicle type not found
    //         $firstKmPrice = 150.00;
    //         $otherKmPrice = 45.00;

    //         if ($request->vehicle_type_id) {
    //             $vehicleType = VehicleType::find($request->vehicle_type_id);

    //             if ($vehicleType) {
    //                 $firstKmPrice = $vehicleType->first_km_price ?? $firstKmPrice;
    //                 $otherKmPrice = $vehicleType->other_km_price ?? $otherKmPrice;
    //             }
    //         }

    //         // Fare calculation
    //         $totalFare = $firstKmPrice;

    //         if ($distance > 1) {
    //             $totalFare += ($distance - 1) * $otherKmPrice;
    //         }

    //         return response()->json([
    //             'total_fare' => round($totalFare, 2),
    //         ], Response::HTTP_OK);

    //     } catch (\Throwable $th) {
    //         Log::error('API Calculate Ride Fare failed', ['error' => $th->getMessage()]);

    //         return response()->json([
    //             'message' => 'Something went wrong!'
    //         ], Response::HTTP_INTERNAL_SERVER_ERROR);
    //     }
    // }

    public function calculateDistanceFare(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'nullable|exists:vehicle_types,id',
            'distance_km' => 'required|numeric|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $distance = $request->distance_km;

            /* 🔥 Get current boost hour */
            $now = now('Asia/Karachi')->format('H:i');
            $busyHour = DB::table('boost_hours')
                ->where('service_type', 'ride')
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->first();

            $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
            $isBoost = $multiplier > 1;

            // Default prices
            $firstKmPrice = 150.00;
            $otherKmPrice = 45.00;

            if ($request->vehicle_type_id) {
                $vehicleType = VehicleType::find($request->vehicle_type_id);

                if ($vehicleType) {
                    $firstKmPrice = $vehicleType->first_km_price ?? $firstKmPrice;
                    $otherKmPrice = $vehicleType->other_km_price ?? $otherKmPrice;
                }
            }

            // Fare calculation
            $totalFare = $firstKmPrice;

            if ($distance > 1) {
                $totalFare += ($distance - 1) * $otherKmPrice;
            }

            $boostedFare = $totalFare * $multiplier;
            $customerFare = FareBreakdownService::taxiFare(round($boostedFare, 2));

            return response()->json([
                'total_fare'       => round($totalFare, 2),
                'is_boost'         => $isBoost,
                'boost_multiplier' => $multiplier,
                'boosted_fare'     => round($boostedFare, 2),
                'customer_total_fare' => $customerFare['total_payable_by_customer'],
                'customer_platform_fee' => $customerFare['customer_platform_fee'],
                'customer_sst' => $customerFare['customer_sst'],
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('API Calculate Ride Fare failed', ['error' => $th->getMessage()]);

            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function promoCodeApply(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'promo_code' => 'required|string|exists:promo_codes,code',
            'total_fare' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $promoCode = PromoCode::where('code', $request->promo_code)
                // Personal offers (user_id set) work only for that customer.
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', auth()->id()))
                ->where('is_active', 'active')
                ->where('valid_from', '<=', now())
                ->where('valid_until', '>=', now())
                ->first();

            if (!$promoCode) {
                return response()->json([
                    'message' => 'Invalid or expired promo code.'
                ], Response::HTTP_BAD_REQUEST);
            }
            // CHECK PER RIDE LIMIT
            $rideUsedCount = Ride::where('promo_code_id', $promoCode->id)->where('status', '!=', 'cancelled')->count();
            if ($rideUsedCount >= $promoCode->usage_limit) {
                return response()->json([
                    'message' => 'Promo code usage limit reached for this ride.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // CHECK PER USER LIMIT
            $userUsedCount = Ride::where('passenger_id', auth()->id())
                ->where('promo_code_id', $promoCode->id)
                ->where('status', '!=', 'cancelled')
                ->count();

            if ($userUsedCount >= $promoCode->usage_limit_per_user) {
                return response()->json([
                    'message' => 'Promo code usage limit reached for this user.'
                ], Response::HTTP_BAD_REQUEST);
            }

            $promoCodeData = [
                'id' => $promoCode->id,
                'name' => $promoCode->name,
                'code' => $promoCode->code,
                'discount_percentage' => $promoCode->discount_percentage,
            ];

            if ($promoCode->discount_percentage > 0) {
                $discountAmount = ($promoCode->discount_percentage / 100) * $request->total_fare;
                $promoCodeData['discount_amount'] = $discountAmount;
                $promoCodeData['total_fare'] = $request->total_fare - $discountAmount;
            } else {
                $promoCodeData['discount_amount'] = 0;
                $promoCodeData['total_fare'] = $request->total_fare;
            }

            return response()->json([
                'promo_code' => $promoCodeData,
                'message' => 'Promo code is valid.'
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Apply Promo Code failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // public function getVehicleTypes(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'distance_km' => 'required|numeric|min:1',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'message' => 'Validation failed',
    //             'errors' => $validator->errors()
    //         ], Response::HTTP_BAD_REQUEST);
    //     }

    //     try {
    //         $distance = $request->distance_km;

    //         $vehicleTypes = VehicleType::where('is_active', 'active')->get();

    //         $data = $vehicleTypes->map(function ($v) use ($distance) {

    //             // First km price
    //             $fare = $v->first_km_price ?? 0;

    //             // Remaining km calculation
    //             if ($distance > 1) {
    //                 $remainingKm = $distance - 1;
    //                 $fare += $remainingKm * ($v->other_km_price ?? 0);
    //             }

    //             return [
    //                 'id'   => $v->id,
    //                 'name' => $v->name,
    //                 'icon' => $v->icon ? url($v->icon) : null,
    //                 'fare' => round($fare, 2),
    //             ];
    //         });

    //         return response()->json([
    //             'vehicle_types' => $data,
    //         ], Response::HTTP_OK);

    //     } catch (\Throwable $th) {
    //         Log::error('API Get Vehicle Types failed', ['error' => $th->getMessage()]);

    //         return response()->json([
    //             'message' => 'Something went wrong!'
    //         ], Response::HTTP_INTERNAL_SERVER_ERROR);
    //     }
    // }

    public function getVehicleTypes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'distance_km' => 'required|numeric|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $distance = $request->distance_km;

            /* 🔥 Get current boost hour */
            $now = now('Asia/Karachi')->format('H:i');
            $busyHour = DB::table('boost_hours')
                ->where('service_type', 'ride')
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->first();

            $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
            $isBoost = $multiplier > 1;

            $vehicleTypes = VehicleType::where('is_active', 'active')->get();

            $data = $vehicleTypes->map(function ($v) use ($distance, $multiplier, $isBoost) {

                // Base fare
                $fare = $v->first_km_price ?? 0;

                if ($distance > 1) {
                    $remainingKm = $distance - 1;
                    $fare += $remainingKm * ($v->other_km_price ?? 0);
                }

                $boostedFare = $fare * $multiplier;

                return [
                    'id'               => $v->id,
                    'name'             => $v->name,
                    'icon'             => $v->icon ? url($v->icon) : null,
                    'fare'             => round($fare, 2),
                    'is_boost'         => $isBoost,
                    'boost_multiplier' => $multiplier,
                    'boosted_fare'     => round($boostedFare, 2),
                ];
            });

            return response()->json([
                'vehicle_types' => $data,
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('API Get Vehicle Types failed', ['error' => $th->getMessage()]);

            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Call when the "choose a trip" screen opens, before any ride is
     * requested -- registers where this passenger is browsing so idle
     * driver pings know to push them nearby.drivers previews on their own
     * rider.{id} channel. Also returns an immediate snapshot so the map
     * isn't empty until the next driver ping happens to trigger a push.
     */
    public function watchNearbyDrivers(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric',
            'pickup_longitude' => 'required|numeric',
            'vehicle_type_id' => 'nullable|exists:vehicle_types,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $passenger = $request->user();

            \App\Models\PreRideDriverWatch::updateOrCreate(
                ['passenger_id' => $passenger->id],
                [
                    'pickup_latitude' => $request->pickup_latitude,
                    'pickup_longitude' => $request->pickup_longitude,
                    'vehicle_type_id' => $request->vehicle_type_id,
                    'expires_at' => now()->addMinutes(5),
                ]
            );

            $snapshot = ['drivers' => [], 'nearest_eta_min' => null];

            if ($request->filled('vehicle_type_id')) {
                $result = app(\App\Services\NearbyDriversFinder::class)->find(
                    (float) $request->pickup_latitude,
                    (float) $request->pickup_longitude,
                    (int) $request->vehicle_type_id
                );

                if ($result) {
                    $snapshot = ['drivers' => $result['points'], 'nearest_eta_min' => $result['nearest_eta_min']];
                }
            }

            return response()->json($snapshot, Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Watch Nearby Drivers failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Call when leaving the "choose a trip" screen without requesting a
     * ride (back button, app backgrounded) -- stops idle pings from
     * pushing further previews. Not strictly required (the watch expires
     * on its own after 5 minutes) but keeps things tidy.
     */
    public function unwatchNearbyDrivers(Request $request)
    {
        try {
            \App\Models\PreRideDriverWatch::where('passenger_id', $request->user()->id)->delete();

            return response()->json(['message' => 'Stopped watching.'], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Unwatch Nearby Drivers failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Taxi fare for a ride request, calculated on the server:
     * first-km price + (km - 1) x per-km price of the vehicle type, x the
     * boost multiplier active right now (same as get-vehicle-types), minus a
     * valid percentage promo. Distance is the app's distance_km; if missing,
     * the straight line between pickup and dropoff.
     */
    private function serverRideFare(Request $request): array
    {
        $vehicleType = VehicleType::find($request->vehicle_type_id);

        $distance = is_numeric($request->distance_km) ? (float) $request->distance_km : null;
        if ($distance === null && $request->filled('dropoff_latitude') && $request->filled('dropoff_longitude')) {
            $distance = round($this->haversineDistanceKm(
                $request->pickup_latitude, $request->pickup_longitude,
                $request->dropoff_latitude, $request->dropoff_longitude
            ), 2);
        }
        $distance = max(0, (float) ($distance ?? 0));

        $fare = (float) ($vehicleType->first_km_price ?? 0);
        if ($distance > 1) {
            $fare += ($distance - 1) * (float) ($vehicleType->other_km_price ?? 0);
        }

        $now = now('Asia/Karachi')->format('H:i');
        $busyHour = DB::table('boost_hours')->where('service_type', 'ride')->where('start', '<=', $now)->where('end', '>=', $now)->first();
        $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
        $subtotal = round($fare * $multiplier, 2);

        // Promo: only applied if still valid and within its limits, same
        // checks as apply-promo-code; an invalid one is dropped, not an error.
        $discount = 0.0;
        $promoCodeId = null;
        if ($request->filled('promo_code_id')) {
            $promo = PromoCode::where('id', $request->promo_code_id)
                ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $request->user()->id))
                ->where('is_active', 'active')
                ->where('valid_from', '<=', now())
                ->where('valid_until', '>=', now())
                ->first();
            if ($promo
                && Ride::where('promo_code_id', $promo->id)->where('status', '!=', 'cancelled')->count() < $promo->usage_limit
                && Ride::where('passenger_id', $request->user()->id)->where('promo_code_id', $promo->id)->where('status', '!=', 'cancelled')->count() < $promo->usage_limit_per_user
            ) {
                $promoCodeId = $promo->id;
                $discount = $promo->discount_percentage > 0 ? round($subtotal * $promo->discount_percentage / 100, 2) : 0.0;
            }
        }

        return [
            'distance_km' => $distance,
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'total_fare' => round(max(0, $subtotal - $discount), 2),
            'boost_multiplier' => $multiplier,
            'promo_code_id' => $promoCodeId,
        ];
    }

    public function requestRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'promo_code_id' => 'nullable|exists:promo_codes,id',
            'pickup_latitude' => 'required|string',
            'pickup_longitude' => 'required|string',
            'dropoff_latitude' => 'nullable|string',
            'dropoff_longitude' => 'nullable|string',
            'distance_km' => 'nullable|string',
            'duration_minutes' => 'nullable|string',
            'scheduled_pickup_at' => 'nullable|date|after:now',
            'subtotal' => 'nullable|string',
            'discount_amount' => 'nullable|string',
            'total_fare' => 'nullable|string',
            // "Add Stop" -- intermediate waypoints between pickup and the
            // final dropoff above, in visit order. Taxi only, booking-time
            // only (fixed price means the whole route must be known before
            // the ride is requested, not changed mid-ride).
            'stops' => 'nullable|array|max:3',
            'stops.*.latitude' => 'required_with:stops|string',
            'stops.*.longitude' => 'required_with:stops|string',
            'stops.*.address' => 'nullable|string',
            // Batch 2 Part 5 -- optional (not required) so existing app
            // builds that never sent it keep working; defaults to 'cash'
            // below since that's the only method this app has ever
            // actually settled a taxi fare through (no gateway wired up
            // for taxi rides, same as parcels before Batch 1 Part 8
            // restricted those to cod-only). Needed to know whether the
            // driver owes commission+SST out of pocket (Part 5) when the
            // ride completes.
            'payment_method' => 'nullable|in:cash,card',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            // The fare is calculated here, never taken from the app: same
            // formula and boost as get-vehicle-types / calculate-distance-fare.
            // subtotal/discount_amount/total_fare from the app are ignored
            // (still accepted so older builds keep working).
            $quote = $this->serverRideFare($request);

            if ($request->filled('total_fare') && abs((float) $request->total_fare - $quote['total_fare']) > 1) {
                Log::warning('request-ride: app fare differs from server fare', [
                    'passenger_id' => $user->id,
                    'vehicle_type_id' => $request->vehicle_type_id,
                    'distance_km' => $quote['distance_km'],
                    'app_subtotal' => $request->subtotal,
                    'app_total_fare' => $request->total_fare,
                    'server_subtotal' => $quote['subtotal'],
                    'server_total_fare' => $quote['total_fare'],
                    'boost_multiplier' => $quote['boost_multiplier'],
                ]);
            }

            $ride = new Ride();
            $ride->passenger_id = $user->id;
            $ride->vehicle_type_id = $request->vehicle_type_id;
            $ride->promo_code_id = $quote['promo_code_id'];
            $ride->pickup_latitude = $request->pickup_latitude;
            $ride->pickup_longitude = $request->pickup_longitude;
            $ride->dropoff_latitude = $request->dropoff_latitude;
            $ride->dropoff_longitude = $request->dropoff_longitude;
            $ride->distance_km = $quote['distance_km'];
            $ride->duration_minutes = $request->duration_minutes;
            $ride->subtotal = $quote['subtotal'];
            $ride->discount_amount = $quote['discount_amount'];
            $ride->total_fare = $quote['total_fare'];
            $ride->requested_at = now();
            $ride->scheduled_pickup_at = $request->filled('scheduled_pickup_at') ? \Carbon\Carbon::parse($request->scheduled_pickup_at)->utc() : null;
            $ride->status = 'requested';
            $ride->ride_type = 'ride';
            $ride->fare_breakdown = FareBreakdownService::taxiFare((float) $ride->total_fare);
            $ride->payment_method = $request->payment_method ?? 'cash';
            $ride->save();

            foreach ($request->input('stops', []) as $index => $stop) {
                \App\Models\RideStop::create([
                    'ride_id' => $ride->id,
                    'sequence' => $index + 1,
                    'latitude' => $stop['latitude'],
                    'longitude' => $stop['longitude'],
                    'address' => $stop['address'] ?? null,
                ]);
            }

            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            $this->notifyNearbyDrivers($ride);

            return response()->json([
                'ride_id' => $ride->id,
                'message' => 'Ride requested successfully!',
                // The fare that will actually be charged -- show this.
                'distance_km' => $quote['distance_km'],
                'subtotal' => $quote['subtotal'],
                'discount_amount' => $quote['discount_amount'],
                'total_fare' => $quote['total_fare'],
                'customer_total_fare' => $ride->customer_total_fare,
                'customer_platform_fee' => $ride->customer_platform_fee,
                'customer_sst' => $ride->customer_sst,
                'is_boost' => $quote['boost_multiplier'] > 1,
                'boost_multiplier' => $quote['boost_multiplier'],
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Store Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Review follow-up -- lets the checkout screen show the delivery fee
     * before the customer commits to booking (bookParcel() itself only
     * returns the fee after creating the ride). Same server-side distance
     * calculation and pricing as bookParcel() -- this endpoint creates
     * nothing, it only previews the number bookParcel() would charge for
     * the same two points right now.
     */
    public function quoteParcelFee(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric',
            'pickup_longitude' => 'required|numeric',
            'dropoff_latitude' => 'required|numeric',
            'dropoff_longitude' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $parcelSettings = FareBreakdownService::parcelDeliveryFeeSettings();

            $distanceActualKm = $this->haversineDistanceKm(
                $request->pickup_latitude,
                $request->pickup_longitude,
                $request->dropoff_latitude,
                $request->dropoff_longitude
            );
            $distanceChargedKm = FareBreakdownService::roundUpToKm($distanceActualKm);


            $deliveryFee = $parcelSettings['first_km_fee'];
            if ($distanceChargedKm > 1) {
                $deliveryFee += ($distanceChargedKm - 1) * $parcelSettings['per_km_fee'];
            }

            return response()->json([
                'distance_actual_km' => round($distanceActualKm, 2),
                'distance_charged_km' => $distanceChargedKm,
                'delivery_fee' => round($deliveryFee, 2),
                'max_distance_km' => $parcelSettings['max_distance_km'],
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('Quote Parcel Fee Failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 1 Part 5 -- parcel booking. A parcel is a ride_type='delivery'
     * row with no matching restaurant_orders row (the distinction the rest
     * of the app already uses to tell parcels from food-delivery jobs --
     * see Dashboard\DeliveryController). Unlike requestRide()/placeOrder(),
     * which both trust a client-supplied fare, this is a brand new
     * endpoint with no existing contract to preserve, so the delivery fee
     * is computed server-side from Pricing & Fees -- never client-supplied.
     * Goods COD (collecting the parcel's own value for the sender) is
     * explicitly out of scope per the brief; payment_method/payment_status
     * here only ever cover the delivery fee itself.
     */
    public function bookParcel(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_latitude' => 'required|numeric',
            'pickup_longitude' => 'required|numeric',
            'dropoff_latitude' => 'required|numeric',
            'dropoff_longitude' => 'required|numeric',
            // Security follow-up -- kept accepted (not removed) for
            // backward compatibility with app builds that still send a
            // client-estimated distance for display, but never trusted for
            // pricing or the distance limit below; see $distanceActualKm.
            'distance_km' => 'nullable|numeric|min:0',
            'duration_minutes' => 'nullable|integer|min:0',
            'sender_name' => 'required|string|max:255',
            'sender_phone' => 'required|string|max:30',
            'receiver_name' => 'required|string|max:255',
            'receiver_phone' => 'required|string|max:30',
            'package_type' => 'required|string|max:255',
            'package_size' => 'required|in:small,medium,large',
            'parcel_notes' => 'nullable|string|max:500',
            'delivery_fee_paid_by' => 'required|in:sender,receiver',
            // Security follow-up -- only 'cod' actually works end to end
            // today (confirm-cash-collected, the rider cash ledger). The
            // other values validated before but had no real payment
            // handling behind them.
            'payment_method' => 'required|in:cod,card,cash,jazzcash,easypaisa',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($request->payment_method !== 'cod') {
            return response()->json([
                'message' => 'Only cash on delivery (cod) is supported for parcels right now.'
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $parcelSettings = FareBreakdownService::parcelDeliveryFeeSettings();
            // Security follow-up -- distance is always computed server-side
            // from the pickup/dropoff coordinates (same haversine formula
            // Restaurant\CustomerController uses for the food delivery
            // limit), never trusted from the client's distance_km. A
            // client-sent distance could otherwise undercharge the
            // delivery fee or sneak a booking past the distance limit.
            $distanceActualKm = $this->haversineDistanceKm(
                $request->pickup_latitude,
                $request->pickup_longitude,
                $request->dropoff_latitude,
                $request->dropoff_longitude
            );
            $distanceChargedKm = FareBreakdownService::roundUpToKm($distanceActualKm);


            $deliveryFee = $parcelSettings['first_km_fee'];
            if ($distanceChargedKm > 1) {
                $deliveryFee += ($distanceChargedKm - 1) * $parcelSettings['per_km_fee'];
            }
            $deliveryFee = round($deliveryFee, 2);

            // Parcels go to taxi drivers of the admin-chosen "Parcel vehicle
            // type" (ride_type 'parcel'). Until one is chosen, the old
            // behaviour stays: delivery riders, ride_type 'delivery'.
            $parcelVehicleTypeId = \App\Services\DispatchSettingsService::parcelVehicleTypeId();
            $vehicleType = $parcelVehicleTypeId
                ? VehicleType::find($parcelVehicleTypeId)
                : VehicleType::where('is_delivery', '1')->first();
            if (!$vehicleType) {
                return response()->json([
                    'message' => 'No delivery vehicle type is configured.'
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $user = $request->user();

            $ride = new Ride();
            $ride->passenger_id = $user->id;
            $ride->vehicle_type_id = $vehicleType->id;
            $ride->pickup_latitude = $request->pickup_latitude;
            $ride->pickup_longitude = $request->pickup_longitude;
            $ride->dropoff_latitude = $request->dropoff_latitude;
            $ride->dropoff_longitude = $request->dropoff_longitude;
            $ride->distance_km = $distanceActualKm;
            $ride->distance_charged_km = $distanceChargedKm;
            $ride->duration_minutes = $request->duration_minutes;
            $ride->subtotal = $deliveryFee;
            $ride->total_fare = $deliveryFee;
            $ride->requested_at = now();
            $ride->status = 'requested';
            $ride->ride_type = $parcelVehicleTypeId ? 'parcel' : 'delivery';
            $ride->sender_name = $request->sender_name;
            $ride->sender_phone = $request->sender_phone;
            $ride->receiver_name = $request->receiver_name;
            $ride->receiver_phone = $request->receiver_phone;
            $ride->package_type = $request->package_type;
            $ride->package_size = $request->package_size;
            $ride->parcel_notes = $request->parcel_notes;
            $ride->delivery_fee_paid_by = $request->delivery_fee_paid_by;
            $ride->payment_method = $request->payment_method;
            $ride->payment_status = $request->payment_method === 'cod' ? 'unpaid' : 'paid';
            // Batch 1 Part 7 -- 4-digit proof-of-delivery code, shown to the
            // sender (who shares it with the receiver), required from the
            // rider to mark delivered.
            $ride->delivery_code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            $ride->created_by = $user->id;
            $ride->save();

            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            $this->notifyNearbyDrivers($ride);

            return response()->json([
                'ride_id' => $ride->id,
                'delivery_fee' => $deliveryFee,
                'distance_actual_km' => $distanceActualKm,
                'distance_charged_km' => $distanceChargedKm,
                'delivery_code' => $ride->delivery_code,
                'ride_type' => $ride->ride_type,
                'message' => 'Parcel booked successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Book Parcel failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Push-based complement to Driver\RideController::getLatestRides() --
     * broadcasts to every driver of the matching vehicle type within 5km of
     * pickup, same distance formula and vehicle-type filter the poll already
     * uses. This does not replace that endpoint: the driver app must keep
     * polling as a fallback in case a push is dropped (app backgrounded,
     * socket reconnecting, etc). A failure here must never fail the ride
     * request itself, since polling still works without it.
     */
    /**
     * Security follow-up on bookParcel() -- same formula as
     * Restaurant\CustomerController::haversineDistanceKm(), kept as its own
     * copy here rather than extracted to a shared service, matching this
     * codebase's existing pattern of a private per-controller copy
     * (Driver\RideController has its own too, in meters).
     */
    private function haversineDistanceKm($lat1, $lng1, $lat2, $lng2): float
    {
        $earthRadiusKm = 6371;
        $lat1 = deg2rad((float) $lat1);
        $lng1 = deg2rad((float) $lng1);
        $lat2 = deg2rad((float) $lat2);
        $lng2 = deg2rad((float) $lng2);

        return $earthRadiusKm * acos(min(1, max(-1,
            cos($lat1) * cos($lat2) * cos($lng2 - $lng1) + sin($lat1) * sin($lat2)
        )));
    }

    private function notifyNearbyDrivers(Ride $ride): void
    {
        try {
            $radiusKm = 5;

            // Verification gate disabled 2026-09-19 to isolate why rides
            // weren't reaching the driver app during mobile testing -- see
            // DispatchSettingsService::driverVerificationEnabled(), the
            // single switch for every verification gate in the app
            // (re-enabling this one re-enables all of them together).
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
                // Batch 3 Part 4 -- no new-job push to offline drivers.
                ->where(fn ($q) => $q->whereNull('users.online_status')->orWhere('users.online_status', 'online'))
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
                broadcast(new \App\Events\NewRideRequested($ride, (int) $driverId));
            }
        } catch (\Throwable $e) {
            Log::error('NewRideRequested broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
        }
    }

    private function dismissOfferForNearbyDrivers(Ride $ride, array $knownDriverIds): void
    {
        try {
            $radiusKm = 5;

            $driverIds = DriverVehicle::where('vehicle_type_id', $ride->vehicle_type_id)
                ->join('users', 'users.id', '=', 'driver_vehicles.driver_id')
                ->whereNotNull('users.lat')
                ->whereNotNull('users.lang')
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

        } catch (\Throwable $e) {
            Log::error('RideNoLongerAvailable (cancel) broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            $driverIds = collect();
        }

        foreach ($driverIds->merge($knownDriverIds)->map(fn ($id) => (int) $id)->filter()->unique() as $driverId) {
            try {
                broadcast(new \App\Events\RideNoLongerAvailable($ride->id, $driverId));
            } catch (\Throwable $e) {
                Log::error('Ride cancellation notification failed', ['ride_id' => $ride->id, 'driver_id' => $driverId, 'error' => $e->getMessage()]);
            }
        }
    }

    public function rideOffers(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'nullable|exists:rides,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $rideOffers = RideOffer::where('ride_id', $request->ride_id)
                ->with([
                    'driver' => function ($q) {
                        $q->withAvg('driverReviews', 'rating');
                    }
                ])
                ->where('status', 'pending')
                ->orderBy('offered_at', 'desc')
                ->get();

            return response()->json([
                'ride_offers' => $rideOffers,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Ride Offers failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // public function acceptRideOffer(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'ride_offer_id' => 'required|exists:ride_offers,id',
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json([
    //             'message' => 'Validation failed',
    //             'errors' => $validator->errors()
    //         ], Response::HTTP_BAD_REQUEST);
    //     }

    //     try {
    //         $user = $request->user();

    //         $rideOffer = RideOffer::find($request->ride_offer_id);

    //         if ($rideOffer->status !== 'pending') {
    //             return response()->json([
    //                 'message' => 'This ride offer is no longer available.'
    //             ], Response::HTTP_BAD_REQUEST);
    //         }

    //         // Update ride offer status to accepted
    //         $rideOffer->status = 'accepted';
    //         $rideOffer->accepted_at = now();
    //         $rideOffer->save();

    //         // Update the associated ride
    //         $ride = Ride::find($rideOffer->ride_id);
    //         $ride->driver_id = $rideOffer->driver_id;
    //         $ride->total_fare = $rideOffer->proposed_price;
    //         $ride->status = 'accepted';
    //         $ride->accepted_at = now();
    //         $ride->save();

    //         $this->firebase
    //             ->getReference('ride_requests/vehicle_type_'.$ride->vehicle_type_id.'/ride_'.$ride->id.'/status')
    //             ->set('accepted');

    //         $this->firebase
    //         ->getReference(
    //             "ride_offers/ride_{$ride->id}/offer_{$rideOffer->id}"
    //         )
    //         ->update([
    //             'status' => 'accepted',
    //             'ride_id' => $ride->id,
    //             'driver_id' => $rideOffer->driver_id,
    //         ]);

    //         $driver = $rideOffer->driver;
    //         app('notificationService')->notifyUsers(
    //             [$driver],
    //             'Ride Offer Accepted',
    //             'Your ride offer has been accepted by the passenger.',
    //             'ride_offers',
    //             $rideOffer->id,
    //             'ride_offer_details'
    //         );

    //         return response()->json([
    //             'message' => 'Ride offer accepted successfully!',
    //         ], Response::HTTP_OK);
    //     } catch (\Throwable $th) {
    //         Log::error('API Accept Ride Offer failed', ['error' => $th->getMessage()]);
    //         return response()->json([
    //             'message' => 'Something went wrong!'
    //         ], Response::HTTP_INTERNAL_SERVER_ERROR);
    //     }
    // }

    public function acceptRideOffer(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_offer_id' => 'required|exists:ride_offers,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'errors' => $validator->errors()
            ], 400);
        }

        DB::beginTransaction();

        try {
            $rideId = RideOffer::whereKey($request->ride_offer_id)->value('ride_id');
            $ride = Ride::whereKey($rideId)->lockForUpdate()->first();
            $rideOffer = RideOffer::whereKey($request->ride_offer_id)->lockForUpdate()->first();

            if (!$ride || (int) $ride->passenger_id !== (int) $request->user()->id) {
                DB::rollBack();
                return response()->json(['message' => 'You are not authorized to accept this offer.'], 403);
            }
            if (!$rideOffer || $rideOffer->status !== 'pending') {
                DB::rollBack();
                return response()->json([
                    'message' => 'Offer already processed'
                ], 400);
            }

            if ($ride->status !== 'requested') {
                DB::rollBack();
                return response()->json([
                    'message' => 'Ride already accepted'
                ], 400);
            }

            $rideOffer->update([
                'status' => 'accepted',
                'accepted_at' => now(),
            ]);

            $ride->update([
                'driver_id' => $rideOffer->driver_id,
                'total_fare' => $rideOffer->proposed_price,
                'status' => 'accepted',
                'accepted_at' => now(),
            ]);

            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            try {
                broadcast(new \App\Events\RideOfferStatusUpdated($rideOffer));
            } catch (\Throwable $e) {
                Log::error('RideOfferStatusUpdated broadcast failed', ['offer_id' => $rideOffer->id, 'error' => $e->getMessage()]);
            }

            // Reject every other pending offer on this ride -- the old
            // Firebase code just `.remove()`'d their nodes with nothing to
            // tell the losing driver why. Reusing the existing 'rejected'
            // status rather than adding a new enum value for "superseded".
            $siblingOffers = RideOffer::where('ride_id', $ride->id)
                ->where('id', '!=', $rideOffer->id)
                ->where('status', 'pending')
                ->get();

            foreach ($siblingOffers as $siblingOffer) {
                $siblingOffer->status = 'rejected';
                $siblingOffer->save();

                try {
                    broadcast(new \App\Events\RideOfferStatusUpdated($siblingOffer));
                } catch (\Throwable $e) {
                    Log::error('RideOfferStatusUpdated broadcast failed', ['offer_id' => $siblingOffer->id, 'error' => $e->getMessage()]);
                }
            }

            DB::commit();

            return response()->json([
                'message' => 'Ride offer accepted successfully'
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Accept Ride Offer Failed', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    public function rejectRideOffer(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_offer_id' => 'required|exists:ride_offers,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $rideOffer = RideOffer::find($request->ride_offer_id);

            if ($rideOffer->status !== 'pending') {
                return response()->json([
                    'message' => 'This ride offer cannot be cancelled.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Update ride offer status to cancelled
            $rideOffer->status = 'rejected';
            $rideOffer->save();

            try {
                broadcast(new \App\Events\RideOfferStatusUpdated($rideOffer));
            } catch (\Throwable $e) {
                Log::error('RideOfferStatusUpdated broadcast failed', ['offer_id' => $rideOffer->id, 'error' => $e->getMessage()]);
            }

            $driver = $rideOffer->driver;
            app('notificationService')->notifyUsers(
                [$driver],
                'Ride Offer Rejected',
                'Your ride offer has been rejected by the passenger.',
                'ride_offers',
                $rideOffer->id,
                'ride_offer_details'
            );

            return response()->json([
                'message' => 'Ride offer rejected successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Reject Ride Offer failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function expireRideOffer(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_offer_id' => 'required|exists:ride_offers,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            $rideOffer = RideOffer::find($request->ride_offer_id);

            if ($rideOffer->status !== 'pending') {
                return response()->json([
                    'message' => 'This ride offer cannot be expired.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Update ride offer status to expired
            $rideOffer->status = 'expired';
            $rideOffer->save();

            try {
                broadcast(new \App\Events\RideOfferStatusUpdated($rideOffer));
            } catch (\Throwable $e) {
                Log::error('RideOfferStatusUpdated broadcast failed', ['offer_id' => $rideOffer->id, 'error' => $e->getMessage()]);
            }

            $driver = $rideOffer->driver;
            app('notificationService')->notifyUsers(
                [$driver],
                'Ride Offer Expired',
                'Your ride offer has expired.',
                'ride_offers',
                $rideOffer->id,
                'ride_offer_details'
            );

            return response()->json([
                'message' => 'Ride offer expired successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Expire Ride Offer failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 3 Part 6 -- customer retries a ride/parcel that ended in
     * no_driver_found (only possible while "No-driver handling" is On).
     */
    public function retryDispatch(Request $request)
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

        try {
            $ride = Ride::find($request->ride_id);

            if ((int) $ride->passenger_id !== (int) $request->user()->id) {
                return response()->json([
                    'message' => 'You are not authorized to retry this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            if ($ride->status !== 'no_driver_found') {
                return response()->json([
                    'message' => 'This ride is not waiting for a retry.'
                ], Response::HTTP_BAD_REQUEST);
            }

            $offered = \App\Services\NoDriverFoundService::retry($ride);

            return response()->json([
                'message' => 'Looking for a driver again.',
                'ride_id' => $ride->id,
                'status' => $ride->fresh()->status,
                'offered_to_driver' => $offered,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Retry Dispatch failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function cancelRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'cancel_reason' => 'nullable|string',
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
            $user = $request->user();

            $ride = Ride::whereKey($request->ride_id)->lockForUpdate()->firstOrFail();

            // Batch 3 -- this check was commented out, letting any user cancel
            // any ride. Re-enabled with an int comparison (the strict !== on
            // mixed int/string IDs is the likely reason it was disabled).
            if ((int) $ride->passenger_id !== (int) $user->id) {
                return response()->json([
                    'message' => 'You are not authorized to cancel this ride.'
                ], Response::HTTP_FORBIDDEN);
            }

            if (in_array($ride->status, ['completed', 'cancelled'])) {
                return response()->json([
                    'message' => 'This ride cannot be cancelled.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Update ride status to cancelled
            $ride->status = 'cancelled';
            $ride->cancelled_at = now();
            $ride->cancel_reason = $request->cancel_reason;
            $ride->status_updated_by = $user->id;
            $ride->status_updated_by_role = 'passenger';
            $ride->save();

            $offerDrivers = $ride->rideOffers()->whereIn('status', ['pending', 'accepted'])->pluck('driver_id')->all();
            $ride->rideOffers()->where('status', 'pending')->update(['status' => 'rejected']);
            DB::commit();

            $this->dismissOfferForNearbyDrivers($ride, array_merge($offerDrivers, [$ride->driver_id]));

            try {
                broadcast(new \App\Events\RideStatusUpdated($ride));
            } catch (\Throwable $e) {
                Log::error('RideStatusUpdated broadcast failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
            }

            // Notify the driver if assigned
            if ($ride->driver_id) {
                $driver = $ride->driver;
                if ($driver) {
                    try {
                        app('notificationService')->notifyUsers(
                            [$driver],
                            'Ride Cancelled',
                            'The passenger has cancelled the ride.',
                            'rides',
                            $ride->id,
                            'ride_details'
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Ride cancellation push failed', ['ride_id' => $ride->id, 'error' => $e->getMessage()]);
                    }
                }
            }

            return response()->json([
                'message' => 'Ride cancelled successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Cancel Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }
        }
    }

    public function postReview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'driver_id' => 'required|exists:users,id',
            'rating' => 'required|integer|min:1|max:5',
            'comments' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $user = $request->user();

            // Only someone who actually rode with (or got a delivery from) this driver.
            $hadTrip = Ride::where('passenger_id', $user->id)
                ->where('driver_id', $request->driver_id)
                ->where('status', 'completed')
                ->exists();
            if (!$hadTrip) {
                return response()->json([
                    'message' => 'You can rate a driver after a completed trip with them.'
                ], Response::HTTP_FORBIDDEN);
            }

            $review = new DriverReview();
            $review->driver_id = $request->driver_id;
            $review->review_by = $user->id;
            $review->rating = $request->rating;
            $review->comments = $request->comments;
            $review->save();

            return response()->json([
                'message' => 'Review posted successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Post Review failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getRideHistory(Request $request)
    {
        try {
            $user = $request->user();

            $rideHistory = Ride::where('passenger_id', $user->id)
                ->with('driver')
                ->orderBy('requested_at', 'desc')
                ->get();

            // A food order's delivery job is a ride row too. Tell the app
            // what each row is, so an "en_route" food delivery is never taken
            // for a taxi ride in progress (and opened in the taxi screen).
            $foodOrders = \App\Models\RestaurantOrder::whereIn('ride_id', $rideHistory->pluck('id'))->pluck('id', 'ride_id');

            $complainedRideIds = \App\Models\Complain::rideIdsWithComplaint($user->id, $rideHistory->pluck('id')->all());
            $rideHistory->each(function ($ride) use ($complainedRideIds, $foodOrders) {
                $ride->setAttribute('has_complaint', in_array($ride->id, $complainedRideIds));
                $ride->setAttribute('service', $foodOrders->has($ride->id) ? 'food' : ($ride->ride_type === 'ride' ? 'taxi_ride' : 'parcel'));
                $ride->setAttribute('restaurant_order_id', $foodOrders->get($ride->id));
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

    public function extraChargeRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'charge_type' => 'required|string|max:255',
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

            $rideExtraCharge = new RideExtraCharge();
            $rideExtraCharge->ride_id = $ride->id;
            $rideExtraCharge->charge_type = $request->charge_type;
            $rideExtraCharge->amount = $request->amount;
            $rideExtraCharge->save();

            $ride->extra_charges += $request->amount;
            $ride->total_fare += $request->amount;
            $ride->save();

            return response()->json([
                'message' => 'Extra charge added successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Extra Charge failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
