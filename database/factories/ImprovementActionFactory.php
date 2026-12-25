<?php

namespace Database\Factories;

use App\Models\ImprovementAction;
use App\Models\QualityImprovement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ImprovementAction> */
class ImprovementActionFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'improvement_id' => QualityImprovement::factory(),
            'lab_id' => fn (array $values): int => QualityImprovement::findOrFail($values['improvement_id'])->lab_id,
            'cycle' => 1, 'description' => 'Testar as confirmações de entrega com a recepção.', 'due_on' => today()->addWeek(),
        ];
    }

    public function forImprovement(QualityImprovement $item): static
    {
        return $this->state(['lab_id' => $item->lab_id, 'improvement_id' => $item->id, 'cycle' => $item->cycle]);
    }
}
