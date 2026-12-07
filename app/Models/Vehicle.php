<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Agency-owned fleet vehicle. A vehicle is only assignable while `active`;
 * `maintenance` and `retired` keep the record (and its ride history) intact.
 */
class Vehicle extends Model
{
    use BelongsToTenant;

    public const TYPES = ['sedan', 'suv', 'van', 'wheelchair_accessible', 'other'];

    public const STATUSES = ['active', 'maintenance', 'retired'];

    protected $fillable = [
        'tenant_id', 'label', 'make', 'model', 'year', 'color', 'plate',
        'seats', 'type', 'status', 'insurance_expiry', 'registration_expiry', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'seats' => 'integer',
            'insurance_expiry' => 'date',
            'registration_expiry' => 'date',
        ];
    }

    /** Drivers whose default vehicle this currently is (v1: at most one). */
    public function drivers()
    {
        return $this->hasMany(DriverProfile::class, 'default_vehicle_id');
    }

    public function assignments()
    {
        return $this->hasMany(RideAssignment::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
