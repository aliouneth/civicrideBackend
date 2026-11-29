<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use BelongsToTenant, HasApiTokens;

    protected $fillable = [
        'tenant_id', 'role_id', 'name', 'email', 'phone',
        'password', 'is_platform_admin', 'is_active', 'must_change_password',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
        ];
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function driverProfile()
    {
        return $this->hasOne(DriverProfile::class);
    }

    public function supportRides(): BelongsToMany
    {
        return $this->belongsToMany(Ride::class, 'ride_support_user', 'user_id', 'ride_id')
            ->withPivot('tenant_id');
    }

    public function isRole(string ...$names): bool
    {
        return in_array($this->role->name, $names, true);
    }

    public function canDo(string $permission): bool
    {
        if ($this->is_platform_admin) {
            return true;
        }

        return $this->role->grants($permission);
    }
}
