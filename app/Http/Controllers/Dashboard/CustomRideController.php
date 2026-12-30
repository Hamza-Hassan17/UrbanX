<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Dashboard\Concerns\HasQueuePresets;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\User;
use App\Models\VehicleType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Validation\ValidationException;

class CustomRideController extends Controller
{
    use HasQueuePresets;

    public function index()
    {
        $this->authorize('view custom rides');
        try {
            $vehicleTypes = VehicleType::where('is_active', 'active')->orderBy('name')->get(['id', 'name']);

            $dispatch = $this->getDispatchSnapshot();
            $rides = collect();

            [$queuePresets, $lastQueueFilters] = $this->loadQueuePresets('rides');

            return view('dashboard.custom-rides.index', array_merge(
                compact('rides', 'vehicleTypes', 'queuePresets', 'lastQueueFilters'),
                $dispatch
            ));
        } catch (\Throwable $th) {
            Log::error('Custom Rides Index Failed', ['error' => $th->getMessage()]);
            return redirect()->back()->with('error', "Something went wrong! Please try again later");
            throw $th;
        }
    }

    /**
     * Live Tracking page -- split out from Manual Ride Assignment above (they
     * used to be one page, just anchor-scrolled to different sections).
     * Monitoring-only: driver/active-ride/delivery markers with anomaly
     * overlay, city filter. No booking form -- that stays on index().
     */
    public function liveTracking(Request $request)
    {
        $this->authorize('view live tracking');
        try {
            // ?scope=delivery|ride -- each workspace sees only its own drivers/jobs.
            $scope = in_array($request->scope, ['delivery', 'ride'], true) ? $request->scope : null;

            $drivers = $this->getDriverMapData()
                ->when($scope, fn ($c) => $c->filter(fn ($d) => $d['is_delivery'] === ($scope === 'delivery')))
                ->values();
            $cities = $drivers->pluck('city')->filter()->unique()->sort()->values();

            return view('dashboard.custom-rides.live-tracking', compact('drivers', 'cities', 'scope'));
        } catch (\Throwable $th) {
            Log::error('Live Tracking Page Failed', ['error' => $th->getMessage()]);
            return redirect()->back()->with('error', "Something went wrong! Please try again later");
        }
    }

    /**
     * Driver list shaped for the map (id/name/lat/lng/status/vehicle/city
     * etc) -- shared by the booking form's driver lookup (index()) and the
     * Live Tracking page's driver markers, so both stay in sync off one
     * query instead of two copies drifting apart.
     */
    private function getDriverMapData()
    {
        // Every driver, not just ones with a registered vehicle -- otherwise
        // typing a real driver's ID that happens to have no vehicle yet gives
        // the misleading "No driver found with ID: x". They still can't be
        // assigned a ride (no vehicle_type_id), but the UI can now say why.
        return User::with('roles', 'driverVehicle.vehicleType', 'profile:id,user_id,city')
            ->role(['driver', 'rider'])
            ->get()
            ->map(function ($driver) {
                return [
                    'id'     => $driver->id,
                    'name'   => $driver->name,
                    'phone'   => $driver->phone,
                    'has_vehicle' => (bool) $driver->driverVehicle,
                    'lat'    => $driver->lat ? (float) $driver->lat : null,
                    'lng'    => $driver->lang ? (float) $driver->lang : null,
                    'status' => $driver->driver_status, // busy | available
                    // Batch 3 Part 4 -- online | busy | offline
                    'presence' => $driver->presenceStatus(),
                    'icon'   => $driver->driver_status === 'available'
                                    ? 'taxiIcon'
                                    : 'taxiIconBusy',
                    'vehicle'  => $driver->driverVehicle ? $driver->driverVehicle->vehicle_name.' '.$driver->driverVehicle->vehicle_make.' '.$driver->driverVehicle->vehicle_year : 'N/A',
                    'vehicle_type_id' => $driver->driverVehicle ? $driver->driverVehicle->vehicle_type_id : null,
                    // Whether this driver's vehicle is delivery-capable -- same flag
                    // DeliveryController::getLatestRides uses to decide who can see
                    // delivery jobs at all, reused here so the dispatch queue only
                    // ever offers a delivery-capable driver for a delivery job.
                    'is_delivery' => $driver->hasRole('rider'),
                    'is_taxi_driver' => $driver->hasRole('driver'),
                    // Admin-assigned at onboarding (Live Ops brief Task 1) -- not
                    // derived from GPS. Null until someone sets it via the driver
                    // detail page; the UI buckets these under "Unassigned".
                    'city'   => $driver->profile->city ?? null,
                ];
            });
    }

