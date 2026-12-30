<?php

namespace Tests\Feature;

use App\Models\Ride;
use App\Models\User;
use App\Services\RiderCashService;
use App\Services\TaxiBalanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DriverEarningsOwedBreakdownTest extends TestCase
{
    use DatabaseTransactions;

    public function test_earnings_api_exposes_separate_sst_and_commission_owed_with_fifo_settlement(): void
    {
        Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'web']);

        $driver = User::factory()->create([
            'username' => 'drv_owed_' . uniqid(),
            'phone' => '+92301' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $driver->assignRole('driver');

        $passenger = User::factory()->create([
            'username' => 'pax_owed_' . uniqid(),
            'phone' => '+92302' . rand(1000000, 9999999),
            'is_active' => 'active',
        ]);
        $passenger->assignRole('user');

        $vehicleTypeId = DB::table('vehicle_types')->value('id') ?? DB::table('vehicle_types')->insertGetId([
            'name' => 'Test Car ' . uniqid(),
            'base_fare' => 100,
            'first_km_price' => 20,
            'other_km_price' => 15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Zero balance check
        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJson([
                'sst_owed' => 0,
                'commission_owed' => 0,
                'total_owed' => 0,
            ]);

        // Ride 1 (driver-paid legacy): commission 80 + sst 20 = 100
        $ride1 = Ride::create([
            'passenger_id' => $passenger->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vehicleTypeId,
            'pickup_latitude' => 24.86,
            'pickup_longitude' => 67.00,
            'dropoff_latitude' => 24.90,
            'dropoff_longitude' => 67.05,
            'distance_km' => 5,
            'subtotal' => 500,
            'total_fare' => 500,
            'status' => 'completed',
            'ride_type' => 'ride',
            'payment_method' => 'cash',
            'completed_at' => now(),
            'fare_breakdown' => [
                'rider_gross' => 500,
                'commission_amount' => 80,
                'sst_amount' => 20,
                'rider_net' => 400,
            ],
        ]);
        TaxiBalanceService::recordOwed($driver->id, 100.00, Ride::class, $ride1->id);

        // Ride 2 (customer-paid fee + sst): platform fee 150 + customer sst 50 = 200
        $ride2 = Ride::create([
            'passenger_id' => $passenger->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vehicleTypeId,
            'pickup_latitude' => 24.86,
            'pickup_longitude' => 67.00,
            'dropoff_latitude' => 24.92,
            'dropoff_longitude' => 67.08,
            'distance_km' => 8,
            'subtotal' => 1000,
            'total_fare' => 1000,
            'status' => 'completed',
            'ride_type' => 'ride',
            'payment_method' => 'cash',
            'completed_at' => now(),
            'fare_breakdown' => [
                'rider_gross' => 1000,
                'customer_platform_fee' => 150,
                'commission_amount' => 0,
                'customer_sst' => 50,
                'sst_amount' => 0,
                'rider_net' => 1000,
            ],
        ]);
        TaxiBalanceService::recordOwed($driver->id, 200.00, Ride::class, $ride2->id);

        // Combined owed: sst = 20 + 50 = 70, commission = 80 + 150 = 230, total = 300
        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJson([
                'outstanding_balance' => 300,
                'sst_owed' => 70,
                'commission_owed' => 230,
                'total_owed' => 300,
            ]);

        // Settle Rs. 100 -> FIFO clears Ride 1 completely, leaving Ride 2 (sst 50, commission 150, total 200)
        RiderCashService::recordSettlement($driver->id, 100.00, 'meezan', 'Partial test', $driver->id);
        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJson([
                'outstanding_balance' => 200,
                'sst_owed' => 50,
                'commission_owed' => 150,
                'total_owed' => 200,
            ]);

        // Settle remaining Rs. 200 -> all zeros
        RiderCashService::recordSettlement($driver->id, 200.00, 'meezan', 'Full test', $driver->id);
        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJson([
                'outstanding_balance' => 0,
                'sst_owed' => 0,
                'commission_owed' => 0,
                'total_owed' => 0,
            ]);
    }
}
