<?php

namespace Tests\Feature;

use App\Models\CustomerAddress;
use App\Models\Restaurant;
use App\Models\RestaurantFavourite;
use App\Models\RestaurantItem;
use App\Models\RestaurantMenu;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerRestaurantDiscoveryRadiusTest extends TestCase
{
    use DatabaseTransactions;

    private function makeUser(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $user = User::factory()->create([
            'username' => $roleName . '_' . uniqid(),
            'phone' => '03' . random_int(100000000, 999999999),
            'is_active' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeRestaurant(string $name, float $lat, float $lng, string $isOpen = 'open'): array
    {
        $owner = $this->makeUser('restaurant');
        $restaurant = new Restaurant();
        $restaurant->forceFill([
            'user_id' => $owner->id,
            'name' => $name,
            'address' => 'Test Address ' . $name,
            'latitude' => (string) $lat,
            'longitude' => (string) $lng,
            'is_open' => $isOpen,
            'is_active' => 'active',
            'is_approved' => true,
        ])->save();

        $menu = new RestaurantMenu();
        $menu->forceFill([
            'restaurant_id' => $restaurant->id,
            'name' => 'Main Menu',
            'is_active' => 'active',
        ])->save();

        $item = new RestaurantItem();
        $item->forceFill([
            'restaurant_id' => $restaurant->id,
            'restaurant_menu_id' => $menu->id,
            'name' => 'Special Deal ' . $name,
            'price' => 500,
            'discount_price' => 400,
            'discount_percentage' => 20,
            'is_available' => '1',
            'is_active' => 'active',
        ])->save();

        return compact('owner', 'restaurant', 'menu', 'item');
    }

    private function ensureDeliveryVehicle(): void
    {
        if (!VehicleType::where('is_delivery', '1')->exists()) {
            $vt = new VehicleType();
            $vt->forceFill([
                'name' => 'Delivery Bike ' . uniqid(),
                'base_fare' => 100,
                'first_km_price' => 50,
                'other_km_price' => 30,
                'is_delivery' => '1',
                'is_active' => 'active',
            ])->save();
        }
    }

    public function test_customer_only_sees_online_restaurants_within_4km_across_all_discovery_endpoints(): void
    {
        $this->ensureDeliveryVehicle();

        if (SystemSetting::first()) {
            SystemSetting::query()->update(['food_max_delivery_km' => 4]);
        }

        // Customer at (24.8600, 67.0000) in Karachi
        $customerLat = 24.8600;
        $customerLng = 67.0000;
        $customer = $this->makeUser('user');

        $uniqueTag = 'RadiusCheck' . uniqid();

        // 1. Online & ~1.5 km away (24.8735, 67.0000 -> ~1.50 km) -> MUST SHOW
        $nearOnline = $this->makeRestaurant("{$uniqueTag} Near Online", 24.8735, 67.0000, 'open');
        // Add a second near online restaurant so home-v2 sections with MIN_ROW_ITEMS = 2 also populate
        $nearOnlineTwo = $this->makeRestaurant("{$uniqueTag} Near Online Two", 24.8800, 67.0000, 'open'); // ~2.22 km

        // 2. Online & ~6.7 km away (24.9200, 67.0000 -> ~6.67 km) -> MUST HIDE (> 4 km)
        $farOnline = $this->makeRestaurant("{$uniqueTag} Far Online", 24.9200, 67.0000, 'open');

        // 3. Offline & ~0.5 km away (24.8645, 67.0000 -> ~0.50 km) -> MUST HIDE (offline)
        $nearOffline = $this->makeRestaurant("{$uniqueTag} Near Offline", 24.8645, 67.0000, 'closed');

        Sanctum::actingAs($customer, ['*']);

        // --- A. GET /api/restaurant/customer/restaurants ---
        $listRes = $this->getJson("/api/restaurant/customer/restaurants?lat={$customerLat}&lang={$customerLng}")
            ->assertOk();
        $listIds = collect($listRes->json('restaurants'))->pluck('id')->all();
        $this->assertContains($nearOnline['restaurant']->id, $listIds);
        $this->assertContains($nearOnlineTwo['restaurant']->id, $listIds);
        $this->assertNotContains($farOnline['restaurant']->id, $listIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $listIds);

        // --- B. POST /api/restaurant/customer/search ---
        $searchRes = $this->postJson('/api/restaurant/customer/search', [
            'search' => $uniqueTag,
            'lat' => $customerLat,
            'lang' => $customerLng,
        ])->assertOk();
        $searchIds = collect($searchRes->json('restaurants'))->pluck('id')->all();
        $this->assertContains($nearOnline['restaurant']->id, $searchIds);
        $this->assertContains($nearOnlineTwo['restaurant']->id, $searchIds);
        $this->assertNotContains($farOnline['restaurant']->id, $searchIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $searchIds);

        // --- C. GET /api/restaurant/customer/explore ---
        $exploreRes = $this->getJson("/api/restaurant/customer/explore?lat={$customerLat}&lang={$customerLng}&per_page=50")
            ->assertOk();
        $exploreIds = collect($exploreRes->json('restaurants'))->pluck('id')->all();
        $this->assertContains($nearOnline['restaurant']->id, $exploreIds);
        $this->assertContains($nearOnlineTwo['restaurant']->id, $exploreIds);
        $this->assertNotContains($farOnline['restaurant']->id, $exploreIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $exploreIds);

        // --- D. GET /api/restaurant/customer/home-v2 ---
        $homeV2Res = $this->getJson("/api/restaurant/customer/home-v2?lat={$customerLat}&lang={$customerLng}")
            ->assertOk();
        $sections = collect($homeV2Res->json('sections'))->keyBy('key');
        foreach (['top_brands', 'try_something_new'] as $secKey) {
            if ($sections->has($secKey)) {
                $secIds = collect($sections[$secKey]['items'])->pluck('id')->all();
                $this->assertNotContains($farOnline['restaurant']->id, $secIds, "{$secKey} leaked >4km restaurant");
                $this->assertNotContains($nearOffline['restaurant']->id, $secIds, "{$secKey} leaked offline restaurant");
            }
        }
        if ($sections->has('discounted_dishes')) {
            $dishRestaurantIds = collect($sections['discounted_dishes']['items'])->pluck('restaurant_id')->all();
            $this->assertNotContains($farOnline['restaurant']->id, $dishRestaurantIds, 'discounted_dishes leaked >4km restaurant');
            $this->assertNotContains($nearOffline['restaurant']->id, $dishRestaurantIds, 'discounted_dishes leaked offline restaurant');
        }

        // --- E. GET /api/restaurant/customer/home ---
        $homeRes = $this->getJson("/api/restaurant/customer/home?lat={$customerLat}&lang={$customerLng}")
            ->assertOk();
        $homeIds = collect($homeRes->json('popular_restaurants'))->pluck('id')->all();
        $this->assertNotContains($farOnline['restaurant']->id, $homeIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $homeIds);

        // --- F. GET /api/restaurant/customer/favourites ---
        foreach ([$nearOnline, $farOnline, $nearOffline] as $r) {
            RestaurantFavourite::create([
                'user_id' => $customer->id,
                'restaurant_id' => $r['restaurant']->id,
            ]);
        }
        $favRes = $this->getJson("/api/restaurant/customer/favourites?lat={$customerLat}&lang={$customerLng}")
            ->assertOk();
        $favIds = collect($favRes->json('favourites'))->pluck('id')->all();
        $this->assertContains($nearOnline['restaurant']->id, $favIds);
        $this->assertNotContains($farOnline['restaurant']->id, $favIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $favIds);

        // --- G. GET /api/restaurant/customer/restaurant-details/{id} ---
        $this->getJson("/api/restaurant/customer/restaurant-details/{$nearOnline['restaurant']->id}?lat={$customerLat}&lang={$customerLng}")
            ->assertOk();
        $this->getJson("/api/restaurant/customer/restaurant-details/{$nearOffline['restaurant']->id}?lat={$customerLat}&lang={$customerLng}")
            ->assertNotFound();
        $this->getJson("/api/restaurant/customer/restaurant-details/{$farOnline['restaurant']->id}?lat={$customerLat}&lang={$customerLng}")
            ->assertNotFound();

        // --- H. Fallback to customer's default saved address when lat/lang query params omitted ---
        CustomerAddress::create([
            'user_id' => $customer->id,
            'label' => 'Home',
            'address' => 'Karachi Center',
            'latitude' => $customerLat,
            'longitude' => $customerLng,
            'is_default' => true,
        ]);

        $fallbackExplore = $this->getJson('/api/restaurant/customer/explore?per_page=50')->assertOk();
        $fallbackIds = collect($fallbackExplore->json('restaurants'))->pluck('id')->all();
        $this->assertContains($nearOnline['restaurant']->id, $fallbackIds);
        $this->assertNotContains($farOnline['restaurant']->id, $fallbackIds);
        $this->assertNotContains($nearOffline['restaurant']->id, $fallbackIds);

        // --- I. POST /api/restaurant/customer/place-order enforces 4 km & online status ---
        $farCartId = $this->postJson('/api/restaurant/customer/add-to-cart', [
            'restaurant_id' => $farOnline['restaurant']->id,
            'menu_item_id' => $farOnline['item']->id,
            'quantity' => 1,
        ])->assertOk()->json('cart_id');

        $this->postJson('/api/restaurant/customer/place-order', [
            'cart_id' => $farCartId,
            'payment_method' => 'cod',
            'delivery_lat' => (string) $customerLat,
            'delivery_lang' => (string) $customerLng,
        ])->assertStatus(400)
            ->assertJsonPath('max_delivery_km', 4);
    }
}
