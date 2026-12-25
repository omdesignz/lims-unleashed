<?php

namespace Tests\Feature;

use App\Models\Analysis;
use App\Models\AnalysisCategory;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Matrix;
use App\Models\Parameter;
use App\Models\PersonnelQualification;
use App\Models\Product;
use App\Models\Profile;
use App\Models\RawMaterialPlan;
use App\Models\Result;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Models\Warehouse;
use App\Services\InternalQualityControlReview;
use App\Services\InventoryAvailability;
use App\Support\SupplierPerformance;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RawMaterialControlTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    private InventoryItem $item;

    private InventoryItemSupplier $supplier;

    private InventoryOrder $order;

    private InventoryOrderDetail $line;

    private InventoryItemWarehouse $store;

    private Product $product;

    private Customer $customer;

    private Warehouse $site;

    /** @var array<string, Profile> */
    private array $profiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
        $this->lab = VAPLab::factory()->create();
        $this->actor = User::factory()->create(['is_active' => true]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->actor->id]);
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);

        $matrix = Matrix::create(['code' => fake()->unique()->bothify('MP-M-######')]);
        foreach (['Microbiologia', 'Físico-química'] as $name) {
            $department = Department::factory()->create(['name' => $name.' '.Str::random(6)]);
            $category = AnalysisCategory::create(['name' => $name, 'code' => fake()->unique()->bothify('MP-C-######'), 'department_id' => $department->id]);
            $profile = Profile::create(['name' => 'Perfil '.$name, 'code' => fake()->unique()->bothify('MP-P-######'), 'category_id' => $category->id]);
            $profile->parameters()->attach(Parameter::create(['name' => 'Parâmetro '.$name, 'active' => true])->id, ['min_ref_value' => '0', 'max_ref_value' => '10']);
            $matrix->profiles()->attach($profile->id);
            $this->profiles[$name] = $profile;
            PersonnelQualification::create([
                'lab_id' => $this->lab->id, 'user_id' => $this->actor->id, 'capability' => 'sample_intake_validation', 'department_id' => $department->id,
                'qualified_by_id' => $this->actor->id, 'authorized_from' => today()->subDay()->toDateString(), 'authorized_until' => today()->addYear()->toDateString(),
                'training_completed_at' => today()->subDay()->toDateString(), 'training_reference' => 'MP', 'is_active' => true,
            ]);
        }
        $this->product = Product::create(['name' => 'Farinha de trigo', 'matrix_id' => $matrix->id]);
        $this->customer = Customer::create(['name' => 'Produção própria']);
        $this->site = Warehouse::create(['name' => 'Fábrica', 'customer_id' => $this->customer->id]);

        $this->supplier = InventoryItemSupplier::create(['name' => 'Moagem '.fake()->uuid(), 'currency' => 'AOA']);
        $this->store = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Matérias-primas '.fake()->uuid()]);
        $this->item = InventoryItem::create([
            'lab_id' => $this->lab->id, 'name' => 'Farinha tipo 55', 'code' => 'MP-55', 'consumption_mode' => 'consumable',
            'category_id' => ItemCategory::create(['name' => 'Matérias-primas '.fake()->uuid(), 'inventory_type' => 'material'])->id,
            'unit_id' => InventoryUnit::create(['code' => 'kg-'.fake()->numerify('######'), 'description' => 'Quilogramas'])->id,
        ]);
        $this->order = InventoryOrder::create([
            'lab_id' => $this->lab->id, 'date' => today()->subWeek()->toDateString(), 'user_id' => $this->actor->id,
            'supplier_id' => $this->supplier->id, 'order_year' => today()->year, 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
        $this->line = InventoryOrderDetail::create([
            'order_id' => $this->order->id, 'item_id' => $this->item->id, 'warehouse_id' => $this->store->id,
            'qty' => '100.0000', 'received_qty' => '0.0000', 'unit_price' => '10.0000', 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
    }

    /** @param array<string, mixed> $changes */
    private function savePlan(array $changes = []): TestResponse
    {
        return $this->put(route('vap-inventory.items.raw-material-control', $this->item), [
            'active' => true, 'product_id' => $this->product->id, 'customer_id' => $this->customer->id, 'warehouse_id' => $this->site->id,
            'profile_ids' => array_values(array_map(fn (Profile $profile): int => $profile->id, $this->profiles)),
            'material_category' => 'raw_material', 'sampling_notes' => 'Colher 500 g de três sacos.', ...$changes,
        ]);
    }

    /** @param array<string, mixed> $values */
    private function receive(array $values = []): InventoryBatch
    {
        $this->post(route('vap-inventory.orders.receive', $this->order), [
            'request_id' => (string) Str::uuid(), 'receive_date' => today()->toDateString(),
            'items' => [['id' => $this->line->id, 'received_qty' => '20', 'batch_number' => 'F-'.Str::random(5),
                'expiry_date' => today()->addMonths(6)->toDateString(), ...$values]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        return InventoryBatch::where('order_detail_id', $this->line->id)->latest('id')->firstOrFail();
    }

    /** @return Collection<int, VAPSampleEntry> */
    private function samples(InventoryBatch $lot): Collection
    {
        return VAPSampleEntry::where('inventory_batch_id', $lot->id)->orderBy('id')->get();
    }

    private function approve(VAPSampleEntry $sample, string $value = '5'): void
    {
        foreach (Analysis::whereIn('sample_id', $sample->client_submitted_info['linked_sample_ids'])->get() as $analysis) {
            $parameter = Profile::findOrFail($analysis->profile_id)->parameters()->firstOrFail();
            (new Result)->forceFill([
                'sample_id' => $analysis->sample_id, 'parameter_id' => $parameter->id, 'profile_id' => $analysis->profile_id, 'code_id' => $analysis->cl_id,
                'collection_id' => $sample->collection_product_id, 'product_id' => $analysis->product_id,
                'resultable_id' => $analysis->id, 'resultable_type' => $analysis->getMorphClass(),
                'inserted_value' => $value, 'verified_value' => $value, 'approved_value' => $value, 'min_ref_value' => '0', 'max_ref_value' => '10',
                'inserted_date' => now(), 'verified_date' => now(), 'approved_date' => now(),
            ])->save();
            $analysis->forceFill(['status' => true, 'end_date' => today()->toDateString()])->save();
        }
    }

    /** @return array<string, mixed> */
    private function gate(VAPSampleEntry $sample): array
    {
        return app(InternalQualityControlReview::class)->inspect($sample->fresh())['gate'];
    }

    private function decide(VAPSampleEntry $sample, string $decision): TestResponse
    {
        return $this->patch(route('vap_samples.samples.internal-quality-control-decision', $sample), [
            'revision' => $this->gate($sample)['revision'], 'decision' => $decision, 'notes' => 'Fundamento da decisão.', 'reference' => 'INV-1',
        ]);
    }

    private function control(InventoryBatch $lot, string $operation): TestResponse
    {
        $revision = $this->get(route('vap-inventory.lots.show', $lot))->assertOk()->viewData('page')['props']['revision'];

        return $this->post(route('vap-inventory.lots.control', $lot), ['operation' => $operation, 'reason' => 'Decisão em armazém.', 'revision' => $revision]);
    }

    public function test_a_received_lot_is_held_and_sampled_in_each_department_until_all_release_it(): void
    {
        $this->savePlan()->assertSessionHasNoErrors();
        $lot = $this->receive();
        [$micro, $chemistry] = $this->samples($lot)->all();

        $this->assertSame('held', $lot->release_state);
        $this->assertTrue($lot->control_required);
        $this->assertCount(2, $this->samples($lot));
        $this->assertSame([$lot->batch_number, $this->supplier->name, 'microbiology', 'hold_until_release'],
            array_values(array_map(fn (string $key) => $micro->client_submitted_info[$key], ['lot', 'supplier_name', 'analysis_discipline', 'qc_decision'])));
        $this->assertSame('chemistry', $chemistry->client_submitted_info['analysis_discipline']);
        $this->assertSame([$this->profiles['Microbiologia']->id], $micro->client_submitted_info['resolved_profile_ids']);
        $this->control($lot, 'release')->assertSessionHasErrors('operation');

        $this->approve($micro);
        $this->decide($micro, 'released')->assertSessionHasNoErrors();
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->approve($chemistry);
        $this->decide($chemistry, 'released')->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $text): bool => str_contains($text, 'O lote no inventário foi libertado.'));
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->assertSame($this->actor->id, last($lot->fresh()->quality_log)['user_id']);

        $this->get(route('vap-inventory.lots.show', $lot))->assertInertia(fn (Assert $page) => $page
            ->where('control.block', null)->has('control.samples', 2)->where('control.samples.0.decision', 'released')->where('control.can_register', false));
        $this->get(route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $micro->id]))->assertInertia(fn (Assert $page) => $page
            ->where('selected.stock.id', $lot->id)->where('selected.stock.state', 'released')->has('selected.stock.others', 1));
    }

    public function test_a_rejection_keeps_the_stock_blocked_and_counts_once_for_the_supplier(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $lot = $this->receive();
        $sample = $this->samples($lot)->sole();
        $this->decide($sample, 'rejected')->assertSessionHasNoErrors();

        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertSame('O controlo interno rejeitou este lote · '.$sample->code.'.', last($lot->fresh()->quality_log)['reason']);
        $this->control($lot, 'release')->assertSessionHasErrors(['operation' => 'O controlo interno rejeitou este lote · '.$sample->code.'.']);
        $sample->fresh()->update(['status' => 'CANCELADO']);
        $this->control($lot, 'release')->assertSessionHasErrors('operation');

        $metrics = app(SupplierPerformance::class)->bySupplier($this->lab->id)[$this->supplier->id];
        $this->assertSame([1, 0], [$metrics['rejected_lots'], $metrics['deviations']]);
        $this->assertSame([], app(SupplierPerformance::class)->bySupplier(VAPLab::factory()->create()->id));

        $revision = $this->get(route('vap-inventory.lots.show', $lot))->viewData('page')['props']['revision'];
        $this->post(route('vap-inventory.lots.control', $lot), [
            'operation' => 'report', 'reason' => 'Contagem acima do limite.', 'revision' => $revision, 'severity' => 'high', 'title' => 'Lote rejeitado', 'supplier_related' => true,
        ])->assertSessionHasNoErrors();
        $metrics = app(SupplierPerformance::class)->bySupplier($this->lab->id)[$this->supplier->id];
        $this->assertSame([0, 1], [$metrics['rejected_lots'], $metrics['deviations']]);
    }

    public function test_results_outside_the_limits_need_a_documented_investigation_before_release(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $lot = $this->receive();
        $sample = $this->samples($lot)->sole();
        $this->approve($sample, '12,5');

        $gate = $this->gate($sample);
        $this->assertSame([1, false, 'Resultados fora dos limites'], [$gate['outside_limits'], $gate['can_release'], $gate['label']]);
        $this->decide($sample, 'released')->assertSessionHasErrors('decision');
        $this->get(route('vap_samples.internal_qc', ['sample' => $sample->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.gate.readings.0.conforms', false));
        $this->decide($sample, 'review_completed')->assertSessionHasNoErrors();
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->decide($sample, 'released')->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_changed_evidence_after_release_stops_the_stock_again(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $lot = $this->receive();
        $sample = $this->samples($lot)->sole();
        $this->approve($sample);
        $this->decide($sample, 'released')->assertSessionHasNoErrors();
        $position = Inventory::where('item_id', $this->item->id)->sole();
        InventoryAvailability::assertIssuable($this->item, $position, $lot->fresh(), today()->toDateString());

        Result::where('sample_id', $sample->client_submitted_info['linked_sample_ids'][0])->sole()->update(['approved_value' => '6']);
        $this->assertNotNull($sample->fresh()->qc_recheck_required_at);
        $this->assertSame('held', $lot->fresh()->release_state);

        // The live check protects the stock even if a balance was left open.
        DB::table('i_inventory_batches')->where('id', $lot->id)->update(['release_state' => 'released']);
        $this->assertThrows(fn () => InventoryAvailability::assertIssuable($this->item, $position, $lot->fresh(), today()->toDateString()), ValidationException::class);
        DB::table('i_inventory_batches')->where('id', $lot->id)->update(['release_state' => 'held']);

        $this->decide($sample, 'review_completed')->assertSessionHasNoErrors();
        $this->decide($sample, 'released')->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_disposing_of_a_released_sample_does_not_block_the_lot(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $lot = $this->receive();
        $sample = $this->samples($lot)->sole();
        $this->approve($sample);
        $sample->fresh()->update(['status' => 'COMPLETADO']);
        $this->decide($sample, 'released')->assertSessionHasNoErrors();
        $this->post(route('vap_samples.discards.store'), ['sample_id' => $sample->id, 'discard_method' => 'Autoclave', 'qty' => '1'])->assertSessionHasNoErrors();

        $this->assertSame('discarded', $sample->fresh()->retention_status);
        $this->assertSame('released', $lot->fresh()->release_state);
        InventoryAvailability::assertIssuable($this->item, Inventory::where('item_id', $this->item->id)->sole(), $lot->fresh(), today()->toDateString());
    }

    public function test_another_hold_survives_the_release_by_control(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $lot = $this->receive(['quarantine' => true, 'inspection' => 'Sacos molhados.']);
        $sample = $this->samples($lot)->sole();
        $this->approve($sample);
        $this->decide($sample, 'released')->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $text): bool => str_contains($text, 'outra retenção'));
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->control($lot, 'release')->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_an_operator_without_qualification_receives_the_lot_and_the_laboratory_samples_it_later(): void
    {
        $this->savePlan();
        PersonnelQualification::where('user_id', $this->actor->id)->update(['is_active' => false]);
        $lot = $this->receive();
        $this->assertSame('held', $lot->release_state);
        $this->assertCount(0, $this->samples($lot));
        $this->get(route('vap_samples.internal_qc'))->assertInertia(fn (Assert $page) => $page
            ->where('awaitingLots.total', 1)->where('awaitingLots.lots.0.id', $lot->id)->where('awaitingLots.lots.0.item', 'Farinha tipo 55'));
        $this->post(route('vap-inventory.lots.samples', $lot))->assertForbidden();
        $this->assertCount(0, $this->samples($lot));

        PersonnelQualification::where('user_id', $this->actor->id)->update(['is_active' => true]);
        $this->post(route('vap-inventory.lots.samples', $lot))->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('vap-inventory.lots.samples', $lot))->assertSessionHasErrors('lot');
        $this->assertCount(2, $this->samples($lot));
        $this->get(route('vap_samples.internal_qc'))->assertInertia(fn (Assert $page) => $page->where('awaitingLots.total', 0));
    }

    public function test_a_cancelled_sample_has_to_be_replaced(): void
    {
        $this->savePlan();
        $lot = $this->receive();
        [$micro, $chemistry] = $this->samples($lot)->all();
        $micro->update(['status' => 'CANCELADO']);
        $this->approve($chemistry);
        $this->decide($chemistry, 'released')->assertSessionHasNoErrors();
        $this->assertSame('held', $lot->fresh()->release_state);

        $this->post(route('vap-inventory.lots.samples', $lot))->assertSessionHasNoErrors();
        $replacement = $this->samples($lot)->last();
        $this->assertSame($micro->department_id, $replacement->department_id);
        $this->approve($replacement);
        $this->decide($replacement, 'released')->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_the_lot_and_supplier_of_a_linked_sample_cannot_be_rewritten(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $sample = $this->samples($this->receive())->sole();
        $payload = [
            'name' => $sample->name, 'sample_type' => $sample->sample_type, 'status' => $sample->status, 'customer_id' => $sample->customer_id,
            'warehouse_id' => $sample->warehouse_id, 'department_id' => $sample->department_id, 'lab_id' => $sample->lab_id,
        ];
        $this->putJson(route('vap_samples.samples.update', $sample), [...$payload, 'client_submitted_info' => ['lot' => 'OUTRO', 'supplier_name' => 'Outro']])
            ->assertJsonValidationErrors(['client_submitted_info.lot', 'client_submitted_info.supplier_name']);
        $this->get(route('vap_samples.index', ['edit' => $sample->id]))
            ->assertInertia(fn (Assert $page) => $page->where('editingSample.inventory_batch_id', $sample->inventory_batch_id));
    }

    public function test_materials_without_an_active_plan_keep_the_usual_receipt(): void
    {
        $lot = $this->receive();
        $this->assertSame(['released', false], [$lot->release_state, $lot->control_required]);
        $flag = fn (bool $expected) => $this->get(route('vap-inventory.orders.show', $this->order))
            ->assertInertia(fn (Assert $page) => $page->where('order.items.0.item.control_required', $expected));
        $this->savePlan()->assertSessionHasNoErrors();
        $flag(true);
        $this->savePlan(['active' => false])->assertSessionHasNoErrors();
        $flag(false);
        $this->assertFalse($this->receive()->control_required);
        $this->assertDatabaseMissing('sample_entries', ['lab_id' => $this->lab->id]);
        $this->get(route('vap-inventory.lots.show', $lot))->assertInertia(fn (Assert $page) => $page->where('control', null));
    }

    public function test_identified_stock_of_a_controlled_material_is_held_for_control(): void
    {
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id]]);
        $position = Inventory::create(['lab_id' => $this->lab->id, 'item_id' => $this->item->id, 'warehouse_id' => $this->store->id,
            'qty_available' => 8, 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE']);
        $this->post(route('vap-inventory.lots.register', $position), [
            'batch_number' => 'ANT-1', 'quantity' => '8', 'expected_loose' => '8', 'received_date' => today()->toDateString(),
            'expiry_date' => today()->addYear()->toDateString(), 'reason' => 'Etiqueta conferida.',
        ])->assertSessionHasNoErrors();
        $lot = InventoryBatch::where('inventory_id', $position->id)->sole();
        $this->assertSame(['held', true], [$lot->release_state, $lot->control_required]);
        $this->post(route('vap-inventory.lots.samples', $lot))->assertSessionHasNoErrors();
        $sample = $this->samples($lot)->sole();
        $this->approve($sample);
        $this->decide($sample, 'released')->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_a_prepared_culture_medium_needs_its_acceptance_tests_and_the_usual_verification(): void
    {
        $attributes = ['lab_id' => $this->lab->id, 'category_id' => $this->item->category_id, 'unit_id' => $this->item->unit_id, 'consumption_mode' => 'reagent', 'is_reagent' => true];
        $powder = InventoryItem::create([...$attributes, 'name' => 'Meio desidratado', 'code' => 'MD-1']);
        $stock = Inventory::create(['lab_id' => $this->lab->id, 'item_id' => $powder->id, 'warehouse_id' => $this->store->id, 'qty_available' => '10', 'status' => 'AVAILABLE']);
        $source = InventoryBatch::create(['inventory_id' => $stock->id, 'batch_number' => 'MD-77', 'qty_received' => '10', 'qty_remaining' => '10',
            'received_date' => today()->subDay(), 'expiry_date' => today()->addYear()]);
        $this->item = InventoryItem::create([...$attributes, 'name' => 'Placas PCA', 'code' => 'PCA-1']);
        $this->savePlan(['profile_ids' => [$this->profiles['Microbiologia']->id], 'material_category' => 'culture_medium'])->assertSessionHasNoErrors();

        $this->post(route('vap-inventory.reagents.store'), [
            'context_lab_id' => $this->lab->id, 'request_id' => (string) Str::uuid(), 'item_id' => $this->item->id, 'warehouse_id' => $this->store->id,
            'quantity' => '40', 'prepared_on' => today()->toDateString(), 'expiry_date' => today()->addDays(14)->toDateString(), 'reference' => 'Preparação PCA 118',
            'sources' => [['batch_id' => $source->id, 'quantity' => '1']],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $lot = InventoryBatch::whereNotNull('preparation_request_id')->where('lab_id', $this->lab->id)->sole();
        $sample = $this->samples($lot)->sole();
        $this->assertTrue($lot->control_required);
        $this->assertSame(['Preparação interna', 'culture_medium'], [$sample->client_submitted_info['supplier_name'], $sample->client_submitted_info['material_category']]);
        $this->assertSame('Ensaio de aceitação do lote', $sample->requested_services);
        $release = fn (): TestResponse => $this->post(route('vap-inventory.lots.control', $lot), [
            'operation' => 'release', 'reason' => 'Preparação conferida.', 'evidence' => 'V-118',
            'revision' => $this->get(route('vap-inventory.lots.show', $lot))->viewData('page')['props']['revision'],
        ]);
        $release()->assertSessionHasErrors('operation');

        $this->approve($sample);
        $this->decide($sample, 'released')->assertSessionHasNoErrors()
            ->assertSessionHas('message', fn (string $text): bool => str_contains($text, 'Falta verificar a preparação'));
        $this->assertSame('held', $lot->fresh()->release_state);
        $release()->assertSessionHasNoErrors();
        $this->assertSame('released', $lot->fresh()->release_state);
    }

    public function test_the_plan_is_validated_scoped_and_audited(): void
    {
        $foreign = Profile::create(['name' => 'Outro', 'code' => fake()->unique()->bothify('MP-X-######'), 'category_id' => $this->profiles['Microbiologia']->category_id]);
        $elsewhere = Warehouse::create(['name' => 'Outro local', 'customer_id' => Customer::create(['name' => 'Outra entidade'])->id]);
        $this->savePlan(['profile_ids' => [$foreign->id]])->assertSessionHasErrors('profile_ids');
        $this->savePlan(['warehouse_id' => $elsewhere->id])->assertSessionHasErrors('warehouse_id');
        $this->assertDatabaseCount('raw_material_plans', RawMaterialPlan::count());
        $this->assertFalse(RawMaterialPlan::where('inventory_item_id', $this->item->id)->exists());

        $this->savePlan()->assertSessionHasNoErrors();
        $this->savePlan(['sampling_notes' => null])->assertSessionHasNoErrors();
        $this->assertSame(1, RawMaterialPlan::where('inventory_item_id', $this->item->id)->count());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'raw_material_control', 'subject_id' => $this->item->id, 'event' => 'plan_updated']);
        $this->get(route('vap-inventory.items.show', $this->item))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rawMaterial.editable', true)->where('rawMaterial.plan.complete', true)->has('rawMaterial.plan.profiles', 2)->missing('rawMaterialOptions')
            ->reloadOnly('rawMaterialOptions', fn (Assert $reload) => $reload->has('rawMaterialOptions.products')->has('rawMaterialOptions.warehouses')));

        $other = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $other->id, 'user_id' => $this->actor->id]);
        $this->withSession(['active_lab_id' => $other->id]);
        $this->savePlan()->assertNotFound();
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->savePlan()->assertForbidden();
    }
}
