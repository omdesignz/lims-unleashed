<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v_files', function (Blueprint $table): void {
            $table->boolean('requires_review')->default(false);
            $table->unsignedInteger('control_revision')->default(0);
        });

        Schema::table('v_file_versions', function (Blueprint $table): void {
            $table->unsignedInteger('review_round')->default(0);
            $table->foreignId('designated_approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('approval_reason')->nullable();
            $table->date('review_due_at')->nullable();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->foreignId('last_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('periodic_reviews')->default(0);
            $table->jsonb('issue')->nullable();
            $table->index(['file_id', 'effective_at']);
        });

        Schema::table('workflow_tasks', function (Blueprint $table): void {
            $table->foreignUuid('version_id')->nullable()->constrained('v_file_versions')->cascadeOnDelete();
            $table->unsignedInteger('review_round')->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->index(['version_id', 'review_round']);
            $table->index(['assigned_to', 'status', 'cancelled_at']);
        });

        DB::statement(<<<'SQL'
            update v_file_versions v set review_due_at = f.review_due_at, last_reviewed_at = f.last_reviewed_at, last_reviewed_by = f.last_reviewed_by
            from v_files f where v.file_id = f.id and v.revision_code = f.revision_code and v.approved_at is not null
        SQL);
        DB::statement(<<<'SQL'
            update v_file_versions v set review_round = 1 from v_files f
            where v.file_id = f.id and f.revision_code = v.revision_code and f.status = 'in_review'
                and exists (select 1 from workflow_tasks t where t.file_id = f.id and t.type = 'review' and t.status in ('pending','in_progress'))
        SQL);
        DB::statement(<<<'SQL'
            update workflow_tasks t set version_id = v.id, review_round = 1 from v_file_versions v
            where v.review_round = 1 and t.file_id = v.file_id and t.type = 'review' and t.status in ('pending','in_progress')
        SQL);

        Schema::create('v_file_distributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('file_id')->constrained('v_files')->cascadeOnDelete();
            $table->foreignUuid('version_id')->constrained('v_file_versions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on');
            $table->text('instructions')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('withdrawal_reason')->nullable();
            $table->timestamps();
            $table->index(['file_id', 'version_id']);
            $table->index(['user_id', 'due_on']);
        });
        DB::statement('create unique index v_file_one_active_delivery on v_file_distributions (version_id, user_id) where withdrawn_at is null');

        Schema::create('v_file_quality_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignUuid('file_id')->constrained('v_files')->restrictOnDelete();
            $table->foreignUuid('version_id')->constrained('v_file_versions')->restrictOnDelete();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id');
            $table->string('purpose', 16);
            $table->text('reason');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_on')->nullable();
            $table->unsignedInteger('periodic_reviews')->default(0);
            $table->string('outcome', 16)->nullable();
            $table->foreignUuid('response_version_id')->nullable()->constrained('v_file_versions')->restrictOnDelete();
            $table->text('resolution')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['lab_id', 'source_type', 'source_id'], 'v_file_quality_source');
            $table->index(['file_id', 'outcome', 'due_on']);
        });
        DB::statement("create unique index v_file_quality_open_request on v_file_quality_links (file_id, source_type, source_id) where purpose = 'change' and outcome is null");
        DB::statement("create unique index v_file_quality_reference on v_file_quality_links (version_id, source_type, source_id) where purpose = 'reference' and outcome is null");
    }

    public function down(): void
    {
        Schema::dropIfExists('v_file_quality_links');
        Schema::dropIfExists('v_file_distributions');
        Schema::table('workflow_tasks', function (Blueprint $table): void {
            $table->dropIndex(['assigned_to', 'status', 'cancelled_at']);
            $table->dropIndex(['version_id', 'review_round']);
            $table->dropConstrainedForeignId('version_id');
            $table->dropColumn(['review_round', 'cancelled_at', 'cancellation_reason']);
        });
        Schema::table('v_file_versions', function (Blueprint $table): void {
            $table->dropIndex(['file_id', 'effective_at']);
            $table->dropConstrainedForeignId('designated_approver_id');
            $table->dropConstrainedForeignId('last_reviewed_by');
            $table->dropColumn(['review_round', 'approval_reason', 'review_due_at', 'last_reviewed_at', 'periodic_reviews', 'issue']);
        });
        Schema::table('v_files', function (Blueprint $table): void {
            $table->dropColumn(['requires_review', 'control_revision']);
        });
    }
};
