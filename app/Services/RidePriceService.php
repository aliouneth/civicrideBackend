<?php

namespace App\Services;

use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Keeps the stored fare aligned with the route that will actually be driven.
 *
 * Distance needs an assigned driver's home base, so a ride created before
 * assignment keeps its fallback price until assignment recomputes it. The
 * dispatch board reads this stored value instead of recalculating per card.
 */
class RidePriceService
{
    public function __construct(private readonly RideDistanceService $distances) {}

    /** Fare from the current route and tenant rate; null when either is unavailable. */
    public function calculate(Ride $ride): ?int
    {
        $distance = $this->distances->forRide($ride);
        $rate = $ride->tenant?->mileage_rate_cents;

        if ($distance === null || $rate === null) {
            return null;
        }

        return (int) round($distance * $rate);
    }

    /** Apply a freshly calculated fare to the model without saving it. */
    public function apply(Ride $ride): ?int
    {
        $price = $this->calculate($ride);
        if ($price !== null) {
            $ride->price_cents = $price;
        }

        return $price;
    }

    /** Apply and persist; true only when the stored value actually changed. */
    public function persist(Ride $ride): bool
    {
        $before = $ride->getRawOriginal('price_cents');
        $price = $this->apply($ride);

        if ($price === null || (int) $before === $price) {
            return false;
        }

        $ride->save();

        return true;
    }

    /** Reprice open rides after the agency changes its mileage rate. */
    public function recalculateForTenant(Tenant $tenant): int
    {
        $query = Ride::query()
            ->where('tenant_id', $tenant->id)
            ->whereHas('status', function (Builder $q): void {
                $q->where('is_terminal', false);
            });

        return $this->recalculateQuery($query);
    }

    /** Reprice open rides after an assigned driver moves their home base. */
    public function recalculateForDriver(DriverProfile $driver): int
    {
        $query = Ride::query()
            ->whereHas('assignments', function (Builder $q) use ($driver): void {
                $q->where('driver_profile_id', $driver->id)
                    ->whereNull('unassigned_at');
            })
            ->whereHas('status', function (Builder $q): void {
                $q->where('is_terminal', false);
            });

        return $this->recalculateQuery($query);
    }

    /** @param Builder<Ride> $query */
    private function recalculateQuery(Builder $query): int
    {
        $updated = 0;

        $query->with(['activeAssignment.driver', 'tenant'])
            ->chunkById(100, function (Collection $rides) use (&$updated): void {
                foreach ($rides as $ride) {
                    if ($this->persist($ride)) {
                        $updated++;
                    }
                }
            });

        return $updated;
    }
}
