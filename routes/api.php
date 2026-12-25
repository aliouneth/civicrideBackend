<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DriverController;
use App\Http\Controllers\Api\V1\DriverSafetyController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PlatformCancellationReasonController;
use App\Http\Controllers\Api\V1\PlatformTenantController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RideAssignmentController;
use App\Http\Controllers\Api\V1\RideBoardController;
use App\Http\Controllers\Api\V1\RideController;
use App\Http\Controllers\Api\V1\RideSeriesController;
use App\Http\Controllers\Api\V1\SecurityEventController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\VehicleController;
use App\Http\Middleware\BlockUntilPasswordChanged;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Http\Middleware\RequireSafetyClearance;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;

/**
 * Safety endpoints stay reachable while a driver is locked out so they can
 * fetch their status, upload resolution proof, and complete the daily check.
 */
$safetyRoutes = function (): void {
    Route::prefix('driver')->group(function () {
        Route::get('safety-status', [DriverSafetyController::class, 'status']);
        Route::post('safety-inspection', [DriverSafetyController::class, 'inspection']);
        Route::post('resolve-defects', [DriverSafetyController::class, 'resolveDefects']);
    });
};

/**
 * Tenant-scoped API. ResolveTenant binds the agency from X-Tenant (or the
 * subdomain); platform admins send X-Tenant: "" and operate on all tenants.
 */
