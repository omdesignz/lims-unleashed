<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Validation and verification of methods (ISO/IEC 17025:2017, 7.2), with the readings each conclusion rests on. */
    public function up(): void
    {
        Schema::create('method_validations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('parameter_id')->nullable()->constrained('parameters')->nullOnDelete();
            $table->string('title', 200);
            $table->string('kind', 15)->default('verification');
            $table->string('method', 200)->nullable();
            $table->string('matrix', 120)->nullable();
            $table->string('unit', 30)->nullable();
            $table->decimal('range_min', 24, 12)->nullable();
            $table->decimal('range_max', 24, 12)->nullable();
            $table->text('requirements')->nullable();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 15)->default('draft');
            $table->text('conclusion')->nullable();
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->date('review_due_at')->nullable();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_id', 'parameter_id']);
        });

        Schema::create('method_validation_studies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('validation_id')->constrained('method_validations')->cascadeOnDelete();
            $table->string('characteristic', 30);
            $table->string('title', 200)->nullable();
            $table->jsonb('readings')->nullable();
            $table->decimal('reference_value', 24, 12)->nullable();
            $table->decimal('reference_uncertainty', 24, 12)->nullable();
            $table->decimal('limit_min', 24, 12)->nullable();
            $table->decimal('limit_max', 24, 12)->nullable();
            $table->string('judged', 10)->nullable();
            $table->text('notes')->nullable();
            $table->date('performed_at')->nullable();
            $table->foreignId('performed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('method_validation_studies');
        Schema::dropIfExists('method_validations');
    }
};
