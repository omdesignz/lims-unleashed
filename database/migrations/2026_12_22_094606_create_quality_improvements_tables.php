<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quality_improvements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('opportunity');
            $table->text('benefit');
            $table->string('area', 40);
            $table->string('priority', 10)->default('normal');
            $table->string('status', 20)->default('proposed');
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('decide_by');
            $table->unsignedSmallInteger('cycle')->default(0);
            $table->text('method')->nullable();
            $table->string('indicator', 200)->nullable();
            $table->string('unit', 30)->nullable();
            $table->string('direction', 10)->nullable();
            $table->decimal('baseline', 16, 4)->nullable();
            $table->decimal('target', 16, 4)->nullable();
            $table->date('verify_on')->nullable();
            $table->timestamp('implemented_at')->nullable();
            $table->foreignId('objective_id')->nullable()->constrained('quality_objectives')->restrictOnDelete();
            $table->date('baseline_start')->nullable();
            $table->string('baseline_revision', 64)->nullable();
            $table->date('confirmation_start')->nullable();
            $table->decimal('result', 16, 4)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('checked_revision', 64)->nullable();
            $table->jsonb('events')->nullable();
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'status', 'verify_on']);
            $table->index(['lab_id', 'owner_id']);
        });

        Schema::create('improvement_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('improvement_id')->constrained('quality_improvements')->restrictOnDelete();
            $table->unsignedSmallInteger('cycle');
            $table->text('description');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on');
            $table->text('implementation')->nullable();
            $table->foreignId('completed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['improvement_id', 'cycle']);
            $table->index(['lab_id', 'owner_id', 'due_on']);
        });

        Schema::create('quality_improvement_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('improvement_id')->constrained('quality_improvements')->restrictOnDelete();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->date('period_start')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['lab_id', 'source_type', 'source_id'], 'improvement_sources');
        });
        DB::statement("ALTER TABLE quality_improvement_links ADD CONSTRAINT improvement_link_period CHECK ((source_type = 'quality_objective') = (period_start IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX improvement_unique_link ON quality_improvement_links (improvement_id, source_type, source_id, coalesce(period_start, '-infinity'::date))");
    }

    public function down(): void
    {
        if (DB::table('quality_improvements')->exists()) {
            throw new RuntimeException('Retain the improvement records and their evidence before removing these tables.');
        }
        Schema::dropIfExists('quality_improvement_links');
        Schema::dropIfExists('improvement_actions');
        Schema::dropIfExists('quality_improvements');
    }
};