Route::prefix('v1')->middleware(['tenant'])->group(function () use ($safetyRoutes) {
    // Brute-force protection (HIPAA §164.312(d), SOC 2 CC6.1): per-email and
    // per-IP limits defined in AppServiceProvider.
    Route::post('auth/register', [AuthController::class, 'register'])->middleware('throttle:auth');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('auth/session', [AuthController::class, 'session']);

    // Public agency list for the driver-registration dropdown (unauthenticated).
    Route::get('agencies', function (Illuminate\Http\Request $request) {
        $search = $request->q ?? '';
        $query = \App\Models\Tenant::where('is_active', true);
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%');
            });
        }
        $tenants = $query->with('settings:id,tenant_id,agency_owns_fleet')->orderBy('name')->get(['id', 'name', 'slug']);

        return response()->json($tenants->map(fn (\App\Models\Tenant $tenant): array => [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'agency_owns_fleet' => (bool) $tenant->settings?->agency_owns_fleet,
        ])->values());
    });

    Route::middleware(['auth:sanctum', BlockUntilPasswordChanged::class, RequireSafetyClearance::class])->group(function () use ($safetyRoutes) {
        Route::post('auth/logout', [AuthController::class, 'logout'])->withoutMiddleware(RequireSafetyClearance::class);
        Route::get('auth/me', [AuthController::class, 'me'])->withoutMiddleware(RequireSafetyClearance::class);
        Route::post('auth/change-password', [AuthController::class, 'changePassword'])->withoutMiddleware(RequireSafetyClearance::class);

        // Daily pre-trip safety check (exempt from the clearance gate above).
        Route::withoutMiddleware(RequireSafetyClearance::class)->group($safetyRoutes);

        // Rides, dispatch board, assignment, lifecycle
        Route::get('rides', [RideController::class, 'index']);
        Route::post('rides', [RideController::class, 'store']);
        Route::get('rides/board', [RideBoardController::class, 'index']);
        // Review queue: keep this before the {ride} binding so the literal
        // segment is never swallowed as a ride id.
        Route::get('rides/support-submissions/count', [RideController::class, 'supportSubmissionCount']);
        Route::get('rides/support-submissions', [RideController::class, 'supportSubmissions']);
        Route::get('rides/{ride}', [RideController::class, 'show']);
        Route::patch('rides/{ride}', [RideController::class, 'update']);
        Route::patch('rides/{ride}/mileage', [RideController::class, 'updateMileage']);
        Route::post('rides/{ride}/transition', [RideController::class, 'transition']);
        Route::post('rides/{ride}/assign', [RideAssignmentController::class, 'store']);
        Route::delete('rides/{ride}/assign', [RideAssignmentController::class, 'destroy']);
        Route::post('rides/{ride}/self-assign', [DriverController::class, 'selfAssign']);

        // Drivers
        Route::get('drivers', [DriverController::class, 'index']);
        Route::get('drivers/report', [DriverController::class, 'report']);
        Route::get('drivers/attestations', [DriverController::class, 'attestations']);
        Route::get('drivers/locations', [DriverController::class, 'locations']);
        Route::get('drivers/{driverProfile}', [DriverController::class, 'show']);
        Route::post('drivers', [DriverController::class, 'store']);
        Route::patch('drivers/{driverProfile}', [DriverController::class, 'update']);
        Route::delete('drivers/{driverProfile}', [DriverController::class, 'destroy']);
        Route::get('drivers/me/rides', [DriverController::class, 'myRides']);
        Route::put('drivers/me/location', [DriverController::class, 'updateLocation']);
        Route::put('drivers/me', [DriverController::class, 'updateMe']);
        Route::put('drivers/availability', [DriverController::class, 'updateAvailability']);
        Route::put('drivers/me/home', [DriverController::class, 'updateHome']);
        Route::post('drivers/review/{driverProfile}', [DriverController::class, 'review']);
        Route::post('drivers/me/documents', [DriverController::class, 'uploadDocument']);
        Route::post('drivers/me/rides/attest', [DriverController::class, 'attestRides']);
        Route::patch('drivers/me/rides/{ride}/notes', [DriverController::class, 'updateRideNotes']);

        // Cancellation reasons (active list for UI dropdowns)
        Route::get('cancellation-reasons', function () {
            return response()->json(\App\Models\CancellationReason::activeList());
        });

        // Server-side geocoding (avoids browser CORS / API keys in the client).
        Route::get('geocode/suggest', function (\Illuminate\Http\Request $request) {
            $query = trim((string) $request->query('q', ''));

            return response()->json(app(\App\Services\GeocodingService::class)->suggest($query));
        })->middleware('throttle:60,1');
        Route::get('geocode', function (\Illuminate\Http\Request $request) {
            $address = trim((string) $request->query('q', ''));
            if ($address === '') {
                return response()->json(null);
            }
            $result = app(\App\Services\GeocodingService::class)->geocodeWithStatus($address);
            if ($result['status'] === 'unavailable') {
                return response()->json(['message' => 'Address lookup is temporarily unavailable.'], 503);
            }

            return response()->json($result['result']);
        })->middleware('throttle:60,1');
        Route::get('drivers/me/documents/{documentId}', [DriverController::class, 'downloadOwnDocument']);
        Route::post('drivers/{driverProfile}/documents', [DriverController::class, 'uploadDocument']);
        Route::get('drivers/{driverProfile}/documents/{documentId}', [DriverController::class, 'downloadUrl']);

        // Tenant
        Route::get('tenant', [TenantController::class, 'show']);
        Route::patch('tenant/settings', [TenantController::class, 'updateSettings']);

        // Agency fleet vehicles (opt-in per tenant via tenant settings).
        Route::get('vehicles', [VehicleController::class, 'index']);
        Route::post('vehicles', [VehicleController::class, 'store']);
        Route::get('vehicles/{vehicle}', [VehicleController::class, 'show']);
        Route::patch('vehicles/{vehicle}', [VehicleController::class, 'update']);
        Route::delete('vehicles/{vehicle}', [VehicleController::class, 'destroy']);

        // Recurring ride series
        Route::get('ride-series', [RideSeriesController::class, 'index']);
        Route::get('ride-series/{seriesKey}', [RideSeriesController::class, 'show']);
        Route::patch('ride-series/{seriesKey}', [RideSeriesController::class, 'update']);
        Route::post('ride-series/{seriesKey}/cancel', [RideSeriesController::class, 'cancel']);
        Route::post('ride-series/{seriesKey}/shift', [RideSeriesController::class, 'shift']);

        // Reporting
        Route::get('reports/metrics', [ReportController::class, 'metrics']);
        Route::post('reports/exports', [ReportController::class, 'export']);
        Route::get('reports/exports/{reportExport}', [ReportController::class, 'show']);

        // Fleet users (invites, active toggles)
        Route::get('support-team-users', [UserController::class, 'supportTeamUsers']);
        Route::get('users', [UserController::class, 'index']);
        Route::post('users/invite', [UserController::class, 'invite']);
        Route::patch('users/{user}/active', [UserController::class, 'toggleActive']);

        // Security audit trail (read-only; writes go through SecurityAuditLogger)
        Route::get('security/events', [SecurityEventController::class, 'index']);

        // Personal notification inbox (agency staff alerts, assignment updates)
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

        // Messaging
        Route::get('messages', [MessageController::class, 'index']);
        Route::post('messages', [MessageController::class, 'store']);
        Route::post('messages/{message}/read', [MessageController::class, 'markRead']);
    });
});

