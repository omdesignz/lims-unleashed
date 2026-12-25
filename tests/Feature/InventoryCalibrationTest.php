<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryCalibrationTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $user;

    private InventoryItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 09:00'));
        $this->lab = VAPLab::factory()->create();
        $this->user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->user->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->user->id]);
        $this->actingAs($this->user)->withSession(['active_lab_id' => $this->lab->id]);
        MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração externa']);
        $this->equipment = $this->item('Balança analítica', 'equipment', [
            'last_calibration_date' => '2025-11-20', 'next_calibration_date' => '2026-11-20',
            'metrological_uncertainty_value' => 0.2, 'metrological_uncertainty_unit' => 'mg', 'metrological_traceability_reference' => 'IPAC',
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function item(string $name, string $type, array $attributes = []): InventoryItem
    {
        return InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => $name,
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => "Calibração {$type}", 'inventory_type' => $type])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'cal-un'], ['description' => 'Calibration unit'])->id,
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return ['kind' => 'external', 'outcome' => 'adjusted', 'calibration_date' => '2026-12-09', 'next_calibration_date' => '2027-12-09',
            'performed_by' => 'Laboratório de metrologia', 'certificate_number' => 'CAL-7781', 'tolerance' => '±0,5 mg',
            'measurement_before' => '0,9 mg', 'measurement_after' => '0,1 mg', ...$overrides];
    }

    public function test_a_calibration_moves_the_equipment_dates_and_stays_in_its_history(): void
    {
        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('success');

        $this->equipment->refresh();
        $this->assertSame('2026-12-09', $this->equipment->last_calibration_date->toDateString());
        $this->assertSame('2027-12-09', $this->equipment->next_calibration_date->toDateString());
        $this->assertSame('validated', $this->equipment->metrology_status);
        $this->get(route('vap-inventory.items.show', $this->equipment))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('calibration.can_record', true)->where('calibration.kinds.external', true)
            ->has('calibration.history', 1)
            ->where('calibration.history.0.date', '2026-12-09')
            ->where('calibration.history.0.status', 'approved')
            ->where('calibration.history.0.certificate', 'CAL-7781')
            ->where('calibration.history.0.result', 'Aprovada com ajuste. Executada por Laboratório de metrologia. Erro encontrado: 0,9 mg. Erro depois do ajuste: 0,1 mg.'));
    }

    public function test_equipment_that_failed_is_held_until_it_is_calibrated_again(): void
    {
        $this->equipment->update(['next_calibration_date' => '2027-06-01']);

        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload(['outcome' => 'failed', 'next_calibration_date' => null]))
            ->assertSessionHasNoErrors();

        $this->equipment->refresh();
        $this->assertSame('2026-12-09', $this->equipment->next_calibration_date->toDateString());
        $this->assertSame('hold', $this->equipment->metrology_status);
        $this->assertSame('rejected', MaintenanceTask::query()->where('equipment_id', $this->equipment->id)->value('calibration_status'));
    }

    public function test_a_calibration_needs_a_past_date_and_a_validity(): void
    {
        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload(['calibration_date' => '2026-12-11', 'next_calibration_date' => '', 'performed_by' => '']))
            ->assertSessionHasErrors(['calibration_date', 'next_calibration_date', 'performed_by']);
        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload(['next_calibration_date' => '2026-12-09']))
            ->assertSessionHasErrors('next_calibration_date');

        $this->assertSame('2026-11-20', $this->equipment->refresh()->next_calibration_date->toDateString());
    }

    public function test_only_equipment_of_the_laboratory_can_be_calibrated_by_who_keeps_maintenance(): void
    {
        $this->post(route('vap-inventory.calibration.record', $this->item('Etanol', 'material')), $this->payload())->assertNotFound();
        $this->equipment->newQuery()->whereKey($this->equipment->id)->update(['lab_id' => VAPLab::factory()->create()->id]);
        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload())->assertNotFound();
        $this->equipment->newQuery()->whereKey($this->equipment->id)->update(['lab_id' => $this->lab->id]);
        $this->user->syncRoles([Role::query()->create(['name' => 'Leitor de calibração', 'guard_name' => 'web'])]);
        $this->post(route('vap-inventory.calibration.record', $this->equipment), $this->payload())->assertForbidden();
        $this->assertFalse(MaintenanceTask::query()->where('equipment_id', $this->equipment->id)->exists());
    }

    public function test_a_pending_external_certificate_keeps_old_dates_and_an_adjustment_preserves_a_detected_failure(): void
    {
        $url = route('vap-inventory.calibration.record', $this->equipment);
        $this->post($url, $this->payload(['outcome' => 'pending', 'next_calibration_date' => null]))->assertSessionHasNoErrors();
        $this->assertSame('2025-11-20', $this->equipment->refresh()->last_calibration_date->toDateString());
        $this->assertSame('2026-11-20', $this->equipment->next_calibration_date->toDateString());
        $control = $this->equipment->equipmentControl;
        $this->assertSame('pending', $control->calibration_disposition);
        $this->assertSame($this->equipment->maintenance_tasks()->sole()->id, $control->pendingCalibrationTask());
        $this->assertFalse($this->equipment->is_metrologically_ready);
        $this->post($url, $this->payload(['as_found_failed' => true, 'affected_from' => '2026-12-10']))->assertSessionHasErrors('affected_from');
        $this->post($url, $this->payload(['as_found_failed' => true, 'affected_from' => '2026-11-01']))->assertSessionHasNoErrors();
        $this->assertSame('approved', $control->refresh()->calibration_disposition);
        $this->assertSame('verification', $control->state);
        $this->assertSame('2026-11-01', $control->latestCalibration()['impact']['from']);
        $this->assertTrue($control->impact_required);
        $this->assertFalse($this->equipment->fresh()->is_metrologically_ready);
    }
}
