<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Snapshot of the fleet vehicle used for a ride. Copying the driver's default
// vehicle at assignment time keeps history correct when that default changes.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ride_assignments', function (Blueprint $table): void {
            $table->foreignId('vehicle_id')
                ->nullable()
                ->after('driver_profile_id')
                ->constrained('vehicles')
                ->nullOnDelete();

            $table->index(['vehicle_id', 'unassigned_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ride_assignments', function (Blueprint $table): void {
            $table->dropIndex(['vehicle_id', 'unassigned_at']);
            $table->dropConstrainedForeignId('vehicle_id');
        });
    }
};
