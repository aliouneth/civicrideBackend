<?php

namespace Tests\Feature;

use App\Events\RideStatusUpdated;
use App\Jobs\ExportReportJob;
use App\Models\CancellationReason;
use App\Models\Permission;
use App\Models\ReportExport;
use App\Models\Ride;
use App\Models\RideEvent;
use App\Models\RideStatus;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RideStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Support Team submissions are a private intake state: dispatch completes and
 * explicitly reviews them before any normal ride surface can see the ride.
 */
class SupportTeamRideSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $supervisor;

    private User $scheduler;

    private User $supportOne;

    private User $supportTwo;

    private User $supportOtherTenant;

    private User $driver;

    private User $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-10 12:00:00', 'UTC'));

        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        $this->tenant = $this->makeTenant('acme');
        $this->tenant->settings()->update(['allow_support_team_ride_submission' => true]);
        RolePermissionSeeder::seedTenantRoles($this->tenant);
        (new RideStatusSeeder())->run();

        $this->supervisor = $this->makeUser('supervisor', 'Sam Supervisor', 'sam@acme.test');
        $this->scheduler = $this->makeUser('scheduler', 'Kim Scheduler', 'kim@acme.test');
        $this->supportOne = $this->makeUser('support_team', 'Sue Support', 'sue@acme.test');
        $this->supportTwo = $this->makeUser('support_team', 'Stan Support', 'stan@acme.test');
        $this->driver = $this->makeUser('driver', 'Dana Driver', 'dana@acme.test');

        $otherTenant = $this->makeTenant('beta');
        RolePermissionSeeder::seedTenantRoles($otherTenant);
        $this->supportOtherTenant = $this->makeUser('support_team', 'Bea Outside', 'bea@beta.test', $otherTenant);

        $this->platformAdmin = User::create([
            'tenant_id' => null,
            'role_id' => $this->roleId('support_team'),
            'name' => 'Pat Platform',
            'email' => 'platform@civicride.test',
            'password' => 'Sup3rvisorPass!',
            'is_platform_admin' => true,
        ]);
    }

    public function test_the_data_migration_is_idempotent(): void
    {
        $migration = require database_path('migrations/2026_11_29_000001_add_support_team_ride_submissions.php');
        $migration->up();
        $migration->up();

        $status = RideStatus::where('code', 'submitted_by_support_team')->firstOrFail();
        $this->assertSame('Submitted by Support Team', $status->label);
        $this->assertFalse($status->allows_assignment);
        $this->assertSame(1, Role::where('tenant_id', $this->tenant->id)->where('name', 'support_team')->count());
        $this->assertTrue($this->supportOne->fresh()->role->grants('rides.submit'));
    }

    public function test_a_supervisor_can_invite_a_support_team_user(): void
    {
        $response = $this->actingAsUser($this->supervisor)->postJson('/api/v1/users/invite', [
            'name' => 'New Support',
            'email' => 'new.support@acme.test',
            'role' => 'support_team',
        ])->assertCreated();

        $response->assertJsonPath('user.role.name', 'support_team');
        $this->assertDatabaseHas('users', [
            'tenant_id' => $this->tenant->id,
            'email' => 'new.support@acme.test',
        ]);
    }

    public function test_both_settings_editors_write_the_support_submission_switch(): void
    {
        $this->actingAsUser($this->supervisor)
            ->patchJson('/api/v1/tenant/settings', ['allow_support_team_ride_submission' => false])
            ->assertOk()
            ->assertJsonPath('allow_support_team_ride_submission', false);
        $this->assertFalse($this->tenant->settings()->first()->allow_support_team_ride_submission);

        Sanctum::actingAs($this->platformAdmin);
        $this->patchJson("/api/v1/platform/tenants/{$this->tenant->id}", [
            'name' => $this->tenant->name,
            'slug' => $this->tenant->slug,
            'contact_email' => $this->tenant->contact_email,
            'allow_support_team_ride_submission' => true,
        ])->assertOk()->assertJsonPath('settings.allow_support_team_ride_submission', true);

        $this->assertTrue($this->tenant->settings()->first()->allow_support_team_ride_submission);
    }

    public function test_a_disabled_setting_blocks_support_submissions(): void
    {
        $this->tenant->settings()->update(['allow_support_team_ride_submission' => false]);

        $this->actingAsUser($this->supportOne)
            ->postJson('/api/v1/rides', $this->submissionPayload())
            ->assertForbidden();

        $this->assertSame(0, Ride::withoutGlobalScopes()->count());
    }

    public function test_a_minimal_submission_is_created_hidden_and_auto_associates_the_submitter(): void
    {
        $response = $this->actingAsUser($this->supportOne)
            ->postJson('/api/v1/rides', $this->submissionPayload())
            ->assertCreated();

        $ride = Ride::withoutGlobalScopes()->findOrFail($response->json('id'));
        $this->assertSame('submitted_by_support_team', $ride->status->code);
        $this->assertNull($ride->dropoff_address);
        $this->assertSame([$this->supportOne->id], $this->supportUserIds($ride));
        $response->assertJsonPath('status.code', 'submitted_by_support_team');
    }

    public function test_missing_phone_and_pickup_coordinates_are_rejected(): void
    {
        $payload = $this->submissionPayload();
        unset(
            $payload['passenger_info']['phone'],
            $payload['pickup_address'],
            $payload['pickup_lat'],
            $payload['pickup_lng'],
        );

        $this->actingAsUser($this->supportOne)
            ->postJson('/api/v1/rides', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'passenger_info.phone', 'pickup_address', 'pickup_lat', 'pickup_lng',
            ]);

        $this->assertSame(0, Ride::withoutGlobalScopes()->count());
    }

    public function test_support_user_ids_must_be_active_support_users_in_the_same_tenant(): void
    {
        $this->actingAsUser($this->scheduler)
            ->postJson('/api/v1/rides', [
                ...$this->completePayload(),
                'support_user_ids' => [$this->driver->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('support_user_ids.0');

        $this->actingAsUser($this->scheduler)
            ->postJson('/api/v1/rides', [
                ...$this->completePayload(),
                'support_user_ids' => [$this->supportOtherTenant->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('support_user_ids.0');

        $this->assertSame(0, Ride::withoutGlobalScopes()->count());
    }

    public function test_dispatch_can_select_multiple_support_users_and_they_survive_an_edit(): void
    {
        $created = $this->actingAsUser($this->scheduler)
            ->postJson('/api/v1/rides', [
                ...$this->completePayload(),
                'support_user_ids' => [$this->supportOne->id, $this->supportTwo->id],
            ])
            ->assertCreated();

        $rideId = $created->json('id');
        $this->assertSame('pending', $this->statusCode($rideId));
        $this->assertEqualsCanonicalizing(
            [$this->supportOne->id, $this->supportTwo->id],
            $this->supportUserIds(Ride::withoutGlobalScopes()->findOrFail($rideId)),
        );

        $this->actingAsUser($this->scheduler)
            ->patchJson("/api/v1/rides/{$rideId}", [
                ...$this->completePayload(),
                'support_user_ids' => [$this->supportTwo->id, $this->supportOne->id],
            ])
            ->assertOk();

        $this->assertSame('pending', $this->statusCode($rideId));
        $this->assertEqualsCanonicalizing(
            [$this->supportOne->id, $this->supportTwo->id],
            $this->supportUserIds(Ride::withoutGlobalScopes()->findOrFail($rideId)),
        );
    }

    public function test_recurring_and_split_submissions_tag_and_associate_every_generated_ride(): void
    {
        $series = $this->createSubmission($this->supportOne, [
            'support_user_ids' => [$this->supportTwo->id],
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]);
        $this->assertSame(2, $series['series_size']);

        $occurrences = Ride::withoutGlobalScopes()->where('series_key', $series['series_key'])->get();
        $this->assertCount(2, $occurrences);
        foreach ($occurrences as $occurrence) {
            $this->assertSame('submitted_by_support_team', $occurrence->status->code);
            $this->assertEqualsCanonicalizing(
                [$this->supportOne->id, $this->supportTwo->id],
                $this->supportUserIds($occurrence),
            );
        }

        $this->actingAsUser($this->supportOne)
            ->postJson('/api/v1/rides', [
                ...$this->submissionPayload(),
                'trip_type' => 'roundtrip',
                'return_pickup_at' => '2026-11-10T11:00',
                'split_return' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['dropoff_address', 'dropoff_lat', 'dropoff_lng']);

        $split = $this->createSubmission($this->supportOne, [
            ...$this->completePayload(),
            'trip_type' => 'roundtrip',
            'return_pickup_at' => '2026-11-10T11:00',
            'split_return' => true,
        ]);

        foreach ([$split['id'], $split['return_ride']['id']] as $rideId) {
            $this->assertSame('submitted_by_support_team', $this->statusCode($rideId));
            $this->assertSame([$this->supportOne->id], $this->supportUserIds(Ride::withoutGlobalScopes()->findOrFail($rideId)));
        }
    }

    public function test_a_support_user_sees_only_their_associated_rides(): void
    {
        $own = $this->createSubmission($this->supportOne);
        $other = $this->createSubmission($this->supportTwo, [
            'passenger_info' => ['name' => 'Other Passenger', 'phone' => '5550101'],
        ]);

        $normal = $this->actingAsUser($this->scheduler)
            ->postJson('/api/v1/rides', $this->completePayload())
            ->assertCreated()
            ->json('id');

        $list = $this->actingAsUser($this->supportOne)->getJson('/api/v1/rides')->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertContains($own['id'], $ids);
        $this->assertNotContains($other['id'], $ids);
        $this->assertNotContains($normal, $ids);

        $this->actingAsUser($this->supportOne)
            ->getJson("/api/v1/rides/{$own['id']}")
            ->assertOk()
            ->assertJsonPath('support_users.0.id', $this->supportOne->id);

        $this->actingAsUser($this->supportOne)
            ->getJson("/api/v1/rides/{$other['id']}")
            ->assertForbidden();
    }

    public function test_submissions_are_hidden_from_boards_series_reports_exports_and_platform_metrics(): void
    {
        $submission = $this->createSubmission($this->supportOne, [
            'passenger_info' => ['name' => 'Hidden Submission Rider', 'phone' => '5550100'],
            'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'count' => 2],
        ]);
        $seriesKey = $submission['series_key'];
        $hiddenIds = Ride::withoutGlobalScopes()->where('series_key', $seriesKey)->pluck('id')->all();

        $normal = $this->actingAsUser($this->scheduler)
            ->postJson('/api/v1/rides', $this->completePayload())
            ->assertCreated()
            ->json('id');

        $this->actingAsUser($this->scheduler);
        $rideIds = $this->rideIdsFromRideList($this->getJson('/api/v1/rides')->assertOk());
        $this->assertContains($normal, $rideIds);
        foreach ($hiddenIds as $hiddenId) {
            $this->assertNotContains($hiddenId, $rideIds);
        }

        $boardIds = $this->rideIdsFromBoard($this->getJson('/api/v1/rides/board?include_completed=1')->assertOk());
        $this->assertContains($normal, $boardIds);
        foreach ($hiddenIds as $hiddenId) {
            $this->assertNotContains($hiddenId, $boardIds);
        }

        $seriesIndex = $this->getJson('/api/v1/ride-series')->assertOk();
        $this->assertNotContains($seriesKey, collect($seriesIndex->json('data'))->pluck('series_key')->all());
        // A series made up entirely of hidden submissions is indistinguishable
        // from one that never existed, so its detail endpoint stays a 404.
        $this->getJson("/api/v1/ride-series/{$seriesKey}")->assertNotFound();

        $metrics = $this->getJson('/api/v1/reports/metrics?from=2026-11-10&to=2026-11-10')->assertOk();
        $this->assertArrayNotHasKey('submitted_by_support_team', $metrics->json('by_status'));
        $this->assertSame(1, $metrics->json('by_status.pending'));
        $this->assertSame([], $metrics->json('per_driver'));

        Storage::fake(config('reports.export_disk'));
        $export = ReportExport::create([
            'tenant_id' => $this->tenant->id,
            'requested_by' => $this->supervisor->id,
            'type' => 'rides.range',
            'filters' => ['format' => 'csv', 'from' => '2026-11-10', 'to' => '2026-11-10', 'timezone' => 'UTC'],
            'status' => 'queued',
        ]);
        (new ExportReportJob($export))->handle();
        $csv = Storage::disk(config('reports.export_disk'))->get($export->file_path);
        $rows = array_map('str_getcsv', explode("\n", trim($csv)));
        $exportedIds = array_column(array_slice($rows, 1), 0);

        $this->assertStringNotContainsString('Hidden Submission Rider', $csv);
        $this->assertNotContains((string) $submission['id'], $exportedIds);
        $this->assertStringContainsString('Pat Rider', $csv);
        $this->assertContains((string) $normal, $exportedIds);

        Sanctum::actingAs($this->platformAdmin);
        $this->getJson('/api/v1/platform/metrics')
            ->assertOk()
            ->assertJsonPath('total_rides', 1);
    }

    public function test_the_review_queue_is_available_only_to_dispatch_reviewers(): void
    {
        $submission = $this->createSubmission($this->supportOne, [
            'support_user_ids' => [$this->supportTwo->id],
        ]);

        $response = $this->actingAsUser($this->scheduler)
            ->getJson('/api/v1/rides/support-submissions')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $response->assertJsonPath('data.0.id', $submission['id']);
        $response->assertJsonPath('data.0.passenger.name', 'Pat Rider');
        $response->assertJsonPath('data.0.pickup.address', '1 Main St');
        $response->assertJsonPath('data.0.status.code', 'submitted_by_support_team');
        $this->assertEqualsCanonicalizing(
            [$this->supportOne->id, $this->supportTwo->id],
            collect($response->json('data.0.support_users'))->pluck('id')->all(),
        );

        $this->actingAsUser($this->supportOne)
            ->getJson('/api/v1/rides/support-submissions')
            ->assertForbidden();
        $this->actingAsUser($this->driver)
            ->getJson('/api/v1/rides/support-submissions')
            ->assertForbidden();
    }

    public function test_the_review_queue_count_is_available_only_to_dispatch_reviewers(): void
    {
        $this->createSubmission($this->supportOne);
        $this->createSubmission($this->supportTwo);

        $this->actingAsUser($this->scheduler)
            ->getJson('/api/v1/rides/support-submissions/count')
            ->assertOk()
            ->assertJsonPath('count', 2);

        $this->actingAsUser($this->supportOne)
            ->getJson('/api/v1/rides/support-submissions/count')
            ->assertForbidden();
    }

    public function test_dispatch_editing_preserves_submission_status_and_accept_requires_complete_details(): void
    {
        Event::fake([RideStatusUpdated::class]);

        $submission = $this->createSubmission($this->supportOne);
        $rideId = $submission['id'];

        $this->actingAsUser($this->scheduler)
            ->postJson("/api/v1/rides/{$rideId}/transition", ['to_code' => 'pending'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('dropoff_address');
        $this->assertSame('submitted_by_support_team', $this->statusCode($rideId));

        $this->actingAsUser($this->scheduler)
            ->patchJson("/api/v1/rides/{$rideId}", [
                ...$this->completePayload(),
                'support_user_ids' => [$this->supportOne->id, $this->supportTwo->id],
            ])
            ->assertOk();
        $this->assertSame('submitted_by_support_team', $this->statusCode($rideId));

        $queue = $this->getJson('/api/v1/rides/support-submissions')->assertOk();
        $this->assertSame([$rideId], $this->rideIdsFromQueue($queue));
        $this->assertNotNull($queue->json('data.0.dropoff_address'));

        $this->postJson("/api/v1/rides/{$rideId}/transition", ['to_code' => 'pending'])->assertOk();
        $this->assertSame('pending', $this->statusCode($rideId));
        $this->assertSame([], $this->rideIdsFromQueue($this->getJson('/api/v1/rides/support-submissions')->assertOk()));
        Event::assertNotDispatched(RideStatusUpdated::class);

        // Once reviewed, a normal transition broadcasts again and stays audited.
        $this->postJson("/api/v1/rides/{$rideId}/transition", [
            'to_code' => 'cancelled',
            'reason' => CancellationReason::where('code', 'no_show')->firstOrFail()->code,
        ])->assertOk();
        Event::assertDispatchedTimes(RideStatusUpdated::class, 1);

        $event = RideEvent::where('ride_id', $rideId)->latest('id')->firstOrFail();
        $this->assertSame($this->scheduler->id, $event->actor_id);
        $this->assertSame('no_show', $event->metadata['reason']);
    }

    public function test_rejecting_a_submission_requires_and_records_a_reason(): void
    {
        Event::fake([RideStatusUpdated::class]);

        $submission = $this->createSubmission($this->supportOne);
        $rideId = $submission['id'];

        $this->actingAsUser($this->scheduler)
            ->postJson("/api/v1/rides/{$rideId}/transition", ['to_code' => 'cancelled'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->postJson("/api/v1/rides/{$rideId}/transition", [
            'to_code' => 'cancelled',
            'reason' => 'no_show',
            'note' => 'Dispatch could not verify the pickup.',
        ])->assertOk();

        $ride = Ride::withoutGlobalScopes()->findOrFail($rideId);
        $this->assertSame('cancelled', $ride->status->code);
        $this->assertSame('no_show', $ride->cancelled_reason);
        $this->assertSame([], $this->rideIdsFromQueue($this->getJson('/api/v1/rides/support-submissions')->assertOk()));
        Event::assertNotDispatched(RideStatusUpdated::class);

        $event = RideEvent::where('ride_id', $rideId)->sole();
        $this->assertSame($this->scheduler->id, $event->actor_id);
        $this->assertSame('no_show', $event->metadata['reason']);
    }

    public function test_support_users_cannot_accept_or_reject_their_own_submission(): void
    {
        $submission = $this->createSubmission($this->supportOne);
        $rideId = $submission['id'];

        $this->actingAsUser($this->supportOne)
            ->postJson("/api/v1/rides/{$rideId}/transition", ['to_code' => 'pending'])
            ->assertForbidden();
        $this->actingAsUser($this->supportOne)
            ->postJson("/api/v1/rides/{$rideId}/transition", [
                'to_code' => 'cancelled',
                'reason' => 'no_show',
            ])
            ->assertForbidden();

        $this->assertSame('submitted_by_support_team', $this->statusCode($rideId));
    }

    public function test_the_support_user_picker_is_dispatch_only(): void
    {
        $response = $this->actingAsUser($this->scheduler)
            ->getJson('/api/v1/support-team-users')
            ->assertOk();
        $ids = collect($response->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->supportOne->id, $this->supportTwo->id], $ids);
        $this->assertNotContains($this->driver->id, $ids);

        $this->actingAsUser($this->driver)
            ->getJson('/api/v1/support-team-users')
            ->assertForbidden();
    }

    /** @return array<string, mixed> */
    private function submissionPayload(): array
    {
        return [
            'passenger_info' => ['name' => 'Pat Rider', 'phone' => '5550100'],
            'pickup_address' => '1 Main St',
            'pickup_lat' => 44.5,
            'pickup_lng' => -88.5,
            'scheduled_pickup_at' => '2026-11-10T09:00',
            'price_cents' => 1000,
        ];
    }

    /** @return array<string, mixed> */
    private function completePayload(): array
    {
        return [
            ...$this->submissionPayload(),
            'dropoff_address' => '2 Main St',
            'dropoff_lat' => 44.6,
            'dropoff_lng' => -88.6,
        ];
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function createSubmission(User $user, array $extra = []): array
    {
        return $this->actingAsUser($user)
            ->postJson('/api/v1/rides', [...$this->submissionPayload(), ...$extra])
            ->assertCreated()
            ->json();
    }

    private function actingAsUser(User $user): static
    {
        Sanctum::actingAs($user);

        return $this->withHeader('X-Tenant', $this->tenant->slug);
    }

    private function makeTenant(string $slug): Tenant
    {
        $tenant = Tenant::create([
            'name' => ucfirst($slug).' Transit',
            'slug' => $slug,
            'contact_email' => 'ops@'.$slug.'.test',
            'is_active' => true,
        ]);
        $tenant->settings()->create(['timezone' => 'UTC', 'currency' => 'USD']);

        return $tenant;
    }

    private function makeUser(string $roleName, string $name, string $email, ?Tenant $tenant = null): User
    {
        $tenant ??= $this->tenant;

        return User::create([
            'tenant_id' => $tenant->id,
            'role_id' => Role::where('tenant_id', $tenant->id)->where('name', $roleName)->firstOrFail()->id,
            'name' => $name,
            'email' => $email,
            'password' => 'Sup3rvisorPass!',
            'is_active' => true,
        ]);
    }

    private function roleId(string $roleName): int
    {
        return Role::where('tenant_id', $this->tenant->id)->where('name', $roleName)->firstOrFail()->id;
    }

    private function statusCode(int $rideId): string
    {
        return Ride::withoutGlobalScopes()->findOrFail($rideId)->status->code;
    }

    /** @return array<int, int> */
    private function supportUserIds(Ride $ride): array
    {
        return $ride->supportUsers()->pluck('users.id')->sort()->values()->all();
    }

    /** @return array<int, int> */
    private function rideIdsFromRideList($response): array
    {
        return collect($response->json('data'))->pluck('id')->sort()->values()->all();
    }

    /** @return array<int, int> */
    private function rideIdsFromBoard($response): array
    {
        return collect($response->json('groups'))
            ->flatMap(fn (array $group): array => $group['rides'])
            ->pluck('id')
            ->sort()
            ->values()
            ->all();
    }

    /** @return array<int, int> */
    private function rideIdsFromQueue($response): array
    {
        return collect($response->json('data'))->pluck('id')->sort()->values()->all();
    }
}
