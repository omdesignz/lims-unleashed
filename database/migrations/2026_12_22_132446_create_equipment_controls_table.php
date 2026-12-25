<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_controls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('inventory_item_id')->unique()->constrained('i_items')->restrictOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('state', 24)->default('commissioning');
            $table->boolean('critical')->default(false);
            $table->boolean('calibration_required')->default(false);
            $table->string('calibration_disposition', 20)->nullable();
            $table->foreignId('certificate_id')->nullable()->constrained('calibration_certificates')->restrictOnDelete();
            $table->foreignId('active_task_id')->nullable()->constrained('maintenance_tasks')->restrictOnDelete();
            $table->text('procedure')->nullable();
            $table->unsignedSmallInteger('interval_days')->nullable();
            $table->date('verification_due_on')->nullable();
            $table->date('verified_on')->nullable();
            $table->foreignId('verified_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('check_after')->nullable();
            $table->boolean('impact_required')->default(false);
            $table->jsonb('events')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['lab_id', 'state']);
            $table->index(['lab_id', 'verification_due_on']);
            $table->index('active_task_id');
            $table->index('certificate_id');
        });

        Schema::create('equipment_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('control_id')->constrained('equipment_controls')->restrictOnDelete();
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('qc_sample_entry_id')->nullable()->constrained('sample_entries')->restrictOnDelete();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->jsonb('result_ids')->nullable();
            $table->foreignId('resolved_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->text('conclusion')->nullable();
            $table->timestamps();
            $table->index(['lab_id', 'source_type', 'source_id']);
            $table->index(['control_id', 'resolved_at']);
            $table->index(['lab_id', 'qc_sample_entry_id']);
        });
        DB::statement('create unique index equipment_one_pending_link on equipment_links (control_id, source_type, source_id) where resolved_at is null');

        Schema::table('maintenance_tasks', function (Blueprint $table): void {
            $table->foreignId('previous_task_id')->nullable()->constrained('maintenance_tasks')->restrictOnDelete();
        });
        DB::statement('create unique index maintenance_one_successor on maintenance_tasks (previous_task_id) where deleted_at is null');
    }

    public function down(): void
    {
        Schema::table('maintenance_tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('previous_task_id');
        });
        Schema::dropIfExists('equipment_links');
        Schema::dropIfExists('equipment_controls');
    }
};
