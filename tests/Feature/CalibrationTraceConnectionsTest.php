<?php

namespace Tests\Feature;

use App\Models\CalibrationStandard;
use App\Models\CalibrationStandardCertificate;
use App\Models\CalibrationTraceIssue;
use App\Models\CollectionProduct;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\LabCode;
use App\Models\MaintenanceCategory;
use App\Models\Result;
use App\Models\Sample;
use App\Models\VAPSampleEntry;
use App\Services\CalibrationTraceUsage;
use App\Services\InternalQualityControlReview;
use App\Settings\GeneralSettings;
use App\Support\CalibrationReferences;
use App\Support\EquipmentMetrologyGate;
use App\Support\EquipmentStatus;
use App\Support\QualityAgenda;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class CalibrationTraceConnectionsTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected setupQuality;
    }

    private InventoryItem $instrument;

    private CalibrationStandardCertificate $certificate;

    protected function setUp(): void
    {
        $this->setupQuality();
        foreach (['view_calibrations', 'approve_calibrations', 'manage_calibration_resources', 'view_iequipments', 'edit_iequipments',
            'view_maintenance_tasks', 'add_maintenance_tasks', 'edit_maintenance_tasks'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->instrument = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id])->item;
        $this->certificate = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
    }

    private function alert(?CalibrationStandardCertificate $certificate = null): CalibrationTraceIssue
    {
        $cert = $certificate ?? $this->certificate;
        $this->postJson(route('calibration.trace.alert', $cert), [
            'context_lab_id' => $this->lab->id, 'revision' => $cert->revision(), 'reason' => 'Rever os valores do certificado recebido.',
            'owner_id' => $this->operator->id, 'due_on' => today()->addWeek()->toDateString(),
        ])->assertRedirect();

        return $cert->issues()->sole();
    }

    private function follow(CalibrationTraceIssue $issue, string $operation, array $values = []): TestResponse
    {
        return $this->postJson(route('calibration.trace.work', $issue), [
            'context_lab_id' => $this->lab->id, 'revision' => $issue->fresh()->revision(), 'operation' => $operation,
            'assessment' => 'Revista a validade dos resultados afectados.', 'disposition' => 'reinstate',
            'verification' => 'Verificada a confirmação do emissor e revistos todos os registos.', ...$values,
        ]);
    }

    private function useOnLot(VAPSampleEntry $entry, array $changes = []): TestResponse
    {
        return $this->postJson(route('calibration.trace.lot', $entry), [
            'context_lab_id' => $this->lab->id, 'revision' => $this->gate($entry)['revision'],
            'reference_ids' => [$this->certificate->id], 'purpose' => 'Controlo da massa', 'used_on' => today()->toDateString(),
            ...$changes,
        ]);
    }

    private function lot(array $attributes = []): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create($attributes + [
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL', 'name' => 'Lote interno de controlo',
            'client_submitted_info' => ['request_origin' => 'internal', 'qc_release' => ['decision' => 'released']],
        ]);
    }

    /** @return array<string,mixed> */
    private function gate(VAPSampleEntry $entry): array
    {
        return app(InternalQualityControlReview::class)->inspect($entry->fresh(), auth()->user())['gate'];
    }

    /** @param array<string,mixed> $values */
    private function intervene(string $op, array $values = []): TestResponse
    {
        $item = $this->instrument->fresh();

        return $this->postJson(route('vap-inventory.equipment.work', $item), [
            'operation' => $op, 'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'context_lab_id' => $this->lab->id, 'reason' => 'Confirmar o desvio antes do uso.', ...$values,
        ]);
    }

    private function release(): void
    {
        $this->intervene('verify', [
            'reference' => 'IT-02', 'verified_on' => today()->toDateString(), 'verification_due_on' => today()->addMonth()->toDateString(),
            'checks' => [['kind' => 'observation', 'label' => 'Sem danos', 'observation' => 'Conforme', 'outcome' => 'pass']],
        ])->assertRedirect();
        $this->intervene('release', ['reason' => 'Uso autorizado após ajuste.', 'impact_assessment' => 'Revistos os resultados do período.'])->assertRedirect();
    }

    public function test_a_suspect_reference_stops_lot_release_and_requires_both_reviews_even_after_reopening(): void
    {
        $lot = $this->lot(['received_at' => today()->subDay()]);
        $other = $this->lot();
        $this->useOnLot($lot, ['used_on' => today()->subDays(2)->toDateString()])->assertJsonValidationErrors('used_on');
        $this->useOnLot($lot)->assertRedirect();
        $this->useOnLot($lot)->assertJsonValidationErrors('reference_ids');
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->assertSame('released', $other->fresh()->qualityControlDecision());
        $this->assertSame($this->certificate->number, $this->gate($lot)['traceability'][0]['number']);
        $issue = $this->alert();
        $this->assertSame([$lot->id], $issue->affected['lots']);
        $this->assertSame(1, $this->gate($lot)['pending_traceability']);
        $this->assertFalse($this->gate($lot)['can_review']);
        $this->deleteJson(route('vap_samples.samples.destroy', $lot))->assertJsonValidationErrors('sample');
        $this->useOnLot($other)->assertJsonValidationErrors('reference_ids');
        $queue = route('vap_samples.internal_qc', ['stage' => 'deviations']);
        $this->get($queue)->assertOk()->assertInertia(fn (Assert $p) => $p->where('counts.deviations', 1)
            ->where('samples.data.0.pending_traceability', 1)->where('selected.gate.traceability.1.issue', $issue->reference()));
        $draft = fn () => $this->get(route('vap_non_conformities.create', ['calibration_trace' => $issue->id]))->assertOk()->viewData('page')['props']['prefill'];
        $prefill = $draft();
        $this->assertStringContainsString($this->certificate->number, $prefill['title']);
        $source = Arr::only($prefill['source'], ['kind', 'id', 'revision']);
        $case = $this->openCase(['source' => $source]);
        $this->assertSame($case->id, $draft()['source']['existing']['id']);
        $this->postJson(route('vap_non_conformities.store'), $this->payload() + ['source' => $source])->assertJsonValidationErrors('source');
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->assertTrue($this->dossier()['traceability']['blocked']);
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $checks = ['checks' => [$this->assessment($action)]];
        $this->transition('verify', $checks)->assertJsonValidationErrors('transition');
        $this->follow($issue, 'assess', ['disposition' => 'withdraw'])->assertRedirect();
        $this->follow($issue, 'verify')->assertRedirect();
        $this->assertSame('withdrawn', $this->certificate->refresh()->decision);
        $this->assertFalse($this->dossier()['traceability']['blocked']);
        $this->assertSame(1, $this->gate($lot)['pending_traceability']);
        $this->transition('verify', $checks)->assertRedirect();
        $this->assertSame(0, $this->gate($lot)['pending_traceability']);
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->transition('reopen')->assertRedirect();
        $this->assertSame(1, $this->gate($lot)['pending_traceability']);
        $this->actingAs($this->member(['view_samples']))->get($queue)->assertInertia(fn (Assert $p) => $p
            ->where('selected.gate.pending_traceability', 1)->missing('selected.gate.traceability'));
    }

    public function test_a_reference_tied_to_equipment_stops_new_use_and_requires_a_new_service_decision(): void
    {
        $standard = $this->certificate->standard;
        $standard->update(['inventory_item_id' => $this->instrument->id]);
        $problem = fn () => CalibrationReferences::on($this->lab->id, CarbonImmutable::today())->first()['problem'];
        $this->assertNull($problem());
        $issue = $this->alert();
        $this->assertNotNull($problem());
        $this->assertSame('held', $this->instrument->fresh()->equipmentControl->state);
        $this->get(route('vap-inventory.items.show', $this->instrument))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('equipment.traceability.standard.code', $standard->code)->where('equipment.links.0.reference', $issue->reference()));
        $this->get(route('calibration.standards.show', $standard))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('standard.equipment.status.ready', false)->where('certificates.0.issues.0.equipment.0.name', $this->instrument->name));
        $this->intervene('verify', [
            'reference' => 'IT-02', 'verified_on' => today()->toDateString(), 'verification_due_on' => today()->addMonth()->toDateString(),
            'checks' => [['kind' => 'observation', 'label' => 'Sem danos', 'observation' => 'Conforme', 'outcome' => 'pass']],
        ])->assertJsonValidationErrors('operation');
        $this->follow($issue, 'assess')->assertRedirect();
        $this->follow($issue, 'verify')->assertRedirect();
        $this->assertNotNull($problem());
        $this->release();
        $this->assertNull($problem());
        $this->actingAs($this->member(['view_calibrations']))->get(route('calibration.standards.show', $standard))
            ->assertInertia(fn (Assert $p) => $p->where('standard.item', null)->where('certificates.0.issues.0.equipment', []));
    }

    public function test_equipment_calibration_records_exact_versions_and_withdrawal_cannot_be_bypassed(): void
    {
        MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração externa']);
        $item = $this->instrument->fresh();
        $data = [
            'kind' => 'external', 'outcome' => 'passed', 'calibration_date' => today()->toDateString(),
            'next_calibration_date' => today()->addYear()->toDateString(), 'performed_by' => 'Laboratório de metrologia',
            'context_lab_id' => $this->lab->id, 'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'certificate_number' => 'LAB-521', 'reference_ids' => [$this->certificate->id],
        ];
        $url = route('vap-inventory.calibration.record', $item);
        $this->postJson($url, ['reference_ids' => [CalibrationStandardCertificate::factory()->create()->id]] + $data)
            ->assertJsonValidationErrors('reference_ids');
        $this->postJson($url, $data)->assertRedirect();
        $this->get(route('vap-inventory.items.show', $item))->assertInertia(fn (Assert $p) => $p
            ->where('equipment.traceability.references.0.number', $this->certificate->number));
        $issue = $this->alert();
        $this->assertSame('held', $item->fresh()->equipmentControl->state);
        $this->assertCount(1, $issue->affected['tasks']);
        $this->follow($issue, 'assess', ['disposition' => 'withdraw'])->assertRedirect();
        $this->follow($issue, 'verify')->assertJsonValidationErrors('operation');
        $case = $this->openCase();
        $this->follow($issue, 'link', ['non_conformity_id' => $case->id, 'case_revision' => $case->workflow_revision, 'reason' => 'Relatório de investigação.'])->assertRedirect();
        $this->follow($issue, 'verify')->assertRedirect();
        $this->assertNotNull(CalibrationTraceUsage::equipmentProblem($item->fresh()->equipmentControl));
    }

    public function test_quality_agenda_points_to_the_pending_review_the_affected_version_and_only_current_renewals(): void
    {
        $lab = ['lab_id' => $this->lab->id];
        $soon = CalibrationStandard::factory()->certified(['due_at' => today()->addDays(45)])->create($lab);
        $current = $soon->currentCertificate;
        CalibrationStandardCertificate::factory()->create([
            'calibration_standard_id' => $soon->id, 'decision' => 'cancelled', 'calibrated_at' => today(),
        ]);
        $pending = CalibrationStandard::factory()->certified(['decision' => 'pending'])->create($lab);
        $missing = CalibrationStandard::factory()->create($lab);
        CalibrationStandard::factory()->certified(['decision' => 'returned'])->create();
        CalibrationStandard::factory()->certified(['due_at' => today()->addDays(46)])->create($lab);
        $issue = $this->alert();
        $agenda = app(QualityAgenda::class);
        $rows = collect($agenda->items($this->operator, $this->lab->id))->where('tool', 'traceability')->keyBy('reference');
        $this->assertCount(4, $rows);
        $this->assertSame(today()->addWeek()->toDateString(), $rows[$issue->reference()]['due']);
        $this->assertStringContainsString('certificate='.$this->certificate->id, $rows[$issue->reference()]['url']);
        $this->assertStringContainsString($current->number, $rows[$soon->code]['note']);
        $this->assertStringContainsString('Rever', $rows[$pending->code]['note']);
        $this->assertNull($rows[$missing->code]['due']);
        $this->assertEmpty(collect($agenda->items($this->member(['view_samples']), $this->lab->id))->where('tool', 'traceability'));
    }

    /** @return array{VAPSampleEntry,Result} */
    private function resultLot(int $age, ?string $calibratedOn = null): array
    {
        $product = CollectionProduct::query()->create();
        $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);
        $sample = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $result = Result::query()->create(['sample_id' => $sample->id, 'code_id' => $code->id, 'approved_value' => '4.0']);
        $result->forceFill(['inserted_date' => today()->subDays($age), 'extra_data' => [
            'equipment' => ['equipment_id' => $this->instrument->id, 'calibrated_on' => $calibratedOn],
        ]])->save();

        return [$this->lot(['collection_product_id' => $product->id]), $result];
    }

    public function test_investigation_only_recalls_results_and_lots_exposed_to_the_suspect_calibration(): void
    {
        MaintenanceCategory::query()->firstOrCreate(['code' => 'CAL_EXT'], ['name' => 'Calibração externa']);
        $new = CalibrationStandard::factory()->certified()->create(['lab_id' => $this->lab->id])->certificates()->sole();
        foreach ([14 => $this->certificate, 5 => $new] as $days => $reference) {
            $item = $this->instrument->fresh();
            $this->postJson(route('vap-inventory.calibration.record', $item), [
                'kind' => 'external', 'outcome' => 'passed', 'calibration_date' => today()->subDays($days)->toDateString(),
                'next_calibration_date' => today()->addYear()->toDateString(), 'performed_by' => 'Laboratório de metrologia',
                'context_lab_id' => $this->lab->id, 'revision' => EquipmentStatus::revision($item, $item->equipmentControl),
                'certificate_number' => 'LAB-'.$days, 'reference_ids' => [$reference->id],
            ])->assertRedirect();
        }
        $signature = app(EquipmentMetrologyGate::class)->evidence($this->instrument->id, $this->lab->id);
        $this->assertSame(today()->subDays(5)->toDateString(), $signature['calibrated_on']);
        [$early] = $this->resultLot(15);
        [$exposed, $result] = $this->resultLot(11);
        [$ambiguous, $legacy] = $this->resultLot(5);
        [$after] = $this->resultLot(5, $signature['calibrated_on']);
        [$later] = $this->resultLot(2);
        $issue = $this->alert();
        $this->assertEqualsCanonicalizing([$result->id, $legacy->id], $issue->affected['results']);
        $this->assertEqualsCanonicalizing([$exposed->id, $ambiguous->id], $issue->affected['lots']);
        foreach ([$early, $after, $later] as $other) {
            $this->assertSame(0, $this->gate($other)['pending_traceability']);
            $this->assertSame('released', $other->fresh()->qualityControlDecision());
        }
        $this->assertSame(1, $this->gate($exposed)['pending_traceability']);
        $this->assertSame('review_due', $ambiguous->fresh()->qualityControlDecision());
    }

    public function test_closed_investigations_cannot_be_replayed_with_a_stale_certificate_or_rewritten(): void
    {
        $old = $this->certificate->revision();
        $issue = $this->alert();
        $this->follow($issue, 'assess')->assertRedirect();
        $this->follow($issue, 'verify')->assertRedirect();
        $this->postJson(route('calibration.trace.alert', $this->certificate), [
            'context_lab_id' => $this->lab->id, 'revision' => $old, 'owner_id' => $this->operator->id,
            'due_on' => today()->addDays(3)->toDateString(), 'reason' => 'Avaliar o certificado recebido.',
        ])->assertJsonValidationErrors('revision');
        $this->assertCount(1, $this->certificate->issues()->get());
        $this->expectException(\LogicException::class);
        $this->certificate->refresh()->update(['number' => 'Novo número']);
    }

    public function test_private_reference_sheet_follows_one_certificate_and_the_readers_permissions(): void
    {
        $lot = $this->lot(['name' => 'Referência para controlo CQ-772']);
        $this->useOnLot($lot)->assertRedirect();
        $standard = $this->certificate->standard;
        $standard->update(['inventory_item_id' => $this->instrument->id]);
        $issue = $this->alert();
        $case = $this->openCase();
        $this->follow($issue, 'link', ['non_conformity_id' => $case->id, 'case_revision' => $case->workflow_revision, 'reason' => 'Investigar a referência.'])->assertRedirect();
        $url = route('calibration.standards.pdf', [$standard, $this->certificate]);
        $download = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('PAD-'.$this->certificate->id.'-'.today()->toDateString().'.pdf');
        $this->assertStringStartsWith('%PDF', $download->getContent());
        $this->assertTrue($download->headers->hasCacheControlDirective('no-store'));
        $report = function () use ($standard) {
            $props = $this->get(route('calibration.standards.show', $standard))->assertOk()->viewData('page')['props'];

            return $this->view('PDFs.calibration-reference', [
                ...Arr::only($props, ['standard', 'jobs', 'usage']), 'certificate' => $props['certificates'][0],
                'laboratory' => $this->lab->name, 'settings' => app(GeneralSettings::class), 'issued_by' => 'Equipa',
            ]);
        };
        $report()->assertSee($this->certificate->number)->assertSee('Cadeia suspensa')
            ->assertSee($case->nc_number)->assertSee($lot->name)->assertSee($this->instrument->name);
        $this->actingAs($this->member(['view_calibrations']));
        $this->get(route('calibration.standards.pdf', $standard))->assertOk();
        $report()->assertSee($issue->reference())->assertDontSee($case->nc_number)->assertDontSee($lot->name)->assertDontSee($this->instrument->name);
        $other = CalibrationStandardCertificate::factory()->create();
        $this->get(route('calibration.standards.pdf', [$standard, $other]))->assertNotFound();
        $this->get(route('calibration.standards.pdf', [$other->standard, $other]))->assertNotFound();
        $this->actingAs($this->member(['view_samples']))->get($url)->assertForbidden();
    }

    public function test_investigations_require_current_versions_and_a_different_eligible_verifier(): void
    {
        $reviewer = $this->member(['view_calibrations', 'approve_calibrations']);
        $issue = $this->alert();
        $old = $issue->revision();
        $this->follow($issue, 'assess')->assertRedirect();
        $this->follow($issue, 'verify')->assertJsonValidationErrors('operation');
        $this->actingAs($reviewer);
        $this->follow($issue, 'verify', ['revision' => $old])->assertJsonValidationErrors('revision');
        $this->follow($issue, 'return', ['verification' => 'Identificar o certificado revisto.'])->assertRedirect();
        $this->follow($issue, 'assess')->assertForbidden();
        $this->actingAs($this->operator);
        $this->follow($issue, 'assess')->assertRedirect();
        $this->actingAs($reviewer);
        $this->follow($issue, 'verify')->assertRedirect();
        $this->assertSame($reviewer->id, $issue->refresh()->verified_by_id);
        $this->assertSame(['open', 'assess', 'return', 'assess', 'verify'], array_column($issue->events, 'operation'));
        $this->follow($issue, 'return')->assertJsonValidationErrors('revision');
    }
}
