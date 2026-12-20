<?php

namespace Database\Factories;

use App\Models\CalibrationProcedure;
use App\Models\VAPLab;
use App\Support\CalibrationTemplates;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalibrationProcedure>
 */
class CalibrationProcedureFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            ...CalibrationTemplates::all()['balance'],
            'lab_id' => VAPLab::factory(),
            'code' => fake()->unique()->bothify('PC-####'),
            'revision' => 1,
            'status' => 'active',
            'approved_at' => now(),
        ];
    }

    public function template(string $key): static
    {
        return $this->state(fn (): array => CalibrationTemplates::all()[$key]);
    }

    /** @param array<string, mixed> $changes */
    public function configured(array $changes): static
    {
        return $this->state(fn (array $attributes): array => ['configuration' => [...$attributes['configuration'], ...$changes]]);
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['status' => 'draft', 'approved_at' => null]);
    }
}
