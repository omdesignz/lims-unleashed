<?php

namespace Database\Factories;

use App\Models\ProficiencyPlan;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProficiencyPlan> */
class ProficiencyPlanFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(), 'parameter' => 'Parâmetro '.fake()->unique()->numerify('######'),
            'matrix' => 'Água', 'method' => null, 'unit' => 'mg/L', 'interval_months' => 12,
            'rationale' => 'Parâmetro do âmbito acreditado.', 'active' => true,
        ];
    }

    public function paused(): static
    {
        return $this->state(['active' => false]);
    }
}
