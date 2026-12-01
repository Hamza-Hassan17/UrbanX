<?php

use App\Models\Restaurant;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\RideOffer;
use App\Models\SupportRequest;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
|
| Here you may register all of the event broadcasting channels that your
| application supports. The given channel authorization callbacks are
| used to check if an authenticated user can listen to the channel.
|
*/

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/**
 * A driver's own inbox for push-based "new ride requested" notifications
 * (NewRideRequested). Strictly the owning driver -- never shared, since two
 * drivers being offered the same ride happens via separate broadcasts, one
 * per eligible driver, not a shared pool channel.
 */
Broadcast::channel('driver.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

/**
 * The admin panel notification bell -- strictly the owning user's own
 * notifications channel.
 */
Broadcast::channel('notifications.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('restaurant-orders.{restaurantId}', function ($user, $restaurantId) {
    return Restaurant::whereKey($restaurantId)->where('user_id', $user->id)->exists();
});

/**
 * Carries the customer's order status, the restaurant's own order, and (once
 * assigned) the delivery rider's name/phone/rating -- PII, so only the four
 * parties actually involved may subscribe: the customer who placed it, the
 * restaurant owner fulfilling it, the rider assigned to deliver it, and staff
 * roles that need dashboard visibility into all orders.
 */
Broadcast::channel('restaurant-order.{orderId}', function ($user, $orderId) {
    $order = RestaurantOrder::with('restaurant')->find($orderId);

    if (!$order) {
        return false;
    }

    if ((int) $order->customer_id === (int) $user->id) {
        return true;
    }

    if ($order->restaurant && (int) $order->restaurant->user_id === (int) $user->id) {
        return true;
    }

    if ($order->ride_id) {
        $ride = Ride::find($order->ride_id);
        if ($ride && (int) $ride->driver_id === (int) $user->id) {
            return true;
        }
    }

    return $user->hasRole(['admin', 'super-admin', 'dispatcher']);
});

/**
 * Carries the ride's live status (and, once assigned, driver_id) for the
 * passenger to watch while requesting/riding. Restricted to the passenger,
 * the assigned driver, and staff roles.
 */
Broadcast::channel('ride.{rideId}', function ($user, $rideId) {
    $ride = Ride::find($rideId);

    if (!$ride) {
        return false;
    }

    if ((int) $ride->passenger_id === (int) $user->id) {
        return true;
    }

    if ($ride->driver_id && (int) $ride->driver_id === (int) $user->id) {
        return true;
    }

    return $user->hasRole(['admin', 'super-admin', 'dispatcher']);
});

/**
 * Carries one specific offer's outcome (accepted/rejected/superseded) --
 * this is the offering driver's own result, not something every subscriber
 * to the ride needs. Restricted to the driver who made the offer, the ride's
 * passenger (so they can see who's responding), and staff roles.
 */
Broadcast::channel('ride-offer.{offerId}', function ($user, $offerId) {
    $offer = RideOffer::with('ride')->find($offerId);

    if (!$offer) {
        return false;
    }

    if ((int) $offer->driver_id === (int) $user->id) {
        return true;
    }

    if ($offer->ride && (int) $offer->ride->passenger_id === (int) $user->id) {
        return true;
    }

    return $user->hasRole(['admin', 'super-admin', 'dispatcher']);
});

/**
 * Admin-panel-wide live feed (currently: new support requests). Gated on the
 * actual permission rather than a fixed role list, since who should see this
 * is a permission concern (support-request visibility), not a role concern.
 */
Broadcast::channel('admin.live', function ($user) {
    return $user->can('view support requests');
});

Broadcast::channel('dispatch-dashboard', function ($user) {
    return $user->canAny(['view custom rides', 'view delivery', 'view live tracking']);
});

Broadcast::channel('staff-chat', fn ($user) => $user->canUseStaffChat());

/**
 * One driver's support thread -- the driver who opened it, plus anyone with
 * permission to handle support requests. Unlike ride.{id}'s three-way split,
 * there's no "assigned agent" concept here (any admin/operator can respond),
 * so the same permission check covers every staff subscriber.
 */
Broadcast::channel('support-request.{id}', function ($user, $id) {
    $supportRequest = SupportRequest::find($id);

    if (!$supportRequest) {
        return false;
    }

    if ((int) $supportRequest->driver_id === (int) $user->id) {
        return true;
    }

    return $user->can('view support requests');
});

/**
 * A passenger's own inbox for nearby-drivers previews while browsing the
 * "choose a trip" screen, before any ride exists -- strictly the owning
 * passenger, same pattern as driver.{id}.
 */
Broadcast::channel('rider.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
