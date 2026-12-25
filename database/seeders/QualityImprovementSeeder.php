<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\QualityImprovement;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QualityImprovementSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $lab = VAPLab::factory()->create(['name' => 'Laboratório de demonstração de melhorias']);
        $team = User::factory()->count(2)->create(['is_active' => true, 'email_verified_at' => now()]);
        foreach ($team as $member) {
            DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $member->id]);
            $member->givePermissionTo(Permission::findOrCreate(QualityImprovement::MANAGE, 'web'));
        }
        $item = QualityImprovement::factory()->create([
            'lab_id' => $lab->id, 'created_by_id' => $team[0]->id, 'owner_id' => $team[0]->id, 'reviewer_id' => $team[1]->id,
            'status' => 'implementing', 'cycle' => 1, 'method' => 'Comparar os tempos de confirmação durante duas semanas.',
            'indicator' => 'Tempo médio de confirmação', 'unit' => 'horas', 'direction' => 'at_most', 'baseline' => 48, 'target' => 24,
            'verify_on' => today()->addWeeks(3),
        ]);
        $this->callWith(ImprovementActionSeeder::class, ['item' => $item]);
    }
}
