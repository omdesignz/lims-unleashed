<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Quality objectives and what was measured in each period (ISO/IEC 17025:2017, 8.2 and 8.6). */
    public function up(): void
    {
        Schema::create('quality_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->string('title', 200);
            $table->text('plan')->nullable();
            $table->string('source', 40)->default('manual');
            $table->string('unit', 30)->nullable();
            $table->string('direction', 10)->default('at_least');
            $table->decimal('target', 16, 4);
            $table->string('frequency', 15)->default('monthly');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 15)->default('active');
            $table->text('conclusion')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_id', 'status']);
        });

        Schema::create('quality_objective_measurements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('objective_id')->constrained('quality_objectives')->cascadeOnDelete();
            $table->date('period_start');
            $table->decimal('value', 16, 4)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['objective_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_objective_measurements');
        Schema::dropIfExists('quality_objectives');
    }
};
