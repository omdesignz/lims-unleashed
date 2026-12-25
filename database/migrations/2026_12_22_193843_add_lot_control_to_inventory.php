<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('i_order_details', function (Blueprint $table): void {
            $table->unique(['id', 'lab_id'], 'order_line_lab_unique');
        });
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->foreignId('order_detail_id')->nullable()->index();
            $table->foreignId('root_batch_id')->nullable()->index();
            $table->string('release_state', 16)->default('released');
            $table->json('quality_log')->nullable();
            $table->index(['lab_id', 'release_state', 'expiry_date'], 'inventory_lot_monitor');
            $table->index(['inventory_id', 'qty_remaining'], 'inventory_lot_balance');
            $table->foreign(['order_detail_id', 'lab_id'], 'lot_origin_order_line')->references(['id', 'lab_id'])->on('i_order_details')->restrictOnDelete();
            $table->foreign(['root_batch_id', 'lab_id'], 'lot_origin_batch')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE i_inventory_batches ADD CONSTRAINT inventory_lot_state CHECK (release_state IN ('released', 'held', 'withdrawn') AND (release_state <> 'withdrawn' OR qty_remaining = 0))");
        Schema::table('i_transfers', function (Blueprint $table): void {
            $table->foreignId('batch_id')->nullable()->index();
            $table->foreignId('destination_batch_id')->nullable()->unique();
            $table->decimal('received_qty', 18, 4)->nullable();
            $table->foreign(['destination_batch_id', 'lab_id'], 'transfer_destination_batch')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
            $table->foreign(['batch_id', 'lab_id'], 'transfer_source_batch')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE i_transfers ADD CONSTRAINT inventory_transfer_receipt CHECK (
            (received_qty IS NULL OR (received_date IS NOT NULL AND received_qty > 0 AND received_qty <= qty))
            AND (destination_batch_id IS NULL OR (batch_id IS NOT NULL AND destination_batch_id <> batch_id AND received_qty IS NOT NULL))
        )');
        Schema::table('reagent_consumption', function (Blueprint $table): void {
            $table->foreignId('equipment_id')->nullable()->index();
            $table->foreign(['equipment_id', 'lab_id'], 'consumption_equipment_lab')->references(['id', 'lab_id'])->on('i_items')->restrictOnDelete();
        });
        Schema::create('inventory_batch_cases', function (Blueprint $table): void {
            $table->foreignId('lab_id');
            $table->foreignId('batch_id');
            $table->foreignId('non_conformity_id')->index();
            $table->primary(['batch_id', 'non_conformity_id']);
            $table->foreign(['batch_id', 'lab_id'], 'batch_case_lab')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
            $table->foreign(['non_conformity_id', 'lab_id'], 'batch_case_nc_lab')->references(['id', 'lab_id'])->on('v_non_conformities')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('i_inventory_batches')->whereNotNull('order_detail_id')->orWhereNotNull('root_batch_id')
            ->orWhereNotNull('quality_log')->orWhere('release_state', '<>', 'released')->exists()
            || DB::table('inventory_batch_cases')->exists() || DB::table('reagent_consumption')->whereNotNull('equipment_id')->exists()
            || DB::table('i_transfers')->whereNotNull('batch_id')->orWhereNotNull('received_qty')->exists()) {
            throw new RuntimeException('Cannot remove traceability from retained inventory records.');
        }
        Schema::drop('inventory_batch_cases');
        Schema::table('reagent_consumption', function (Blueprint $table): void {
            $table->dropForeign('consumption_equipment_lab');
            $table->dropColumn('equipment_id');
        });
        Schema::table('i_transfers', function (Blueprint $table): void {
            $table->dropForeign('transfer_source_batch');
            $table->dropForeign('transfer_destination_batch');
            $table->dropColumn(['batch_id', 'destination_batch_id', 'received_qty']);
        });
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->dropForeign('lot_origin_order_line');
            $table->dropForeign('lot_origin_batch');
            $table->dropIndex('inventory_lot_balance');
            $table->dropColumn(['order_detail_id', 'root_batch_id', 'release_state', 'quality_log']);
        });
        Schema::table('i_order_details', function (Blueprint $table): void {
            $table->dropUnique('order_line_lab_unique');
        });
    }
};
