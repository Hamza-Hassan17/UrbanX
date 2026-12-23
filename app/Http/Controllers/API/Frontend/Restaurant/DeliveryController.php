<?php

namespace App\Http\Controllers\API\Frontend\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\DriverVehicle;
use App\Models\Restaurant;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\RideDriverLog;
use App\Models\RideOffer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class DeliveryController extends Controller
{
    public function getHomeData(Request $request)
    {
        try {
            $user = $request->user();

            // Earnings are the rider's NET pay (delivery fee minus platform
            // share and SST, plus tips), the same figures as the Earnings
            // screen -- not the gross delivery fee.
            $history = \App\Services\RiderDeliveryHistoryService::class;
            $rides = $history::query($user)->orderByDesc('id')->get();
            $rows = $history::rows($rides);
            $done = $rows->where('status', 'delivered');

            $today = now()->startOfDay();
            $startOfWeek = now()->startOfWeek(); // Monday
            $inRange = fn ($row, $from) => $row['completed_at'] && \Illuminate\Support\Carbon::parse($row['completed_at'])->gte($from);
            $todayRows = $done->filter(fn ($r) => $inRange($r, $today));
            $weekRows = $done->filter(fn ($r) => $inRange($r, $startOfWeek));

            return response()->json([
                'message' => 'Delivery Rider Home Stats',

                'stats' => [
                    'total_earning' => round($done->sum(fn ($r) => $r['earning']['earned']), 2),
                    'total_deliveries' => $done->count(),
                    'in_progress' => $rows->where('status', 'in_progress')->count(),
                    'today_earning' => round($todayRows->sum(fn ($r) => $r['earning']['earned']), 2),
                    'today_deliveries' => $todayRows->count(),
                    'this_week_earning' => round($weekRows->sum(fn ($r) => $r['earning']['earned']), 2),
                    'this_week_deliveries' => $weekRows->count(),
                ],

                // Latest 5 deliveries for "Recent activity"; open one with
                // GET /restaurant/delivery/my-deliveries/{ride_id}.
                'recent_activity' => $rows->take(5)->values(),

            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('API Restaurant Delivery Home failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getLatestRides(Request $request)
    {
        try {
            $driver = $request->user();

            // The delivery this rider is on right now (accepted in the app or
            // assigned by an admin), so the app can always show it.
            $activeList = $this->activeDeliveriesFor($driver);
            $active = $activeList[0] ?? null;

            // Batch 3 Part 4 -- offline riders see no jobs. NULL (never used
            // the toggle) still counts as online.
            if ($driver->isOffline()) {
                return response()->json(['rides' => [], 'online_status' => 'offline', 'active_delivery' => $active, 'active_deliveries' => $activeList], 200);
            }

            if ($driver->lat === null || $driver->lang === null) {
                return response()->json([
                    'rides' => [],
                    'location_missing' => true,
                    'message' => 'Location needed: send latitude and longitude to the delivery location endpoint.',
                    'active_delivery' => $active,
                    'active_deliveries' => $activeList,
                ], 200);
            }

            // -------------------------
            // Driver vehicle type
            // -------------------------
            $driverVehicleType = DriverVehicle::join('vehicle_types', 'driver_vehicles.vehicle_type_id', '=', 'vehicle_types.id')
                ->where('driver_vehicles.driver_id', $driver->id)
                ->where('vehicle_types.is_delivery', '1')
                ->value('driver_vehicles.vehicle_type_id');

            Log::info('Driver Vehicle Type', ['driver_id' => $driver->id, 'vehicle_type_id' => $driverVehicleType]);

            if (!$driverVehicleType) {
                Log::warning("Driver does not have a valid delivery vehicle type", ['driver_id' => $driver->id]);
                return response()->json(['rides' => [], 'active_delivery' => $active, 'active_deliveries' => $activeList], 200);
            }

            // -------------------------
            // One job at a time, nearest rider first, with a time limit and
            // repeat rounds -- see FoodDispatchService.
            // -------------------------
            $ride = \App\Services\FoodDispatchService::currentOfferFor($driver, (int) $driverVehicleType);
            $rides = collect($ride ? [$ride] : []);
            if ($ride) {
                $ride->distance = round($this->kmTo($driver, $ride), 2);
                $ride->offer_timeout_seconds = \App\Services\FoodDispatchService::timeoutSeconds();
                $ride->offer_seconds_remaining = max(0, $ride->offer_expires_at->getTimestamp() - now()->getTimestamp());
                Log::info('Ride Sent to Driver', ['driver_id' => $driver->id, 'ride_id' => $ride->id, 'round' => $ride->offer_round]);
                // A second order from the same restaurant, on top of what he has.
                $ride->is_batch = !empty($activeList);
                $ride->batch_with = collect($activeList)->pluck('order_number')->values();
            }

            // -------------------------
            // No boost hours for food delivery: neither the customer's fee nor
            // the rider's pay uses a boost, so the job shows the real fare.
            // Fields kept for app compatibility. (Taxi rides still boost.)
            // -------------------------
            $rides->transform(function ($ride) {
                $ride->boost_multiplier = 1.0;
                $ride->is_boost = false;
                $ride->final_fare = $ride->total_fare;
                return $ride;
            });

            return response()->json([
                'rides' => $rides,
                'active_delivery' => $active,
                    'active_deliveries' => $activeList,
            ], 200);

        } catch (\Throwable $e) {
            Log::error('getLatestRides failed', ['error' => $e->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong'
            ], 500);
        }
    }

    /**
     * My Deliveries list. ?status=all|delivered|in_progress|cancelled and
     * ?search= (order number or address).
     */
    public function myDeliveries(Request $request)
    {
        try {
            $history = \App\Services\RiderDeliveryHistoryService::class;
            $rows = $history::rows($history::query($request->user())->orderByDesc('id')->get());

            $counts = [
                'all' => $rows->count(),
                'delivered' => $rows->where('status', 'delivered')->count(),
                'in_progress' => $rows->where('status', 'in_progress')->count(),
                'cancelled' => $rows->where('status', 'cancelled')->count(),
            ];

            $status = $request->query('status', 'all');
            if ($status !== 'all' && array_key_exists($status, $counts)) {
                $rows = $rows->where('status', $status);
            }
            if ($search = trim((string) $request->query('search', ''))) {
                $needle = mb_strtolower($search);
                $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                    $r['order_number'], $r['ride_id'], $r['from']['name'], $r['from']['address'], $r['to']['address'],
                ])), $needle));
            }

            return response()->json([
                'message' => 'My deliveries',
                'counts' => $counts,
                'deliveries' => $rows->values(),
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API My Deliveries failed', ['error' => $th->getMessage()]);
            return response()->json(['message' => 'Something went wrong!'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** The rider's current delivery, or null. GET /restaurant/delivery/active-delivery */
    public function activeDelivery(Request $request)
    {
        return response()->json([
            'message' => 'Active delivery',
            'active_delivery' => ($list = $this->activeDeliveriesFor($request->user()))[0] ?? null,
            'active_deliveries' => $list,
        ], Response::HTTP_OK);
    }

    /**
     * The rider's current deliveries (usually one; two when orders are
     * combined), in drop-off order: the order he took first is delivered first.
     */
    private function activeDeliveriesFor($rider): array
    {
        $rides = \App\Services\RiderDeliveryHistoryService::query($rider)
            ->whereIn('status', \App\Services\RiderDeliveryHistoryService::IN_PROGRESS)
            ->orderBy('accepted_at')->orderBy('id')
            ->get();

        $list = [];
        foreach ($rides as $ride) {
            $detail = \App\Services\RiderDeliveryHistoryService::detail($ride);
            // Cancelled orders aren't active even if the delivery row lags behind.
            if ($detail['status'] !== 'in_progress') {
                continue;
            }
            $detail['assigned_by_admin'] = $ride->status_updated_by_role === 'admin';
            $detail['drop_off_position'] = count($list) + 1;
            $list[] = $detail;
        }

        return $list;
    }

    /** One delivery's full details (order screen). */
    public function myDeliveryDetails(Request $request, $ride_id)
    {
        $ride = \App\Services\RiderDeliveryHistoryService::query($request->user())->whereKey($ride_id)->first();
        if (!$ride) {
            return response()->json(['message' => 'Delivery not found.'], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'message' => 'Delivery details',
            'delivery' => \App\Services\RiderDeliveryHistoryService::detail($ride),
        ], Response::HTTP_OK);
    }

    private function kmTo($driver, $ride): float
    {
        $dLat = deg2rad((float) $ride->pickup_latitude - (float) $driver->lat);
        $dLng = deg2rad((float) $ride->pickup_longitude - (float) $driver->lang);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad((float) $driver->lat)) * cos(deg2rad((float) $ride->pickup_latitude)) * sin($dLng / 2) ** 2;
        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public function acceptRide(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ride_id' => 'required|exists:rides,id',
            'eta_minutes' => 'required|integer|min:0',
            'note' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        if ($request->user()->isOffline()) {
            return response()->json([
                'message' => 'You are offline. Go online to accept jobs.'
            ], Response::HTTP_FORBIDDEN);
        }

        // One delivery at a time, unless this order may be combined with the
        // one he has (same restaurant, nearby customers -- OrderBatchingService).
        $acceptRide = Ride::find($request->ride_id);
        if (in_array((int) $request->user()->id, \App\Services\FoodDispatchService::busyRiderIds(), true)
            && (!$acceptRide || \App\Services\OrderBatchingService::check((int) $request->user()->id, $acceptRide) !== null)) {
            return response()->json([
                'message' => 'Finish your current delivery before accepting another one.'
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $ride = Ride::find($request->ride_id);
            if ($ride->status !== 'requested' || RideOffer::where('ride_id', $ride->id)->where('status', 'accepted')->exists()) {
                return response()->json([
                    'message' => 'Ride is no longer available for offer.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Create a new ride offer
            $rideOffer = new RideOffer();
            $rideOffer->ride_id = $ride->id;
            $rideOffer->driver_id = auth()->id();
            $rideOffer->proposed_price = $ride->total_fare;
            $rideOffer->eta_minutes = $request->eta_minutes;
            $rideOffer->note = $request->note;
            $rideOffer->offered_at = now();
            $rideOffer->status = 'accepted';
            $rideOffer->save();

            RideDriverLog::create([
                'ride_id' => $ride->id,
                'driver_id' => auth()->id(),
                'action' => 'accepted',
                'round' => $ride->offer_round ?? 1,
                'note' => $request->note ?? 'Delivery offer accepted by rider',
            ]);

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

            // Reject every other pending offer on this ride, same as the
            // ride-hailing accept flow -- reusing the existing 'rejected'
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


            // The rider is now on the delivery itself (earnings, reassign,
            // and stale-job checks all read it from there).
            \App\Services\FoodOrderFlowService::riderAccepted($ride, $request->user());

            // Update RestaurantOrder status to rider_assigned -- only from
            // "accepted": don't undo the restaurant's preparing / ready.
            $restaurantOrder = RestaurantOrder::where('ride_id', $ride->id)->first();
            if ($restaurantOrder) {
                if ($restaurantOrder->status === 'accepted') {
                    $restaurantOrder->status = 'rider_assigned';
                    $restaurantOrder->save();
                }

                $rider = $rideOffer->driver;
                try {
                    broadcast(new \App\Events\RestaurantOrderUpdated($restaurantOrder, [
                        'id' => $rider->id,
                        'name' => $rider->name,
                        'phone' => $rider->phone,
                        'rating' => round($rider->driverReviews()->avg('rating'), 1),
                    ]));
                } catch (\Throwable $e) {
                    Log::error('RestaurantOrderUpdated broadcast failed', ['order_id' => $restaurantOrder->id, 'error' => $e->getMessage()]);
                }
            }

            // The customer is not told about the rider yet: they hear about
            // them at pickup ("on the way with [rider]").
            $passenger = $ride->passenger;

            // Build restaurant info for rider screen
            $restaurant = $restaurantOrder
                ? Restaurant::with('user')->find($restaurantOrder->restaurant_id)
                : null;

            $restaurantInfo = $restaurant ? [
                'name'      => $restaurant->name,
                'address'   => $restaurant->address,
                'phone'     => $restaurant->user->phone ?? null,
                'latitude'  => $ride->pickup_latitude,
                'longitude' => $ride->pickup_longitude,
            ] : null;

            // Build customer info for rider screen
            $customerInfo = $passenger ? [
                'name'      => $passenger->name,
                'phone'     => $passenger->phone,
                'latitude'  => $ride->dropoff_latitude,
                'longitude' => $ride->dropoff_longitude,
            ] : null;

            return response()->json([
                'message'    => 'Ride offered successfully.',
                'order_id'   => $restaurantOrder->id ?? null,
                'ride'       => $ride,
                'restaurant' => $restaurantInfo,
                'customer'   => $customerInfo,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Offer to Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function rejectRide(Request $request)
    {
        $rideDriverLog = RideDriverLog::where('ride_id', $request->ride_id)
            ->where('driver_id', auth()->id())
            ->latest('id')
            ->first();

        if (!$rideDriverLog) {
            return response()->json([
                'message' => 'Ride offer not found or not accessible.'
            ], Response::HTTP_BAD_REQUEST);
        }

        // Mark offer rejected
        $rideDriverLog->action = 'rejected';
        $rideDriverLog->note = 'Driver rejected the delivery ride offer';
        $rideDriverLog->save();
        \App\Services\FoodDispatchService::trigger($rideDriverLog->ride_id);

        return response()->json([
            'message' => 'Offer rejected successfully'
        ]);
    }

    public function updateDeliveryStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:restaurant_orders,id',
            // on_the_way_to_restaurant / arrived_at_restaurant: before pickup.
            // picked_up is a backup for the restaurant's "handed over".
            // on_the_way: heading to the customer with the food.
            'status'   => 'required|in:on_the_way_to_restaurant,arrived_at_restaurant,picked_up,on_the_way,delivered',
            // Batch 1 Part 7 -- required only when marking delivered.
            'delivery_code' => 'required_if:status,delivered|nullable|string|size:4',
            // Batch 1 Part 8 follow-up -- required when marking delivered
            // on a still-uncollected COD order (checked below, since
            // "still uncollected" depends on the order's own payment
            // fields, not something a static rule can express).
            'cash_collected_amount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $order = RestaurantOrder::find($request->order_id);

            $hasOffer = RideOffer::where('ride_id', $order->ride_id)
                ->where('driver_id', auth()->id())
                ->where('status', 'accepted')
                ->exists();

            if (!$hasOffer) {
                return response()->json([
                    'message' => 'You are not assigned to this delivery.'
                ], Response::HTTP_FORBIDDEN);
            }

            // A closed order can't be moved by anyone from the app.
            if (in_array($order->status, ['cancelled', 'rejected', 'delivered', 'completed'], true)) {
                return response()->json([
                    'message' => $order->status === 'cancelled' || $order->status === 'rejected'
                        ? 'This order was cancelled.'
                        : 'This order is already delivered.',
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $flow = \App\Services\FoodOrderFlowService::class;
            $beforePickup = in_array($order->status, $flow::BEFORE_PICKUP_STATUSES, true);

            if (in_array($request->status, ['on_the_way_to_restaurant', 'arrived_at_restaurant'], true)) {
                if (!$beforePickup) {
                    return response()->json(['message' => 'You already have the food for this order.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $request->status === 'on_the_way_to_restaurant'
                    ? $flow::riderHeadingToRestaurant($order, $request->user())
                    : $flow::riderArrived($order, $request->user());

                return response()->json([
                    'message' => 'Delivery status updated.', ...\App\Services\RiderDeliveryHistoryService::riderStep(\App\Models\Ride::find($order->ride_id), $order->fresh()), 'ride_status' => \App\Models\Ride::whereKey($order->ride_id)->value('status'),
                    'order'   => $order->fresh(),
                ], Response::HTTP_OK);
            }

            if ($request->status === 'picked_up') {
                if (!$beforePickup && $order->status !== 'picked_up') {
                    return response()->json(['message' => 'This order cannot be picked up now.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $flow::pickedUp($order, 'rider');

                return response()->json([
                    'message' => 'Delivery status updated.', ...\App\Services\RiderDeliveryHistoryService::riderStep(\App\Models\Ride::find($order->ride_id), $order->fresh()), 'ride_status' => \App\Models\Ride::whereKey($order->ride_id)->value('status'),
                    'order'   => $order->fresh(),
                ], Response::HTTP_OK);
            }

            if (in_array($request->status, ['on_the_way', 'delivered'], true) && $beforePickup) {
                return response()->json(['message' => 'Pick up the food first.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Batch 1 Part 7 -- proof of delivery. Capped at 5 attempts
            // (logged each time) before the order locks and needs an admin
            // override (Dashboard\DeliveryController::overrideFoodDelivery).
            if ($request->status === 'delivered') {
                if ($order->delivery_code_locked) {
                    return response()->json([
                        'message' => 'Too many incorrect codes -- this order needs an admin override to mark delivered.'
                    ], Response::HTTP_FORBIDDEN);
                }

                if ($request->delivery_code !== $order->delivery_code) {
                    $order->delivery_code_attempts++;
                    if ($order->delivery_code_attempts >= 5) {
                        $order->delivery_code_locked = true;
                    }
                    $order->save();

                    Log::warning('Delivery code attempt failed', [
                        'order_id' => $order->id,
                        'driver_id' => auth()->id(),
                        'attempts' => $order->delivery_code_attempts,
                    ]);

                    return response()->json([
                        'message' => $order->delivery_code_locked
                            ? 'Too many incorrect codes -- this order now needs an admin override to mark delivered.'
                            : 'Incorrect delivery code. ' . (5 - $order->delivery_code_attempts) . ' attempt(s) remaining.'
                    ], Response::HTTP_UNPROCESSABLE_ENTITY);
                }

                // Batch 1 Part 8 follow-up -- a COD order can no longer be
                // marked delivered without the cash amount in this same
                // request, unless it was already confirmed separately via
                // confirmCashCollected() (kept for backward compatibility
                // with app builds that still call it as a separate step).
                if ($order->payment_method === 'cod' && $order->payment_status !== 'collected') {
                    if (!$request->filled('cash_collected_amount')) {
                        return response()->json([
                            'message' => 'cash_collected_amount is required to mark a cash-on-delivery order as delivered.'
                        ], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    // Review follow-up -- the amount due is computed
                    // server-side (never trusted from the rider's entry).
                    // A mismatch doesn't block delivery -- it still
                    // completes -- but the ledger always records what was
                    // actually due, and the order is flagged with both
                    // numbers for admin review.
                    $amountDue = (float) $order->total_price;
                    $amountEntered = (float) $request->cash_collected_amount;
                    $mismatch = abs($amountDue - $amountEntered) > 0.01;

                    DB::transaction(function () use ($order, $amountDue, $amountEntered, $mismatch) {
                        $order->payment_status = 'collected';
                        $order->status = 'delivered';
                        if ($mismatch) {
                            $order->cash_discrepancy_flagged = true;
                            $order->cash_entered_amount = $amountEntered;
                            $order->cash_due_amount = $amountDue;
                        }
                        $order->save();

                        \App\Services\RiderCashService::recordCollected(
                            auth()->id(),
                            round($amountDue - (float) $order->tip_amount, 2),
                            RestaurantOrder::class,
                            $order->id
                        );
                    });

                    $flow::delivered($order);

                    try {
                        broadcast(new \App\Events\RestaurantOrderUpdated($order));
                    } catch (\Throwable $e) {
                        Log::error('RestaurantOrderUpdated broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                    }

                    return response()->json([
                        'message' => 'Delivery status updated.', ...\App\Services\RiderDeliveryHistoryService::riderStep(\App\Models\Ride::find($order->ride_id), $order->fresh()), 'ride_status' => \App\Models\Ride::whereKey($order->ride_id)->value('status'),
                        'order'   => $order,
                    ], Response::HTTP_OK);
                }
            }

            $order->status = $request->status;
            $order->save();

            if ($order->status === 'delivered') {
                $flow::delivered($order);
            }

            try {
                broadcast(new \App\Events\RestaurantOrderUpdated($order));
            } catch (\Throwable $e) {
                Log::error('RestaurantOrderUpdated broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            return response()->json([
                'message' => 'Delivery status updated.', ...\App\Services\RiderDeliveryHistoryService::riderStep(\App\Models\Ride::find($order->ride_id), $order->fresh()), 'ride_status' => \App\Models\Ride::whereKey($order->ride_id)->value('status'),
                'order'   => $order,
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('updateDeliveryStatus failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 1 Part 8 -- rider confirms COD cash collected, with the
     * amount. Separate from updateDeliveryStatus(delivered) since cash
     * confirmation and the delivery-code check are two independent
     * confirmations, not one combined step (an order could be non-COD and
     * never need this at all).
     */
    public function confirmCashCollected(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:restaurant_orders,id',
            'amount' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $order = RestaurantOrder::find($request->order_id);

            $hasOffer = RideOffer::where('ride_id', $order->ride_id)
                ->where('driver_id', auth()->id())
                ->where('status', 'accepted')
                ->exists();

            if (!$hasOffer) {
                return response()->json([
                    'message' => 'You are not assigned to this delivery.'
                ], Response::HTTP_FORBIDDEN);
            }

            if ($order->payment_method !== 'cod') {
                return response()->json([
                    'message' => 'This order is not cash on delivery.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($order->payment_status === 'collected') {
                return response()->json([
                    'message' => 'Cash already confirmed for this order.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            // Review follow-up -- same amount-due integrity check as the
            // inline path in updateDeliveryStatus().
            $amountDue = (float) $order->total_price;
            $amountEntered = (float) $request->amount;
            $mismatch = abs($amountDue - $amountEntered) > 0.01;

            $order->payment_status = 'collected';
            if ($mismatch) {
                $order->cash_discrepancy_flagged = true;
                $order->cash_entered_amount = $amountEntered;
                $order->cash_due_amount = $amountDue;
            }
            $order->save();

            \App\Services\RiderCashService::recordCollected(auth()->id(), round($amountDue - (float) $order->tip_amount, 2), RestaurantOrder::class, $order->id);

            try {
                broadcast(new \App\Events\RestaurantOrderUpdated($order));
            } catch (\Throwable $e) {
                Log::error('RestaurantOrderUpdated broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            return response()->json([
                'message' => 'Cash collection confirmed.',
                'order' => $order,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('confirmCashCollected failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function updateRiderLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            // Optional: without an order this just keeps the rider's own
            // position current while they wait for jobs.
            'order_id'  => 'nullable|exists:restaurant_orders,id',
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors'  => $validator->errors(),
            ], Response::HTTP_BAD_REQUEST);
        }

        if (!$request->filled('order_id')) {
            $request->user()->forceFill([
                'lat' => $request->latitude,
                'lang' => $request->longitude,
                'last_location_at' => now(),
            ])->save();
            return response()->json(['message' => 'Location updated.'], Response::HTTP_OK);
        }

        try {
            $order = RestaurantOrder::find($request->order_id);

            $hasOffer = RideOffer::where('ride_id', $order->ride_id)
                ->where('driver_id', auth()->id())
                ->where('status', 'accepted')
                ->exists();

            if (!$hasOffer) {
                return response()->json([
                    'message' => 'You are not assigned to this delivery.'
                ], Response::HTTP_FORBIDDEN);
            }

            $order->rider_latitude = $request->latitude;
            $order->rider_longitude = $request->longitude;
            $order->rider_location_updated_at = now();

            $geofenceEvents = [
                'arrived_at_restaurant' => false,
                'arrived_at_customer' => false,
            ];

            $ride = $order->ride_id ? Ride::find($order->ride_id) : null;
            $lat = (float) $request->latitude;
            $lng = (float) $request->longitude;

            // Phase 3: GPS geofence auto-arrival at restaurant (within 200m)
            if (!$order->rider_arrived_restaurant_at
                && in_array($order->status, ['accepted', 'preparing', 'ready'], true)
                && $order->restaurant
                && $order->restaurant->latitude !== null
                && $order->restaurant->longitude !== null
            ) {
                $distToRestaurant = $this->haversineMeters(
                    $lat,
                    $lng,
                    (float) $order->restaurant->latitude,
                    (float) $order->restaurant->longitude
                );
                if ($distToRestaurant <= 200) {
                    $order->rider_arrived_restaurant_at = now();
                    $geofenceEvents['arrived_at_restaurant'] = true;

                    if ($order->restaurant->user) {
                        try {
                            app('notificationService')->notifyUsers(
                                [$order->restaurant->user],
                                'Rider Arrived for Pickup',
                                "Delivery rider has arrived to pick up order #{$order->order_number}.",
                                'restaurant_orders',
                                $order->id,
                                'order_details'
                            );
                        } catch (\Throwable $e) {
                            Log::warning('Rider arrived at restaurant notify failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                        }
                    }
                }
            }

            // Phase 3: GPS geofence auto-arrival at customer (within 200m)
            $custLat = $order->delivery_latitude ?? $ride?->dropoff_latitude;
            $custLng = $order->delivery_longitude ?? $ride?->dropoff_longitude;
            if (!$order->rider_arrived_customer_at
                && in_array($order->status, ['picked_up', 'on_the_way'], true)
                && $custLat !== null
                && $custLng !== null
            ) {
                $distToCustomer = $this->haversineMeters($lat, $lng, (float) $custLat, (float) $custLng);
                if ($distToCustomer <= 200) {
                    $order->rider_arrived_customer_at = now();
                    $geofenceEvents['arrived_at_customer'] = true;

                    \App\Services\FoodOrderFlowService::notifyCustomer(
                        $order,
                        'Delivery Rider Arrived',
                        'Your delivery rider has arrived at your location.'
                    );
                }
            }

            $order->save();

            if ($geofenceEvents['arrived_at_restaurant'] || $geofenceEvents['arrived_at_customer']) {
                try {
                    broadcast(new \App\Events\RestaurantOrderUpdated($order));
                } catch (\Throwable $e) {
                    Log::warning('RestaurantOrderUpdated (geofence) broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                }
            }

            // Batch 3 Part 4 -- keep the rider's own position and sign of
            // life current too (dispatch distance + auto-offline).
            $request->user()->forceFill([
                'lat' => $request->latitude,
                'lang' => $request->longitude,
                'last_location_at' => now(),
            ])->save();

            try {
                broadcast(new \App\Events\RiderLocationUpdated($order));
            } catch (\Throwable $e) {
                Log::error('RiderLocationUpdated broadcast failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            }

            if ($ride) {
                app(\App\Services\RideAnomalyDetector::class)->recordPing(
                    $ride,
                    $request->user(),
                    $lat,
                    $lng
                );
            }

            return response()->json([
                'message' => 'Location updated.',
                'geofence_events' => $geofenceEvents,
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('updateRiderLocation failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function haversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }
}
