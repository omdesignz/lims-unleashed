<?php

namespace Tests\Feature;

use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Support\EquipmentMetrologyGate;
use App\Support\EquipmentStatus;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class EquipmentWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    private InventoryItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 09:00'));
        $this->lab = VAPLab::factory()->create();
        $this->actor = $this->person();
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
        $this->item = InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Balança analítica', 'code' => 'BA-10',
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => 'Instrumentos', 'inventory_type' => 'equipment'])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'eq-un'], ['description' => 'Unidade'])->id,
        ]);
    }

    private function person(bool $admin = true): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);

        return $user;
    }

    private function control(): EquipmentControl
    {
        return $this->item->equipmentControl()->firstOrFail();
    }

    private function revision(): string
    {
        $item = $this->item->fresh();

        return EquipmentStatus::revision($item, $item->equipmentControl);
    }

    /** @param array<string,mixed> $values */
    private function work(string $op, array $values = []): TestResponse
    {
        return $this->from(route('vap-inventory.items.show', $this->item))->post(route('vap-inventory.equipment.work', $this->item), [
            'operation' => $op, 'revision' => $this->revision(), 'context_lab_id' => $this->lab->id, 'reason' => 'Evidência confirmada.', ...$values,
        ]);
    }

    /** @return array<string,mixed> */
    private function plan(bool $critical = false): array
    {
        return ['owner_id' => $this->actor->id, 'critical' => $critical, 'calibration_required' => false, 'procedure' => 'IT-08 · Conferir com padrão.', 'interval_days' => 30];
    }

    /** @return array<string,mixed> */
    private function reading(string $measured = '0,30'): array
    {
        return [
            'verified_on' => today()->toDateString(), 'verification_due_on' => today()->addDays(30)->toDateString(), 'reference' => 'Padrão 125',
            'checks' => [
                ['kind' => 'observation', 'label' => 'Sem danos', 'observation' => 'Invólucro intacto', 'outcome' => 'pass'],
                ['kind' => 'measurement', 'label' => 'Desvio máximo', 'measured' => $measured, 'target' => '0,20', 'tolerance' => '0,10', 'unit' => 'mg'],
            ],
        ];
    }

    private function assertUnavailable(): void
    {
        $this->assertFalse($this->item->fresh()->is_metrologically_ready);
        try {
            app(EquipmentMetrologyGate::class)->ensureResultsReady([['equipment_id' => $this->item->id]], $this->lab->id);
            $this->fail('The result gate accepted an instrument out of service.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('results.0.equipment_id', $exception->errors());
        }
    }

    public function test_registration_starts_at_commissioning_and_critical_use_needs_independent_release(): void
    {
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $this->post(route('vap-inventory.items.store'), [
            'category_id' => $this->item->category_id, 'unit_id' => $this->item->unit_id, 'name' => 'Balança nova',
            'serial_number' => 'B-250', 'open_equipment' => true,
        ])->assertSessionHasNoErrors();
        $this->item = InventoryItem::forLaboratory($this->lab->id)->where('serial_number', 'B-250')->firstOrFail();
        $this->assertSame('commissioning', $this->control()->state);
        $this->assertUnavailable();
        $this->work('release')->assertSessionHasErrors('operation');
        $this->work('configure', $this->plan(true))->assertSessionHasNoErrors();
        $revision = $this->revision();
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->assertSame('review', $this->control()->state);
        $this->assertUnavailable();
        $this->work('release', ['revision' => $revision])->assertSessionHasErrors('revision');
        $this->work('release')->assertSessionHasErrors('operation');
        $this->get(route('vap-inventory.items.show', $this->item))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('equipment.status.key', 'review')->where('equipment.independent_review', true)
            ->where('equipment.revision', $this->revision())->where('equipment.last_check.details.checks.1.passed', true)
            ->missing('item.equipment_control'));
        $this->actingAs($this->person());
        $this->work('release')->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $gate = app(EquipmentMetrologyGate::class);
        $items = $gate->ensureResultsReady([['equipment_id' => $this->item->id]], $this->lab->id);
        $evidence = $gate->evidence($this->item->id, $this->lab->id, null, $items);
        $this->assertSame($this->control()->reference(), $evidence['control']['reference']);
        $this->assertSame('2026-12-10', $evidence['control']['verified_on']);
        $this->assertSame('2027-01-09', $evidence['control']['verification_due_on']);
        $this->assertSame('available', $evidence['control']['state']);
        $this->assertSame(['register', 'configure', 'verify', 'release'], $this->control()->history()->reorder('id')->pluck('event')->all());
        $this->travel(30)->days();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $this->travel(1)->days();
        $this->assertUnavailable();
        $this->assertSame($evidence, $gate->evidence($this->item->id, $this->lab->id, $evidence));
        $this->getJson(route('results.equipment-options', ['q' => 'B-250']))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.ready', false)->assertJsonPath('0.metrology_label', 'Verificação vencida')
            ->assertJsonPath('0.verification_due_on', '2027-01-09');
        $this->work('release')->assertSessionHasErrors('operation');
    }

    public function test_numeric_failures_cannot_be_overridden_and_prior_results_need_a_disposition(): void
    {
        Storage::fake('local');
        $this->work('configure', $this->plan())->assertSessionHasNoErrors();
        $failed = $this->reading('0,300001');
        $failed['checks'][1]['outcome'] = 'pass';
        $failed['attachment_files'] = [UploadedFile::fake()->createWithContent('observacao.txt', 'Comparação 21')];
        $this->work('verify', $failed)->assertSessionHasNoErrors();
        $this->assertSame('held', $this->control()->state);
        $this->assertTrue($this->control()->impact_required);
        $this->assertFalse(last($this->control()->events)['details']['passed']);
        $this->assertUnavailable();
        $media = last($this->control()->events)['files'][0]['id'];
        $this->get(route('vap-inventory.equipment.evidence', [$this->item, $media]))->assertOk()->assertDownload();
        $this->work('verify', $this->reading('0,10'))->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasErrors('impact_assessment');
        $this->work('return')->assertSessionHasNoErrors();
        $this->work('release', ['impact_assessment' => 'Revisto.'])->assertSessionHasErrors('operation');
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release', ['impact_assessment' => 'Sem utilização no período.'])->assertSessionHasNoErrors();
        $this->assertFalse($this->control()->impact_required);
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $this->work('retire')->assertSessionHasNoErrors();
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasErrors('operation');
        $this->work('reactivate')->assertSessionHasNoErrors();
        $this->assertSame('verification', $this->control()->state);
    }

    public function test_intervention_blocks_use_protects_the_active_job_and_schedules_a_single_successor_from_actual_execution(): void
    {
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_PRE']);
        $plan = ['name' => 'Inspecção mensal', 'category_id' => $category->id, 'due_date' => '2026-12-24', 'periodicity' => 1, 'periodicity_unit' => 'months'];
        $this->work('plan', $plan)->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->firstOrFail();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $values = ['task_id' => $task->id, 'task_revision' => $task->revision()];
        $task->update(['description' => 'Inspecção de rotina.']);
        $this->work('start', $values)->assertSessionHasErrors('task_id');
        $values['task_revision'] = $task->refresh()->revision();
        $this->work('start', $values)->assertSessionHasNoErrors();
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasErrors('operation');
        $this->work('complete', [...$values, 'result' => 'Pronto', 'performed_on' => '2026-12-09'])->assertSessionHasErrors('performed_on');
        $this->assertFalse($task->fresh()->is_executed);
        $this->work('complete', [...$values, 'result' => 'Pronto', 'performed_on' => '2026-12-10'])->assertSessionHasNoErrors();
        $this->assertSame('verification', $this->control()->state);
        $this->assertNull($this->control()->active_task_id);
        $this->assertSame('2026-12-10', $task->refresh()->previous_date->toDateString());
        $this->assertSame('2027-01-10', $task->due_date->toDateString());
        $this->assertSame('2026-12-24', last($this->control()->events)['details']['scheduled_on']);
        $this->assertUnavailable();
        $this->put(route('vap-maintenance.tasks.update', $task), ['is_executed' => false])->assertSessionHasErrors('is_executed');
        $next = [...$plan, ...$values, 'task_revision' => $task->revision(), 'due_date' => '2027-01-10'];
        $this->work('plan', $next)->assertSessionHasNoErrors();
        $this->work('plan', $next)->assertSessionHasErrors('task_id');
        $this->assertSame(1, MaintenanceTask::query()->where('previous_task_id', $task->id)->count());
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
    }

    public function test_rejected_calibration_stays_blocked_until_recalibration_verification_and_impact_assessment(): void
    {
        $this->item->update(['metrological_uncertainty_value' => 0.01, 'metrological_uncertainty_unit' => 'g', 'metrological_traceability_reference' => 'Padrão 2']);
        MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração']);
        $values = ['kind' => 'external', 'calibration_date' => '2026-12-09', 'outcome' => 'failed', 'performed_by' => 'Metrologia'];
        $url = route('vap-inventory.calibration.record', $this->item);
        $this->post($url, $values)->assertSessionHasNoErrors();
        $this->assertSame('rejected', $this->control()->calibration_disposition);
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasErrors('operation');
        $this->post($url, [...$values, 'calibration_date' => '2026-12-08'])->assertSessionHasErrors('calibration_date');
        $this->assertSame(1, $this->item->maintenance_tasks()->count());
        $this->post($url, [...$values, 'outcome' => 'passed', 'next_calibration_date' => '2027-05-01'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->control()->calibration_disposition);
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasErrors('impact_assessment');
        $this->work('release', ['impact_assessment' => 'Foram revistas as medições afectadas.'])->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $this->put(route('vap-inventory.items.update', $this->item), [
            ...$this->item->only('name', 'category_id', 'unit_id'), 'last_calibration_date' => '2026-12-10',
        ])->assertSessionHasErrors('last_calibration_date');
        $this->put(route('vap-inventory.items.update', $this->item), [
            ...$this->item->only('name', 'category_id', 'unit_id'), 'firmware' => 'v2.0',
        ])->assertSessionHasNoErrors();
        $this->assertUnavailable();
        $this->assertSame('verification', $this->control()->state);
    }

    public function test_failed_or_invalid_work_cannot_leak_across_labs_or_grant_an_operator_release_authority(): void
    {
        $other = VAPLab::factory()->create();
        $this->work('configure', [...$this->plan(), 'owner_id' => User::factory()->create()->id])->assertSessionHasErrors('owner_id');
        $this->work('hold', ['context_lab_id' => $other->id])->assertSessionHasErrors('context_lab_id');
        $this->work('verify', [...$this->reading(), 'state' => 'available'])->assertSessionHasErrors('state');
        $this->work('verify', $this->reading('0.3000001'))->assertSessionHasErrors('checks.1.measured');
        $this->work('verify', $this->reading('1E2'))->assertSessionHasErrors('checks.1.measured');
        $this->work('verify', [...$this->reading(), 'checks' => [['kind' => 'measurement', 'label' => 'Teste']]])->assertSessionHasErrors('checks.0.target');
        $this->assertNull($this->item->fresh()->equipmentControl);
        $operator = $this->person(false);
        foreach (['view_iequipments', 'edit_maintenance_tasks'] as $name) {
            $operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($operator);
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertForbidden();
        $this->work('configure', $this->plan())->assertForbidden();
        $this->withSession(['impersonate' => true])->work('hold')->assertForbidden();
        $this->assertSame('review', $this->control()->state);
    }

    public function test_catalogue_and_quality_agenda_surface_the_person_and_next_action_in_the_active_lab(): void
    {
        $this->work('configure', $this->plan())->assertSessionHasNoErrors();
        $queue = fn (string $attention) => $this->get(route('vap-inventory.items.index', ['inventory_type' => 'equipment', 'attention' => $attention]))->assertOk();
        $queue('verification')->assertInertia(fn (Assert $page) => $page->where('stats.attention.verification', 1)
            ->where('items.data.0.equipment.owner', $this->actor->name)->where('items.data.0.equipment.ready', false));
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $queue('review')->assertInertia(fn (Assert $page) => $page->where('stats.attention.review', 1)->where('items.data.0.equipment.key', 'review'));
        $agenda = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->firstWhere('tool', 'equipment');
        $this->assertSame(route('vap-inventory.items.show', $this->item), $agenda['url']);
        $this->assertStringContainsString('Por autorizar', $agenda['note']);
        $this->work('hold')->assertSessionHasNoErrors();
        $queue('service')->assertInertia(fn (Assert $page) => $page->where('stats.attention.service', 1)->where('items.data.0.equipment.key', 'held'));
        $this->work('retire', ['impact_assessment' => 'Revisto.'])->assertSessionHasNoErrors();
        $queue('retired')->assertInertia(fn (Assert $page) => $page->where('stats.attention.retired', 1)->has('items.data', 1));
    }

    public function test_pending_calibration_cannot_move_the_validity_or_be_bypassed_by_a_check(): void
    {
        $this->item->update(['last_calibration_date' => '2025-12-24', 'next_calibration_date' => '2026-12-24',
            'metrological_uncertainty_value' => 0.01, 'metrological_uncertainty_unit' => 'g', 'metrological_traceability_reference' => 'Padrão 2']);
        $category = MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração']);
        $this->work('plan', ['name' => 'Calibração', 'category_id' => $category->id, 'due_date' => '2026-12-24'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->firstOrFail();
        $work = ['task_id' => $task->id, 'task_revision' => $task->revision(), 'performed_on' => '2026-12-10', 'result' => 'A aguardar decisão.'];
        $this->work('complete', $work)->assertSessionHasErrors('calibration_status');
        $this->work('complete', $work + ['calibration_status' => 'pending'])->assertSessionHasNoErrors();
        $viewer = $this->person(false);
        $viewer->givePermissionTo(Permission::findOrCreate('view_iequipments', 'web'));
        $this->actingAs($viewer)->get(route('vap-inventory.items.show', $this->item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.pending_calibration_id', null)->where('equipment.calibration_disposition', 'pending')
            ->where('equipment.tasks', [])->missing('equipment.events.0.details.task_id'));
        $this->actingAs($this->actor);
        $this->assertSame('2025-12-24', $this->item->fresh()->last_calibration_date->toDateString());
        $this->assertSame('2026-12-24', $this->item->fresh()->next_calibration_date->toDateString());
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasErrors('operation');
        $this->get(route('vap-inventory.items.show', $this->item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.pending_calibration_id', $task->id)
            ->where('equipment.tasks.0.can_repeat', false));
        $this->delete(route('vap-maintenance.tasks.destroy', $task))->assertSessionHasErrors('task_ids');
        $this->assertSame($task->id, $this->control()->pendingCalibrationTask());
        $this->work('retire')->assertSessionHasErrors('operation');
        $this->delete(route('vap-inventory.items.destroy', $this->item))->assertSessionHasErrors('id');
        $review = ['task_id' => $task->id, 'task_revision' => $task->refresh()->revision(), 'calibration_status' => 'approved', 'calibration_certificate_no' => 'CERT-88'];
        $this->work('assess', $review)->assertSessionHasErrors('valid_until');
        $this->work('assess', $review + ['valid_until' => '2026-12-10'])->assertSessionHasErrors('valid_until');
        $this->work('assess', [...$review, 'calibration_status' => 'pending'])->assertSessionHasErrors('calibration_status');
        $this->work('assess', $review + ['valid_until' => '2027-12-10'])->assertSessionHasNoErrors();
        $this->assertSame('verification', $this->control()->state);
        $this->assertNull($this->control()->pendingCalibrationTask());
        $this->assertSame('2027-12-10', $this->item->fresh()->next_calibration_date->toDateString());
        $this->assertSame('2026-12-10', $task->refresh()->previous_date->toDateString());
        $this->assertSame('A aguardar decisão.', $task->result);
        $this->assertSame('CERT-88', $task->calibration_certificate_no);
        $this->put(route('vap-inventory.items.update', $this->item), [
            ...$this->item->only('name', 'category_id', 'unit_id'), 'next_calibration_date' => '2028-12-10',
        ])->assertSessionHasErrors('last_calibration_date');
        $this->assertSame('2027-12-10', $this->item->fresh()->next_calibration_date->toDateString());
        $this->assertSame('approved', $task->calibration_status);
        $this->assertSame(1, $this->item->maintenance_tasks()->count());
        $this->work('assess', [...$review, 'task_revision' => $task->revision(), 'valid_until' => '2028-01-01'])->assertSessionHasErrors('task_id');
        $this->assertUnavailable();
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
    }

    public function test_task_view_carries_the_control_and_active_work_cannot_be_moved_or_archived(): void
    {
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_SRV']);
        $this->work('plan', ['name' => 'Ajuste', 'category_id' => $category->id, 'due_date' => '2026-12-10'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->sole();
        $url = route('vap-maintenance.tasks.show', $task);
        $values = ['task_id' => $task->id, 'task_revision' => $task->revision()];
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('equipmentWork.task.revision', $task->revision())
            ->where('equipmentWork.revision', $this->revision())->where('equipmentWork.status.ready', true)
            ->missing('equipmentWork.events')->missing('task.equipment.equipment_control'));
        $this->work('start', $values)->assertSessionHasNoErrors();
        $viewer = $this->person(false);
        $viewer->givePermissionTo(Permission::findOrCreate('view_iequipments', 'web'));
        $this->actingAs($viewer)->get(route('vap-inventory.items.show', $this->item))->assertInertia(fn (Assert $page) => $page
            ->where('equipment.status.key', 'maintenance')->where('equipment.active_task_id', null)
            ->where('equipment.tasks', [])->missing('equipment.events.0.details.task_id'));
        $this->actingAs($this->actor);
        $this->get($url)->assertInertia(fn (Assert $page) => $page->where('equipmentWork.active_task_id', $task->id)->where('equipmentWork.status.key', 'maintenance'));
        $this->delete(route('vap-maintenance.tasks.destroy', $task))->assertSessionHasErrors('task_ids');
        $other = InventoryItem::query()->create([...$this->item->only('lab_id', 'category_id', 'unit_id'), 'name' => 'Balança auxiliar', 'code' => 'BA-11']);
        $this->put(route('vap-maintenance.tasks.update', $task), ['equipment_id' => $other->id])->assertSessionHasErrors('equipment_id');
        $anotherCategory = MaintenanceCategory::create(['name' => 'Limpeza', 'code' => 'EQ_LIMP']);
        $this->put(route('vap-maintenance.tasks.update', $task), ['category_id' => $anotherCategory->id])->assertSessionHasErrors('category_id');
        $this->work('stop')->assertSessionHasNoErrors();
        $this->assertSame('held', $this->control()->state);
        $this->assertNull($this->control()->active_task_id);
        $this->assertFalse($task->fresh()->is_executed);
        $this->assertUnavailable();
        $maintenance = $this->person(false);
        $maintenance->givePermissionTo(Permission::findOrCreate('view_maintenance_tasks', 'web'));
        $this->actingAs($maintenance)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('equipmentWork', null)->missing('task.equipment.equipment_control'));
    }

    public function test_bulk_service_records_the_actual_date_and_does_not_close_in_the_future(): void
    {
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_BULK']);
        $this->work('plan', ['name' => 'Inspecção mensal', 'category_id' => $category->id, 'due_date' => '2026-11-28', 'periodicity' => 1, 'periodicity_unit' => 'months'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->sole();
        $task->update(['result' => 'Inspecção concluída.']);
        $url = route('vap-maintenance.tasks.bulk-update');
        $values = ['action' => 'mark_executed', 'task_ids' => [$task->id]];
        $this->postJson($url, $values + ['performed_on' => '2026-12-11'])->assertJsonValidationErrors('performed_on');
        $this->assertFalse($task->fresh()->is_executed);
        $this->postJson($url, $values + ['performed_on' => '2026-12-09'])->assertOk();
        $this->assertSame('2026-12-09', $task->refresh()->previous_date->toDateString());
        $this->assertSame('2027-01-09', $task->due_date->toDateString());
        $this->assertUnavailable();
        $this->assertSame('verification', $this->control()->state);
    }

    public function test_impact_cannot_begin_after_the_failed_work_and_an_older_certificate_cannot_replace_a_pending_one(): void
    {
        $this->work('verify', [...$this->reading('1'), 'verified_on' => '2026-12-08', 'affected_from' => '2026-12-09'])->assertSessionHasErrors('affected_from');
        $category = MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração']);
        $this->work('plan', ['name' => 'Calibração anual', 'category_id' => $category->id, 'due_date' => '2026-12-08', 'periodicity' => 1, 'periodicity_unit' => 'years'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->sole();
        $this->work('complete', ['task_id' => $task->id, 'task_revision' => $task->revision(), 'performed_on' => '2026-12-08', 'result' => 'A aguardar.', 'calibration_status' => 'pending'])->assertSessionHasNoErrors();
        $this->post(route('vap-inventory.calibration.record', $this->item), [
            'kind' => 'external', 'calibration_date' => '2026-12-07', 'outcome' => 'passed', 'next_calibration_date' => '2027-12-07', 'performed_by' => 'Metrologia',
        ])->assertSessionHasErrors('calibration_date');
        $values = ['task_id' => $task->id, 'task_revision' => $task->refresh()->revision()];
        $this->work('plan', $values + ['name' => 'Outra', 'category_id' => $category->id, 'due_date' => '2027-12-08'])->assertSessionHasErrors('task_id');
        $this->work('assess', $values + ['calibration_status' => 'rejected', 'affected_from' => '2026-12-09'])->assertSessionHasErrors('affected_from');
        $this->assertSame('pending', $task->fresh()->calibration_status);
        $this->work('assess', $values + ['calibration_status' => 'rejected', 'affected_from' => '2026-12-08'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $task->fresh()->calibration_status);
        $this->assertSame('held', $this->control()->state);
        $this->assertTrue($this->control()->impact_required);
        $this->assertUnavailable();
    }

    public function test_a_controlled_pdf_keeps_the_decision_and_restricts_access_to_the_correct_lab(): void
    {
        $this->work('configure', $this->plan())->assertSessionHasNoErrors();
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release', ['reason' => 'Autorizado após revisão dos controlos.'])->assertSessionHasNoErrors();
        $route = route('vap-inventory.equipment.pdf', $this->item);
        $pdf = $this->get($route)->assertOk()->assertDownload($this->control()->reference().'-2026-12-10.pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->actingAs($this->person(false))->get($route)->assertForbidden();
        $this->actingAs($this->actor);
        $foreign = InventoryItem::query()->create([...$this->item->only('category_id', 'unit_id', 'name'), 'lab_id' => VAPLab::factory()->create()->id]);
        $this->get(route('vap-inventory.equipment.pdf', $foreign))->assertNotFound();
    }

    public function test_schedule_surfaces_due_service_once_and_respects_maintenance_access(): void
    {
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_PLAN']);
        foreach (['2027-02-20', '2026-12-24', '2026-12-09'] as $date) {
            $this->work('plan', ['name' => 'Inspecção '.$date, 'category_id' => $category->id, 'due_date' => $date])->assertSessionHasNoErrors();
        }
        $url = route('vap-inventory.items.index', ['inventory_type' => 'equipment', 'attention' => 'maintenance']);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('stats.attention.maintenance', 1)
            ->has('items.data', 1)->where('items.data.0.equipment.maintenance_due_on', '2026-12-09'));
        $agenda = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->where('tool', 'equipment');
        $this->assertSame(['2026-12-09', '2026-12-24'], $agenda->pluck('due')->all());
        $task = $this->item->maintenance_tasks()->orderBy('due_date')->firstOrFail();
        $this->assertSame(route('vap-maintenance.tasks.show', $task), $agenda->first()['url']);
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('view_iequipments', 'web'));
        $this->actingAs($reader)->getJson($url)->assertJsonValidationErrors('attention');
        $this->get(route('vap-inventory.items.index', ['inventory_type' => 'equipment']))->assertInertia(fn (Assert $page) => $page
            ->missing('stats.attention.maintenance')->missing('items.data.0.equipment.maintenance_due_on'));
        $this->assertEmpty(collect(app(QualityAgenda::class)->items($reader, $this->lab->id))->where('tool', 'equipment'));
    }

    public function test_schedule_keeps_missing_and_undecided_calibrations_separate_from_future_dates_and_excludes_retired_assets(): void
    {
        $this->work('configure', [...$this->plan(), 'calibration_required' => true])->assertSessionHasNoErrors();
        $pending = route('vap-inventory.items.calibration.schedule', ['status' => 'pending']);
        $this->get($pending)->assertOk()->assertInertia(fn (Assert $page) => $page->where('stats.pending', 1)
            ->where('stats.total_scheduled', 1)->has('items.data', 1)->where('items.data.0.pending', true)
            ->where('items.data.0.next_calibration_date', null)->where('items.data.0.can_edit', true)
            ->where('items.data.0.is_metrologically_ready', false));
        $this->work('retire')->assertSessionHasNoErrors();
        $retired = $this->item;
        $this->item = InventoryItem::query()->create([...$retired->only('lab_id', 'unit_id', 'category_id'),
            'name' => 'Termómetro', 'code' => 'TE-01', 'serial_number' => 'TX-4_1', 'last_calibration_date' => '2025-12-24', 'next_calibration_date' => '2026-12-24']);
        $this->get(route('vap-inventory.items.calibration.schedule', ['status' => 'due_soon', 'search' => 'tx-4_1']))
            ->assertInertia(fn (Assert $page) => $page->where('stats.total_scheduled', 1)->where('stats.pending', 0)
                ->where('stats.due_soon', 1)->where('items.data.0.id', $this->item->id));
        $category = MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração']);
        $this->work('plan', ['name' => 'Calibração', 'category_id' => $category->id, 'due_date' => '2026-12-24'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->firstOrFail();
        $this->work('complete', ['task_id' => $task->id, 'task_revision' => $task->revision(), 'performed_on' => '2026-12-10',
            'result' => 'A aguardar decisão.', 'calibration_status' => 'pending'])->assertSessionHasNoErrors();
        $this->get($pending)->assertInertia(fn (Assert $page) => $page->where('stats.pending', 1)->where('stats.due_soon', 0)
            ->where('stats.total_scheduled', 1)->where('items.data.0.id', $this->item->id)->where('items.data.0.next_calibration_date', null));
        $this->get(route('vap-inventory.items.calibration.schedule', ['status' => 'due_soon']))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 0));
    }

    public function test_excel_follows_the_selected_queue_and_preserves_equipment_identity_and_field_permissions(): void
    {
        $this->item->update(['name' => '=1+1', 'serial_number' => 'TX-5_1']);
        $this->work('configure', [...$this->plan(true), 'first_due_on' => '2026-12-12'])->assertSessionHasNoErrors();
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_PLAN']);
        $this->work('plan', ['name' => 'Inspecção', 'category_id' => $category->id, 'due_date' => '2026-12-17'])->assertSessionHasNoErrors();
        InventoryItem::query()->create([...$this->item->only('lab_id', 'unit_id', 'category_id'),
            'name' => 'Ignorar', 'serial_number' => 'TX-5_1-outro']);
        $url = fn (array $filters) => route('vap-inventory.items.export.inventory', ['inventory_type' => 'equipment', ...$filters]);
        $sheet = function (array $filters) use ($url) {
            $response = $this->get($url($filters))->assertOk()->assertDownload('inventory_items.xlsx');

            return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        };
        $queue = ['attention' => 'maintenance', 'search' => 'tx-5_1', 'equipment_filter' => 'mine'];
        $workbook = $sheet($queue);
        [$headings, $row] = $workbook->toArray();
        $this->assertSame(2, $workbook->getHighestDataRow());
        $this->assertSame('s', $workbook->getCell('B2')->getDataType());
        $this->assertSame('=1+1', $row[1]);
        $data = array_combine($headings, $row);
        $this->assertSame('Não', $data['Uso autorizado']);
        $this->assertSame('Sim', $data['Crítico']);
        $this->assertSame($this->actor->name, $data['Responsável pelo equipamento']);
        $this->assertSame('2026-12-12', $data['Próxima verificação']);
        $this->assertSame('2026-12-17', $data['Próxima intervenção']);
        $this->assertSame(1, $sheet(['search' => 'tx-5_2'])->getHighestDataRow());
        $reader = $this->person(false);
        $reader->givePermissionTo(Permission::findOrCreate('export_iequipments', 'web'));
        $this->actingAs($reader)->getJson($url($queue))->assertJsonValidationErrors('attention');
        $this->assertSame(1, $sheet(['equipment_filter' => 'mine'])->getHighestDataRow());
        $limited = $sheet(['attention' => 'verification'])->toArray();
        $this->assertCount(2, $limited);
        $this->assertNotContains('Próxima intervenção', $limited[0]);
        $this->assertNotContains('2026-12-17', $limited[1]);
    }

    public function test_schedule_is_preserved_during_retirement_archiving_and_reactivation(): void
    {
        $this->work('configure', [...$this->plan(), 'first_due_on' => '2026-12-19'])->assertSessionHasNoErrors();
        $this->work('configure', [...$this->plan(), 'first_due_on' => '2026-12-20'])->assertSessionHasErrors('first_due_on');
        $this->work('configure', [...$this->plan(), 'first_due_on' => '2026-12-13'])->assertSessionHasNoErrors();
        $agenda = collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->firstWhere('tool', 'equipment');
        $this->assertSame('2026-12-13', $agenda['due']);
        $category = MaintenanceCategory::create(['name' => 'Preventiva', 'code' => 'EQ_PLAN']);
        $this->work('plan', ['name' => 'Inspecção', 'category_id' => $category->id, 'due_date' => '2026-12-17'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->sole();
        $this->work('retire')->assertSessionHasErrors('operation');
        $this->delete(route('vap-inventory.items.destroy', $this->item))->assertSessionHasErrors('id');
        $this->delete(route('vap-maintenance.tasks.destroy', $task))->assertSessionHasNoErrors();
        $this->work('retire')->assertSessionHasNoErrors();
        $this->post(route('vap-maintenance.tasks.restore', $task))->assertSessionHasErrors('task_ids');
        $this->work('reactivate')->assertSessionHasNoErrors();
        $this->post(route('vap-maintenance.tasks.restore', $task))->assertSessionHasNoErrors();
        $this->assertFalse($task->fresh()->trashed());
        $this->assertUnavailable();
    }

    public function test_certificate_validity_overrides_one_due_date_without_rewriting_the_recurrence_or_losing_an_initial_deviation(): void
    {
        $category = MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração']);
        $this->work('plan', ['name' => 'Calibração', 'category_id' => $category->id, 'due_date' => '2026-12-24', 'periodicity' => 12, 'periodicity_unit' => 'months'])->assertSessionHasNoErrors();
        $task = $this->item->maintenance_tasks()->sole();
        $this->work('complete', ['task_id' => $task->id, 'task_revision' => $task->revision(), 'performed_on' => '2026-12-10',
            'result' => 'Aprovada após ajuste.', 'calibration_status' => 'approved', 'as_found_failed' => true,
            'valid_until' => '2027-01-31', 'affected_from' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-31', $this->item->fresh()->next_calibration_date->toDateString());
        $this->assertSame('12', $task->refresh()->periodicity);
        $this->assertSame('months', $task->periodicity_unit);
        $this->assertSame('2027-01-31', $task->due_date->toDateString());
        $this->assertSame('2028-01-31', $task->next_date->toDateString());
        $this->assertSame('2026-11-01', $this->control()->latestCalibration()['impact']['from']);
        $this->assertTrue($this->control()->impact_required);
        $this->assertUnavailable();
    }

    public function test_register_can_find_unassigned_critical_and_affected_instruments_at_my_location(): void
    {
        $this->item->update(['location' => 'Sala 12', 'serial_number' => 'ZE-530']);
        $this->work('configure', $this->plan(true))->assertSessionHasNoErrors();
        $this->work('hold')->assertSessionHasNoErrors();
        $unassigned = InventoryItem::query()->create([...$this->item->only('lab_id', 'unit_id', 'category_id'), 'name' => 'Termómetro auxiliar']);
        $filter = fn (string $focus, array $extra = []) => $this->get(route('vap-inventory.items.index', [
            'inventory_type' => 'equipment', 'equipment_filter' => $focus, ...$extra,
        ]))->assertOk();
        $filter('unassigned')->assertInertia(fn (Assert $page) => $page->has('items.data', 1)->where('items.data.0.id', $unassigned->id));
        foreach (['mine', 'critical', 'impact'] as $focus) {
            $filter($focus, ['search' => 'sala 12'])->assertInertia(fn (Assert $page) => $page->has('items.data', 1)
                ->where('items.data.0.id', $this->item->id)->where('items.data.0.equipment.impact_required', true)
                ->where('items.data.0.equipment.serial_number', 'ZE-530')->where('filters.equipment_filter', $focus));
        }
        $this->actingAs($this->person());
        $filter('mine', ['owner_id' => $this->actor->id])->assertInertia(fn (Assert $page) => $page->has('items.data', 0));
        $this->getJson(route('vap-inventory.items.index', ['inventory_type' => 'material', 'equipment_filter' => 'mine']))->assertJsonValidationErrors('equipment_filter');
        $this->getJson(route('vap-inventory.items.index', ['inventory_type' => 'equipment', 'equipment_filter' => 'unknown']))->assertJsonValidationErrors('equipment_filter');
    }

    public function test_a_technical_change_reopens_verification_but_an_administrative_edit_preserves_the_release(): void
    {
        $this->work('configure', $this->plan())->assertSessionHasNoErrors();
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasNoErrors();
        $url = route('vap-inventory.items.update', $this->item);
        $data = $this->item->only('name', 'category_id', 'unit_id');
        $this->put($url, [...$data, 'location' => 'Sala 2'])->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
        $this->assertSame('release', last($this->control()->events)['operation']);
        $this->travel(2)->days();
        $this->put($url, [...$data, 'firmware' => 'V2'])->assertSessionHasNoErrors();
        $change = last($this->control()->events)['details']['changes'][0];
        $this->assertSame('Firmware', $change['label']);
        $this->assertNull($change['before']);
        $this->assertSame('V2', $change['after']);
        $this->assertSame('verification', $this->control()->state);
        $this->assertSame(['configure', 'verify', 'release', 'change'], array_column($this->control()->events, 'operation'));
        $this->assertSame(['firmware'], last($this->control()->events)['details']['fields']);
        $this->assertUnavailable();
        $this->work('release')->assertSessionHasErrors('operation');
        $this->work('verify', [...$this->reading(), 'verified_on' => '2026-12-11'])->assertSessionHasErrors('verified_on');
        $this->work('verify', $this->reading())->assertSessionHasNoErrors();
        $this->work('release')->assertSessionHasNoErrors();
        $this->assertTrue($this->item->fresh()->is_metrologically_ready);
    }
}
