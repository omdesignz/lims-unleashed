<?php

namespace Database\Factories;

use App\Models\QualityObjective;
use App\Models\QualityObjectiveMeasurement;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityObjectiveMeasurement>
 */
class QualityObjectiveMeasurementFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'objective_id' => fn (array $values) => QualityObjective::factory()->create(['lab_id' => $values['lab_id']])->id,
            'period_start' => today()->startOfMonth()->toDateString(),
            'value' => fake()->randomFloat(1, 80, 100),
        ];
    }
}
