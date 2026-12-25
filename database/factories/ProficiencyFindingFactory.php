<?php

namespace Database\Factories;

use App\Models\ProficiencyFinding;
use App\Models\ProficiencyTest;
use App\Models\VAPLab;
use App\Support\ProficiencyPerformance;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProficiencyFinding> */
class ProficiencyFindingFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'lab_id' => VAPLab::factory(), 'name' => 'Ferro',
            'name_key' => fn (array $fields): string => ProficiencyPerformance::nameKey($fields['name']),
            'proficiency_test_id' => fn (array $fields): int => ProficiencyTest::factory()->scored([$fields['name'] => 2.4])->create(['lab_id' => $fields['lab_id']])->id,
            'state' => 'open', 'events' => [],
        ];
    }
}
