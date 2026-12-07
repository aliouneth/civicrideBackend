<?php

use App\Models\Permission;
use App\Models\Tenant;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Migrations\Migration;

// Deployments migrate without seeding, so backfill the new driver-creation
// permission and re-sync every tenant's default roles (same pattern as the
// fleet permissions migration).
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
        Permission::where('name', 'drivers.create')->delete();
    }
};
