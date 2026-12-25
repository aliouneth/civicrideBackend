<?php

namespace Tests\Feature;

use App\Models\DriverProfile;
use App\Models\Permission;
use App\Models\Ride;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DrivingDistanceService;
use App\Services\GeocodingService;
use App\Services\RideDistanceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RidePricePersistenceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $scheduler;

    private DriverProfile $firstDriver;

    private DriverProfile $secondDriver;

    /** @var array<string, RideStatus> */
    private array $statuses = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-08 08:00:00'));

        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->tenant = Tenant::create([
            'name' => 'Acme Transit',
            'slug' => 'acme',
            'contact_email' => 'ops@acme.test',
            'mileage_rate_cents' => 100,
            'is_active' => true,
        ]);
        $this->tenant->settings()->create(['timezone' => 'UTC', 'currency' => 'USD']);
        RolePermissionSeeder::seedTenantRoles($this->tenant);

        $this->scheduler = $this->makeUser('scheduler', 'Kim Scheduler', 'kim@acme.test');

        $firstUser = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');
        $secondUser = $this->makeUser('driver', 'Riley Driver', 'riley@acme.test');

        $this->firstDriver = $this->makeProfile($firstUser, 44.0);
        $this->secondDriver = $this->makeProfile($secondUser, 45.0);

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

        $this->bindDistanceService();
    }

    public function test_the_board_hides_the_fare_until_a_driver_is_assigned(): void
    {
        $ride = $this->makeRide();

        $this->assertNull($this->boardRide($ride->id)['price_cents']);

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->firstDriver->id])
            ->assertCreated();

        $this->assertSame(12000, $this->storedPrice($ride));
        $this->assertSame(12000, $this->boardRide($ride->id)['price_cents']);
    }

    public function test_reassigning_a_driver_recalculates_the_saved_fare(): void
    {
        $ride = $this->makeRide();

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->firstDriver->id])
            ->assertCreated();
        $this->assertSame(12000, $this->storedPrice($ride));

        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->secondDriver->id])
            ->assertCreated();

        $this->assertSame(15000, $this->storedPrice($ride));
        $this->assertSame(15000, $this->boardRide($ride->id)['price_cents']);
    }

    public function test_editing_the_route_recalculates_the_saved_fare(): void
    {
        $ride = $this->makeRide();
        $this->assertSame(10000, $this->storedPrice($ride));

        $ride->update(['pickup_lat' => 45.5]);

        $this->assertSame(13000, $this->storedPrice($ride));
    }

    public function test_changing_an_assigned_drivers_home_base_recalculates_open_fares(): void
    {
        $ride = $this->makeRide();
        $this->asScheduler()
            ->postJson("/api/v1/rides/{$ride->id}/assign", ['driver_profile_id' => $this->firstDriver->id])
            ->assertCreated();
        $this->assertSame(12000, $this->storedPrice($ride));

        $this->actingAsClearedDriver($this->firstDriver->user);
        $this->withHeader('X-Tenant', $this->tenant->slug)
            ->putJson('/api/v1/drivers/me/home', [
                'home_address' => $this->firstDriver->home_address,
                'home_lat' => 46.0,
                'home_lng' => -88.5,
            ])
            ->assertOk();

        $this->assertSame(18000, $this->storedPrice($ride));
    }

    public function test_changing_the_tenant_rate_recalculates_open_fares(): void
    {
        $ride = $this->makeRide();
        $this->assertSame(10000, $this->storedPrice($ride));

        $this->tenant->update(['mileage_rate_cents' => 200]);
        app(\App\Services\RidePriceService::class)->recalculateForTenant($this->tenant);

        $this->assertSame(20000, $this->storedPrice($ride));
    }

    private function bindDistanceService(): void
    {
        $service = new class(app(GeocodingService::class), app(DrivingDistanceService::class)) extends RideDistanceService
        {
            public function forRide(Ride $ride): ?float
            {
                $driver = $ride->activeAssignment?->driver;
                if ($driver !== null) {
                    return match ((float) $driver->home_lat) {
                        44.0 => 120.0,
                        45.0 => 150.0,
                        46.0 => 180.0,
                        default => 140.0,
                    };
                }

                return (float) $ride->pickup_lat >= 45.0 ? 130.0 : 100.0;
            }
        };

        app()->instance(RideDistanceService::class, $service);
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

    private function makeProfile(User $user, float $homeLat): DriverProfile
    {
        return DriverProfile::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $user->id,
            'license_number' => 'D-'.$user->id,
            'onboarding_status' => 'approved',
            'home_address' => '1 Driver Way',
            'home_lat' => $homeLat,
            'home_lng' => -88.5,
        ]);
    }

    private function makeRide(): Ride
    {
        return Ride::create([
            'tenant_id' => $this->tenant->id,
            'status_id' => $this->statuses['pending']->id,
            'requested_by' => $this->scheduler->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
            'scheduled_pickup_at' => '2026-11-10 09:00:00',
            'currency' => 'USD',
        ]);
    }

    private function asScheduler(): static
    {
        Sanctum::actingAs($this->scheduler);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    /** @return array<string, mixed>|null */
    private function boardRide(int $rideId): ?array
    {
        $response = $this->asScheduler()
            ->getJson('/api/v1/rides/board?include_distance=0')
            ->assertOk();

        foreach ($response->json('groups', []) as $group) {
            foreach ($group['rides'] ?? [] as $ride) {
                if ((int) $ride['id'] === $rideId) {
                    return $ride;
                }
            }
        }

        return null;
    }

    private function storedPrice(Ride $ride): ?int
    {
        $price = DB::table('rides')->where('id', $ride->id)->value('price_cents');

        return $price === null ? null : (int) $price;
    }
}
