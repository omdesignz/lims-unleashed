<?php

namespace Database\Factories;

use App\Models\CalibrationInstrument;
use App\Models\CalibrationJob;
use App\Models\CalibrationProcedure;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalibrationJob>
 */
class CalibrationJobFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'number' => fake()->unique()->numerify('OC-2025-####'),
            'calibration_instrument_id' => fn (array $attributes) => CalibrationInstrument::factory()->create(['lab_id' => $attributes['lab_id']])->id,
            'calibration_procedure_id' => fn (array $attributes) => CalibrationProcedure::factory()->create(['lab_id' => $attributes['lab_id']])->id,
            'status' => CalibrationJob::RECEIVED,
            'received_at' => today()->subDays(3),
            'due_at' => today()->addDays(7),
        ];
    }
}
