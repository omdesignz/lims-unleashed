<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environmental_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->string('area');
            $table->string('location')->nullable();
            $table->string('point_key', 64);
            $table->unique(['lab_id', 'point_key']);
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('equipment_id')->nullable()->constrained('i_items')->restrictOnDelete();
            $table->unsignedInteger('interval_minutes');
            $table->jsonb('limits');
            $table->text('instructions')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('effective_at');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'equipment_id']);
        });

        Schema::table('environmental_conditions', function (Blueprint $table): void {
            $table->foreignId('plan_id')->nullable()->constrained('environmental_plans')->restrictOnDelete();
            $table->unsignedInteger('plan_version')->nullable();
            $table->foreignId('equipment_id')->nullable()->constrained('i_items')->restrictOnDelete();
            $table->jsonb('equipment_snapshot')->nullable();
            foreach (['pressure_min_kpa', 'pressure_max_kpa', 'co2_min_ppm', 'co2_max_ppm'] as $limit) {
                $table->decimal($limit, 8, 2)->nullable();
            }
            $table->index(['lab_id', 'plan_id', 'recorded_at'], 'environmental_point_trend');
            $table->index(['lab_id', 'equipment_id', 'recorded_at'], 'environmental_equipment_usage');
        });

        Schema::create('environmental_deviations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('condition_id')->unique()->constrained('environmental_conditions')->restrictOnDelete();
            $table->string('state', 24)->default('open');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->timestamp('affected_from')->nullable();
            $table->text('containment')->nullable();
            $table->text('impact')->nullable();
            $table->text('cause')->nullable();
            $table->text('correction')->nullable();
            $table->timestamp('corrected_at')->nullable();
            $table->string('disposition', 24)->nullable();
            $table->text('rationale')->nullable();
            $table->foreignId('non_conformity_id')->nullable()->constrained('v_non_conformities')->restrictOnDelete();
            $table->foreignId('recovery_id')->nullable()->constrained('environmental_conditions')->restrictOnDelete();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('verification')->nullable();
            $table->jsonb('events')->default('[]');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'state', 'due_on']);
            $table->index(['lab_id', 'non_conformity_id']);
            $table->index('recovery_id');
        });

        Schema::create('environmental_impacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('deviation_id')->constrained('environmental_deviations')->restrictOnDelete();
            $table->foreignId('sample_entry_id')->constrained('sample_entries')->restrictOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('excluded_at')->nullable();
            $table->foreignId('excluded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('exclusion')->nullable();
            $table->timestamps();
            $table->index(['lab_id', 'sample_entry_id']);
        });
        DB::statement('create unique index environmental_active_impact on environmental_impacts (deviation_id, sample_entry_id) where excluded_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('environmental_impacts');
        Schema::dropIfExists('environmental_deviations');
        Schema::table('environmental_conditions', function (Blueprint $table): void {
            $table->dropIndex('environmental_point_trend');
            $table->dropIndex('environmental_equipment_usage');
            $table->dropConstrainedForeignId('equipment_id');
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['plan_version', 'equipment_snapshot', 'pressure_min_kpa', 'pressure_max_kpa', 'co2_min_ppm', 'co2_max_ppm']);
        });
        Schema::dropIfExists('environmental_plans');
    }
};
