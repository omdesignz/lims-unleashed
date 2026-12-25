<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryItemWarehouse;
use App\Models\InventoryUnit;
use App\Models\ItemCategory;
use App\Models\ReagentConsumption;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConsumptionReportTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $admin;
    }

    public function test_consumption_report_exposes_chart_payloads(): void
    {
        $user = $this->verifiedAdmin();
        $labId = session('active_lab_id');
        $category = ItemCategory::create(['name' => 'Reagentes', 'inventory_type' => 'material']);
        $warehouse = InventoryItemWarehouse::create(['lab_id' => $labId, 'name' => 'Armazém de reagentes']);
        $consume = function (string $name, array $quantities) use ($labId, $category, $warehouse): InventoryItem {
            $unit = InventoryUnit::create(['code' => 'u-'.fake()->unique()->numerify('######'), 'description' => $name]);
            $item = InventoryItem::create(['lab_id' => $labId, 'name' => $name, 'unit_id' => $unit->id, 'category_id' => $category->id]);
            foreach ($quantities as $quantity) {
                ReagentConsumption::create(['lab_id' => $labId, 'reagent_id' => $item->id, 'reagent_name' => $name,
                    'warehouse_id' => $warehouse->id, 'quantity_used' => $quantity, 'used_by' => 'Analista',
                    'date' => today()->toDateString(), 'used_at' => now()]);
            }

            return $item;
        };
        $acid = $consume('Ácido nítrico', ['0.1250', '0.5000']);
        $consume('Pipetas', ['25.0000']);

        $this->actingAs($user)
            ->get(route('vap-inventory.reports.consumption'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VAPInventory/Reports/Consumption')
                ->where('charts.item_consumption', null)
                ->where('charts.daily_consumption', null)
                ->where('charts.item_records.labels', ['Ácido nítrico', 'Pipetas'])
                ->where('charts.item_records.series.0.name', 'Registos de consumo')
                ->where('charts.item_records.series.0.data', [2, 1])
                ->where('charts.user_records.labels', ['Analista'])
                ->where('charts.user_records.series', [3])
                ->has('charts.daily_records.labels', 1)
                ->where('charts.daily_records.labels.0', fn (string $day): bool => str_starts_with($day, today()->toDateString()))
                ->where('charts.daily_records.series.0.data', [3])
            );

        $this->get(route('vap-inventory.reports.consumption', ['item_id' => $acid->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('charts.item_consumption.labels', ['Ácido nítrico'])
                ->where('charts.item_consumption.series.0.data', [0.625])
                ->has('charts.daily_consumption.labels', 1)
                ->where('charts.daily_consumption.labels.0', fn (string $day): bool => str_starts_with($day, today()->toDateString()))
                ->where('charts.daily_consumption.series.0.data', [0.625])
                ->where('charts.item_records.series.0.data', [2])
            );
    }
}
