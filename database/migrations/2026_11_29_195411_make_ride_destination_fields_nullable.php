<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Support Team submissions carry only a pickup; dispatch fills in the
// destination before accepting. The columns stay in place so the existing ride
// form and reports need no null-specific handling beyond the review queue.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rides', function (Blueprint $table) {
            $table->string('dropoff_address')->nullable()->change();
            $table->decimal('dropoff_lat', 10, 7)->nullable()->change();
            $table->decimal('dropoff_lng', 10, 7)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Incomplete submissions would violate the old constraints. Fall back
        // to the already-known pickup so a rolled-back database stays valid.
        DB::table('rides')->whereNull('dropoff_address')->update([
            'dropoff_address' => DB::raw('pickup_address'),
            'dropoff_lat' => DB::raw('pickup_lat'),
            'dropoff_lng' => DB::raw('pickup_lng'),
        ]);

        Schema::table('rides', function (Blueprint $table) {
            $table->string('dropoff_address')->nullable(false)->change();
            $table->decimal('dropoff_lat', 10, 7)->nullable(false)->change();
            $table->decimal('dropoff_lng', 10, 7)->nullable(false)->change();
        });
    }
};
