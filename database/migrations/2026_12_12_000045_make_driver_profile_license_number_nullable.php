<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A fleet agency can add a driver before the licence number is known, exactly
// like the vehicle details: the API validates it as optional and the driver
// fills it in during onboarding.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->string('license_number', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('driver_profiles', function (Blueprint $table) {
            $table->string('license_number', 64)->nullable(false)->change();
        });
    }
};
