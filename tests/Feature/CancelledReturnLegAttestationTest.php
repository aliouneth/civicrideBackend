<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideAssignment;
use App\Models\RideAttestation;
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
 * A split roundtrip is one booking. When a started outbound ride is cancelled
 * together with its return leg, that return leg was never driven: it stays on
 * the record as cancelled, but it is not attestable and never paid.
 */
class CancelledReturnLegAttestationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $driver;

    private User $scheduler;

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

        $this->driver = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');
        $this->scheduler = $this->makeUser('scheduler', 'Sam Scheduler', 'sam@acme.test');
        $this->profile = DriverProfile::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->driver->id,
            'license_number' => 'D-1',
            'license_expiry' => now()->addYear()->toDateString(),
            'vehicle_make' => 'Ford',
            'vehicle_model' => 'Transit',
            'vehicle_year' => 2020,
            'vehicle_color' => 'White',
            'vehicle_plate' => 'ABC-1234',
            'onboarding_status' => 'approved',
        ]);

        foreach (['pending', 'assigned', 'en_route', 'at_pickup', 'transporting', 'completed', 'cancelled'] as $index => $code) {
            $this->statuses[$code] = RideStatus::firstOrCreate(
                ['code' => $code],
                [
                    'label' => ucfirst(str_replace('_', ' ', $code)),
                    'sort_order' => $index + 1,
                    'is_terminal' => in_array($code, ['completed', 'cancelled'], true),
                    'allows_assignment' => true,
                ],
            );
        }
    }

    public function test_a_cancelled_return_leg_cannot_be_attested(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('en_route');
        $this->cancelWithReturn($outbound);

        $this->assertSame('cancelled', $return->fresh()->status->code);

        $this->asDriver()
            ->postJson('/api/v1/drivers/me/rides/attest', [
                'ride_ids' => [$outbound->id, $return->id],
            ])
            ->assertOk()
            ->assertJsonPath('attested', 1)
            ->assertJsonPath('skipped', 1);

        $this->assertDatabaseHas('ride_attestations', ['ride_id' => $outbound->id]);
        $this->assertDatabaseMissing('ride_attestations', ['ride_id' => $return->id]);
    }

    public function test_the_report_keeps_the_cancelled_return_visible_but_not_attestable(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('en_route');
        $this->cancelWithReturn($outbound);

        $month = now()->format('Y-m');
        $response = $this->asScheduler()
            ->getJson("/api/v1/drivers/report?month={$month}&driver_profile_id={$this->profile->id}")
            ->assertOk()
            ->assertJsonPath('summary.rides', 2)
            ->assertJsonPath('summary.cancelled', 2)
            ->assertJsonPath('summary.attestable', 1)
            ->assertJsonPath('summary.attested', 0);

        $rides = collect($response->json('rides'))->keyBy('id');

        $this->assertSame('cancelled', $rides[$return->id]['status']['code']);
        $this->assertTrue($rides[$return->id]['is_return_leg']);
        $this->assertFalse($rides[$return->id]['is_attestable']);

        // The outbound stood on its own, so its own cancellation stays claimable.
        $this->assertFalse($rides[$outbound->id]['is_return_leg']);
        $this->assertTrue($rides[$outbound->id]['is_attestable']);
    }

    public function test_a_cancelled_ride_without_a_return_leg_stays_attestable(): void
    {
        $ride = $this->createRide('cancelled');

        $this->asDriver()
            ->postJson('/api/v1/drivers/me/rides/attest', ['ride_ids' => [$ride->id]])
            ->assertOk()
            ->assertJsonPath('attested', 1)
            ->assertJsonPath('skipped', 0);

        $this->assertDatabaseHas('ride_attestations', ['ride_id' => $ride->id]);
    }

    public function test_a_completed_return_leg_stays_attestable(): void
    {
        $return = $this->createRide('completed');
        $outbound = $this->createRide('en_route', 'roundtrip');
        $outbound->update([
            'return_ride_id' => $return->id,
            'return_pickup_at' => now()->setTime(15, 0),
        ]);

        $this->asDriver()
            ->postJson('/api/v1/drivers/me/rides/attest', ['ride_ids' => [$return->id]])
            ->assertOk()
            ->assertJsonPath('attested', 1);

        $this->assertDatabaseHas('ride_attestations', ['ride_id' => $return->id]);
    }

    public function test_an_old_attestation_on_a_cancelled_return_is_not_payable(): void
    {
        [$outbound, $return] = $this->createSplitRoundtrip('en_route');
        $this->cancelWithReturn($outbound);

        // Data from before the rule existed: both halves carry an attestation.
        foreach ([$outbound, $return] as $ride) {
            RideAttestation::create([
                'tenant_id' => $this->tenant->id,
                'ride_id' => $ride->id,
                'driver_profile_id' => $this->profile->id,
                'attested_at' => now(),
            ]);
        }

        $month = now()->format('Y-m');
        $response = $this->asScheduler()
            ->getJson("/api/v1/drivers/attestations?month={$month}")
            ->assertOk();

        $listedRideIds = collect($response->json('data'))->pluck('ride.id')->all();

        $this->assertContains($outbound->id, $listedRideIds);
        $this->assertNotContains($return->id, $listedRideIds);

        // The report must not present the stale row as a claim either.
        $report = $this->asScheduler()
            ->getJson("/api/v1/drivers/report?month={$month}&driver_profile_id={$this->profile->id}")
            ->assertOk()
            ->assertJsonPath('summary.attested', 1);

        $rides = collect($report->json('rides'))->keyBy('id');

        $this->assertNotNull($rides[$outbound->id]['attested_at']);
        $this->assertNull($rides[$return->id]['attested_at']);
    }

    private function asDriver(): static
    {
        $this->actingAsClearedDriver($this->driver);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function asScheduler(): static
    {
        Sanctum::actingAs($this->scheduler);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function cancelWithReturn(Ride $outbound): void
    {
        $this->asDriver()
            ->postJson("/api/v1/rides/{$outbound->id}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'other',
                'cancel_return_ride' => true,
            ])
            ->assertOk();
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

    private function createRide(string $statusCode, string $tripType = 'one_way'): Ride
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
            'scheduled_pickup_at' => Carbon::now()->setTimeFromTimeString('09:00'),
            'trip_type' => $tripType,
            'price_cents' => 1000,
            'currency' => 'USD',
        ]);

        RideAssignment::create([
            'tenant_id' => $this->tenant->id,
            'ride_id' => $ride->id,
            'driver_profile_id' => $this->profile->id,
            'assigned_by' => $this->scheduler->id,
            'assigned_at' => now(),
        ]);

        return $ride;
    }

    /** @return array{0: Ride, 1: Ride} */
    private function createSplitRoundtrip(string $outboundStatus): array
    {
        $return = $this->createRide('assigned');
        $outbound = $this->createRide($outboundStatus, 'roundtrip');

        $outbound->update([
            'return_ride_id' => $return->id,
            'return_pickup_at' => Carbon::now()->setTimeFromTimeString('15:00'),
        ]);

        return [$outbound->fresh(), $return];
    }
}
