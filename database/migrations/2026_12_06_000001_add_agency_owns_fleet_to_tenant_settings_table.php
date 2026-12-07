<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Opt-in capability: false keeps the product's default assumption that drivers
// bring their own vehicles. Existing agencies are never converted implicitly.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->boolean('agency_owns_fleet')->default(false)->after('allow_support_team_ride_submission');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table): void {
            $table->dropColumn('agency_owns_fleet');
        });
    }
};
