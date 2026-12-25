<?php

namespace Database\Seeders;

use App\Models\ImprovementAction;
use App\Models\QualityImprovement;
use Illuminate\Database\Seeder;

class ImprovementActionSeeder extends Seeder
{
    public function run(?QualityImprovement $item = null): void
    {
        if (app()->environment('local', 'testing') && $item?->exists && $item->status === 'implementing') {
            ImprovementAction::factory()->forImprovement($item)->create(['owner_id' => $item->owner_id]);
        }
    }
}