    /**
     * Live dispatch counters + ride queue, polled from the dispatch screen.
     */
    public function dispatchStats()
    {
        $this->authorize('view custom rides');
        try {
            return response()->json($this->getDispatchSnapshot());
        } catch (\Throwable $th) {
            Log::error('Dispatch Stats Failed', ['error' => $th->getMessage()]);
            return response()->json(['message' => 'Something went wrong!'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Live Ops: multi-city tracking + live trace, polled from the map view.
     *
     * IMPORTANT finding, not something to silently work around: there is no
     * continuous location-write path for taxi drivers at all -- grepped every
     * API controller under Driver/*, the only place users.lat/lang ever gets
     * set is at registration/login (one-time snapshot), never refreshed while
     * a driver is online. So taxi driver positions here are "last known", not
     * live GPS -- labelled as such in the UI rather than pretending otherwise.
     * Delivery riders DO have real continuous writes
     * (DeliveryController::updateRiderLocation -> restaurant_orders/{id}/rider_location),
     * so those genuinely are live.
     *
     * Also: there's no Firebase Web SDK config anywhere in this codebase (only
     * the server-side service account, which must never reach the browser), so
     * this relays Firebase reads through the backend on the same polling
     * pattern dispatchStats already uses, rather than a client-side Firebase
     * subscription -- avoids needing a new public web API key or touching
     * Firebase security rules blind.
     */
    public function liveTrackingData()
    {
        $this->authorize('view live tracking');
        try {
            $activeRideStatuses = ['accepted', 'en_route', 'arrived', 'started'];

            // Open anomalies keyed by ride_id, fetched once rather than
            // per-row -- Live Ops brief Task 4 (red-flag wrong-direction /
            // stale-GPS drivers).
            $openAnomaliesByRide = \App\Models\RideAnomaly::open()
                ->get()
                ->groupBy('ride_id')
                ->map(fn ($group) => $group->pluck('type')->values());

            $geocoder = app(\App\Services\GeocodingService::class);

            // Live Tracking map: taxi rides and parcels (both driven by taxi drivers).
            $activeRides = Ride::with(['driver:id,name,phone,lat,lang', 'passenger:id,name,phone'])
                ->whereIn('ride_type', Ride::TAXI_TYPES)
                ->whereIn('status', $activeRideStatuses)
                ->whereNotNull('driver_id')
                ->get()
                ->map(function ($ride) use ($openAnomaliesByRide, $geocoder) {
                    $pickupCoords = $ride->pickup_latitude . ', ' . $ride->pickup_longitude;
                    $dropoffCoords = $ride->dropoff_latitude . ', ' . $ride->dropoff_longitude;

                    return [
                        'ride_id' => $ride->id,
                        'driver_id' => $ride->driver_id,
                        'driver_name' => $ride->driver->name ?? null,
                        'passenger_name' => $ride->passenger->name ?? null,
                        // Last-known position (see class-level note above) --
                        // driver's own lat/lng, since taxi rides don't have a
                        // continuous location trail to show instead.
                        'lat' => $ride->driver->lat ? (float) $ride->driver->lat : null,
                        'lng' => $ride->driver->lang ? (float) $ride->driver->lang : null,
                        // Human-readable address, falling back to raw
                        // coordinates if reverse geocoding fails/is
                        // unavailable -- never leave the popup blank.
                        'pickup' => $geocoder->reverseGeocode((float) $ride->pickup_latitude, (float) $ride->pickup_longitude) ?? $pickupCoords,
                        'dropoff' => $geocoder->reverseGeocode((float) $ride->dropoff_latitude, (float) $ride->dropoff_longitude) ?? $dropoffCoords,
                        'status' => $ride->status,
                        'ride_type' => $ride->ride_type,
                        'anomalies' => $openAnomaliesByRide->get($ride->id, collect())->values(),
                    ];
                })
                ->filter(fn ($r) => $r['lat'] && $r['lng'])
                ->values();

            $activeOrderStatuses = ['rider_assigned', 'picked_up', 'on_the_way'];

            $activeDeliveries = RestaurantOrder::with(['restaurant:id,name', 'customer:id,name'])
                ->whereIn('status', $activeOrderStatuses)
                ->whereNotNull('ride_id')
                ->get()
                ->map(function ($order) use ($openAnomaliesByRide, $geocoder) {
                    $ride = Ride::find($order->ride_id);
                    // Real live position -- rider_latitude/rider_longitude are
                    // updated on every GPS ping by DeliveryController::
                    // updateRiderLocation() (see that method's RiderLocationUpdated
                    // broadcast). A WebSocket push has no queryable "current
                    // value" the way Firebase RTDB's getValue() did, so this
                    // dashboard poll reads the persisted last-known position
                    // straight from the order row instead.
                    $pickupCoords = $ride ? $ride->pickup_latitude . ', ' . $ride->pickup_longitude : null;
                    $dropoffCoords = $ride ? $ride->dropoff_latitude . ', ' . $ride->dropoff_longitude : null;

                    return [
                        'order_id' => $order->id,
                        'ride_id' => $order->ride_id,
                        'restaurant_name' => $order->restaurant->name ?? null,
                        'customer_name' => $order->customer->name ?? null,
                        'lat' => $order->rider_latitude !== null ? (float) $order->rider_latitude : null,
                        'lng' => $order->rider_longitude !== null ? (float) $order->rider_longitude : null,
                        'pickup' => $ride ? ($geocoder->reverseGeocode((float) $ride->pickup_latitude, (float) $ride->pickup_longitude) ?? $pickupCoords) : null,
                        'dropoff' => $ride ? ($geocoder->reverseGeocode((float) $ride->dropoff_latitude, (float) $ride->dropoff_longitude) ?? $dropoffCoords) : null,
                        'status' => $order->status,
                        'ride_type' => 'delivery',
                        'anomalies' => $order->ride_id ? $openAnomaliesByRide->get($order->ride_id, collect())->values() : collect(),
                    ];
                })
                ->filter(fn ($d) => $d['lat'] && $d['lng'])
                ->values();

            return response()->json([
                'activeRides' => $activeRides,
                'activeDeliveries' => $activeDeliveries,
            ]);
        } catch (\Throwable $th) {
            Log::error('Live Tracking Data Failed', ['error' => $th->getMessage()]);
            return response()->json(['message' => 'Something went wrong!'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Driver availability counts, today's ride counts by status, and the current
     * ride queue — shared by the initial page render and the polling endpoint so
     * both stay in sync.
     */
    private function getDispatchSnapshot(): array
    {
        $driverAvailableCount = User::role('driver')->acceptingJobs()->where('driver_status', 'available')->count();
        $driverBusyCount = User::role('driver')->acceptingJobs()->where('driver_status', 'busy')->count();

        $activeStatuses = ['requested', 'accepted', 'en_route', 'arrived', 'started'];

        // Taxi only (ride_type='ride') -- this page is the Rides workspace's
        // queue as of Phase 2; delivery jobs moved to their own page/stats.
        $rideCounts = [
            'dispatch'  => Ride::where('ride_type', 'ride')->whereIn('status', ['requested', 'no_driver_found'])->whereNull('driver_id')->count(),
            'booked'    => Ride::where('ride_type', 'ride')->whereIn('status', $activeStatuses)
                                ->whereNotNull('driver_id')->count(),
            'completed' => Ride::where('ride_type', 'ride')->whereDate('completed_at', today())->where('status', 'completed')->count(),
            'cancelled' => Ride::where('ride_type', 'ride')->whereDate('cancelled_at', today())->where('status', 'cancelled')->count(),
        ];

        return [
            'driverAvailableCount' => $driverAvailableCount,
            'driverBusyCount'      => $driverBusyCount,
            'rideCounts'           => $rideCounts,
            // Live driver markers on the dispatch map.
            'drivers'              => $this->getDriverMapData()->filter(fn ($d) => $d['is_taxi_driver'])->values(),
        ];
    }

    private function queueRow(Ride $ride, \App\Services\GeocodingService $geocoder): array
    {
        $queue = $ride->status === 'completed'
            ? 'completed'
            : ($ride->status === 'cancelled'
                ? 'cancelled'
                : ($ride->driver_id ? 'booked' : 'dispatch'));

        $pickupAt = $ride->scheduled_pickup_at ?? $ride->requested_at;

        return [
            'id'        => $ride->id,
            'time'      => optional($pickupAt)->setTimezone('Asia/Karachi')->format('H:i'),
            'pickup'    => $geocoder->reverseGeocode($ride->pickup_latitude, $ride->pickup_longitude)
                            ?? $ride->pickup_latitude . ', ' . $ride->pickup_longitude,
            'dropoff'   => $geocoder->reverseGeocode($ride->dropoff_latitude, $ride->dropoff_longitude)
                            ?? $ride->dropoff_latitude . ', ' . $ride->dropoff_longitude,
            'driver'    => $ride->driver->name ?? null,
            'passenger' => $ride->booking_passenger_name ?? $ride->passenger?->name,
            'passenger_id' => $ride->passenger_id,
            'vehicle_type_id' => $ride->vehicle_type_id,
            'phone'     => $ride->passenger->phone ?? null,
            'status'    => $ride->status,
            'status_label' => match (true) {
                $ride->status === 'cancelled' && $ride->status_updated_by_role === 'driver' => 'Driver cancelled',
                $ride->status === 'no_driver_found' && in_array($ride->cancel_reason, [
                    \App\Services\ManualTaxiAssignment::DECLINED, \App\Services\ManualTaxiAssignment::EXPIRED,
                ], true) => $ride->cancel_reason,
                default => null,
            },
            'queue'     => $queue,
            'fare'      => (float) $ride->total_fare,
            'ride_type' => $ride->ride_type,
            'type_key'  => $ride->ride_type === 'parcel' ? 'parcel' : 'ride',
            'type_label' => $ride->ride_type === 'parcel' ? 'Parcel' : 'Taxi',
            // null for taxi rides, populated for parcels.
            'sender_name' => $ride->sender_name,
            'sender_phone' => $ride->sender_phone,
            'receiver_name' => $ride->receiver_name,
            'receiver_phone' => $ride->receiver_phone,
            'package_type' => $ride->package_type,
            'package_size' => $ride->package_size,
            'parcel_notes' => $ride->parcel_notes,
            'delivery_fee_paid_by' => $ride->delivery_fee_paid_by,
        ];
    }

    /**
     * Filtered ride queue for the Manual Ride Assignment page (Rides
     * workspace). Taxi rides only -- Chauffeur/Rentals bookings are a
     * different, pre-booked data model (chauffeur_bookings table, not a
     * live-dispatch queue) and stay on their own existing page rather than
     * being merged in here; see the Phase 2 report for why. Delivery jobs
     * (ride_type='delivery') moved to their own queue, DeliveryController::queue().
     * A ride shows when its effective pickup (scheduled, else requested)
     * falls in the window, or when it is still active with a past pickup,
     * so overdue jobs never drop out.
     */
    public function queue(Request $request)
    {
        $this->authorize('view custom rides');

        // Taxi rides only: parcels have their own page (Manual Parcel Assignment).
        $query = Ride::where('ride_type', 'ride')
            ->with(['driver:id,name', 'passenger:id,name,phone']);

        \App\Services\RideQueueFilterService::apply($query, $request);

        $geocoder = app(\App\Services\GeocodingService::class);

        $total = (clone $query)->count();
        $rides = $query->take(200)->get()
            ->map(fn ($ride) => $this->queueRow($ride, $geocoder))
            ->values();

        return response()->json([
            'count' => $total,
            'rides' => $rides,
        ]);
    }

    public function savePreset(Request $request)
    {
        $this->authorize('view custom rides');

        return $this->saveQueuePreset($request, 'rides');
    }



    public function requestCustomRide(Request $request)
    {
        // Previously any authenticated dashboard user could create/assign a ride
        // through this endpoint regardless of role -- there was no check at all.
        $this->authorize('assign ride');

        Log::info('Request Custom Ride', ['request' => $request->all()]);
        $validator = Validator::make($request->all(), [
            'vehicle_type_id' => 'required|exists:vehicle_types,id',
            'driver_id' => 'nullable|exists:users,id',
            'driver_id_input' => 'nullable|exists:users,id',
            'promo_code_id' => 'nullable|exists:promo_codes,id',
            'pickup_latitude' => 'required|string',
            'pickup_longitude' => 'required|string',
            'dropoff_latitude' => 'required|string',
            'dropoff_longitude' => 'required|string',
            'distance_km' => 'required|string',
            'duration_minutes' => 'nullable|string',
            'scheduled_pickup_at' => 'nullable|date_format:Y-m-d\TH:i',
            'subtotal' => 'required|string',
            'discount_amount' => 'required|string',
            'total_fare' => 'required|string',
            'passenger_name' => 'required|string|max:255',
            'passenger_phone' => 'required|string|max:255',
            'passenger_email' => 'nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            Log::error('Request Custom Ride Validation Failed', ['errors' => $validator->errors()]);
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }
        $assignedDriverId = $request->driver_id_input ?: $request->driver_id;
        $driver = null;
        $autoAssigned = false;

        if ($assignedDriverId) {
            $driver = User::role('driver')->whereHas('driverVehicle', function ($vehicle) use ($request) {
                $vehicle->where('vehicle_type_id', $request->vehicle_type_id)
                    ->whereHas('vehicleType', fn ($type) => $type->where('is_active', 'active'));
            })->find($assignedDriverId);

            if (!$driver) {
                return response()->json(['message' => 'Select a taxi driver registered for this vehicle type.'], 422);
            }

            if ($driver->isOffline()
                || (\App\Services\DispatchSettingsService::driverVerificationEnabled() && $driver->driverVerification?->status !== 'approved')
                || \App\Services\TaxiBalanceService::isOverLimit($driver->id)
                || Ride::where('driver_id', $driver->id)->whereIn('ride_type', ['ride', 'parcel'])
                    ->whereIn('status', ['accepted', 'en_route', 'arrived', 'started'])->exists()
            ) {
                return response()->json(['message' => 'This driver cannot receive a new ride. Check their availability, verification, active rides and outstanding balance.'], 422);
            }
        } else {
            // Auto-pick nearest eligible online driver when admin doesn't specify one.
            $pickupLat = (float) $request->pickup_latitude;
            $pickupLng = (float) $request->pickup_longitude;
            $verificationEnabled = \App\Services\DispatchSettingsService::driverVerificationEnabled();

            $candidates = User::role('driver')
                ->acceptingJobs()
                ->whereNotNull('lat')
                ->whereNotNull('lang')
                ->whereHas('driverVehicle', function ($vehicle) use ($request) {
                    $vehicle->where('vehicle_type_id', $request->vehicle_type_id)
                        ->whereHas('vehicleType', fn ($type) => $type->where('is_active', 'active'));
                })
                ->get();

            $nearestDistance = null;
            foreach ($candidates as $candidate) {
                if ($verificationEnabled && $candidate->driverVerification?->status !== 'approved') {
                    continue;
                }
                if (\App\Services\TaxiBalanceService::isOverLimit($candidate->id)) {
                    continue;
                }
                if (Ride::where('driver_id', $candidate->id)->whereIn('ride_type', ['ride', 'parcel'])
                    ->whereIn('status', ['accepted', 'en_route', 'arrived', 'started'])->exists()) {
                    continue;
                }
                $dist = \App\Services\OfferDispatchService::haversineKm(
                    $pickupLat,
                    $pickupLng,
                    (float) $candidate->lat,
                    (float) $candidate->lang
                );
                if ($nearestDistance === null || $dist < $nearestDistance) {
                    $nearestDistance = $dist;
                    $driver = $candidate;
                }
            }

            if (!$driver) {
                return response()->json(['message' => 'No eligible online driver found for this vehicle type.'], 422);
            }
            $assignedDriverId = $driver->id;
            $autoAssigned = true;
            $request->merge([
                'driver_id' => $driver->id,
                'driver_id_input' => $driver->id,
            ]);
        }

        try {
            DB::beginTransaction();

            // Check existing user by phone (email is optional/no longer collected from
            // the admin-assign form, so only match on it when the caller actually sent one)
            $existingUser = User::where('phone', $request->passenger_phone)
                ->when($request->filled('passenger_email'), function ($query) use ($request) {
                    $query->orWhere('email', $request->passenger_email);
                })
                ->first();

            if ($existingUser) {

                if ($request->filled('passenger_email')) {
                    // Phone belongs to someone else
                    if (
                        $existingUser->phone === $request->passenger_phone &&
                        $existingUser->email !== $request->passenger_email &&
                        User::where('email', $request->passenger_email)->exists()
                    ) {
                        return response()->json([
                            'message' => 'This email is already registered with another phone number.'
                        ], Response::HTTP_BAD_REQUEST);
                    }

                    // Email belongs to someone else
                    if (
                        $existingUser->email === $request->passenger_email &&
                        $existingUser->phone !== $request->passenger_phone &&
                        User::where('phone', $request->passenger_phone)->exists()
                    ) {
                        return response()->json([
                            'message' => 'This phone number is already registered with another email.'
                        ], Response::HTTP_BAD_REQUEST);
                    }
                }

                // Same user (phone or email matched)
                $passenger = $existingUser;

            } else {

                $passenger = new User();
                $passenger->name = $request->passenger_name;
                $passenger->phone = $request->passenger_phone;
                // Email column is required+unique on users; the admin-assign form no
                // longer collects one, so fall back to a unique placeholder tied to the phone.
                $passenger->email = $request->filled('passenger_email')
                    ? $request->passenger_email
                    : $this->generatePlaceholderEmail($request->passenger_phone);
                $passenger->password = Hash::make($request->passenger_phone);

                // Generate unique username
                $username = $this->generateUsername($request->passenger_name);
                while (User::where('username', $username)->exists()) {
                    $username = $this->generateUsername($request->passenger_name);
                }

                $passenger->username = $username;
                $passenger->save();
            }

            // Only set the 'user' role on brand-new passengers, or existing accounts that
            // have no role yet. Never touch roles on an existing account matched by phone/email
            // that already has a role (e.g. staff/admin/driver) — syncRoles() here would have
            // silently stripped it down to just 'user'.
            if (!$passenger->roles()->exists()) {
                $passenger->syncRoles('user');
            }

            $scheduledPickupAt = $request->filled('scheduled_pickup_at')
                ? \Carbon\Carbon::parse($request->scheduled_pickup_at, 'Asia/Karachi')->utc()
                : null;

            if ($assignedDriverId) {
                $ride = new Ride();
                $ride->passenger_id = $passenger->id;
                $ride->booking_passenger_name = $request->passenger_name;
                // Keep the assignment requested so get-rides exposes it to the selected driver.
                $ride->driver_id = $assignedDriverId;
                $ride->vehicle_type_id = $request->vehicle_type_id;
                $ride->promo_code_id = $request->promo_code_id;
                $ride->pickup_latitude = $request->pickup_latitude;
                $ride->pickup_longitude = $request->pickup_longitude;
                $ride->dropoff_latitude = $request->dropoff_latitude;
                $ride->dropoff_longitude = $request->dropoff_longitude;
                $ride->distance_km = $request->distance_km;
                $ride->duration_minutes = $request->duration_minutes;
                $ride->subtotal = $request->subtotal;
                $ride->discount_amount = $request->discount_amount;
                $ride->total_fare = $request->total_fare;
                $ride->fare_breakdown = \App\Services\FareBreakdownService::taxiFare((float) $ride->total_fare);
                $ride->payment_method = 'cash';
                $ride->ride_type = 'ride';
                $ride->requested_at = now();
                $ride->scheduled_pickup_at = $scheduledPickupAt;
                $ride->status = 'requested';
                $ride->created_by = auth()->id();
                $ride->save();

            }else {
                $ride = new Ride();
                $ride->passenger_id = $passenger->id;
                $ride->booking_passenger_name = $request->passenger_name;
                $ride->driver_id = null; // No driver assigned yet
                $ride->vehicle_type_id = $request->vehicle_type_id;
                $ride->promo_code_id = $request->promo_code_id;
                $ride->pickup_latitude = $request->pickup_latitude;
                $ride->pickup_longitude = $request->pickup_longitude;
                $ride->dropoff_latitude = $request->dropoff_latitude;
                $ride->dropoff_longitude = $request->dropoff_longitude;
                $ride->distance_km = $request->distance_km;
                $ride->duration_minutes = $request->duration_minutes;
                $ride->subtotal = $request->subtotal;
                $ride->discount_amount = $request->discount_amount;
                $ride->total_fare = $request->total_fare;
                $ride->fare_breakdown = \App\Services\FareBreakdownService::taxiFare((float) $ride->total_fare);
                $ride->payment_method = 'cash';
                $ride->ride_type = 'ride';
                $ride->requested_at = now();
                $ride->scheduled_pickup_at = $scheduledPickupAt;
                $ride->status = 'requested';
                $ride->created_by = auth()->id();
                $ride->save();
            }


            DB::commit();

            if ($ride->driver_id) {
                \App\Services\ManualTaxiAssignment::announce($ride, $driver);
            }

            return response()->json([
                'ride_id' => $ride->id,
                'driver_id' => $ride->driver_id,
                'driver_name' => $driver?->name,
                'auto_assigned' => $autoAssigned,
                'message' => $driver ? "Ride assigned to {$driver->name}!" : 'Custom Ride requested successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('API Store Custom Ride failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

    }

    private function generateUsername($name)
    {
        $name = strtolower(str_replace(' ', '', $name));
        return $name . rand(1000, 9999);
    }

    /**
     * Build a unique placeholder email for passengers created from the admin-assign
     * form, which no longer collects a real email address.
     */
    private function generatePlaceholderEmail($phone)
    {
        $base = preg_replace('/[^0-9]/', '', $phone) ?: 'guest';
        $email = $base . '@guest.urbanx.local';

        while (User::where('email', $email)->exists()) {
            $email = $base . rand(1000, 9999) . '@guest.urbanx.local';
        }

        return $email;
    }
}
