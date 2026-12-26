<?php

namespace Tests\Feature;

use App\Models\ContractGuide;
use App\Models\ContractGuideItem;
use App\Models\Customer;
use App\Models\InventoryDelivery;
use App\Models\InventoryItem;
use App\Models\InventoryItemLocation;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Matrix;
use App\Models\Message;
use App\Models\PaidService;
use App\Models\Parameter;
use App\Models\Product;
use App\Models\Profile;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The records everything else refers to: they can be archived, restored and corrected, by the right people only. */
class CoreRecordMaintenanceTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = VAPLab::factory()->create();
    }

    /** @return array<string, array{string, class-string<Model>}> */
    public static function records(): array
    {
        return [
            'customers' => ['customers', Customer::class],
            'products' => ['products', Product::class],
            'profiles' => ['profiles', Profile::class],
            'parameters' => ['parameters', Parameter::class],
            'matrixes' => ['matrixes', Matrix::class],
            'paid services' => ['paidservices', PaidService::class],
            'contract guides' => ['contractguides', ContractGuide::class],
        ];
    }

    /** @param class-string<Model> $class */
    #[DataProvider('records')]
    public function test_a_core_record_is_archived_and_restored_only_with_permission(string $prefix, string $class): void
    {
        $record = $class::query()->create($class === ContractGuide::class ? ['guide_no' => 'G-'.Str::random(6)] : ['name' => 'Registo '.Str::random(6)]);
        $selection = ['recordIds' => [$record->id]];

        $this->actingAs($this->member());
        $this->get(route("{$prefix}.destroy", $selection))->assertForbidden();
        $this->get(route("{$prefix}.restore", $selection))->assertForbidden();
        $this->assertNotSoftDeleted($record);

        $this->actingAs($this->member('admin'));
        $this->get(route("{$prefix}.destroy", $selection))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($record);
        $this->get(route("{$prefix}.index", ['filter' => 'trashed']))->assertOk();
        $this->get(route("{$prefix}.restore", $selection))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($record);
        $this->from(route("{$prefix}.index"))->get(route("{$prefix}.destroy"))->assertSessionHasErrors('recordIds');
    }

    public function test_an_item_of_a_contract_guide_is_corrected(): void
    {
        $guide = ContractGuide::query()->create(['guide_no' => 'G-'.Str::random(6)]);
        $item = new ContractGuideItem;
        $item->forceFill(['guide_id' => $guide->id, 'lot' => 'L1'])->save();
        $change = ['id' => $item->id, 'lot' => 'L2', 'bl' => 'BL-9', 'brand' => 'Marca'];

        $this->actingAs($this->member())->put(route('contractguideitems.update', $item->id), $change)->assertForbidden();
        $this->actingAs($this->member('admin'))->put(route('contractguideitems.update', $item->id), $change)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('contract_guide_items', ['id' => $item->id, 'lot' => 'L2', 'bl' => 'BL-9', 'brand' => 'Marca']);
    }

    public function test_a_delivery_is_registered_corrected_archived_and_restored(): void
    {
        $customer = Customer::query()->create(['name' => 'Cliente '.Str::random(6)]);
        $location = InventoryItemLocation::query()->create(['name' => 'Local '.Str::random(6)]);
        $warehouse = InventoryItemWarehouse::query()->create(['lab_id' => $this->lab->id, 'name' => 'Armazém '.Str::random(6), 'location_id' => $location->id]);
        $item = InventoryItem::query()->create(['lab_id' => $this->lab->id, 'name' => 'Frasco '.Str::random(6)]);
        $line = ['item_id' => ['value' => $item->id], 'warehouse_id' => ['value' => $warehouse->id], 'qty' => 2.5, 'expected_date' => '2026-12-20', 'actual_date' => '2026-12-21'];
        $this->actingAs($this->member('admin'));

        $this->post(route('ideliveries.store'), ['sales_date' => '2026-12-19', 'customer_id' => ['value' => $customer->id], 'items' => [$line]])->assertRedirect()->assertSessionHasNoErrors();
        $delivery = InventoryDelivery::query()->where('customer_id', $customer->id)->sole();
        $this->get(route('ideliveries.index', ['search' => '19/12/2026']))->assertOk()->assertSee($customer->name);

        $this->put(route('ideliveries.update', $delivery->id), ['sales_date' => '2026-12-22', 'customer_id' => ['value' => $customer->id], 'items' => [[...$line, 'qty' => 4], [...$line, 'qty' => 1]]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([4.0, 1.0], $delivery->refresh()->items->map(fn (Model $detail): float => (float) $detail->qty)->all());

        $this->get(route('ideliveries.destroy', ['recordIds' => [$delivery->id]]))->assertRedirect();
        $this->assertSoftDeleted($delivery);
        $this->get(route('ideliveries.restore', ['recordIds' => [$delivery->id]]))->assertRedirect();
        $this->assertNotSoftDeleted($delivery);
    }

    public function test_inventory_reference_data_is_kept_through_the_inventory_area(): void
    {
        $this->actingAs($this->member('admin'));
        $mark = 'Zeta'.Str::random(6);
        $location = InventoryItemLocation::query()->create(['name' => 'Local '.$mark]);
        $catalogues = [
            'categories' => [ItemCategory::class, 'category', 'name', ['name' => $mark, 'code' => $mark, 'inventory_type' => 'material']],
            'suppliers' => [InventoryItemSupplier::class, 'supplier', 'name', ['name' => $mark, 'address' => 'Luanda']],
            'units' => [InventoryUnit::class, 'unit', 'code', ['code' => $mark, 'description' => 'Unidade']],
            'warehouses' => [InventoryItemWarehouse::class, 'warehouse', 'name', ['name' => $mark, 'location_id' => $location->id, 'is_refrigerated' => true, 'is_ventilated' => false, 'has_air_exhaustion' => false]],
        ];

        foreach ($catalogues as $name => [$class, $parameter, $key, $values]) {
            $this->post(route("vap-inventory.master.{$name}.store"), $values)->assertRedirect()->assertSessionHasNoErrors();
            $record = $class::query()->where($key, $mark)->sole();
            $this->get(route("vap-inventory.master.{$name}.index"))->assertOk();
            $this->put(route("vap-inventory.master.{$name}.update", [$parameter => $record->id]), [...$values, $key => $mark.'B'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($mark.'B', $record->refresh()->{$key});
            $this->delete(route("vap-inventory.master.{$name}.destroy", [$parameter => $record->id]))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSoftDeleted($record);
        }
    }

    public function test_an_inventory_chart_is_exported_in_portuguese(): void
    {
        $this->actingAs($this->member('admin'));
        foreach (['consumption' => 'Data,Quantidade', 'stock' => 'Categoria,Quantidade', 'monthly' => 'Mês', 'topReagents' => 'Reagente,Consumo'] as $chart => $heading) {
            $csv = $this->post(route('vap-inventory.analytics.export'), ['chartType' => $chart, 'format' => 'csv'])->assertOk()->getContent();
            $this->assertStringContainsString($heading, $csv);
        }
        $this->post(route('vap-inventory.analytics.export'), ['chartType' => 'stock', 'format' => 'pdf'])->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_messages_are_searched_only_by_people_who_may_read_them(): void
    {
        $mark = 'segredo'.Str::random(6);
        Message::query()->create(['sender_id' => User::factory()->create()->id, 'receiver_id' => User::factory()->create()->id, 'message' => "Assunto {$mark}"]);

        $this->actingAs($this->member())->getJson(route('messages.getMessage', ['q' => $mark]))->assertForbidden();
        $this->actingAs($this->member('admin'))->getJson(route('messages.getMessage', ['q' => $mark]))->assertOk()->assertJsonCount(1);
    }

    private function member(?string $role = null): User
    {
        $user = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        if ($role) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }

        return $user;
    }
}
