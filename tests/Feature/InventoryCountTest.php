<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryTransaction;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InventoryCountTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private InventoryItemWarehouse $warehouse;

    /** @param list<string> $permissions */
    private function signIn(array $permissions = ['view_iitems', 'edit_inventory']): User
    {
        $this->lab ??= VAPLab::factory()->create();
        $this->warehouse ??= InventoryItemWarehouse::query()->create(['lab_id' => $this->lab->id, 'name' => 'Armazém '.fake()->uuid()]);
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user)->withSession(['active_lab_id' => $this->lab->id]);

        return $user;
    }

    private function stock(string $name, float $quantity, ?InventoryItemWarehouse $warehouse = null): Inventory
    {
        $warehouse ??= $this->warehouse;
        $item = InventoryItem::query()->create([
            'lab_id' => $warehouse->lab_id, 'name' => $name,
            'category_id' => ItemCategory::query()->create(['name' => 'Reagentes '.fake()->uuid(), 'inventory_type' => 'material'])->id,
            'unit_id' => InventoryUnit::query()->create(['code' => 'ct-'.fake()->unique()->numerify('######'), 'description' => 'Count unit'])->id,
        ]);

        return Inventory::query()->create(['item_id' => $item->id, 'warehouse_id' => $warehouse->id,
            'qty_available' => $quantity, 'min_stock_level' => 0, 'reorder_point' => 0, 'status' => 'AVAILABLE']);
    }

    private function batch(Inventory $stock, string $number, float $quantity): InventoryBatch
    {
        return InventoryBatch::query()->create(['inventory_id' => $stock->id, 'batch_number' => $number,
            'qty_received' => $quantity, 'qty_remaining' => $quantity, 'received_date' => now(), 'expiry_date' => now()->addYear()]);
    }

    public function test_the_count_sheet_lists_each_lot_and_what_is_held_outside_them(): void
    {
        $this->signIn();
        $acid = $this->stock('Ácido nítrico', 12.5);
        $lot = $this->batch($acid, 'L-1', 10);
        $this->batch($acid, 'L-vazio', 0);
        $this->stock('Luvas', 40);
        $peer = InventoryItemWarehouse::query()->create(['lab_id' => VAPLab::factory()->create()->id, 'name' => 'Outro laboratório']);
        $this->stock('De outro laboratório', 5, $peer);

        $this->get(route('vap-inventory.count.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('VAPInventory/Count')->has('warehouses', 1)->where('warehouses.0.positions', 2)
            ->where('warehouses.0.last_counted_at', null)->where('lines', []));
        $this->get(route('vap-inventory.count.create', ['warehouse' => $this->warehouse->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('lines', 3)
            ->where('lines', fn ($lines): bool => collect($lines)->map(fn (array $line): array => [$line['item']['name'], $line['batch_id'], $line['expected']])->sortBy(0)->values()->all()
                == collect([['Ácido nítrico', $lot->id, '10.0000'], ['Ácido nítrico', null, '2.5000'], ['Luvas', null, '40.0000']])->sortBy(0)->values()->all()));
        $this->get(route('vap-inventory.count.create', ['warehouse' => $peer->id]))->assertNotFound();
    }

    public function test_a_count_corrects_only_the_balances_that_differ(): void
    {
        $user = $this->signIn();
        $acid = $this->stock('Ácido', 12.5);
        $lot = $this->batch($acid, 'L-1', 10);
        $gloves = $this->stock('Luvas', 40);

        $this->post(route('vap-inventory.count.store'), ['warehouse_id' => $this->warehouse->id, 'lines' => [
            ['inventory_id' => $acid->id, 'batch_id' => null, 'expected' => '2.5', 'counted' => '3'],
            ['inventory_id' => $acid->id, 'batch_id' => $lot->id, 'expected' => '10.0000', 'counted' => '8.25', 'notes' => 'Frasco partido'],
            ['inventory_id' => $gloves->id, 'expected' => '40', 'counted' => '40'],
        ]])->assertRedirect(route('vap-inventory.count.create'))->assertSessionHasNoErrors()
            ->assertSessionHas('success', "Contagem de {$this->warehouse->name} registada: 2 saldos corrigidos.");

        $this->assertSame('8.2500', $lot->fresh()->qty_remaining);
        $this->assertSame('11.2500', $acid->fresh()->qty_available);
        $this->assertSame('40.0000', $gloves->fresh()->qty_available);
        $movements = InventoryTransaction::query()->where('lab_id', $this->lab->id)->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame(['physical_count'], $movements->pluck('reason')->unique()->all());
        $this->assertSame([$user->id], $movements->pluck('user_id')->unique()->all());
        $this->assertStringContainsString('Frasco partido', $movements->first()->notes);
        $this->get(route('vap-inventory.count.create'))->assertInertia(fn (Assert $page) => $page->whereNot('warehouses.0.last_counted_at', null));
    }

    public function test_one_balance_that_moved_meanwhile_stops_the_whole_count(): void
    {
        $this->signIn();
        $first = $this->stock('Primeiro', 5);
        $second = $this->stock('Segundo', 9);

        $this->from(route('vap-inventory.count.create'))->post(route('vap-inventory.count.store'), ['warehouse_id' => $this->warehouse->id, 'lines' => [
            ['inventory_id' => $first->id, 'expected' => '5', 'counted' => '4'],
            ['inventory_id' => $second->id, 'expected' => '10', 'counted' => '10'],
        ]])->assertSessionHasErrors(['lines.1.counted' => 'O saldo mudou para 9 enquanto contava. Confirme a quantidade.']);

        $this->assertSame('5.0000', $first->fresh()->qty_available);
        $this->assertSame(0, InventoryTransaction::query()->where('lab_id', $this->lab->id)->count());
    }

    public function test_a_count_stays_inside_the_laboratory_and_needs_permission(): void
    {
        $this->signIn();
        $stock = $this->stock('Local', 5);
        $peer = InventoryItemWarehouse::query()->create(['lab_id' => VAPLab::factory()->create()->id, 'name' => 'Outro laboratório']);
        $foreign = $this->stock('De fora', 5, $peer);
        $line = ['inventory_id' => $foreign->id, 'expected' => '5', 'counted' => '1'];

        $this->post(route('vap-inventory.count.store'), ['warehouse_id' => $peer->id, 'lines' => [$line]])->assertSessionHasErrors('warehouse_id');
        $this->post(route('vap-inventory.count.store'), ['warehouse_id' => $this->warehouse->id, 'lines' => [$line]])->assertSessionHasErrors('lines.0.counted');
        $this->post(route('vap-inventory.count.store'), ['warehouse_id' => $this->warehouse->id, 'lines' => [[...$line, 'inventory_id' => $stock->id, 'counted' => '-1']]])->assertSessionHasErrors('lines.0.counted');
        $this->assertSame('5.0000', $foreign->fresh()->qty_available);

        $this->signIn(['view_iitems']);
        $this->get(route('vap-inventory.count.create'))->assertForbidden();
        $this->post(route('vap-inventory.count.store'), ['warehouse_id' => $this->warehouse->id, 'lines' => [['inventory_id' => $stock->id, 'expected' => '5', 'counted' => '1']]])->assertForbidden();
        $this->assertSame('5.0000', $stock->fresh()->qty_available);
    }
}
