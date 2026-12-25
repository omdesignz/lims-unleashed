<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('method_validation_studies', function (Blueprint $table): void {
            $table->unique(['id', 'lab_id'], 'validation_study_lab');
        });
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->foreignId('method_study_id')->nullable()->index();
            $table->foreign(['method_study_id', 'lab_id'], 'source_method_study')
                ->references(['id', 'lab_id'])->on('method_validation_studies')->restrictOnDelete();
            $table->jsonb('method_snapshot')->nullable();
        });
        Schema::table('uncertainty_budgets', function (Blueprint $table): void {
            $table->jsonb('approved_studies')->nullable();
        });
        DB::statement('ALTER TABLE uncertainty_sources ADD CONSTRAINT source_has_study_version CHECK ((method_study_id IS NULL) = (method_snapshot IS NULL))');
        DB::statement('CREATE UNIQUE INDEX one_active_contribution_per_study ON uncertainty_sources (budget_id, method_study_id)
            WHERE method_study_id IS NOT NULL AND is_active AND deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::table('uncertainty_sources')->whereNotNull('method_study_id')->exists()
            || DB::table('uncertainty_budgets')->whereNotNull('approved_studies')->exists()) {
            throw new RuntimeException('Cannot remove retained method contributions.');
        }
        Schema::table('uncertainty_budgets', function (Blueprint $table): void {
            $table->dropColumn('approved_studies');
        });
        Schema::table('uncertainty_sources', function (Blueprint $table): void {
            $table->dropForeign('source_method_study');
            $table->dropColumn(['method_snapshot', 'method_study_id']);
        });
        Schema::table('method_validation_studies', function (Blueprint $table): void {
            $table->dropUnique('validation_study_lab');
        });
    }
};
