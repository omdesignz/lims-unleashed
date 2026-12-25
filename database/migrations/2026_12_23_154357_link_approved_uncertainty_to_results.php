<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('results', function (Blueprint $table): void {
            $table->foreignId('uncertainty_budget_id')->nullable()->index()->constrained('uncertainty_budgets')->restrictOnDelete();
            $table->jsonb('uncertainty_snapshot')->nullable();
        });
        // Preserve the scale of issued factors while accepting budget factors such as 2.025.
        DB::statement('ALTER TABLE results ALTER COLUMN uncertainty_coverage_factor TYPE numeric,
            ADD CONSTRAINT result_uncertainty_factor CHECK (scale(uncertainty_coverage_factor) <= 4 AND abs(uncertainty_coverage_factor) < 1000),
            ADD CONSTRAINT result_uncertainty_origin CHECK ((uncertainty_budget_id IS NULL) = (uncertainty_snapshot IS NULL))');
    }

    public function down(): void
    {
        if (DB::table('results')->whereNotNull('uncertainty_budget_id')->orWhereRaw('scale(uncertainty_coverage_factor) > 2')->exists()) {
            throw new RuntimeException('Cannot remove retained result uncertainty evidence.');
        }
        DB::statement('ALTER TABLE results DROP CONSTRAINT result_uncertainty_factor, ALTER COLUMN uncertainty_coverage_factor TYPE numeric(5,2)');
        Schema::table('results', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('uncertainty_budget_id');
            $table->dropColumn('uncertainty_snapshot');
        });
    }
};
