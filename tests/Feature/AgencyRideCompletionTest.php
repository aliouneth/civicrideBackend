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
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Agency dispatch can mark a trip completed when the driver finished it but
 * could not access CivicRide (outage/no device). The agency jump skips the
 * driver lifecycle steps, records who closed it, and remains auditable.
 */
class AgencyRideCompletionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $scheduler;

    private User $driver;

    private DriverProfile $profile;

    /** @var array<string, RideStatus> */
    private array $statuses = [];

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

        $this->scheduler = $this->makeUser('scheduler', 'Kim Scheduler', 'kim@acme.test');
        $this->driver = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');

        $this->profile = DriverProfile::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->driver->id,
            'license_number' => 'D-1',
            'onboarding_status' => 'approved',
        ]);

        foreach (['pending', 'assigned', 'en_route', 'at_pickup', 'transporting', 'at_destination', 'completed', 'cancelled'] as $index => $code) {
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

    public function test_scheduler_can_complete_an_assigned_ride_when_driver_is_offline(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 15:00:00'));
        $ride = $this->makeRide('assigned');

        $this->asAgency($this->scheduler)
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'completed',
                'mileage_claimed' => 14.5,
                'note' => 'Driver called dispatch to report the trip completed.',
            ])
            ->assertOk()
            ->assertJsonPath('status.code', 'completed');

        $fresh = $ride->fresh();
        $this->assertSame($this->statuses['completed']->id, $fresh->status_id);
        $this->assertSame(14.5, $fresh->mileage_claimed);
        $this->assertSame('2026-12-31 15:00:00', $fresh->actual_dropoff_at?->toDateTimeString());
        $this->assertSame(1, $ride->assignments()->whereNull('unassigned_at')->count());

        $event = $ride->events()->where('to_status_id', $this->statuses['completed']->id)->firstOrFail();
        $this->assertSame($this->statuses['assigned']->id, $event->from_status_id);
        $this->assertSame($this->scheduler->id, $event->actor_id);
        $this->assertSame('Driver called dispatch to report the trip completed.', $event->metadata['note']);
        $this->assertSame(14.5, $event->metadata['mileage_claimed']);
        $this->assertTrue($event->metadata['completed_offline']);
    }

    public function test_agency_can_complete_from_any_active_status(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 15:00:00'));

        foreach (['pending', 'assigned', 'en_route', 'at_pickup', 'transporting', 'at_destination'] as $code) {
            $ride = $this->makeRide($code, withAssignment: $code !== 'pending');

            $this->asAgency($this->scheduler)
                ->postJson("/api/v1/rides/{$ride->id}/transition", [
                    'to_code' => 'completed',
                    'mileage_claimed' => 8.2,
                ])
                ->assertOk()
                ->assertJsonPath('status.code', 'completed');

            $event = $ride->events()->where('to_status_id', $this->statuses['completed']->id)->firstOrFail();
            $this->assertSame($this->scheduler->id, $event->actor_id);
            $this->assertSame($code !== 'at_destination', $event->metadata['completed_offline'] ?? false);
        }
    }

    public function test_supervisor_and_admin_can_complete_offline_trips(): void
    {
        $this->travelTo(Carbon::parse('2026-12-31 15:00:00'));

        foreach (['supervisor', 'admin'] as $role) {
            $actor = $this->makeUser($role, ucfirst($role).' User', "{$role}@acme.test");
            $ride = $this->makeRide('transporting');

            $this->asAgency($actor)
                ->postJson("/api/v1/rides/{$ride->id}/transition", [
                    'to_code' => 'completed',
                    'mileage_claimed' => 6,
                ])
                ->assertOk()
                ->assertJsonPath('status.code', 'completed');
        }
    }

    public function test_completion_still_requires_mileage_claimed(): void
    {
        $ride = $this->makeRide('assigned');

        $this->asAgency($this->scheduler)
            ->postJson("/api/v1/rides/{$ride->id}/transition", ['to_code' => 'completed'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mileage_claimed');

        $this->assertSame($this->statuses['assigned']->id, $ride->fresh()->status_id);
    }

    public function test_driver_cannot_skip_lifecycle_to_complete(): void
    {
        $ride = $this->makeRide('assigned');

        $this->actingAsClearedDriver($this->driver);
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'completed',
                'mileage_claimed' => 12,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to_code');

        $this->assertSame($this->statuses['assigned']->id, $ride->fresh()->status_id);
        $this->assertSame(0, $ride->events()->where('to_status_id', $this->statuses['completed']->id)->count());
    }

    public function test_support_team_and_terminal_rides_cannot_be_completed(): void
    {
        $ride = $this->makeRide('assigned');

        $support = $this->makeUser('support_team', 'Sam Support', 'sam@acme.test');
        $this->asAgency($support)
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'completed',
                'mileage_claimed' => 12,
            ])
            ->assertForbidden();

        foreach (['completed', 'cancelled'] as $code) {
            $terminal = $this->makeRide($code);

            $this->asAgency($this->scheduler)
                ->postJson("/api/v1/rides/{$terminal->id}/transition", [
                    'to_code' => 'completed',
                    'mileage_claimed' => 12,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('to_code');
        }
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

    private function asAgency(User $user): static
    {
        Sanctum::actingAs($user);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function makeRide(string $statusCode, bool $withAssignment = true): Ride
    {
        $ride = Ride::create([
            'tenant_id' => $this->tenant->id,
            'status_id' => $this->statuses[$statusCode]->id,
            'requested_by' => $this->scheduler->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
            'scheduled_pickup_at' => '2026-12-31 09:00:00',
            'price_cents' => 1000,
            'currency' => 'USD',
        ]);

        if ($withAssignment && ! in_array($statusCode, ['completed', 'cancelled'], true)) {
            RideAssignment::create([
                'tenant_id' => $this->tenant->id,
                'ride_id' => $ride->id,
                'driver_profile_id' => $this->profile->id,
                'assigned_by' => $this->scheduler->id,
                'assigned_at' => now(),
            ]);
        }

        return $ride;
    }
}
