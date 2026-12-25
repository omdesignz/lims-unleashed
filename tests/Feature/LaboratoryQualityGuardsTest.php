<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\PersonnelQualification;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\EquipmentMetrologyGate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class LaboratoryQualityGuardsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_qualification_remains_valid_through_its_last_authorized_day(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(18));
        $lab = VAPLab::factory()->create();
        $user = User::factory()->create();
        $qualification = PersonnelQualification::create(['lab_id' => $lab->id, 'user_id' => $user->id,
            'capability' => 'approve_results', 'authorized_until' => today(), 'is_active' => true]);
        $this->assertTrue($user->hasActiveQualificationFor('approve_results', null, $lab->id));
        $this->assertNotSame('expired', $qualification->monitoringStatus());
        $this->travel(1)->days();
        $this->assertFalse($user->hasActiveQualificationFor('approve_results', null, $lab->id));
        $this->assertSame('expired', $qualification->monitoringStatus());
    }

    public function test_missing_or_deleted_authorization_never_grants_competence(): void
    {
        $lab = VAPLab::factory()->create();
        $user = User::factory()->create();
        $this->assertFalse($user->hasActiveQualificationFor('approve_results', null, $lab->id));
        $qualification = PersonnelQualification::create(['lab_id' => $lab->id, 'user_id' => $user->id, 'capability' => 'approve_results', 'is_active' => true]);
        $this->assertTrue($user->hasActiveQualificationFor('approve_results', null, $lab->id));
        $qualification->update(['is_active' => false]);
        $this->assertFalse($user->hasActiveQualificationFor('approve_results', null, $lab->id));
        $qualification->delete();
        $this->assertFalse($user->hasActiveQualificationFor('approve_results', null, $lab->id));
    }

    public function test_material_cannot_be_used_as_an_analytical_instrument(): void
    {
        $lab = VAPLab::factory()->create();
        $category = ItemCategory::create(['name' => 'Material QA', 'inventory_type' => 'material']);
        $item = new InventoryItem(['lab_id' => $lab->id, 'name' => 'Material', 'category_id' => $category->id, 'code' => fake()->uuid()]);
        $item->saveQuietly();
        $this->expectException(ValidationException::class);
        app(EquipmentMetrologyGate::class)->ensureResultsReady([['equipment_id' => $item->id]], $lab->id);
    }

    public function test_owned_equipment_without_metrology_requirements_remains_usable(): void
    {
        $lab = VAPLab::factory()->create();
        $category = ItemCategory::create(['name' => 'Equipment QA', 'inventory_type' => 'equipment']);
        $item = new InventoryItem(['lab_id' => $lab->id, 'name' => 'Instrument', 'category_id' => $category->id, 'code' => fake()->uuid()]);
        $item->saveQuietly();
        app(EquipmentMetrologyGate::class)->ensureResultsReady([['equipment_id' => $item->id]], $lab->id);
        $this->assertTrue($item->is_metrologically_ready);
    }

    public function test_result_equipment_options_list_only_the_active_laboratory_with_metrological_state(): void
    {
        $lab = VAPLab::factory()->create();
        $analyst = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $analyst->givePermissionTo(Permission::findOrCreate('insert_results', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $analyst->id]);
        $equipment = ItemCategory::create(['name' => 'Equipment QA', 'inventory_type' => 'equipment']);
        $material = ItemCategory::create(['name' => 'Material QA', 'inventory_type' => 'material']);
        $make = function (array $attributes) {
            $item = new InventoryItem(['code' => fake()->uuid(), ...$attributes]);
            $item->saveQuietly();

            return $item;
        };
        $ready = $make(['lab_id' => $lab->id, 'name' => 'Balance QA ready', 'category_id' => $equipment->id]);
        $expired = $make(['lab_id' => $lab->id, 'name' => 'Balance QA expired', 'category_id' => $equipment->id,
            'next_calibration_date' => today()->subDay(), 'metrological_uncertainty_value' => 0.1,
            'metrological_uncertainty_unit' => 'mg', 'metrological_traceability_reference' => 'CERT-1']);
        $make(['lab_id' => $lab->id, 'name' => 'Balance QA material', 'category_id' => $material->id]);
        $make(['lab_id' => VAPLab::factory()->create()->id, 'name' => 'Balance QA foreign', 'category_id' => $equipment->id]);

        $options = $this->actingAs($analyst)->withSession(['active_lab_id' => $lab->id])
            ->getJson(route('results.equipment-options', ['q' => 'Balance QA']))->assertOk()->json();

        $this->assertSame(['Balance QA expired', 'Balance QA ready'], array_column($options, 'name'));
        $this->assertSame([false, true], array_column($options, 'ready'));
        $this->assertSame('hold', $options[0]['metrology_status']);
        $this->assertSame('Calibração vencida', $options[0]['metrology_label']);
        $this->assertSame(today()->subDay()->toDateString(), $options[0]['next_calibration_date']);

        $this->actingAs(User::factory()->create(['is_active' => true, 'email_verified_at' => now()]))
            ->getJson(route('results.equipment-options'))->assertForbidden();

        $gate = app(EquipmentMetrologyGate::class);
        $evidence = $gate->evidence($ready->id, $lab->id);
        $this->assertSame(['equipment_id', 'name', 'code', 'metrology_status', 'calibrated_on', 'next_calibration_date', 'recorded_at'], array_keys($evidence));
        $this->assertSame('not_required', $evidence['metrology_status']);
        $this->assertSame($evidence, $gate->evidence($ready->id, $lab->id, $evidence), 'Later stages keep the first record.');
        $this->assertSame(['equipment_id' => null], $gate->evidence(null, $lab->id));
        $this->assertSame(['equipment_id' => $expired->id], $gate->evidence($expired->id, VAPLab::factory()->create()->id));
    }
}
