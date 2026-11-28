<?php

namespace Tests\Feature;

use App\Models\Ride;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DrivingDistanceService;
use App\Services\GeocodingService;
use App\Services\RideDistanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RefreshRideDistancesTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_replaces_bad_coordinates_and_recomputes_the_stored_price(): void
    {
        $ride = $this->rideWithBadCoordinates();
        $this->bindCorrectedLookups();

        Artisan::call('app:refresh-ride-distances', [
            '--ride' => [$ride->id],
            '--reprice' => true,
        ]);

        $stored = DB::table('rides')->find($ride->id);
        $this->assertEqualsWithDelta(45.268482, (float) $stored->pickup_lat, 0.0000001);
        $this->assertEqualsWithDelta(-88.032861, (float) $stored->pickup_lng, 0.0000001);
        $this->assertEqualsWithDelta(44.54341248, (float) $stored->dropoff_lat, 0.0000001);
        $this->assertEqualsWithDelta(-88.09098485, (float) $stored->dropoff_lng, 0.0000001);
        $this->assertSame(17310, (int) $stored->price_cents);
    }

    public function test_a_dry_run_leaves_the_ride_untouched(): void
    {
        $ride = $this->rideWithBadCoordinates();
        $this->bindCorrectedLookups();

        Artisan::call('app:refresh-ride-distances', [
            '--ride' => [$ride->id],
            '--reprice' => true,
            '--dry-run' => true,
        ]);

        $stored = DB::table('rides')->find($ride->id);
        $this->assertEqualsWithDelta(42.48, (float) $stored->pickup_lat, 0.0000001);
        $this->assertEqualsWithDelta(-90.8256232, (float) $stored->pickup_lng, 0.0000001);
        $this->assertSame(48852, (int) $stored->price_cents);
    }

    private function rideWithBadCoordinates(): Ride
    {
        $tenant = Tenant::create([
            'name' => 'Acme Transit',
            'slug' => 'acme',
            'contact_email' => 'ops@acme.test',
            'is_active' => true,
        ]);
        $role = Role::create([
            'tenant_id' => $tenant->id,
            'name' => 'scheduler',
        ]);
        $user = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $role->id,
            'name' => 'Kim Scheduler',
            'email' => 'kim@acme.test',
            'password' => 'password123',
            'is_active' => true,
        ]);
        $status = RideStatus::firstOrCreate(
            ['code' => 'pending'],
            ['label' => 'Pending', 'sort_order' => 1],
        );

        $ride = Ride::create([
            'tenant_id' => $tenant->id,
            'status_id' => $status->id,
            'requested_by' => $user->id,
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => 'W8668 Smith Creek Rd. Crivitz WI',
            'pickup_lat' => 42.48,
            'pickup_lng' => -90.8256232,
            'dropoff_address' => 'Howard Park and Ride, County RK, Green Bay',
            'dropoff_lat' => 44.513314,
            'dropoff_lng' => -88.013291,
            'scheduled_pickup_at' => '2026-11-20 09:00:00',
            'price_cents' => 48852,
            'currency' => 'USD',
        ]);

        $tenant->update(['mileage_rate_cents' => 100]);

        return $ride;
    }

    private function bindCorrectedLookups(): void
    {
        $geocoder = new class extends GeocodingService
        {
            public function geocodeWithStatus(string $address): array
            {
                $result = match ($address) {
                    'W8668 Smith Creek Rd. Crivitz WI' => ['lat' => 45.268482, 'lng' => -88.032861],
                    'Howard Park and Ride, County RK, Green Bay' => ['lat' => 44.54341248, 'lng' => -88.09098485],
                    default => null,
                };

                return [
                    'status' => $result === null ? 'missing' : 'ok',
                    'result' => $result,
                    'cacheable' => true,
                ];
            }
        };

        $distanceService = new class(app(GeocodingService::class), app(DrivingDistanceService::class)) extends RideDistanceService
        {
            public function forRide(Ride $ride): ?float
            {
                return 173.1;
            }
        };

        app()->instance(GeocodingService::class, $geocoder);
        app()->instance(RideDistanceService::class, $distanceService);
    }
}
