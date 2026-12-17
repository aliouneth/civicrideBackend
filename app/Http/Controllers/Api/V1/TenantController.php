<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Mail\SupervisorWelcomeMail;
use App\Models\Tenant;
use App\Services\SecurityAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;

class TenantController extends Controller
{
    /** Platform signup: creates tenant + settings + RBAC + owner (no auth). */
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

        SecurityAuditLogger::record('tenant.created', $request, subject: $tenant, context: ['slug' => $tenant->slug]);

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

    public function show()
    {
        return response()->json(app('tenant')->load('settings'));
    }

    /** Dispatch rules, timezone, service area — owner/admin only. */
    public function updateSettings(Request $request)
    {
        abort_unless($request->user()->canDo('tenants.settings'), 403);

        $data = $request->validate([
            'timezone' => ['sometimes', 'timezone'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'allow_driver_self_assignment' => ['sometimes', 'boolean'],
            'allow_support_team_ride_submission' => ['sometimes', 'boolean'],
            'agency_owns_fleet' => ['sometimes', 'boolean'],
            'auto_suggest_nearest_driver' => ['sometimes', 'boolean'],
            'max_rides_per_driver_per_day' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'service_area_geojson' => ['nullable', 'array'],
        ]);

        $settings = app('tenant')->settings;
        $settings->update($data);

        SecurityAuditLogger::record('tenant.settings_updated', $request, actor: $request->user(), subject: app('tenant'), context: ['fields' => array_keys($data)]);

        return response()->json($settings->fresh());
    }
}
