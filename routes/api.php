<?php

use App\Http\Controllers\API\Auth\LoginController;
use App\Http\Controllers\API\Auth\LogoutController;
use App\Http\Controllers\API\Auth\RegisterController;
use App\Http\Controllers\API\Frontend\ChauffersController;
use App\Http\Controllers\API\Frontend\ComplainController;
use App\Http\Controllers\API\Frontend\Customer\RideController;
use App\Http\Controllers\API\Frontend\Driver\RideController as DriverRideController;
use App\Http\Controllers\API\Frontend\DriverDetailsController;
use App\Http\Controllers\API\Frontend\NotificationController;
use App\Http\Controllers\API\Frontend\ProfileController;
use App\Http\Controllers\API\Frontend\Restaurant\AccountController;
use App\Http\Controllers\API\Frontend\Restaurant\CustomerController;
use App\Http\Controllers\API\Frontend\Restaurant\DeliveryController;
use App\Http\Controllers\API\Frontend\Restaurant\RestaurantController;
use App\Http\Controllers\API\Frontend\Driver\SupportController as DriverSupportController;
use App\Http\Controllers\API\Frontend\TermsController;
use App\Http\Controllers\Dashboard\HomeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

//Terms & Conditions -- public, no auth needed (shown on the signup screen
//before an account exists, and again right after login).
Route::get('/terms-and-conditions', [TermsController::class, 'current']);

