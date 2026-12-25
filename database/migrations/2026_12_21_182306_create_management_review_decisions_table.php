<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('management_reviews', function (Blueprint $table): void {
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->text('agenda')->nullable();
            $table->jsonb('participant_ids')->nullable();
            $table->jsonb('input_notes')->nullable();
            $table->jsonb('minutes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('issue')->default(0);
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->unique(['id', 'lab_id']);
            $table->index(['lab_id', 'status', 'review_date'], 'review_programme');
        });

        Schema::create('management_review_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id');
            $table->foreignId('review_id');
            $table->foreign(['review_id', 'lab_id'], 'decision_review_lab_fk')->references(['id', 'lab_id'])->on('management_reviews')->cascadeOnDelete();
            $table->string('category', 30);
            $table->text('decision');
            $table->text('criterion');
            $table->string('input_key', 40)->nullable();
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->boolean('await_resolution')->default(false);
            $table->string('checked_source', 64)->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on');
            $table->date('verify_on');
            $table->string('status', 20)->default('proposed');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('implemented_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->jsonb('events');
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'review_id', 'status'], 'review_decision_parent');
            $table->index(['lab_id', 'status', 'due_on', 'verify_on'], 'review_decision_queue');
            $table->index(['lab_id', 'source_type', 'source_id'], 'review_decision_source');
            $table->index(['owner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('management_review_decisions');
        Schema::table('management_reviews', function (Blueprint $table): void {
            $table->dropIndex('review_programme');
            $table->dropUnique(['id', 'lab_id']);
            $table->dropConstrainedForeignId('submitted_by_id');
            $table->dropColumn(['period_from', 'period_to', 'agenda', 'participant_ids', 'input_notes', 'minutes', 'submitted_at', 'issue', 'workflow_revision']);
        });
    }
};
