<?php

namespace Tests\Feature;

use App\Mail\SupervisorWelcomeMail;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TenantCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_creating_a_tenant_sends_supervisor_welcome_email(): void
    {
        Mail::fake();
        config()->set('app.frontend_url', 'https://app.civicride.test');

        $platformTenant = Tenant::create([
            'name' => 'Platform',
            'slug' => 'platform-system',
            'contact_email' => 'platform@example.test',
            'is_active' => true,
        ]);
        $platformRole = Role::create([
            'tenant_id' => $platformTenant->id,
            'name' => 'platform-admin',
            'description' => 'Platform Administrator',
        ]);
        $platformAdmin = User::create([
            'tenant_id' => $platformTenant->id,
            'role_id' => $platformRole->id,
            'name' => 'Platform Admin',
            'email' => 'platform-admin@example.test',
            'password' => 'Password1234',
            'is_platform_admin' => true,
            'is_active' => true,
        ]);

        Sanctum::actingAs($platformAdmin);

        $response = $this->postJson('/api/v1/platform/tenants', [
            'name' => 'Northside Mobility',
            'slug' => 'northside-mobility',
            'contact_email' => 'contact@northside.test',
            'phone' => '555-0100',
            'timezone' => 'America/Chicago',
            'currency' => 'USD',
            'agency_owns_fleet' => false,
            'supervisor' => [
                'name' => 'Nina Supervisor',
                'email' => 'nina.supervisor@northside.test',
                'password' => 'Password1234',
                'password_confirmation' => 'Password1234',
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('tenant.slug', 'northside-mobility');
        $response->assertJsonPath('supervisor.email', 'nina.supervisor@northside.test');

        $tenant = Tenant::where('slug', 'northside-mobility')->firstOrFail();
        $supervisor = User::where('email', 'nina.supervisor@northside.test')->firstOrFail();

        $this->assertSame($tenant->id, $supervisor->tenant_id);
        $this->assertSame('supervisor', $supervisor->role?->name);

        Mail::assertSent(SupervisorWelcomeMail::class, function (SupervisorWelcomeMail $mail) use ($tenant, $supervisor) {
            return $mail->hasTo($supervisor->email)
                && $mail->tenant->is($tenant)
                && $mail->supervisor->is($supervisor)
                && $mail->loginUrl === 'https://app.civicride.test/login';
        });

        Mail::assertSent(SupervisorWelcomeMail::class, 1);
    }
}
