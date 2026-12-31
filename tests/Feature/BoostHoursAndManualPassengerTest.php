<?php

namespace Tests\Feature;

use App\Models\BoostHour;
use App\Models\Ride;
use App\Models\User;
use App\Models\UserWorkspace;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BoostHoursAndManualPassengerTest extends TestCase
{
    use DatabaseTransactions;

    private function makeAdmin(array $workspaces, array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create([
            'username' => 'adm_' . uniqid(),
            'phone' => '03' . random_int(100000000, 999999999),
            'is_active' => 'active',
        ]);
        $admin->assignRole($role);
        foreach ($permissions as $p) {
            $admin->givePermissionTo(Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']));
        }
        foreach ($workspaces as $ws) {
            UserWorkspace::firstOrCreate(['user_id' => $admin->id, 'workspace' => $ws]);
        }

        return $admin;
    }

    public function test_manual_ride_details_shows_booked_passenger_name_instead_of_linked_account_name(): void
    {
        $admin = $this->makeAdmin(['rides'], ['view ride']);
        $existingAccount = User::factory()->create([
            'name' => 'Kfc Garforth',
            'username' => 'kfc_' . uniqid(),
            'phone' => '03212620481',
            'is_active' => 'active',
        ]);

        $vt = new VehicleType();
        $vt->forceFill([
            'name' => 'Taxi 4 seat ' . uniqid(),
            'base_fare' => 200,
            'first_km_price' => 80,
            'other_km_price' => 80,
            'is_delivery' => '0',
            'is_active' => 'active',
        ])->save();

        $ride = new Ride();
        $ride->forceFill([
            'passenger_id' => $existingAccount->id,
            'booking_passenger_name' => 'Ali Raza Manual',
            'vehicle_type_id' => $vt->id,
            'pickup_latitude' => '24.8600',
            'pickup_longitude' => '67.0000',
            'dropoff_latitude' => '24.8700',
            'dropoff_longitude' => '67.0100',
            'subtotal' => 500,
            'total_fare' => 500,
            'requested_at' => now(),
            'status' => 'requested',
            'ride_type' => 'ride',
        ])->save();

        $this->actingAs($admin)->get(route('dashboard.rides.show', $ride->id))
            ->assertOk()
            ->assertSee('Ali Raza Manual')
            ->assertDontSee('Kfc Garforth');
    }

    public function test_boost_hours_are_separated_between_rides_and_food_delivery(): void
    {
        $admin = $this->makeAdmin(['rides', 'delivery'], ['view boost hour', 'create boost hour', 'view ride', 'view delivery']);

        BoostHour::query()->delete();

        // Create a ride-only boost hour (18:00 - 20:00, 1.4x)
        $this->actingAs($admin)->post(route('dashboard.boost-hours.store'), [
            'service_type' => 'ride',
            'start' => '18:00',
            'end' => '20:00',
            'multiplier' => 1.4,
        ])->assertRedirect();

        // Create a delivery-only boost hour (12:00 - 14:00, 1.8x)
        $this->actingAs($admin)->post(route('dashboard.boost-hours.store'), [
            'service_type' => 'delivery',
            'start' => '12:00',
            'end' => '14:00',
            'multiplier' => 1.8,
        ])->assertRedirect();

        // Rides list shows 1.4, NOT 1.8
        $this->actingAs($admin)->get(route('dashboard.boost-hours.index', ['service_type' => 'ride']))
            ->assertOk()
            ->assertSee('1.4')
            ->assertDontSee('1.8');

        // Delivery list shows 1.8, NOT 1.4
        $this->actingAs($admin)->get(route('dashboard.boost-hours.index', ['service_type' => 'delivery']))
            ->assertOk()
            ->assertSee('1.8')
            ->assertDontSee('1.4');

        // A delivery requested at 19:00 PKT must NOT get the 1.4x ride boost!
        $vt = new VehicleType();
        $vt->forceFill([
            'name' => 'Bike ' . uniqid(),
            'base_fare' => 80,
            'first_km_price' => 50,
            'other_km_price' => 30,
            'is_delivery' => '1',
            'is_active' => 'active',
        ])->save();

        $customer = User::factory()->create([
            'username' => 'cust_' . uniqid(),
            'phone' => '03' . random_int(100000000, 999999999),
            'is_active' => 'active',
        ]);

        $sevenPmPkt = Carbon::create(2026, 12, 30, 19, 0, 0, 'Asia/Karachi')->timezone(config('app.timezone', 'UTC'));

        $delivery = new Ride();
        $delivery->forceFill([
            'passenger_id' => $customer->id,
            'vehicle_type_id' => $vt->id,
            'pickup_latitude' => '24.8600',
            'pickup_longitude' => '67.0000',
            'dropoff_latitude' => '24.8700',
            'dropoff_longitude' => '67.0100',
            'subtotal' => 200,
            'total_fare' => 200,
            'requested_at' => $sevenPmPkt,
            'status' => 'requested',
            'ride_type' => 'delivery',
        ])->save();

        $this->actingAs($admin)->get(route('dashboard.delivery.show', $delivery->id))
            ->assertOk()
            ->assertDontSee('1.4x Boost');
    }
}
