<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Agency staff (supervisor, admin, scheduler) can add a driver directly. The
 * account is created with a one-time temporary password and the first login
 * forces a password change; drivers and support staff cannot add drivers.
 */
class DriverManagementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $supervisor;

    private User $scheduler;

    private User $driverUser;

    private User $supportUser;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->tenant = Tenant::create([
            'name' => 'Acme Transit',
            'slug' => 'acme',
            'contact_email' => 'ops@acme.test',
            'is_active' => true,
        ]);
        $this->tenant->settings()->create(['timezone' => 'UTC', 'currency' => 'USD']);
        RolePermissionSeeder::seedTenantRoles($this->tenant);

        $this->supervisor = $this->makeUser('supervisor', 'Sam Supervisor', 'sam@acme.test');
        $this->scheduler = $this->makeUser('scheduler', 'Kim Scheduler', 'kim@acme.test');
        $this->driverUser = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');
        $this->supportUser = $this->makeUser('support_team', 'Rae Support', 'rae@acme.test');
    }

    public function test_scheduler_can_add_a_driver_with_a_temporary_password(): void
    {
        $response = $this->asScheduler()
            ->postJson('/api/v1/drivers', $this->driverPayload())
            ->assertCreated()
            ->assertJsonPath('driver.user.name', 'Nova Driver')
            ->assertJsonPath('driver.user.email', 'nova@acme.test')
            ->assertJsonPath('driver.onboarding_status', 'pending');

        $temporaryPassword = $response->json('temporary_password');
        $this->assertIsString($temporaryPassword);
        $this->assertSame(16, strlen($temporaryPassword));

        $user = User::where('email', 'nova@acme.test')->firstOrFail();
        $this->assertSame($this->tenant->id, $user->tenant_id);
        $this->assertTrue($user->must_change_password);
        $this->assertSame('driver', $user->role->name);

        $profile = DriverProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($this->tenant->id, $profile->tenant_id);
        $this->assertSame('D-42', $profile->license_number);
        $this->assertSame('555-0100', $user->phone);

        // The one-time password works and the login response demands a change.
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson('/api/v1/auth/login', [
                'email' => 'nova@acme.test',
                'password' => $temporaryPassword,
            ])
            ->assertOk()
            ->assertJsonPath('must_change_password', true)
            ->assertJsonPath('user.email', 'nova@acme.test');
    }

    public function test_supervisor_can_add_an_already_approved_driver(): void
    {
        Sanctum::actingAs($this->supervisor);

        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson('/api/v1/drivers', $this->driverPayload([
                'onboarding_status' => 'approved',
            ]))
            ->assertCreated()
            ->assertJsonPath('driver.onboarding_status', 'approved')
            ->assertJsonPath('driver.approved_by', $this->supervisor->id);
    }

    public function test_drivers_and_support_staff_cannot_add_drivers(): void
    {
        Sanctum::actingAs($this->driverUser);
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson('/api/v1/drivers', $this->driverPayload(['email' => 'x@acme.test']))
            ->assertForbidden();

        Sanctum::actingAs($this->supportUser);
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson('/api/v1/drivers', $this->driverPayload(['email' => 'y@acme.test']))
            ->assertForbidden();
    }

    public function test_a_duplicate_email_in_the_agency_is_rejected(): void
    {
        $this->asScheduler()
            ->postJson('/api/v1/drivers', $this->driverPayload(['email' => 'dana@acme.test']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertSame(1, User::where('email', 'dana@acme.test')->count());
    }

    public function test_vehicle_details_remain_optional(): void
    {
        $this->asScheduler()
            ->postJson('/api/v1/drivers', $this->driverPayload([
                'vehicle_make' => null,
                'vehicle_model' => null,
                'vehicle_year' => null,
                'vehicle_color' => null,
                'vehicle_plate' => null,
            ]))
            ->assertCreated()
            ->assertJsonPath('driver.vehicle_make', null);
    }

    public function test_licence_details_remain_optional_for_a_fleet_driver(): void
    {
        $this->asScheduler()
            ->postJson('/api/v1/drivers', $this->driverPayload([
                'license_number' => null,
                'license_expiry' => null,
                'vehicle_make' => null,
                'vehicle_model' => null,
                'vehicle_year' => null,
                'vehicle_color' => null,
                'vehicle_plate' => null,
            ]))
            ->assertCreated()
            ->assertJsonPath('driver.license_number', null)
            ->assertJsonPath('driver.vehicle_make', null);
    }

    public function test_platform_admins_must_name_the_target_agency(): void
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

        $this->withHeader('X-Tenant', 'platform')
            ->postJson('/api/v1/drivers', $this->driverPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('agency_id');

        $this->withHeader('X-Tenant', 'platform')
            ->postJson('/api/v1/drivers', $this->driverPayload(['agency_id' => $this->tenant->id]))
            ->assertCreated()
            ->assertJsonPath('driver.user.email', 'nova@acme.test');

        $this->assertSame(
            $this->tenant->id,
            User::where('email', 'nova@acme.test')->firstOrFail()->tenant_id
        );
    }

    /** @return array<string, mixed> */
    private function driverPayload(array $overrides = []): array
    {
        return [
            'name' => 'Nova Driver',
            'email' => 'nova@acme.test',
            'phone' => '555-0100',
            'home_address' => '1 Main St, Appleton, WI',
            'home_lat' => 44.2619,
            'home_lng' => -88.4154,
            'license_number' => 'D-42',
            'license_expiry' => now()->addYear()->toDateString(),
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Prius',
            'vehicle_year' => 2022,
            'vehicle_color' => 'Silver',
            'vehicle_plate' => 'NOVA-1',
            'seats' => 4,
            ...$overrides,
        ];
    }

    private function makeUser(string $roleName, string $name, string $email): User
    {
        return User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => Role::where('tenant_id', $this->tenant->id)->where('name', $roleName)->firstOrFail()->id,
            'name' => $name,
            'email' => $email,
            'password' => 'password123',
            'is_active' => true,
        ]);
    }

    private function asScheduler(): static
    {
        Sanctum::actingAs($this->scheduler);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }
}
