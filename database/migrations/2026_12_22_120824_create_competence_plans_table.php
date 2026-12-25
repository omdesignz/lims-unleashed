<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competence_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->string('capability');
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->text('need');
            $table->string('priority', 12)->default('normal');
            $table->date('due_on');
            $table->string('status', 20)->default('identified');
            $table->foreignId('trainer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assessor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('programme')->nullable();
            $table->date('scheduled_on')->nullable();
            $table->string('method', 32)->nullable();
            $table->text('criteria')->nullable();
            $table->unsignedSmallInteger('minimum_score')->nullable();
            $table->unsignedInteger('cycle')->default(0);
            $table->date('trained_on')->nullable();
            $table->string('training_reference')->nullable();
            $table->date('assessed_on')->nullable();
            $table->unsignedSmallInteger('score')->nullable();
            $table->foreignId('renewal_of_id')->nullable()->constrained('personnel_qualifications')->restrictOnDelete();
            $table->foreignId('qualification_id')->nullable()->unique()->constrained('personnel_qualifications')->restrictOnDelete();
            $table->jsonb('events')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'status', 'due_on']);
            $table->index(['lab_id', 'user_id']);
            $table->index(['lab_id', 'trainer_id']);
            $table->index(['lab_id', 'assessor_id']);
            $table->index('renewal_of_id');
        });
        DB::statement("create unique index competence_one_open_cycle on competence_plans
            (lab_id, user_id, lower(trim(capability)), coalesce(department_id, 0))
            where deleted_at is null and status in ('identified', 'planned', 'trained', 'passed')");

        Schema::create('competence_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('competence_plans')->restrictOnDelete();
            $table->foreignUuid('file_id')->constrained('v_files')->restrictOnDelete();
            $table->foreignUuid('version_id')->constrained('v_file_versions')->restrictOnDelete();
            $table->string('revision_code');
            $table->timestamp('replaced_at')->nullable();
            $table->timestamps();
            $table->index(['file_id', 'replaced_at']);
            $table->index(['plan_id', 'replaced_at']);
        });
        DB::statement('create unique index competence_current_document on competence_documents (plan_id, file_id) where replaced_at is null');

        Schema::create('competence_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plan_id')->constrained('competence_plans')->restrictOnDelete();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->timestamp('fulfilled_at')->nullable();
            $table->foreignId('withdrawn_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('withdrawn_at')->nullable();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamps();
            $table->index(['lab_id', 'source_type', 'source_id']);
            $table->index('plan_id');
        });
        DB::statement('create unique index competence_live_source on competence_sources (plan_id, source_type, source_id) where withdrawn_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('competence_sources');
        Schema::dropIfExists('competence_documents');
        Schema::dropIfExists('competence_plans');
    }
};
