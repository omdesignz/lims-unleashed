<?php

namespace Database\Factories;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\ReferenceMaterialCertificate;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ReferenceMaterialCertificate> */
class ReferenceMaterialCertificateFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'batch_id' => fn (array $attributes): int => $this->receipt($attributes['lab_id'])->id,
            'created_by_id' => User::factory(), 'version' => 1, 'decision' => 'pending',
            'kind' => 'certified', 'number' => 'MR-'.fake()->uuid(), 'producer' => fake()->company(),
            'producer_lot' => fn (array $attributes): string => InventoryBatch::findOrFail($attributes['batch_id'])->batch_number,
            'matrix' => 'Vidro', 'issued_on' => today()->subMonth(), 'expires_on' => today()->addYear(),
            'storage' => 'Armário B', 'intended_use' => 'Controlo interno',
            'traceability' => 'Declaração do produtor no anexo A', 'evidence_reference' => 'Arquivo MR-'.fake()->numerify('####'),
            'properties' => [['name' => 'Comprimento', 'value' => '5.10', 'unit' => 'mm', 'uncertainty' => '0.01', 'coverage' => 'k = 2']],
            'files' => [], 'chain_snapshot' => [],
        ];
    }

    private function receipt(int $lab): InventoryBatch
    {
        $item = InventoryItem::create([
            'lab_id' => $lab, 'name' => 'Material de referência', 'consumption_mode' => 'reference',
            'category_id' => ItemCategory::create(['name' => 'Materiais '.fake()->uuid(), 'inventory_type' => 'material'])->id,
            'unit_id' => InventoryUnit::create(['code' => fake()->bothify('UN-####??'), 'description' => 'Unidades'])->id,
        ]);
        $stock = Inventory::create([
            'lab_id' => $lab, 'item_id' => $item->id, 'status' => 'AVAILABLE',
            'warehouse_id' => InventoryItemWarehouse::create(['lab_id' => $lab, 'name' => 'Central '.fake()->uuid()])->id,
            'qty_available' => 4, 'min_stock_level' => 0, 'reorder_point' => 0,
        ]);

        return InventoryBatch::create([
            'inventory_id' => $stock->id, 'batch_number' => fake()->bothify('MR-####??'), 'received_date' => today(),
            'qty_remaining' => 4, 'qty_received' => 4, 'is_reference_material' => true, 'release_state' => 'held',
        ]);
    }

    public function configure(): static
    {
        return $this->afterCreating(function (ReferenceMaterialCertificate $certificate): void {
            $certificate->batch->update(['material_certificate_id' => $certificate->id]);
        });
    }
}
