<?php

namespace Tests\Feature;

use App\Models\DriverVehicle;
use App\Models\DriverVerification;
use App\Models\Profile;
use App\Models\Restaurant;
use App\Models\RestaurantCategory;
use App\Models\RestaurantOrder;
use App\Models\Ride;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\RiderCashService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BatchFiveVerificationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_1_delivery_rider_earnings_returns_total_amount_and_sst_to_deduct(): void
    {
        Role::firstOrCreate(['name' => 'rider', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'restaurant', 'guard_name' => 'web']);

        $rider = User::factory()->create([
            'username' => 'rider_b5_' . uniqid(),
            'phone' => '+92311' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $rider->assignRole('rider');

        $customer = User::factory()->create([
            'username' => 'cust_b5_' . uniqid(),
            'phone' => '+92312' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $customer->assignRole('user');

        $restOwner = User::factory()->create([
            'username' => 'rest_b5_' . uniqid(),
            'phone' => '+92313' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $restOwner->assignRole('restaurant');

        $cat = RestaurantCategory::create(['name' => 'Fast Food ' . uniqid(), 'is_active' => 'active']);
        $restaurant = Restaurant::create([
            'user_id' => $restOwner->id,
            'restaurant_category_id' => $cat->id,
            'name' => 'Test Rest',
            'address' => '123 Test Street',
            'latitude' => '24.8600',
            'longitude' => '67.0000',
            'is_active' => 'active',
            'is_open' => 'open',
            'is_approved' => true,
        ]);

        $order = RestaurantOrder::create([
            'order_number' => 'ORD-' . strtoupper(uniqid()),
            'restaurant_id' => $restaurant->id,
            'customer_id' => $customer->id,
            'subtotal' => 2000,
            'delivery_fee' => 505,
            'total_price' => 2505,
            'status' => 'delivered',
            'payment_method' => 'cod',
            'payment_status' => 'collected',
            'fare_breakdown' => [
                'rider_gross' => 505,
                'sst_amount' => 25.71,
                'delivery_sst' => 10.00,
                'restaurant_sst_amount' => 40.00,
                'rider_net' => 479.29,
                'restaurant_payable' => 1760.00,
            ],
        ]);

        // Rider collected Rs. 2505 COD (restaurant earning + rider earning + SST)
        RiderCashService::recordCollected($rider->id, 2505.00, RestaurantOrder::class, $order->id);

        $res = $this->actingAs($rider, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->json();

        $this->assertEquals(2505.00, $res['total_owed']);
        $this->assertEquals(2505.00, $res['cash_balance']);
        // Total SST to deduct = 25.71 + 10.00 + 40.00 = 75.71
        $this->assertEquals(75.71, $res['delivery_sst_owed']);
        $this->assertEquals(75.71, $res['sst_owed']);
    }

    public function test_2_offline_settlement_restored_with_admin_lock_toggle(): void
    {
        Storage::fake('public');
        Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);

        $driver = User::factory()->create([
            'username' => 'drv_settle_' . uniqid(),
            'phone' => '+92314' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $driver->assignRole('driver');
        RiderCashService::recordCollected($driver->id, 1000.00, 'Test', 1);

        $setting = SystemSetting::first() ?: SystemSetting::create([]);

        // When toggled OFF (locked), earnings and settlement-requests show locked=true and POST is blocked
        $setting->offline_settlement_enabled = false;
        $setting->save();

        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJson([
                'offline_settlement_enabled' => false,
                'offline_settlement_locked' => true,
            ]);

        $this->actingAs($driver, 'sanctum')
            ->postJson('/api/driver/settlement-requests', [
                'amount' => 500,
                'method' => 'office_cash',
            ])
            ->assertStatus(403)
            ->assertJson(['offline_settlement_locked' => true]);

        // When toggled ON (unlocked), lock is hidden and submission succeeds
        $setting->offline_settlement_enabled = true;
        $setting->save();

        $this->actingAs($driver, 'sanctum')
            ->postJson('/api/driver/settlement-requests', [
                'amount' => 500,
                'method' => 'easypaisa',
                'reference_number' => 'EP-12345',
                'receipt_image' => UploadedFile::fake()->image('slip.jpg'),
            ])
            ->assertCreated()
            ->assertJsonPath('request.status', 'pending');
    }

    public function test_3_admin_profile_picture_upload_saves_and_exists_on_disk(): void
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $admin = User::factory()->create([
            'username' => 'adm_pic_' . uniqid(),
            'phone' => '+92315' . rand(1000000, 9999999),
            'is_active' => 'active',
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('super-admin');
        $profile = Profile::create([
            'user_id' => $admin->id,
            'first_name' => 'Admin',
            'last_name' => 'Tester',
        ]);

        $this->actingAs($admin)
            ->put(route('profile.update', $profile->id), [
                'first_name' => 'Admin',
                'last_name' => 'Tester',
                'profile_image' => UploadedFile::fake()->image('avatar.png', 200, 200),
            ])
            ->assertSessionHas('success');

        $profile->refresh();
        $this->assertNotEmpty($profile->profile_image);
        $this->assertTrue(File::exists(public_path($profile->profile_image)));
        File::delete(public_path($profile->profile_image));
    }

    public function test_4_approved_driver_changing_vehicle_resets_to_submitted_for_admin_reapproval(): void
    {
        Storage::fake('public');
        Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);

        $driver = User::factory()->create([
            'username' => 'drv_veh_' . uniqid(),
            'phone' => '+92316' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $driver->assignRole('driver');

        $type1 = DB::table('vehicle_types')->insertGetId([
            'name' => 'Taxi 4 Seat ' . uniqid(),
            'base_fare' => 100,
            'first_km_price' => 20,
            'other_km_price' => 15,
            'is_active' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $type2 = DB::table('vehicle_types')->insertGetId([
            'name' => 'Taxi 6 Seat ' . uniqid(),
            'base_fare' => 150,
            'first_km_price' => 30,
            'other_km_price' => 25,
            'is_active' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DriverVehicle::create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $type1,
            'vehicle_name' => 'Prius',
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_color' => 'Silver',
            'vehicle_year' => '2018',
            'vehicle_plate_number' => 'BR18FHK',
            'vehicle_images' => json_encode(['uploads/vehicle-images/1.jpg']),
            'registration_paper' => 'uploads/vehicle-registration/reg.jpg',
        ]);

        DriverVerification::create([
            'driver_id' => $driver->id,
            'status' => 'approved',
            'submitted_at' => now()->subDay(),
            'reviewed_at' => now()->subHours(12),
        ]);

        $this->actingAs($driver, 'sanctum')
            ->postJson('/api/driver/vehicle/update', [
                'vehicle_type_id' => $type2,
                'vehicle_name' => 'Civic',
                'vehicle_make' => 'Honda',
                'vehicle_model' => 'Civic',
                'vehicle_color' => 'Black',
                'vehicle_year' => '2022',
                'vehicle_plate_number' => 'ABC-999',
            ])
            ->assertOk()
            ->assertJson([
                'requires_reapproval' => true,
                'verification_status' => 'submitted',
            ]);

        $this->assertEquals('submitted', $driver->fresh()->driverVerification->status);
    }

    public function test_5_manual_ride_assignment_without_driver_auto_assigns_nearest_online_driver(): void
    {
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'assign ride', 'guard_name' => 'web']);

        $admin = User::factory()->create([
            'username' => 'adm_assign_' . uniqid(),
            'phone' => '+92317' . rand(1000000, 9999999),
            'is_active' => 'active',
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('super-admin');
        $admin->givePermissionTo('assign ride');

        $vType = DB::table('vehicle_types')->insertGetId([
            'name' => 'Auto Nearest Type ' . uniqid(),
            'base_fare' => 100,
            'first_km_price' => 20,
            'other_km_price' => 15,
            'is_active' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Far driver (~10 km away)
        $farDriver = User::factory()->create([
            'name' => 'Far Driver',
            'username' => 'far_drv_' . uniqid(),
            'phone' => '+92318' . rand(1000000, 9999999),
            'is_active' => 'active',
            'online_status' => 'online',
            'lat' => 24.9600,
            'lang' => 67.1500,
        ]);
        $farDriver->assignRole('driver');
        DriverVehicle::create(['driver_id' => $farDriver->id, 'vehicle_type_id' => $vType, 'vehicle_name' => 'Car']);
        DriverVerification::create(['driver_id' => $farDriver->id, 'status' => 'approved']);

        // Nearest driver (~0.5 km from pickup 24.8607, 67.0011)
        $nearDriver = User::factory()->create([
            'name' => 'Nearest Driver',
            'username' => 'near_drv_' . uniqid(),
            'phone' => '+92319' . rand(1000000, 9999999),
            'is_active' => 'active',
            'online_status' => 'online',
            'lat' => 24.8620,
            'lang' => 67.0020,
        ]);
        $nearDriver->assignRole('driver');
        DriverVehicle::create(['driver_id' => $nearDriver->id, 'vehicle_type_id' => $vType, 'vehicle_name' => 'Car']);
        DriverVerification::create(['driver_id' => $nearDriver->id, 'status' => 'approved']);

        $res = $this->actingAs($admin)
            ->postJson(route('dashboard.custom-rides.store'), [
                'vehicle_type_id' => $vType,
                'driver_id' => null,
                'driver_id_input' => null,
                'pickup_latitude' => '24.8607',
                'pickup_longitude' => '67.0011',
                'dropoff_latitude' => '24.9000',
                'dropoff_longitude' => '67.0500',
                'distance_km' => '6.5',
                'duration_minutes' => '15',
                'subtotal' => '450',
                'discount_amount' => '0',
                'total_fare' => '450',
                'passenger_name' => 'Test Passenger',
                'passenger_phone' => '+92345' . rand(1000000, 9999999),
            ])
            ->assertOk()
            ->json();

        $this->assertTrue($res['auto_assigned']);
        $this->assertEquals($nearDriver->id, $res['driver_id']);
        $this->assertEquals('Nearest Driver', $res['driver_name']);
    }
}
