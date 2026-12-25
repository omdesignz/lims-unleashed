<?php

namespace Tests\Feature;

use App\Enums\Orders\InventoryOrderItemStatus;
use App\Enums\Orders\InventoryOrderTrackingStatus;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InventoryRestockOrderTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
        $this->buyer = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        foreach (['view_inventory', 'view_iorders', 'add_iorders', 'edit_iorders'] as $permission) {
            $this->buyer->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $this->buyer->id]);
        $this->actingAs($this->buyer)->withSession(['active_lab_id' => $this->lab->id]);
    }

    public function test_low_stock_becomes_one_pending_order_per_supplier(): void
    {
        $supplier = $this->supplier('USD');
        $acid = $this->position($supplier, available: '2', minimum: '5', item: ['last_purchase_price' => 12.5, 'standard_cost' => 99]);
        $gloves = $this->position($supplier, available: '0', minimum: '0.5', item: ['standard_cost' => 4]);
        $filters = $this->position($this->supplier(null), available: '0', minimum: '0');
        $this->position($supplier, available: '6', minimum: '5');
        $this->position($supplier, available: '0', minimum: '5', lab: VAPLab::factory()->create());

        $this->assertSame('success', $this->restock()['type']);

        $orders = $this->orders();
        $this->assertCount(2, $orders);
        $order = $orders->firstWhere('supplier_id', $supplier->id);
        $this->assertSame(InventoryOrderTrackingStatus::PENDING, $order->status);
        $this->assertSame($this->buyer->id, (int) $order->user_id);
        $this->assertSame('USD', $order->currency);
        $this->assertSame([InventoryOrderItemStatus::PENDING], $order->items->pluck('status')->unique()->all());

        // Enough to reach three times the minimum, at the last price paid or the standard cost.
        $lines = $order->items->keyBy('item_id');
        $this->assertCount(2, $lines);
        $this->assertSame(['13.0000', '12.5000', $acid->warehouse_id], [$lines[$acid->item_id]->qty, $lines[$acid->item_id]->unit_price, $lines[$acid->item_id]->warehouse_id]);
        $this->assertSame(['1.5000', '4.0000'], [$lines[$gloves->item_id]->qty, $lines[$gloves->item_id]->unit_price]);
        $this->assertSame('168.5000', $order->total_amount);

        $other = $orders->firstWhere('supplier_id', '!=', $supplier->id);
        $this->assertSame(['AOA', $filters->item_id, '1.0000'], [$other->currency, $other->items->sole()->item_id, $other->items->sole()->qty]);

        // The order opens and can be edited like any other that awaits a decision.
        $this->get(route('vap-inventory.orders.show', $order))->assertOk();
        $this->get(route('vap-inventory.orders.edit', $order))->assertOk();
    }

    public function test_what_is_already_on_an_open_order_is_not_ordered_again(): void
    {
        $this->position($this->supplier());
        $this->assertSame('success', $this->restock()['type']);

        $this->assertSame('info', $this->restock()['type']);
        $this->assertCount(1, $this->orders());

        // Once that order is cancelled, the stock is still low and can be ordered.
        $this->orders()->sole()->update(['status' => InventoryOrderTrackingStatus::CANCELLED]);
        $this->assertSame('success', $this->restock()['type']);
        $this->assertCount(2, $this->orders());
    }

    #[DataProvider('blockingAssessments')]
    public function test_a_blocked_supplier_is_left_out_and_named(string $status, string $risk, bool $approved): void
    {
        $blocked = $this->supplier();
        InventorySupplierAssessment::factory()->create([
            'lab_id' => $this->lab->id, 'inventory_item_supplier_id' => $blocked->id, 'assessed_by_user_id' => $this->buyer->id,
            'status' => $status, 'risk_level' => $risk, 'approved_supplier' => $approved,
        ]);
        $this->position($blocked);
        $this->assertStringContainsString($blocked->name, $this->restock()['message']);
        $this->assertCount(0, $this->orders());

        $allowed = $this->supplier();
        $this->position($allowed);
        $toast = $this->restock();
        $this->assertSame('warning', $toast['type']);
        $this->assertStringContainsString($blocked->name, $toast['message']);
        $this->assertSame($allowed->id, (int) $this->orders()->sole()->supplier_id);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function blockingAssessments(): array
    {
        return [
            'rejected' => ['rejected', 'low', false],
            'suspended' => ['suspended', 'low', true],
            'critical risk without approval' => ['conditional', 'critical', false],
        ];
    }

    public function test_items_that_cannot_be_ordered_are_left_out_and_named(): void
    {
        $supplier = $this->supplier();
        $withoutSupplier = $this->position(null)->item;
        $withoutUnit = $this->position($supplier, item: ['unit_id' => null])->item;
        $this->position($supplier)->item->delete();
        $this->position($supplier)->warehouse->delete();

        $this->assertLeftOut([$withoutSupplier, $withoutUnit], $this->restock());
        $this->assertCount(0, $this->orders());

        $ready = $this->position($supplier);
        $this->assertLeftOut([$withoutSupplier, $withoutUnit], $this->restock());
        $this->assertSame($ready->item_id, $this->orders()->sole()->items->sole()->item_id);
    }

    public function test_nobody_orders_on_behalf_of_someone_else(): void
    {
        $this->position($this->supplier());

        $this->withSession(['impersonate' => $this->buyer->id])->post(route('vap-inventory.analytics.restock'))->assertForbidden();
        $this->assertCount(0, $this->orders());
    }

    /** @return array{type: string, title: string, message: string} What the page tells the person. */
    private function restock(): array
    {
        $this->from(route('vap-inventory.analytics.index'))->post(route('vap-inventory.analytics.restock'))
            ->assertRedirect(route('vap-inventory.analytics.index'));

        return session('toast');
    }

    /**
     * @param  list<InventoryItem>  $items
     * @param  array{type: string, title: string, message: string}  $toast
     */
    private function assertLeftOut(array $items, array $toast): void
    {
        $this->assertSame('warning', $toast['type']);
        foreach ($items as $item) {
            $this->assertStringContainsString($item->name, $toast['message']);
        }
    }

    /** @return Collection<int, InventoryOrder> */
    private function orders(): Collection
    {
        return InventoryOrder::forLaboratory($this->lab->id)->with('items')->orderBy('id')->get();
    }

    private function supplier(?string $currency = 'AOA'): InventoryItemSupplier
    {
        return InventoryItemSupplier::query()->create(['name' => 'Fornecedor '.fake()->unique()->numerify('######'), 'currency' => $currency]);
    }

    /** @param array<string, mixed> $item */
    private function position(?InventoryItemSupplier $supplier, string $available = '1', string $minimum = '5', array $item = [], ?VAPLab $lab = null): Inventory
    {
        $labId = ($lab ?? $this->lab)->id;

        return Inventory::query()->create([
            'lab_id' => $labId, 'qty_available' => $available, 'min_stock_level' => $minimum,
            'warehouse_id' => InventoryItemWarehouse::query()->forceCreate(['name' => fake()->uuid(), 'lab_id' => $labId])->id,
            'item_id' => InventoryItem::query()->create($item + [
                'lab_id' => $labId, 'name' => 'Artigo '.fake()->unique()->numerify('######'), 'code' => fake()->uuid(), 'supplier_id' => $supplier?->id,
                'category_id' => ItemCategory::query()->create(['name' => fake()->uuid(), 'inventory_type' => 'material'])->id,
                'unit_id' => InventoryUnit::query()->create(['code' => fake()->unique()->bothify('U-######'), 'description' => 'Mililitro'])->id,
            ])->id,
        ]);
    }

    public function test_restock_leaves_out_out_of_scope_and_overdue_conditional_suppliers_and_retains_the_current_decision(): void
    {
        $restricted = $this->supplier();
        $late = $this->supplier();
        $eligible = $this->supplier();
        $values = [
            'lab_id' => $this->lab->id, 'assessed_by_user_id' => $this->buyer->id, 'phase' => 'decided',
            'status' => 'approved', 'approved_supplier' => true, 'risk_level' => 'medium', 'assessment_date' => today()->subWeek(),
            'supply_scopes' => ['supply'], 'next_review_at' => today()->addMonth(),
        ];
        InventorySupplierAssessment::factory()->create([...$values, 'inventory_item_supplier_id' => $restricted->id, 'supply_scopes' => ['maintenance']]);
        InventorySupplierAssessment::factory()->create([...$values, 'inventory_item_supplier_id' => $late->id,
            'status' => 'conditional', 'approved_supplier' => false, 'action_state' => 'verification', 'follow_up_due_at' => today()->subDay()]);
        $decision = InventorySupplierAssessment::factory()->create([...$values, 'inventory_item_supplier_id' => $eligible->id]);
        foreach ([$restricted, $late, $eligible] as $supplier) {
            $this->position($supplier);
        }
        $toast = $this->restock();
        $this->assertSame('warning', $toast['type']);
        $this->assertStringContainsString($restricted->name, $toast['message']);
        $this->assertStringContainsString($late->name, $toast['message']);
        $this->assertSame($decision->id, $this->orders()->sole()->supplier_decision['assessment']['id']);
    }
}
