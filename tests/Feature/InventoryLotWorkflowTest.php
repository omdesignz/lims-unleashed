<?php

namespace Tests\Feature;

use App\Actions\CreateRestockOrders;
use App\Events\InventoryOrderUpdatedEvent;
use App\Events\OrderDeliveredEvent;
use App\Events\ReagentConsumed;
use App\Events\StockUpdated;
use App\Listeners\SendOperationalEventNotification;
use App\Models\EquipmentControl;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemTransfer;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventoryOrderDetail;
use App\Models\InventoryTransaction;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\ReagentConsumption;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Notifications\OperationalNotification;
use App\Services\InventoryAvailability;
use App\Services\LabNetworkStock;
use App\Support\QualityAgenda;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class InventoryLotWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $actor;

    private InventoryItem $item;

    private InventoryOrder $order;

    private InventoryOrderDetail $line;

    private InventoryItemWarehouse $warehouse;

    private InventoryItemSupplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 12, 12)->setTime(15, 20));
        $this->lab = VAPLab::factory()->create();
        $this->actor = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->actor->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->actor->id]);
        $this->actingAs($this->actor)->withSession(['active_lab_id' => $this->lab->id]);
        $this->supplier = InventoryItemSupplier::create(['name' => 'Fornecedor '.fake()->uuid(), 'currency' => 'AOA']);
        $this->warehouse = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Principal '.fake()->uuid()]);
        $category = ItemCategory::create(['name' => 'Reagentes '.fake()->uuid(), 'inventory_type' => 'material']);
        $unit = InventoryUnit::create(['code' => 'un-'.fake()->numerify('######'), 'description' => 'Unidades']);
        $this->item = InventoryItem::create([
            'lab_id' => $this->lab->id, 'name' => 'Material de controlo', 'code' => 'STOCK-10', 'category_id' => $category->id,
            'unit_id' => $unit->id, 'is_reagent' => true, 'supplier_id' => $this->supplier->id, 'standard_cost' => 12,
        ]);
        $this->order = InventoryOrder::create([
            'lab_id' => $this->lab->id, 'date' => today()->subWeek()->toDateString(), 'user_id' => $this->actor->id,
            'supplier_id' => $this->supplier->id, 'order_year' => today()->year, 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
        $this->line = InventoryOrderDetail::create([
            'order_id' => $this->order->id, 'item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id,
            'qty' => '5.0000', 'received_qty' => '0.0000', 'unit_price' => '10.0000', 'status' => 'ORDERED', 'currency' => 'AOA',
        ]);
        Event::fake([fn (string $event): bool => str_starts_with($event, 'App\\Events\\')]);
    }

    /** @param array<string,mixed> $values
     * @return array<string,mixed> */
    private function payload(array $values = []): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'receive_date' => today()->toDateString(),
            'items' => [[
                'id' => $this->line->id, 'received_qty' => '2.1250', 'batch_number' => 'LT-37',
                'expiry_date' => today()->addDays(10)->toDateString(), ...$values,
            ]],
        ];
    }

    /** @param array<string,mixed> $values */
    private function receive(array $values = []): InventoryBatch
    {
        $this->post(route('vap-inventory.orders.receive', $this->order), $this->payload($values))->assertSessionHasNoErrors()->assertRedirect();

        return InventoryBatch::where('order_detail_id', $this->line->id)->latest('id')->firstOrFail();
    }

    /** @return array<string,mixed> */
    private function detail(InventoryBatch $batch): array
    {
        return $this->get(route('vap-inventory.lots.show', $batch))->assertOk()->viewData('page')['props'];
    }

    /** @return array<string,mixed> */
    private function decision(InventoryBatch $batch, string $operation): array
    {
        return ['operation' => $operation, 'reason' => 'Conferência física registada.', 'revision' => $this->detail($batch)['revision']];
    }

    /** @param array<string,mixed> $params */
    private function consume(InventoryBatch $batch, array $params = []): TestResponse
    {
        return $this->postJson(route('vap-inventory.reagents.consume', $this->item), [
            'warehouse_id' => $this->warehouse->id, 'used_by' => 'Analista', 'batch_id' => $batch->id, 'quantity_used' => '0.1250',
            'date' => today()->toDateString(), ...$params,
        ]);
    }

    public function test_partial_delivery_is_replay_safe_and_monitored_by_actual_lot_and_warehouse(): void
    {
        $receipt = $this->payload();
        $route = route('vap-inventory.orders.receive', $this->order);
        $this->post($route, $receipt)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($route, $receipt)->assertSessionHasNoErrors()->assertRedirect();
        Event::assertDispatchedTimes(InventoryOrderUpdatedEvent::class, 1);
        $receipt['items'][0]['batch_number'] = 'Different';
        $this->post($route, $receipt)->assertSessionHasErrors('request_id');
        $lot = InventoryBatch::where('order_detail_id', $this->line->id)->sole();
        $this->assertSame([$lot->id], $this->order->fresh()->receipt_history[0]['batch_ids']);
        $this->assertSame('2.1250', $lot->inventory->qty_available);
        $this->assertSame('2.1250', $lot->transactions()->sole()->qty);
        $this->assertSame('released', $lot->release_state);
        $second = $this->receive(['batch_number' => null, 'received_qty' => '2.8750', 'expiry_date' => null]);
        Event::assertDispatchedTimes(InventoryOrderUpdatedEvent::class, 2);
        $this->assertSame('held', $second->release_state);
        $this->assertStringStartsWith('REC-', $second->batch_number);
        $this->assertSame('5.0000', $this->line->fresh()->received_qty);
        $this->assertSame('5.0000', $lot->inventory->fresh()->qty_available);
        $this->assertSame('2.1250', Inventory::whereKey($lot->inventory_id)->selectRaw(InventoryAvailability::usableSql().' as usable')->first()->usable);
        $props = $this->get(route('vap-inventory.lots.index', ['state' => 'held', 'warehouse' => $this->warehouse->id]))
            ->assertOk()->viewData('page')['props'];
        $this->assertSame(2, $props['summary']['active']);
        $this->assertSame(1, $props['summary']['held']);
        $this->assertSame(1, $props['summary']['soon']);
        $this->assertSame($second->id, $props['lots']['data'][0]['id']);
        $props = $this->get(route('vap-inventory.lots.index', ['search' => 'BATCH:'.$lot->id]))->assertOk()->viewData('page')['props'];
        $this->assertSame(1, $props['lots']['total']);
        $this->assertSame('LT-37', $props['lots']['data'][0]['batch_number']);
        foreach (['BATCH:'.$lot->id, 'LT-37'] as $search) {
            $catalogue = $this->get(route('vap-inventory.items.index', ['search' => $search]))->assertOk();
            $this->assertSame($this->item->id, $catalogue->inertiaProps('items.data.0.id'));
        }
        $this->assertSame(0, $this->get(route('vap-inventory.items.index', ['search' => 'BATCH:'.($second->id + 1)]))
            ->assertOk()->inertiaProps('items.total'));
        $this->assertSame($this->order->id, $this->detail($lot)['order']['id']);
        $this->assertSame($this->supplier->id, $this->detail($lot)['supplier']['id']);
        $this->assertCount(2, $this->get(route('vap-inventory.orders.show', $this->order))->assertOk()->viewData('page')['props']['receivedLots']);
        $this->consume($second)->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->consume($lot, ['batch_id' => null])->assertUnprocessable()->assertJsonValidationErrors('quantity_used');
    }

    public function test_receipt_holds_expired_and_suspended_supply_but_keeps_physical_counts_and_reorders_only_the_shortfall(): void
    {
        $lot = $this->receive(['expiry_date' => today()->subDay()->toDateString()]);
        $this->assertSame('held', $lot->release_state);
        $this->post(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release') + ['expiry_date' => '2027-01-03'])
            ->assertSessionHasErrors('expiry_date');
        $lot->inventory->update(['min_stock_level' => '1.1250', 'reorder_point' => '2.0000']);
        $restock = fn (): int => app(CreateRestockOrders::class)->execute($this->actor->id, $this->lab->id)['orders'];
        $this->assertSame(0, $restock());
        $this->supplier->forceFill(['qualification_required' => true])->save();
        $second = $this->receive(['batch_number' => 'LT-38', 'received_qty' => '2.8750']);
        $this->assertSame('held', $second->release_state);
        $this->post(route('vap-inventory.lots.control', $second), $this->decision($second, 'release'))->assertSessionHasErrors('operation');
        $this->assertSame(0, $restock());
        $this->assertSame(5.0, (float) $second->inventory->qty_available);
        $this->assertSame(0.0, (float) app(LabNetworkStock::class)->rows([$this->lab->id])->get()->sum('available_quantity'));
        $this->supplier->forceFill(['qualification_required' => false])->save();
        $this->assertSame(1, $restock());
        $this->assertSame(0, $restock());
        $this->assertSame('3.3750', InventoryOrderDetail::where('item_id', $this->item->id)->where('id', '!=', $this->line->id)->sole()->qty);
    }

    public function test_scanning_and_issuing_respect_calendar_days_catalogue_expiry_and_backdated_forms(): void
    {
        $lot = $this->receive(['expiry_date' => today()->toDateString()]);
        $this->getJson(route('inventory.batches.lookup', 'BATCH:'.$lot->id))->assertOk()->assertJsonPath('is_expired', false);
        $this->consume($lot, ['date' => today()->subDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->consume($lot, ['used_at' => today()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('used_at');
        $this->consume($lot, ['date' => today()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->consume($lot)->assertOk();
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
        $second = $this->receive(['batch_number' => 'LT-36']);
        $this->travel(1)->days();
        $this->getJson(route('inventory.batches.lookup', $lot))->assertOk()->assertJsonPath('is_expired', true);
        $this->consume($lot, ['remarks' => 'Fora de prazo', 'date' => '2026-12-12', 'authorized_usage' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->item->update(['reagent_expiry_date' => '2026-12-12']);
        $this->consume($second)->assertUnprocessable()->assertJsonValidationErrors('batch_id');
        $this->assertSame('2026-12-12', $this->detail($second)['lot']['effective_expiry']);
        $order = $this->get(route('vap-inventory.orders.show', $this->order))->assertOk();
        $this->assertTrue($order->inertiaProps('receivedLots.0.expired'));
        $this->assertSame('2026-12-12', $order->inertiaProps('receivedLots.0.expiry'));
        $this->assertSame(0, $this->get(route('vap-inventory.items.index', ['attention' => 'expiring']))
            ->assertOk()->inertiaProps('items.total'));
        $this->assertSame(2, $this->get(route('vap-inventory.lots.index', ['state' => 'expired']))->assertOk()->inertiaProps('lots.total'));
        $this->assertSame('4.1250', $lot->inventory->qty_available);
    }

    public function test_consumption_traces_equipment_ignores_reversed_usage_and_checks_its_current_availability(): void
    {
        $lot = $this->receive();
        $instrument = InventoryItem::create([
            'lab_id' => $this->lab->id, 'name' => 'Balança', 'category_id' => ItemCategory::create([
                'inventory_type' => 'equipment', 'name' => 'Instrumentos '.fake()->uuid(),
            ])->id,
        ]);
        $control = EquipmentControl::create(['inventory_item_id' => $instrument->id, 'lab_id' => $this->lab->id, 'state' => 'held']);
        $this->consume($lot, ['equipment_id' => $this->item->id])->assertUnprocessable()->assertJsonValidationErrors('equipment_id');
        $this->consume($lot, ['equipment_id' => $instrument->id])->assertUnprocessable()->assertJsonValidationErrors('equipment_id');
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
        $control->update(['state' => 'available']);
        $props = $this->get(route('vap-inventory.reagents.consumption.create', ['item_id' => $this->item->id, 'batch_id' => $lot->id]))
            ->assertOk()->inertiaProps();
        $this->assertSame($lot->id, data_get($props, 'reagents.0.positions.0.batches.0.id'));
        $this->assertSame($instrument->id, data_get($props, 'equipmentOptions.0.id'));
        $this->consume($lot, ['equipment_id' => $instrument->id, 'remarks' => 'Nova verificação'])->assertOk();
        $record = ReagentConsumption::where('batch_id', $lot->id)->sole();
        $this->assertSame($instrument->id, $record->equipment_id);
        $filtered = ['equipment_id' => $instrument->id, 'origin_id' => $lot->id];
        $this->consume($lot, ['remarks' => 'Sem equipamento'])->assertOk();
        $register = $this->get(route('vap-inventory.reagents.consumption.index', $filtered))->assertOk();
        $this->assertSame(1, $register->inertiaProps('consumptions.total'));
        $this->assertSame($record->id, $register->inertiaProps('consumptions.data.0.id'));
        $report = $this->get(route('vap-inventory.reports.consumption', $filtered))->assertOk();
        $this->assertSame(1, $report->inertiaProps('consumptions.total'));
        $this->assertSame($instrument->id, $report->inertiaProps('consumptions.data.0.equipment.id'));
        $this->assertSame($lot->id, $report->inertiaProps('consumptions.data.0.batch.id'));
        $this->assertSame($this->item->unit->code, $report->inertiaProps('consumptions.data.0.unit'));
        $this->assertSame($lot->id, (int) $report->inertiaProps('filters.origin_id'));
        $this->assertSame($instrument->id, (int) $report->inertiaProps('filters.equipment_id'));
        $this->post(route('vap-inventory.reports.export'), [
            'report_type' => 'consumption', 'format' => 'csv', 'filters' => $filtered,
        ])->assertOk()->assertSee('Balança')->assertSee('LT-37')->assertDontSee('Sem equipamento');
        $this->post(route('vap-inventory.reagents.consumption.reverse', ReagentConsumption::where('batch_id', $lot->id)->latest('id')->firstOrFail()))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($instrument->id, $this->detail($lot)['usage']['rows'][0]['equipment']['id']);
        $this->assertSame($lot->id, $this->get(route('vap-inventory.items.show', $instrument))->assertOk()->inertiaProps('stockUsage.rows.0.batch_id'));
        $this->assertSame($instrument->id, $this->get(route('vap-inventory.reagents.consumption.show', $record))->assertOk()->inertiaProps('consumption.equipment.id'));
        $this->post(route('vap-inventory.reagents.consumption.reverse', $record))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
        $this->assertSame(0, $this->detail($lot)['usage']['count']);
        $this->assertSame(0, $this->get(route('vap-inventory.reports.consumption', $filtered))->assertOk()->inertiaProps('stats.total_uses'));
    }

    public function test_reclassification_reserves_real_loose_stock_and_release_requires_a_current_date_and_revision(): void
    {
        $position = Inventory::create(['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id,
            'qty_available' => '4.0000', 'min_stock_level' => 1, 'reorder_point' => 2, 'status' => 'AVAILABLE']);
        $input = ['batch_number' => 'ANT-12', 'reason' => 'Etiqueta conferida', 'expected_loose' => '4', 'quantity' => '3.8125'];
        $this->post(route('vap-inventory.lots.register', $position), $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('vap-inventory.lots.register', $position), $input)->assertSessionHasErrors('quantity');
        $lot = $position->batches()->sole();
        $this->assertSame('held', $lot->release_state);
        $this->assertSame('4.0000', $position->fresh()->qty_available);
        $this->assertSame(0, $position->transactions()->count());
        $this->consume($lot, ['batch_id' => null, 'quantity_used' => '0.1876'])->assertUnprocessable()->assertJsonValidationErrors('quantity_used');
        $route = route('vap-inventory.lots.control', $lot);
        $decision = $this->decision($lot, 'release');
        $this->post($route, $decision)->assertSessionHasErrors('expiry_date');
        $this->post($route, $decision + ['expiry_date' => '2027-12-31'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($route, $decision + ['expiry_date' => '2027-12-31'])->assertSessionHasErrors('revision');
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->consume($lot)->assertOk();
        $this->assertSame('3.6875', $lot->fresh()->qty_remaining);
    }

    public function test_transfer_preserves_traceability_and_a_reopened_supplier_investigation_blocks_every_part(): void
    {
        $lot = $this->receive();
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Secundário']);
        $transfer = ['item_id' => $this->item->id, 'batch_id' => $lot->id, 'source_id' => $this->warehouse->id,
            'destination_id' => $destination->id, 'qty' => '1.5001', 'sent_date' => today()->toDateString()];
        $this->post(route('vap-inventory.transfers.store'), $transfer)->assertRedirect()->assertSessionHasNoErrors();
        $sent = InventoryItemTransfer::where('batch_id', $lot->id)->sole();
        $this->assertSame('0.6249', $lot->fresh()->qty_remaining);
        $route = route('vap-inventory.lots.control', $lot);
        $this->post($route, $this->decision($lot, 'hold'))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('vap-inventory.transfers.receive', $sent), [
            'actual_qty' => '1.5000', 'received_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = InventoryBatch::where('root_batch_id', $lot->id)->sole();
        $this->assertSame('0.6250', $lot->fresh()->qty_remaining);
        $this->assertSame('0.6250', $lot->inventory->qty_available);
        $this->assertSame('1.5000', $child->qty_remaining);
        $this->assertSame($child->id, $sent->fresh()->destination_batch_id);
        $this->assertSame($sent->id, $this->detail($child)['receivedTransfer']);
        $show = $this->get(route('vap-inventory.transfers.show', $sent))->assertOk();
        $index = $this->get(route('vap-inventory.transfers.index', ['search' => 'lt-37']))->assertOk();
        $this->assertSame($lot->batch_number, $index->inertiaProps('transfers.data.0.batch.batch_number'));
        $this->assertSame('1.5000', $index->inertiaProps('transfers.data.0.received_qty'));
        $this->assertSame('1.5000', $show->inertiaProps('transfer.received_qty'));
        $this->assertSame($child->id, $show->inertiaProps('transfer.destination_batch.id'));
        $this->assertSame('0.6250', $show->inertiaProps('sourceStock.qty_available'));
        $this->assertSame('0.0000', $show->inertiaProps('sourceStock.usable_quantity'));
        $this->assertSame('0.0000', $show->inertiaProps('destinationStock.usable_quantity'));
        $this->assertSame($destination->id, $child->inventory->warehouse_id);
        $this->assertSame($lot->batch_number, $child->batch_number);
        $this->assertSame($lot->expiry_date->toDateString(), $child->expiry_date->toDateString());
        $this->assertSame('held', $child->release_state);
        $this->assertSame($this->line->id, $child->order_detail_id);
        $this->assertSame('1.5000', $child->transactions()->sole()->qty);
        $this->assertCount(2, $this->detail($child)['family']);
        $this->post(route('vap-inventory.transfers.store'), [...$transfer, 'qty' => '0.1'])->assertSessionHasErrors('batch_id');
        $this->post(route('vap-inventory.lots.control', $child), $this->decision($child, 'report') + [
            'supplier_related' => true, 'severity' => 'high', 'title' => 'Especificação não cumprida',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $case = $lot->cases()->sole();
        $this->assertSame($this->supplier->id, $case->qualification_supplier_id);
        $this->assertSame($this->order->id, $case->supplier_order_id);
        $this->assertSame('inventory_lot', $case->supplier_link['kind']);
        $this->assertSame('LT-37', $case->batch_number);
        $this->assertTrue($case->tracksActions());
        $this->assertCount(2, $this->get(route('vap_non_conformities.show', $case))->assertOk()->inertiaProps('inventoryLots'));
        $this->post($route, $this->decision($lot, 'release'))->assertSessionHasErrors('operation');
        $this->post($route, $this->decision($lot, 'report') + ['title' => 'Duplicado', 'severity' => 'low'])->assertSessionHasErrors('operation');
        $case->forceFill(['status' => 'closed', 'verified_at' => now(), 'closed_at' => now(), 'was_effective' => true])->save();
        $this->post($route, $this->decision($lot, 'release'))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('released', $child->fresh()->release_state);
        $this->post(route('vap_non_conformities.transition', [$case, 'reopen']), [
            'workflow_revision' => 0, 'request_id' => (string) Str::uuid(), 'evidence' => 'Problema recorrente.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('held', $child->fresh()->release_state);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertSame('reopened', last($lot->fresh()->quality_log)['action']);
    }

    public function test_cancelled_transfer_returns_to_its_original_lot_and_local_withdrawal_cannot_be_replayed(): void
    {
        $lot = $this->receive();
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Arquivo']);
        $transfer = ['item_id' => $this->item->id, 'batch_id' => $lot->id, 'source_id' => $this->warehouse->id,
            'destination_id' => $destination->id, 'qty' => '1.0625'];
        $this->postJson(route('vap-inventory.transfers.bulk'), ['transfers' => [$transfer, $transfer]])->assertOk();
        $this->assertSame('0.0000', $lot->fresh()->qty_remaining);
        foreach (InventoryItemTransfer::where('batch_id', $lot->id)->get() as $sent) {
            $this->post(route('vap-inventory.transfers.cancel', $sent))->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
        $this->consume($lot)->assertOk();
        $record = ReagentConsumption::where('batch_id', $lot->id)->sole();
        $route = route('vap-inventory.lots.control', $lot);
        $this->post($route, $this->decision($lot, 'withdraw'))->assertSessionHasErrors('operation');
        $this->post($route, $this->decision($lot, 'hold'))->assertSessionHasNoErrors();
        $withdraw = $this->decision($lot, 'withdraw');
        $this->post($route, $withdraw)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($route, $withdraw)->assertSessionHasErrors('revision');
        $this->assertSame('withdrawn', $lot->fresh()->release_state);
        $this->assertSame('0.0000', $lot->fresh()->qty_remaining);
        $this->assertSame('0.0000', $lot->inventory->qty_available);
        $this->assertSame('2.0000', $lot->transactions()->orderByDesc('id')->first()->qty);
        $this->post(route('vap-inventory.reagents.consumption.reverse', $record))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('0.1250', $lot->fresh()->qty_remaining);
        $this->assertSame('held', $lot->fresh()->release_state);
    }

    public function test_receipt_nonconformity_holds_the_lot_and_an_internal_finding_does_not_assign_supplier_fault(): void
    {
        $this->post(route('vap-inventory.orders.receive', $this->order), $this->payload() + [
            'register_non_conformity' => true, 'non_conformity_title' => 'Dano na recepção',
            'non_conformity_description' => 'A entrega não cumpre o pedido.', 'non_conformity_severity' => 'medium',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $first = InventoryBatch::where('order_detail_id', $this->line->id)->sole();
        $this->assertSame('held', $first->release_state);
        $this->assertSame($first->batch_number, $first->cases()->sole()->batch_number);
        $this->assertTrue($this->detail($first)['activeCase']);
        $other = $this->receive(['batch_number' => 'L-2']);
        $this->post(route('vap-inventory.lots.control', $other), $this->decision($other, 'report') + [
            'severity' => 'low', 'title' => 'Desvio interno de armazenamento',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($other->cases()->sole()->qualification_supplier_id);
        $this->assertSame('held', $other->fresh()->release_state);
        $this->delete(route('vap_non_conformities.destroy', $other->cases()->sole()))->assertStatus(409);
    }

    public function test_laboratory_permissions_stale_revision_and_impersonation_protect_decisions_and_stock_evidence(): void
    {
        $lot = $this->receive();
        $route = route('vap-inventory.lots.control', $lot);
        $decision = $this->decision($lot, 'hold');
        $this->consume($lot)->assertOk();
        $this->post($route, $decision)->assertSessionHasErrors('revision');
        $decision = $this->decision($lot, 'hold');
        $this->withSession(['impersonate' => 999])->post($route, $decision)->assertForbidden();
        $this->withSession(['impersonate' => null]);
        $peer = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $peer->id, 'user_id' => $this->actor->id]);
        $this->withSession(['active_lab_id' => $peer->id])->get(route('vap-inventory.lots.show', $lot))->assertNotFound();
        $this->post($route, $decision)->assertNotFound();
        $this->assertSame(0, $this->get(route('vap-inventory.lots.index'))->assertOk()->inertiaProps('summary.active'));
        $this->withSession(['active_lab_id' => $this->lab->id]);
        $this->actor->removeRole('admin');
        $this->actor->givePermissionTo(Permission::findOrCreate('view_inventory', 'web'));
        $this->get(route('vap-inventory.lots.index'))->assertForbidden();
        $this->getJson(route('inventory.batches.lookup', $lot))->assertOk()->assertJsonPath('id', $lot->id)
            ->assertJsonMissingPath('order_detail_id')->assertJsonMissingPath('quality_log');
        $this->get(route('vap-inventory.lots.show', $lot))->assertForbidden();
        $this->actor->givePermissionTo(Permission::findOrCreate('view_iitems', 'web'));
        $detail = $this->detail($lot);
        $this->assertNull($detail['supplier']);
        $this->assertNull($detail['order']);
        $this->assertFalse($detail['permissions']['manage']);
        $this->assertFalse($detail['permissions']['ledger']);
        $this->assertSame([], $detail['movements']);
        $this->actor->givePermissionTo(Permission::findOrCreate('view_itransactions', 'web'));
        $this->assertCount(2, $this->detail($lot)['movements']);
        $this->post($route, $decision)->assertForbidden();
        $this->actor->givePermissionTo(Permission::findOrCreate('edit_inventory', 'web'));
        $this->post($route, [...$decision, 'operation' => 'report', 'severity' => 'medium', 'title' => 'Desvio'])->assertForbidden();
        $this->assertSame('released', $lot->fresh()->release_state);
        $this->assertSame(0, $lot->cases()->count());
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
    }

    public function test_receipt_rejects_bad_dates_and_missing_inspection_and_rolls_back_if_the_lot_cannot_be_saved(): void
    {
        $route = route('vap-inventory.orders.receive', $this->order);
        $this->post($route, $this->payload(['quarantine' => true]))->assertSessionHasErrors('items.0.inspection');
        $this->post($route, $this->payload(['expiry_date' => '2026-02-29']))->assertSessionHasErrors('items.0.expiry_date');
        $this->post($route, [...$this->payload(), 'receive_date' => today()->addDay()->toDateString()])->assertSessionHasErrors('receive_date');
        $this->post($route, $this->payload(['received_qty' => '4.00001']))->assertSessionHasErrors('items.0.received_qty');
        InventoryBatch::creating(fn (): bool => false);
        try {
            $this->post($route, $this->payload())->assertSessionHasErrors('items');
        } finally {
            Event::forget('eloquent.creating: '.InventoryBatch::class);
        }
        $this->assertNull($this->order->fresh()->receipt_history);
        $this->assertSame('0.0000', $this->line->fresh()->received_qty);
        $this->assertSame(0, Inventory::forLaboratory($this->lab->id)->count());
        $this->assertSame(0, InventoryTransaction::forLaboratory($this->lab->id)->count());
        $this->assertSame(0, VAPNonConformity::where('lab_id', $this->lab->id)->count());
    }

    public function test_label_printing_deduplicates_and_rejects_malformed_input_and_a_missing_or_foreign_lot(): void
    {
        $lot = $this->receive();
        $second = $this->receive(['batch_number' => str_repeat('W', 120), 'expiry_date' => null]);
        $labels = fn ($ids) => $this->get(route('printBatchLabels', ['ids' => $ids]));
        $pdf = $labels($second->id.','.$lot->id.','.$second->id)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(2, preg_match_all('~/Type\s*/Page\b~', $pdf->getContent()));
        foreach (['0', '-1', '1,', '1e2', '999999999999999999999', implode(',', range(1, 101)), [$lot->id]] as $invalid) {
            $labels($invalid)->assertUnprocessable();
        }
        $labels($lot->id.','.($second->id + 1))->assertNotFound();
    }

    public function test_low_stock_reports_include_blocked_supply_and_order_handoffs_keep_each_warehouse(): void
    {
        $lot = $this->receive(['expiry_date' => null]);
        $stock = $lot->inventory;
        $stock->update(['min_stock_level' => 1, 'reorder_point' => 2]);
        $destination = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Sala']);
        $additional = Inventory::create([
            'lab_id' => $this->lab->id, 'warehouse_id' => $destination->id, 'item_id' => $this->item->id,
            'qty_available' => '0.0125', 'min_stock_level' => '0.0100', 'reorder_point' => '0.7500', 'status' => 'AVAILABLE',
        ]);
        $path = route('vap-inventory.reports.low-stock');
        $report = $this->get($path)->assertOk();
        $this->assertSame(2, $report->inertiaProps('inventory.total'));
        $this->assertSame('2.1250', $report->inertiaProps('inventory.data.0.qty_available'));
        $this->assertSame('0.0000', $report->inertiaProps("supply.{$stock->id}.usable"));
        $this->assertSame(1, $report->inertiaProps('stats.out_of_stock'));
        $this->assertSame($this->order->id, $report->inertiaProps("supply.{$stock->id}.order_id"));
        $this->assertNull($report->inertiaProps("supply.{$stock->id}.quantity"));
        $this->assertSame(1.4875, $report->inertiaProps("supply.{$additional->id}.quantity"));
        $this->assertSame(1, $this->get($path.'?severity=critical')->assertOk()->inertiaProps('inventory.total'));
        $this->assertSame(1, $this->get($path.'?severity=low')->assertOk()->inertiaProps('inventory.total'));
        $this->post(route('vap-inventory.reports.export'), ['report_type' => 'low_stock', 'format' => 'csv'])
            ->assertOk()->assertSee('INDISPONÍVEL')->assertSee('2.1250')->assertSee('0.0000');

        $this->line->update(['status' => 'CANCELLED']);
        $supply = $this->get($path)->assertOk()->inertiaProps("supply.{$stock->id}");
        $this->assertFalse($supply['pending']);
        $this->assertEquals(4, $supply['quantity']);
        $orders = $this->get(route('vap-inventory.orders.create', ['items' => [
            ['item_id' => $this->item->id, 'warehouse_id' => $destination->id, 'qty' => '1.4875'],
            ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id, 'qty' => '4'],
            ['item_id' => $this->item->id, 'warehouse_id' => $this->warehouse->id],
            ['item_id' => $this->item->id, 'warehouse_id' => 9999999],
        ]]))->assertOk()->inertiaProps('prefill');
        $this->assertSame([$destination->id, $this->warehouse->id], array_column($orders, 'warehouse_id'));
        $this->assertSame(['1.4875', '4'], array_column($orders, 'quantity'));
    }

    public function test_expiry_report_and_all_three_downloads_follow_live_lots_in_the_active_warehouse(): void
    {
        $lot = $this->receive(['batch_number' => '=Q-007', 'expiry_date' => today()->toDateString()]);
        $this->consume($lot)->assertOk();
        $held = $this->receive(['batch_number' => 'OUT-101', 'expiry_date' => today()->subDay()->toDateString()]);
        $screen = $this->get(route('vap-inventory.items.reagents.expiry'))->assertOk();
        $this->assertSame(1, $screen->inertiaProps('lotSummary.soon'));
        $this->assertSame(1, $screen->inertiaProps('lotSummary.held'));
        $this->assertSame(1, $screen->inertiaProps('lotSummary.expired'));
        $this->assertSame([$held->id, $lot->id], array_column($screen->inertiaProps('lotPreview'), 'id'));
        $single = $this->get(route('vap-inventory.items.reagents.expiry', ['search' => 'out-101', 'warehouse_id' => $this->warehouse->id]))
            ->assertOk();
        $this->assertSame(1, $single->inertiaProps('lotSummary.active'));
        $this->assertSame([$held->id], array_column($single->inertiaProps('lotPreview'), 'id'));
        $this->assertSame($lot->id, $this->get(route('vap-inventory.lots.index', ['reagents' => 1, 'state' => 'soon']))
            ->assertOk()->inertiaProps('lots.data.0.id'));

        $url = route('vap-inventory.analytics.report');
        $query = ['reportType' => 'expiry', 'warehouseId' => $this->warehouse->id];
        $csv = $this->post($url, $query + ['format' => 'csv'])->assertOk()->getContent();
        $this->assertStringContainsString("'=Q-007 #".$lot->id, $csv);
        $this->assertStringContainsString('OUT-101 #'.$held->id, $csv);
        $this->post($url, $query + ['search' => 'out-101', 'format' => 'csv'])->assertOk()->assertSee('OUT-101')->assertDontSee('=Q-007');
        $this->post($url, $query + ['search' => 'BATCH:'.$lot->id, 'format' => 'csv'])->assertOk()->assertSee('=Q-007')->assertDontSee('OUT-101');
        $this->assertStringContainsString('Vence hoje', $csv);
        $this->assertStringContainsString('Vencido', $csv);
        $this->assertStringContainsString('Quarentena', $csv);
        $this->assertLessThan(strpos($csv, '=Q-007'), strpos($csv, 'OUT-101'));
        $pdf = $this->post($url, $query + ['format' => 'pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $file = $this->post($url, $query + ['format' => 'excel'])->assertOk();
        $book = IOFactory::load($file->baseResponse->getFile()->getPathname());
        $sheet = $book->getActiveSheet();
        $this->assertSame(3, $sheet->getHighestDataRow());
        $this->assertSame('=Q-007 #'.$lot->id, $sheet->getCell('C3')->getValue());
        $this->assertSame('s', $sheet->getCell('C3')->getDataType());
        $this->assertEquals(2, $sheet->getCell('E3')->getValue());
        $book->disconnectWorksheets();

        $other = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Outro']);
        $this->post($url, [...$query, 'warehouseId' => $other->id, 'format' => 'csv'])->assertOk()->assertDontSee('OUT-101');
        $empty = $this->get(route('vap-inventory.items.reagents.expiry', ['warehouse_id' => $other->id]))->assertOk();
        $this->assertSame(0, $empty->inertiaProps('lotSummary.active'));
        $this->assertSame([], $empty->inertiaProps('lotPreview'));
        $this->post($url, ['reportType' => 'consumption', 'format' => 'csv'])->assertOk()->assertSee('0.125')->assertSee('=Q-007');
        $this->post($url, ['reportType' => 'stock', 'format' => 'csv'])->assertOk()->assertSee('4.125')->assertSee('2.125');
        $this->post($url, ['reportType' => 'comprehensive', 'format' => 'csv'])->assertOk()->assertSee('0.125')->assertSee('2026-12-11');
        $this->postJson($url, $query + ['format' => 'csv', 'startDate' => '2026-01-03', 'endDate' => '2026-01-02'])
            ->assertUnprocessable()->assertJsonValidationErrors('endDate');
    }

    public function test_monitoring_uses_warehouse_consumption_and_usable_balance_while_valuation_stays_physical(): void
    {
        $lot = $this->receive(['expiry_date' => today()->toDateString()]);
        $lot->inventory->update(['reorder_point' => '3.5000', 'min_stock_level' => '2.1250']);
        $this->consume($lot)->assertOk();
        $this->receive(['batch_number' => 'EX-03', 'expiry_date' => today()->subDay()->toDateString()]);
        $other = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Anexo']);
        ReagentConsumption::create(['lab_id' => $this->lab->id, 'reagent_id' => $this->item->id, 'reagent_name' => $this->item->name,
            'warehouse_id' => $other->id, 'quantity_used' => '9.0000', 'date' => today()->toDateString(), 'used_at' => now()]);
        $read = fn () => $this->getJson(route('vap-inventory.analytics.data', ['warehouseId' => $this->warehouse->id,
            'categoryId' => $this->item->category_id]))->assertOk();
        $read()->assertJsonPath('metrics.totalConsumption', 0.125)->assertJsonPath('metrics.total_items', 1)
            ->assertJsonPath('metrics.reviewPositions', 1)->assertJsonPath('metrics.usageRecords', 1)->assertJsonPath('metrics.monthlyRecords', 1)
            ->assertJsonPath('metrics.recordsChange', null)->assertJsonPath('metrics.recordsPerDay', 0.03)
            ->assertJsonPath('topReagents.0.unit', $this->item->unit->code)
            ->assertJsonPath('metrics.reorderAlerts', 1)->assertJsonPath('metrics.criticalAlerts', 0)
            ->assertJsonPath('metrics.expiringAlerts', 1)->assertJsonPath('metrics.lotSummary.expired', 1)
            ->assertJsonPath('metrics.lotSummary.held', 1)->assertJsonPath('metrics.inventoryValue', 49.5)
            ->assertJsonPath('stockDistribution.0.quantity', 4.125)->assertJsonPath('consumptionHistory.0.current_stock', '2.0000')
            ->assertJsonPath('consumptionHistory.0.days_remaining', 112)->assertJsonPath('consumptionHistory.0.batch.id', $lot->id);
        $this->getJson(route('vap-inventory.analytics.summary'))->assertOk()->assertJsonPath('toOrder', 1);
        $this->travel(1)->days();
        $read()->assertJsonPath('metrics.reorderAlerts', 0)->assertJsonPath('metrics.criticalAlerts', 1)
            ->assertJsonPath('metrics.expiringAlerts', 0)->assertJsonPath('metrics.lotSummary.expired', 2)
            ->assertJsonPath('consumptionHistory.0.days_remaining', 0)->assertJsonPath('metrics.inventoryValue', 49.5);
        $this->getJson(route('vap-inventory.analytics.summary'))->assertOk()->assertJsonPath('critical', 1)->assertJsonPath('toOrder', 0);
        $this->getJson(route('vap-inventory.analytics.realtime', ['warehouseId' => $other->id]))->assertOk()
            ->assertJsonPath('metrics.lotSummary.active', 0)->assertJsonPath('metrics.total_items', 0);
    }

    public function test_procurement_from_a_filtered_dashboard_only_drafts_the_selected_warehouse_and_category(): void
    {
        $lot = $this->receive(['received_qty' => '5.0000']);
        $lot->inventory->update(['min_stock_level' => 6, 'reorder_point' => 8]);
        $second = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Anexo']);
        Inventory::create(['lab_id' => $this->lab->id, 'warehouse_id' => $second->id, 'item_id' => $this->item->id,
            'qty_available' => 0, 'min_stock_level' => 3, 'reorder_point' => 4, 'status' => 'AVAILABLE']);
        $url = route('vap-inventory.analytics.restock');
        $this->post($url, ['categoryId' => $this->item->category_id + 1])->assertRedirect()->assertSessionHas('toast.type', 'info');
        $this->post($url, ['warehouseId' => $second->id])->assertRedirect()->assertSessionHas('toast.type', 'success');
        $only = InventoryOrderDetail::where('item_id', $this->item->id)->where('id', '<>', $this->line->id)->sole();
        $this->assertSame($second->id, $only->warehouse_id);
        $this->assertSame('9.0000', $only->qty);
        $this->post($url, ['warehouseId' => $second->id])->assertRedirect()->assertSessionHas('toast.type', 'info');
        $this->postJson($url, ['warehouseId' => -5])->assertUnprocessable();
    }

    public function test_quality_agenda_prioritises_expired_and_held_lots_within_the_readers_scope(): void
    {
        $soon = $this->receive(['expiry_date' => today()->addDays(45)->toDateString()]);
        $held = $this->receive(['batch_number' => 'V-200', 'expiry_date' => today()->addDays(46)->toDateString(),
            'quarantine' => true, 'inspection' => 'Conferir documentação.']);
        $expired = $this->receive(['batch_number' => 'V-100', 'received_qty' => '0.7500', 'expiry_date' => today()->subDay()->toDateString()]);
        $agenda = fn () => collect(app(QualityAgenda::class)->items($this->actor, $this->lab->id))->where('tool', 'inventory')->values();
        $alerts = $agenda();
        $this->assertSame([
            route('vap-inventory.lots.show', $expired), route('vap-inventory.lots.show', $held), route('vap-inventory.lots.show', $soon),
        ], $alerts->pluck('url')->all());
        $this->assertSame([today()->subDay()->toDateString(), null, today()->addDays(45)->toDateString()], $alerts->pluck('due')->all());
        $this->assertStringContainsString('Vencido', $alerts[0]['note']);
        $this->assertStringContainsString('Quarentena', $alerts[1]['note']);
        $this->post(route('vap-inventory.lots.control', $held), $this->decision($held, 'release'))->assertSessionHasNoErrors();
        $this->post(route('vap-inventory.lots.control', $expired), $this->decision($expired, 'withdraw'))->assertSessionHasNoErrors();
        $this->assertSame([$soon->batch_number.' · #'.$soon->id], $agenda()->pluck('reference')->all());
        $this->actor->removeRole('admin');
        $this->actor->givePermissionTo(Permission::findOrCreate('view_inventory', 'web'));
        $this->assertEmpty($agenda());
        $this->actor->givePermissionTo(Permission::findOrCreate('view_iitems', 'web'));
        $this->assertCount(1, $agenda());
    }

    public function test_designated_consumables_use_the_same_lot_ledger_and_require_material_access_even_when_reversing(): void
    {
        $this->item->category->update(['name' => 'Consumíveis de limpeza']);
        $lot = $this->receive(['expiry_date' => null]);
        $this->assertSame('released', $lot->release_state);
        $this->assertTrue($this->detail($lot)['permissions']['consume']);
        $this->assertTrue($this->get(route('vap-inventory.items.show', $this->item))->assertOk()->inertiaProps('isConsumable'));
        $this->actor->removeRole('admin');
        foreach (['add_reagent_consumption', 'delete_reagent_consumption', 'view_inventory'] as $name) {
            $this->actor->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $choices = fn () => $this->get(route('vap-inventory.reagents.consumption.create'))->assertOk()->inertiaProps('reagents');
        $this->assertEmpty($choices());
        $this->consume($lot, ['used_by' => 'A'])->assertForbidden();
        $this->actor->givePermissionTo(Permission::findOrCreate('view_iitems', 'web'));
        $this->assertSame([$this->item->id], array_column($choices(), 'id'));
        $this->consume($lot)->assertOk();
        $record = ReagentConsumption::where('batch_id', $lot->id)->sole();
        $this->assertSame('2.0000', $lot->fresh()->qty_remaining);
        $this->assertSame('Consumo de consumível', InventoryTransaction::findOrFail($record->inventory_transaction_id)->reason);
        $report = $this->get(route('vap-inventory.reports.consumption', ['item_id' => $this->item->id]))->assertOk();
        $this->assertSame([$this->item->id], array_column($report->inertiaProps('items'), 'id'));
        $this->assertSame([0.125], $report->inertiaProps('charts.daily_consumption.series.0.data'));
        $this->assertSame($this->item->unit->code, $report->inertiaProps('stats.single_unit'));
        $this->assertSame('2.0000', $this->get(route('vap-inventory.reagents.consumption.show', $record))->assertOk()->inertiaProps('available'));
        $this->actor->givePermissionTo(Permission::findOrCreate('edit_inventory', 'web'));
        $this->post(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'hold'))->assertSessionHasNoErrors();
        $detail = $this->get(route('vap-inventory.reagents.consumption.show', $record))->assertOk();
        $this->assertSame('0.0000', $detail->inertiaProps('available'));
        $this->assertSame('2.0000', $detail->inertiaProps('consumption.item.inventory.0.qty_available'));
        $this->actor->revokePermissionTo('view_iitems');
        $this->post(route('vap-inventory.reagents.consumption.reverse', $record))->assertForbidden();
        $this->actor->givePermissionTo('view_iitems');
        $this->post(route('vap-inventory.reagents.consumption.reverse', $record))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
        $this->assertSame('held', $lot->fresh()->release_state);
        $this->assertFalse($this->detail($lot)['permissions']['consume']);
    }

    public function test_a_reagent_can_also_be_issued_from_its_own_item_address(): void
    {
        $batch = $this->receive();
        $this->post(route('vap-inventory.items.reagents.consume', $this->item), [
            'warehouse_id' => $this->warehouse->id, 'used_by' => 'Analista', 'batch_id' => $batch->id, 'quantity_used' => '0.1250', 'date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0.125, (float) ReagentConsumption::query()->where('reagent_id', $this->item->id)->sole()->quantity_used);
    }

    public function test_non_consumable_materials_and_equipment_cannot_be_issued_as_consumables(): void
    {
        $lot = $this->receive();
        foreach (['material' => 'Outros materiais', 'equipment' => 'Consumíveis para equipamentos'] as $kind => $name) {
            $category = ItemCategory::create(['name' => $name, 'inventory_type' => $kind]);
            $other = InventoryItem::create(['lab_id' => $this->lab->id, 'name' => $name, 'category_id' => $category->id, 'unit_id' => $this->item->unit_id]);
            $this->assertFalse($other->category->isConsumablesCategory());
            $this->assertFalse(InventoryItem::whereKey($other)->forConsumption($this->actor)->exists());
        }
        $this->item->category->update(['name' => 'Outros materiais']);
        $this->consume($lot)->assertUnprocessable()->assertJsonValidationErrors('reagent_id');
        $this->assertSame('2.1250', $lot->fresh()->qty_remaining);
    }

    public function test_consumption_totals_keep_different_units_separate_and_rank_frequent_uses(): void
    {
        $lot = $this->receive();
        $this->consume($lot)->assertOk();
        $this->consume($lot, ['quantity_used' => '0.0125'])->assertOk();
        $view = fn () => $this->get(route('vap-inventory.reagents.consumption.index'))->assertOk();
        $this->assertSame($this->item->unit->code, $view()->inertiaProps('stats.single_unit'));
        $unit = InventoryUnit::create(['code' => 'p-'.fake()->numerify('######'), 'description' => 'Pacotes']);
        $item = InventoryItem::create(['lab_id' => $this->lab->id, 'name' => 'Pacotes', 'unit_id' => $unit->id, 'category_id' => $this->item->category_id]);
        ReagentConsumption::create(['lab_id' => $this->lab->id, 'reagent_id' => $item->id, 'reagent_name' => $item->name,
            'warehouse_id' => $this->warehouse->id, 'quantity_used' => '25.0000', 'used_by' => 'Assistente',
            'date' => today()->subDay()->toDateString(), 'used_at' => today()->subDay()]);
        $index = $view();
        $this->assertNull($index->inertiaProps('stats.single_unit'));
        $this->assertSame(3, $index->inertiaProps('stats.total_uses'));
        $this->assertSame('Analista', $index->inertiaProps('stats.most_active_user.used_by'));
        $this->assertSame(2, $index->inertiaProps('stats.busiest_day.usage_count'));
        $this->assertSame($this->item->id, $index->inertiaProps('stats.most_frequent_item.reagent_id'));
        $this->assertSame([$this->item->unit->code, $unit->code], array_column($index->inertiaProps('summaryByItem'), 'unit'));
        $report = $this->get(route('vap-inventory.reports.consumption'))->assertOk();
        $this->assertNull($report->inertiaProps('stats.single_unit'));
        $this->assertNull($report->inertiaProps('charts.daily_consumption'));
        $this->assertSame([2, 1], $report->inertiaProps('charts.item_records.series.0.data'));
        $this->assertSame([1, 2], $report->inertiaProps('charts.daily_records.series.0.data'));
        $this->assertSame($index->inertiaProps('summaryByItem'), $report->inertiaProps('summaryByItem'));
        $this->assertSame('Analista', $report->inertiaProps('stats.most_active_user.used_by'));
        $this->assertSame(2, $report->inertiaProps('stats.busiest_day.usage_count'));
        $this->assertSame($this->item->id, $report->inertiaProps('stats.most_frequent_item.reagent_id'));
    }

    public function test_lot_ledger_and_consumption_drill_down_match_scans_transferred_units_and_exports(): void
    {
        $lot = $this->receive(['batch_number' => 'L-31']);
        $other = $this->receive(['batch_number' => 'L-32']);
        $this->consume($lot)->assertOk();
        $this->consume($other, ['used_by' => 'B'])->assertOk();
        $second = InventoryItemWarehouse::create(['lab_id' => $this->lab->id, 'name' => 'Segundo']);
        $this->post(route('vap-inventory.transfers.store'), ['source_id' => $this->warehouse->id, 'destination_id' => $second->id,
            'batch_id' => $lot->id, 'item_id' => $this->item->id, 'qty' => '1.0000', 'sent_date' => today()->toDateString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $sent = InventoryItemTransfer::where('batch_id', $lot->id)->sole();
        $this->post(route('vap-inventory.transfers.receive', $sent), [
            'received_date' => today()->toDateString(), 'actual_qty' => '1.0000',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $child = $sent->fresh()->destinationBatch;
        $this->consume($child, ['warehouse_id' => $second->id])->assertOk();
        $this->assertTrue($this->detail($lot)['permissions']['ledger']);
        $ledger = fn (array $scope) => $this->get(route('vap-inventory.reports.stock-movement', $scope))->assertOk();
        foreach ([['batch_id' => $lot->id], ['search' => 'BATCH:'.$lot->id]] as $filter) {
            $rows = $ledger($filter);
            $this->assertSame(3, $rows->inertiaProps('transactions.total'));
            $this->assertSame(3, $rows->inertiaProps('stats.total_transactions'));
            $this->assertSame('L-31', $rows->inertiaProps('transactions.data.0.batch.batch_number'));
            $this->assertSame($this->item->unit->code, $rows->inertiaProps('transactions.data.0.unit'));
        }
        $this->assertSame(5, $ledger(['origin_id' => $lot->id])->inertiaProps('transactions.total'));
        $this->assertSame(5, $ledger(['search' => 'l-31'])->inertiaProps('transactions.total'));
        $this->assertSame(0, $ledger(['batch_id' => $lot->id, 'warehouse_id' => $second->id])->inertiaProps('transactions.total'));
        $export = ['report_type' => 'stock_movement', 'filters' => ['origin_id' => $lot->id]];
        $this->post(route('vap-inventory.reports.export'), $export + ['format' => 'csv'])->assertOk()
            ->assertSee('L-31 #'.$lot->id)->assertSee('L-31 #'.$child->id)->assertDontSee('L-32');
        $file = $this->post(route('vap-inventory.reports.export'), $export + ['format' => 'excel'])->assertOk();
        $book = IOFactory::load($file->baseResponse->getFile()->getPathname());
        $this->assertSame(6, $book->getActiveSheet()->getHighestDataRow());
        $this->assertSame('Lote', $book->getActiveSheet()->getCell('K1')->getValue());
        $book->disconnectWorksheets();
        $consumption = fn (array $scope) => $this->get(route('vap-inventory.reagents.consumption.index', $scope))->assertOk();
        $this->assertSame(2, $consumption(['origin_id' => $lot->id])->inertiaProps('stats.total_uses'));
        $this->assertSame(1, $consumption(['search' => 'BATCH:'.$child->id])->inertiaProps('consumptions.total'));

        $this->actor->removeRole('admin');
        $this->actor->givePermissionTo(Permission::findOrCreate('view_itransactions', 'web'));
        $this->actor->givePermissionTo(Permission::findOrCreate('view_iitems', 'web'));
        $this->assertNull($ledger([])->inertiaProps('transactions.data.0.batch'));
        $this->assertSame(0, $ledger(['search' => 'L-31'])->inertiaProps('transactions.total'));
        $this->post(route('vap-inventory.reports.export'), $export + ['format' => 'csv'])->assertForbidden();
        $this->actor->givePermissionTo(Permission::findOrCreate('view_inventory', 'web'));
        $this->get(route('vap-inventory.reagents.consumption.index', ['equipment_id' => 1]))->assertForbidden();
        $this->get(route('vap-inventory.reports.consumption', ['equipment_id' => 1]))->assertForbidden();
        $this->post(route('vap-inventory.reports.export'), ['filters' => ['equipment_id' => 1], 'format' => 'csv', 'report_type' => 'consumption'])->assertForbidden();
    }

    public function test_inventory_notices_and_private_channels_require_current_permission_and_the_source_laboratory(): void
    {
        Notification::fake();
        $lot = $this->receive();
        $this->consume($lot)->assertOk();
        $usage = ReagentConsumption::where('batch_id', $lot->id)->sole();
        $stock = InventoryTransaction::findOrFail($usage->inventory_transaction_id);
        $peerLab = VAPLab::factory()->create();
        $local = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $peer = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert([
            ['lab_id' => $this->lab->id, 'user_id' => $local->id],
            ['lab_id' => $peerLab->id, 'user_id' => $peer->id],
        ]);
        foreach (['view_inventory', 'view_iorders'] as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            $local->givePermissionTo($permission);
            $peer->givePermissionTo($permission);
        }
        $this->order->refresh();
        $update = new InventoryOrderUpdatedEvent($this->order);
        $delivery = new OrderDeliveredEvent($this->actor, $this->order);
        $movement = new StockUpdated($stock);
        $consumption = new ReagentConsumed($usage);
        $listener = app(SendOperationalEventNotification::class);
        $listener->handle($update);
        $listener->handle($delivery);
        $listener->handle($movement);
        $listener->handle($consumption);
        Notification::assertNotSentTo($peer, OperationalNotification::class);
        Notification::assertNotSentTo($this->actor, OperationalNotification::class);
        $notices = Notification::sent($local, OperationalNotification::class)->keyBy('payload.key');
        $this->assertCount(4, $notices);
        foreach ($notices as $notice) {
            $this->assertSame($this->lab->id, $notice->payload['context']['lab_id']);
            $this->assertTrue($notice->shouldSend($local, 'database'));
            $this->assertFalse($notice->shouldSend($peer, 'database'));
        }
        $this->assertSame('recebido parcialmente', $notices['inventory.order.updated']->payload['context']['status']);
        $this->assertSame(route('vap-inventory.orders.show', $this->order), $notices['inventory.order.updated']->payload['context']['order_url']);
        $this->assertSame(route('vap-inventory.lots.show', $lot), $notices['inventory.stock.updated']->payload['context']['inventory_url']);
        $this->assertSame(route('vap-inventory.reagents.consumption.show', $usage), $notices['inventory.reagent.consumed']->payload['context']['inventory_url']);

        $channels = Broadcast::connection()->getChannels();
        $this->assertFalse($channels->has('inventory'));
        $inventory = $channels->get('inventory.{labId}');
        $order = $channels->get('orders.{orderId}');
        $this->assertTrue($inventory($local, (string) $this->lab->id));
        $this->assertFalse($inventory($peer, (string) $this->lab->id));
        $this->assertFalse($inventory($local, $this->lab->id.'-extra'));
        $this->assertFalse($order($local, (string) $this->order->id));
        $this->assertTrue($order($this->actor, (string) $this->order->id));
        $this->assertFalse($order($this->actor, $this->order->id.'-extra'));
        $this->assertCount(2, $update->broadcastOn());
        $this->assertSame('private-inventory.'.$this->lab->id, $movement->broadcastOn()->name);
        $this->assertSame($movement->broadcastOn()->name, $consumption->broadcastOn()->name);
        $local->revokePermissionTo('view_inventory');
        $this->assertFalse($inventory($local, (string) $this->lab->id));
        $this->assertFalse($notices['inventory.stock.updated']->shouldSend($local, 'database'));
        $this->assertTrue($notices['inventory.order.updated']->shouldSend($local, 'database'));
        DB::table('lab_user')->where('lab_id', $this->lab->id)->whereIn('user_id', [$local->id, $this->actor->id])->delete();
        $this->assertFalse($notices['inventory.order.updated']->shouldSend($local, 'database'));
        $this->assertFalse($order($this->actor, (string) $this->order->id));
        $this->assertSame([], $update->broadcastOn());
        $this->assertSame([], $delivery->broadcastOn());
    }

    public function test_quick_stock_changes_and_minimum_notices_use_only_available_quantity(): void
    {
        Notification::fake();
        $local = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $local->id]);
        $local->givePermissionTo(Permission::findOrCreate('view_inventory', 'web'));
        $lot = $this->receive(['quarantine' => true, 'inspection' => 'Verificação de entrega']);
        $balance = $lot->inventory;
        $balance->update(['min_stock_level' => 2, 'reorder_point' => 3]);
        $this->post(route('inventory.increment', $balance), ['qty' => '2.5000'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('2.5000', session('toast.message'));
        $this->post(route('inventory.decrement', $balance), ['qty' => '0.6255'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('1.8745', session('toast.message'));
        $this->assertSame('3.9995', $balance->fresh()->qty_available);
        $edit = $this->get(route('vap-inventory.items.edit', $this->item))->assertOk();
        $this->assertSame('3.9995', $edit->inertiaProps('item.inventory.0.qty_available'));
        $this->assertSame('1.8745', $edit->inertiaProps('item.inventory.0.usable_quantity'));
        Notification::assertSentTo($local, OperationalNotification::class, fn (OperationalNotification $notice): bool => $notice->payload['key'] === 'inventory.low_stock' && $notice->payload['context']['quantity'] === '1.8745'
            && $notice->payload['context']['lab_id'] === $this->lab->id);
    }

    public function test_material_use_can_be_set_without_renaming_a_category_and_new_consumptions_cannot_target_equipment(): void
    {
        $category = ItemCategory::create(['name' => 'Embalagens '.fake()->uuid(), 'inventory_type' => 'material']);
        $equipment = ItemCategory::create(['name' => 'Reagentes e equipamento '.fake()->uuid(), 'inventory_type' => 'equipment']);
        $payload = ['name' => 'Documentos de controlo', 'category_id' => $category->id, 'unit_id' => $this->item->unit_id,
            'consumption_mode' => 'consumable', 'warehouses' => [['id' => $this->warehouse->id, 'qty_available' => '2.5000']]];
        $this->postJson(route('vap-inventory.items.store'), [...$payload, 'consumption_mode' => 'invalid'])->assertJsonValidationErrors('consumption_mode');
        $this->postJson(route('vap-inventory.items.store'), [...$payload, 'category_id' => $equipment->id])->assertJsonValidationErrors('consumption_mode');
        $this->post(route('vap-inventory.items.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $created = InventoryItem::forLaboratory($this->lab->id)->where('name', $payload['name'])->sole();
        $this->assertSame('consumable', $created->consumption_mode);
        $category->update(['name' => 'Reagentes '.fake()->uuid()]);
        $this->assertFalse($created->fresh()->is_reagent);
        $this->assertTrue($created->fresh()->isConsumable());
        $this->assertFalse(InventoryItem::reagents()->whereKey($created)->exists());
        $this->getJson(route('vap-inventory.items.lookup', ['q' => $created->name]))
            ->assertOk()->assertJsonPath('0.id', $created->id)->assertJsonPath('0.is_reagent', false);
        $choices = $this->get(route('vap-inventory.reagents.consumption.create'))->assertOk()->inertiaProps('reagents');
        $this->assertContains($created->id, array_column($choices, 'id'));
        $use = ['warehouse_id' => $this->warehouse->id, 'quantity_used' => '0.5000', 'used_by' => 'Técnico', 'date' => today()->toDateString()];
        $this->postJson(route('vap-inventory.reagents.consume', $created), $use)->assertOk();
        $this->get(route('vap-inventory.items.edit', $created))->assertOk()->assertInertia(fn ($page) => $page
            ->where('materialUse', 'consumable')->where('identityLocks.consumption_mode', true));
        unset($payload['warehouses']);
        $this->putJson(route('vap-inventory.items.update', $created), [...$payload, 'consumption_mode' => 'stock'])->assertJsonValidationErrors('consumption_mode');
        $this->assertSame('consumable', $created->fresh()->materialUse());

        $instrument = InventoryItem::create(['lab_id' => $this->lab->id, 'name' => 'Equipamento de controlo', 'category_id' => $equipment->id,
            'unit_id' => $this->item->unit_id]);
        Inventory::create(['lab_id' => $this->lab->id, 'item_id' => $instrument->id, 'warehouse_id' => $this->warehouse->id, 'qty_available' => '5.0000']);
        $this->postJson(route('vap-inventory.reagents.consume', $instrument), $use)->assertJsonValidationErrors('reagent_id');
        $this->assertSame('5.0000', $instrument->inventory()->sole()->qty_available);
    }

    public function test_existing_stock_becomes_a_reagent_only_after_undated_received_lots_are_protected(): void
    {
        $this->item->category->update(['name' => 'Materiais '.fake()->uuid()]);
        $lot = $this->receive(['expiry_date' => null]);
        $this->assertSame('released', $lot->release_state);
        $url = route('vap-inventory.items.update', $this->item);
        $data = $this->item->only('name', 'category_id', 'unit_id') + ['consumption_mode' => 'reagent'];
        $this->putJson($url, $data)->assertJsonValidationErrors('consumption_mode');
        $this->post(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'hold'))->assertSessionHasNoErrors();
        $this->put($url, $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->item->fresh()->is_reagent);
        $this->assertTrue(InventoryItem::reagents()->whereKey($this->item)->exists());
        $this->getJson(route('vap-inventory.items.lookup', ['q' => $this->item->code]))
            ->assertOk()->assertJsonPath('0.id', $this->item->id)->assertJsonPath('0.is_reagent', true);
        $this->assertFalse($this->detail($lot)['permissions']['consume']);
        $this->post(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release'))->assertSessionHasErrors('expiry_date');
        $this->post(route('vap-inventory.lots.control', $lot), $this->decision($lot, 'release') + ['expiry_date' => today()->addDays(3)->toDateString()])->assertSessionHasNoErrors();
        $this->assertTrue($this->detail($lot)['permissions']['consume']);
        $this->putJson($url, [...$data, 'consumption_mode' => 'consumable'])->assertJsonValidationErrors('consumption_mode');
        $this->assertSame('held', $this->receive(['batch_number' => 'Segunda entrega', 'expiry_date' => null])->release_state);
        $this->get(route('vap-inventory.items.reagents.expiry'))->assertOk()->assertInertia(fn ($page) => $page->where('lotSummary.active', 2));
    }

    public function test_opening_reagent_stock_needs_a_date_and_only_the_identified_portion_becomes_usable(): void
    {
        $this->post(route('vap-inventory.items.store'), [
            'name' => 'Novo material', 'category_id' => $this->item->category_id,
            'unit_id' => $this->item->unit_id, 'consumption_mode' => 'reagent',
            'warehouses' => [['id' => $this->warehouse->id, 'qty_available' => '1.1255', 'min_stock_level' => 1, 'reorder_point' => 2]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->item = InventoryItem::forLaboratory($this->lab->id)->where('name', 'Novo material')->sole();
        $position = $this->item->inventory()->sole();
        $balance = fn (): string => Inventory::whereKey($position)->selectRaw(InventoryAvailability::usableSql().' as usable')->first()->usable;
        $network = fn (): string => DB::query()->fromSub(app(LabNetworkStock::class)->rows([$this->lab->id]), 'locations')
            ->where('position_id', $position->id)->sum('available_quantity');
        $this->assertSame('0.0000', $balance());
        $this->assertSame('0.0000', $network());
        $this->assertSame('0.0000', InventoryAvailability::describe($position, $this->item)->usable_quantity);
        $this->assertSame('Sem saldo disponível', $position->stock_status_label);
        $this->assertNotNull($position->loose_issue_block);
        $this->post(route('vap-inventory.lots.register', $position), [
            'batch_number' => 'LOTE-A', 'reason' => 'Identificação na abertura', 'expected_loose' => '1.1255',
            'quantity' => '0.6255', 'expiry_date' => today()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $lot = $position->batches()->sole();
        $this->assertSame('0.6255', $balance());
        $this->assertSame('0.6255', $network());
        $this->assertSame('0.6255', InventoryAvailability::describe($position->fresh(), $this->item)->usable_quantity);
        $this->assertTrue($this->detail($lot)['permissions']['consume']);
        $this->consume($lot, ['batch_id' => null])->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        $this->consume($lot)->assertOk();
        $this->assertSame('0.5005', $balance());
        $this->assertSame('1.0005', $position->fresh()->qty_available);
        $this->travel(1)->day();
        $this->assertSame('0.0000', $balance());
        $this->assertSame('0.0000', $network());
    }
}
