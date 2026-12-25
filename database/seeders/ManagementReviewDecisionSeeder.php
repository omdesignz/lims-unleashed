<?php

namespace Database\Seeders;

use App\Models\ManagementReviewDecision;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ManagementReviewDecisionSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $lab = VAPLab::factory()->create(['name' => 'Laboratório de demonstração']);
        $owner = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $owner->id]);
        foreach (['view_occurrences', 'edit_occurrences', 'add_occurrences'] as $permission) {
            $owner->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $decision = ManagementReviewDecision::factory()->create(['lab_id' => $lab->id, 'owner_id' => $owner->id]);
        $decision->review->update(['conducted_by_id' => $owner->id, 'approved_by_id' => $owner->id, 'scope' => 'Revisão semestral']);
    }
}
