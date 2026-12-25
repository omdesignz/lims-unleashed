<?php

namespace Tests\Feature;

use App\Models\MethodValidation;
use App\Models\MethodValidationStudy;
use App\Models\UncertaintySource;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\IsolatedPostgresTestCase;

class MethodValidationMigrationTest extends IsolatedPostgresTestCase
{
    public function test_the_upgrade_preserves_existing_methods_and_protects_recorded_plans(): void
    {
        $migration = require database_path('migrations/2026_12_23_094211_extend_method_validation_workflow.php');
        $method = MethodValidation::factory()->create(['status' => MethodValidation::APPROVED]);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('method_validation_studies', 'control_evidence'));
        $this->assertTrue(Schema::hasColumn('method_validation_studies', 'readings'));
        $migration->up();
        $this->assertTrue(Schema::hasColumns('method_validations', ['plan', 'submission', 'approval', 'budget_id']));
        $this->assertTrue(Schema::hasColumns('method_validation_studies', ['material_use_id', 'control_evidence']));
        $this->assertSame('approved', $method->fresh()->status);
        $method->forceFill(['plan_due_at' => today()])->save();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove retained method validation evidence.');
        $migration->down();
    }

    public function test_the_contribution_upgrade_preserves_existing_sources_and_protects_recorded_origins(): void
    {
        $migration = require database_path('migrations/2026_12_23_102245_link_method_studies_to_uncertainty_sources.php');
        $source = UncertaintySource::factory()->quantified(0.5)->create();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('uncertainty_sources', 'method_study_id'));
        $migration->up();
        $this->assertSame(0.5, $source->fresh()->value);
        $this->assertTrue(Schema::hasColumns('uncertainty_sources', ['method_study_id', 'method_snapshot']));
        $this->assertTrue(Schema::hasColumn('uncertainty_budgets', 'approved_studies'));
        $method = MethodValidation::factory()->create(['lab_id' => $source->lab_id]);
        $study = MethodValidationStudy::factory()->create(['validation_id' => $method->id, 'lab_id' => $source->lab_id]);
        $source->forceFill(['method_study_id' => $study->id, 'method_snapshot' => ['study' => $study->id]])->save();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove retained method contributions.');
        $migration->down();
    }
}
