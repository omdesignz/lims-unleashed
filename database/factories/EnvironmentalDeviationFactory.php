<?php

namespace Database\Factories;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnvironmentalDeviation> */
class EnvironmentalDeviationFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'condition_id' => fn (array $fields): int => EnvironmentalCondition::query()->create([
                'lab_id' => $fields['lab_id'], 'area' => 'Sala '.fake()->numerify('####'),
                'recorded_at' => now()->subHours(2), 'humidity_percent' => 55, 'humidity_max_percent' => 50, 'status' => 'critical',
            ])->id,
            'state' => 'open', 'events' => [],
        ];
    }
}
