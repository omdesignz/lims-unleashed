<?php

namespace Database\Factories;

use App\Models\ManagementReview;
use App\Models\ManagementReviewDecision;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ManagementReviewDecision> */
class ManagementReviewDecisionFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(),
            'review_id' => fn (array $values): int => ManagementReview::factory()->create([
                'lab_id' => $values['lab_id'], 'status' => 'in_progress',
            ])->id,
            'category' => 'system', 'decision' => 'Actualizar o plano de auditorias.',
            'criterion' => 'Todas as áreas têm uma data acordada.',
            'due_on' => today()->addWeek(), 'verify_on' => today()->addWeeks(2),
        ];
    }

    public function forReview(ManagementReview $review): static
    {
        return $this->state(['lab_id' => $review->lab_id, 'review_id' => $review->id]);
    }

    public function active(): static
    {
        return $this->state(['status' => 'open', 'activated_at' => now()]);
    }
}
