<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\QualityRisk;
use App\Models\QualityRiskMeasure;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QualityRiskMeasureSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }
        $lab = VAPLab::factory()->create(['name' => 'Laboratório de demonstração']);
        $owner = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $owner->id]);
        $owner->givePermissionTo(Permission::findOrCreate(QualityRisk::MANAGE, 'web'));
        $risk = QualityRisk::factory()->create([
            'lab_id' => $lab->id, 'area' => 'management', 'title' => 'Utilização de versões desactualizadas',
            'likelihood' => 4, 'impact' => 4, 'target_likelihood' => 1, 'target_impact' => 4,
            'owner_id' => $owner->id, 'treatment' => 'mitigate', 'plan' => 'Rever as cópias em uso e a sua distribuição.',
            'criterion' => 'Apenas a última versão aprovada está em circulação.', 'due_at' => today()->addWeek(), 'verify_on' => today()->addWeeks(2),
        ]);
        $risk->ratings()->create([...$risk->only(['likelihood', 'impact']), 'note' => 'Avaliação inicial', 'rated_by_id' => $owner->id, 'rated_at' => now()]);
        QualityRiskMeasure::factory()->forRisk($risk)->create(['owner_id' => $owner->id]);
    }
}
