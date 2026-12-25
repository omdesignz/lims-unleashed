<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quality_objectives', function (Blueprint $table): void {
            $table->foreignId('previous_id')->nullable()->unique()->constrained('quality_objectives')->nullOnDelete();
            $table->text('definition')->nullable();
            $table->decimal('baseline', 16, 4)->nullable();
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->jsonb('events')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->jsonb('closed_results')->nullable();
        });
        Schema::table('quality_objective_measurements', function (Blueprint $table): void {
            $table->text('absence_reason')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->text('analysis')->nullable();
            $table->text('action_plan')->nullable();
            $table->text('criterion')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('verify_on')->nullable();
            $table->text('implementation')->nullable();
            $table->foreignId('implemented_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('implemented_at')->nullable();
            $table->text('verification')->nullable();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->boolean('effective')->nullable();
            $table->date('confirmation_start')->nullable();
            $table->char('checked_revision', 64)->nullable();
        });
        Schema::create('quality_objective_links', function (Blueprint $table): void {
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('measurement_id')->constrained('quality_objective_measurements')->cascadeOnDelete();
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->primary(['measurement_id', 'source_type', 'source_id'], 'objective_measurement_source');
            $table->index(['lab_id', 'source_type', 'source_id'], 'objective_related_records');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_objective_links');
        Schema::table('quality_objective_measurements', function (Blueprint $table): void {
            $table->dropColumn(['absence_reason', 'recorded_at', 'analysis', 'action_plan', 'criterion', 'owner_id', 'due_on', 'reviewer_id',
                'verify_on', 'implementation', 'implemented_by_id', 'implemented_at', 'verification', 'verified_by_id',
                'verified_at', 'effective', 'confirmation_start', 'checked_revision']);
        });
        Schema::table('quality_objectives', function (Blueprint $table): void {
            $table->dropColumn(['previous_id', 'definition', 'baseline', 'workflow_revision', 'events', 'closed_at', 'closed_results']);
        });
    }
};
