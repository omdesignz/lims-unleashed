<?php

namespace Database\Seeders;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use Illuminate\Database\Seeder;

class EnvironmentalDeviationSeeder extends Seeder
{
    public function run(): void
    {
        EnvironmentalCondition::query()->unresolved()->doesntHave('deviation')->each(function (EnvironmentalCondition $reading): void {
            EnvironmentalDeviation::factory()->create(['lab_id' => $reading->lab_id, 'condition_id' => $reading->id]);
        });
    }
}
