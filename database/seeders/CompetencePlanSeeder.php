<?php

namespace Database\Seeders;

use App\Models\CompetencePlan;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\LaboratoryWorkflowOwnership;
use Illuminate\Database\Seeder;

class CompetencePlanSeeder extends Seeder
{
    public function run(LaboratoryWorkflowOwnership $ownership): void
    {
        VAPLab::query()->each(function (VAPLab $lab) use ($ownership): void {
            $people = $ownership->eligibleUsers($lab->id)->with('roles', 'permissions')->orderBy('id')->get();
            $manager = $people->first(fn (User $user): bool => $user->can('view_users') && $user->can('edit_users'));
            $trainee = $people->first(fn (User $user): bool => ! $user->is($manager));
            if ($manager && $trainee) {
                CompetencePlan::query()->firstOrCreate([
                    'lab_id' => $lab->id, 'user_id' => $trainee->id, 'capability' => 'Conferência de registos',
                ], ['created_by_id' => $manager->id, 'need' => 'Assegurar a substituição na conferência de registos.', 'due_on' => today()->addMonthNoOverflow()]);
            }
        });
    }
}
