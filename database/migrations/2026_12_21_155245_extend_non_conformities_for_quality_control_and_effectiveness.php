<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v_non_conformities', function (Blueprint $table): void {
            $table->foreignId('control_chart_point_id')->nullable()->constrained('control_chart_points')->restrictOnDelete();
            $table->foreignId('qc_sample_entry_id')->nullable()->constrained('sample_entries')->restrictOnDelete();
            $table->jsonb('qc_source_snapshot')->nullable();
            $table->timestamp('plan_started_at')->nullable();
            $table->text('containment')->nullable();
            $table->text('impact_assessment')->nullable();
            $table->index(['lab_id', 'qc_sample_entry_id', 'status'], 'nc_qc_lot_status');
            $table->index(['control_chart_point_id', 'id'], 'nc_control_point');
        });

        DB::statement("create unique index nc_active_point on v_non_conformities (control_chart_point_id)
            where control_chart_point_id is not null and status <> 'closed' and deleted_at is null");
        DB::statement("create unique index nc_active_lot on v_non_conformities (qc_sample_entry_id)
            where qc_sample_entry_id is not null and control_chart_point_id is null and status <> 'closed' and deleted_at is null");

        Schema::table('v_non_conformity_actions', function (Blueprint $table): void {
            $table->text('effectiveness_criterion')->nullable();
            $table->date('verification_due_on')->nullable();
            $table->timestamp('implemented_at')->nullable();
            $table->foreignId('implemented_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('implementation_evidence')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['lab_id', 'verification_due_on'], 'nc_verification_deadline');
            $table->index(['lab_id', 'assigned_to_id', 'deleted_at'], 'nc_action_owners');
        });
    }

    public function down(): void
    {
        Schema::table('v_non_conformity_actions', function (Blueprint $table): void {
            $table->dropIndex('nc_verification_deadline');
            $table->dropIndex('nc_action_owners');
            $table->dropConstrainedForeignId('implemented_by_id');
            $table->dropConstrainedForeignId('checked_by_id');
            $table->dropColumn(['effectiveness_criterion', 'verification_due_on', 'implemented_at', 'implementation_evidence', 'checked_at']);
        });

        Schema::table('v_non_conformities', function (Blueprint $table): void {
            $table->dropIndex('nc_active_point');
            $table->dropIndex('nc_active_lot');
            $table->dropIndex('nc_qc_lot_status');
            $table->dropIndex('nc_control_point');
            $table->dropConstrainedForeignId('control_chart_point_id');
            $table->dropConstrainedForeignId('qc_sample_entry_id');
            $table->dropColumn(['qc_source_snapshot', 'plan_started_at', 'containment', 'impact_assessment']);
        });
    }
};
