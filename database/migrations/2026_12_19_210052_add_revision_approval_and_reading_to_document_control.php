<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Approval belongs to the revision that was approved, so the revision in force goes on
     * being known while the next one is prepared. Reading a revision is recorded per person.
     */
    public function up(): void
    {
        Schema::table('v_files', function (Blueprint $table): void {
            $table->boolean('lab_access')->default(false);
            $table->boolean('requires_acknowledgement')->default(false);
            $table->unsignedSmallInteger('review_interval_months')->nullable();
            $table->timestamp('last_reviewed_at')->nullable();
            $table->foreignId('last_reviewed_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('v_file_versions', function (Blueprint $table): void {
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_at')->nullable();
        });
        Schema::create('v_file_acknowledgements', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('file_id')->constrained('v_files')->cascadeOnDelete();
            $table->foreignUuid('version_id')->constrained('v_file_versions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['version_id', 'user_id']);
        });

        DB::statement(<<<'SQL'
            UPDATE v_file_versions SET approved_at = file.approved_at, approved_by = file.approved_by, effective_at = COALESCE(file.effective_at, file.approved_at)
            FROM v_files file
            WHERE file.id = v_file_versions.file_id AND file.revision_code = v_file_versions.revision_code AND file.approved_at IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('v_file_acknowledgements');
        Schema::table('v_file_versions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'effective_at']);
        });
        Schema::table('v_files', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('last_reviewed_by');
            $table->dropColumn(['lab_access', 'requires_acknowledgement', 'review_interval_months', 'last_reviewed_at']);
        });
    }
};
