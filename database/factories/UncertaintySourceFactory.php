<?php

namespace Database\Factories;

use App\Models\UncertaintySource;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UncertaintySource>
 */
class UncertaintySourceFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'title' => 'Fonte '.fake()->unique()->bothify('??-####'),
            'source_type' => 'method',
            'is_active' => true,
        ];
    }

    /** A source with the figures the calculation needs. */
    public function quantified(float $value, string $distribution = 'standard', ?float $degreesOfFreedom = null): static
    {
        return $this->state(fn (): array => ['value' => $value, 'distribution' => $distribution, 'degrees_of_freedom' => $degreesOfFreedom]);
    }
}
