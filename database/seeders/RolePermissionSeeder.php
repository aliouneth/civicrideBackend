<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use Illuminate\Database\Seeder;

// Default RBAC matrix, copied per tenant on tenant creation (see Tenant model).
class RolePermissionSeeder extends Seeder
{
    /** Permission => roles that hold it. */
    public const MATRIX = [
        'tenants.settings'   => ['supervisor', 'admin'],
        'users.invite'       => ['supervisor', 'admin'],
        'users.manage'       => ['supervisor', 'admin'],
        'drivers.approve'    => ['supervisor', 'admin'],
        'drivers.create'     => ['supervisor', 'admin', 'scheduler'],
        'drivers.view'       => ['supervisor', 'admin', 'scheduler'],
        'vehicles.view'      => ['supervisor', 'admin', 'scheduler'],
        'vehicles.manage'    => ['supervisor', 'admin', 'scheduler'],
        'rides.create'       => ['supervisor', 'admin', 'scheduler', 'support_team'],
        'rides.update'       => ['supervisor', 'admin', 'scheduler'], // correct details while not yet in motion
        'rides.view'         => ['supervisor', 'admin', 'scheduler', 'driver', 'support_team'],
        // Support Team may submit rides; dispatch roles decide what happens next.
        'rides.submit'       => ['support_team'],
        'rides.review_submissions' => ['supervisor', 'admin', 'scheduler'],
        'rides.assign'       => ['supervisor', 'admin', 'scheduler'],
        'rides.self_assign'  => ['driver'], // additionally gated by tenant setting
        'rides.execute'      => ['driver'],
        'rides.cancel'       => ['supervisor', 'admin', 'scheduler'],
        // Agency staff may close out trips a driver finished while unable to
        // use the system (e.g. outage), skipping the driver lifecycle steps.
        'rides.complete'     => ['supervisor', 'admin', 'scheduler'],
        'rides.series'       => ['supervisor', 'admin', 'scheduler'], // browse/rename/shift a recurring series
        'messages.send'      => ['supervisor', 'admin', 'scheduler', 'driver'],
        'reports.view'       => ['supervisor', 'admin', 'scheduler'],
        'reports.export'     => ['supervisor', 'admin'],
        'security.view'      => ['supervisor', 'admin'], // read the security audit trail
    ];

    public function run(): void
    {
        foreach (array_keys(self::MATRIX) as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }

        Tenant::all()->each(fn (Tenant $tenant) => $this->seedTenantRoles($tenant));
    }

    public static function seedTenantRoles(Tenant $tenant): void
    {
        $permissions = Permission::all()->keyBy('name');

        foreach (['supervisor', 'admin', 'scheduler', 'driver', 'support_team'] as $roleName) {
            $role = Role::firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => $roleName],
                ['description' => ucfirst($roleName).' role']
            );

            $allowed = array_keys(array_filter(
                self::MATRIX,
                fn (array $roles) => in_array($roleName, $roles, true)
            ));

            // filter() by name, NOT ->only($allowed): Eloquent\Collection::only()
            // matches on model primary keys, so passing permission *names* to it
            // returns an empty set — and sync([]) would then detach everything.
            $role->permissions()->sync(
                $permissions->filter(fn (Permission $p) => in_array($p->name, $allowed, true))->modelKeys()
            );
        }
    }
}
