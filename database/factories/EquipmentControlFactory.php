<?php

namespace Database\Factories;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EquipmentControl> */
class EquipmentControlFactory extends Factory
{
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'inventory_item_id' => fn (array $data): int => InventoryItem::query()->create([
                'lab_id' => $data['lab_id'], 'name' => fake()->unique()->bothify('Equipamento EQ-####-??'),
                'category_id' => ItemCategory::query()->firstOrCreate(['inventory_type' => 'equipment', 'name' => 'Instrumentos de medição'])->id,
            ])->id,
            'state' => 'commissioning', 'interval_days' => 90,
        ];
    }

    public function inService(): static
    {
        return $this->state(['state' => 'available', 'verified_on' => today()->subDays(10), 'verification_due_on' => today()->addDays(80)]);
    }
}
