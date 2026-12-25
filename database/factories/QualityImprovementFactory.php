<?php

namespace Database\Factories;

use App\Models\QualityImprovement;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QualityImprovement> */
class QualityImprovementFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(), 'title' => 'Melhorar a entrega de relatórios '.fake()->unique()->numerify('####'),
            'opportunity' => 'Os clientes pedem a confirmação da data de entrega.',
            'benefit' => 'Reduzir o tempo de espera por uma confirmação.',
            'area' => 'customers', 'priority' => 'normal', 'decide_by' => today()->addWeek(),
        ];
    }
}
