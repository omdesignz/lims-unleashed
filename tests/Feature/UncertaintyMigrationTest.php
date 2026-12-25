<?php

namespace Tests\Feature;

use App\Models\UncertaintyBudget;
use App\Models\UncertaintySource;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\IsolatedPostgresTestCase;

class UncertaintyMigrationTest extends IsolatedPostgresTestCase
{
    public function test_a_round_trip_preserves_earlier_figures_and_retains_new_decisions(): void
    {
        $budgets = require database_path('migrations/2026_12_23_154356_extend_uncertainty_budget_workflow.php');
        $results = require database_path('migrations/2026_12_23_154357_link_approved_uncertainty_to_results.php');
        $units = require database_path('migrations/2026_12_23_164552_add_input_units_to_uncertainty_sources.php');
        $source = UncertaintySource::factory()->quantified(0.125)->create();
        $budget = UncertaintyBudget::factory()->create(['lab_id' => $source->lab_id]);
        $units->down();
        $previousSource = $source->fresh()->revision();
        $results->down();
        $budgets->down();
        $this->assertFalse(Schema::hasColumn('uncertainty_budgets', 'approval'));
        $this->assertFalse(Schema::hasColumn('results', 'uncertainty_snapshot'));
        $previousRevision = $budget->fresh()->revision();
        $budgets->up();
        $results->up();
        $units->up();
        $this->assertTrue(Schema::hasColumns('uncertainty_sources', ['input_unit', 'output_unit']));
        $this->assertSame($previousSource, $source->fresh()->revision());
        $this->assertTrue(Schema::hasColumns('results', ['uncertainty_snapshot', 'uncertainty_budget_id']));
        $this->assertTrue(Schema::hasColumns('uncertainty_sources', ['control_snapshot', 'readings_per_result']));
        $this->assertSame(0.125, $source->fresh()->value);
        $this->assertSame($previousRevision, $budget->fresh()->revision());
        $budget->forceFill(['sources_version' => 1])->save();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot remove retained uncertainty budget evidence.');
        $budgets->down();
    }
}
