<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaints', function (Blueprint $table): void {
            $table->boolean('from_portal')->default(false);
            $table->string('category', 30)->default('other');
            $table->string('subject_reference')->nullable();
            $table->text('expected_outcome')->nullable();
            $table->foreignId('subject_request_id')->nullable()->constrained('customer_requests')->nullOnDelete();
            $table->date('response_due_on')->nullable();
            $table->timestamp('awaiting_customer_since')->nullable();
            $table->text('investigation')->nullable();
            $table->string('outcome', 30)->nullable();
            $table->text('response')->nullable();
            $table->timestamp('proposed_at')->nullable();
            $table->foreignId('proposed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('follow_up_on')->nullable();
            $table->timestamp('last_follow_up_at')->nullable();
            $table->string('feedback', 30)->nullable();
            $table->timestamp('feedback_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('closure_basis', 30)->nullable();
            $table->string('checked_sources', 64)->nullable();
            $table->unsignedInteger('reopen_count')->default(0);
            $table->unsignedInteger('workflow_revision')->default(0);
            $table->jsonb('events')->nullable();
            $table->index(['lab_id', 'status', 'response_due_on']);
            $table->index(['lab_id', 'status', 'follow_up_on']);
        });
        DB::statement('CREATE UNIQUE INDEX complaints_portal_request_unique ON complaints (related_request_id) WHERE from_portal');

        Schema::create('complaint_links', function (Blueprint $table): void {
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('complaint_id')->constrained('complaints')->restrictOnDelete();
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->primary(['complaint_id', 'source_type', 'source_id']);
            $table->index(['lab_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_links');
        DB::statement('DROP INDEX IF EXISTS complaints_portal_request_unique');
        Schema::table('complaints', function (Blueprint $table): void {
            $table->dropIndex(['lab_id', 'status', 'response_due_on']);
            $table->dropIndex(['lab_id', 'status', 'follow_up_on']);
            $table->dropConstrainedForeignId('subject_request_id');
            $table->dropConstrainedForeignId('proposed_by_id');
            $table->dropConstrainedForeignId('reviewer_id');
            $table->dropColumn(['from_portal', 'category', 'subject_reference', 'expected_outcome', 'response_due_on',
                'awaiting_customer_since', 'investigation', 'outcome', 'response', 'proposed_at',
                'follow_up_on', 'last_follow_up_at', 'feedback', 'feedback_at', 'closed_at', 'closure_basis',
                'checked_sources', 'reopen_count', 'workflow_revision', 'events']);
        });
    }
};
