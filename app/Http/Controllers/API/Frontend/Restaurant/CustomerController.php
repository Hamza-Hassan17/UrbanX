<?php

namespace App\Http\Controllers\API\Frontend\Restaurant;

use App\Http\Controllers\Controller;
use App\Models\CustomerAddress;
use App\Models\Restaurant;
use App\Models\RestaurantCart;
use App\Models\RestaurantCartItem;
use App\Models\RestaurantCategory;
use App\Models\RestaurantItem;
use App\Models\RestaurantMenu;
use App\Models\RestaurantOrder;
use App\Models\VoucherCode;
use App\Services\FareBreakdownService;
use App\Models\RestaurantFavourite;
use App\Models\RestaurantReview;
use App\Models\VehicleType;
use App\Models\Ride;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

class CustomerController extends Controller
{
    public function getHomeData(Request $request)
    {
        try {
            $user = $request->user();

            $popularRestaurantCategories = RestaurantCategory::where('is_active', 'active')->where('is_popular', '1')->limit(5)->get();
            $popularRestaurantCategories = $popularRestaurantCategories->map(function ($item) {
                // Admin uploads are saved under public/, not storage/.
                $item->image = $item->image ? asset($item->image) : null;
                return $item;
            });

            $popularRestaurants = Restaurant::withCount([
                'orders as total_orders' => function ($query) {
                    $query->whereIn('status', ['delivered', 'completed']);
                }
            ])
                ->where('is_active', 'active')
                ->where('is_approved', true)
                ->where('is_open', 'open')
                ->orderByDesc('total_orders')
                ->get();

            $popularRestaurants = $this->filterByMaxDistance($popularRestaurants, $request)
                ->take(5)
                ->map(function ($item) {
                    $item->logo = $item->logo ? url('storage/' . $item->logo) : null;
                    $item->cover_image = $item->cover_image ? url('storage/' . $item->cover_image) : null;
                    return $item;
                })
                ->values();

            return response()->json([
                'message' => 'Restaurant Customer Home Data',
                'user' => $user,
                'popular_categories' => $popularRestaurantCategories,
                'pupular_restaurants' => $popularRestaurants, // misspelt key kept for existing app builds
                'popular_restaurants' => $popularRestaurants,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Restaurant Customer Home failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 1 Part 4 -- straight-line (Haversine) distance in km, same
     * formula already used for nearby-driver matching in
     * Customer\RideController::notifyNearbyDrivers(). This app has no
     * routing-API integration anywhere, so "distance" is always
     * straight-line, never road distance.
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

    private function resolveCustomerLocation(Request $request): ?array
    {
        $lat = $request->input('lat', $request->input('latitude'));
        $lang = $request->input('lang', $request->input('lng', $request->input('longitude')));

        if ($lat !== null && $lat !== '' && $lang !== null && $lang !== '' && is_numeric($lat) && is_numeric($lang)) {
            return ['lat' => (float) $lat, 'lang' => (float) $lang];
        }

        $user = $request->user();
        if ($user) {
            $defaultAddress = CustomerAddress::where('user_id', $user->id)
                ->orderByDesc('is_default')
                ->orderByDesc('id')
                ->first();

            if ($defaultAddress && is_numeric($defaultAddress->latitude) && is_numeric($defaultAddress->longitude)) {
                return ['lat' => (float) $defaultAddress->latitude, 'lang' => (float) $defaultAddress->longitude];
            }

            if ($user->lat !== null && $user->lat !== '' && $user->lang !== null && $user->lang !== '' && is_numeric($user->lat) && is_numeric($user->lang)) {
                return ['lat' => (float) $user->lat, 'lang' => (float) $user->lang];
            }
        }

        return null;
    }

    /**
     * Excludes restaurants beyond max delivery distance (default 4 km) when
     * the customer's location is supplied (or resolved from default address /
     * user profile).
     */
    private function filterByMaxDistance($restaurants, Request $request)
    {
        $location = $this->resolveCustomerLocation($request);
        if ($location === null) {
            return $restaurants;
        }

        $maxDelivery = FareBreakdownService::foodDeliveryFeeSettings()['max_delivery_km'];

        return $restaurants->filter(function ($restaurant) use ($location, $maxDelivery) {
            if ($restaurant->latitude === null || $restaurant->latitude === '' || $restaurant->longitude === null || $restaurant->longitude === '' || !is_numeric($restaurant->latitude) || !is_numeric($restaurant->longitude)) {
                return $maxDelivery <= 0;
            }

            $km = $this->haversineDistanceKm($location['lat'], $location['lang'], $restaurant->latitude, $restaurant->longitude);
            $restaurant->distance_km = round($km, 2);
            $restaurant->delivers_to_you = $maxDelivery <= 0 || $km <= $maxDelivery;

            return $restaurant->delivers_to_you;
        })->values();
    }

    /** "See all" / category search: active food categories, optionally filtered by ?search= or ?q=. */
    public function getCategories(Request $request)
    {
        $searchTerm = trim((string) $request->query('search', $request->query('q', '')));

        $query = RestaurantCategory::where('is_active', 'active');

        if ($searchTerm !== '') {
            $query->where('name', 'like', '%' . $searchTerm . '%');
        }

        $categories = $query
            ->orderBy('name')
            ->get(['id', 'name', 'image', 'is_popular'])
            ->map(function ($item) {
                $item->image = $item->image ? asset($item->image) : null;
                return $item;
            });

        return response()->json(['categories' => $categories], Response::HTTP_OK);
    }

    /** Contact Support screen: phone, email, address, about, social links. */
    public function getSupportInfo()
    {
        $info = \App\Models\EatsSupportInfo::first();

        return response()->json([
            'support_info' => [
                'phone' => $info?->phone,
                'email' => $info?->email,
                'address' => $info?->address,
                'about' => $info?->about,
                'facebook_url' => $info?->facebook_url,
                'instagram_url' => $info?->instagram_url,
                'twitter_url' => $info?->twitter_url,
            ],
        ], Response::HTTP_OK);
    }

    public function getRestaurants(Request $request, $category = null)
    {
        try {
            $query = Restaurant::where('is_active', 'active')
                ->where('is_approved', true)
                ->where('is_open', 'open');

            if ($category) {
                $query->whereHas('category', function ($q) use ($category) {
                    $q->where('id', $category);
                });
            }

            $restaurants = $query->get()->map(function ($item) {
                $item->logo = $item->logo ? url('storage/' . $item->logo) : null;
                $item->cover_image = $item->cover_image ? url('storage/' . $item->cover_image) : null;
                return $item;
            });

            $restaurants = $this->filterByMaxDistance($restaurants, $request);

            return response()->json([
                'message' => 'Restaurants List',
                'restaurants' => $restaurants,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Restaurants failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function searchRestaurants(Request $request)
    {
        try {
            $searchTerm = $request->search;

            $restaurants = Restaurant::where('is_active', 'active')
                ->where('is_approved', true)
                ->where('is_open', 'open')
                ->where(function ($query) use ($searchTerm) {
                    $query->where('name', 'like', "%$searchTerm%")
                        ->orWhere('description', 'like', "%$searchTerm%");
                })
                ->get()
                ->map(function ($item) {
                    $item->logo = $item->logo ? url('storage/' . $item->logo) : null;
                    $item->cover_image = $item->cover_image ? url('storage/' . $item->cover_image) : null;
                    return $item;
                });

            $restaurants = $this->filterByMaxDistance($restaurants, $request);

            return response()->json([
                'message' => 'Search Results',
                'restaurants' => $restaurants,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Search Restaurants failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getRestaurantDetails(Request $request, $restaurant_id)
    {
        try {
            $restaurant = Restaurant::with('category')
                ->where('id', $restaurant_id)
                ->where('is_active', 'active')
                ->where('is_approved', true)
                ->where('is_open', 'open')
                ->first();

            if (!$restaurant) {
                return response()->json([
                    'message' => 'Restaurant not found!'
                ], Response::HTTP_NOT_FOUND);
            }

            $location = $this->resolveCustomerLocation($request);
            if ($location !== null && $restaurant->latitude !== null && $restaurant->latitude !== '' && $restaurant->longitude !== null && $restaurant->longitude !== '') {
                $maxDelivery = FareBreakdownService::foodDeliveryFeeSettings()['max_delivery_km'];
                $km = $this->haversineDistanceKm($location['lat'], $location['lang'], $restaurant->latitude, $restaurant->longitude);
                if ($maxDelivery > 0 && $km > $maxDelivery) {
                    return response()->json([
                        'message' => "This restaurant doesn't deliver to your location (outside {$maxDelivery} km radius)."
                    ], Response::HTTP_NOT_FOUND);
                }
                $restaurant->distance_km = round($km, 2);
            }

            $restaurant->logo = $restaurant->logo ? url('storage/' . $restaurant->logo) : null;
            $restaurant->cover_image = $restaurant->cover_image ? url('storage/' . $restaurant->cover_image) : null;
            $restaurant->is_favourite = RestaurantFavourite::where('user_id', $request->user()->id)
                ->where('restaurant_id', $restaurant_id)
                ->exists();

            $restaurantMenus = RestaurantMenu::where('restaurant_id', $restaurant_id)->where('is_active', 'active')->get();

            return response()->json([
                'message' => 'Restaurant Details',
                'restaurant' => $restaurant,
                'menus' => $restaurantMenus,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Restaurant Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getMenuItems(Request $request, $menu_id)
    {
        try {
            // Batch 3 Part 2 -- option_groups (with options and availability)
            // ride along; items without groups just get an empty list.
            $menuItems = RestaurantItem::with('optionGroups.options')->where('restaurant_menu_id', $menu_id)->where('is_active', 'active')->get();

            $menuItems = $menuItems->map(function ($item) {
                $item->image = $item->image ? url('storage/' . $item->image) : null;
                return $item;
            });

            return response()->json([
                'message' => 'Menu Items',
                'menu_items' => $menuItems,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Menu Items failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getMenuItemDetails(Request $request, $item_id)
    {
        try {
            $menuItem = RestaurantItem::with('optionGroups.options')->where('id', $item_id)->where('is_active', 'active')->first();

            if (!$menuItem) {
                return response()->json([
                    'message' => 'Menu Item not found!'
                ], Response::HTTP_NOT_FOUND);
            }

            $menuItem->image = $menuItem->image ? url('storage/' . $menuItem->image) : null;

            return response()->json([
                'message' => 'Menu Item Details',
                'menu_item' => $menuItem,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Menu Item Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function addToCart(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'restaurant_id' => 'required|exists:restaurants,id',
                'menu_item_id'  => 'required|exists:restaurant_items,id',
                'quantity'      => 'required|integer|min:1',
                // Batch 3 Part 2 -- chosen add-on option IDs; omit for items
                // without option groups (old app builds keep working).
                'option_ids'    => 'nullable|array',
                'option_ids.*'  => 'integer',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation Error',
                    'errors'  => $validator->errors(),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $userId = $request->user()->id;

            $item = RestaurantItem::with('optionGroups.options')
                ->where('id', $request->menu_item_id)
                ->where('restaurant_id', $request->restaurant_id)
                ->first();

            if (!$item) {
                return response()->json([
                    'message' => 'Item not available'
                ], Response::HTTP_BAD_REQUEST);
            }

            try {
                $line = \App\Services\MenuOptionService::priceLine($item, $request->input('option_ids', []));
            } catch (\InvalidArgumentException $e) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], Response::HTTP_BAD_REQUEST);
            }

            $price = $line['unit_price'];

            $restaurantCart = RestaurantCart::firstOrCreate(
                [
                    'restaurant_id' => $request->restaurant_id,
                    'customer_id'   => $userId,
                ],
                [
                    'subtotal'      => 0,
                    'discount'      => 0,
                    'tax'           => 0,
                    'platform_fee'  => 0,
                    'delivery_fee'  => 0,
                    'total_price'   => 0,
                ]
            );

            // Same item with the same add-on choices merges into one line;
            // different choices are separate lines.
            $cartItem = $restaurantCart->cartItems()
                ->where('restaurant_item_id', $item->id)
                ->when($line['signature'] === null,
                    fn ($q) => $q->whereNull('options_signature'),
                    fn ($q) => $q->where('options_signature', $line['signature']))
                ->first();

            if ($cartItem) {
                $cartItem->increment('quantity', $request->quantity);
                $cartItem->update([
                    'price_per_item' => $price,
                    'total_price' => $cartItem->quantity * $price,
                ]);
            } else {
                $restaurantCart->cartItems()->create([
                    'restaurant_item_id' => $item->id,
                    'quantity'           => $request->quantity,
                    'price_per_item'     => $price,
                    'total_price'        => $request->quantity * $price,
                    'selected_options'   => $line['selected_options'] ?: null,
                    'options_signature'  => $line['signature'],
                ]);
            }

            // Recalculate subtotal
            $restaurantCart->subtotal = $restaurantCart->cartItems()->sum('total_price');

            $restaurantCart->total_price =
                $restaurantCart->subtotal
                - $restaurantCart->discount
                + $restaurantCart->tax
                + $restaurantCart->platform_fee
                + $restaurantCart->delivery_fee;

            $restaurantCart->save();

            return response()->json([
                'message' => 'Item added to cart successfully!',
                'cart_id' => $restaurantCart->id,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Add to Cart failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getCarts(Request $request)
    {
        try {
            $userId = $request->user()->id;

            $carts = RestaurantCart::with('cartItems.restaurantItem')
                ->where('customer_id', $userId)
                ->get();

            $carts->each(fn ($cart) => \App\Services\MenuOptionService::refreshCart($cart));

            $minimums = Restaurant::whereIn('id', $carts->pluck('restaurant_id'))->pluck('minimum_order_amount', 'id');

            // Format item images
            $carts->each(function ($cart) use ($minimums) {
                $cart->setAttribute('minimum_order_amount', $minimums->get($cart->restaurant_id));
                $cart->cartItems->each(function ($cartItem) {
                    if ($cartItem->restaurantItem) {
                        $cartItem->restaurantItem->image = url('storage/' . $cartItem->restaurantItem->image);
                    }
                });
            });

            return response()->json([
                'message' => 'All Carts',
                'carts' => $carts,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Cart failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function deleteCartItem(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'cart_item_id' => 'required|exists:restaurant_cart_items,id',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation Error',
                    'errors'  => $validator->errors(),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $cartItem = RestaurantCartItem::find($request->cart_item_id);

            if (!$cartItem || (int) $cartItem->cart->customer_id !== (int) $request->user()->id) {
                return response()->json([
                    'message' => 'Cart item not found'
                ], Response::HTTP_NOT_FOUND);
            }

            $cart = $cartItem->cart;

            $cartItem->delete();

            // Recalculate subtotal
            $cart->subtotal = $cart->cartItems()->sum('total_price');

            $cart->total_price =
                $cart->subtotal
                - $cart->discount
                + $cart->tax
                + $cart->platform_fee
                + $cart->delivery_fee;

            $cart->save();

            if ($cart->cartItems()->count() == 0) {
                $cart->delete();
            }

            return response()->json([
                'message' => 'Cart item deleted successfully!',
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Delete Cart Item failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getCartDetails(Request $request, $cart_id)
    {
        try {
            $userId = $request->user()->id;

            $cart = RestaurantCart::with('cartItems.restaurantItem')
                ->where('id', $cart_id)
                ->where('customer_id', $userId)
                ->first();

            if (!$cart) {
                return response()->json([
                    'message' => 'Cart not found'
                ], Response::HTTP_NOT_FOUND);
            }

            \App\Services\MenuOptionService::refreshCart($cart);

            // Format item images
            $cart->cartItems->each(function ($cartItem) {
                if ($cartItem->restaurantItem) {
                    $cartItem->restaurantItem->image = url('storage/' . $cartItem->restaurantItem->image);
                }
            });

            // Batch 3 Part 3 -- let the cart show the minimum and how far off it is.
            $cartRestaurant = Restaurant::find($cart->restaurant_id);
            $cart->setAttribute('minimum_order_amount', $cartRestaurant?->minimum_order_amount);
            $cart->setAttribute('minimum_order_message', $cartRestaurant?->minimumOrderShortfallMessage((float) $cart->subtotal));
            // Pass ?lat=&lang= (delivery address) for a travel-time estimate.
            $cart->setAttribute('estimated_delivery', $cartRestaurant
                ? \App\Services\EatsPricingService::eta($cartRestaurant, $cart->cartItems->pluck('restaurantItem'), $request->query('lat'), $request->query('lang'))
                : null);

            return response()->json([
                'message' => 'Cart Details',
                'cart' => $cart,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Cart Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getVouchers(Request $request)
    {
        try {
            $userId = $request->user()->id;

            $vouchers = VoucherCode::where('is_active', 'active')
                ->where('expires_at', '>', now())
                ->get();

            return response()->json([
                'message' => 'Available Vouchers',
                'vouchers' => $vouchers,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Vouchers failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function applyVoucher(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'cart_id' => 'required|exists:restaurant_carts,id',
                'code'    => 'required|exists:voucher_codes,code',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation Error',
                    'errors'  => $validator->errors(),
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            DB::beginTransaction();

            $cart = RestaurantCart::where('id', $request->cart_id)->where('customer_id', $request->user()->id)->first();

            if (!$cart) {
                return response()->json([
                    'message' => 'Cart not found'
                ], Response::HTTP_NOT_FOUND);
            }

            $voucher = VoucherCode::where('code', $request->code)
                ->where('is_active', 'active')
                ->where('expires_at', '>', now())
                ->first();

            if (!$voucher) {
                return response()->json([
                    'message' => 'Invalid voucher code'
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($cart->voucher_code_id) {
                return response()->json([
                    'message' => 'Voucher already applied to this cart'
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($voucher->expires_at < now()) {
                return response()->json([
                    'message' => 'Voucher code has expired'
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($voucher->minimum_purchase && $cart->subtotal < $voucher->minimum_purchase) {
                return response()->json([
                    'message' => 'Cart total does not meet the minimum purchase requirement for this voucher'
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($voucher->per_user_limit > 0) {
                $usedCount = RestaurantOrder::where('customer_id', $request->user()->id)
                    ->where('voucher_code_id', $voucher->id)
                    ->count();

                if ($usedCount >= $voucher->per_user_limit) {
                    return response()->json([
                        'message' => 'You have already used this voucher the maximum number of times allowed'
                    ], Response::HTTP_BAD_REQUEST);
                }
            }

            if($voucher->discount_type == 'percentage') {
                $cart->discount = ($voucher->discount_amount / 100) * $cart->subtotal;
            } else {
                $cart->discount = $voucher->discount_amount;
            }

            $cart->voucher_code_id = $voucher->id;

            // Recalculate total price
            $cart->total_price =
                $cart->subtotal
                - $cart->discount
                + $cart->tax
                + $cart->platform_fee
                + $cart->delivery_fee;

            $cart->save();

            DB::commit();
            return response()->json([
                'message' => 'Voucher applied successfully!',
                'new_total_price' => $cart->total_price,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('API Apply Voucher failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Review follow-up -- this previously priced off VehicleType::
     * first_km_price/other_km_price (a leftover from before Pricing &
     * Fees existed) and trusted a client-sent distance_km entirely. Now
     * reads from FareBreakdownService::foodDeliveryFeeSettings() (the
     * same first-km/per-km/max-distance settings placeOrder() enforces)
     * and computes distance server-side via haversine from the
     * restaurant's stored coordinates, same as placeOrder()'s own
     * distance-limit check -- the number this endpoint quotes now always
     * matches what placeOrder() will actually charge.
     */
    public function calculateDeliveryFare(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'restaurant_id' => 'required|exists:restaurants,id',
            'delivery_lat' => 'required|numeric',
            'delivery_lang' => 'required|numeric',
            // Kept accepted for backward compatibility with already-shipped
            // app builds that still send it, but never used for pricing.
            'distance_km' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $restaurant = Restaurant::find($request->restaurant_id);

            if (!$restaurant || !$restaurant->latitude || !$restaurant->longitude) {
                return response()->json([
                    'message' => 'Restaurant location is not configured.'
                ], Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            $feeSettings = FareBreakdownService::foodDeliveryFeeSettings();

            $distanceActualKm = $this->haversineDistanceKm(
                $restaurant->latitude,
                $restaurant->longitude,
                $request->delivery_lat,
                $request->delivery_lang
            );
            $distanceChargedKm = FareBreakdownService::roundUpToKm($distanceActualKm);

            $totalFare = $feeSettings['first_km_fee'];
            if ($distanceChargedKm > 1) {
                $totalFare += ($distanceChargedKm - 1) * $feeSettings['per_km_fee'];
            }

            /* Current boost hour, if any -- unrelated to Pricing & Fees,
             * kept as-is from before this fix. */
            $now = now('Asia/Karachi')->format('H:i');
            $busyHour = DB::table('boost_hours')
                ->where('service_type', 'delivery')
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->first();

            $multiplier = $busyHour ? (float) $busyHour->multiplier : 1.0;
            $isBoost = $multiplier > 1;
            $boostedFare = $totalFare * $multiplier;
            $deliveryCharges = FareBreakdownService::foodDeliveryCustomerCharges(round($totalFare, 2));
            $customerDeliveryTotal = round($totalFare + array_sum($deliveryCharges), 2);

            return response()->json([
                'distance_actual_km' => round($distanceActualKm, 2),
                'distance_charged_km' => $distanceChargedKm,
                'delivery_fee'     => round($totalFare, 2),
                'total_fare'       => $customerDeliveryTotal,
                ...$deliveryCharges,
                'customer_delivery_total' => $customerDeliveryTotal,
                'is_boost'         => $isBoost,
                'boost_multiplier' => $multiplier,
                'boosted_fare'     => round($boostedFare + array_sum(FareBreakdownService::foodDeliveryCustomerCharges(round($boostedFare, 2))), 2),
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('API Calculate Shipping Fare failed', ['error' => $th->getMessage()]);

            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function placeOrder(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'cart_id' => 'required|exists:restaurant_carts,id',
            // Meezan is started as a separate authenticated checkout step
            // after the order is persisted; card orders stay hidden from the
            // restaurant until the bank confirms payment.
            'payment_method' => 'required|in:cod,cash,card',
            'delivery_lat' => 'required',
            'delivery_lang' => 'required',
            'rider_note' => 'nullable|string|max:255',
            'distance_km' => 'nullable|numeric|min:0',
            'duration_minutes' => 'nullable|integer|min:0',
            // Optional rider tip; the rider keeps it out of the cash collected.
            'tip_amount' => 'nullable|numeric|min:0|max:10000',
            // Written address of the drop-off point, shown to the rider.
            'delivery_address' => 'nullable|string|max:500',
        ], [
            'payment_method.in' => 'Choose cash on delivery or card.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->has('payment_method') ? $validator->errors()->first('payment_method') : 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }
        try {
            $cart = RestaurantCart::with('cartItems')->where('id', $request->cart_id)->where('customer_id', $request->user()->id)->first();
            if (!$cart) {
                return response()->json([
                    'message' => 'Cart not found'
                ], Response::HTTP_NOT_FOUND);
            }

            $restaurant = Restaurant::find($cart->restaurant_id);

            // Batch 2 Part 4 -- an unapproved restaurant cannot receive
            // orders, even if the cart was built back when it was still
            // (incorrectly) visible, or via a stale deep link.
            if (!$restaurant || !$restaurant->is_approved || $restaurant->is_active !== 'active' || $restaurant->is_open !== 'open') {
                return response()->json([
                    'message' => 'This restaurant is not currently accepting orders.'
                ], Response::HTTP_BAD_REQUEST);
            }

            // Batch 1 Part 4 -- reject if the delivery address is beyond
            // the restaurant's max delivery distance. Checked here (not
            // just at listing time) since the cart/voucher may have been
            // built earlier, before the customer picked their final
            // delivery address.
            // Review follow-up -- cart.delivery_fee was never actually set
            // anywhere (always 0), so total_price was silently missing the
            // delivery charge. Computed here, server-side, from the same
            // distance this block already calculates for the limit check,
            // and folded into total_price the same way applyVoucher/
            // addToCart already compute it (subtotal - discount + tax +
            // platform_fee + delivery_fee).
            $deliveryFee = 0;
            if ($restaurant && $restaurant->latitude && $restaurant->longitude) {
                $feeSettings = FareBreakdownService::foodDeliveryFeeSettings();
                $distanceToDelivery = $this->haversineDistanceKm(
                    $restaurant->latitude,
                    $restaurant->longitude,
                    $request->delivery_lat,
                    $request->delivery_lang
                );

                if ($feeSettings['max_delivery_km'] > 0 && $distanceToDelivery > $feeSettings['max_delivery_km']) {
                    return response()->json([
                        'message' => "This restaurant doesn't deliver to that address. Please choose an address within {$feeSettings['max_delivery_km']} km of the restaurant.",
                        'distance_km' => round($distanceToDelivery, 1),
                        'max_delivery_km' => $feeSettings['max_delivery_km'],
                    ], Response::HTTP_BAD_REQUEST);
                }

                $distanceChargedKm = FareBreakdownService::roundUpToKm($distanceToDelivery);
                $deliveryFee = $feeSettings['first_km_fee'];
                if ($distanceChargedKm > 1) {
                    $deliveryFee += ($distanceChargedKm - 1) * $feeSettings['per_km_fee'];
                }
                $deliveryFee = round($deliveryFee, 2);
            }

            // Batch 3 Part 2 -- re-price every line against the live menu
            // (an item or add-on can go out of stock, or change price, after
            // it was carted). Never trusts stored or client-sent prices.
            $cart->loadMissing('cartItems.restaurantItem.optionGroups.options');
            $pricedLines = [];
            foreach ($cart->cartItems as $cartItem) {
                $menuItem = $cartItem->restaurantItem;
                if (!$menuItem || (int) $menuItem->restaurant_id !== (int) $cart->restaurant_id) {
                    return response()->json([
                        'message' => 'An item in your cart is no longer on the menu. Please remove it and try again.'
                    ], Response::HTTP_BAD_REQUEST);
                }
                try {
                    $line = \App\Services\MenuOptionService::priceLine(
                        $menuItem,
                        \App\Services\MenuOptionService::optionIdsFromSnapshot($cartItem->selected_options)
                    );
                } catch (\InvalidArgumentException $e) {
                    return response()->json([
                        'message' => $e->getMessage(),
                        'cart_item_id' => $cartItem->id,
                    ], Response::HTTP_BAD_REQUEST);
                }
                $pricedLines[] = [$cartItem, $menuItem, $line];
            }

            $subtotal = round(array_sum(array_map(fn ($l) => $l[2]['unit_price'] * $l[0]->quantity, $pricedLines)), 2);

            // Batch 3 Part 3 -- minimum order on the food subtotal (before
            // delivery fee and discounts).
            $minimumMessage = $restaurant->minimumOrderShortfallMessage($subtotal);
            if ($minimumMessage) {
                return response()->json([
                    'message' => $minimumMessage,
                    'minimum_order_amount' => (float) $restaurant->minimum_order_amount,
                    'food_subtotal' => $subtotal,
                    'shortfall' => round((float) $restaurant->minimum_order_amount - $subtotal, 2),
                ], Response::HTTP_BAD_REQUEST);
            }

            // A voucher can expire while a cart waits. Take it off and stop
            // here so the customer sees the new total before confirming.
            if ($voucherNotice = \App\Services\MenuOptionService::dropInvalidVoucher($cart)) {
                $cart->total_price = round($subtotal + $cart->tax + $cart->platform_fee + $cart->delivery_fee, 2);
                $cart->subtotal = $subtotal;
                $cart->save();

                return response()->json([
                    'message' => $voucherNotice . ' Please review your total and confirm again.',
                    'voucher_removed' => true,
                ], Response::HTTP_BAD_REQUEST);
            }

            // Keep the voucher discount consistent with the re-priced
            // subtotal: percentage vouchers recompute, fixed ones never
            // exceed the subtotal.
            $discount = (float) $cart->discount;
            $cartVoucher = $cart->voucher_code_id ? VoucherCode::find($cart->voucher_code_id) : null;
            if ($cartVoucher && $cartVoucher->discount_type === 'percentage') {
                $discount = round(($cartVoucher->discount_amount / 100) * $subtotal, 2);
            }
            $discount = min($discount, $subtotal);

            DB::beginTransaction();

            $vehicleType = VehicleType::where('is_delivery', '1')->first();

            $order = new RestaurantOrder();
            $order->restaurant_id = $cart->restaurant_id;
            $order->customer_id = $request->user()->id;
            $order->voucher_code_id = $cart->voucher_code_id;
            $order->order_number = 'ORD-' . strtoupper(uniqid());
            $order->subtotal = $subtotal;
            $order->discount = $discount;
            $platformFee = \App\Services\EatsPricingService::platformFee();
            $smallOrderFee = \App\Services\EatsPricingService::smallOrderFee($subtotal);
            $tip = round((float) $request->input('tip_amount', 0), 2);
            $order->tax = $cart->tax;
            $order->platform_fee = $platformFee;
            $order->small_order_fee = $smallOrderFee;
            $order->tip_amount = $tip;
            $order->delivery_fee = $deliveryFee;
            $order->delivery_lat = $request->delivery_lat;
            $order->delivery_lang = $request->delivery_lang;
            $order->delivery_address = $request->delivery_address;
            $order->rider_note = $request->rider_note;
            $order->payment_method = $request->payment_method === 'card' ? 'card' : 'cod';
            $order->payment_status = 'unpaid';
            $order->status = 'pending';

            // Batch 1 Part 7 -- 4-digit proof-of-delivery code, shown to the
            // customer, required from the rider to mark delivered.
            $order->delivery_code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

            // Batch 1 Part 2/3 -- snapshot the full money breakdown now, at
            // creation, so later Pricing & Fees changes never alter this
            // order's history. discount_funded_by is copied from the
            // voucher actually used, defaulting to platform-funded when
            // there's no voucher (no discount to fund either way).
            $voucher = $cart->voucher_code_id ? VoucherCode::find($cart->voucher_code_id) : null;
            $order->discount_funded_by = $voucher->funded_by ?? 'platform';

            // Review follow-up -- use the server-computed distance from
            // above (same one the delivery fee and limit check used),
            // never the client-sent distance_km, so the snapshot's
            // recorded distance always matches what was actually charged.
            $distanceActualKm = $distanceToDelivery ?? null;
            $distanceChargedKm = $distanceActualKm !== null ? FareBreakdownService::roundUpToKm($distanceActualKm) : null;

            $order->fare_breakdown = FareBreakdownService::buildOrderSnapshot([
                'restaurant' => $restaurant,
                'platform_fee' => $order->platform_fee,
                'tax' => $order->tax,
                'small_order_fee' => $order->small_order_fee,
                'tip_amount' => $order->tip_amount,
                'subtotal' => $order->subtotal,
                'discount' => $order->discount,
                'discount_funded_by' => $order->discount_funded_by,
                'distance_actual_km' => $distanceActualKm,
                'distance_charged_km' => $distanceChargedKm,
                'delivery_fee' => $order->delivery_fee,
            ]);
            $order->platform_fee = $order->fare_breakdown['platform_fee'];
            $order->total_price = $order->fare_breakdown['total_payable_by_customer'];

            $order->save();

            // Snapshot item name, base price and chosen add-ons (names and
            // prices as they are right now) so later menu edits never change
            // this order.
            foreach ($pricedLines as [$cartItem, $menuItem, $line]) {
                $order->items()->create([
                    'restaurant_item_id' => $cartItem->restaurant_item_id,
                    'item_name' => $menuItem->name,
                    'quantity' => $cartItem->quantity,
                    'price_per_item' => $line['unit_price'],
                    'base_price' => $line['base_price'],
                    'total_price' => round($line['unit_price'] * $cartItem->quantity, 2),
                    'selected_options' => $line['selected_options'] ?: null,
                    'notes' => null,
                ]);
            }

            $ride = new Ride();
            $ride->passenger_id = $request->user()->id;
            $ride->vehicle_type_id = $vehicleType->id;
            $ride->pickup_latitude = $restaurant->latitude;
            $ride->pickup_longitude = $restaurant->longitude;
            $ride->dropoff_latitude = $request->delivery_lat;
            $ride->dropoff_longitude = $request->delivery_lang;
            // Batch 3 -- the delivery ride's fare was taken from app-sent
            // subtotal/total_fare; it's the rider's delivery fee, so use the
            // server-computed one instead (spec: never trust app prices).
            $ride->distance_km = $distanceToDelivery ?? $request->distance_km;
            $ride->duration_minutes = $request->duration_minutes;
            $ride->subtotal = $deliveryFee;
            $ride->total_fare = $deliveryFee;
            $ride->requested_at = now();
            $ride->status = 'requested';
            $ride->ride_type = 'delivery';
            $ride->save();

            $order->ride_id = $ride->id;
            $order->save();

            // Clear the cart after placing the order
            $cart->delete();

            DB::commit();

            if ($order->payment_method !== 'card') {
                \App\Services\FoodOrderFlowService::announceNewOrder($order);
            }

            return response()->json([
                'message' => $order->payment_method === 'card'
                    ? 'Order created. Complete the bank payment to release it to the restaurant.'
                    : 'Order placed successfully!',
                'order' => $order->load('items.restaurantItem'),
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('API Place Order failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Batch 1 Part 6 -- customer can only cancel while the order is still
     * pending (before the restaurant accepts it). No rider to release at
     * this status -- acceptance is the gate that lets a rider get assigned.
     */
    public function cancelOrder(Request $request, $order_id)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], Response::HTTP_BAD_REQUEST);
        }

        try {
            $order = RestaurantOrder::where('id', $order_id)
                ->where('customer_id', $request->user()->id)
                ->first();

            if (!$order) {
                return response()->json([
                    'message' => 'Order not found'
                ], Response::HTTP_NOT_FOUND);
            }

            if ($order->status !== 'pending') {
                return response()->json([
                    'message' => 'This order can no longer be cancelled -- the restaurant has already accepted it.'
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            \App\Services\RestaurantOrderCancellationService::cancel($order, 'customer', $request->reason);

            return response()->json([
                'message' => 'Order cancelled successfully',
                'order' => $order,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Cancel Order failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getOrders(Request $request)
    {
        try {
            $orders = RestaurantOrder::with('items.restaurantItem')
                ->where('customer_id', $request->user()->id)
                ->orderByDesc('created_at')
                ->get();

            $complainedOrderIds = \App\Models\Complain::orderIdsWithComplaint($request->user()->id, $orders->pluck('id')->all());

            // Format item images
            foreach ($orders as $order) {
                $order->setAttribute('has_complaint', in_array($order->id, $complainedOrderIds));
                foreach ($order->items as $item) {
                    if ($item->restaurantItem && $item->restaurantItem->image) {
                        $item->image = url('storage/' . $item->restaurantItem->image);
                    }
                }
            }

            return response()->json([
                'message' => 'Your Orders',
                'orders' => $orders,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Orders failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getOrderDetails(Request $request, $order_id)
    {
        try {
            $order = RestaurantOrder::with('items.restaurantItem')
                ->where('id', $order_id)
                ->where('customer_id', $request->user()->id)
                ->first();

            if (!$order) {
                return response()->json([
                    'message' => 'Order not found'
                ], Response::HTTP_NOT_FOUND);
            }

            $order->setAttribute('rating', \App\Http\Controllers\API\Frontend\Restaurant\OrderRatingController::ratingOf($order));

            // Waiting screen: rider and estimated arrival.
            $deliveryRide = $order->ride_id ? \App\Models\Ride::find($order->ride_id) : null;
            $riderUser = $deliveryRide?->driver
                ?? ($order->ride_id ? \App\Models\RideOffer::where('ride_id', $order->ride_id)->where('status', 'accepted')->latest('id')->first()?->driver : null);
            // The customer sees the rider only once the food is picked up.
            $riderVisible = in_array($order->status, \App\Services\FoodOrderFlowService::RIDER_VISIBLE_STATUSES, true);
            $riderUser = $riderVisible ? $riderUser : null;
            $order->setAttribute('rider', $riderUser ? [
                'id' => $riderUser->id,
                'name' => $riderUser->name,
                'phone' => $riderUser->phone,
                'rating' => round((float) $riderUser->driverReviews()->avg('rating'), 1),
                'latitude' => $order->rider_latitude,
                'longitude' => $order->rider_longitude,
                'location_updated_at' => $order->rider_location_updated_at,
            ] : null);
            $order->setAttribute('delivery_status', $riderVisible ? $deliveryRide?->status : null);
            $orderRestaurant = Restaurant::find($order->restaurant_id);
            $order->setAttribute('estimated_delivery', $orderRestaurant && !in_array($order->status, ['delivered', 'completed', 'cancelled', 'rejected'], true)
                ? \App\Services\EatsPricingService::eta($orderRestaurant, $order->items->pluck('restaurantItem'), $order->delivery_lat, $order->delivery_lang)
                : null);

            $order->setAttribute('has_complaint', !empty(\App\Models\Complain::orderIdsWithComplaint($request->user()->id, [$order->id])));

            // Format item images
            foreach ($order->items as $item) {
                if ($item->restaurantItem && $item->restaurantItem->image) {
                    $item->image = url('storage/' . $item->restaurantItem->image);
                }
            }

            return response()->json([
                'message' => 'Order Details',
                'order' => $order,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Order Details failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function postReview(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'restaurant_id' => 'required|exists:restaurants,id',
                'rating' => 'required|integer|min:1|max:5',
                'comment' => 'nullable|string|max:1000',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], Response::HTTP_BAD_REQUEST);
            }

            // Only real customers: at least one delivered order from this restaurant.
            $hasOrdered = \App\Models\RestaurantOrder::where('customer_id', $request->user()->id)
                ->where('restaurant_id', $request->restaurant_id)
                ->whereIn('status', ['delivered', 'completed'])
                ->exists();
            if (!$hasOrdered) {
                return response()->json([
                    'message' => 'You can review a restaurant after an order from it has been delivered.'
                ], Response::HTTP_FORBIDDEN);
            }

            $review = new RestaurantReview();
            $review->restaurant_id = $request->restaurant_id;
            $review->customer_id = $request->user()->id;
            $review->rating = $request->rating;
            $review->comment = $request->comment;
            $review->save();

            return response()->json([
                'message' => 'Review posted successfully!',
                'review' => $review,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Post Review failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getReviews(Request $request, $restaurant_id)
    {
        try {
            $reviews = RestaurantReview::with('customer')
                ->where('restaurant_id', $restaurant_id)
                ->where('is_active', 'active')
                ->orderByDesc('created_at')
                ->get();

            return response()->json([
                'message' => 'Restaurant Reviews',
                'reviews' => $reviews,
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            Log::error('API Get Reviews failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function toggleFavourite(Request $request, $restaurant_id)
    {
        try {
            $user = $request->user();

            $restaurant = Restaurant::find($restaurant_id);
            if (!$restaurant) {
                return response()->json([
                    'message' => 'Restaurant not found.'
                ], Response::HTTP_NOT_FOUND);
            }

            $existing = RestaurantFavourite::where('user_id', $user->id)
                ->where('restaurant_id', $restaurant_id)
                ->first();

            if ($existing) {
                $existing->delete();
                return response()->json([
                    'message'       => 'Removed from favourites.',
                    'is_favourite'  => false,
                ], Response::HTTP_OK);
            }

            RestaurantFavourite::create([
                'user_id'       => $user->id,
                'restaurant_id' => $restaurant_id,
            ]);

            return response()->json([
                'message'       => 'Added to favourites.',
                'is_favourite'  => true,
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('toggleFavourite failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function getFavourites(Request $request)
    {
        try {
            $user = $request->user();

            $favourites = RestaurantFavourite::where('user_id', $user->id)
                ->whereHas('restaurant', function ($q) {
                    $q->where('is_active', 'active')
                        ->where('is_approved', true)
                        ->where('is_open', 'open');
                })
                ->with('restaurant')
                ->orderByDesc('created_at')
                ->get()
                ->map(function ($fav) {
                    $r = $fav->restaurant;
                    if (!$r) return null;
                    $r->logo        = $r->logo        ? url('storage/' . $r->logo)        : null;
                    $r->cover_image = $r->cover_image ? url('storage/' . $r->cover_image) : null;
                    return $r;
                })
                ->filter()
                ->values();

            $favourites = $this->filterByMaxDistance($favourites, $request);

            return response()->json([
                'message'    => 'Favourite Restaurants',
                'favourites' => $favourites,
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            Log::error('getFavourites failed', ['error' => $th->getMessage()]);
            return response()->json([
                'message' => 'Something went wrong!'
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
