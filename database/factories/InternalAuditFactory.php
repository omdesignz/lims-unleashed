<?php

namespace Database\Factories;

use App\Models\InternalAudit;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InternalAudit>
 */
class InternalAuditFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'title' => 'Auditoria '.fake()->unique()->bothify('??-####'),
            'kind' => 'internal',
            'criteria' => 'ISO/IEC 17025:2017',
            'planned_from' => today()->addMonth()->toDateString(),
            'planned_until' => today()->addMonth()->addDays(2)->toDateString(),
        ];
    }
}
