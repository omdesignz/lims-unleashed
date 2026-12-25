<?php

namespace Database\Factories;

use App\Models\EnvironmentalPlan;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnvironmentalPlan> */
class EnvironmentalPlanFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(), 'area' => 'Sala '.fake()->unique()->numerify('######'),
            'location' => 'Ponto 1', 'interval_minutes' => 480, 'version' => 1, 'active' => true,
            'limits' => ['temperature_min_c' => '16.00', 'temperature_max_c' => '26.00'],
            'effective_at' => now()->subDay(),
        ];
    }
}
