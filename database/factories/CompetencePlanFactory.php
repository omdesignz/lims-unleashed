<?php

namespace Database\Factories;

use App\Models\CompetencePlan;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/** @extends Factory<CompetencePlan> */
class CompetencePlanFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(), 'user_id' => User::factory(), 'created_by_id' => User::factory(),
            'capability' => fake()->randomElement(array_keys(CompetencePlan::ACTIVITIES)),
            'need' => 'Preparar uma segunda pessoa para esta actividade.', 'due_on' => today()->addMonthNoOverflow(),
        ];
    }

    public function withMemberships(): static
    {
        return $this->afterCreating(function (CompetencePlan $plan): void {
            foreach (array_unique(array_filter([$plan->user_id, $plan->created_by_id, $plan->trainer_id, $plan->assessor_id])) as $id) {
                DB::table('lab_user')->insertOrIgnore(['lab_id' => $plan->lab_id, 'user_id' => $id]);
            }
        });
    }
}
