<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raw_material_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lab_id')->constrained('labs')->restrictOnDelete();
            $table->foreignId('inventory_item_id')->unique();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->jsonb('profile_ids');
            $table->string('material_category', 32)->default('raw_material');
            $table->text('sampling_notes')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['lab_id', 'active']);
            $table->foreign(['inventory_item_id', 'lab_id'], 'raw_material_plan_item_lab')->references(['id', 'lab_id'])->on('i_items')->restrictOnDelete();
        });
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->boolean('control_required')->default(false);
        });
        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->foreignId('inventory_batch_id')->nullable()->index();
            $table->foreign(['inventory_batch_id', 'lab_id'], 'sample_entry_stock_lot')->references(['id', 'lab_id'])->on('i_inventory_batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('sample_entries')->whereNotNull('inventory_batch_id')->exists()
            || DB::table('i_inventory_batches')->where('control_required', true)->exists()) {
            throw new RuntimeException('Cannot remove raw material control from retained stock records.');
        }
        Schema::table('sample_entries', function (Blueprint $table): void {
            $table->dropForeign('sample_entry_stock_lot');
            $table->dropColumn('inventory_batch_id');
        });
        Schema::table('i_inventory_batches', function (Blueprint $table): void {
            $table->dropColumn('control_required');
        });
        Schema::drop('raw_material_plans');
    }
};
