<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\RidePriceService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Ride extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'status_id', 'requested_by', 'passenger_info',
        'pickup_address', 'pickup_lat', 'pickup_lng',
        'dropoff_address', 'dropoff_lat', 'dropoff_lng',
        'scheduled_pickup_at', 'actual_pickup_at', 'actual_dropoff_at',
        'priority', 'notes', 'cancelled_reason', 'price_cents', 'currency', 'mileage_claimed',
        'series_key', 'series_label', 'occurrence_index', 'recurrence',
        'trip_type', 'return_pickup_at', 'return_ride_id',
    ];

    protected function casts(): array
    {
        return [
            'passenger_info' => 'array',
            'recurrence' => 'array',
            'occurrence_index' => 'integer',
            'scheduled_pickup_at' => 'datetime',
            'actual_pickup_at' => 'datetime',
            'actual_dropoff_at' => 'datetime',
            'return_pickup_at' => 'datetime',
            'mileage_claimed' => 'float',
        ];
    }

    /** Appended so every ride JSON carries it without controller changes. */
    protected $appends = ['total_distance_miles', 'price_cents'];

    /** Changes to any of these make a stored fare stale. */
    private const PRICE_FIELDS = [
        'pickup_address', 'pickup_lat', 'pickup_lng',
        'dropoff_address', 'dropoff_lat', 'dropoff_lng',
        'trip_type', 'return_ride_id',
    ];

    /**
     * Skips the geocode-backed distance computation when false: the board can
     * request rides without it (serve stored price_cents untouched instead).
     * Defaults to true so every other caller keeps computing distance.
     */
    public bool $computeDistance = true;

    private ?float $totalDistanceMilesMemo = null;

    private bool $totalDistanceMilesMemoized = false;

    public function getTotalDistanceMilesAttribute(): ?float
    {
        if (! $this->computeDistance) {
            return null;
        }

        // price_cents reads total_distance_miles; memoize so serialization
        // computes the (expensive, geocode-backed) distance only once per ride.
        if (! $this->totalDistanceMilesMemoized) {
            $this->totalDistanceMilesMemo = app(\App\Services\RideDistanceService::class)->forRide($this);
            $this->totalDistanceMilesMemoized = true;
        }

        return $this->totalDistanceMilesMemo;
    }

    /**
     * The saved fare is authoritative. Recalculation happens when the route,
     * driver, or rate changes, so reads never have to do geocode-backed work.
     */
    public function getPriceCentsAttribute(): ?int
    {
        $stored = $this->attributes['price_cents'] ?? null;

        return $stored !== null ? (int) $stored : null;
    }

    protected static function booted(): void
    {
        static::creating(function (Ride $ride): void {
            // An explicit fare (including zero) is honoured; only a missing one
            // is derived. Originals are not synced until after insert.
            $attributes = $ride->getAttributes();
            if (! array_key_exists('price_cents', $attributes) || $attributes['price_cents'] === null) {
                app(RidePriceService::class)->apply($ride);
            }
        });

        static::updating(function (Ride $ride): void {
            if ($ride->isDirty(self::PRICE_FIELDS)) {
                app(RidePriceService::class)->apply($ride);
            }
        });
    }

    /** True when this ride belongs to a recurring series (occurrence 0 is the first). */
    public function isRecurring(): bool
    {
        return $this->series_key !== null;
    }

    /** A roundtrip kept as one ride (no split return leg) runs both legs itself. */
    public function isSingleRoundtrip(): bool
    {
        return $this->trip_type === 'roundtrip' && $this->return_ride_id === null;
    }

    /** The split return leg of this outbound ride, if it was split. */
    public function returnRide()
    {
        return $this->belongsTo(Ride::class, 'return_ride_id');
    }

    /** When this ride is itself a return leg, the outbound ride that owns it. */
    public function outboundRide()
    {
        return $this->hasOne(Ride::class, 'return_ride_id');
    }

    /** True when another ride points at this one as its split return leg. */
    public function isReturnLeg(): bool
    {
        // Reports preload the answer with withExists() to avoid a query per row.
        if (array_key_exists('outbound_ride_exists', $this->attributes)) {
            return (bool) $this->attributes['outbound_ride_exists'];
        }

        if ($this->relationLoaded('outboundRide')) {
            return $this->outboundRide !== null;
        }

        return $this->outboundRide()->exists();
    }

    /**
     * Completed trips are always claimable. A cancelled trip is only claimable
     * when it stood on its own: a cancelled return leg was closed alongside the
     * outbound it belonged to, so no service was driven and it must not be
     * attested or paid.
     */
    public function isAttestable(): bool
    {
        return match ($this->status?->code) {
            'completed' => true,
            'cancelled' => ! $this->isReturnLeg(),
            default => false,
        };
    }

    public function scopeInSeries($query, string $seriesKey)
    {
        return $query->where('series_key', $seriesKey);
    }

    /** Unreviewed support submissions, keyed by status code (never by id). */
    public function scopeSubmitted(Builder $query): Builder
    {
        return $query->whereHas('status', fn (Builder $status) => $status
            ->where('code', 'submitted_by_support_team'));
    }

    public function scopeNotSubmitted(Builder $query): Builder
    {
        return $query->whereDoesntHave('status', fn (Builder $status) => $status
            ->where('code', 'submitted_by_support_team'));
    }

    /**
     * Support Team users only see rides associated with them; everyone else
     * sees every ordinary ride but never an unreviewed submission.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isRole('support_team')) {
            return $query->whereHas('supportUsers', fn (Builder $supportUser) => $supportUser
                ->whereKey($user->id));
        }

        return $query->notSubmitted();
    }

    public function isSubmitted(): bool
    {
        return $this->status?->code === 'submitted_by_support_team';
    }

    /** Support Team contacts responsible for this booking. */
    public function supportUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ride_support_user', 'ride_id', 'user_id')
            ->withPivot('tenant_id');
    }

    public function status()
    {
        return $this->belongsTo(RideStatus::class, 'status_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function assignments()
    {
        return $this->hasMany(RideAssignment::class)->latest('assigned_at');
    }

    public function activeAssignment()
    {
        return $this->hasOne(RideAssignment::class)->whereNull('unassigned_at')->latestOfMany('assigned_at');
    }

    public function events()
    {
        return $this->hasMany(RideEvent::class)->orderBy('id');
    }

    public function messages()
    {
        return $this->hasMany(Message::class)->orderBy('id');
    }

    public function isTerminal(): bool
    {
        return (bool) $this->status->is_terminal;
    }
}
