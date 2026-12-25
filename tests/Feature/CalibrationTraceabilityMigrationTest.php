<?php

namespace Tests\Feature;

use App\Models\CalibrationCertificate;
use App\Models\CalibrationJob;
use App\Models\CalibrationStandard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\IsolatedPostgresTestCase;

class CalibrationTraceabilityMigrationTest extends IsolatedPostgresTestCase
{
    public function test_upgrade_preserves_signed_versions_and_only_backfills_unambiguous_same_lab_references(): void
    {
        $migration = require database_path('migrations/2026_12_22_165315_add_metrological_traceability_to_calibration_records.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('calibration_jobs', 'reference_snapshot'));
        $this->assertFalse(Schema::hasColumn('calibration_standard_certificates', 'decision'));
        $this->assertFalse(Schema::hasTable('calibration_trace_issues'));
        $job = CalibrationJob::factory()->create();
        $standard = CalibrationStandard::factory()->certified()->create(['lab_id' => $job->lab_id]);
        $old = $standard->certificates()->sole();
        $new = CalibrationStandard::factory()->certified()->create(['lab_id' => $job->lab_id])->certificates()->sole();
        $foreign = CalibrationStandard::factory()->certified()->create()->certificates()->sole();
        $job->standardCertificates()->sync([$new->id]);
        $day = today()->subDays(3)->toDateString();
        $original = CalibrationCertificate::factory()->create([
            'calibration_job_id' => $job->id, 'status' => 'replaced',
            'payload' => ['job' => ['calibrated_at' => $day], 'standards' => [
                ['certificate' => ['id' => $old->id]], ['certificate' => ['id' => $old->id]],
                ['certificate' => ['id' => $foreign->id]], ['certificate' => ['number' => $new->number]],
            ]],
        ]);
        $current = CalibrationCertificate::factory()->create([
            'calibration_job_id' => $job->id, 'replaces_id' => $original->id, 'version' => 1,
            'payload' => ['standards' => [['certificate' => ['id' => $new->id]]]],
        ]);
        $unidentified = CalibrationCertificate::factory()->create(['payload' => ['standards' => null]]);
        $before = DB::table('calibration_certificates')->orderBy('id')->get()->all();

        $migration->up();

        $this->assertEquals($before, DB::table('calibration_certificates')->orderBy('id')->get()->all());
        $this->assertTrue($original->refresh()->isIntact());
        $this->assertTrue($current->refresh()->isIntact());
        $this->assertSame('legacy', $old->refresh()->decision);
        $this->assertNull($old->chain_snapshot);
        $this->assertDatabaseCount('calibration_trace_uses', 2);
        $this->assertDatabaseHas('calibration_trace_uses', [
            'reference_id' => $old->id, 'issued_id' => $original->id, 'lab_id' => $job->lab_id, 'used_on' => $day,
        ]);
        $this->assertDatabaseHas('calibration_trace_uses', [
            'reference_id' => $new->id, 'issued_id' => $current->id, 'lab_id' => $job->lab_id, 'used_on' => $current->issued_at->toDateString(),
        ]);
        $this->assertDatabaseMissing('calibration_trace_uses', ['issued_id' => $unidentified->id]);
        $this->assertSame([$new->id], $job->standardCertificates()->get()->modelKeys());
    }
}
