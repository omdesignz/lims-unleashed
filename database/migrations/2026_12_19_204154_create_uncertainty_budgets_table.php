<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Uncertainty budgets (ISO/IEC 17025:2017, 7.6). A budget belongs to one measurand at one
     * level; its sources carry the figures the combined uncertainty is worked out from.
     */
    public function up(): void
    {
        Schema::create('uncertainty_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('parameter_id')->nullable()->constrained('parameters')->nullOnDelete();
            $table->string('title', 200);
            $table->string('method', 200)->nullable();
            $table->string('matrix', 120)->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('level', 24, 12)->nullable();
            $table->decimal('range_min', 24, 12)->nullable();
            $table->decimal('range_max', 24, 12)->nullable();
            $table->string('expression', 10)->default('absolute');
            $table->decimal('target_uncertainty', 24, 12)->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->jsonb('approved_result')->nullable();
            $table->date('review_due_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_id', 'parameter_id']);
        });

        Schema::table('uncertainty_sources', function (Blueprint $table) {
            $table->foreignId('budget_id')->nullable()->constrained('uncertainty_budgets')->nullOnDelete();
            $table->decimal('value', 24, 12)->nullable();
            $table->boolean('is_relative')->default(false);
            $table->string('distribution', 20)->nullable();
            $table->decimal('coverage_factor', 8, 4)->nullable();
            $table->decimal('sensitivity', 24, 12)->nullable();
            $table->decimal('degrees_of_freedom', 12, 2)->nullable();
            $table->jsonb('replicates')->nullable();
            $table->string('evidence')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('uncertainty_sources', function (Blueprint $table) {
            $table->dropConstrainedForeignId('budget_id');
            $table->dropColumn(['value', 'is_relative', 'distribution', 'coverage_factor', 'sensitivity', 'degrees_of_freedom', 'replicates', 'evidence']);
        });
        Schema::dropIfExists('uncertainty_budgets');
    }
};
