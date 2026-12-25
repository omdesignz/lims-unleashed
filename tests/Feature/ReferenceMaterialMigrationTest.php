<?php

namespace Tests\Feature;

use App\Models\ReferenceMaterialCertificate;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\IsolatedPostgresTestCase;

class ReferenceMaterialMigrationTest extends IsolatedPostgresTestCase
{
    public function test_restore_reapply_and_refusal_to_lose_a_retained_certificate(): void
    {
        $migration = require database_path('migrations/2026_12_22_234143_add_reference_materials_to_inventory.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('reference_material_certificates'));
        $this->assertFalse(Schema::hasColumn('i_inventory_batches', 'material_certificate_id'));
        $this->assertTrue(Schema::hasColumn('reagent_consumption', 'sample_entry_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumns('i_inventory_batches', ['is_reference_material', 'material_released_on', 'material_certificate_id']));
        $this->assertTrue(Schema::hasColumn('reagent_consumption', 'material_certificate_id'));
        $this->assertTrue(Schema::hasColumn('calibration_trace_uses', 'material_certificate_id'));
        $certificate = ReferenceMaterialCertificate::factory()->create();
        $this->assertSame($certificate->id, $certificate->batch->fresh()->material_certificate_id);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove retained reference material records.');
        $migration->down();
    }
}
