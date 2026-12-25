<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proficiency_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->string('parameter');
            $table->string('matrix')->nullable();
            $table->string('method')->nullable();
            $table->string('unit', 100)->nullable();
            $table->string('scope_key', 64);
            $table->unsignedSmallInteger('interval_months');
            $table->text('rationale');
            $table->text('alternative')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['lab_id', 'scope_key']);
        });

        Schema::table('proficiency_tests', function (Blueprint $table): void {
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sample_entry_id')->nullable()->constrained('sample_entries')->restrictOnDelete();
            $table->jsonb('milestones')->default('[]');
        });

        Schema::create('proficiency_findings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('proficiency_test_id')->constrained('proficiency_tests')->restrictOnDelete();
            $table->string('name');
            $table->string('name_key');
            $table->string('state', 24)->default('open');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->text('impact')->nullable();
            $table->text('cause')->nullable();
            $table->text('correction')->nullable();
            $table->date('corrected_on')->nullable();
            $table->text('rationale')->nullable();
            $table->foreignId('non_conformity_id')->nullable()->constrained('v_non_conformities')->restrictOnDelete();
            $table->text('verification')->nullable();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->jsonb('events')->default('[]');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['proficiency_test_id', 'name_key']);
            $table->index(['lab_id', 'state', 'due_on']);
            $table->index(['lab_id', 'non_conformity_id']);
        });

        Schema::create('proficiency_impacts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('finding_id')->constrained('proficiency_findings')->restrictOnDelete();
            $table->foreignId('sample_entry_id')->constrained('sample_entries')->restrictOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason');
            $table->timestamp('excluded_at')->nullable();
            $table->foreignId('excluded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('exclusion')->nullable();
            $table->timestamps();
            $table->index(['lab_id', 'sample_entry_id']);
        });
        DB::statement('create unique index proficiency_active_impact on proficiency_impacts (finding_id, sample_entry_id) where excluded_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('proficiency_impacts');
        Schema::dropIfExists('proficiency_findings');
        Schema::table('proficiency_tests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sample_entry_id');
            $table->dropConstrainedForeignId('owner_id');
            $table->dropColumn('milestones');
        });
        Schema::dropIfExists('proficiency_plans');
    }
};
