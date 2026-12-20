<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Risks and opportunities, impartiality included (ISO/IEC 17025:2017, 4.1.4 and 8.5), and each time they were rated. */
    public function up(): void
    {
        Schema::create('quality_risks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->string('kind', 15)->default('risk');
            $table->string('area', 30);
            $table->string('title', 200);
            $table->text('cause')->nullable();
            $table->text('effect')->nullable();
            $table->text('controls')->nullable();
            $table->unsignedTinyInteger('likelihood');
            $table->unsignedTinyInteger('impact');
            $table->unsignedTinyInteger('target_likelihood')->nullable();
            $table->unsignedTinyInteger('target_impact')->nullable();
            $table->string('treatment', 20)->nullable();
            $table->text('plan')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_at')->nullable();
            $table->timestamp('plan_done_at')->nullable();
            $table->unsignedSmallInteger('review_interval_months')->nullable();
            $table->date('next_review_at')->nullable();
            $table->string('status', 15)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('audit_check_id')->nullable()->constrained('audit_checks')->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_id', 'status']);
        });

        Schema::create('quality_risk_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('risk_id')->constrained('quality_risks')->cascadeOnDelete();
            $table->unsignedTinyInteger('likelihood');
            $table->unsignedTinyInteger('impact');
            $table->text('note')->nullable();
            $table->foreignId('rated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_risk_ratings');
        Schema::dropIfExists('quality_risks');
    }
};
