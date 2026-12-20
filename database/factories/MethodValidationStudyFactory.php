<?php

namespace Database\Factories;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MethodValidationStudy>
 */
class MethodValidationStudyFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'validation_id' => fn (array $values) => MethodValidation::factory()->create(['lab_id' => $values['lab_id']])->id,
            'characteristic' => 'repeatability',
            'readings' => [[10.1, 9.9, 10.0, 10.2, 9.8, 10.0]],
            'limit_max' => 5,
        ];
    }
}
