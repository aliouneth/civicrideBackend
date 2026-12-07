<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A driver may be assigned one agency vehicle. The unique index enforces the
// v1 rule "one car per driver" at the database level; pooled/shift scheduling
// would need a time-bounded assignment table instead.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table): void {
            $table->foreignId('default_vehicle_id')
                ->nullable()
                ->unique()
                ->after('vehicle_plate')
                ->constrained('vehicles')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_vehicle_id');
        });
    }
};
