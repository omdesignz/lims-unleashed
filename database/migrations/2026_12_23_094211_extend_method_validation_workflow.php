<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uncertainty_budgets', function (Blueprint $table): void {
            $table->unique(['id', 'lab_id'], 'validation_budget_lab');
        });
        Schema::table('method_validations', function (Blueprint $table): void {
            $table->date('plan_due_at')->nullable();
            $table->integer('plan_version')->default(0);
            $table->integer('study_version')->default(0);
            $table->jsonb('plan')->nullable();
            $table->jsonb('submission')->nullable();
            $table->jsonb('approval')->nullable();
            $table->text('workflow_note')->nullable();
            $table->decimal('uncertainty_max', 24, 12)->nullable();
            $table->string('uncertainty_expression', 12)->nullable();
            $table->foreignId('budget_id')->nullable()->index();
            $table->foreign(['budget_id', 'lab_id'], 'validation_budget')
                ->references(['id', 'lab_id'])->on('uncertainty_budgets')->restrictOnDelete();
            $table->jsonb('budget_snapshot')->nullable();
            $table->index(['lab_id', 'status', 'plan_due_at'], 'validation_agenda');
        });
        Schema::table('method_validation_studies', function (Blueprint $table): void {
            $table->text('criterion')->nullable();
            $table->integer('minimum_count')->nullable();
            $table->integer('confirmed_version')->nullable();
            $table->foreignId('material_use_id')->nullable()->index();
            $table->foreign(['material_use_id', 'lab_id'], 'validation_material_use')
                ->references(['id', 'lab_id'])->on('reagent_consumption')->restrictOnDelete();
            $table->jsonb('material_evidence')->nullable();
            $table->jsonb('control_evidence')->nullable();
            $table->boolean('from_controls')->default(false);
            $table->text('change_reason')->nullable();
            $table->index(['validation_id', 'lab_id', 'deleted_at'], 'validation_study_scope');
        });
        DB::statement("ALTER TABLE method_validations ADD CONSTRAINT validation_plan_state CHECK (
            status IN ('draft','running','submitted','returned','approved') AND plan_version >= 0 AND study_version >= 0
            AND (status NOT IN ('running','submitted','returned') OR (plan IS NOT NULL AND plan_version > 0))
            AND (status <> 'submitted' OR submission IS NOT NULL)
            AND (status <> 'approved' OR plan_version = 0 OR (approval IS NOT NULL AND approved_by_id IS NOT NULL AND approved_at IS NOT NULL))
            AND (budget_id IS NULL) = (budget_snapshot IS NULL)
            AND ((uncertainty_max IS NULL AND uncertainty_expression IS NULL)
                OR (uncertainty_max IS NOT NULL AND uncertainty_max > 0 AND uncertainty_expression IS NOT NULL AND uncertainty_expression IN ('absolute','relative')))
        )");
        DB::statement("ALTER TABLE method_validation_studies ADD CONSTRAINT validation_study_evidence CHECK (
            (minimum_count IS NULL OR minimum_count BETWEEN 2 AND 40000)
            AND (confirmed_version IS NULL OR confirmed_version > 0)
            AND (material_use_id IS NULL) = (material_evidence IS NULL)
            AND (control_evidence IS NULL OR jsonb_typeof(control_evidence) = 'array')
            AND (NOT from_controls OR (control_evidence IS NOT NULL AND jsonb_array_length(control_evidence) > 0))
        )");
        DB::statement('CREATE INDEX validation_control_links ON method_validation_studies USING gin (control_evidence jsonb_path_ops) WHERE control_evidence IS NOT NULL');
    }

    public function down(): void
    {
        if (DB::table('method_validations')->whereRaw('plan_version <> 0 OR study_version <> 0 OR num_nonnulls(plan_due_at, plan, approval, submission, workflow_note, budget_id, uncertainty_max) > 0')->exists()
            || DB::table('method_validation_studies')->whereRaw('num_nonnulls(criterion, minimum_count, confirmed_version, material_use_id, control_evidence, change_reason) > 0')->exists()) {
            throw new RuntimeException('Cannot remove retained method validation evidence.');
        }
        DB::statement('ALTER TABLE method_validation_studies DROP CONSTRAINT validation_study_evidence');
        DB::statement('ALTER TABLE method_validations DROP CONSTRAINT validation_plan_state');
        Schema::table('method_validation_studies', function (Blueprint $table): void {
            $table->dropForeign('validation_material_use');
            $table->dropIndex('validation_study_scope');
            $table->dropColumn(['criterion', 'minimum_count', 'confirmed_version', 'material_use_id', 'material_evidence', 'control_evidence', 'from_controls', 'change_reason']);
        });
        Schema::table('method_validations', function (Blueprint $table): void {
            $table->dropForeign('validation_budget');
            $table->dropColumn(['plan_due_at', 'plan_version', 'study_version', 'plan', 'submission', 'approval', 'workflow_note', 'uncertainty_max', 'uncertainty_expression', 'budget_id', 'budget_snapshot']);
        });
        Schema::table('uncertainty_budgets', function (Blueprint $table): void {
            $table->dropUnique('validation_budget_lab');
        });
    }
};
