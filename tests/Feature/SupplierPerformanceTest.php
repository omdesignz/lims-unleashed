<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\InventoryItemSupplier;
use App\Models\InventoryItemWarehouse;
use App\Models\InventorySupplierAssessment;
use App\Models\InventoryUnit;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Support\SupplierPerformance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SupplierPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private VAPLab $lab;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-19 10:00:00'));
        $this->lab = VAPLab::factory()->create();
        $this->operator = $this->member('Edson Quiala', ['view_isuppliers']);
        Notification::fake();
        $this->actingAs($this->operator)->withSession(['active_lab_id' => $this->lab->id]);
    }

    /** @param list<string> $permissions */
    private function member(string $name, array $permissions = []): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $this->lab->id, 'user_id' => $user->id]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function supplier(string $name): InventoryItemSupplier
    {
        return InventoryItemSupplier::query()->create(['name' => $name, 'address' => 'Luanda', 'currency' => 'AOA']);
    }

    private function delivery(InventoryItemSupplier $supplier, ?string $expected, string $actual, ?int $labId = null): void
    {
        $labId ??= $this->lab->id;
        $unit = InventoryUnit::query()->create(['code' => fake()->unique()->bothify('UN-########'), 'description' => 'Unidade']);
        $item = InventoryItem::query()->create(['lab_id' => $labId, 'unit_id' => $unit->id, 'name' => 'Reagente', 'code' => fake()->unique()->bothify('SP-########')]);
        $warehouse = InventoryItemWarehouse::query()->create(['lab_id' => $labId, 'name' => fake()->unique()->bothify('Armazém ####')]);
        $order = DB::table('i_orders')->insertGetId([
            'lab_id' => $labId, 'supplier_id' => $supplier->id, 'user_id' => $this->operator->id, 'date' => '2026-01-01', 'status' => 'RECEIVED',
            'seq' => (string) fake()->unique()->numberBetween(1, 999999), 'order_year' => '2026', 'currency' => 'AOA', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('i_order_details')->insert([
            'lab_id' => $labId, 'order_id' => $order, 'item_id' => $item->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'received_qty' => 5,
            'status' => 'RECEIVED', 'currency' => 'AOA', 'unit_price' => 1, 'expected_date' => $expected, 'actual_date' => $actual, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function receptionProblem(InventoryItemSupplier $supplier): void
    {
        VAPNonConformity::query()->create([
            'lab_id' => $this->lab->id, 'nc_number' => fake()->unique()->bothify('NC-SUP-########'), 'title' => 'Frascos partidos', 'description' => 'Frascos partidos',
            'reported_by' => 'Edson', 'reported_at' => now(), 'status' => 'opened', 'severity' => 'medium', 'category' => 'quality',
            'occurrence_area' => 'procurement_receipt', 'evidence' => json_encode(['order_id' => 1, 'supplier_id' => $supplier->id]),
        ]);
    }

    public function test_the_orders_of_the_last_year_propose_a_score(): void
    {
        $supplier = $this->supplier('LabQuímica');
        $this->delivery($supplier, '2026-11-10', '2026-11-10');
        $this->delivery($supplier, '2026-11-10', '2026-11-09');
        $this->delivery($supplier, '2026-11-10', '2026-11-08');
        $this->delivery($supplier, '2026-11-10', '2026-11-20');
        $this->delivery($supplier, '2025-11-10', '2025-11-20');
        $this->delivery($supplier, '2026-11-10', '2026-11-20', VAPLab::factory()->create()->id);
        $this->receptionProblem($supplier);

        $this->assertSame([
            'deliveries' => 4, 'on_time' => 3, 'on_time_rate' => 75, 'deviations' => 1, 'rejected_lots' => 0, 'delivery_score' => 3, 'quality_score' => 2,
        ], app(SupplierPerformance::class)->bySupplier($this->lab->id)[$supplier->id]);
    }

    public function test_too_few_deliveries_propose_nothing(): void
    {
        $supplier = $this->supplier('Frio & Transporte');
        $this->delivery($supplier, '2026-11-10', '2026-11-10');
        $undated = $this->supplier('Sem prazo');
        foreach (range(1, 3) as $ignored) {
            $this->delivery($undated, null, '2026-11-10');
        }

        $performance = app(SupplierPerformance::class)->bySupplier($this->lab->id);
        $this->assertNull($performance[$supplier->id]['delivery_score']);
        $this->assertNull($performance[$supplier->id]['quality_score']);
        $this->assertSame(100, $performance[$supplier->id]['on_time_rate']);
        $this->assertNull($performance[$undated->id]['on_time_rate']);
        $this->assertNull($performance[$undated->id]['delivery_score']);
        $this->assertSame(5, $performance[$undated->id]['quality_score']);
    }

    public function test_the_page_sends_calendar_days_and_the_evidence_of_each_supplier(): void
    {
        $supplier = $this->supplier('Calibra');
        $this->delivery($supplier, '2026-11-10', '2026-11-10');
        InventorySupplierAssessment::query()->create([
            'lab_id' => $this->lab->id, 'inventory_item_supplier_id' => $supplier->id, 'assessed_by_user_id' => $this->operator->id,
            'assessment_date' => '2026-12-01', 'next_review_at' => '2027-06-01', 'status' => 'approved', 'risk_level' => 'low', 'total_score' => 80, 'is_active' => true,
        ]);

        $this->get(route('supplier-assessments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('assessments.0.assessment_date', '2026-12-01')
            ->where('assessments.0.next_review_at', '2027-06-01')
            ->where('assessments.0.supplier.name', 'Calibra')
            ->where("performance.{$supplier->id}.deliveries", 1));

        $this->actingAs($this->member('Sem permissão'));
        $this->get(route('supplier-assessments.index'))->assertForbidden();
    }
}
