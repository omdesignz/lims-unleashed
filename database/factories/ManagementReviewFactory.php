<?php

namespace Database\Factories;

use App\Models\ManagementReview;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ManagementReview> */
class ManagementReviewFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'reference' => fake()->unique()->bothify('MR-TEST-########'),
            'review_date' => today(),
            'scope' => 'Revisão semestral',
            'status' => 'planned',
        ];
    }
}
