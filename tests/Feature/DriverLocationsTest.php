<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideAssignment;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverLocationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_started_ride_appears_even_without_a_location_update(): void
    {
        $context = $this->makeContext();
        $ride = $this->makeRide($context, 'en_route');

        $response = $this->asScheduler($context)->getJson('/api/v1/drivers/locations');

        $response->assertOk()
            ->assertJsonPath('data.0.ride_id', $ride->id)
            ->assertJsonPath('data.0.vehicle_id', null)
            ->assertJsonPath('data.0.vehicle_label', null)
            ->assertJsonPath('data.0.status', 'en_route')
            ->assertJsonPath('data.0.driver_name', $context['driverUser']->name)
            ->assertJsonPath('data.0.latitude', null);
    }

    public function test_a_recent_location_is_included_for_the_active_ride(): void
    {
        $context = $this->makeContext();
        $ride = $this->makeRide($context, 'transporting');

        DB::table('driver_locations')->insert([
            'tenant_id' => $context['tenant']->id,
            'driver_profile_id' => $context['driver']->id,
            'ride_id' => $ride->id,
            'latitude' => 44.5,
            'longitude' => -88.5,
            'accuracy_meters' => 12,
            'recorded_at' => now()->subMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->asScheduler($context)->getJson('/api/v1/drivers/locations');

        $response->assertOk()
            ->assertJsonPath('data.0.ride_id', $ride->id);

        $this->assertEqualsWithDelta(44.5, (float) $response->json('data.0.latitude'), 0.0001);
    }

    public function test_an_assigned_but_not_started_ride_is_not_listed(): void
    {
        $context = $this->makeContext();
        $ride = $this->makeRide($context, 'assigned');

        $response = $this->asScheduler($context)->getJson('/api/v1/drivers/locations');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * @return array{tenant: Tenant, scheduler: User, driverUser: User, driver: DriverProfile, role: Role}
     */
    private function makeContext(): array
    {
        $tenant = Tenant::create([
            'name' => 'Acme Transit',
            'slug' => 'acme',
            'contact_email' => 'ops@acme.test',
            'is_active' => true,
        ]);
        $permission = Permission::firstOrCreate(['name' => 'drivers.view']);
        $role = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'scheduler',
        ]);
        $role->permissions()->attach($permission);

        $scheduler = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'name' => 'Kim Scheduler',
            'email' => 'kim@acme.test',
            'password' => 'password123',
            'is_active' => true,
        ]);
        $driverUser = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'name' => 'Dana Driver',
            'email' => 'dana@acme.test',
            'password' => 'password123',
            'is_active' => true,
        ]);
        $driver = DriverProfile::create([
            'tenant_id' => $tenant->id,
            'user_id' => $driverUser->id,
            'license_number' => 'D-1',
            'onboarding_status' => 'approved',
        ]);

        return compact('tenant', 'scheduler', 'driverUser', 'driver', 'role');
    }

    /**
     * @param  array{tenant: Tenant, scheduler: User, driverUser: User, driver: DriverProfile, role: Role}  $context
     */
    private function makeRide(array $context, string $statusCode): Ride
    {
        $ride = Ride::create([
            'tenant_id' => $context['tenant']->id,
            'status_id' => RideStatus::where('code', $statusCode)->firstOrFail()->id,
            'requested_by' => $context['scheduler']->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.4,
            'pickup_lng' => -88.4,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.5,
            'dropoff_lng' => -88.5,
            'scheduled_pickup_at' => now()->addHour(),
            'currency' => 'USD',
        ]);

        RideAssignment::create([
            'tenant_id' => $context['tenant']->id,
            'ride_id' => $ride->id,
            'driver_profile_id' => $context['driver']->id,
            'assigned_by' => $context['scheduler']->id,
            'assigned_at' => now(),
        ]);

        return $ride;
    }

    /**
     * @param  array{tenant: Tenant, scheduler: User, driverUser: User, driver: DriverProfile, role: Role}  $context
     */
    private function asScheduler(array $context): static
    {
        Sanctum::actingAs($context['scheduler']);

        return $this->withHeader('X-Tenant', $context['tenant']->slug);
    }
}
