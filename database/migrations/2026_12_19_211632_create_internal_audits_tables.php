<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Internal audits and their checklist (ISO/IEC 17025:2017, 8.8). A finding is the answer to a question. */
    public function up(): void
    {
        Schema::create('internal_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('kind', 20)->default('internal');
            $table->text('scope')->nullable();
            $table->string('criteria', 500)->nullable();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('lead_auditor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('auditor_ids')->nullable();
            $table->string('external_auditor', 200)->nullable();
            $table->foreignId('auditee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('planned_from');
            $table->date('planned_until');
            $table->string('status', 20)->default('planned');
            $table->timestamp('started_at')->nullable();
            $table->text('strengths')->nullable();
            $table->text('conclusion')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['lab_id', 'planned_from']);
        });

        Schema::create('audit_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->cascadeOnDelete();
            $table->foreignId('audit_id')->constrained('internal_audits')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('clause', 20)->nullable();
            $table->text('question');
            $table->string('verdict', 20)->nullable();
            $table->text('evidence')->nullable();
            $table->foreignId('non_conformity_id')->nullable()->constrained('v_non_conformities')->nullOnDelete();
            $table->foreignId('answered_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['audit_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_checks');
        Schema::dropIfExists('internal_audits');
    }
};
