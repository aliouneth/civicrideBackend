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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A split roundtrip is one booking. A driver who cancels a started ride may
 * close the linked return leg in the same request, so the pair never ends up
 * half-cancelled with a live return ride in the driver's job list.
 */
class CancelRideWithReturnTest extends TestCase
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
        $this->profile = $this->makeProfile($this->driver, 'D-1');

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

    public function test_cancelling_a_started_ride_can_cancel_its_return_leg(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('en_route');

        $this->asDriver()
            ->postJson("/api/v1/rides/{$outbound->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
                'cancel_return_ride' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status.code', 'cancelled');

        $this->assertSame($this->statuses['cancelled']->id, $outbound->fresh()->status_id);
        $this->assertSame($this->statuses['cancelled']->id, $return->fresh()->status_id);
        $this->assertSame('other', $outbound->fresh()->cancelled_reason);
        $this->assertSame('other', $return->fresh()->cancelled_reason);

        foreach ([$outbound, $return] as $ride) {
            $event = $ride->events()->where('to_status_id', $this->statuses['cancelled']->id)->firstOrFail();
            $this->assertSame($this->driver->id, $event->actor_id);
            $this->assertSame('other', $event->metadata['reason']);
        }

        $returnEvent = $return->events()->where('to_status_id', $this->statuses['cancelled']->id)->firstOrFail();
        $this->assertSame($outbound->id, $returnEvent->metadata['linked_ride_id']);
    }

    public function test_a_driver_can_keep_the_return_leg_when_cancelling_a_started_ride(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('at_pickup');

        $this->asDriver()
            ->postJson("/api/v1/rides/{$outbound->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
            ])
            ->assertOk();

        $this->assertSame($this->statuses['cancelled']->id, $outbound->fresh()->status_id);
        $this->assertSame($this->statuses['assigned']->id, $return->fresh()->status_id);
        $this->assertSame(0, $return->events()->where('to_status_id', $this->statuses['cancelled']->id)->count());
    }

    public function test_the_return_flag_is_harmless_when_a_ride_has_no_return_leg(): void
    {
        $ride = $this->createRide('en_route');

        $this->asDriver()
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
                'cancel_return_ride' => true,
            ])
            ->assertOk()
            ->assertJsonPath('status.code', 'cancelled');

        $this->assertSame($this->statuses['cancelled']->id, $ride->fresh()->status_id);
    }

    public function test_a_driver_cannot_cancel_a_return_leg_assigned_to_someone_else(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('en_route');
        $otherUser = $this->makeUser('driver', 'Rico Driver', 'rico@acme.test');
        $otherProfile = $this->makeProfile($otherUser, 'D-2');

        $return->assignments()->whereNull('unassigned_at')->update(['unassigned_at' => now()]);
        $this->assign($return, $otherProfile);

        $this->asDriver()
            ->postJson("/api/v1/rides/{$outbound->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
                'cancel_return_ride' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cancel_return_ride');

        $this->assertSame($this->statuses['en_route']->id, $outbound->fresh()->status_id);
        $this->assertSame($this->statuses['assigned']->id, $return->fresh()->status_id);
        $this->assertSame(0, $outbound->events()->where('to_status_id', $this->statuses['cancelled']->id)->count());
        $this->assertSame(0, $return->events()->where('to_status_id', $this->statuses['cancelled']->id)->count());
    }

    public function test_a_ride_can_still_be_cancelled_after_the_passenger_is_picked_up(): void
    {
        $ride = $this->createRide('transporting');

        $this->asDriver()
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
            ])
            ->assertOk()
            ->assertJsonPath('status.code', 'cancelled');

        $this->assertSame($this->statuses['cancelled']->id, $ride->fresh()->status_id);
    }

    public function test_a_ride_can_still_be_cancelled_after_reaching_the_destination(): void
    {
        $ride = $this->createRide('at_destination');

        $this->asDriver()
            ->postJson("/api/v1/rides/{$ride->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
            ])
            ->assertOk()
            ->assertJsonPath('status.code', 'cancelled');

        $this->assertSame($this->statuses['cancelled']->id, $ride->fresh()->status_id);
    }

    private function asDriver(): static
    {
        $this->actingAsClearedDriver($this->driver);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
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

    private function makeProfile(User $user, string $license): DriverProfile
    {
        return DriverProfile::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $user->id,
            'license_number' => $license,
            'onboarding_status' => 'approved',
        ]);
    }

    private function createRide(string $statusCode, ?string $tripType = 'one_way'): Ride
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
            'scheduled_pickup_at' => now()->setTime(9, 0),
            'trip_type' => $tripType,
            'price_cents' => 1000,
            'currency' => 'USD',
        ]);

        $this->assign($ride, $this->profile);

        return $ride;
    }

    /** @return array{0: Ride, 1: Ride} */
    private function createSplitRoundtrip(string $outboundStatus): array
    {
        $return = $this->createRide('assigned');
        $outbound = $this->createRide($outboundStatus, 'roundtrip');

        $outbound->update([
            'return_ride_id' => $return->id,
            'return_pickup_at' => now()->setTime(15, 0),
        ]);

        return [$outbound->fresh(), $return];
    }

    private function assign(Ride $ride, DriverProfile $profile): void
    {
        RideAssignment::create([
            'tenant_id' => $this->tenant->id,
            'ride_id' => $ride->id,
            'driver_profile_id' => $profile->id,
            'assigned_by' => $this->scheduler->id,
            'assigned_at' => now(),
        ]);
    }
}
