<?php

namespace Database\Factories;

use App\Models\ResponsibilityMatrixEntry;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ResponsibilityMatrixEntry>
 */
class ResponsibilityMatrixEntryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'process_area' => fake()->randomElement(['Ensaios', 'Qualidade', 'Amostras']),
            'activity' => 'Actividade '.fake()->unique()->bothify('##??'),
            'is_active' => true,
        ];
    }
}
