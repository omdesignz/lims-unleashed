<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Inventory;
use App\Models\InventoryBatch;
use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryNeed;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPLabel;
use App\Models\VAPLabelTemplate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InventoryPageAccessTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->lab = VAPLab::factory()->create();
    }

    /** Every address of these areas is tried, so one added later without a check fails here. */
    #[DataProvider('areas')]
    public function test_a_member_without_inventory_permissions_is_refused_everywhere(string $prefix, int $addresses): void
    {
        $owner = $this->member([]);
        $models = [
            'need' => $this->need($owner)->id, 'label' => $this->label($owner)->id,
            'label_template' => $this->template()->id, 'labelTemplate' => $this->template()->id,
        ];
        $this->actingAs($this->member(['view_samples']));
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn (RegisteredRoute $route): bool => str_starts_with((string) $route->getName(), $prefix));

        $this->assertGreaterThanOrEqual($addresses, $routes->count());
        $answers = $routes->mapWithKeys(fn (RegisteredRoute $route): array => [$route->getName() => $this->json(
            $route->methods()[0],
            route($route->getName(), array_intersect_key($models, array_flip($route->parameterNames()))),
        )->status()]);
        $this->assertSame([], $answers->reject(fn (int $status): bool => $status === 403)->all());
    }

    /** @return array<string, array{string, int}> */
    public static function areas(): array
    {
        return [
            'analytics' => ['vap-inventory.analytics.', 7],
            'needs' => ['vap-inventory.needs.', 8],
            'labels' => ['vap_labels.', 24],
        ];
    }

    public function test_batch_labels_and_lookups_need_the_stock_permission(): void
    {
        $batch = $this->batch();

        $this->actingAs($this->member(['view_samples']));
        $this->getJson(route('inventory.batches.lookup', $batch))->assertForbidden();
        $this->get(route('printBatchLabels', ['ids' => $batch->id]))->assertForbidden();

        $this->actingAs($this->member(['view_inventory']));
        $this->getJson(route('inventory.batches.lookup', $batch))->assertOk()->assertJsonPath('id', $batch->id);
        $this->get(route('printBatchLabels', ['ids' => $batch->id]))->assertOk();
    }

    public function test_draft_orders_are_only_created_by_someone_who_may_order(): void
    {
        $this->actingAs($this->member(['view_inventory']));
        $this->get(route('vap-inventory.analytics.index'))->assertOk();
        $this->getJson(route('vap-inventory.analytics.data'))->assertOk();
        $this->post(route('vap-inventory.analytics.restock'))->assertForbidden();

        // Nothing is low here, so the one who may order is told so.
        $this->actingAs($this->member(['view_inventory', 'add_iorders']));
        $this->post(route('vap-inventory.analytics.restock'))->assertRedirect()->assertSessionHas('toast.type', 'info');
    }

    #[DataProvider('inventoryReaders')]
    public function test_whoever_reads_some_of_the_inventory_still_prints_labels_and_asks_for_stock(string $permission): void
    {
        $item = $this->item();
        $department = Department::query()->create(['name' => 'Química']);
        $colleague = $this->need($this->member([]));
        $person = $this->member([$permission]);
        $label = $this->label($person);
        $this->actingAs($person);

        $this->get(route('vap_labels.labels.index'))->assertOk();
        $this->get(route('vap_labels.labels.show', $label))->assertOk();

        $this->get(route('vap-inventory.needs.create'))->assertOk();
        $this->post(route('vap-inventory.needs.store'), [
            'department_id' => $department->id, 'items' => [['inventory_item_id' => $item->id, 'quantity_requested' => 2]],
        ])->assertSessionHasNoErrors();
        $own = InventoryNeed::query()->where('requested_by_id', $person->id)->sole();

        // Their own request can be followed, without the purchasing figures behind it.
        $this->get(route('vap-inventory.needs.show', $own))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('suppliers', [])->where('canApprove', false)->where('canConvertToOrder', false));
        $this->get(route('vap-inventory.needs.pdf', $own))->assertOk();
        $this->get(route('vap-inventory.needs.show', $colleague))->assertForbidden();
        $this->get(route('vap-inventory.needs.pdf', $colleague))->assertForbidden();
        $this->get(route('vap-inventory.needs.index'))->assertForbidden();
    }

    /** @return array<string, array{string}> */
    public static function inventoryReaders(): array
    {
        return ['stock' => ['view_inventory'], 'materials' => ['view_iitems'], 'equipment' => ['view_iequipments']];
    }

    public function test_purchasing_reads_every_need_and_may_ask_for_stock(): void
    {
        $colleague = $this->need($this->member([]));
        $this->actingAs($this->member(['view_iorders']));

        $this->get(route('vap-inventory.needs.index'))->assertOk();
        $this->get(route('vap-inventory.needs.show', $colleague))->assertOk();
        $this->get(route('vap-inventory.needs.create'))->assertOk();
        $this->get(route('vap_labels.labels.index'))->assertForbidden();
        $this->get(route('vap-inventory.analytics.index'))->assertForbidden();
    }

    public function test_the_need_of_another_laboratory_stays_unknown_even_to_who_asked_for_it(): void
    {
        $person = $this->member(['view_iorders']);
        $need = $this->need($person, VAPLab::factory()->create());

        $this->actingAs($person)->get(route('vap-inventory.needs.show', $need))->assertNotFound();
    }

    /** @param list<string> $permissions */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        $this->withSession(['active_lab_id' => $this->lab->id]);

        return $user;
    }

    private function item(): InventoryItem
    {
        return InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Ácido nítrico', 'code' => fake()->uuid(),
            'category_id' => ItemCategory::query()->create(['name' => fake()->uuid(), 'inventory_type' => 'material'])->id,
            'unit_id' => InventoryUnit::query()->create(['code' => fake()->unique()->bothify('U-######'), 'description' => 'Mililitro'])->id,
        ]);
    }

    private function batch(): InventoryBatch
    {
        $position = Inventory::query()->create([
            'lab_id' => $this->lab->id, 'item_id' => $this->item()->id, 'qty_available' => 1, 'min_stock_level' => 5,
            'warehouse_id' => InventoryItemWarehouse::query()->forceCreate(['name' => fake()->uuid(), 'lab_id' => $this->lab->id])->id,
        ]);

        return InventoryBatch::query()->create(['inventory_id' => $position->id, 'batch_number' => 'L-1', 'qty_received' => 1, 'qty_remaining' => 1]);
    }

    private function need(User $requester, ?VAPLab $lab = null): InventoryNeed
    {
        return InventoryNeed::query()->create([
            'lab_id' => ($lab ?? $this->lab)->id, 'department_id' => Department::query()->create(['name' => fake()->uuid()])->id,
            'reference' => fake()->uuid(), 'requested_by_id' => $requester->id, 'status' => 'submitted', 'submitted_at' => now(),
        ]);
    }

    private function label(User $author): VAPLabel
    {
        return VAPLabel::query()->forceCreate([
            'lab_id' => $this->lab->id, 'user_id' => $author->id, 'name' => 'Frasco', 'type' => 'material', 'content' => 'Ácido nítrico',
            'width' => 50, 'height' => 25, 'is_active' => true,
        ]);
    }

    private function template(): VAPLabelTemplate
    {
        return VAPLabelTemplate::query()->forceCreate([
            'lab_id' => $this->lab->id, 'name' => fake()->uuid(), 'category' => 'sample', 'template_data' => ['content' => '{name}'], 'is_active' => true,
        ]);
    }
}
