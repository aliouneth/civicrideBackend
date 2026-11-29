<?php

use App\Models\Permission;
use App\Models\Tenant;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Deployments migrate without seeding, so backfill the new permissions, the
// tenant-scoped Support Team role, and the review status by stable name/code.
return new class extends Migration
{
    public function up(): void
    {
        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        Tenant::all()->each(fn (Tenant $tenant) => RolePermissionSeeder::seedTenantRoles($tenant));

        DB::table('ride_statuses')->upsert([
            [
                'code' => 'submitted_by_support_team',
                'label' => 'Submitted by Support Team',
                'sort_order' => 5,
                'is_terminal' => false,
                'allows_assignment' => false,
            ],
        ], ['code'], ['label', 'sort_order', 'is_terminal', 'allows_assignment']);
    }

    public function down(): void
    {
        // Reference data may now be referenced by rides and events; leave it in place.
    }
};
