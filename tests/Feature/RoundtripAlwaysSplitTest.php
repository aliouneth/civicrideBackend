<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RideStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every roundtrip is booked as two linked rides, so the driver executes and
 * documents the outbound and the return as separate jobs. Finishing the
 * outbound can no longer strand an undocumented return.
 */
class RoundtripAlwaysSplitTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $scheduler;

    private User $driverUser;

    private DriverProfile $profile;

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
        (new RideStatusSeeder())->run();

        $this->scheduler = $this->makeUser('scheduler', 'Kim Scheduler', 'kim@acme.test');
        $this->driverUser = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');
        $this->profile = $this->makeProfile($this->driverUser, 'D-1');
    }

    public function test_a_roundtrip_always_creates_a_linked_return_ride(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);
        $returnAt = $pickup->copy()->addHours(6);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $returnAt->format('Y-m-d\TH:i'),
        ]))->assertCreated();

        $response->assertJsonPath('trip_type', 'roundtrip');
        $response->assertJsonPath('return_ride.trip_type', 'one_way');
        $response->assertJsonPath('return_ride.pickup_address', '2 Main St');
        $response->assertJsonPath('return_ride.dropoff_address', '1 Main St');

        $outbound = Ride::findOrFail($response->json('id'));
        $return = Ride::findOrFail($response->json('return_ride.id'));

        $this->assertSame(2, Ride::count());
        $this->assertSame($return->id, $outbound->return_ride_id);
        $this->assertSame($outbound->id, $return->outboundRide->id);
        $this->assertSame($outbound->status_id, $return->status_id);
        $this->assertTrue($return->scheduled_pickup_at->equalTo($returnAt));
    }

    public function test_a_one_way_ride_does_not_get_a_return_ride(): void
    {
        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'trip_type' => 'one_way',
        ]))->assertCreated();

        $this->assertNull($response->json('return_ride'));
        $this->assertSame(1, Ride::count());
        $this->assertNull(Ride::findOrFail($response->json('id'))->return_ride_id);
    }

    public function test_a_recurring_roundtrip_gets_a_linked_return_per_occurrence(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(5)->format('Y-m-d\TH:i'),
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]))->assertCreated();

        $response->assertJsonPath('series_size', 2);
        $this->assertSame(2, Ride::whereNotNull('series_key')->count());
        $this->assertSame(2, Ride::whereNull('series_key')->count());

        $first = Ride::findOrFail($response->json('id'));
        $firstReturn = Ride::findOrFail($response->json('return_ride.id'));
        $this->assertSame($firstReturn->id, $first->return_ride_id);

        foreach (Ride::whereNotNull('series_key')->get() as $outbound) {
            $return = $outbound->returnRide;
            $this->assertNotNull($return);
            $this->assertSame('one_way', $return->trip_type);
            $this->assertSame($outbound->return_pickup_at->toDateTimeString(), $return->scheduled_pickup_at->toDateTimeString());
            $this->assertSame($outbound->pickup_address, $return->dropoff_address);
            $this->assertSame($outbound->dropoff_address, $return->pickup_address);
        }
    }

    public function test_editing_a_one_way_ride_into_a_roundtrip_creates_its_return_ride(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);
        $returnAt = $pickup->copy()->addHours(4);

        $created = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
        ]))->assertCreated();

        $updated = $this->asScheduler()->patchJson("/api/v1/rides/{$created->json('id')}", $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $returnAt->format('Y-m-d\TH:i'),
        ]))->assertOk();

        $outbound = Ride::findOrFail($created->json('id'));
        $this->assertNotNull($outbound->return_ride_id);
        $updated->assertJsonPath('return_ride.id', $outbound->return_ride_id);

        $return = Ride::findOrFail($outbound->return_ride_id);
        $this->assertSame('one_way', $return->trip_type);
        $this->assertSame($outbound->dropoff_address, $return->pickup_address);
    }

    public function test_editing_a_kept_as_one_roundtrip_converts_it_to_a_linked_pair(): void
    {
        $pickup = now()->addDays(3)->setTime(8, 0);

        $legacy = Ride::create([
            'tenant_id' => $this->tenant->id,
            'status_id' => RideStatus::where('code', 'pending')->value('id'),
            'requested_by' => $this->scheduler->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
            'scheduled_pickup_at' => $pickup,
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(3),
            'currency' => 'USD',
        ]);

        $this->assertNull($legacy->return_ride_id);

        $this->asScheduler()->patchJson("/api/v1/rides/{$legacy->id}", $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(3)->format('Y-m-d\TH:i'),
        ]))->assertOk();

        $legacy->refresh();
        $this->assertNotNull($legacy->return_ride_id);

        $return = Ride::findOrFail($legacy->return_ride_id);
        $this->assertSame('one_way', $return->trip_type);
        $this->assertSame('2 Main St', $return->pickup_address);
        $this->assertSame('1 Main St', $return->dropoff_address);
    }

    public function test_assigning_the_outbound_books_the_linked_return_too(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(6)->format('Y-m-d\TH:i'),
        ]))->assertCreated();

        $outbound = Ride::findOrFail($response->json('id'));
        $return = Ride::findOrFail($response->json('return_ride.id'));

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$outbound->id}/assign", ['driver_profile_id' => $this->profile->id])
            ->assertCreated();

        $this->assertSame(
            $this->profile->id,
            $outbound->fresh('activeAssignment')->activeAssignment->driver_profile_id,
        );
        $this->assertSame(
            $this->profile->id,
            $return->fresh('activeAssignment')->activeAssignment->driver_profile_id,
        );
    }

    public function test_shifting_a_roundtrip_series_moves_the_linked_returns(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(5)->format('Y-m-d\TH:i'),
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]))->assertCreated();

        $seriesKey = $response->json('series_key');
        $returns = Ride::whereNull('series_key')->get();
        $before = $returns->map(fn (Ride $ride) => $ride->scheduled_pickup_at->toDateTimeString())->all();

        $this->asScheduler()
            ->postJson("/api/v1/ride-series/{$seriesKey}/shift", ['days' => 1])
            ->assertOk()
            ->assertJsonPath('shifted', 2);

        $after = Ride::whereNull('series_key')->orderBy('id')->get()
            ->map(fn (Ride $ride) => $ride->scheduled_pickup_at->toDateTimeString())->all();

        $this->assertCount(2, $before);
        foreach ($before as $index => $original) {
            $this->assertSame(
                \Illuminate\Support\Carbon::parse($original)->addDay()->toDateTimeString(),
                $after[$index],
            );
        }
    }

    public function test_cancelling_a_roundtrip_series_cancels_the_linked_returns(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(5)->format('Y-m-d\TH:i'),
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]))->assertCreated();

        $seriesKey = $response->json('series_key');

        $this->asScheduler()
            ->postJson("/api/v1/ride-series/{$seriesKey}/cancel", ['reason' => 'weather'])
            ->assertOk()
            ->assertJsonPath('cancelled', 2)
            ->assertJsonPath('skipped', 0);

        $cancelledId = RideStatus::where('code', 'cancelled')->value('id');
        $this->assertSame(4, Ride::where('status_id', $cancelledId)->count());
    }

    public function test_cancelling_a_series_closes_the_return_of_a_completed_outbound(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        $response = $this->asScheduler()->postJson('/api/v1/rides', $this->payload([
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => $pickup->copy()->addHours(5)->format('Y-m-d\TH:i'),
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]))->assertCreated();

        $seriesKey = $response->json('series_key');
        $completedOutbound = Ride::findOrFail($response->json('id'));
        $completedOutbound->update([
            'status_id' => RideStatus::where('code', 'completed')->value('id'),
        ]);
        $strandedReturn = Ride::findOrFail($completedOutbound->return_ride_id);

        $this->asScheduler()
            ->postJson("/api/v1/ride-series/{$seriesKey}/cancel", ['reason' => 'weather'])
            ->assertOk()
            ->assertJsonPath('cancelled', 1)
            ->assertJsonPath('skipped', 1);

        $cancelledId = RideStatus::where('code', 'cancelled')->value('id');
        $this->assertSame($cancelledId, $strandedReturn->fresh()->status_id);
        $this->assertSame(
            RideStatus::where('code', 'completed')->value('id'),
            $completedOutbound->fresh()->status_id,
        );
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        return [
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
            'scheduled_pickup_at' => $pickup->format('Y-m-d\TH:i'),
            ...$overrides,
        ];
    }

    private function asScheduler(): static
    {
        Sanctum::actingAs($this->scheduler);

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
}
