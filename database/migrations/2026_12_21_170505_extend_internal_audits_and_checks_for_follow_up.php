<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('internal_audits', function (Blueprint $table): void {
            $table->text('objectives')->nullable();
            $table->text('agenda')->nullable();
            $table->unique(['id', 'lab_id']);
        });

        Schema::table('audit_checks', function (Blueprint $table): void {
            $table->foreignId('follow_up_owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('follow_up_due_on')->nullable();
            $table->text('follow_up_plan')->nullable();
            $table->jsonb('evidence_files')->nullable();
            $table->jsonb('follow_up_history')->nullable();
            $table->timestamp('followed_up_at')->nullable();
            $table->unsignedInteger('reviewed_revision')->nullable();

            $table->index(['lab_id', 'verdict', 'follow_up_due_on'], 'audit_finding_queue');
            $table->index(['follow_up_owner_id', 'follow_up_due_on'], 'audit_finding_owner');
            $table->index(['non_conformity_id', 'lab_id'], 'audit_finding_case');
            $table->dropForeign(['audit_id']);
            $table->dropForeign(['non_conformity_id']);
            $table->foreign(['audit_id', 'lab_id'], 'finding_audit_lab_fk')->references(['id', 'lab_id'])->on('internal_audits')->cascadeOnDelete();
            $table->foreign(['non_conformity_id', 'lab_id'], 'finding_nc_lab_fk')->references(['id', 'lab_id'])->on('v_non_conformities');
        });
    }

    public function down(): void
    {
        Schema::table('audit_checks', function (Blueprint $table): void {
            $table->dropForeign('finding_audit_lab_fk');
            $table->dropForeign('finding_nc_lab_fk');
            $table->foreign('audit_id')->references('id')->on('internal_audits')->cascadeOnDelete();
            $table->foreign('non_conformity_id')->references('id')->on('v_non_conformities')->nullOnDelete();
            $table->dropIndex('audit_finding_case');
            $table->dropIndex('audit_finding_owner');
            $table->dropIndex('audit_finding_queue');
            $table->dropConstrainedForeignId('follow_up_owner_id');
            $table->dropColumn(['follow_up_due_on', 'follow_up_plan', 'evidence_files', 'follow_up_history', 'followed_up_at', 'reviewed_revision']);
        });
        Schema::table('internal_audits', function (Blueprint $table): void {
            $table->dropUnique(['id', 'lab_id']);
            $table->dropColumn(['objectives', 'agenda']);
        });
    }
};
