<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('safety_defects', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('inspection_id')->constrained('safety_inspections')->cascadeOnDelete();
            $table->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $table->string('question_id', 64);
            $table->string('question_text', 500);
            $table->text('failure_note')->nullable();
            $table->string('status', 16)->default('OPEN'); // OPEN | RESOLVED
            $table->string('review_status', 32)->nullable(); // PENDING_REVIEW once resolved
            $table->string('resolution_photo_url', 2048)->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('safety_defects');
    }
};
