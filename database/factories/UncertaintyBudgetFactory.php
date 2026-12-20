<?php

namespace Database\Factories;

use App\Models\UncertaintyBudget;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UncertaintyBudget>
 */
class UncertaintyBudgetFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'title' => 'Orçamento '.fake()->unique()->bothify('??-####'),
            'method' => 'ISO '.fake()->numberBetween(1000, 30000),
            'matrix' => 'Água',
            'unit' => 'mg/L',
            'level' => 10,
            'expression' => 'absolute',
        ];
    }
}