Route::middleware(['auth:sanctum', 'terms.accepted'])->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::post('/logout', [LogoutController::class, 'logout']);

    //Resent OTP API
    Route::get('/resend-otp', [LoginController::class, 'resend_otp']);
    Route::post('/otp-verification', [LoginController::class, 'verify_otp']);

    //Terms & Conditions -- accept the current version (exempt from the
    //terms.accepted gate itself, obviously, see EnsureTermsAccepted)
    Route::post('/terms-and-conditions/accept', [TermsController::class, 'accept']);

    //Notifications API
    Route::get('/notifications', [NotificationController::class, 'getUserNotifications']);

    //Profile API
    Route::get('/profile', [ProfileController::class, 'getUserProfile']);
    Route::post('/profile/update', [ProfileController::class, 'updateUserProfile']);
    Route::post('/password/update', [ProfileController::class, 'updateUserPassword']);
    Route::post('/device/fcm-token', [ProfileController::class, 'updateFcmToken']);

    // Meezan hosted checkout: the client only receives the bank form URL;
    // payment confirmation and financial ledger changes remain server-side.
    Route::post('/payments/meezan/start', [\App\Http\Controllers\API\Frontend\MeezanPaymentController::class, 'start']);
    Route::post('/payments/meezan/{attemptId}/verify', [\App\Http\Controllers\API\Frontend\MeezanPaymentController::class, 'verify'])->whereNumber('attemptId');

    //Complain API
    Route::get('/get-complains', [ComplainController::class, 'getComplains']);
    Route::post('/submit-complain', [ComplainController::class, 'submitComplain']);

    //Ride Live Tracking (rider or assigned driver) -- REST fallback when the socket is disconnected
    Route::get('/rides/{id}/live', [DriverRideController::class, 'liveStatus']);

    //Driver Routes
    Route::group(['prefix' => 'driver'], function () {
        //Driver Vehicle
        Route::get('/vehicle', [DriverDetailsController::class, 'getVehicleDetails']);
        Route::post('/vehicle/update', [DriverDetailsController::class, 'updateVehicleDetails']);

        //Driver License
        Route::get('/license', [DriverDetailsController::class, 'getLicenseDetails']);
        Route::post('/license/update', [DriverDetailsController::class, 'updateLicenseDetails']);

        //Driver Personal Information
        Route::get('/personal-information', [DriverDetailsController::class, 'getPersonalInformation']);
        Route::post('/personal-information/update', [DriverDetailsController::class, 'updatePersonalInformation']);

        //Driver CNIC
        Route::get('/cnic', [DriverDetailsController::class, 'getCNICDetails']);
        Route::post('/cnic/update', [DriverDetailsController::class, 'updateCNICDetails']);

        //Driver Selfie
        Route::post('/selfie/update', [DriverDetailsController::class, 'updateSelfie']);

        //Driver Verification (KYC)
        Route::post('/verification/submit', [DriverDetailsController::class, 'submitVerification']);
        Route::get('/verification/status', [DriverDetailsController::class, 'getVerificationStatus']);
        Route::get('/documents', [DriverDetailsController::class, 'getDocuments']);

        //Ride Offers
        Route::get('/get-rides', [DriverRideController::class, 'getLatestRides']);
        Route::get('/get-single-ride/{ride_id}', [DriverRideController::class, 'getSingleRideDetails']);
        Route::post('/offer-ride', [DriverRideController::class, 'OfferToRide']);
        Route::post('/accept-ride', [DriverRideController::class, 'acceptRide']);
        Route::post('/update-ride-status', [DriverRideController::class, 'updateRideStatus']);
        Route::post('/parcel-receiver-unreachable', [DriverRideController::class, 'markParcelReceiverUnreachable']);
        Route::post('/confirm-parcel-cash-collected', [DriverRideController::class, 'confirmParcelCashCollected']);
        Route::get('/earnings', [DriverRideController::class, 'earnings']);
        Route::get('/settlement-requests', [\App\Http\Controllers\API\Frontend\SettlementRequestController::class, 'index']);
        Route::post('/settlement-requests', [\App\Http\Controllers\API\Frontend\SettlementRequestController::class, 'store']);
        Route::get('/get-ride-details/{ride_id}', [DriverRideController::class, 'getRideDetails']);
        Route::get('/get-current-ride', [DriverRideController::class, 'getCurrentRide']);

        //Driver Ride History
        Route::get('/ride-history', [DriverRideController::class, 'getRideHistory']);
        Route::get('/ride/{id}/receipt-pdf', [DriverRideController::class, 'downloadRideReceipt']);

        //Status Update
        Route::post('/update-status', [DriverDetailsController::class, 'updateDriverStatus']);

        // Batch 3 Part 4 -- online/offline (separate from busy/available)
        Route::post('/go-online', [DriverDetailsController::class, 'goOnline']);
        Route::post('/go-offline', [DriverDetailsController::class, 'goOffline']);
        Route::get('/online-status', [DriverDetailsController::class, 'getOnlineStatus']);

        //Ride reject
        Route::post('/reject-ride', [DriverRideController::class, 'rejectRide']);

        //Live GPS ping (taxi rides) -- call every ~15-30s while en_route/started
        Route::post('/location/ping', [DriverRideController::class, 'pingLocation']);
        Route::post('/ride/stop/arrived', [DriverRideController::class, 'markStopArrived']);

        //Support Requests -- driver can't send messages until an admin approves the request
        Route::post('/support/request', [DriverSupportController::class, 'store']);
        Route::get('/support/requests', [DriverSupportController::class, 'index']);
        Route::get('/support/requests/{id}/messages', [DriverSupportController::class, 'messages']);
        Route::post('/support/requests/{id}/messages', [DriverSupportController::class, 'sendMessage']);
    });

    //Customer Routes
    Route::group(['prefix' => 'customer'], function () {
        //Customer Personal Information
        route::post('/request-ride', [RideController::class, 'requestRide']);
        route::post('/book-parcel', [RideController::class, 'bookParcel']);
        route::post('/quote-parcel-fee', [RideController::class, 'quoteParcelFee']);
        route::post('/calculate-distance-fare', [RideController::class, 'calculateDistanceFare']);
        route::post('/get-vehicle-types', [RideController::class, 'getVehicleTypes']);
        route::post('/nearby-drivers/watch', [RideController::class, 'watchNearbyDrivers']);
        route::post('/nearby-drivers/unwatch', [RideController::class, 'unwatchNearbyDrivers']);
        route::post('/apply-promo-code', [RideController::class, 'promoCodeApply']);
        route::post('/get-ride-offers', [RideController::class, 'rideOffers']);
        route::post('/accept-ride-offer', [RideController::class, 'acceptRideOffer']);
        route::post('/ride-extra-charge', [RideController::class, 'extraChargeRide']);
        route::post('/reject-ride-offer', [RideController::class, 'rejectRideOffer']);
        route::post('/expire-ride-offer', [RideController::class, 'expireRideOffer']);
        route::post('/cancel-ride', [RideController::class, 'cancelRide']);
        // Batch 3 Part 6 -- retry a no_driver_found ride/parcel (setting is Off by default)
        route::post('/retry-dispatch', [RideController::class, 'retryDispatch']);
        route::post('/post-review', [RideController::class, 'postReview']);
        route::get('/get-ride-history', [RideController::class, 'getRideHistory']);
    });

    //Chauffeurs Routes
    Route::group(['prefix' => 'chauffeurs'], function () {
        //Driver Vehicle
        Route::get('/home', [ChauffersController::class, 'getHomeData']);
        Route::get('/get-vehicles/{brand?}', [ChauffersController::class, 'getVehicles']);
        Route::get('/get-vehicle-details/{vehicle_id}', [ChauffersController::class, 'getVehicleDetails']);
        Route::post('/booking', [ChauffersController::class, 'createBooking']);
        Route::post('/transaction', [ChauffersController::class, 'createTransaction']);
        Route::get('/download-receipt/{booking_id}', [ChauffersController::class, 'downloadReceipt']);
        Route::get('/get-booking-history', [ChauffersController::class, 'getBookingHistory']);
        Route::get('/favourite-vehicles', [ChauffersController::class, 'getFavouriteVehicles']);
        Route::get('/add-to-favourite/{vehicle_id}', [ChauffersController::class, 'addToFavourite']);
    });

    //Restaurant Routes
    Route::group(['prefix' => 'restaurant'], function () {
        Route::get('/home', [RestaurantController::class, 'getHomeData']);

        Route::get('/shop', [RestaurantController::class, 'getShopDetails']);
        Route::post('/shop/update', [RestaurantController::class, 'updateShopDetails']);

        Route::get('/menus', [RestaurantController::class, 'getMenus']);
        Route::post('/menu/add', [RestaurantController::class, 'addMenu']);
        Route::post('/menu/update/{menu_id}', [RestaurantController::class, 'updateMenu']);

        Route::get('/menu-items', [RestaurantController::class, 'getMenuItems']);
        Route::post('/menu-item/add', [RestaurantController::class, 'addMenuItem']);
        Route::post('/menu-item/update/{item_id}', [RestaurantController::class, 'updateMenuItem']);

        // Batch 3 Part 2 -- add-on option groups/options and out-of-stock toggles
        Route::get('/menu-item/{item_id}/option-groups', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'index']);
        Route::post('/menu-item/{item_id}/option-group/add', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'storeGroup']);
        Route::post('/menu-item/{item_id}/toggle-availability', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'toggleItemAvailability']);
        Route::post('/option-group/update/{group_id}', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'updateGroup']);
        Route::post('/option-group/delete/{group_id}', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'destroyGroup']);
        Route::post('/option-group/{group_id}/option/add', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'storeOption']);
        Route::post('/option/update/{option_id}', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'updateOption']);
        Route::post('/option/delete/{option_id}', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'destroyOption']);
        Route::post('/option/{option_id}/toggle-availability', [\App\Http\Controllers\API\Frontend\Restaurant\MenuOptionController::class, 'toggleOptionAvailability']);

        Route::get('/orders', [RestaurantController::class, 'getOrders']);
        Route::get('/order-details/{order_id}', [RestaurantController::class, 'getOrderDetails']);
        Route::post('/order/{order_id}/accept', [RestaurantController::class, 'acceptOrder']);
        Route::post('/order/{order_id}/extend-prep', [RestaurantController::class, 'extendPrepTime']);
        Route::post('/order/{order_id}/reject', [RestaurantController::class, 'rejectOrder']);
        Route::post('/order/{order_id}/cancel', [RestaurantController::class, 'cancelOrder']);
        Route::post('/order/{order_id}/status', [RestaurantController::class, 'updateOrderStatus']);

        Route::get('/toggle-status', [RestaurantController::class, 'toggleStatus']);
        Route::post('/toggle-auto-accept', [RestaurantController::class, 'toggleAutoAccept']);
        Route::post('/verification/submit', [RestaurantController::class, 'submitVerificationDocuments']);
        Route::get('/verification/status', [RestaurantController::class, 'getVerificationStatus']);

        // Partner app: Reports, Help & Support (support chat shared with riders/drivers)
        Route::get('/reports', [\App\Http\Controllers\API\Frontend\Restaurant\PartnerReportController::class, 'reports']);
        Route::get('/help', [\App\Http\Controllers\API\Frontend\Restaurant\PartnerReportController::class, 'help']);
        Route::post('/support/request', [DriverSupportController::class, 'store']);
        Route::get('/support/requests', [DriverSupportController::class, 'index']);
        Route::get('/support/requests/{id}/messages', [DriverSupportController::class, 'messages']);
        Route::post('/support/requests/{id}/messages', [DriverSupportController::class, 'sendMessage']);

        Route::group(['prefix' => 'customer'], function () {
            Route::get('/home', [CustomerController::class, 'getHomeData']);
            Route::get('/home-v2', [\App\Http\Controllers\API\Frontend\Restaurant\HomeFeedController::class, 'home']);
            Route::get('/explore', [\App\Http\Controllers\API\Frontend\Restaurant\HomeFeedController::class, 'explore']);
            Route::get('/categories', [CustomerController::class, 'getCategories']);
            Route::get('/categories/search', [CustomerController::class, 'getCategories']);
            Route::get('/support-info', [CustomerController::class, 'getSupportInfo']);
            Route::get('/restaurants/{category?}', [CustomerController::class, 'getRestaurants']);
            Route::post('/search', [CustomerController::class, 'searchRestaurants']);
            Route::get('/restaurant-details/{restaurant_id}', [CustomerController::class, 'getRestaurantDetails']);
            Route::get('/menu-items/{menu_id}', [CustomerController::class, 'getMenuItems']);
            Route::get('/menu-item-details/{item_id}', [CustomerController::class, 'getMenuItemDetails']);
            Route::post('/add-to-cart', [CustomerController::class, 'addToCart']);
            Route::get('/carts', [CustomerController::class, 'getCarts']);
            Route::post('/delete-cart-item', [CustomerController::class, 'deleteCartItem']);
            Route::get('/cart-details/{cart_id}', [CustomerController::class, 'getCartDetails']);
            Route::get('/get-vouchers', [CustomerController::class, 'getVouchers']);
            Route::post('/apply-voucher', [CustomerController::class, 'applyVoucher']);
            Route::post('/place-order', [CustomerController::class, 'placeOrder']);
            Route::post('/cancel-order/{order_id}', [CustomerController::class, 'cancelOrder']);
            Route::get('/orders', [CustomerController::class, 'getOrders']);
            Route::get('/order-details/{order_id}', [CustomerController::class, 'getOrderDetails']);
            Route::post('/post-review', [CustomerController::class, 'postReview']);
            Route::get('/pending-rating', [\App\Http\Controllers\API\Frontend\Restaurant\OrderRatingController::class, 'pending']);
            Route::post('/orders/{order_id}/rate', [\App\Http\Controllers\API\Frontend\Restaurant\OrderRatingController::class, 'rate']);
            Route::post('/orders/{order_id}/skip-rating', [\App\Http\Controllers\API\Frontend\Restaurant\OrderRatingController::class, 'skip']);
            Route::get('/get-reviews/{restaurant_id}', [CustomerController::class, 'getReviews']);
            Route::get('/calculate-delivery-fare', [CustomerController::class, 'calculateDeliveryFare']);
            Route::post('/favourite/{restaurant_id}', [CustomerController::class, 'toggleFavourite']);
            Route::get('/favourites', [CustomerController::class, 'getFavourites']);
            Route::get('/account', [AccountController::class, 'account']);
            Route::get('/carts-overview', [AccountController::class, 'carts']);
            Route::delete('/cart/{cart_id}', [AccountController::class, 'deleteCart']);
            Route::post('/update-cart-item', [AccountController::class, 'updateCartItem']);
            Route::get('/popular-items/{restaurant_id}', [AccountController::class, 'popularItems']);
            Route::get('/addresses', [AccountController::class, 'addresses']);
            Route::post('/addresses', [AccountController::class, 'storeAddress']);
            Route::post('/addresses/{id}', [AccountController::class, 'updateAddress']);
            Route::post('/addresses/{id}/default', [AccountController::class, 'setDefaultAddress']);
            Route::delete('/addresses/{id}', [AccountController::class, 'deleteAddress']);
            Route::get('/settings', [AccountController::class, 'settings']);
            Route::post('/settings', [AccountController::class, 'updateSettings']);
        });

        Route::group(['prefix' => 'delivery'], function () {
            Route::get('/home', [DeliveryController::class, 'getHomeData']);
            Route::get('/get-rides', [DeliveryController::class, 'getLatestRides']);
            Route::get('/active-delivery', [DeliveryController::class, 'activeDelivery']);
            Route::get('/my-deliveries', [DeliveryController::class, 'myDeliveries']);
            Route::get('/my-deliveries/{ride_id}', [DeliveryController::class, 'myDeliveryDetails']);
            // Batch 3 Part 4 -- same online/offline endpoints for the Delivery app
            Route::post('/go-online', [DriverDetailsController::class, 'goOnline']);
            Route::post('/go-offline', [DriverDetailsController::class, 'goOffline']);
            Route::get('/online-status', [DriverDetailsController::class, 'getOnlineStatus']);
            Route::post('/accept-ride', [DeliveryController::class, 'acceptRide']);
            Route::post('/reject-ride', [DeliveryController::class, 'rejectRide']);
            Route::post('/update-order-status', [DeliveryController::class, 'updateDeliveryStatus']);
            Route::post('/confirm-cash-collected', [DeliveryController::class, 'confirmCashCollected']);
            Route::get('/settlement-requests', [\App\Http\Controllers\API\Frontend\SettlementRequestController::class, 'index']);
            Route::post('/settlement-requests', [\App\Http\Controllers\API\Frontend\SettlementRequestController::class, 'store']);
            Route::post('/update-location', [DeliveryController::class, 'updateRiderLocation']);
        });
    });
});

Route::post('/calculate-distance-fare', [RideController::class, 'calculateDistanceFare']);
// POST /request-ride moved to a session-authed web route
// (dashboard.custom-rides.store) -- it's a dashboard-only admin action and
// was never meant to be an unauthenticated public API endpoint.
// Authentication Routes (Login and Register) for guests
Route::post('/login', [LoginController::class, 'login_attempt']);
Route::post('/register', [RegisterController::class, 'register_attempt']);
// Route::post('/forget-password', [ForgetPasswordController::class, 'forgetPassEmail']);
// Route::post('/reset-password', [ForgetPasswordController::class, 'resetPassword']);

//test routes
Route::get('/ride/route', [HomeController::class, 'getRoute']);
