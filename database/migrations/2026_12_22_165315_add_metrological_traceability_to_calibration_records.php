<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calibration_standard_certificates', function (Blueprint $table): void {
            $table->string('decision', 24)->default('legacy');
            $table->string('origin', 24)->nullable();
            $table->string('method', 255)->nullable();
            $table->text('reference')->nullable();
            $table->string('evidence_reference', 255)->nullable();
            $table->foreignId('source_certificate_id')->nullable()->constrained('calibration_certificates')->restrictOnDelete();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->jsonb('chain_snapshot')->nullable();
            $table->jsonb('events')->default('[]');
            $table->index('source_certificate_id');
            $table->index(['calibration_standard_id', 'decision'], 'reference_decision');
        });

        Schema::table('calibration_jobs', function (Blueprint $table): void {
            $table->jsonb('reference_snapshot')->nullable();
        });

        Schema::create('calibration_reference_links', function (Blueprint $table): void {
            $table->foreignId('certificate_id')->constrained('calibration_standard_certificates')->restrictOnDelete();
            $table->foreignId('parent_id')->constrained('calibration_standard_certificates')->restrictOnDelete();
            $table->primary(['certificate_id', 'parent_id']);
            $table->index('parent_id');
        });
        DB::statement('alter table calibration_reference_links add check (certificate_id <> parent_id)');

        Schema::create('calibration_trace_uses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('reference_id')->constrained('calibration_standard_certificates')->restrictOnDelete();
            $table->foreignId('issued_id')->nullable()->constrained('calibration_certificates')->restrictOnDelete();
            $table->foreignId('task_id')->nullable()->constrained('maintenance_tasks')->restrictOnDelete();
            $table->foreignId('sample_entry_id')->nullable()->constrained('sample_entries')->restrictOnDelete();
            $table->date('used_on');
            $table->text('purpose')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['lab_id', 'reference_id']);
            $table->unique(['issued_id', 'reference_id']);
            $table->unique(['task_id', 'reference_id']);
            $table->unique(['sample_entry_id', 'reference_id', 'used_on'], 'trace_lot_reference_day');
        });
        DB::statement('alter table calibration_trace_uses add check (num_nonnulls(issued_id, task_id, sample_entry_id) = 1)');

        // Old issued versions retain their own payload even if the bench sheet was amended.
        DB::statement(<<<'SQL'
            insert into calibration_trace_uses
                (lab_id, reference_id, issued_id, used_on, created_by_id, created_at, updated_at)
            select distinct issued.lab_id, cert.id, issued.id,
                coalesce((issued.payload->'job'->>'calibrated_at')::date, issued.issued_at::date),
                issued.issued_by_id, issued.issued_at, issued.issued_at
            from calibration_certificates issued
            cross join lateral jsonb_array_elements(case when jsonb_typeof(issued.payload->'standards') = 'array'
                then issued.payload->'standards' else '[]'::jsonb end) entry
            join calibration_standard_certificates cert on cert.id::text = entry->'certificate'->>'id'
            join calibration_standards standard on standard.id = cert.calibration_standard_id and standard.lab_id = issued.lab_id
            SQL);

        Schema::create('calibration_trace_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('reference_id')->constrained('calibration_standard_certificates')->restrictOnDelete();
            $table->string('state', 24)->default('open');
            $table->text('reason');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->jsonb('affected');
            $table->foreignId('non_conformity_id')->nullable()->constrained('v_non_conformities')->restrictOnDelete();
            $table->text('assessment')->nullable();
            $table->string('disposition', 24)->nullable();
            $table->foreignId('assessed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('verification')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('events')->default('[]');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'state', 'due_on']);
            $table->index(['lab_id', 'non_conformity_id']);
            $table->index('reference_id');
        });
        DB::statement('create unique index trace_open_issue on calibration_trace_issues (reference_id) where verified_at is null');

        Schema::create('calibration_trace_impacts', function (Blueprint $table): void {
            $table->foreignId('issue_id')->constrained('calibration_trace_issues')->restrictOnDelete();
            $table->foreignId('sample_entry_id')->constrained('sample_entries')->restrictOnDelete();
            $table->primary(['issue_id', 'sample_entry_id']);
            $table->index('sample_entry_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calibration_trace_impacts');
        Schema::dropIfExists('calibration_trace_issues');
        Schema::dropIfExists('calibration_trace_uses');
        Schema::dropIfExists('calibration_reference_links');
        Schema::table('calibration_jobs', function (Blueprint $table): void {
            $table->dropColumn('reference_snapshot');
        });
        Schema::table('calibration_standard_certificates', function (Blueprint $table): void {
            $table->dropIndex('reference_decision');
            $table->dropConstrainedForeignId('source_certificate_id');
            $table->dropConstrainedForeignId('reviewed_by_id');
            $table->dropColumn(['decision', 'origin', 'method', 'reference', 'evidence_reference', 'reviewed_at', 'review_note', 'chain_snapshot', 'events']);
        });
    }
};
