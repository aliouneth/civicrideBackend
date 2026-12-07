<?php

use App\Models\Permission;
use App\Models\Tenant;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;

// Deployments migrate without seeding, so backfill the fleet permissions and
// re-sync every tenant's default roles (same pattern as the Support Team
// submission migration).
return new class extends Migration
{
    public function up(): void
    {
        foreach (array_keys(RolePermissionSeeder::MATRIX) as $permission) {
            Permission::firstOrCreate(['name' => $permission]);
        }

        Tenant::all()->each(fn (Tenant $tenant) => RolePermissionSeeder::seedTenantRoles($tenant));
    }

    public function down(): void
    {
        Permission::whereIn('name', ['vehicles.view', 'vehicles.manage'])->delete();
    }
};
