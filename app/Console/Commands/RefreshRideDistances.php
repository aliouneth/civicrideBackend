<?php

namespace App\Console\Commands;

use App\Models\Ride;
use App\Services\GeocodingService;
use App\Services\RideDistanceService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

#[Signature('app:refresh-ride-distances {--ride=* : Ride ID to refresh; repeat the option for more rides} {--all : Refresh every ride, optionally limited by --from and --to} {--from= : Only rides scheduled at or after this UTC date} {--to= : Only rides scheduled before this UTC date} {--reprice : Recompute stored price_cents from the corrected mileage} {--dry-run : Show the changes without saving them}')]
#[Description('Re-geocode ride addresses and refresh prices affected by wrong coordinates.')]
class RefreshRideDistances extends Command
{
    public function __construct(
        private readonly GeocodingService $geocoder,
        private readonly RideDistanceService $distanceService,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rides = $this->ridesToRefresh();
        if ($rides === null) {
            return self::FAILURE;
        }

        if ($rides->isEmpty()) {
            $this->warn('No rides matched.');

            return self::SUCCESS;
        }

        $rows = [];
        $changed = 0;
        $updated = 0;
        $failed = 0;

        foreach ($rides as $ride) {
            $pickup = $this->geocoder->geocodeWithStatus((string) $ride->pickup_address);
            $dropoff = $this->geocoder->geocodeWithStatus((string) $ride->dropoff_address);

            if ($pickup['status'] !== 'ok' || $dropoff['status'] !== 'ok'
                || ! is_array($pickup['result']) || ! is_array($dropoff['result'])) {
                $failed++;
                $this->warn("Ride {$ride->id}: lookup failed (pickup={$pickup['status']}, dropoff={$dropoff['status']}).");

                continue;
            }

            $oldPickup = ['lat' => (float) $ride->pickup_lat, 'lng' => (float) $ride->pickup_lng];
            $oldDropoff = ['lat' => (float) $ride->dropoff_lat, 'lng' => (float) $ride->dropoff_lng];
            $newPickup = $pickup['result'];
            $newDropoff = $dropoff['result'];

            $ride->pickup_lat = $newPickup['lat'];
            $ride->pickup_lng = $newPickup['lng'];
            $ride->dropoff_lat = $newDropoff['lat'];
            $ride->dropoff_lng = $newDropoff['lng'];

            $distance = $this->distanceService->forRide($ride);
            $newPrice = $this->correctedPriceCents($ride, $distance);

            $coordinatesChanged = ! $this->samePoint($oldPickup, $newPickup)
                || ! $this->samePoint($oldDropoff, $newDropoff);
            $priceChanged = $newPrice !== null
                && (int) $ride->getRawOriginal('price_cents') !== $newPrice;

            if ($coordinatesChanged || $priceChanged) {
                $changed++;

                if (! $this->option('dry-run')) {
                    if ($newPrice !== null) {
                        $ride->price_cents = $newPrice;
                    }

                    $ride->save();
                    $updated++;
                }
            }

            $rows[] = [
                'ride' => $ride->id,
                'pickup_was' => $this->formatPoint($oldPickup),
                'pickup_now' => $this->formatPoint($newPickup),
                'dropoff_was' => $this->formatPoint($oldDropoff),
                'dropoff_now' => $this->formatPoint($newDropoff),
                'miles' => $distance === null ? 'unknown' : number_format($distance, 1),
                'price' => $newPrice === null ? 'unchanged' : number_format($newPrice / 100, 2),
            ];
        }

        if ($rows !== []) {
            $this->table(
                ['Ride', 'Pickup was', 'Pickup now', 'Dropoff was', 'Dropoff now', 'Miles', 'Price'],
                $rows,
            );
        }

        $summary = $this->option('dry-run')
            ? "Dry run: {$changed} of ".count($rides)." ride(s) would be updated"
            : "Updated {$updated} of ".count($rides)." ride(s)";

        $this->info("{$summary}; {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return Collection<int, Ride>|null
     */
    private function ridesToRefresh(): ?Collection
    {
        $relations = ['activeAssignment.driver', 'tenant'];
        $ids = array_values(array_filter(
            (array) $this->option('ride'),
            static fn (mixed $id): bool => is_numeric($id),
        ));

        if ($ids !== []) {
            return Ride::whereIn('id', $ids)->with($relations)->get();
        }

        if (! $this->option('all')) {
            $this->error('Pass at least one --ride=ID, or use --all to refresh every ride.');

            return null;
        }

        $query = Ride::query()->with($relations);

        if ($this->option('from') !== null) {
            $from = Carbon::parse((string) $this->option('from'), 'UTC')->startOfDay();
            $query->where('scheduled_pickup_at', '>=', $from);
        }

        if ($this->option('to') !== null) {
            $to = Carbon::parse((string) $this->option('to'), 'UTC')->addDay()->startOfDay();
            $query->where('scheduled_pickup_at', '<', $to);
        }

        return $query->orderBy('scheduled_pickup_at')->get();
    }

    private function correctedPriceCents(Ride $ride, ?float $distance): ?int
    {
        if (! $this->option('reprice') || $distance === null) {
            return null;
        }

        $rate = $ride->tenant?->mileage_rate_cents;
        if ($rate === null) {
            return null;
        }

        return (int) round($distance * (float) $rate);
    }

    /**
     * @param  array{lat: float, lng: float}  $first
     * @param  array{lat: float, lng: float}  $second
     */
    private function samePoint(array $first, array $second): bool
    {
        return abs($first['lat'] - $second['lat']) < 0.0000001
            && abs($first['lng'] - $second['lng']) < 0.0000001;
    }

    /**
     * @param  array{lat: float, lng: float}  $point
     */
    private function formatPoint(array $point): string
    {
        return number_format($point['lat'], 6).', '.number_format($point['lng'], 6);
    }
}
