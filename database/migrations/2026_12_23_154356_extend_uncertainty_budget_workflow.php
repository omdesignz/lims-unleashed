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
            $table->unsignedInteger('sources_version')->default(0);
            $table->unsignedInteger('approval_version')->default(0);
            $table->decimal('fixed_factor', 6, 4)->nullable();
            $table->string('factor_reason', 500)->nullable();
            $table->jsonb('submission')->nullable();
            $table->jsonb('feedback')->nullable();
            $table->jsonb('approval')->nullable();
            $table->jsonb('withdrawal')->nullable();
            $table->index(['lab_id', 'status', 'review_due_at'], 'uncertainty_reviews');
        });
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->unsignedSmallInteger('readings_per_result')->nullable();
            $table->string('control_key', 90)->nullable();
            $table->jsonb('control_snapshot')->nullable();
            $table->index(['budget_id', 'lab_id', 'deleted_at'], 'uncertainty_budget_sources');
        });
        DB::statement('ALTER TABLE uncertainty_sources ADD CONSTRAINT uncertainty_source_origin CHECK (
            (control_key IS NULL) = (control_snapshot IS NULL)
            AND num_nonnulls(control_key, method_study_id, readings_per_result) <= 1
            AND (readings_per_result IS NULL OR (readings_per_result BETWEEN 1 AND 200 AND replicates IS NOT NULL))
        )');
        DB::statement('CREATE UNIQUE INDEX one_active_uncertainty_control ON uncertainty_sources (budget_id, control_key)
            WHERE control_key IS NOT NULL AND is_active AND deleted_at IS NULL');
        DB::statement('CREATE INDEX uncertainty_controls ON uncertainty_sources USING gin (control_snapshot jsonb_path_ops) WHERE control_snapshot IS NOT NULL');
    }

    public function down(): void
    {
        if (DB::table('uncertainty_budgets')->whereRaw('sources_version <> 0 OR approval_version <> 0 OR num_nonnulls(fixed_factor, submission, feedback, approval, withdrawal) > 0')->exists()
            || DB::table('uncertainty_sources')->whereRaw('control_key IS NOT NULL OR readings_per_result IS NOT NULL')->exists()) {
            throw new RuntimeException('Cannot remove retained uncertainty budget evidence.');
        }
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->dropIndex('uncertainty_budget_sources');
            $table->dropColumn(['readings_per_result', 'control_key', 'control_snapshot']);
        });
        Schema::table('uncertainty_budgets', function (Blueprint $table): void {
            $table->dropIndex('uncertainty_reviews');
            $table->dropColumn(['sources_version', 'approval_version', 'fixed_factor', 'factor_reason', 'submission', 'feedback', 'approval', 'withdrawal']);
        });
    }
};
