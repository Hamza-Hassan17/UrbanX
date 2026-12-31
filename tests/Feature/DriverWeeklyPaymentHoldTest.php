<?php

namespace Tests\Feature;

use App\Models\DriverVehicle;
use App\Models\RiderCashLedger;
use App\Models\Ride;
use App\Models\User;
use App\Models\UserWorkspace;
use App\Models\VehicleType;
use App\Services\OfferDispatchService;
use App\Services\RiderCashService;
use App\Services\TaxiBalanceService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DriverWeeklyPaymentHoldTest extends TestCase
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

    private function makeFinanceAdmin(): User
    {
        $admin = $this->makeUser('finance');
        $perm = Permission::firstOrCreate(['name' => 'export payroll', 'guard_name' => 'web']);
        $admin->givePermissionTo($perm);
        UserWorkspace::firstOrCreate(['user_id' => $admin->id, 'workspace' => 'platform']);

        return $admin;
    }

    public function test_tuesday_noon_payment_hold_blocks_driver_and_finance_admin_can_extend_unfreeze_and_reapply(): void
    {
        // Freeze time to Tuesday 12:30 PM PKT (30 minutes past the Tuesday 12:00 PM cutoff)
        $tuesdayAfterNoon = Carbon::create(2026, 12, 29, 12, 30, 0, 'Asia/Karachi');
        $this->travelTo($tuesdayAfterNoon);

        $vt = new VehicleType();
        $vt->forceFill([
            'name' => 'Hold Sedan ' . uniqid(),
            'base_fare' => 150,
            'first_km_price' => 50,
            'other_km_price' => 30,
            'is_delivery' => '0',
            'is_active' => 'active',
        ])->save();

        $driver = $this->makeUser('driver');
        $driver->forceFill(['lat' => '24.8600', 'lang' => '67.0000', 'online_status' => 'online'])->save();

        DriverVehicle::create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vt->id,
            'vehicle_name' => 'Corolla',
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Altis',
            'vehicle_color' => 'White',
            'vehicle_year' => '2022',
            'vehicle_plate_number' => 'KHI-' . random_int(100, 999),
        ]);

        $passenger = $this->makeUser('user');
        $ride = new Ride();
        $ride->forceFill([
            'passenger_id' => $passenger->id,
            'vehicle_type_id' => $vt->id,
            'pickup_latitude' => '24.8610',
            'pickup_longitude' => '67.0010',
            'dropoff_latitude' => '24.8700',
            'dropoff_longitude' => '67.0100',
            'subtotal' => 500,
            'total_fare' => 500,
            'requested_at' => now(),
            'status' => 'requested',
            'ride_type' => 'ride',
        ])->save();

        // Driver accrued PKR 450 dues on Monday (before Tuesday 12:00 PM cutoff)
        $entry = RiderCashLedger::create([
            'rider_id' => $driver->id,
            'entry_type' => 'owed',
            'amount' => 450,
            'balance_after' => 450,
            'reference_type' => Ride::class,
            'reference_id' => $ride->id,
        ]);
        $mondayUtc = Carbon::create(2026, 12, 28, 15, 0, 0, 'Asia/Karachi')->timezone(config('app.timezone', 'UTC'));
        RiderCashLedger::whereKey($entry->id)->update(['created_at' => $mondayUtc]);

        // 1. Hold is active right after Tuesday 12:00 PM
        $status = TaxiBalanceService::paymentHoldStatus($driver);
        $this->assertTrue($status['is_on_hold']);
        $this->assertSame('on_hold', $status['status']);
        $this->assertSame('Clear your dues/payment', $status['message']);
        $this->assertEquals(450.0, $status['overdue_amount']);

        // 2. Dispatch skips the driver on hold
        $this->assertNull(OfferDispatchService::findNextEligibleDriver($ride));

        // 3. Driver APIs block go-online, get-rides, accept-ride, and expose payment_hold on earnings & online-status
        Sanctum::actingAs($driver, ['*']);

        $this->postJson('/api/driver/go-online', ['latitude' => 24.86, 'longitude' => 67.00])
            ->assertForbidden()
            ->assertJsonPath('message', 'Clear your dues/payment')
            ->assertJsonPath('offer_block_reason', 'weekly_payment_hold')
            ->assertJsonPath('payment_hold.is_on_hold', true);

        $this->getJson('/api/driver/online-status')
            ->assertOk()
            ->assertJsonPath('payment_hold.is_on_hold', true)
            ->assertJsonPath('payment_hold.message', 'Clear your dues/payment');

        $this->getJson('/api/driver/get-rides')
            ->assertOk()
            ->assertJsonPath('rides', [])
            ->assertJsonPath('message', 'Clear your dues/payment')
            ->assertJsonPath('offer_block_reason', 'weekly_payment_hold');

        $this->postJson('/api/driver/accept-ride', ['ride_id' => $ride->id])
            ->assertForbidden()
            ->assertJsonPath('message', 'Clear your dues/payment');

        $this->getJson('/api/driver/earnings')
            ->assertOk()
            ->assertJsonPath('payment_hold.is_on_hold', true)
            ->assertJsonPath('payment_hold.message', 'Clear your dues/payment');

        // 4. Finance Admin can view Driver Payment Holds tab & extend deadline by 24 hours
        $admin = $this->makeFinanceAdmin();
        $this->actingAs($admin)->get(route('dashboard.finance.payment-holds.index'))
            ->assertOk()
            ->assertSee($driver->name)
            ->assertSee('On Hold');

        $this->actingAs($admin)->post(route('dashboard.finance.payment-holds.extend', $driver->id), [
            'extend_hours' => 24,
            'note' => 'Promised to pay by Wednesday noon',
        ])->assertRedirect();

        $driver->refresh();
        $this->assertFalse(TaxiBalanceService::isPaymentHoldActive($driver));
        $this->assertSame('extended', TaxiBalanceService::paymentHoldStatus($driver)['status']);
        $this->assertSame($driver->id, OfferDispatchService::findNextEligibleDriver($ride)?->id);

        // 5. Re-apply hold puts driver back on hold
        $this->actingAs($admin)->post(route('dashboard.finance.payment-holds.reapply', $driver->id))
            ->assertRedirect();
        $driver->refresh();
        $this->assertTrue(TaxiBalanceService::isPaymentHoldActive($driver));

        // 6. Manual unfreeze allows driver to continue for this cycle
        $this->actingAs($admin)->post(route('dashboard.finance.payment-holds.unfreeze', $driver->id))
            ->assertRedirect();
        $driver->refresh();
        $this->assertFalse(TaxiBalanceService::isPaymentHoldActive($driver));
        $this->assertSame('unfrozen', TaxiBalanceService::paymentHoldStatus($driver)['status']);

        // 7. Re-apply and then settle the PKR 450 balance -> automatically clears hold
        $this->actingAs($admin)->post(route('dashboard.finance.payment-holds.reapply', $driver->id))
            ->assertRedirect();
        $driver->refresh();
        $this->assertTrue(TaxiBalanceService::isPaymentHoldActive($driver));

        RiderCashService::recordSettlement($driver->id, 450, 'meezan', 'Cleared weekly dues', $driver->id);
        $this->assertFalse(TaxiBalanceService::isPaymentHoldActive($driver->fresh()));
        $this->assertSame('clear', TaxiBalanceService::paymentHoldStatus($driver->fresh())['status']);
    }
}
