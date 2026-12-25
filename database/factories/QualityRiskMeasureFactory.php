<?php

namespace Database\Factories;

use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QualityRiskMeasure> */
class QualityRiskMeasureFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'risk_id' => fn (array $values): int => QualityRisk::factory()->create(['lab_id' => $values['lab_id']])->id,
            'description' => 'Rever a lista de distribuição de documentos.',
            'due_on' => today()->addWeek(),
        ];
    }

    public function forRisk(QualityRisk $risk): static
    {
        return $this->state(['lab_id' => $risk->lab_id, 'risk_id' => $risk->id]);
    }
}
