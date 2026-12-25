<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\SafetyDefect;
use App\Models\SafetyInspection;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SafetyChecklist;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverSafetyInspectionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('filesystems.default', 'public');
        Storage::fake('public');

        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->tenant = Tenant::create([
            'name' => 'Acme Transit',
            'slug' => 'acme',
            'contact_email' => 'ops@acme.test',
            'is_active' => true,
        ]);
        $this->tenant->settings()->create(['timezone' => 'America/New_York', 'currency' => 'USD']);
        RolePermissionSeeder::seedTenantRoles($this->tenant);

        $this->driver = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => Role::where('tenant_id', $this->tenant->id)->where('name', 'driver')->firstOrFail()->id,
            'name' => 'Dana Driver',
            'email' => 'dana@acme.test',
            'password' => 'DriverPass123!',
            'is_active' => true,
        ]);
        $this->driver->driverProfile()->create([
            'tenant_id' => $this->tenant->id,
            'onboarding_status' => 'approved',
        ]);
    }

    /** @return list<array{question_id: string, answer: bool, note?: string}> */
    private function allYesResponses(): array
    {
        return array_map(
            fn (string $id): array => ['question_id' => $id, 'answer' => true],
            array_keys(SafetyChecklist::questions()),
        );
    }

    private function headers(): array
    {
        return ['X-Tenant' => 'acme', 'X-Timezone' => 'America/New_York'];
    }

    public function test_driver_must_pass_daily_inspection_before_dispatch_access(): void
    {
        Sanctum::actingAs($this->driver);

        $this->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('hasPassedToday', false)
            ->assertJsonPath('blocked', true);

        $this->getJson('/api/v1/drivers/me/rides', $this->headers())
            ->assertForbidden()
            ->assertJsonPath('code', 'SAFETY_CHECK_REQUIRED');

        $this->postJson('/api/v1/driver/safety-inspection', [
            'responses' => $this->allYesResponses(),
            'latitude' => 44.6819,
            'longitude' => -75.4832,
        ], $this->headers())->assertOk()->assertJsonPath('status', 'PASSED');

        $this->getJson('/api/v1/drivers/me/rides', $this->headers())->assertOk();
        $this->assertDatabaseCount('safety_inspections', 1);

        $this->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('hasPassedToday', true)
            ->assertJsonPath('blocked', false);
    }

    public function test_failed_inspection_locks_out_driver_and_creates_open_defects(): void
    {
        $token = $this->driver->createToken('api', ['driver'])->plainTextToken;

        $responses = $this->allYesResponses();
        $responses[0]['answer'] = false;
        $responses[0]['note'] = 'License expired last week';
        $responses[4]['answer'] = false;
        $responses[4]['note'] = 'Front left tire low';

        $this->withToken($token)->postJson('/api/v1/driver/safety-inspection', [
            'responses' => $responses,
        ], $this->headers())
            ->assertStatus(423)
            ->assertJsonPath('status', 'FAILED')
            ->assertJsonPath('message', 'Cannot login at this time.');

        $this->assertDatabaseCount('safety_inspections', 1);
        $this->assertDatabaseHas('safety_inspections', ['status' => 'FAILED']);
        $this->assertDatabaseCount('safety_defects', 2);
        $this->assertDatabaseHas('safety_defects', [
            'question_id' => 'license_valid',
            'failure_note' => 'License expired last week',
            'status' => 'OPEN',
        ]);

        // The dispatch token is revoked immediately (fresh request = fresh guard).
        $this->assertDatabaseCount('personal_access_tokens', 0);
        auth()->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me', $this->headers())->assertUnauthorized();

        // Next login reports the unresolved defects and blocks dispatch.
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => 'dana@acme.test',
            'password' => 'DriverPass123!',
        ], $this->headers())->assertOk();

        $login->assertJsonCount(2, 'safety_status.openDefects');
        $newToken = $login->json('token');

        $this->withToken($newToken)->getJson('/api/v1/drivers/me/rides', $this->headers())
            ->assertForbidden()
            ->assertJsonPath('code', 'SAFETY_DEFECTS_OPEN');

        // A new checklist cannot bypass defect resolution.
        $this->withToken($newToken)->postJson('/api/v1/driver/safety-inspection', [
            'responses' => $this->allYesResponses(),
        ], $this->headers())->assertUnprocessable();

        // Resolving with only notes (no photo proof) is rejected.
        $defects = SafetyDefect::where('driver_id', $this->driver->id)->get();
        $this->withToken($newToken)->post('/api/v1/driver/resolve-defects', [
            'resolutions' => $defects->map(fn (SafetyDefect $d): array => [
                'defect_id' => $d->id,
                'resolution_note' => 'Fixed',
            ])->all(),
        ], $this->headers())->assertStatus(422);

        // Photo proof + note for every defect resolves them and unlocks the checklist.
        $photos = [];
        foreach ($defects as $defect) {
            $photos[$defect->id] = UploadedFile::fake()->image("{$defect->question_id}.jpg");
        }

        $this->withToken($newToken)->post('/api/v1/driver/resolve-defects', [
            'resolutions' => $defects->map(fn (SafetyDefect $d): array => [
                'defect_id' => $d->id,
                'resolution_note' => 'Replaced license and inflated tire to 35 PSI',
            ])->all(),
            'photos' => $photos,
        ], $this->headers())->assertOk()->assertJsonCount(0, 'safety_status.openDefects');

        $this->assertDatabaseHas('safety_defects', [
            'question_id' => 'license_valid',
            'status' => 'RESOLVED',
            'review_status' => 'PENDING_REVIEW',
            'resolution_note' => 'Replaced license and inflated tire to 35 PSI',
        ]);
        $this->assertNotNull(SafetyDefect::where('question_id', 'tires_safe')->firstOrFail()->resolution_photo_url);

        $this->withToken($newToken)->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('requiresResolution', false)
            ->assertJsonPath('requiresInspection', true);

        $this->withToken($newToken)->postJson('/api/v1/driver/safety-inspection', [
            'responses' => $this->allYesResponses(),
        ], $this->headers())->assertOk()->assertJsonPath('status', 'PASSED');

        $this->withToken($newToken)->getJson('/api/v1/drivers/me/rides', $this->headers())->assertOk();
    }

    public function test_passed_inspection_is_scoped_to_the_drivers_local_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-25 23:30:00', 'America/New_York'));

        Sanctum::actingAs($this->driver);

        $this->postJson('/api/v1/driver/safety-inspection', [
            'responses' => $this->allYesResponses(),
        ], $this->headers())->assertOk()->assertJsonPath('status', 'PASSED');

        // Same local day in another timezone after midnight UTC still counts.
        Carbon::setTestNow(Carbon::parse('2026-12-26 04:00:00', 'UTC'));
        $this->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('hasPassedToday', true);

        // Next local calendar day requires a fresh inspection.
        Carbon::setTestNow(Carbon::parse('2026-12-26 00:30:00', 'America/New_York'));
        $this->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('hasPassedToday', false)
            ->assertJsonPath('blocked', true);

        Carbon::setTestNow();
    }

    public function test_non_driver_roles_are_not_blocked(): void
    {
        $supervisor = User::create([
            'tenant_id' => $this->tenant->id,
            'role_id' => Role::where('tenant_id', $this->tenant->id)->where('name', 'supervisor')->firstOrFail()->id,
            'name' => 'Sam Supervisor',
            'email' => 'sam@acme.test',
            'password' => 'SupervisorPass123!',
            'is_active' => true,
        ]);

        Sanctum::actingAs($supervisor);

        $this->getJson('/api/v1/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('blocked', false);
        $this->getJson('/api/v1/drivers', $this->headers())->assertOk();
    }

    public function test_spec_aliases_under_api_driver_are_registered(): void
    {
        Sanctum::actingAs($this->driver);

        $this->getJson('/api/driver/safety-status', $this->headers())
            ->assertOk()
            ->assertJsonPath('hasPassedToday', false);
    }
}
