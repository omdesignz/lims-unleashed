<?php

namespace Database\Factories;

use App\Models\MethodValidation;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MethodValidation>
 */
class MethodValidationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'title' => 'Estudo '.fake()->unique()->bothify('??-####'),
            'kind' => 'verification',
            'method' => 'ISO '.fake()->numberBetween(1000, 30000),
            'matrix' => 'Água',
            'unit' => 'mg/L',
        ];
    }
}
