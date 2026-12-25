<?php

namespace Database\Seeders;

use App\Models\EnvironmentalPlan;
use App\Models\VAPLab;
use Illuminate\Database\Seeder;

class EnvironmentalPlanSeeder extends Seeder
{
    public function run(): void
    {
        VAPLab::query()->each(function (VAPLab $lab): void {
            if (! EnvironmentalPlan::query()->where('lab_id', $lab->id)->exists()) {
                EnvironmentalPlan::factory()->create(['lab_id' => $lab->id, 'active' => false, 'instructions' => 'Exemplo para revisão pelo laboratório.']);
            }
        });
    }
}