// Alias for clients calling the spec's /api/driver/* paths directly.
Route::middleware(['tenant', 'auth:sanctum', BlockUntilPasswordChanged::class])->group($safetyRoutes);

// Platform administration — no tenant resolution, platform admins only.
Route::prefix('v1')->middleware(['auth:sanctum', RequirePlatformAdmin::class, BlockUntilPasswordChanged::class])->group(function () {
    Route::get('platform/tenants', [PlatformTenantController::class, 'index']);
    Route::post('platform/tenants', [PlatformTenantController::class, 'store']);
    Route::get('platform/tenants/{tenant}', [PlatformTenantController::class, 'show']);
    Route::patch('platform/tenants/{tenant}', [PlatformTenantController::class, 'update']);
    Route::patch('platform/tenants/{tenant}/active', [PlatformTenantController::class, 'toggleActive']);

    Route::get('platform/users', function () {
        return response()->json([
            'data' => \App\Models\User::where('is_platform_admin', true)->get(['id', 'name', 'email', 'is_active']),
        ]);
    });

    // Cross-tenant security audit trail (platform admins bypass permission checks).
    Route::get('platform/security/events', [SecurityEventController::class, 'index']);

    Route::post('platform/users', function (\Illuminate\Http\Request $request) {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(10)->letters()->numbers(), 'confirmed'],
        ]);

        $tenant = \App\Models\Tenant::first();
        $role = \App\Models\Role::firstOrCreate(
            ['tenant_id' => $tenant?->id, 'name' => 'platform-admin'],
            ['description' => 'Platform Administrator']
        );

        $user = \App\Models\User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
            'is_platform_admin' => true,
            'is_active' => true,
            'role_id' => $role->id,
        ]);

        \App\Services\SecurityAuditLogger::record(
            'platform.user_created',
            $request,
            actor: $request->user(),
            subject: $user,
        );

        return response()->json(['data' => $user], 201);
    });

    Route::patch('platform/users/{user}/active', function (\Illuminate\Http\Request $request, \App\Models\User $user) {
        // Never let a platform admin disable the account they're logged in as.
        if ($user->is_active && $user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot disable your own account.'], 422);
        }

        $user->update(['is_active' => ! $user->is_active]);

        \App\Services\SecurityAuditLogger::record(
            'platform.user_status_changed',
            $request,
            actor: $request->user(),
            subject: $user,
            context: ['is_active' => $user->is_active],
        );

        return response()->json(['data' => $user->fresh()]);
    });

    // Force the user to choose a new password: their next request (this login
    // session included) is blocked with 423 until auth/change-password runs.
    Route::patch('platform/users/{user}/force-password-reset', function (\Illuminate\Http\Request $request, \App\Models\User $user) {
        $user->update(['must_change_password' => true]);

        \App\Services\SecurityAuditLogger::record(
            'platform.user_password_reset_forced',
            $request,
            actor: $request->user(),
            subject: $user,
        );

        return response()->json(['data' => $user->fresh()]);
    });

    // Cancellation reasons — platform-wide reference data.
    Route::apiResource('platform/cancellation-reasons', PlatformCancellationReasonController::class);

    // Cross-agency aggregates for the platform dashboard. No tenant is bound
    // here, so the BelongsToTenant scope is skipped and counts span all tenants.
    Route::get('platform/metrics', function () {
        return response()->json([
            'total_rides' => \App\Models\Ride::notSubmitted()->count(),
        ]);
    });
});
