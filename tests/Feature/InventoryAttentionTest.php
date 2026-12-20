<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryTransaction;
use App\Models\InventoryTransactionType;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Services\InventoryForecast;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryAttentionTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $user;

    private InventoryItemWarehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-10 09:00'));
        $this->lab = VAPLab::factory()->create();
        $this->warehouse = InventoryItemWarehouse::query()->create(['lab_id' => $this->lab->id, 'name' => 'Armazém central']);
        $this->user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $this->user->assignRole(Role::findOrCreate('admin', 'web'));
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->user->id]);
        $this->actingAs($this->user)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function item(string $name, ?float $quantity, float $reorderPoint = 0, array $attributes = [], string $type = 'material'): InventoryItem
    {
        $item = InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => $name,
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => $type === 'material' ? 'Reagentes de atenção' : 'Equipamentos de atenção', 'inventory_type' => $type])->id,
            'unit_id' => InventoryUnit::query()->firstOrCreate(['code' => 'att-un'], ['description' => 'Attention unit'])->id,
            ...$attributes,
        ]);
        if ($quantity !== null) {
            Inventory::query()->create(['item_id' => $item->id, 'warehouse_id' => $this->warehouse->id,
                'qty_available' => $quantity, 'min_stock_level' => $reorderPoint / 2, 'reorder_point' => $reorderPoint, 'status' => 'AVAILABLE']);
        }

        return $item;
    }

    private function move(InventoryItem $item, string $code, float $quantity, string $at, string $notes = ''): void
    {
        $type = InventoryTransactionType::withTrashed()->firstOrCreate(['code' => $code], ['name' => $code]);
        $movement = InventoryTransaction::query()->create(['inventory_id' => $item->inventory()->value('id'), 'user_id' => $this->user->id,
            'warehouse_id' => $this->warehouse->id, 'item_id' => $item->id, 'type_id' => $type->id, 'qty' => $quantity, 'notes' => $notes]);
        InventoryTransaction::query()->whereKey($movement->id)->update(['created_at' => $at]);
    }

    public function test_each_queue_holds_the_items_that_need_that_action(): void
    {
        $this->item('Suficiente', 100, 50);
        $this->item('Baixo', 50, 50);
        $this->item('Esgotado', 0, 50);
        $this->item('Sem posição', null);
        $this->item('Balança vazia', 0, 0, ['next_calibration_date' => '2026-12-01'], 'equipment');
        $this->item('Estufa', 1, 0, ['next_calibration_date' => '2027-01-05'], 'equipment');
        $this->item('Termómetro', 1, 0, ['next_calibration_date' => '2027-06-01'], 'equipment');
        $this->item('Vence no dia', 5, 0, ['reagent_expiry_date' => '2026-12-10']);
        $this->item('Vencido', 5, 0, ['reagent_expiry_date' => '2026-12-09']);
        $lot = $this->item('Lote a vencer', 5);
        InventoryBatch::query()->create(['inventory_id' => $lot->inventory()->value('id'), 'batch_number' => 'L9', 'qty_received' => 5, 'qty_remaining' => 5, 'received_date' => now(), 'expiry_date' => '2027-02-01']);
        $spent = $this->item('Lote gasto', 5);
        InventoryBatch::query()->create(['inventory_id' => $spent->inventory()->value('id'), 'batch_number' => 'L0', 'qty_received' => 5, 'qty_remaining' => 0, 'received_date' => now(), 'expiry_date' => '2026-01-01']);

        foreach ([
            'reorder' => ['Baixo', 'Esgotado'],
            'out' => ['Esgotado', 'Sem posição'],
            'expiring' => ['Lote a vencer', 'Vence no dia'],
            'expired' => ['Vencido'],
            'calibration' => ['Balança vazia', 'Estufa'],
        ] as $attention => $expected) {
            $this->get(route('vap-inventory.items.index', ['attention' => $attention]))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('items.data', fn ($rows): bool => collect($rows)->pluck('name')->sort()->values()->all() === $expected)
                ->where("stats.attention.{$attention}", count($expected)));
        }
        $this->get(route('vap-inventory.items.index', ['attention' => 'calibration', 'inventory_type' => 'material']))->assertInertia(fn (Assert $page) => $page
            ->where('items.data', [])->where('stats.attention.calibration', 0)->where('stats.material_count', 8));
        $this->from('/')->get(route('vap-inventory.items.index', ['attention' => 'tudo']))->assertSessionHasErrors('attention');
    }

    public function test_the_search_ignores_case_and_treats_wildcards_as_text(): void
    {
        $this->item('Ácido a 65%', 1);
        $this->item('Ácido a 65 partes', 1);

        $this->get(route('vap-inventory.items.index', ['search' => 'ácido A 65%']))->assertInertia(fn (Assert $page) => $page
            ->has('items.data', 1)->where('items.data.0.name', 'Ácido a 65%')->where('items.data.0.positions.0.warehouse.name', 'Armazém central'));
    }

    public function test_the_pace_of_use_tells_how_long_the_stock_lasts(): void
    {
        $acid = $this->item('Ácido', 60, 100, ['reorder_qty' => 25]);
        $this->move($acid, 'stock_in', 200, '2026-06-01 08:00');
        $this->move($acid, 'consumption', 500, '2026-08-01 08:00');
        $this->move($acid, 'consumption', 100, '2026-11-10 08:00');
        $this->move($acid, 'consumption_reversal', 20, '2026-11-11 08:00');
        $this->move($acid, 'stock_adjustment_remove', 10, '2026-11-20 08:00');
        $this->move($acid, 'stock_out', 400, '2026-11-21 08:00');
        $fresh = $this->item('Recente', 7);
        $this->move($fresh, 'consumption', 7, '2026-12-09 08:00');
        $idle = $this->item('Parado', 7);

        $use = app(InventoryForecast::class)->dailyUse($this->lab->id, [$acid->id, $fresh->id, $idle->id]);
        $this->assertEqualsWithDelta(1.0, $use[$acid->id], 0.0001);
        $this->assertEqualsWithDelta(0.5, $use[$fresh->id], 0.0001);
        $this->assertArrayNotHasKey($idle->id, $use);

        $this->get(route('vap-inventory.items.index', ['search' => 'Ácido']))->assertInertia(fn (Assert $page) => $page->where('items.data.0.days_left', 60));
        $this->get(route('vap-inventory.items.show', $acid))->assertInertia(fn (Assert $page) => $page
            ->where('forecast.days_left', 60)->where('forecast.suggested_order', 50));
        $this->get(route('vap-inventory.items.show', $idle))->assertInertia(fn (Assert $page) => $page
            ->where('forecast.days_left', null)->where('forecast.suggested_order', null)->where('forecast.history', []));
    }

    public function test_the_balance_is_rebuilt_from_the_movements_and_stops_where_they_stop_explaining_it(): void
    {
        $acid = $this->item('Ácido', 30);
        $this->move($acid, 'stock_in', 50, '2026-12-05 08:00');
        $this->move($acid, 'stock_adjustment_set', 40, '2026-12-07 08:00', 'Contagem física. Saldo anterior: 50.0000; saldo novo: 40.0000.');
        $this->move($acid, 'consumption', 10, '2026-12-09 08:00');

        $history = collect(app(InventoryForecast::class)->balanceHistory($this->lab->id, $acid))->pluck('balance', 'date');
        $this->assertSame(30.0, $history['2026-12-10']);
        $this->assertSame(30.0, $history['2026-12-09']);
        $this->assertSame(40.0, $history['2026-12-08']);
        $this->assertSame(50.0, $history['2026-12-06']);
        $this->assertSame(0.0, $history['2026-12-04']);

        $this->move($acid, 'stock_in', 5, '2026-12-03 08:00');
        $history = collect(app(InventoryForecast::class)->balanceHistory($this->lab->id, $acid))->pluck('balance', 'date');
        $this->assertSame('2026-12-03', $history->keys()->first());
    }

    public function test_low_items_open_a_need_and_an_order_already_filled_in(): void
    {
        $supplier = InventoryItemSupplier::query()->create(['name' => 'Fornecedor habitual']);
        $low = $this->item('Baixo', 20, 50, ['last_purchase_price' => 12.5, 'supplier_id' => $supplier->id]);
        $fixed = $this->item('Com lote económico', 10, 100, ['reorder_qty' => 40]);
        $foreign = InventoryItem::query()->create(['lab_id' => VAPLab::factory()->create()->id, 'name' => 'De fora',
            'category_id' => $low->category_id, 'unit_id' => $low->unit_id]);

        $expected = [
            ['item_id' => $low->id, 'warehouse_id' => $this->warehouse->id, 'supplier_id' => $supplier->id, 'quantity' => '80', 'unit_price' => '12.5'],
            ['item_id' => $fixed->id, 'warehouse_id' => $this->warehouse->id, 'supplier_id' => null, 'quantity' => '120', 'unit_price' => null],
        ];
        $this->get(route('vap-inventory.needs.create', ['items' => [$low->id, $fixed->id, $foreign->id, 'x']]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('prefill', $expected));
        $this->get(route('vap-inventory.orders.create', ['items' => [['item_id' => $low->id, 'qty' => '7.5']]]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('prefill', [[...$expected[0], 'quantity' => '7.5']]));
        $this->get(route('vap-inventory.orders.create', ['item_id' => $fixed->id]))->assertInertia(fn (Assert $page) => $page->where('prefill', [$expected[1]]));
        $this->get(route('vap-inventory.needs.create'))->assertInertia(fn (Assert $page) => $page->where('prefill', []));
    }

    public function test_the_dialogs_return_to_the_page_with_the_new_balance(): void
    {
        $item = $this->item('Ácido nítrico', 10, 4);
        $page = route('vap-inventory.items.show', $item);
        $adjustment = ['warehouse_id' => $this->warehouse->id, 'adjustment_type' => 'remove', 'quantity' => '2.5', 'reason' => 'damaged'];

        $this->from($page)->post(route('vap-inventory.items.adjust-stock', $item), $adjustment)
            ->assertRedirect($page)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->from($page)->post(route('vap-inventory.items.adjust-stock', $item), $adjustment)
            ->assertRedirect($page)->assertSessionHasErrors('quantity');
        $this->from($page)->post(route('vap-inventory.items.adjust-stock', $item), [...$adjustment, 'quantity' => '50'])
            ->assertRedirect($page)->assertSessionHasErrors();
        $this->from($page)->post(route('vap-inventory.reagents.consume', $item), ['warehouse_id' => $this->warehouse->id, 'quantity_used' => '1.5', 'used_by' => 'Analista', 'date' => '2026-12-10'])
            ->assertRedirect($page)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(6.0, (float) $item->inventory()->value('qty_available'));
    }
}
