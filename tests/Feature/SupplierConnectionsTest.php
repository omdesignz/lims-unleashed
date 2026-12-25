<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\MaintenanceCategory;
use App\Models\MaintenanceTask;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Notifications\OperationalNotification;
use App\Services\SupplierConnections;
use App\Services\SupplierMonitoring;
use App\Support\EquipmentStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SupplierConnectionsTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private InventoryItemSupplier $supplier;

    private User $actor;

    private InventoryItem $instrument;

    private InventoryItemWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
        $this->actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->actor->id]);
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
        $this->supplier = InventoryItemSupplier::create(['name' => fake()->company(), 'address' => 'Luanda', 'currency' => 'AOA']);
        $this->instrument = InventoryItem::create([
            'lab_id' => $this->lab->id, 'code' => fake()->unique()->bothify('BAL-########'), 'name' => 'Balança analítica',
            'supplier_id' => $this->supplier->id,
            'category_id' => ItemCategory::firstOrCreate(['name' => 'Balanças', 'inventory_type' => 'equipment'])->id,
            'unit_id' => InventoryUnit::firstOrCreate(['code' => 'eq-un'], ['description' => 'Unidade'])->id,
        ]);
        $this->warehouse = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Recepção']);
    }

    private function decision(array $scopes = ['maintenance', 'supply'], array $changes = []): InventorySupplierAssessment
    {
        return InventorySupplierAssessment::factory()->create([
            'inventory_item_supplier_id' => $this->supplier->id, 'assessment_date' => today(), 'lab_id' => $this->lab->id, 'phase' => 'decided',
            'status' => 'approved', 'approved_supplier' => true, 'risk_level' => 'low', 'supply_scopes' => $scopes, 'scope_notes' => 'Confirmar selo.',
            'assessed_by_user_id' => $this->actor->id, 'reviewed_by_id' => $this->actor->id, 'reviewed_at' => now(),
            'next_review_at' => today()->addMonth(), ...$changes,
        ])->refresh();
    }

    private function order(): TestResponse
    {
        return $this->post(route('vap-inventory.orders.store'), [
            'supplier_id' => $this->supplier->id, 'date' => today()->subDays(3)->toDateString(), 'status' => 'ORDERED',
            'supplier_decision' => ['assessment' => ['id' => 99999]],
            'order_items' => [['item_id' => $this->instrument->id, 'qty' => 4, 'warehouse_id' => $this->warehouse->id,
                'expected_date' => today()->subDay()->toDateString(), 'unit_price' => 10, 'status' => 'ORDERED']],
        ]);
    }

    private function metrics(): array
    {
        return app(SupplierMonitoring::class)->metrics($this->lab->id, $this->supplier->id)[$this->supplier->id];
    }

    private function details(string $metric, int $page = 1): TestResponse
    {
        return $this->getJson(route('supplier-assessments.activity', [
            'supplier' => $this->supplier->id, 'context_lab_id' => $this->lab->id, 'metric' => $metric, 'page' => $page,
        ]));
    }

    private function work(string $op, array $values): TestResponse
    {
        $item = $this->instrument->fresh();

        return $this->post(route('vap-inventory.equipment.work', $item), [
            'operation' => $op, 'revision' => EquipmentStatus::revision($item, $item->equipmentControl), 'context_lab_id' => $this->lab->id,
            'reason' => 'Registo da intervenção técnica.', ...$values,
        ]);
    }

    private function plan(string $code = 'EQ_EXT'): TestResponse
    {
        $category = MaintenanceCategory::firstOrCreate(['code' => $code], ['name' => 'Intervenção '.$code]);

        return $this->work('plan', ['name' => 'Revisão mensal', 'category_id' => $category->id, 'due_date' => today()->addDay()->toDateString(),
            'periodicity' => 1, 'periodicity_unit' => 'months', 'supplier_id' => $this->supplier->id]);
    }

    private function task(MaintenanceTask $task): array
    {
        return ['task_id' => $task->id, 'task_revision' => $task->refresh()->revision()];
    }

    private function draft(string $kind, int $id): array
    {
        $draft = $this->get(route('vap_non_conformities.create', [$kind => $id]))->assertOk()->viewData('page')['props']['prefill'];
        $this->assertSame($kind, $draft['source']['kind']);

        return [
            ...Arr::only($draft, ['title', 'description', 'category', 'reported_at', 'reported_by', 'occurrence_area', 'severity']),
            'nc_number' => fake()->uuid(), 'status' => 'opened', 'source' => Arr::only($draft['source'], ['kind', 'id', 'revision']),
        ];
    }

    public function test_order_freezes_approval_partial_reception_stays_available_after_suspension_and_links_the_exact_decision(): void
    {
        $first = $this->decision(['maintenance']);
        $this->order()->assertSessionHasErrors('supplier_id');
        $approved = $this->decision();
        $this->order()->assertRedirect()->assertSessionHasNoErrors();
        $order = InventoryOrder::where('supplier_id', $this->supplier->id)->sole();
        $line = $order->items()->sole();
        $this->assertSame($approved->id, $order->supplier_decision['assessment']['id']);
        $this->assertSame('Confirmar selo.', $order->supplier_decision['conditions']);
        $this->assertSame(1, $this->metrics()['overdue_lines']);
        $this->decision(['supply'], ['status' => 'suspended', 'approved_supplier' => false]);
        $this->order()->assertSessionHasErrors('supplier_id');

        $receive = ['items' => [['id' => $line->id, 'received_qty' => 2, 'unit_price' => 10]], 'receive_date' => today()->toDateString(),
            'reason' => 'Embalagem exterior danificada', 'request_id' => (string) Str::uuid()];
        $this->post(route('vap-inventory.orders.receive', $order), $receive + [
            'register_non_conformity' => true, 'non_conformity_title' => 'Dano na recepção', 'non_conformity_severity' => 'high',
            'non_conformity_description' => 'Embalagem exterior danificada. Conferir antes da utilização.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $case = VAPNonConformity::where('supplier_order_id', $order->id)->sole();
        $this->assertSame($approved->id, $case->supplier_assessment_id);
        $this->assertSame($this->supplier->id, $case->qualification_supplier_id);
        $this->assertSame(0, $this->metrics()['deliveries']);
        $this->assertSame(1, $this->metrics()['deviations']);
        $this->assertSame(1, $this->metrics()['serious']);
        $this->details('overdue_lines')->assertOk()->assertJsonPath('records.0.order_id', $order->id)
            ->assertJsonPath('records.0.qualification', $approved->reference())->assertJsonMissingPath('records.0.unit_price');
        foreach (['cases', 'deviations', 'reported', 'unresolved'] as $metric) {
            $this->details($metric)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('records.0.id', $case->id)
                ->assertJsonMissingPath('records.0.evidence');
        }
        $case->update(['occurrence_area' => 'Recepção de material']);
        $this->assertSame(1, $this->metrics()['deviations']);
        $this->get(route('vap-inventory.orders.show', $order))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('order.reception_non_conformity_summary.count', 1)->where('order.reception_non_conformity_summary.open_count', 1));
        $this->post(route('vap-inventory.orders.receive', $order), [...$receive, 'request_id' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->metrics()['deliveries']);
        $this->details('overdue_lines')->assertOk()->assertJsonPath('total', 0);
        foreach (['deliveries', 'punctuality'] as $metric) {
            $this->details($metric)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('records.0.id', $line->id)
                ->assertJsonPath('records.0.punctual', false)->assertJsonPath('records.0.item', $this->instrument->code.' · '.$this->instrument->name);
        }
        $this->assertSame(0, $this->metrics()['overdue_lines']);
        $this->get(route('vap_non_conformities.show', $case))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('supplierQualification.reference', $approved->reference())->where('supplierQualification.origin.url', route('vap-inventory.orders.show', $order)));
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('activity.orders.0.qualification', $approved->reference())->where('activity.cases.0.id', $case->id)
            ->where('activity.items.0.id', $this->instrument->id)->where('assessments.2.id', $first->id));
    }

    public function test_external_service_is_scoped_rechecked_on_start_and_can_always_report_actual_work_already_started(): void
    {
        $this->decision(['supply']);
        $this->plan()->assertSessionHasErrors('supplier_id');
        $this->decision(['maintenance']);
        $this->plan('CAL_EXT')->assertSessionHasErrors('supplier_id');
        $this->plan()->assertRedirect()->assertSessionHasNoErrors();
        $task = $this->instrument->maintenance_tasks()->sole();
        $this->assertSame('maintenance', $task->supplier_decision['scope']);
        $this->decision(['calibration']);
        $this->work('start', $this->task($task))->assertSessionHasErrors('supplier_id');
        $this->assertNull($this->instrument->fresh()->equipmentControl?->active_task_id);
        $latest = $this->decision();
        $this->work('start', $this->task($task))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($latest->id, $task->refresh()->supplier_decision['assessment']['id']);
        $this->decision(['maintenance'], ['status' => 'suspended', 'approved_supplier' => false]);
        $this->work('complete', $this->task($task) + ['performed_on' => today()->toDateString(), 'result' => 'Ajuste concluído e documentado.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($task->refresh()->is_executed);
        $this->assertSame($latest->id, $task->supplier_decision['assessment']['id']);
        $this->assertSame(1, $this->metrics()['services']);
        $this->assertSame(1, $this->metrics()['punctual']);
        $this->details('services')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('records.0.id', $task->id)
            ->assertJsonPath('records.0.expected', today()->addDay()->toDateString());
        $this->details('failed_calibrations')->assertOk()->assertJsonPath('total', 0);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('activity.tasks.0.id', $task->id)->where('activity.tasks.0.equipment.url', route('vap-inventory.items.show', $this->instrument)));
        $this->get(route('vap-maintenance.tasks.show', $task))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('task.supplier.qualification.url', SupplierConnections::url($this->supplier->id)));
    }

    public function test_task_and_order_prefills_guard_source_changes_and_link_the_equipment_and_its_supplier(): void
    {
        $decision = $this->decision();
        $this->plan()->assertRedirect()->assertSessionHasNoErrors();
        $task = $this->instrument->maintenance_tasks()->sole();
        $this->order()->assertRedirect()->assertSessionHasNoErrors();
        $order = InventoryOrder::where('supplier_id', $this->supplier->id)->sole();
        $old = $this->draft('supplier_order', $order->id);
        $order->update(['obs' => 'Actualização do pedido']);
        $this->post(route('vap_non_conformities.store'), $old)->assertSessionHasErrors('source');
        $this->assertDatabaseMissing('v_non_conformities', ['nc_number' => $old['nc_number']]);
        $this->post(route('vap_non_conformities.store'), $this->draft('supplier_order', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('v_non_conformities', ['supplier_order_id' => $order->id, 'supplier_assessment_id' => $decision->id]);
        $draft = $this->draft('supplier_task', $task->id);
        $this->post(route('vap_non_conformities.store'), [...$draft, 'severity' => 'critical'])->assertRedirect()->assertSessionHasNoErrors();
        $case = VAPNonConformity::where('supplier_task_id', $task->id)->sole();
        $this->assertSame($this->supplier->id, $case->qualification_supplier_id);
        $this->assertSame($decision->id, $case->supplier_assessment_id);
        $this->assertDatabaseHas('equipment_links', ['source_type' => 'non_conformity', 'source_id' => $case->id]);
        $this->assertSame(1, $this->metrics()['critical']);
        $this->order()->assertSessionHasErrors('supplier_id');
        $this->work('start', $this->task($task))->assertSessionHasErrors('supplier_id');
        $this->get(route('vap_non_conformities.show', $case))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('supplierQualification.critical', true)->where('supplierQualification.origin.url', route('vap-maintenance.tasks.show', $task)));
        $this->assertSame(2, $this->metrics()['cases']);
        $case->update(['verified_at' => now()]);
        $this->assertSame(0, $this->metrics()['critical']);
        $this->order()->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_case_link_is_versioned_scoped_and_preserves_a_single_supplier(): void
    {
        $decision = $this->decision();
        $draft = $this->draft('supplier', $this->supplier->id);
        $this->post(route('vap_non_conformities.store'), $draft)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('v_non_conformities', ['nc_number' => $draft['nc_number'], 'supplier_assessment_id' => $decision->id]);
        $case = VAPNonConformity::create(Arr::except($draft, ['source', 'nc_number']) + ['nc_number' => fake()->uuid(), 'lab_id' => $this->lab->id])->refresh();
        $foreign = VAPNonConformity::create(Arr::except($draft, ['source', 'nc_number']) + ['nc_number' => fake()->uuid(), 'lab_id' => VAPLab::factory()->create()->id])->refresh();
        $revision = $case->workflow_revision;
        $data = ['revision' => SupplierConnections::revision($this->lab->id, $this->supplier, $decision),
            'case_revision' => $revision, 'reason' => 'Inspecção confirma a origem do fornecimento.',
            'non_conformity_id' => $case->id, 'context_lab_id' => $this->lab->id];
        $url = route('supplier-assessments.link', $this->supplier);
        $this->getJson(route('supplier-assessments.cases', ['q' => $case->nc_number]))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $case->id);
        $this->post($url, [...$data, 'non_conformity_id' => $foreign->id])->assertSessionHasErrors('non_conformity_id');
        $this->post($url, [...$data, 'case_revision' => $revision + 1])->assertSessionHasErrors('non_conformity_id');
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($revision + 1, $case->refresh()->workflow_revision);
        $this->assertSame($decision->id, $case->supplier_assessment_id);
        $this->post($url, [...$data, 'case_revision' => $revision + 1])->assertSessionHasErrors('non_conformity_id');
        $this->getJson(route('supplier-assessments.cases'))->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(2, $this->metrics()['cases']);
        $this->assertNull($foreign->refresh()->qualification_supplier_id);
    }

    public function test_supplier_access_alone_does_not_expose_related_records_or_allow_work_against_foreign_sources(): void
    {
        $this->decision();
        $this->order()->assertRedirect()->assertSessionHasNoErrors();
        $order = InventoryOrder::where('supplier_id', $this->supplier->id)->sole();
        $this->plan()->assertRedirect()->assertSessionHasNoErrors();
        $task = $this->instrument->maintenance_tasks()->sole();
        $this->post(route('vap_non_conformities.store'), $this->draft('supplier_order', $order->id))->assertRedirect()->assertSessionHasNoErrors();
        $other = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $other->id, 'user_id' => $this->actor->id]);
        $this->withSession(['active_lab_id' => $other->id]);
        $this->details('tasks')->assertUnprocessable()->assertJsonValidationErrors('context_lab_id');
        $this->getJson(route('supplier-assessments.cases', ['context_lab_id' => $this->lab->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('context_lab_id');
        $this->get(route('vap_non_conformities.create', ['supplier_task' => $task->id]))->assertNotFound();
        $this->get(route('vap_non_conformities.create', ['supplier_order' => $order->id]))->assertNotFound();
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('assessments', 0)->has('activity.orders', 0)->has('activity.tasks', 0)->has('activity.items', 0)->has('activity.cases', 0));
        $reader = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $reader->givePermissionTo(Permission::findOrCreate('view_isuppliers', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $reader->id]);
        $this->actingAs($reader)->withSession(['active_lab_id' => $this->lab->id]);
        $this->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('assessments', 1)->has('activity.orders', 0)->has('activity.tasks', 0)->has('activity.items', 0)->has('activity.cases', 0));
        $this->getJson(route('supplier-assessments.cases'))->assertForbidden();
        foreach (['deliveries', 'orders', 'punctuality', 'overdue_lines', 'tasks', 'services', 'failed_calibrations', 'cases', 'reported', 'deviations', 'unresolved', 'items'] as $metric) {
            $this->details($metric)->assertForbidden();
        }
        $reader->givePermissionTo(Permission::findOrCreate('view_occurrences', 'web'));
        $this->actingAs($reader->fresh())->get(SupplierConnections::url($this->supplier->id))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('activity.cases', 1)->where('activity.cases.0.source', null)->has('activity.orders', 0));
        $this->details('reported')->assertOk()->assertJsonPath('records.0.source', null)->assertJsonPath('total', 1);
        $this->actingAs($this->actor)->withSession(['impersonate' => 42])
            ->get(route('vap_non_conformities.create', ['supplier_order' => $order->id]))->assertForbidden();
    }

    public function test_monitoring_ignores_cancelled_lines_and_receipt_references_that_contradict_an_existing_order(): void
    {
        $this->decision();
        $this->order()->assertRedirect()->assertSessionHasNoErrors();
        $order = InventoryOrder::where('supplier_id', $this->supplier->id)->sole();
        $line = $order->items()->sole();
        $this->assertSame(1, $this->metrics()['overdue_lines']);
        $line->update(['status' => 'CANCELLED_BY_SUPPLIER']);
        $this->assertSame(0, $this->metrics()['overdue_lines']);
        $line->update(['received_qty' => 4, 'actual_date' => today()->toDateString()]);
        $this->assertSame(0, $this->metrics()['deliveries']);
        $other = InventoryItemSupplier::create(['name' => fake()->company(), 'currency' => 'AOA']);
        VAPNonConformity::create([
            'lab_id' => $this->lab->id, 'nc_number' => fake()->uuid(), 'title' => 'Dano na recepção', 'description' => 'Dano',
            'reported_by' => $this->actor->name, 'reported_at' => now(), 'status' => 'opened', 'severity' => 'medium', 'category' => 'quality',
            'occurrence_area' => 'procurement_receipt', 'evidence' => json_encode(['order_id' => $order->id, 'supplier_id' => $other->id]),
        ]);
        $this->assertSame(0, $this->metrics()['deviations']);
        $this->assertSame(0, app(SupplierMonitoring::class)->metrics($this->lab->id, $other->id)[$other->id]['deviations']);
    }

    public function test_indicator_pages_reach_older_records_without_mixing_in_other_suppliers_or_laboratories(): void
    {
        $other = InventoryItemSupplier::create(['name' => fake()->company(), 'currency' => 'AOA']);
        $lab = VAPLab::factory()->create();
        foreach (range(1, 18) as $index) {
            $order = InventoryOrder::create([
                'lab_id' => $index === 17 ? $lab->id : $this->lab->id, 'supplier_id' => $index === 18 ? $other->id : $this->supplier->id,
                'user_id' => $this->actor->id, 'order_year' => today()->year, 'date' => today(), 'currency' => 'AOA', 'status' => 'RECEIVED',
            ]);
            $first ??= $order->id;
        }
        $this->details('orders')->assertOk()->assertJsonCount(15, 'records')->assertJsonPath('total', 16)->assertJsonPath('pages', 2);
        $this->details('orders', 2)->assertOk()->assertJsonCount(1, 'records')->assertJsonPath('records.0.id', $first);
        $this->details('items')->assertOk()->assertJsonPath('records.0.id', $this->instrument->id);
        $this->details('other', 0)->assertUnprocessable()->assertJsonValidationErrors(['metric', 'page']);
    }

    public function test_deviation_alerts_reach_the_responsible_lab_without_disclosing_case_details_or_replaying_reopening(): void
    {
        $decision = $this->decision();
        $member = function (VAPLab $lab, array $permissions): User {
            $person = User::factory()->create(['email_verified_at' => now(), 'is_active' => true]);
            DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $person->id]);
            foreach ($permissions as $permission) {
                $person->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }

            return $person;
        };
        $buyer = $member($this->lab, ['view_iorders']);
        $manager = $member($this->lab, ['view_isuppliers', 'edit_isuppliers']);
        $foreign = $member(VAPLab::factory()->create(), ['view_iorders', 'view_isuppliers', 'edit_isuppliers']);
        $notices = fn (User $reader) => Notification::sent($reader, OperationalNotification::class,
            fn (OperationalNotification $notice): bool => $notice->payload['key'] === 'inventory.supplier_deviation');
        $draft = $this->draft('supplier', $this->supplier->id);
        $this->post(route('vap_non_conformities.store'), [...$draft, 'title' => 'Reservado 1842', 'severity' => 'critical'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $critical = VAPNonConformity::where('nc_number', $draft['nc_number'])->sole();
        $purchase = $notices($buyer)->sole();
        $review = $notices($manager)->sole();
        $this->assertTrue($review->shouldSend($manager, 'database'));
        $this->assertTrue($purchase->shouldSend($buyer, 'database'));
        $this->assertSame(route('vap-inventory.orders.index', ['supplier_id' => $this->supplier->id]), $purchase->payload['action_url']);
        $this->assertStringContainsString('activity=unresolved', $review->payload['action_url']);
        $this->assertStringNotContainsString('Reservado 1842', json_encode($purchase->payload));
        $this->assertStringNotContainsString($draft['nc_number'], json_encode($purchase->payload));
        $this->assertCount(0, $notices($foreign));
        $manager->revokePermissionTo('edit_isuppliers');
        $this->assertFalse($review->shouldSend($manager, 'database'));
        $manager->givePermissionTo('edit_isuppliers');
        $critical->update(['status' => 'closed', 'verified_at' => now(), 'closed_at' => now()]);
        $this->assertFalse($purchase->shouldSend($buyer, 'database'));

        $reopen = ['request_id' => (string) Str::uuid(), 'workflow_revision' => $critical->workflow_revision, 'evidence' => 'Recorrência verificada.'];
        foreach ([1, 2] as $attempt) {
            $this->postJson(route('vap_non_conformities.transition', [$critical, 'reopen']), $reopen)->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertCount(2, $notices($buyer));
        $this->assertFalse($purchase->shouldSend($buyer, 'database'));
        $this->assertTrue($notices($buyer)->last()->shouldSend($buyer, 'database'));
        $high = VAPNonConformity::create(Arr::except($draft, ['source', 'nc_number', 'severity']) + [
            'nc_number' => fake()->uuid(), 'lab_id' => $this->lab->id, 'severity' => 'high',
        ])->refresh();
        $this->post(route('supplier-assessments.link', $this->supplier), [
            'revision' => SupplierConnections::revision($this->lab->id, $this->supplier, $decision),
            'case_revision' => $high->workflow_revision, 'reason' => 'Confirmado na análise do fornecedor.',
            'non_conformity_id' => $high->id, 'context_lab_id' => $this->lab->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(3, $notices($manager));
        $this->assertCount(2, $notices($buyer));
        $this->assertCount(0, $notices($foreign));
    }

    public function test_external_calibration_requires_its_own_scope_and_rejected_results_can_open_a_supplier_case(): void
    {
        MaintenanceCategory::firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração externa']);
        $this->decision(['maintenance']);
        $url = route('vap-inventory.calibration.record', $this->instrument);
        $values = [
            'kind' => 'external', 'outcome' => 'failed', 'calibration_date' => today()->toDateString(),
            'performed_by' => 'Laboratório de metrologia', 'supplier_id' => $this->supplier->id,
            'certificate_number' => 'EXT-2026-17', 'measurement_before' => '1 mg', 'tolerance' => '0,5 mg',
        ];
        $this->post($url, $values)->assertSessionHasErrors('supplier_id');
        $this->assertSame(0, $this->instrument->maintenance_tasks()->count());
        $approved = $this->decision(['calibration']);
        $this->post($url, $values)->assertRedirect()->assertSessionHasNoErrors();
        $task = $this->instrument->maintenance_tasks()->sole();
        $this->assertSame('hold', $this->instrument->refresh()->metrology_status);
        $this->assertSame('calibration', $task->supplier_decision['scope']);
        $this->assertSame($approved->id, $task->supplier_decision['assessment']['id']);
        $this->assertSame(1, $this->metrics()['services']);
        $this->assertSame(1, $this->metrics()['failed_calibrations']);
        $this->assertSame(0, $this->metrics()['scheduled']);
        $this->details('failed_calibrations')->assertOk()->assertJsonPath('records.0.id', $task->id)
            ->assertJsonPath('records.0.certificate', 'EXT-2026-17')->assertJsonPath('records.0.qualification', $approved->reference());
        $draft = $this->draft('supplier_task', $task->id);
        $this->assertSame('high', $draft['severity']);
        $this->assertStringContainsString('EXT-2026-17', $draft['description']);
        $this->post(route('vap_non_conformities.store'), $draft)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->metrics()['serious']);
        $this->assertDatabaseHas('v_non_conformities', [
            'qualification_supplier_id' => $this->supplier->id, 'supplier_assessment_id' => $approved->id, 'supplier_task_id' => $task->id,
        ]);
    }
}
