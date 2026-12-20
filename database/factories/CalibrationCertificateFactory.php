<?php

namespace Database\Factories;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationJob;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CalibrationCertificate>
 */
class CalibrationCertificateFactory extends Factory
{
    /**
     * The shell of a certificate; a real one comes from issuing a measured job.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'calibration_job_id' => CalibrationJob::factory(),
            'lab_id' => fn (array $attributes) => CalibrationJob::query()->findOrFail($attributes['calibration_job_id'])->lab_id,
            'number' => fake()->unique()->numerify('CAL-2025-####'),
            'version' => 0,
            'status' => 'issued',
            'payload' => [],
            'content_hash' => fn (array $attributes): string => CalibrationCertificate::hashOf($attributes['payload']),
            'verification_code' => Str::lower(Str::random(32)),
            'issued_at' => now(),
        ];
    }
}
