<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRideRequest;
use App\Http\Requests\TransitionRideRequest;
use App\Http\Requests\UpdateRideRequest;
use App\Models\Ride;
use App\Models\RideStatus;
use App\Services\RecurringRideService;
use App\Services\RideTransitionService;
use App\Support\RideVisibility;
use App\Support\UserTimezone;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RideController extends Controller
{
    public function __construct(
        private RideTransitionService $transitions,
        private RecurringRideService $recurring,
    ) {}

    /**
     * Dispatch board feed: filterable, cursor-paginated, N+1-free.
     *
     * `scope=upcoming` drops the days that are already over, so a driver's list
     * of claimable rides only holds what can still be driven.
     */
    public function index(Request $request)
    {
        $data = $request->validate([
            'scope' => ['nullable', 'in:upcoming'],
        ]);

        $timezone = UserTimezone::fromRequest($request);
        [$dayStart] = UserTimezone::dayBounds($timezone);

        $query = Ride::with(['status', 'activeAssignment.driver.user', 'activeAssignment.vehicle'])
            ->visibleTo($request->user())
            ->when($request->status, fn ($q, $code) => $q->whereHas('status', fn ($s) => $s->where('code', $code)))
            ->when($request->driver_profile_id, fn ($q, $id) => $q->whereHas(
                'assignments', fn ($a) => $a->where('driver_profile_id', $id)->whereNull('unassigned_at')
            ))
            ->when($request->date, function ($q, $date) use ($timezone): void {
                // ?date is a calendar day in the requester's zone.
                $day = \Illuminate\Support\Carbon::parse($date, $timezone);
                [$from, $to] = UserTimezone::dayBounds($timezone, $day);
                $q->where('scheduled_pickup_at', '>=', $from)
                    ->where('scheduled_pickup_at', '<', $to);
            })
            ->when($request->series_key, fn ($q, $key) => $q->where('series_key', $key))
            ->when(($data['scope'] ?? null) === 'upcoming', fn ($q) => $q->where('scheduled_pickup_at', '>=', $dayStart))
            ->orderBy('scheduled_pickup_at')
            ->orderBy('id');

        return response()->json($query->cursorPaginate(25));
    }

    /**
     * Create a ride. With `recurrence`, expands into a series of concrete rides
     * sharing a series_key so the board, assignment and driver flow need no
     * special-casing.
     *
     * Every `roundtrip` is booked as two linked rides: the outbound plus a
     * return leg with the route swapped, so each direction is executed and
     * documented separately. Recurring roundtrips get one return per
     * occurrence. Responds with the first occurrence, series_size, and the first
     * occurrence's return leg.
     */
    public function store(StoreRideRequest $request)
    {
        $timezone = UserTimezone::fromRequest($request);
        $rule = $request->recurrenceRule();
        $data = $request->validated();

        // Support associations are pivot rows, not ride columns. Only a Support
        // Team submitter is added implicitly; a dispatcher's own id is not a
        // support contact.
        $submitterId = $request->user()->isRole('support_team') ? $request->user()->id : null;
        $supportUserIds = collect($data['support_user_ids'] ?? [])
            ->when($submitterId !== null, fn ($ids) => $ids->push($submitterId))
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
        unset($data['support_user_ids'], $data['recurrence']);

        $data['trip_type'] ??= 'one_way';
        $isRoundtrip = $data['trip_type'] === 'roundtrip';

        $isSubmission = $request->user()->isRole('support_team');
        $statusCode = $isSubmission ? 'submitted_by_support_team' : 'pending';
        $statusId = RideStatus::where('code', $statusCode)->firstOrFail()->id;
        $seriesKey = $rule ? $this->recurring->seriesKey() : null;

        // A series (or an outbound + return pair) is all-or-nothing: a
        // half-written booking would sit on the board missing its other half,
        // so commit or roll back.
        [$first, $size, $return] = DB::transaction(function () use ($request, $data, $rule, $statusId, $seriesKey, $isRoundtrip, $timezone, $supportUserIds) {
            $base = [
                ...$data,
                'status_id' => $statusId,
                'requested_by' => $request->user()->id,
                'series_key' => $seriesKey,
                'series_label' => $rule['label'] ?? null,
                'recurrence' => $rule,
            ];

            $outbounds = [];
            $first = Ride::create([...$base, 'occurrence_index' => $rule ? 0 : null]);
            $outbounds[] = $first;

            $pickupAt = CarbonImmutable::parse($data['scheduled_pickup_at']);
            $rest = $rule
                ? $this->recurring->expand($pickupAt, $rule, $timezone)
                : [];

            // A recurring roundtrip keeps one return per occurrence, offset from
            // its own pickup by the same gap as the first ride.
            $returnOffset = isset($data['return_pickup_at'])
                ? CarbonImmutable::parse($data['scheduled_pickup_at'])->diffInSeconds(CarbonImmutable::parse($data['return_pickup_at']), true)
                : null;

            foreach ($rest as $index => $at) {
                $occurrence = Ride::create([
                    ...$base,
                    'occurrence_index' => $index + 1,
                    'scheduled_pickup_at' => $at,
                    'return_pickup_at' => $returnOffset !== null ? $at->addSeconds($returnOffset)->toDateTimeString() : null,
                ]);
                $outbounds[] = $occurrence;
            }

            // Every roundtrip is two linked rides, so the driver executes and
            // documents the outbound and the return as separate jobs.
            $created = $outbounds;
            $return = null;
            if ($isRoundtrip) {
                foreach ($outbounds as $outbound) {
                    $leg = $this->createReturnLeg($outbound);
                    $created[] = $leg;
                    $return ??= $leg;
                }
            }

            // Every generated ride carries the same support contacts inside this
            // transaction, so a partially associated booking is never visible.
            foreach ($created as $ride) {
                $ride->supportUsers()->syncWithPivotValues($supportUserIds, ['tenant_id' => $ride->tenant_id]);
            }

            return [$first, count($outbounds), $return];
        });

        return response()->json([
            ...$first->fresh(['status', 'supportUsers'])->toArray(),
            'series_size' => $size,
            'return_ride' => $return?->fresh(['status', 'supportUsers'])->toArray(),
        ], 201);
    }

    /**
     * The return half of a roundtrip: same booking details, route swapped,
     * picked up at the outbound's return time. An ordinary one-way ride otherwise.
     */
    private function createReturnLeg(Ride $outbound): Ride
    {
        // Pull DB defaults (priority 0, currency) onto the model: the in-memory
        // outbound never had them set, and the return leg copies them verbatim.
        $outbound->refresh();

        $return = Ride::create([
            'status_id' => $outbound->status_id,
            'requested_by' => $outbound->requested_by,
            'passenger_info' => $outbound->passenger_info,
            'pickup_address' => $outbound->dropoff_address,
            'pickup_lat' => $outbound->dropoff_lat,
            'pickup_lng' => $outbound->dropoff_lng,
            'dropoff_address' => $outbound->pickup_address,
            'dropoff_lat' => $outbound->pickup_lat,
            'dropoff_lng' => $outbound->pickup_lng,
            'scheduled_pickup_at' => $outbound->return_pickup_at,
            'priority' => $outbound->priority,
            'notes' => $outbound->notes,
            'currency' => $outbound->currency,
            'trip_type' => 'one_way',
        ]);

        $outbound->update(['return_ride_id' => $return->id]);

        return $return;
    }

    public function show(Request $request, Ride $ride)
    {
        // Implicit binding is already tenant-scoped → foreign-tenant ids 404.
        abort_unless(RideVisibility::canView($request->user(), $ride), 403);

        $ride->load([
            'status', 'requester', 'assignments.driver.user', 'assignments.vehicle', 'activeAssignment.vehicle',
            'events.toStatus', 'events.actor', 'returnRide.status', 'outboundRide.status', 'supportUsers',
        ]);
        $ride->setAttribute('gps_distance_miles', app(\App\Services\RideGpsDistanceService::class)->forRide($ride->id, $ride->tenant_id));

        return response()->json($ride);
    }

    /** Badge count for the dispatch review queue menu item. */
    public function supportSubmissionCount(Request $request): JsonResponse
    {
        abort_unless($request->user()->canDo('rides.review_submissions'), 403);

        return response()->json(['count' => Ride::submitted()->count()]);
    }

    /** Dispatch-only review queue for unreviewed Support Team submissions. */
    public function supportSubmissions(Request $request)
    {
        abort_unless($request->user()->canDo('rides.review_submissions'), 403);

        $rides = Ride::submitted()
            ->with(['requester', 'status', 'supportUsers'])
            ->orderBy('scheduled_pickup_at')
            ->orderBy('id')
            ->cursorPaginate(25);

        // `passenger` and `pickup` are the fields the review form fills from;
        // keep them explicit even though the underlying ride JSON also has them.
        $rides->getCollection()->transform(fn (Ride $ride) => [
            ...$ride->toArray(),
            'requester' => $ride->requester,
            'passenger' => $ride->passenger_info,
            'pickup' => [
                'address' => $ride->pickup_address,
                'lat' => $ride->pickup_lat,
                'lng' => $ride->pickup_lng,
            ],
        ]);

        return response()->json($rides);
    }

    /**
     * Correct a booking's details. Refused once the ride is in motion or finished:
     * the route and time are committed by then, and the driver may already be
     * driving them. Status, assignments and series membership are not editable
     * here — they go through the lifecycle/assignment endpoints so audit rows
     * are always written.
     *
     * A moved return time moves the linked return leg with it (and vice versa),
     * so the pair can never disagree. Refused when the linked ride is already
     * in motion — change one half of a started trip would strand the driver.
     */
    public function update(UpdateRideRequest $request, Ride $ride)
    {
        if (! in_array($ride->status->code, UpdateRideRequest::EDITABLE_STATUSES, true)) {
            return response()->json([
                'message' => "A {$ride->status->code} ride can no longer be edited.",
            ], 409);
        }

        $data = $request->validated();
        $supportUserIds = array_key_exists('support_user_ids', $data)
            ? collect($data['support_user_ids'] ?? [])->map(fn (mixed $id): int => (int) $id)->unique()->values()->all()
            : null;
        unset($data['support_user_ids']);

        $returnRide = $ride->returnRide;
        $outboundRide = $ride->outboundRide;

        if (isset($data['return_pickup_at']) && $returnRide !== null
            && ! $this->isEditable($returnRide)
            && ! $this->sameInstant($returnRide->scheduled_pickup_at, $data['return_pickup_at'])) {
            return response()->json([
                'message' => "The return trip (#{$returnRide->id}) is already {$returnRide->status->code} and keeps its time.",
            ], 409);
        }

        if (isset($data['scheduled_pickup_at']) && $outboundRide !== null
            && ! $this->isEditable($outboundRide)
            && ! $this->sameInstant($outboundRide->return_pickup_at, $data['scheduled_pickup_at'])) {
            return response()->json([
                'message' => "The outbound ride (#{$outboundRide->id}) is already {$outboundRide->status->code} and keeps its return time.",
            ], 409);
        }

        DB::transaction(function () use ($ride, $data, $supportUserIds, $returnRide, $outboundRide) {
            $ride->fill($data)->save();

            // Saving contact details never changes status: review remains an
            // explicit transition, even while the ride is still submitted.
            if ($supportUserIds !== null) {
                $ride->supportUsers()->syncWithPivotValues($supportUserIds, ['tenant_id' => $ride->tenant_id]);
            }

            if (isset($data['return_pickup_at']) && $returnRide !== null) {
                $returnRide->update(['scheduled_pickup_at' => $data['return_pickup_at']]);
            }

            if (isset($data['scheduled_pickup_at']) && $outboundRide !== null) {
                $outboundRide->update(['return_pickup_at' => $data['scheduled_pickup_at']]);
            }

            // Every roundtrip is a linked pair. An edit that turns a one-way
            // ride into a roundtrip — or an older kept-as-one roundtrip that is
            // only now being touched — gains its return leg here.
            if ($outboundRide === null
                && $ride->trip_type === 'roundtrip'
                && $ride->return_ride_id === null
                && $ride->return_pickup_at !== null
                && $ride->return_pickup_at->greaterThan($ride->scheduled_pickup_at)) {
                $leg = $this->createReturnLeg($ride);
                $leg->supportUsers()->syncWithPivotValues(
                    $ride->supportUsers()->pluck('users.id')->all(),
                    ['tenant_id' => $ride->tenant_id],
                );
            }
        });

        return response()->json($ride->fresh(['status', 'activeAssignment', 'returnRide.status', 'supportUsers']));
    }

    private function isEditable(Ride $ride): bool
    {
        return in_array($ride->status->code, UpdateRideRequest::EDITABLE_STATUSES, true);
    }

    private function sameInstant(mixed $current, mixed $incoming): bool
    {
        if ($current === null || $incoming === null) {
            return $current === $incoming;
        }

        return CarbonImmutable::parse($current)->eq(CarbonImmutable::parse($incoming));
    }

    /** Execute a lifecycle step (start, pickup, transporting, arrival, drop-off, cancel). */
    public function transition(TransitionRideRequest $request, Ride $ride)
    {
        $data = $request->validated();

        // Allow cancellation by dispatchers, or by the driver assigned to this ride.
        if (($data['to_code'] ?? null) === 'cancelled') {
            $canCancel = $request->user()->canDo('rides.cancel');
            if (! $canCancel) {
                $profile = $request->user()->driverProfile;
                if ($profile) {
                    $canCancel = $ride->assignments()
                        ->where('driver_profile_id', $profile->id)
                        ->whereNull('unassigned_at')
                        ->exists();
                }
            }
            if (! $canCancel) {
                return response()->json(['message' => 'You may only cancel rides assigned to you.'], 403);
            }
        }

        // Closing out a trip requires driver execution rights (normal lifecycle
        // completion) or the agency completion permission (offline trips).
        if (($data['to_code'] ?? null) === 'completed'
            && ! $request->user()->canDo('rides.execute')
            && ! $request->user()->canDo('rides.complete')) {
            return response()->json(['message' => 'You may not complete rides.'], 403);
        }

        // Rejecting an assignment is a driver action: only the currently assigned
        // driver may release the ride back to the dispatch board as unassigned.
        if (($data['to_code'] ?? null) === 'unassigned') {
            $profile = $request->user()->driverProfile;
            $isAssignedDriver = $profile !== null && $ride->assignments()
                ->where('driver_profile_id', $profile->id)
                ->whereNull('unassigned_at')
                ->exists();
            if (! $isAssignedDriver) {
                return response()->json(['message' => 'Only the assigned driver may reject this ride.'], 403);
            }
        }

        $updated = $this->transitions->transition($ride, $data['to_code'], $request->user(), [
            'note' => $data['note'] ?? null,
            'incident' => $data['incident'] ?? null,
            'reason' => $data['reason'] ?? null,
            'lat' => $data['lat'] ?? null,
            'lng' => $data['lng'] ?? null,
            'mileage_claimed' => $data['mileage_claimed'] ?? null,
        ], UserTimezone::fromRequest($request), (bool) ($data['cancel_return_ride'] ?? false));

        return response()->json($updated);
    }

    /**
     * Consolidate a ride's claimed mileage (agency correction of driver-reported value).
     */
    public function updateMileage(Request $request, Ride $ride)
    {
        if (! $request->user()->canDo('rides.update')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'mileage_claimed' => ['required', 'numeric', 'min:0', 'max:9999.9'],
        ]);

        $ride->update(['mileage_claimed' => round((float) $data['mileage_claimed'], 1)]);

        return response()->json($ride->fresh(['status']));
    }
}
