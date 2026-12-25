<?php

namespace Database\Factories;

use App\Models\ProficiencyTest;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProficiencyTest> */
class ProficiencyTestFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        $reference = 'EAP-'.fake()->unique()->numerify('######');

        return [
            'lab_id' => VAPLab::factory(), 'name' => 'Ronda '.$reference, 'round_reference' => $reference,
            'scheme_type' => 'proficiency', 'role' => 'participant', 'scoring_method' => 'z', 'provider_name' => 'Provedor de ensaios',
            'date' => today()->subMonth(), 'status' => 'planned', 'outcome' => 'pending', 'results' => [],
        ];
    }

    /** @param array<string, float|null> $scores z-scores of this laboratory by parameter name */
    public function scored(array $scores, string $status = 'completed'): static
    {
        $outcomes = array_map(fn (?float $score): string => $score === null ? 'pending' : ProficiencyTest::scoreOutcome($score), $scores);

        return $this->state([
            'status' => $status,
            'outcome' => collect(['unsatisfactory', 'questionable', 'satisfactory'])->first(fn (string $outcome): bool => in_array($outcome, $outcomes, true), 'pending'),
            'participants' => [['code' => 'NOSSO', 'name' => 'Laboratório', 'own' => true]],
            'parameters' => array_map(fn (string $name): array => ['code' => $name, 'name' => $name, 'unit' => 'mg/L', 'assigned_value' => 10, 'standard_deviation' => 1], array_keys($scores)),
            'participant_results' => [['code' => 'NOSSO', 'name' => 'Laboratório', 'results' => array_map(fn (string $name, ?float $score): array => [
                'parameter_code' => $name, 'parameter' => $name, 'value' => $score === null ? null : 10 + $score, 'z_score' => $score, 'outcome' => $outcomes[$name],
            ], array_keys($scores), $scores)]],
        ]);
    }
}
