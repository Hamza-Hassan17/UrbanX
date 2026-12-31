@extends('layouts.master')

@php
    $context = $context ?? 'ride';
    [$listLabel, $listRoute, $detailLabel] = match ($context) {
        'delivery' => [__('Deliveries'), route('dashboard.delivery.index'), __('Delivery Details')],
        'parcel' => [__('Parcels'), route('dashboard.parcel-assignment.index'), __('Parcel Details')],
        default => [__('Rides'), route('dashboard.rides.index'), __('Ride Details')],
    };
@endphp
@section('title', $detailLabel)

@section('css')
<style>
    .ride-status {
        font-size: 0.9rem;
        padding: 0.25rem 0.75rem;
        border-radius: 50px;
        font-weight: 600;
    }
    .status-requested { background-color: #e3f2fd; color: #1565c0; }
    .status-accepted { background-color: #fff3e0; color: #ef6c00; }
    .status-en_route { background-color: #fff8e1; color: #ff8f00; }
    .status-arrived { background-color: #e8f5e9; color: #2e7d32; }
    .status-started { background-color: #e8f5e9; color: #1b5e20; }
    .status-completed { background-color: #e8f5e9; color: #1b5e20; }
    .status-cancelled { background-color: #ffebee; color: #c62828; }

    .info-card {
        border-left: 4px solid #4e54c8;
    }
    .info-label {
        font-size: 0.875rem;
        color: #6c757d;
        font-weight: 500;
    }
    .info-value {
        font-size: 1rem;
        color: #212529;
        font-weight: 600;
    }
    #map {
        height: 400px;
        border-radius: 8px;
        margin-bottom: 1rem;
    }
    .map-loading {
        display: flex;
        align-items: center;
        justify-content: center;
        height: 400px;
        background: #f8f9fa;
        border-radius: 8px;
    }
    .address-loading {
        color: #6c757d;
        font-style: italic;
    }
    .extra-charge-badge {
        font-size: 0.75rem;
        padding: 0.2rem 0.5rem;
    }
    .boost-hour-badge {
        background-color: #fff3cd;
        color: #856404;
        border: 1px solid #ffeaa7;
    }
</style>
@endsection

@section('breadcrumb-items')
    <li class="breadcrumb-item"><a href="{{ $listRoute }}">{{ $listLabel }}</a></li>
    <li class="breadcrumb-item active">{{ $detailLabel }}</li>
@endsection

@section('content')
    <div class="container-xxl flex-grow-1 container-p-y">
        <div class="row">
            <div class="col-lg-8">
                <!-- Ride Header -->
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="mb-0">Ride #{{ $ride->id }}</h5>
                            <span class="text-muted">Requested: {{ \Carbon\Carbon::parse($ride->requested_at)->format('M d, Y h:i A') }}</span>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            @if($boostHour)
                            <span class="badge boost-hour-badge" data-bs-toggle="tooltip" data-bs-placement="top"
                                  title="Boost Hour: {{ $boostHour->start }} - {{ $boostHour->end }} ({{ $boostHour->multiplier }}x)">
                                <i class="bx bx-trending-up me-1"></i> {{ $boostHour->multiplier }}x Boost
                            </span>
                            @endif
                            <span class="ride-status status-{{ $ride->status }}">
                                {{ ucfirst(str_replace('_', ' ', $ride->status)) }}
                            </span>
                        </div>
                    </div>
                </div>

                <!-- Location & Route Info -->
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="mb-0">Route Information</h5>
                        <div class="d-flex align-items-center gap-2" id="route-replay-controls">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="replay-route-btn">
                                <i class="bx bx-play"></i> Replay Route
                            </button>
                            <select class="form-select form-select-sm d-none" id="replay-speed" style="width:auto" title="Playback speed">
                                <option value="1">1x</option>
                                <option value="4" selected>4x</option>
                                <option value="10">10x</option>
                            </select>
                            <small class="text-muted d-none" id="replay-timestamp"></small>
                        </div>
                    </div>
                    <div class="card-body">
                        <div class="row mb-4">
                            <div class="col-md-6 mb-3">
                                <div class="info-card p-3 bg-light">
                                    <h6 class="info-label">Pickup Location</h6>
                                    <p class="info-value mb-1" id="pickup-address">
                                        <span class="address-loading">Loading address...</span>
                                    </p>
                                    <small class="text-muted">Coordinates: {{ $ride->pickup_latitude }}, {{ $ride->pickup_longitude }}</small>
                                </div>
                            </div>
                            <div class="col-md-6 mb-3">
                                @if($ride->dropoff_latitude)
                                <div class="info-card p-3 bg-light">
                                    <h6 class="info-label">Dropoff Location</h6>
                                    <p class="info-value mb-1" id="dropoff-address">
                                        <span class="address-loading">Loading address...</span>
                                    </p>
                                    <small class="text-muted">Coordinates: {{ $ride->dropoff_latitude }}, {{ $ride->dropoff_longitude }}</small>
                                </div>
                                @endif
                            </div>
                        </div>

                        <!-- Map Container -->
                        <div id="map" class="mb-4"></div>

                        <div class="row">
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Distance</h6>
                                    <p class="info-value">{{ $ride->distance_km ?? '0.00' }} km</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Duration</h6>
                                    <p class="info-value">{{ $ride->duration_minutes ?? '0' }} minutes</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Vehicle Type</h6>
                                    <p class="info-value">{{ $ride->vehicleType->name ?? 'N/A' }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Request Time</h6>
                                    <p class="info-value">{{ \Carbon\Carbon::parse($ride->requested_at)->format('h:i A') }}</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Batch 1 Part 5 -- parcel-specific fields, null for taxi/food rides --}}
                @if(in_array($ride->ride_type, ['delivery', 'parcel'], true) && $ride->sender_name)
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Parcel Details</h5>
                    </div>
                    <div class="card-body">
                        <div class="row mb-4">
                            <div class="col-md-6 mb-3">
                                <div class="info-card p-3 bg-light">
                                    <h6 class="info-label">Sender</h6>
                                    <p class="info-value mb-1">{{ $ride->sender_name }}</p>
                                    <small class="text-muted">{{ $ride->sender_phone }}</small>
                                </div>
                            </div>
                            <div class="col-md-6 mb-3">
                                <div class="info-card p-3 bg-light">
                                    <h6 class="info-label">Receiver</h6>
                                    <p class="info-value mb-1">{{ $ride->receiver_name }}</p>
                                    <small class="text-muted">{{ $ride->receiver_phone }}</small>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Package Type</h6>
                                    <p class="info-value">{{ $ride->package_type ?? 'N/A' }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Package Size</h6>
                                    <p class="info-value">{{ ucfirst($ride->package_size ?? 'N/A') }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Fee Paid By</h6>
                                    <p class="info-value">{{ ucfirst($ride->delivery_fee_paid_by ?? 'N/A') }}</p>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="text-center p-2">
                                    <h6 class="info-label">Payment</h6>
                                    <p class="info-value">{{ strtoupper($ride->payment_method ?? 'N/A') }} &middot; {{ ucfirst($ride->payment_status ?? 'N/A') }}</p>
                                </div>
                            </div>
                        </div>
                        @if($ride->parcel_notes)
                            <div class="mt-3">
                                <h6 class="info-label">Notes</h6>
                                <p class="info-value">{{ $ride->parcel_notes }}</p>
                            </div>
                        @endif
                    </div>
                </div>
                @endif

                {{-- Review follow-up -- cash-discrepancy flag: the rider's
                     entered amount didn't match the amount actually due.
                     The delivery still completed; this is just for admin
                     awareness/investigation. Lives on the ride row for a
                     parcel, or on the related restaurant_orders row for a
                     food delivery. --}}
                @if($ride->cash_discrepancy_flagged || ($relatedOrder && $relatedOrder->cash_discrepancy_flagged))
                <div class="alert alert-warning d-flex align-items-center" role="alert">
                    <i class="ti ti-alert-triangle me-2"></i>
                    <div>
                        <strong>Cash amount discrepancy flagged.</strong>
                        @if($ride->cash_discrepancy_flagged)
                            Rider entered <strong>{{ \App\Helpers\Helper::formatCurrency($ride->cash_entered_amount) }}</strong>,
                            amount due was <strong>{{ \App\Helpers\Helper::formatCurrency($ride->cash_due_amount) }}</strong>.
                        @else
                            Rider entered <strong>{{ \App\Helpers\Helper::formatCurrency($relatedOrder->cash_entered_amount) }}</strong>,
                            amount due was <strong>{{ \App\Helpers\Helper::formatCurrency($relatedOrder->cash_due_amount) }}</strong>.
                        @endif
                    </div>
                </div>
                @endif

                {{-- Admin actions on a food order: cancel / mark delivered --}}
                @if($relatedOrder && !in_array($relatedOrder->status, ['cancelled', 'delivered', 'completed'], true))
                @can('view delivery')
                <div class="card mb-4 border border-warning">
                    <div class="card-header"><h5 class="mb-0">{{ __('Admin actions') }}</h5></div>
                    <div class="card-body">
                        <form method="POST" action="{{ route('dashboard.delivery.order.cancel', $relatedOrder->id) }}" class="mb-3"
                              onsubmit="return confirm('Cancel order #{{ $relatedOrder->order_number }}? The rider and restaurant will be told.');">
                            @csrf
                            <label class="form-label small mb-1">{{ __('Cancel this order') }}</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="reason" class="form-control" required maxlength="500" placeholder="{{ __('Reason, e.g. customer asked to cancel') }}">
                                <button type="submit" class="btn btn-danger">{{ __('Cancel order') }}</button>
                            </div>
                        </form>
                        @if($ride->driver_id)
                        <form method="POST" action="{{ route('dashboard.delivery.order.override-delivery', $relatedOrder->id) }}"
                              onsubmit="return confirm('Mark order #{{ $relatedOrder->order_number }} as delivered without the delivery code?');">
                            @csrf
                            <label class="form-label small mb-1">{{ __('Mark as delivered (rider could not enter the code)') }}</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="reason" class="form-control" required maxlength="500" placeholder="{{ __('Reason, e.g. customer confirmed by phone') }}">
                                <button type="submit" class="btn btn-success">{{ __('Mark delivered') }}</button>
                            </div>
                        </form>
                        @endif
                    </div>
                </div>
                @endcan
                @endif

                {{-- Parcel: admin can mark delivered (e.g. code locked after 5 wrong tries) --}}
                @if(!$relatedOrder && in_array($ride->ride_type, ['parcel', 'delivery'], true) && $ride->driver_id
                    && !in_array($ride->status, ['completed', 'cancelled'], true))
                @can('view delivery')
                <div class="card mb-4 border border-warning">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0">{{ __('Admin actions') }}</h5>
                        @if($ride->delivery_code_locked)
                            <span class="badge bg-label-danger">{{ __('Delivery code locked after 5 wrong tries') }}</span>
                        @elseif($ride->delivery_code_attempts)
                            <span class="badge bg-label-warning">{{ $ride->delivery_code_attempts }} {{ __('wrong code tries') }}</span>
                        @endif
                    </div>
                    <div class="card-body">
                        @if($ride->delivery_code)
                            <p class="small mb-2">{{ __('Delivery code') }}: <strong style="letter-spacing:3px;">{{ $ride->delivery_code }}</strong></p>
                        @endif
                        <form method="POST" action="{{ route('dashboard.delivery.ride.override-delivery', $ride->id) }}"
                              onsubmit="return confirm('Mark parcel #{{ $ride->id }} as delivered without the delivery code?');">
                            @csrf
                            <label class="form-label small mb-1">{{ __('Mark as delivered (driver could not complete it in the app)') }}</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="reason" class="form-control" required maxlength="500" placeholder="{{ __('Reason, e.g. receiver confirmed by phone') }}">
                                <button type="submit" class="btn btn-success">{{ __('Mark delivered') }}</button>
                            </div>
                            @if($ride->payment_method === 'cod' && $ride->payment_status !== 'collected')
                                <small class="text-muted">{{ __('Cash on delivery: this records the cash as collected by the driver.') }}</small>
                            @endif
                        </form>
                    </div>
                </div>
                @endcan
                @endif

                {{-- Food order items with chosen add-ons (Batch 3 Part 2) --}}
                @if($relatedOrder)
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center">
                        <h5 class="mb-0">Food Order {{ $relatedOrder->order_number }}</h5>
                        <span class="badge bg-label-secondary">{{ ucwords(str_replace('_', ' ', $relatedOrder->status)) }}</span>
                    </div>
                    <div class="card-body">
                        @if($relatedOrder->delivery_code)
                            <div class="alert alert-primary py-2 d-flex justify-content-between align-items-center">
                                <span>{{ __('Delivery code (customer gives this to the rider)') }}</span>
                                <strong style="font-size:1.4rem;letter-spacing:4px;">{{ $relatedOrder->delivery_code }}</strong>
                            </div>
                        @endif
                        @if($relatedOrder->admin_booking_reason)
                            <div class="alert alert-warning py-2 small">
                                <strong>{{ __('Booked manually by') }} {{ \App\Models\User::find($ride->created_by)?->name ?? __('admin') }}:</strong>
                                {{ $relatedOrder->admin_booking_reason }}
                            </div>
                        @endif
                        @include('dashboard.restaurant.restaurants.partials.order-items', ['items' => $relatedOrder->items])
                        <hr>
                        <div class="d-flex justify-content-between small">
                            <span>Food subtotal</span><span>{{ \App\Helpers\Helper::formatCurrency($relatedOrder->subtotal) }}</span>
                        </div>
                        @if ((float) $relatedOrder->discount > 0)
                        <div class="d-flex justify-content-between small">
                            <span>Discount</span><span>-{{ \App\Helpers\Helper::formatCurrency($relatedOrder->discount) }}</span>
                        </div>
                        @endif
                        <div class="d-flex justify-content-between small">
                            <span>Delivery fee</span><span>{{ \App\Helpers\Helper::formatCurrency($relatedOrder->delivery_fee) }}</span>
                        </div>
                        <div class="d-flex justify-content-between fw-bold">
                            <span>Total</span><span>{{ \App\Helpers\Helper::formatCurrency($relatedOrder->total_price) }}</span>
                        </div>
                    </div>
                </div>
                @endif

                <!-- Ride Offers -->
                @if($rideOffers->count() > 0)
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Ride Offers ({{ $rideOffers->count() }})</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Driver</th>
                                        <th>Proposed Price</th>
                                        <th>ETA</th>
                                        <th>Status</th>
                                        <th>Offered At</th>
                                        <th>Note</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rideOffers as $offer)
                                    <tr>
                                        <td>
                                            <div>
                                                <strong>{{ $offer->driver->name ?? 'N/A' }}</strong><br>
                                                <small>{{ $offer->driver->phone ?? '' }}</small>
                                            </div>
                                        </td>
                                        <td>{{ \App\Helpers\Helper::formatCurrency($offer->proposed_price) }}</td>
                                        <td>{{ $offer->eta_minutes }} minutes</td>
                                        <td>
                                            <span class="badge bg-{{ $offer->status == 'accepted' ? 'success' : ($offer->status == 'rejected' ? 'danger' : ($offer->status == 'expired' ? 'warning' : 'info')) }}">
                                                {{ ucfirst($offer->status) }}
                                            </span>
                                        </td>
                                        <td>{{ \Carbon\Carbon::parse($offer->offered_at)->format('M d, Y h:i A') }}</td>
                                        <td>{{ $offer->note ?? '-' }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                @endif

                <!-- Extra Charges -->
                @if($rideExtraCharges->count() > 0)
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Extra Charges ({{ $rideExtraCharges->count() }})</h5>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Charge Type</th>
                                        <th>Description</th>
                                        <th>Amount</th>
                                        <th>Applied At</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rideExtraCharges as $extraCharge)
                                    <tr>
                                        <td>
                                            <span class="badge extra-charge-badge bg-label-{{
                                                $extraCharge->charge_type == 'toll' ? 'info' :
                                                ($extraCharge->charge_type == 'waiting' ? 'warning' :
                                                ($extraCharge->charge_type == 'cleaning' ? 'danger' :
                                                ($extraCharge->charge_type == 'peak_hour' ? 'success' : 'secondary')))
                                            }}">
                                                {{ ucfirst(str_replace('_', ' ', $extraCharge->charge_type)) }}
                                            </span>
                                        </td>
                                        <td>
                                            @php
                                                $descriptions = [
                                                    'toll' => 'Toll road charges',
                                                    'waiting' => 'Waiting time charges',
                                                    'cleaning' => 'Cleaning fee',
                                                    'peak_hour' => 'Peak hour surcharge',
                                                    'night_charge' => 'Night time surcharge',
                                                    'airport' => 'Airport pickup/dropoff fee'
                                                ];
                                            @endphp
                                            {{ $descriptions[$extraCharge->charge_type] ?? 'Additional charge' }}
                                        </td>
                                        <td>{{ \App\Helpers\Helper::formatCurrency($extraCharge->amount) }}</td>
                                        <td>{{ \Carbon\Carbon::parse($extraCharge->created_at)->format('M d, Y h:i A') }}</td>
                                    </tr>
                                    @endforeach
                                </tbody>
                                @if($rideExtraCharges->count() > 0)
                                <tfoot>
                                    <tr>
                                        <td colspan="2" class="text-end"><strong>Total Extra Charges:</strong></td>
                                        <td colspan="2">
                                            <strong>{{ \App\Helpers\Helper::formatCurrency($rideExtraCharges->sum('amount')) }}</strong>
                                        </td>
                                    </tr>
                                </tfoot>
                                @endif
                            </table>
                        </div>
                    </div>
                </div>
                @endif
            </div>

            <div class="col-lg-4">
                <!-- Passenger Information -->
                @php
                    $displayPassengerName = $ride->booking_passenger_name ?: ($ride->passenger->name ?? 'N/A');
                    $displayPassengerPhone = $ride->passenger->phone ?? '';
                    $displayPassengerEmail = $ride->passenger->email ?? 'N/A';
                @endphp
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Passenger Information</h5>
                    </div>
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <div class="avatar avatar-md me-3">
                                <span class="avatar-initial rounded-circle bg-label-primary">
                                    {{ strtoupper(substr($displayPassengerName, 0, 1)) }}
                                </span>
                            </div>
                            <div>
                                <h6 class="mb-0">{{ $displayPassengerName }}</h6>
                                <small>{{ $displayPassengerPhone }}</small>
                            </div>
                        </div>
                        <div class="mb-2">
                            <span class="info-label">Email:</span>
                            <span class="info-value">{{ $displayPassengerEmail }}</span>
                        </div>
                    </div>
                </div>

                <!-- Driver Information -->
                @if($ride->driver)
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Driver Information</h5>
                    </div>
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <div class="avatar avatar-md me-3">
                                <span class="avatar-initial rounded-circle bg-label-success">
                                    {{ substr($ride->driver->name ?? 'D', 0, 1) }}
                                </span>
                            </div>
                            <div>
                                <h6 class="mb-0">{{ $ride->driver->name ?? 'N/A' }}</h6>
                                <small>{{ $ride->driver->phone ?? '' }}</small>
                            </div>
                        </div>
                        <div class="mb-2">
                            <span class="info-label">Email:</span>
                            <span class="info-value">{{ $ride->driver->email ?? 'N/A' }}</span>
                        </div>
                    </div>
                </div>
                @endif

                <!-- Vehicle Type Details -->
                @if($ride->vehicleType)
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Vehicle Details</h5>
                    </div>
                    <div class="card-body">
                        <div class="mb-2">
                            <span class="info-label">Type:</span>
                            <span class="info-value">{{ $ride->vehicleType->name }}</span>
                        </div>
                        @if($ride->vehicleType->seats)
                        <div class="mb-2">
                            <span class="info-label">Seats:</span>
                            <span class="info-value">{{ $ride->vehicleType->seats }}</span>
                        </div>
                        @endif
                        @if($ride->vehicleType->base_fare)
                        <div class="mb-2">
                            <span class="info-label">Base Fare:</span>
                            <span class="info-value">{{ \App\Helpers\Helper::formatCurrency($ride->vehicleType->base_fare) }}</span>
                        </div>
                        @endif
                        @if($ride->vehicleType->first_km_price)
                        <div class="mb-2">
                            <span class="info-label">First KM Price:</span>
                            <span class="info-value">{{ \App\Helpers\Helper::formatCurrency($ride->vehicleType->first_km_price) }}</span>
                        </div>
                        @endif
                        @if($ride->vehicleType->other_km_price)
                        <div class="mb-2">
                            <span class="info-label">Other KM Price:</span>
                            <span class="info-value">{{ \App\Helpers\Helper::formatCurrency($ride->vehicleType->other_km_price) }}</span>
                        </div>
                        @endif
                    </div>
                </div>
                @endif

                <!-- Fare Breakdown -->
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="mb-0">Fare Breakdown</h5>
                    </div>
                    <div class="card-body">
                        <!-- Base Calculation -->
                        @if($ride->distance_km && $ride->vehicleType)
                        <div class="mb-2">
                            <span class="info-label">Base Calculation:</span>
                            <div class="ms-3">
                                @if($ride->vehicleType->base_fare)
                                <div class="d-flex justify-content-between">
                                    <small>Base Fare:</small>
                                    <small>{{ \App\Helpers\Helper::formatCurrency($ride->vehicleType->base_fare) }}</small>
                                </div>
                                @endif
                                @if($ride->vehicleType->first_km_price)
                                <div class="d-flex justify-content-between">
                                    <small>First KM (1km):</small>
                                    <small>{{ \App\Helpers\Helper::formatCurrency($ride->vehicleType->first_km_price) }}</small>
                                </div>
                                @endif
                                @if($ride->distance_km > 1 && $ride->vehicleType->other_km_price)
                                <div class="d-flex justify-content-between">
                                    <small>Additional {{ number_format($ride->distance_km - 1, 2) }} km:</small>
                                    <small>{{ \App\Helpers\Helper::formatCurrency(($ride->distance_km - 1) * $ride->vehicleType->other_km_price) }}</small>
                                </div>
                                @endif
                            </div>
                        </div>
                        @endif

                        <div class="d-flex justify-content-between mb-2">
                            <span class="info-label">Subtotal:</span>
                            <span class="info-value">{{ \App\Helpers\Helper::formatCurrency($ride->subtotal) }}</span>
                        </div>

                        <!-- Boost Hour Multiplier -->
                        @if($boostHour)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="info-label">
                                Boost Hour ({{ $boostHour->multiplier }}x):
                                <small class="text-muted d-block">{{ $boostHour->start }} - {{ $boostHour->end }}</small>
                            </span>
                            <span class="info-value text-warning">
                                × {{ $boostHour->multiplier }}
                            </span>
                        </div>
                        @endif

                        @if($ride->discount_amount > 0)
                        <div class="d-flex justify-content-between mb-2">
                            <span class="info-label">Discount:</span>
                            <span class="info-value text-danger">-{{ \App\Helpers\Helper::formatCurrency($ride->discount_amount) }}</span>
                        </div>
                        @endif

                        <!-- Extra Charges Summary -->
                        @if($rideExtraCharges->count() > 0)
                        <div class="mb-2">
                            <span class="info-label">Extra Charges:</span>
                            <div class="ms-3">
                                @foreach($rideExtraCharges as $extraCharge)
                                <div class="d-flex justify-content-between">
                                    <small>{{ ucfirst(str_replace('_', ' ', $extraCharge->charge_type)) }}:</small>
                                    <small>+{{ \App\Helpers\Helper::formatCurrency($extraCharge->amount) }}</small>
                                </div>
                                @endforeach
                                <div class="d-flex justify-content-between">
                                    <small><strong>Total Extra:</strong></small>
                                    <small><strong>+{{ \App\Helpers\Helper::formatCurrency($rideExtraCharges->sum('amount')) }}</strong></small>
                                </div>
                            </div>
                        </div>
                        @endif

                        <hr>
                        <div class="d-flex justify-content-between">
                            <span class="info-label fw-bold">Total Fare:</span>
                            <span class="info-value fw-bold fs-5">{{ \App\Helpers\Helper::formatCurrency($ride->total_fare) }}</span>
                        </div>

                        @if($ride->promoCode)
                        <hr class="my-2">
                        <div class="mt-2">
                            <span class="info-label">Promo Code:</span>
                            <span class="badge bg-label-info">{{ $ride->promoCode->code }}</span>
                            <small class="d-block text-muted">{{ $ride->promoCode->name }} ({{ $ride->promoCode->discount_percentage }}% off)</small>
                        </div>
                        @endif
                    </div>
                </div>

                <!-- Ride Timeline -->
                <div class="card">
                    <div class="card-header">
                        <h5 class="mb-0">Ride Timeline</h5>
                    </div>
                    <div class="card-body">
                        <div class="timeline">
                            <div class="timeline-item">
                                <div class="timeline-marker bg-primary"></div>
                                <div class="timeline-content">
                                    <h6 class="mb-0">Requested</h6>
                                    <small class="text-muted">{{ \Carbon\Carbon::parse($ride->requested_at)->format('M d, Y h:i A') }}</small>
                                </div>
                            </div>

                            @if($ride->accepted_at)
                            <div class="timeline-item">
                                <div class="timeline-marker bg-success"></div>
                                <div class="timeline-content">
                                    <h6 class="mb-0">Accepted</h6>
                                    <small class="text-muted">{{ \Carbon\Carbon::parse($ride->accepted_at)->format('M d, Y h:i A') }}</small>
                                </div>
                            </div>
                            @endif

                            @if($ride->started_at)
                            <div class="timeline-item">
                                <div class="timeline-marker bg-info"></div>
                                <div class="timeline-content">
                                    <h6 class="mb-0">Started</h6>
                                    <small class="text-muted">{{ \Carbon\Carbon::parse($ride->started_at)->format('M d, Y h:i A') }}</small>
                                </div>
                            </div>
                            @endif

                            @if($ride->completed_at)
                            <div class="timeline-item">
                                <div class="timeline-marker bg-success"></div>
                                <div class="timeline-content">
                                    <h6 class="mb-0">Completed</h6>
                                    <small class="text-muted">{{ \Carbon\Carbon::parse($ride->completed_at)->format('M d, Y h:i A') }}</small>
                                </div>
                            </div>
                            @endif

                            @if($ride->cancelled_at)
                            <div class="timeline-item">
                                <div class="timeline-marker bg-danger"></div>
                                <div class="timeline-content">
                                    <h6 class="mb-0">Cancelled</h6>
                                    <small class="text-muted">{{ \Carbon\Carbon::parse($ride->cancelled_at)->format('M d, Y h:i A') }}</small>
                                    @if($ride->cancel_reason)
                                    <p class="mb-0"><small>Reason: {{ $ride->cancel_reason }}</small></p>
                                    @endif
                                    @if($ride->status_updated_by_role === 'admin' && $ride->statusUpdatedBy)
                                    <p class="mb-0"><small>Cancelled by admin: {{ $ride->statusUpdatedBy->name }}</small></p>
                                    @elseif($ride->status_updated_by_role === 'passenger')
                                    <p class="mb-0"><small>Cancelled by the passenger</small></p>
                                    @elseif($ride->status_updated_by_role === 'driver')
                                    <p class="mb-0"><small>Cancelled by the driver</small></p>
                                    @endif
                                </div>
                            </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('script')
<script src="https://maps.googleapis.com/maps/api/js?key={{ config('services.google_maps.key') }}"></script>
<script>
    $(document).ready(function() {
        // Initialize tooltips
        var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
        var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl)
        });

        // Add timeline styling
        const style = document.createElement('style');
        style.textContent = `
            .timeline {
                position: relative;
                padding-left: 20px;
            }
            .timeline-item {
                position: relative;
                padding-bottom: 20px;
            }
            .timeline-marker {
                position: absolute;
                left: -26px;
                top: 0;
                width: 12px;
                height: 12px;
                border-radius: 50%;
                border: 2px solid white;
                box-shadow: 0 0 0 3px var(--bs-primary);
            }
            .timeline-content {
                padding-left: 10px;
            }
            .timeline-item:not(:last-child):before {
                content: '';
                position: absolute;
                left: -20px;
                top: 12px;
                bottom: 0;
                width: 2px;
                background-color: #e0e0e0;
            }
            .timeline-marker.bg-primary { box-shadow: 0 0 0 3px var(--bs-primary); }
            .timeline-marker.bg-success { box-shadow: 0 0 0 3px var(--bs-success); }
            .timeline-marker.bg-info { box-shadow: 0 0 0 3px var(--bs-info); }
            .timeline-marker.bg-danger { box-shadow: 0 0 0 3px var(--bs-danger); }
        `;
        document.head.appendChild(style);

        // Ride coordinates
        const rideData = {
            pickup: {
                lat: {{ $ride->pickup_latitude }},
                lng: {{ $ride->pickup_longitude }}
            },
            @if($ride->dropoff_latitude)
            dropoff: {
                lat: {{ $ride->dropoff_latitude }},
                lng: {{ $ride->dropoff_longitude }}
            }
            @endif
        };

        // Initialize map
        let map;
        let pickupMarker, dropoffMarker;

        // Simple colored-circle marker icon (SVG data URI) -- replaces
        // Leaflet's divIcon; kept deliberately plain (no inner glyph) since
        // classic google.maps.Marker icons are images, not arbitrary HTML.
        function circleIcon(color) {
            const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24">` +
                `<circle cx="12" cy="12" r="9" fill="${color}" stroke="white" stroke-width="3"/></svg>`;
            return {
                url: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg),
                scaledSize: new google.maps.Size(24, 24),
                anchor: new google.maps.Point(12, 12),
            };
        }

        function initMap() {
            // Calculate center point
            let centerLat, centerLng;
            if (rideData.dropoff) {
                centerLat = (rideData.pickup.lat + rideData.dropoff.lat) / 2;
                centerLng = (rideData.pickup.lng + rideData.dropoff.lng) / 2;
            } else {
                centerLat = rideData.pickup.lat;
                centerLng = rideData.pickup.lng;
            }

            map = new google.maps.Map(document.getElementById('map'), {
                center: { lat: centerLat, lng: centerLng },
                zoom: 13,
            });

            // Add pickup marker
            pickupMarker = new google.maps.Marker({
                position: { lat: rideData.pickup.lat, lng: rideData.pickup.lng },
                map: map,
                icon: circleIcon('#4e54c8'),
            });
            const pickupInfoWindow = new google.maps.InfoWindow({ content: '<strong>Pickup Location</strong>' });
            pickupMarker.addListener('click', () => pickupInfoWindow.open(map, pickupMarker));

            // Add dropoff marker if exists
            if (rideData.dropoff) {
                dropoffMarker = new google.maps.Marker({
                    position: { lat: rideData.dropoff.lat, lng: rideData.dropoff.lng },
                    map: map,
                    icon: circleIcon('#dc3545'),
                });
                const dropoffInfoWindow = new google.maps.InfoWindow({ content: '<strong>Dropoff Location</strong>' });
                dropoffMarker.addListener('click', () => dropoffInfoWindow.open(map, dropoffMarker));

                // Draw dashed line between points
                new google.maps.Polyline({
                    path: [
                        { lat: rideData.pickup.lat, lng: rideData.pickup.lng },
                        { lat: rideData.dropoff.lat, lng: rideData.dropoff.lng },
                    ],
                    strokeOpacity: 0,
                    icons: [{
                        icon: { path: 'M 0,-1 0,1', strokeOpacity: 1, strokeColor: '#4e54c8', scale: 3 },
                        offset: '0',
                        repeat: '12px',
                    }],
                    map: map,
                });

                // Fit bounds to show both markers
                const bounds = new google.maps.LatLngBounds();
                bounds.extend({ lat: rideData.pickup.lat, lng: rideData.pickup.lng });
                bounds.extend({ lat: rideData.dropoff.lat, lng: rideData.dropoff.lng });
                map.fitBounds(bounds, 50);
            } else {
                // Zoom to pickup if no dropoff
                map.setCenter({ lat: rideData.pickup.lat, lng: rideData.pickup.lng });
                map.setZoom(15);
            }
        }

        // Route Replay -- draws the driver's actual GPS breadcrumb path
        // (ride_location_pings, fetched on demand) as a solid polyline,
        // separate from the dashed pickup-to-dropoff line above, and
        // animates a marker along it.
        const routePingsUrl = '{{ route('dashboard.rides.route-pings', $ride->id) }}';
        let routePings = null;
        let routePolyline = null;
        let replayMarker = null;
        let replayFrame = null;      // requestAnimationFrame handle
        let replaySegment = 0;       // index of the ping we're travelling FROM
        let replaySegmentStart = 0;  // performance.now() when this segment began
        let replaySegmentElapsed = 0; // ms already played into this segment (for pause/resume)
        const MIN_SEGMENT_MS = 150;  // floor so back-to-back pings still visibly move
        const MAX_SEGMENT_MS = 2500; // ceiling so a long gap between pings doesn't stall playback

        // Marker color is deliberately different from the route line color
        // (route is green) so the two are never confused at a glance.
        function carIcon(heading) {
            const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" style="transform:rotate(${heading || 0}deg)">` +
                `<path d="M12 2 L19 20 L12 16 L5 20 Z" fill="#fd7e14" stroke="white" stroke-width="1"/></svg>`;
            return {
                url: 'data:image/svg+xml;charset=UTF-8,' + encodeURIComponent(svg),
                scaledSize: new google.maps.Size(28, 28),
                anchor: new google.maps.Point(14, 14),
            };
        }

        function lerp(a, b, t) {
            return a + (b - a) * t;
        }

        function segmentDurationMs(fromPing, toPing, speed) {
            const realMs = new Date(toPing.ts) - new Date(fromPing.ts);
            const scaled = (realMs > 0 ? realMs : 1000) / speed;
            return Math.min(Math.max(scaled, MIN_SEGMENT_MS), MAX_SEGMENT_MS);
        }

        function stopReplay() {
            if (replayFrame) {
                cancelAnimationFrame(replayFrame);
                replayFrame = null;
            }
            $('#replay-route-btn i').removeClass('bx-pause').addClass('bx-play');
        }

        function animateSegment(now) {
            if (!routePings || replaySegment >= routePings.length - 1) {
                stopReplay();
                return;
            }

            const speed = parseInt($('#replay-speed').val(), 10) || 4;
            const from = routePings[replaySegment];
            const to = routePings[replaySegment + 1];
            const duration = segmentDurationMs(from, to, speed);
            const elapsed = replaySegmentElapsed + (now - replaySegmentStart);
            const t = Math.min(elapsed / duration, 1);

            const pos = {
                lat: lerp(from.lat, to.lat, t),
                lng: lerp(from.lng, to.lng, t),
            };
            replayMarker.setPosition(pos);
            replayMarker.setIcon(carIcon(to.heading ?? from.heading));
            $('#replay-timestamp').text(new Date(lerp(new Date(from.ts).getTime(), new Date(to.ts).getTime(), t)).toLocaleTimeString());

            if (t >= 1) {
                replaySegment++;
                replaySegmentStart = now;
                replaySegmentElapsed = 0;
            }

            replayFrame = requestAnimationFrame(animateSegment);
        }

        function startReplay() {
            if (!routePings || routePings.length < 2) return;
            if (replaySegment >= routePings.length - 1) {
                replaySegment = 0;
                replaySegmentElapsed = 0;
            }
            replaySegmentStart = performance.now();
            replayFrame = requestAnimationFrame(animateSegment);
            $('#replay-route-btn i').removeClass('bx-play').addClass('bx-pause');
        }

        // Pausing mid-segment needs to remember how far into it we were,
        // since resuming just restarts requestAnimationFrame from "now".
        function pauseReplay() {
            if (replayFrame) {
                replaySegmentElapsed += performance.now() - replaySegmentStart;
            }
            stopReplay();
        }

        function loadRoutePings() {
            $('#replay-route-btn').prop('disabled', true);
            fetch(routePingsUrl)
                .then(res => res.json())
                .then(data => {
                    routePings = data.pings || [];
                    $('#replay-route-btn').prop('disabled', false);

                    if (!routePings.length) {
                        $('#replay-route-btn').prop('disabled', true).text('No GPS data recorded for this ride');
                        return;
                    }

                    const path = routePings.map(p => ({ lat: p.lat, lng: p.lng }));
                    routePolyline = new google.maps.Polyline({
                        path: path,
                        strokeColor: '#198754',
                        strokeOpacity: 0.9,
                        strokeWeight: 4,
                        map: map,
                    });

                    const bounds = new google.maps.LatLngBounds();
                    path.forEach(pt => bounds.extend(pt));
                    map.fitBounds(bounds, 50);

                    replayMarker = new google.maps.Marker({
                        position: path[0],
                        map: map,
                        icon: carIcon(routePings[0].heading),
                    });

                    $('#replay-speed, #replay-timestamp').removeClass('d-none');
                    $('#replay-route-btn').html('<i class="bx bx-pause"></i> Pause Replay');
                    startReplay();
                })
                .catch(() => {
                    $('#replay-route-btn').prop('disabled', true).text('Failed to load route data');
                });
        }

        $('#replay-route-btn').on('click', function () {
            if (routePings === null) {
                loadRoutePings();
                return;
            }
            if (replayFrame) {
                pauseReplay();
                $(this).html('<i class="bx bx-play"></i> Resume Replay');
            } else {
                startReplay();
                $(this).html('<i class="bx bx-pause"></i> Pause Replay');
            }
        });

        $('#replay-speed').on('change', function () {
            if (replayFrame) {
                pauseReplay();
                startReplay();
            }
        });

        // Function to reverse geocode coordinates
        async function reverseGeocode(lat, lng) {
            try {
                const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${lat}&lon=${lng}&zoom=18&addressdetails=1`);
                const data = await response.json();

                if (data && data.display_name) {
                    return data.display_name;
                }
                return 'Address not found';
            } catch (error) {
                console.error('Geocoding error:', error);
                return 'Unable to fetch address';
            }
        }

        // Update addresses on page load
        async function updateAddresses() {
            // Get pickup address
            const pickupAddress = await reverseGeocode(rideData.pickup.lat, rideData.pickup.lng);
            document.getElementById('pickup-address').innerHTML = pickupAddress;

            // Get dropoff address if exists
            if (rideData.dropoff) {
                const dropoffAddress = await reverseGeocode(rideData.dropoff.lat, rideData.dropoff.lng);
                document.getElementById('dropoff-address').innerHTML = dropoffAddress;
            } else {
                document.getElementById('dropoff-address').innerHTML = 'No dropoff location specified';
            }
        }

        // Initialize map and addresses
        initMap();
        updateAddresses();
    });
</script>
@endsection
