<?php

namespace Database\Factories;

use App\Models\QualityRisk;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityRisk>
 */
class QualityRiskFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'kind' => 'risk',
            'area' => 'equipment',
            'title' => 'Risco '.fake()->unique()->bothify('??-####'),
            'likelihood' => fake()->numberBetween(1, 5),
            'impact' => fake()->numberBetween(1, 5),
        ];
    }
}
