<?php

namespace Tests\Feature;

use App\Models\InventoryItemSupplier;
use App\Models\InventoryOrder;
use App\Models\InventorySupplierAssessment;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\IsolatedPostgresTestCase;

class SupplierQualificationMigrationTest extends IsolatedPostgresTestCase
{
    public function test_upgrade_preserves_decisions_and_only_links_exact_same_lab_receipts_and_can_be_reversed(): void
    {
        $workflow = require database_path('migrations/2026_12_22_182551_add_qualification_workflow_to_supplier_assessments.php');
        $receipts = require database_path('migrations/2026_12_22_182552_link_existing_supplier_receipt_non_conformities.php');
        $registration = require database_path('migrations/2026_12_22_184920_add_qualification_required_to_i_suppliers_table.php');
        $registration->down();
        $receipts->down();
        $workflow->down();
        $this->assertFalse(Schema::hasColumn('i_orders', 'supplier_decision'));
        $this->assertFalse(Schema::hasColumn('maintenance_tasks', 'supplier_decision'));
        $this->assertFalse(Schema::hasColumn('v_non_conformities', 'qualification_supplier_id'));
        $this->assertFalse(Schema::hasColumn('inventory_supplier_assessments', 'phase'));

        $lab = VAPLab::factory()->create();
        $peer = VAPLab::factory()->create();
        $actor = User::factory()->create();
        $supplier = InventoryItemSupplier::create(['name' => 'Fornecedor anterior']);
        $order = InventoryOrder::create(['lab_id' => $lab->id, 'supplier_id' => $supplier->id, 'user_id' => $actor->id,
            'order_year' => today()->year, 'date' => today(), 'currency' => 'AOA', 'status' => 'RECEIVED']);
        $id = DB::table('inventory_supplier_assessments')->insertGetId([
            'lab_id' => $lab->id, 'assessment_date' => today(), 'inventory_item_supplier_id' => $supplier->id,
            'status' => 'suspended', 'total_score' => 46, 'approved_supplier' => false,
        ]);
        $valid = json_encode(['order_id' => $order->id, 'supplier_id' => $supplier->id]);
        $rows = [];
        foreach ([[$lab, $valid], [$peer, $valid], [$lab, '{invalid'], [$lab, '[]'], [$lab, json_encode(['order_id' => $order->id, 'supplier_id' => $supplier->id + 1])]] as [$owner, $evidence]) {
            $rows[] = VAPNonConformity::create([
                'lab_id' => $owner->id, 'occurrence_area' => 'procurement_receipt', 'evidence' => $evidence, 'reported_at' => now(),
                'title' => 'Embalagem', 'nc_number' => fake()->uuid(), 'reported_by' => 'Recepção',
                'description' => 'Caixa danificada', 'status' => 'opened', 'severity' => 'medium', 'category' => 'quality',
            ]);
        }
        $before = DB::table('v_non_conformities')->orderBy('id')->get()->all();
        $registration->up();
        $this->assertFalse($supplier->refresh()->qualification_required);
        $workflow->up();
        $receipts->up();
        $receipts->up();
        $legacy = InventorySupplierAssessment::current($lab->id)->sole();
        $this->assertSame($id, $legacy->id);
        $this->assertSame('legacy', $legacy->phase);
        $this->assertSame('suspended', $legacy->status);
        $this->assertSame(46, $legacy->total_score);
        $this->assertSame($rows[0]->id, VAPNonConformity::whereNotNull('qualification_supplier_id')->sole()->id);
        $this->assertSame($order->id, $rows[0]->refresh()->supplier_order_id);
        $this->assertNull($rows[0]->supplier_assessment_id);
        $receipts->down();
        $this->assertNull($rows[0]->refresh()->qualification_supplier_id);
        $registration->down();
        $workflow->down();
        $this->assertEquals($before, DB::table('v_non_conformities')->orderBy('id')->get()->all());
    }
}
