<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Agency-owned fleet vehicles. Only vehicles in the `active` status may be
// assigned to a driver; `maintenance`/`retired` keep the record (and history)
// without putting a car back on the road.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_0900_ai_ci';

            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('label', 64)->nullable();
            $table->string('make', 64);
            $table->string('model', 64);
            $table->unsignedSmallInteger('year');
            $table->string('color', 32);
            $table->string('plate', 16);
            $table->unsignedTinyInteger('seats')->default(4);
            $table->string('type', 32)->default('sedan'); // sedan|suv|van|wheelchair_accessible|other
            $table->string('status', 16)->default('active'); // active|maintenance|retired
            $table->date('insurance_expiry')->nullable();
            $table->date('registration_expiry')->nullable();
            $table->text('notes')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->nullable();

            $table->unique(['tenant_id', 'plate']);
            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
