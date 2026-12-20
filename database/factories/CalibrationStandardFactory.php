<?php

namespace Database\Factories;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalibrationStandard>
 */
class CalibrationStandardFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'code' => fake()->unique()->bothify('PD-####'),
            'name' => 'Conjunto de pesos E2, 1 g a 200 g',
            'discipline' => 'mass',
            'kind' => CalibrationStandard::SET,
            'unit' => 'g',
            'manufacturer' => 'Häfner',
            'serial_number' => fake()->bothify('##??###'),
            'status' => 'active',
        ];
    }

    /** With a certificate in force today. @param array<string, mixed> $certificate */
    public function certified(array $certificate = []): static
    {
        return $this->has(CalibrationStandardCertificate::factory()->state($certificate), 'certificates');
    }

    public function scale(): static
    {
        return $this->state(fn (): array => ['kind' => CalibrationStandard::SCALE, 'name' => 'Termómetro de resistência', 'discipline' => 'temperature', 'unit' => '°C']);
    }
}
