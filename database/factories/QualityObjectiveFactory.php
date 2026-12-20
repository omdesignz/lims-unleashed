<?php

namespace Database\Factories;

use App\Models\QualityObjective;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityObjective>
 */
class QualityObjectiveFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'title' => 'Objectivo '.fake()->unique()->bothify('??-####'),
            'source' => QualityObjective::MANUAL,
            'unit' => '%',
            'direction' => 'at_least',
            'target' => 95,
            'frequency' => 'monthly',
            'starts_on' => today()->startOfYear()->toDateString(),
        ];
    }
}
