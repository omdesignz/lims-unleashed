<?php

namespace Database\Seeders;

use App\Models\EquipmentControl;
use App\Models\VAPLab;
use Illuminate\Database\Seeder;

class EquipmentControlSeeder extends Seeder
{
    public function run(): void
    {
        VAPLab::query()->each(function (VAPLab $lab): void {
            if (! EquipmentControl::query()->where('lab_id', $lab->id)->exists()) {
                EquipmentControl::factory()->create(['lab_id' => $lab->id, 'procedure' => 'Verificar a identificação e o estado de recepção.']);
            }
        });
    }
}
