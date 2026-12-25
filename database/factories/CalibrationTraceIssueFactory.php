<?php

namespace Database\Factories;

use App\Models\CalibrationStandard;
use App\Models\CalibrationTraceIssue;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CalibrationTraceIssue> */
class CalibrationTraceIssueFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'reference_id' => fn (array $attributes): int => CalibrationStandard::factory()
                ->certified()->create(['lab_id' => $attributes['lab_id']])->certificates()->sole()->id,
            'reason' => 'O laboratório emissor solicitou a revisão do certificado.',
            'state' => 'open', 'due_on' => today()->addWeek(), 'affected' => [],
        ];
    }
}
