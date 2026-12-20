<?php

namespace Database\Factories;

use App\Models\CalibrationInstrument;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalibrationInstrument>
 */
class CalibrationInstrumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'code' => fake()->unique()->bothify('INS-####'),
            'name' => 'Balança analítica',
            'discipline' => 'mass',
            'manufacturer' => 'Mettler Toledo',
            'model' => 'XPR204',
            'serial_number' => fake()->bothify('B########'),
            'unit' => 'g',
            'range_min' => 0,
            'range_max' => 200,
            'resolution' => 0.0001,
            'tolerance' => ['absolute' => 0.002, 'percent_reading' => null, 'percent_span' => null],
            'interval_months' => 12,
            'status' => 'active',
        ];
    }
}
