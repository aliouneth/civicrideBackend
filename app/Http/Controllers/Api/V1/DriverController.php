<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAvailabilityRequest;
use App\Models\DriverProfile;
use App\Models\Ride;
use App\Models\RideAttestation;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RideAssignmentService;
use App\Services\RidePriceService;
use App\Services\SecurityAuditLogger;
use App\Support\UserTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DriverController extends Controller
{
    /** Rides a driver still has to work: assigned, on the way, on board, or arrived. */
    private const OPEN_DRIVER_STATUSES = ['assigned', 'en_route', 'at_pickup', 'transporting', 'at_destination'];

    public function __construct(
        private RideAssignmentService $assignments,
        private RidePriceService $prices,
    ) {}

    public function index(Request $request)
    {
        $query = DriverProfile::with(['user', 'availability', 'defaultVehicle'])
            ->withCount('activeAssignments')
            ->when($request->q, fn ($q, $term) => $q->whereHas('user', fn ($u) => $u->whereRaw("name LIKE ?", ["%{$term}%"])))
            ->orderBy('id');

        if ($request->page) {
            return $query->cursorPaginate($request->page);
        }

        return $query->cursorPaginate(25);
    }

    public function show(DriverProfile $driverProfile)
    {
        return response()->json($driverProfile->load(['user', 'documents', 'availability', 'defaultVehicle']));
    }

    /** Save a driver's latest position during an assigned trip. */
    public function updateLocation(Request $request)
    {
        $data = $request->validate([
            'ride_id' => ['required', 'integer'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_meters' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // Mobile outbox may replay GPS samples after a long period offline.
            'recorded_at' => ['required', 'date', 'after_or_equal:'.now()->subDays(30)->toIso8601String(), 'before_or_equal:'.now()->addMinute()->toIso8601String()],
        ]);
        $profile = $request->user()->driverProfile()->firstOrFail();
        $ride = Ride::whereKey($data['ride_id'])
            ->whereHas('assignments', fn ($query) => $query
                ->where('driver_profile_id', $profile->id)
                ->whereNull('unassigned_at'))
            ->whereHas('status', fn ($query) => $query->whereIn('code', ['en_route', 'at_pickup', 'transporting', 'at_destination']))
            ->firstOrFail();

        DB::table('ride_location_points')->insert([
            'tenant_id' => $profile->tenant_id,
            'driver_profile_id' => $profile->id,
            'ride_id' => $ride->id,
            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],
            'accuracy_meters' => $data['accuracy_meters'] ?? null,
            'recorded_at' => $data['recorded_at'],
        ]);

        $latest = DB::table('driver_locations')
            ->where('tenant_id', $profile->tenant_id)
            ->where('driver_profile_id', $profile->id)
            ->first();
        if (!$latest || strtotime($data['recorded_at']) >= strtotime($latest->recorded_at)) {
            DB::table('driver_locations')->updateOrInsert(
                ['tenant_id' => $profile->tenant_id, 'driver_profile_id' => $profile->id],
                [
                'ride_id' => $ride->id,
                'latitude' => $data['latitude'],
                'longitude' => $data['longitude'],
                'accuracy_meters' => $data['accuracy_meters'] ?? null,
                'recorded_at' => $data['recorded_at'],
                'updated_at' => now(),
                'created_at' => now(),
                ],
            );
        }

        return response()->json([
            'saved' => true,
            'gps_distance_miles' => app(\App\Services\RideGpsDistanceService::class)->forRide($ride->id, $ride->tenant_id),
        ]);
    }

    /**
     * Drivers currently carrying an active ride. Location is optional: a
     * started ride must appear even when the driver has not shared a GPS fix.
     */
    public function locations(Request $request)
    {
        abort_unless($request->user()->canDo('drivers.view'), 403);

        $tenantId = app('tenant')?->id;
        $activeStatuses = ['en_route', 'at_pickup', 'transporting', 'at_destination'];
        $freshLocation = now()->subMinutes(10)->toDateTimeString();

        $query = DB::table('rides')
            ->join('ride_statuses as statuses', 'statuses.id', '=', 'rides.status_id')
            ->join('ride_assignments as assignments', function ($join): void {
                $join->on('assignments.ride_id', '=', 'rides.id')
                    ->whereNull('assignments.unassigned_at');
            })
            ->join('driver_profiles as drivers', 'drivers.id', '=', 'assignments.driver_profile_id')
            ->join('users', 'users.id', '=', 'drivers.user_id')
            ->leftJoin('vehicles', 'vehicles.id', '=', 'assignments.vehicle_id')
            ->leftJoin('driver_locations as locations', function ($join) use ($freshLocation): void {
                $join->on('locations.driver_profile_id', '=', 'drivers.id')
                    ->on('locations.ride_id', '=', 'rides.id')
                    ->where('locations.recorded_at', '>=', $freshLocation);
            })
            ->when($tenantId, fn ($q) => $q->where('rides.tenant_id', $tenantId))
            ->whereIn('statuses.code', $activeStatuses)
            ->select([
                'drivers.id as driver_id', 'users.name as driver_name', 'rides.id as ride_id',
                'rides.pickup_address', 'rides.dropoff_address', 'statuses.code as status',
                'vehicles.id as vehicle_id', 'vehicles.label as vehicle_label', 'vehicles.plate as vehicle_plate',
                'vehicles.make as vehicle_make', 'vehicles.model as vehicle_model',
                'locations.latitude', 'locations.longitude', 'locations.accuracy_meters', 'locations.recorded_at',
            ]);

        $locations = $query
            ->orderByDesc('locations.recorded_at')
            ->orderByDesc('rides.updated_at')
            ->get();

        return response()->json(['data' => $locations]);
    }

    /** Onboarding: driver completes license + vehicle details. */
    public function updateApplication(Request $request)
    {
        $profile = $request->user()->driverProfile()->firstOrFail();

        // Fleet agencies provide the car, so the personal-vehicle fields are optional.
        $vehicleRequired = app('tenant')->settings?->agency_owns_fleet ? 'nullable' : 'required';

        $data = $request->validate([
            'license_number' => ['required', 'string', 'max:64'],
            'license_expiry' => ['required', 'date', 'after:today'],
            'vehicle_make' => [$vehicleRequired, 'string', 'max:64'],
            'vehicle_model' => [$vehicleRequired, 'string', 'max:64'],
            'vehicle_year' => [$vehicleRequired, 'integer', 'min:2000', 'max:2030'],
            'vehicle_color' => [$vehicleRequired, 'string', 'max:32'],
            'vehicle_plate' => [$vehicleRequired, 'string', 'max:16'],
            'seats' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);

        $profile->update([
            'license_number' => $data['license_number'],
            'license_expiry' => $data['license_expiry'],
            'vehicle_make' => $data['vehicle_make'] ?? null,
            'vehicle_model' => $data['vehicle_model'] ?? null,
            'vehicle_year' => $data['vehicle_year'] ?? null,
            'vehicle_color' => $data['vehicle_color'] ?? null,
            'vehicle_plate' => $data['vehicle_plate'] ?? null,
            'seats' => $data['seats'] ?? $profile->seats,
            'onboarding_status' => 'documents_pending',
        ]);

        return response()->json($profile->fresh());
    }

    /** Document upload (license, insurance, registration). */
    public function uploadDocument(Request $request, ?DriverProfile $driverProfile = null)
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'in:license,insurance,vehicle_registration,background_check,other'],
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $profile = $driverProfile ?? $request->user()->driverProfile()->firstOrFail();
        $path = $data['file']->storeAs(
            "tenants/{$profile->tenant_id}/drivers/{$profile->id}",
            $data['file']->hashName()
        );
        $document = $profile->documents()->create([
            'type' => $data['type'],
            'file_path' => $path,
            'mime_type' => $data['file']->getMimeType(),
        ]);

        return response()->json($document, 201);
    }

    /** Approve/reject/suspend a driver application (admin only). */
    public function review(Request $request, DriverProfile $driverProfile)
    {
        $data = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected,suspended'],
        ]);

        $driverProfile->update([
            'onboarding_status' => $data['decision'],
            'approved_at' => $data['decision'] === 'approved' ? now() : null,
            'approved_by' => $request->user()->id,
        ]);

        return response()->json($driverProfile->fresh());
    }

    /** Replace the driver's whole weekly availability grid. */
    public function updateAvailability(UpdateAvailabilityRequest $request)
    {
        $profile = $request->user()->driverProfile()->firstOrFail();

        $profile->availability()->delete();
        $profile->availability()->createMany($request->validated()['windows']);

        return response()->json($profile->fresh('availability'));
    }

    /** Home base: used to compute each ride's total mileage (home → trip → home). */
    public function updateHome(Request $request)
    {
        $data = $request->validate([
            'home_address' => ['required', 'string', 'max:255'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $profile = $request->user()->driverProfile()->firstOrFail();
        if ($data['home_address'] !== $profile->home_address) {
            unset($data['home_lat'], $data['home_lng']);
        }
        $data = $this->fillMissingHomeCoordinates($data);
        $profile->update($data);
        $this->prices->recalculateForDriver($profile);

        return response()->json($profile->fresh());
    }

    /**
     * Add a driver to the agency. Supervisors, admins and schedulers create the
     * account with a one-time temporary password that they hand to the driver;
     * the first login forces a password change (same policy as user invites).
     * Platform admins must name the target agency in `agency_id`.
     */
    public function store(Request $request)
    {
        abort_unless($request->user()->canDo('drivers.create'), 403);

        $tenant = $this->resolveDriverTenant($request);

        // Vehicle details are optional: onboarding is progressive and a fleet
        // agency may not have assigned a car yet. They can be filled in later.
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'home_address' => ['required', 'string', 'max:255'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'vehicle_make' => ['nullable', 'string', 'max:64'],
            'vehicle_model' => ['nullable', 'string', 'max:64'],
            'vehicle_year' => ['nullable', 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'vehicle_color' => ['nullable', 'string', 'max:32'],
            'vehicle_plate' => ['nullable', 'string', 'max:16'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:30'],
            'license_number' => ['nullable', 'string', 'max:64'],
            'license_expiry' => ['nullable', 'date'],
            'onboarding_status' => ['sometimes', 'string', 'in:pending,approved,suspended'],
        ]);

        if (User::where('tenant_id', $tenant->id)->where('email', $data['email'])->exists()) {
            throw ValidationException::withMessages([
                'email' => ['A user with this email already exists in this agency.'],
            ]);
        }

        $data = $this->fillMissingHomeCoordinates($data);
        $driverRole = Role::where('tenant_id', $tenant->id)->where('name', 'driver')->firstOrFail();
        $status = $data['onboarding_status'] ?? 'pending';
        $temporaryPassword = Str::random(16);

        $user = User::create([
            'tenant_id' => $tenant->id,
            'role_id' => $driverRole->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $temporaryPassword,
            'must_change_password' => true,
        ]);

        $profile = $user->driverProfile()->create([
            'tenant_id' => $tenant->id,
            'license_number' => $data['license_number'] ?? null,
            'license_expiry' => $data['license_expiry'] ?? null,
            'vehicle_make' => $data['vehicle_make'] ?? null,
            'vehicle_model' => $data['vehicle_model'] ?? null,
            'vehicle_year' => $data['vehicle_year'] ?? null,
            'vehicle_color' => $data['vehicle_color'] ?? null,
            'vehicle_plate' => $data['vehicle_plate'] ?? null,
            'seats' => $data['seats'] ?? 4,
            'home_address' => $data['home_address'],
            'home_lat' => $data['home_lat'] ?? null,
            'home_lng' => $data['home_lng'] ?? null,
            'onboarding_status' => $status,
            'approved_at' => $status === 'approved' ? now() : null,
            'approved_by' => $status === 'approved' ? $request->user()->id : null,
        ]);

        // Audit trail; the temporary password is deliberately NOT recorded.
        SecurityAuditLogger::record(
            'driver.created',
            $request,
            actor: $request->user(),
            subject: $user,
            context: ['onboarding_status' => $status],
        );

        return response()->json([
            'driver' => $profile->load(['user', 'availability', 'activeAssignments', 'defaultVehicle']),
            'temporary_password' => $temporaryPassword,
        ], 201);
    }

    /** The tenant the new driver belongs to: request tenant, or agency_id for platform admins. */
    private function resolveDriverTenant(Request $request): Tenant
    {
        if (! $request->user()->is_platform_admin) {
            return app('tenant');
        }

        $request->validate([
            'agency_id' => ['required', 'integer', 'exists:tenants,id'],
        ]);

        return Tenant::findOrFail($request->integer('agency_id'));
    }

    /** Update a driver profile (agency/admin editing any driver in the tenant). */
    public function update(Request $request, DriverProfile $driverProfile)
    {
        // Schedulers edit the driver record (name/email, contact/vehicle/license,
        // home base) and may flip the onboarding status (e.g. temporary suspend).
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', 'unique:users,email,'.$driverProfile->user_id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'home_address' => ['sometimes', 'required', 'string', 'max:255'],
            'home_lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'vehicle_make' => ['sometimes', 'nullable', 'string', 'max:64'],
            'vehicle_model' => ['sometimes', 'nullable', 'string', 'max:64'],
            'vehicle_year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2030'],
            'vehicle_color' => ['sometimes', 'nullable', 'string', 'max:32'],
            'vehicle_plate' => ['sometimes', 'nullable', 'string', 'max:16'],
            'seats' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
            'license_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'license_expiry' => ['sometimes', 'nullable', 'date'],
            'default_vehicle_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('vehicles', 'id')->where('tenant_id', app()->bound('tenant') ? app('tenant')->id : null),
            ],
            'onboarding_status' => ['sometimes', 'string', 'in:pending,approved,suspended'],
        ]);

        if (array_key_exists('default_vehicle_id', $data) && $data['default_vehicle_id'] !== null) {
            $vehicle = Vehicle::whereKey($data['default_vehicle_id'])->first();

            if (! $vehicle?->isActive()) {
                throw ValidationException::withMessages([
                    'default_vehicle_id' => ['Only active fleet vehicles can be assigned.'],
                ]);
            }

            $taken = DriverProfile::where('default_vehicle_id', $vehicle->id)
                ->whereKeyNot($driverProfile->id)
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages([
                    'default_vehicle_id' => ['That vehicle is already assigned to another driver.'],
                ]);
            }
        }

        if (isset($data['home_address']) && $data['home_address'] !== $driverProfile->home_address) {
            unset($data['home_lat'], $data['home_lng']);
        }
        if (isset($data['home_address'])) {
            $data = $this->fillMissingHomeCoordinates($data);
        }

        $this->applyDriverUpdates($driverProfile, $data);

        if ($driverProfile->wasChanged(['home_address', 'home_lat', 'home_lng'])) {
            $this->prices->recalculateForDriver($driverProfile);
        }

        return response()->json($driverProfile->load(['user', 'availability', 'activeAssignments', 'defaultVehicle']));
    }

    /** Driver edits their own account (PUT /drivers/me). */
    public function updateMe(Request $request)
    {
        $driverProfile = $request->user()->driverProfile()->firstOrFail();

        // Drivers cannot change their own onboarding status or home base here;
        // those are managed via the dedicated endpoints (updateHome) or review.
        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', 'unique:users,email,'.$driverProfile->user_id],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'vehicle_make' => ['sometimes', 'nullable', 'string', 'max:64'],
            'vehicle_model' => ['sometimes', 'nullable', 'string', 'max:64'],
            'vehicle_year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2030'],
            'vehicle_color' => ['sometimes', 'nullable', 'string', 'max:32'],
            'vehicle_plate' => ['sometimes', 'nullable', 'string', 'max:16'],
            'seats' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:30'],
            'license_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'license_expiry' => ['sometimes', 'nullable', 'date'],
        ]);

        $this->applyDriverUpdates($driverProfile, $data);

        return response()->json($driverProfile->load(['user', 'availability', 'activeAssignments', 'defaultVehicle']));
    }

    private function applyDriverUpdates(DriverProfile $driverProfile, array $data): void
    {
        // Names/emails live on the linked user account.
        $userUpdates = array_filter([
            'name' => $data['name'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
        ], fn ($value) => $value !== null);
        if ($userUpdates && $driverProfile->user) {
            $driverProfile->user->update($userUpdates);
        }

        // Empty payload fields arrive as null (ConvertEmptyStringsToNull) but
        // these driver_profiles columns are NOT NULL — fall back to '' where safe.
        if (array_key_exists('home_address', $data)) {
            $driverProfile->home_address = $data['home_address'];
        }
        if (array_key_exists('home_lat', $data)) {
            $driverProfile->home_lat = $data['home_lat'];
        }
        if (array_key_exists('home_lng', $data)) {
            $driverProfile->home_lng = $data['home_lng'];
        }

        foreach (['vehicle_make', 'vehicle_model', 'vehicle_color', 'vehicle_plate', 'license_number'] as $column) {
            if (array_key_exists($column, $data)) {
                $driverProfile->{$column} = (string) ($data[$column] ?? '');
            }
        }
        if (array_key_exists('vehicle_year', $data) && $data['vehicle_year'] !== null) {
            $driverProfile->vehicle_year = (int) $data['vehicle_year'];
        }
        if (array_key_exists('seats', $data) && $data['seats'] !== null) {
            $driverProfile->seats = (int) $data['seats'];
        }
        if (isset($data['license_expiry'])) {
            $driverProfile->license_expiry = $data['license_expiry'];
        }
        if (array_key_exists('onboarding_status', $data)) {
            $driverProfile->onboarding_status = $data['onboarding_status'];
        }
        if (array_key_exists('default_vehicle_id', $data)) {
            $driverProfile->default_vehicle_id = $data['default_vehicle_id'];
        }

        $driverProfile->save();
    }

    /** Resolve an entered home address when its coordinates were not supplied. */
    private function fillMissingHomeCoordinates(array $data): array
    {
        if (! isset($data['home_address']) || (isset($data['home_lat']) && isset($data['home_lng']))) {
            return $data;
        }

        $coordinates = app(\App\Services\GeocodingService::class)->geocode($data['home_address']);
        if ($coordinates !== null) {
            $data['home_lat'] = $coordinates['lat'];
            $data['home_lng'] = $coordinates['lng'];
        }

        return $data;
    }

    /** Remove a driver profile. */
    public function destroy(DriverProfile $driverProfile)
    {
        $driverProfile->delete();

        return response()->json(null, 204);
    }

    /** Self-assignment: allowed only when the tenant enables it. */
    public function selfAssign(Request $request, Ride $ride)
    {
        if (! app('tenant')->settings->allow_driver_self_assignment) {
            return response()->json(['message' => 'Self-assignment is disabled by your agency.'], 403);
        }

        $profile = $request->user()->driverProfile()->firstOrFail();
        $assignment = $this->assignments->assign($ride, $profile, $request->user(), true);

        return response()->json($assignment, 201);
    }

    /**
     * Driver's own rides: active first, then upcoming. Optional status/month filters back the history view.
     *
     * `scope` narrows the list to the driver's working window: "today" (the
     * agency's current day, plus any ride still in progress) or "later" (rides
     * scheduled on a following day). Only rides the driver still has to work
     * are returned; days that are already over belong to the history view,
     * not to the driver's job list.
     */
    public function myRides(Request $request)
    {
        $data = $request->validate([
            'scope' => ['nullable', 'in:today,later'],
        ]);

        $profile = $request->user()->driverProfile()->firstOrFail();
        $scope = $data['scope'] ?? null;

        // The driver's day is their phone's calendar day, not the server's.
        $timezone = UserTimezone::fromRequest($request);
        [$dayStart, $dayEnd] = UserTimezone::dayBounds($timezone);

        $rides = Ride::with(['status', 'events', 'activeAssignment.driver.user', 'activeAssignment.vehicle'])
            ->visibleTo($request->user())
            ->whereHas('assignments', fn ($q) => $q
                ->where('driver_profile_id', $profile->id)
                ->whereNull('unassigned_at'))
            ->when($request->status, fn ($q, $code) => $q->whereHas('status', fn ($s) => $s->where('code', $code)))
            ->when($request->month, function ($q, string $month) use ($timezone): void {
                // Guard non-conforming values so they fall through to "no filter".
                if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
                    return;
                }
                [$from, $to] = UserTimezone::monthBounds($timezone, $month);
                $q->where('scheduled_pickup_at', '>=', $from)
                    ->where('scheduled_pickup_at', '<', $to);
            })
            ->when($scope === 'today', fn ($q) => $q->where(function ($q) use ($dayStart, $dayEnd) {
                $q->where(function ($q) use ($dayStart, $dayEnd) {
                    $q->where('scheduled_pickup_at', '>=', $dayStart)
                        ->where('scheduled_pickup_at', '<', $dayEnd);
                })->whereHas('status', fn ($s) => $s->whereIn('code', self::OPEN_DRIVER_STATUSES))
                    // A ride still under way belongs on the job list even when it
                    // was picked up before midnight.
                    ->orWhereHas('status', fn ($s) => $s->whereIn('code', ['en_route', 'at_pickup', 'transporting', 'at_destination']));
            }))
            ->when($scope === 'later', fn ($q) => $q
                ->where('scheduled_pickup_at', '>=', $dayEnd)
                ->whereHas('status', fn ($s) => $s->whereIn('code', self::OPEN_DRIVER_STATUSES)))
            ->orderBy('scheduled_pickup_at', $request->sort === 'desc' ? 'desc' : 'asc')
            ->cursorPaginate(25);

        return response()->json($rides);
    }

    /**
     * Update driver's notes/incident on an assigned ride without transitioning status.
     * Drivers can always add context to their active rides.
     */
    public function updateRideNotes(Request $request, Ride $ride)
    {
        $profile = $request->user()->driverProfile()->firstOrFail();

        // Ensure the driver is assigned to this ride
        $assigned = $ride->assignments()
            ->where('driver_profile_id', $profile->id)
            ->whereNull('unassigned_at')
            ->exists();

        if (! $assigned) {
            return response()->json(['message' => 'Not assigned to this ride.'], 403);
        }

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:2000'],
            'incident' => ['nullable', 'string', 'max:2000'],
        ]);

        // Store in ride's notes column and as metadata on latest event
        $ride->notes = $data['note'] ?? $ride->notes;
        $ride->save();

        return response()->json([
            'notes' => $ride->notes,
        ]);
    }

    /**
     * Monthly rides report. Drivers always report on themselves; schedulers /
     * admins pass a driver_profile_id to pick any driver in their agency. The
     * tenant scope keeps the target and the rides inside the requester's agency.
     *
     * Every ride carries the attestation the driver signed off for it (if any)
     * plus an `attested` total in the summary, so agency users can verify a
     * driver's monthly attestations from the same report.
     */
    public function report(Request $request)
    {
        $data = $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'driver_profile_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $timezone = UserTimezone::fromRequest($request);
        [$from, $to] = UserTimezone::monthBounds($timezone, $data['month']);

        $user = $request->user();
        $profile = $user->driverProfile()->exists()
            ? $user->driverProfile()->with('user')->firstOrFail()
            : DriverProfile::with('user')->findOrFail((int) ($data['driver_profile_id'] ?? 0));

        $rides = Ride::with(['status', 'activeAssignment.driver'])
            ->withExists('outboundRide')
            ->visibleTo($request->user())
            ->whereHas('assignments', fn ($q) => $q
                ->where('driver_profile_id', $profile->id)
                ->whereNull('unassigned_at'))
            ->where('scheduled_pickup_at', '>=', $from)
            ->where('scheduled_pickup_at', '<', $to)
            ->orderBy('scheduled_pickup_at')
            ->get();

        $completed = $rides->filter(fn (Ride $ride) => $ride->status?->code === 'completed');

        // Attestations the driver signed off for this month, keyed by ride so
        // each trip in the response can show when it was attested.
        $attestedAt = RideAttestation::query()
            ->whereIn('ride_id', $rides->pluck('id'))
            ->get(['ride_id', 'attested_at'])
            ->keyBy('ride_id');

        return response()->json([
            'driver' => ['id' => $profile->id, 'name' => $profile->user->name],
            'month' => $data['month'],
            'summary' => [
                'rides' => $rides->count(),
                'completed' => $completed->count(),
                'cancelled' => $rides->filter(fn (Ride $ride) => $ride->status?->code === 'cancelled')->count(),
                'attestable' => $rides->filter(fn (Ride $ride) => $ride->isAttestable())->count(),
                'attested' => $rides->filter(fn (Ride $ride) => $ride->isAttestable() && $attestedAt->has($ride->id))->count(),
            'fare_cents' => $completed->sum('price_cents'),
            'distance_miles' => round((float) $rides->sum('total_distance_miles'), 1),
            'mileage_claimed' => round((float) $rides->sum('mileage_claimed'), 1),
            'mileage_claimed_miles' => round((float) $rides->sum('mileage_claimed'), 1),
            ],
            'rides' => $rides->map(function (Ride $ride) use ($attestedAt): array {
                return $ride->makeHidden('outbound_ride_exists')->toArray() + [
                    // A ride that cannot be claimed must not read as attested,
                    // even if a row from before this rule exists.
                    'attested_at' => $ride->isAttestable()
                        ? $attestedAt->get($ride->id)?->attested_at?->toISOString()
                        : null,
                    'is_return_leg' => $ride->isReturnLeg(),
                    'is_attestable' => $ride->isAttestable(),
                ];
            })->values(),
        ]);
    }

    /**
     * Batch-attest rides from a report. Only rides that could actually be
     * claimed are attestable (completed trips and their own cancelled trips);
     * a cancelled return leg is skipped because it was closed with its
     * outbound and never driven. Everything else is silently skipped.
     * Idempotent per ride.
     */
    public function attestRides(Request $request)
    {
        $data = $request->validate([
            'ride_ids' => ['required', 'array', 'min:1'],
            'ride_ids.*' => ['required', 'integer'],
        ]);

        $profile = $request->user()->driverProfile()->firstOrFail();

        $rides = Ride::query()
            ->whereIn('id', $data['ride_ids'])
            ->where('tenant_id', $profile->tenant_id)
            ->whereHas('assignments', fn ($q) => $q
                ->where('driver_profile_id', $profile->id)
                ->whereNull('unassigned_at'))
            ->where(fn (Builder $query) => $query
                ->whereHas('status', fn (Builder $status) => $status->where('code', 'completed'))
                ->orWhere(fn (Builder $query) => $query
                    ->whereHas('status', fn (Builder $status) => $status->where('code', 'cancelled'))
                    ->whereDoesntHave('outboundRide')))
            ->get();

        $attested = 0;
        foreach ($rides as $ride) {
            $created = RideAttestation::firstOrCreate([
                'ride_id' => $ride->id,
            ], [
                'tenant_id' => $profile->tenant_id,
                'driver_profile_id' => $profile->id,
                'attested_at' => now(),
            ]);
            if ($created->wasRecentlyCreated) {
                $attested++;
            }
        }

        return response()->json([
            'attested' => $attested,
            'skipped' => count($data['ride_ids']) - $rides->count(),
        ]);
    }

    /** Agency view of rides that drivers have attested. */
    public function attestations(Request $request)
    {
        if (! $request->user()->canDo('reports.view') && ! $request->user()->canDo('rides.view')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->validate([
            'month' => ['sometimes', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'driver_profile_id' => ['sometimes', 'integer'],
        ]);

        $timezone = UserTimezone::fromRequest($request);

        $query = RideAttestation::with(['ride.status', 'ride.events.toStatus', 'driverProfile.user'])
            ->where('tenant_id', app('tenant')->id)
            // A cancelled return leg is not claimable: it was closed with its
            // outbound, so it can never be reimbursed even if an old row exists.
            ->whereHas('ride', fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->whereHas('status', fn (Builder $status) => $status->where('code', '!=', 'cancelled'))
                    ->orWhereDoesntHave('outboundRide')))
            ->when($data['month'] ?? null, function ($q, string $month) use ($timezone): void {
                [$from, $to] = UserTimezone::monthBounds($timezone, $month);
                $q->where('attested_at', '>=', $from)->where('attested_at', '<', $to);
            })
            ->when($data['driver_profile_id'] ?? null, fn ($q, $id) => $q->where('driver_profile_id', $id))
            ->orderByDesc('attested_at');

        $rows = $query->get()->map(function (RideAttestation $att) {
            $events = $att->ride?->events ?? collect();
            $start = $events->first(fn ($e) => $e->toStatus?->code === 'en_route');
            $end = $events->first(fn ($e) => $e->toStatus?->code === 'completed');
            $duration = null;
            if ($start && $end) {
                $duration = $start->created_at->diffInMinutes($end->created_at);
            }

            $ride = $att->ride;
            if ($ride) {
                $ride = $ride->toArray();
                $ride['ride_duration_minutes'] = $duration;
            }

            return [
                'id' => $att->id,
                'attested_at' => $att->attested_at?->toISOString(),
                'driver' => $att->driverProfile?->user?->name,
                'driver_profile_id' => $att->driver_profile_id,
                'ride' => $ride,
                'ride_duration_minutes' => $duration,
            ];
        });

        return response()->json(['data' => $rows]);
    }

    public function downloadUrl(DriverProfile $driverProfile, int $documentId)
    {
        // Schedulers/admins review via short-lived signed URLs — files never proxy through PHP.
        $document = $driverProfile->documents()->findOrFail($documentId);

        return response()->json([
            'url' => Storage::disk()->temporaryUrl($document->file_path, now()->addMinutes(15)),
        ]);
    }

    public function downloadOwnDocument(Request $request, int $documentId)
    {
        $profile = $request->user()->driverProfile()->firstOrFail();
        $document = $profile->documents()->findOrFail($documentId);

        return response()->json([
            'url' => Storage::disk()->temporaryUrl($document->file_path, now()->addMinutes(15)),
        ]);
    }
}
