<?php

namespace Database\Factories;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalibrationStandardCertificate>
 */
class CalibrationStandardCertificateFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'calibration_standard_id' => CalibrationStandard::factory(),
            'number' => fake()->unique()->bothify('M-#####/26'),
            'issuer' => 'Laboratório de Metrologia de Referência',
            'accreditation' => 'ILAC MRA M0012',
            'calibrated_at' => today()->subMonths(6),
            'due_at' => today()->addMonths(18),
            'coverage_factor' => 2,
            'values' => [
                ['nominal' => 10, 'value' => 10.000012, 'uncertainty' => 0.00002],
                ['nominal' => 20, 'value' => 20.000021, 'uncertainty' => 0.000025],
                ['nominal' => 20, 'mark' => '*', 'value' => 19.999985, 'uncertainty' => 0.000025],
                ['nominal' => 50, 'value' => 50.00003, 'uncertainty' => 0.00003],
                ['nominal' => 100, 'value' => 100.00006, 'uncertainty' => 0.00005],
                ['nominal' => 200, 'value' => 199.9999, 'uncertainty' => 0.0001],
            ],
        ];
    }
}
