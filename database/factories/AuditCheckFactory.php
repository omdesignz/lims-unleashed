<?php

namespace Database\Factories;

use App\Models\AuditCheck;
use App\Models\InternalAudit;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditCheck>
 */
class AuditCheckFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'audit_id' => fn (array $values) => InternalAudit::factory()->create(['lab_id' => $values['lab_id']])->id,
            'position' => fn (array $values) => (int) AuditCheck::withTrashed()->where('audit_id', $values['audit_id'])->max('position') + 1,
            'clause' => '7.8',
            'question' => fake()->sentence(),
        ];
    }
}
