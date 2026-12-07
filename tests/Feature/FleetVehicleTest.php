<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Agency-owned fleet: tenant opt-in, vehicle management, driver assignment and
 * the vehicle snapshot written onto ride assignments.
 */
class FleetVehicleTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $otherTenant;

    private User $supervisor;

    private User $scheduler;

    private User $driverUser;

    private DriverProfile $profile;

    /** @var array<string, RideStatus> */
    private array $statuses = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->tenant = $this->makeTenant('acme');
        $this->tenant->settings()->update(['agency_owns_fleet' => true]);
        RolePermissionSeeder::seedTenantRoles($this->tenant);

        $this->otherTenant = $this->makeTenant('beta');
        RolePermissionSeeder::seedTenantRoles($this->otherTenant);

        $this->supervisor = $this->makeUser($this->tenant, 'supervisor', 'Sam Supervisor', 'sam@acme.test');
        $this->scheduler = $this->makeUser($this->tenant, 'scheduler', 'Kim Scheduler', 'kim@acme.test');
        $this->driverUser = $this->makeUser($this->tenant, 'driver', 'Dana Driver', 'dana@acme.test');
        $this->profile = $this->makeProfile($this->driverUser, 'D-1');

        foreach (['pending', 'assigned', 'en_route', 'at_pickup', 'transporting', 'completed', 'cancelled'] as $index => $code) {
            $this->statuses[$code] = RideStatus::firstOrCreate(
                ['code' => $code],
                [
                    'label' => ucfirst(str_replace('_', ' ', $code)),
                    'sort_order' => $index + 1,
                    'is_terminal' => in_array($code, ['completed', 'cancelled'], true),
                    'allows_assignment' => in_array($code, ['pending', 'assigned'], true),
                ],
            );
        }
    }

    public function test_platform_creation_records_the_fleet_choice(): void
    {
        $platformAdmin = User::create([
            'tenant_id' => null,
            'role_id' => $this->tenant->roles()->where('name', 'supervisor')->value('id'),
            'name' => 'Pat Platform',
            'email' => 'platform@civicride.test',
            'password' => 'Sup3rvisorPass!',
            'is_platform_admin' => true,
        ]);

        Sanctum::actingAs($platformAdmin);
        $this->postJson('/api/v1/platform/tenants', [
            'name' => 'Fleet Transit',
            'slug' => 'fleet-transit',
            'contact_email' => 'ops@fleet.test',
            'agency_owns_fleet' => true,
            'supervisor' => [
                'name' => 'Fay Fleet',
                'email' => 'fay@fleet.test',
                'password' => 'Sup3rvisorPass!',
                'password_confirmation' => 'Sup3rvisorPass!',
            ],
        ])->assertCreated();

        $created = Tenant::where('slug', 'fleet-transit')->firstOrFail();
        $this->assertTrue($created->settings->agency_owns_fleet);
    }

    public function test_the_public_agency_list_exposes_the_fleet_choice(): void
    {
        $agencies = collect($this->getJson('/api/v1/agencies')->assertOk()->json());

        $acme = $agencies->firstWhere('slug', 'acme');
        $beta = $agencies->firstWhere('slug', 'beta');
        $this->assertTrue($acme['agency_owns_fleet']);
        $this->assertFalse($beta['agency_owns_fleet']);
    }

    public function test_dispatch_can_create_list_and_update_vehicles(): void
    {
        $created = $this->asScheduler()->postJson('/api/v1/vehicles', $this->vehiclePayload([
            'plate' => 'ABC-123',
            'label' => 'Van 3',
        ]))->assertCreated();

        $vehicleId = $created->json('id');
        $created->assertJsonPath('plate', 'ABC-123');

        $this->asScheduler()
            ->getJson('/api/v1/vehicles')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $vehicleId);

        $this->asScheduler()
            ->patchJson("/api/v1/vehicles/{$vehicleId}", ['status' => 'maintenance'])
            ->assertOk()
            ->assertJsonPath('status', 'maintenance');
    }

    public function test_drivers_cannot_view_or_manage_the_fleet(): void
    {
        $vehicle = $this->makeVehicle('XYZ-999');

        $this->asDriver()->getJson('/api/v1/vehicles')->assertForbidden();
        $this->asDriver()->postJson('/api/v1/vehicles', $this->vehiclePayload())->assertForbidden();
        $this->asDriver()->patchJson("/api/v1/vehicles/{$vehicle->id}", ['status' => 'retired'])->assertForbidden();
    }

    public function test_vehicles_are_tenant_scoped_and_plates_are_unique_per_agency(): void
    {
        $otherVehicle = Vehicle::create([
            'tenant_id' => $this->otherTenant->id,
            ...$this->vehiclePayload(['plate' => 'BETA-1']),
        ]);

        $this->asScheduler()
            ->getJson('/api/v1/vehicles')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->asScheduler()
            ->patchJson("/api/v1/vehicles/{$otherVehicle->id}", ['status' => 'retired'])
            ->assertNotFound();

        $this->asScheduler()->postJson('/api/v1/vehicles', $this->vehiclePayload(['plate' => 'DUP-1']))->assertCreated();
        $this->asScheduler()
            ->postJson('/api/v1/vehicles', $this->vehiclePayload(['plate' => 'DUP-1']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plate');
    }

    public function test_a_vehicle_can_be_assigned_to_only_one_driver_and_must_be_active(): void
    {
        $vehicle = $this->makeVehicle('ASG-1');
        $secondVehicle = $this->makeVehicle('ASG-2');
        $inactive = $this->makeVehicle('ASG-3', ['status' => 'maintenance']);

        $this->asScheduler()
            ->patchJson("/api/v1/drivers/{$this->profile->id}", ['default_vehicle_id' => $vehicle->id])
            ->assertOk()
            ->assertJsonPath('default_vehicle.id', $vehicle->id);

        $otherUser = $this->makeUser($this->tenant, 'driver', 'Rico Driver', 'rico@acme.test');
        $otherProfile = $this->makeProfile($otherUser, 'D-2');
        $thirdUser = $this->makeUser($this->tenant, 'driver', 'Tess Driver', 'tess@acme.test');
        $thirdProfile = $this->makeProfile($thirdUser, 'D-3');

        $this->asScheduler()
            ->patchJson("/api/v1/drivers/{$otherProfile->id}", ['default_vehicle_id' => $vehicle->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default_vehicle_id');

        $this->asScheduler()
            ->patchJson("/api/v1/drivers/{$otherProfile->id}", ['default_vehicle_id' => $secondVehicle->id])
            ->assertOk();

        $this->asScheduler()
            ->patchJson("/api/v1/drivers/{$thirdProfile->id}", ['default_vehicle_id' => $inactive->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('default_vehicle_id');
    }

    public function test_ride_assignment_snapshots_the_drivers_fleet_vehicle(): void
    {
        $vehicle = $this->makeVehicle('SNAP-1');
        $this->profile->update(['default_vehicle_id' => $vehicle->id]);

        $ride = $this->makeRide('pending', now()->addDay()->setTime(9, 0));

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->profile->id])
            ->assertCreated()
            ->assertJsonPath('vehicle.id', $vehicle->id);

        $this->assertSame($vehicle->id, $ride->fresh('activeAssignment')->activeAssignment->vehicle_id);
    }

    public function test_both_legs_of_a_roundtrip_use_the_same_vehicle(): void
    {
        $vehicle = $this->makeVehicle('TRIP-1');
        $this->profile->update(['default_vehicle_id' => $vehicle->id]);

        $return = $this->makeRide('pending', now()->addDay()->setTime(15, 0));
        $outbound = $this->makeRide('pending', now()->addDay()->setTime(9, 0), ['return_ride_id' => $return->id]);

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$outbound->id}/assign", ['driver_profile_id' => $this->profile->id])
            ->assertCreated();

        $this->assertSame($vehicle->id, $outbound->fresh('activeAssignment')->activeAssignment->vehicle_id);
        $this->assertSame($vehicle->id, $return->fresh('activeAssignment')->activeAssignment->vehicle_id);
    }

    public function test_a_driver_without_a_fleet_vehicle_keeps_a_null_snapshot(): void
    {
        $ride = $this->makeRide('pending', now()->addDay()->setTime(9, 0));

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->profile->id])
            ->assertCreated()
            ->assertJsonPath('vehicle', null);

        $this->assertNull($ride->fresh('activeAssignment')->activeAssignment->vehicle_id);
    }

    public function test_a_vehicle_with_ride_history_cannot_be_deleted(): void
    {
        $used = $this->makeVehicle('HIST-1');
        $this->profile->update(['default_vehicle_id' => $used->id]);

        $ride = $this->makeRide('pending', now()->addDay()->setTime(9, 0));
        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->profile->id])
            ->assertCreated();

        $this->asScheduler()
            ->deleteJson("/api/v1/vehicles/{$used->id}")
            ->assertUnprocessable();

        $unused = $this->makeVehicle('HIST-2');
        $this->asScheduler()->deleteJson("/api/v1/vehicles/{$unused->id}")->assertNoContent();
        $this->assertNull(Vehicle::find($unused->id));
    }

    public function test_only_management_can_toggle_the_fleet_setting(): void
    {
        $this->asScheduler()
            ->patchJson('/api/v1/tenant/settings', ['agency_owns_fleet' => false])
            ->assertForbidden();

        $this->asSupervisor()
            ->patchJson('/api/v1/tenant/settings', ['agency_owns_fleet' => false])
            ->assertOk()
            ->assertJsonPath('agency_owns_fleet', false);

        $this->assertFalse($this->tenant->settings()->first()->agency_owns_fleet);
    }

    public function test_fleet_agency_driver_registration_does_not_require_vehicle_details(): void
    {
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson('/api/v1/auth/register', [
                'name' => 'Nova Driver',
                'email' => 'nova@acme.test',
                'license_number' => 'D-99',
                'license_expiry' => now()->addYear()->toDateString(),
                'password' => 'Sup3rvisorPass!',
                'password_confirmation' => 'Sup3rvisorPass!',
                'turnstile_token' => 'test',
            ])
            ->assertCreated()
            ->assertJsonPath('user.driver_profile.vehicle_make', null);
    }

    public function test_non_fleet_agency_driver_registration_still_requires_vehicle_details(): void
    {
        $this->withHeader('X-Tenant', $this->otherTenant->slug)
            ->postJson('/api/v1/auth/register', [
                'name' => 'Nova Driver',
                'email' => 'nova@beta.test',
                'license_number' => 'D-99',
                'license_expiry' => now()->addYear()->toDateString(),
                'password' => 'Sup3rvisorPass!',
                'password_confirmation' => 'Sup3rvisorPass!',
                'turnstile_token' => 'test',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vehicle_make', 'vehicle_model', 'vehicle_year', 'vehicle_color', 'vehicle_plate']);
    }

    /** @param array<string, mixed> $overrides */
    private function vehiclePayload(array $overrides = []): array
    {
        return [
            'make' => 'Ford',
            'model' => 'Transit',
            'year' => 2024,
            'color' => 'White',
            'plate' => 'FLT-001',
            'seats' => 6,
            'type' => 'van',
            'status' => 'active',
            ...$overrides,
        ];
    }

    private function makeVehicle(string $plate, array $overrides = []): Vehicle
    {
        return Vehicle::create([
            'tenant_id' => $this->tenant->id,
            ...$this->vehiclePayload(['plate' => $plate, ...$overrides]),
        ]);
    }

    private function makeTenant(string $slug): Tenant
    {
        $tenant = Tenant::create([
            'name' => ucfirst($slug).' Transit',
            'slug' => $slug,
            'contact_email' => 'ops@'.$slug.'.test',
            'is_active' => true,
        ]);
        $tenant->settings()->create(['timezone' => 'UTC', 'currency' => 'USD']);

        return $tenant;
    }

    private function makeUser(Tenant $tenant, string $roleName, string $name, string $email): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'role_id' => Role::where('tenant_id', $tenant->id)->where('name', $roleName)->firstOrFail()->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password123',
            'is_active' => true,
        ]);
    }

    private function makeProfile(User $user, string $license): DriverProfile
    {
        return DriverProfile::create([
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->id,
            'license_number' => $license,
            'onboarding_status' => 'approved',
        ]);
    }

    private function makeRide(string $status, \DateTimeInterface $pickupAt, array $overrides = []): Ride
    {
        return Ride::create([
            'tenant_id' => $this->tenant->id,
            'status_id' => $this->statuses[$status]->id,
            'requested_by' => $this->scheduler->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
            'scheduled_pickup_at' => $pickupAt,
            'price_cents' => 1000,
            'currency' => 'USD',
            ...$overrides,
        ]);
    }

    private function asScheduler(): static
    {
        Sanctum::actingAs($this->scheduler);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function asSupervisor(): static
    {
        Sanctum::actingAs($this->supervisor);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function asDriver(): static
    {
        Sanctum::actingAs($this->driverUser);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }
}
