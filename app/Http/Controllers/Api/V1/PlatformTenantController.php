<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\SupervisorWelcomeMail;
use App\Models\Tenant;
use App\Services\RidePriceService;
use App\Services\SecurityAuditLogger;
use Illuminate\Http\Request;
use App\Http\Requests\UpdateTenantRequest;
use App\Http\Requests\PlatformTenantIndexRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;

class PlatformTenantController extends Controller
{
    public function __construct(private RidePriceService $prices) {}

    public function index(PlatformTenantIndexRequest $request)
    {
        $perPage = $request->input('per_page', 25);
        $search = $request->input('search');

        $query = Tenant::with('settings', 'users');

        if ($search) {
            $query->where('name', 'like', '%'.$search.'%')
                ->orWhere('slug', 'like', '%'.$search.'%')
                ->orWhere('contact_email', 'like', '%'.$search.'%');
        }

        $tenants = $query->orderBy('name')->paginate($perPage);

        return response()->json([
            'data' => $tenants->items(),
            'per_page' => $perPage,
            'total' => $tenants->total(),
            'current_page' => $tenants->currentPage(),
            'last_page' => $tenants->lastPage(),
        ]);
    }

    public function show(Tenant $tenant)
    {
        return response()->json($tenant->load(['settings', 'users.role']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:64', 'alpha_dash', 'not_in:platform', 'unique:tenants,slug'],
            'contact_email' => ['required', 'email'],
            'phone' => ['nullable', 'string', 'max:32'],
            'mileage_rate_cents' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'timezone' => ['sometimes', 'timezone'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'agency_owns_fleet' => ['sometimes', 'boolean'],
            'supervisor.name' => ['required', 'string', 'max:255'],
            'supervisor.email' => ['required', 'email'],
            'supervisor.password' => ['required', 'string', Password::min(10)->letters()->numbers(), 'confirmed'],
        ]);

        $tenant = Tenant::create([
            'name' => $data['name'],
            'slug' => $data['slug'],
            'contact_email' => $data['contact_email'],
            'phone' => $data['phone'] ?? null,
            'mileage_rate_cents' => $data['mileage_rate_cents'] ?? null,
        ]);

        $supervisor = $tenant->provisionDefaults([
            'name' => $data['supervisor']['name'],
            'email' => $data['supervisor']['email'],
            'password' => $data['supervisor']['password'],
            'timezone' => $data['timezone'] ?? 'UTC',
            'currency' => $data['currency'] ?? 'USD',
            'agency_owns_fleet' => $data['agency_owns_fleet'] ?? false,
        ]);

        SecurityAuditLogger::record('tenant.created', $request, actor: $request->user(), subject: $tenant, context: ['slug' => $tenant->slug]);

        $this->sendSupervisorWelcome($tenant, $supervisor);

        return response()->json(['tenant' => $tenant->fresh('settings'), 'supervisor' => $supervisor], 201);
    }

    private function sendSupervisorWelcome(Tenant $tenant, \App\Models\User $supervisor): void
    {
        $loginUrl = rtrim((string) config('app.frontend_url', config('app.url')), '/').'/login';

        try {
            Mail::to($supervisor->email)->send(new SupervisorWelcomeMail($tenant, $supervisor, $loginUrl));
        } catch (\Throwable $e) {
            Log::warning('Supervisor welcome email could not be sent.', [
                'tenant_id' => $tenant->id,
                'tenant_slug' => $tenant->slug,
                'supervisor_id' => $supervisor->id,
                'email' => $supervisor->email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant)
    {
        $data = $request->validated();
        $oldRate = $tenant->mileage_rate_cents;

        $tenant->update([
            'name' => $data['name'],
            'slug' => $data['slug'],
            'contact_email' => $data['contact_email'],
            'phone' => $data['phone'] ?? null,
            'mileage_rate_cents' => $data['mileage_rate_cents'] ?? null,
        ]);

        if (array_key_exists('mileage_rate_cents', $data)
            && (int) $oldRate !== (int) ($tenant->mileage_rate_cents ?? 0)) {
            $this->prices->recalculateForTenant($tenant);
        }

        if (isset($data['timezone']) || isset($data['currency']) || isset($data['allow_driver_self_assignment'])
            || isset($data['allow_support_team_ride_submission']) || isset($data['agency_owns_fleet'])) {
            $tenant->settings()->update(array_filter([
                'timezone' => $data['timezone'] ?? null,
                'currency' => $data['currency'] ?? null,
                'allow_driver_self_assignment' => $data['allow_driver_self_assignment'] ?? null,
                'allow_support_team_ride_submission' => $data['allow_support_team_ride_submission'] ?? null,
                'agency_owns_fleet' => $data['agency_owns_fleet'] ?? null,
            ], fn ($v) => $v !== null));
        }

        if (! empty($data['supervisor'])) {
            // "supervisor" is the current role name; pre-rename tenants still
            // use "owner" for their agency head, so match both.
            $supervisor = $tenant->users()
                ->whereHas('role', fn ($q) => $q->whereIn('name', ['supervisor', 'owner']))
                ->first();
            if ($supervisor) {
                $supervisor->update(array_filter([
                    'name' => $data['supervisor']['name'] ?? null,
                    'email' => $data['supervisor']['email'] ?? null,
                    'password' => $data['supervisor']['password'] ?? null,
                ], fn ($v) => $v !== null));
            }
        }

        SecurityAuditLogger::record('tenant.updated', $request, actor: $request->user(), subject: $tenant, context: ['fields' => array_keys($data)]);

        return response()->json($tenant->fresh(['settings', 'users.role']));
    }

    public function toggleActive(Tenant $tenant, Request $request)
    {
        $tenant->update(['is_active' => ! $tenant->is_active]);

        SecurityAuditLogger::record('tenant.status_changed', $request, actor: $request->user(), subject: $tenant, context: ['is_active' => $tenant->is_active]);

        return response()->json($tenant->fresh());
    }
}