<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\VAPLab;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\IsolatedPostgresTestCase;

class ReagentPreparationMigrationTest extends IsolatedPostgresTestCase
{
    public function test_an_upgrade_keeps_legacy_batches_and_refuses_to_remove_retained_evidence(): void
    {
        $migration = require database_path('migrations/2026_12_22_215146_add_reagent_lifecycle_to_inventory.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('i_inventory_batches', 'preparation'));
        $this->assertFalse(Schema::hasColumn('calibration_trace_uses', 'batch_id'));
        $this->assertFalse(Schema::hasColumn('reagent_consumption', 'sample_entry_id'));
        $lab = VAPLab::factory()->create();
        $category = ItemCategory::create(['name' => 'Reagentes de verificação', 'inventory_type' => 'material']);
        $unit = InventoryUnit::create(['code' => 'un-t', 'description' => 'Unidades']);
        $item = InventoryItem::create(['lab_id' => $lab->id, 'name' => 'Reagente', 'category_id' => $category->id, 'unit_id' => $unit->id]);
        $warehouse = InventoryItemWarehouse::create(['lab_id' => $lab->id, 'name' => 'Central']);
        $stock = Inventory::create(['lab_id' => $lab->id, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id,
            'qty_available' => '4.0001', 'status' => 'AVAILABLE', 'min_stock_level' => 0, 'reorder_point' => 0]);
        $lot = InventoryBatch::create(['inventory_id' => $stock->id, 'batch_number' => 'Existente', 'qty_received' => '4.0001',
            'qty_remaining' => '4.0001', 'received_date' => today()->subMonth(), 'expiry_date' => today()->addMonth()]);
        $before = (array) DB::table('i_inventory_batches')->where('id', $lot->id)->sole();
        $migration->up();
        $this->assertSame($before, array_intersect_key($lot->fresh()->getRawOriginal(), $before));
        $this->assertNull($lot->fresh()->preparation);
        $this->assertTrue(Schema::hasColumns('reagent_consumption', ['preparation_batch_id', 'sample_entry_id', 'expiry_at_use', 'batch_event_count']));
        $this->assertTrue(Schema::hasColumn('calibration_trace_uses', 'batch_id'));
        $lot->refresh()->update(['opened_on' => today(), 'sealed_expiry_date' => today()->addMonth()]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove retained reagent records.');
        $migration->down();
    }
}
