<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->uuid('preparation_request_id')->nullable();
            $table->foreignId('prepared_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->jsonb('preparation')->nullable();
            $table->date('opened_on')->nullable();
            $table->date('sealed_expiry_date')->nullable();
            $table->unique(['lab_id', 'preparation_request_id'], 'reagent_preparation_once');
        });
        DB::statement('ALTER TABLE i_inventory_batches ADD CONSTRAINT reagent_preparation_origin CHECK (
            num_nonnulls(preparation_request_id, prepared_by_id, preparation) = 0 OR
            (num_nonnulls(preparation_request_id, prepared_by_id, preparation) = 3 AND root_batch_id IS NULL
                AND order_detail_id IS NULL AND received_date IS NOT NULL AND expiry_date IS NOT NULL AND expiry_date >= received_date)
        )');
        DB::statement('ALTER TABLE i_inventory_batches ADD CONSTRAINT reagent_opening_period CHECK (
            (opened_on IS NULL AND sealed_expiry_date IS NULL) OR
            (opened_on IS NOT NULL AND expiry_date IS NOT NULL AND expiry_date >= opened_on
                AND (sealed_expiry_date IS NULL OR sealed_expiry_date >= expiry_date))
        )');

        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->unique(['id', 'lab_id'], 'reagent_quality_entry_lab');
        });
        Schema::table('reagent_consumption', function (Blueprint $table): void {
            $table->date('expiry_at_use')->nullable();
            $table->unsignedInteger('batch_event_count')->nullable();
            $table->foreignId('preparation_batch_id')->nullable()->index();
            $table->foreignId('sample_entry_id')->nullable()->index();
            $table->foreign(['preparation_batch_id', 'lab_id'], 'consumption_preparation_lab')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
            $table->foreign(['sample_entry_id', 'lab_id'], 'consumption_control_lab')->references(['id', 'lab_id'])->on('sample_entries')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE reagent_consumption ADD CONSTRAINT reagent_usage_target CHECK (
            (num_nonnulls(preparation_batch_id, sample_entry_id, expiry_at_use, batch_event_count) = 0) OR
            (num_nonnulls(preparation_batch_id, sample_entry_id) = 1 AND batch_id IS NOT NULL
                AND batch_event_count IS NOT NULL AND batch_event_count >= 0
                AND (sample_entry_id IS NULL OR expiry_at_use IS NOT NULL)
                AND (preparation_batch_id IS NULL OR batch_id <> preparation_batch_id))
        )');

        Schema::table('calibration_trace_uses', function (Blueprint $table): void {
            $table->foreignId('batch_id')->nullable();
            $table->unique(['batch_id', 'reference_id'], 'trace_reagent_reference');
            $table->foreign(['batch_id', 'lab_id'], 'trace_reagent_lab')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE calibration_trace_uses DROP CONSTRAINT calibration_trace_uses_check,
            ADD CONSTRAINT calibration_trace_uses_check CHECK (num_nonnulls(issued_id, task_id, sample_entry_id, batch_id) = 1)');
    }

    public function down(): void
    {
        if (DB::table('i_inventory_batches')->whereNotNull('preparation')->orWhereNotNull('opened_on')->exists()
            || DB::table('reagent_consumption')->whereNotNull('sample_entry_id')->orWhereNotNull('preparation_batch_id')->exists()
            || DB::table('calibration_trace_uses')->whereNotNull('batch_id')->exists()) {
            throw new RuntimeException('Cannot remove retained reagent records.');
        }
        DB::statement('ALTER TABLE calibration_trace_uses DROP CONSTRAINT calibration_trace_uses_check,
            ADD CONSTRAINT calibration_trace_uses_check CHECK (num_nonnulls(issued_id, task_id, sample_entry_id) = 1)');
        Schema::table('calibration_trace_uses', function (Blueprint $table): void {
            $table->dropForeign('trace_reagent_lab');
            $table->dropColumn('batch_id');
        });
        Schema::table('reagent_consumption', function (Blueprint $table): void {
            $table->dropForeign('consumption_preparation_lab');
            $table->dropForeign('consumption_control_lab');
            $table->dropColumn(['preparation_batch_id', 'sample_entry_id', 'expiry_at_use', 'batch_event_count']);
        });
        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->dropUnique('reagent_quality_entry_lab');
        });
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('prepared_by_id');
            $table->dropColumn(['preparation_request_id', 'preparation', 'opened_on', 'sealed_expiry_date']);
        });
    }
};
