<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_supplier_assessments', function (Blueprint $table): void {
            $table->string('phase', 20)->default('legacy');
            $table->foreignId('previous_id')->nullable()->constrained('inventory_supplier_assessments')->restrictOnDelete();
            $table->jsonb('supply_scopes')->nullable();
            $table->text('scope_notes')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->jsonb('evidence_snapshot')->nullable();
            $table->string('action_state', 20)->nullable();
            $table->date('follow_up_due_at')->nullable();
            $table->foreignId('followed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('held_at')->nullable();
            $table->text('hold_reason')->nullable();
            $table->jsonb('history')->default('[]');
            $table->index(['lab_id', 'inventory_item_supplier_id', 'assessment_date', 'id'], 'supplier_assessment_date');
            $table->index(['lab_id', 'phase', 'next_review_at'], 'supplier_review_queue');
            $table->index(['lab_id', 'action_state', 'follow_up_due_at'], 'supplier_action_queue');
            $table->index('previous_id');
        });
        DB::statement("create unique index supplier_open_qualification on inventory_supplier_assessments
            (lab_id, inventory_item_supplier_id) where deleted_at is null and phase in ('draft','pending','returned')");

        foreach (['i_orders', 'maintenance_tasks'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->jsonb('supplier_decision')->nullable();
            });
        }
        Schema::table('v_non_conformities', function (Blueprint $table): void {
            $table->foreignId('qualification_supplier_id')->nullable()->constrained('i_suppliers')->restrictOnDelete();
            $table->foreignId('supplier_assessment_id')->nullable()->constrained('inventory_supplier_assessments')->restrictOnDelete();
            $table->foreignId('supplier_order_id')->nullable()->constrained('i_orders')->restrictOnDelete();
            $table->foreignId('supplier_task_id')->nullable()->constrained('maintenance_tasks')->restrictOnDelete();
            $table->jsonb('supplier_link')->nullable();
            $table->index(['lab_id', 'qualification_supplier_id', 'verified_at'], 'supplier_quality_cases');
            $table->index('supplier_assessment_id');
            $table->index('supplier_order_id');
            $table->index('supplier_task_id');
        });
    }

    public function down(): void
    {
        Schema::table('v_non_conformities', function (Blueprint $table): void {
            $table->dropIndex('supplier_quality_cases');
            foreach (['qualification_supplier_id', 'supplier_assessment_id', 'supplier_order_id', 'supplier_task_id'] as $name) {
                $table->dropConstrainedForeignId($name);
            }
            $table->dropColumn('supplier_link');
        });
        foreach (['i_orders', 'maintenance_tasks'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('supplier_decision');
            });
        }
        DB::statement('drop index if exists supplier_open_qualification');
        Schema::table('inventory_supplier_assessments', function (Blueprint $table): void {
            $table->dropIndex('supplier_assessment_date');
            $table->dropIndex('supplier_review_queue');
            $table->dropIndex('supplier_action_queue');
            foreach (['previous_id', 'owner_id', 'reviewed_by_id', 'followed_by_id'] as $name) {
                $table->dropConstrainedForeignId($name);
            }
            $table->dropColumn(['phase', 'supply_scopes', 'scope_notes', 'reviewed_at', 'review_note', 'evidence_snapshot',
                'action_state', 'follow_up_due_at', 'held_at', 'hold_reason', 'history']);
        });
    }
};
