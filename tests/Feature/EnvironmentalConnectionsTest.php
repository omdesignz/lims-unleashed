<?php

namespace Tests\Feature;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Models\EquipmentControl;
use App\Models\InventoryItem;
use App\Models\VAPLab;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlReview;
use App\Settings\GeneralSettings;
use App\Support\EquipmentStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class EnvironmentalConnectionsTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected setupQuality;
    }

    private InventoryItem $instrument;

    private EnvironmentalCondition $reading;

    protected function setUp(): void
    {
        $this->setupQuality();
        foreach (['view_temperatures', 'edit_temperatures', 'add_temperatures', 'delete_temperatures', 'view_iequipments', 'edit_iequipments'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->instrument = EquipmentControl::factory()->inService()->create(['lab_id' => $this->lab->id])->item;
        $this->reading = $this->measure(510);
    }

    private function measure(int $value): EnvironmentalCondition
    {
        $item = $this->instrument->fresh();
        $this->postJson(route('environmental-conditions.store'), [
            'area' => 'Sala de ensaios', 'location' => 'Zona A', 'co2_ppm' => $value, 'co2_max_ppm' => 500,
            'equipment_id' => $item->id, 'equipment_revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'recorded_at' => now()->toDateTimeString(), 'context_lab_id' => $this->lab->id,
        ])->assertRedirect();

        return EnvironmentalCondition::where('lab_id', $this->lab->id)->latest('id')->firstOrFail();
    }

    /** @param array<string,mixed> $values */
    private function follow(string $operation, array $values = []): TestResponse
    {
        return $this->postJson(route('environmental-conditions.deviations.work', $this->reading), $values + [
            'operation' => $operation, 'reason' => 'Impacto observado na zona A.',
            'context_lab_id' => $this->lab->id, 'revision' => $this->reading->fresh()->workRevision(),
        ]);
    }

    /** @return array<string,mixed> */
    private function detail(): array
    {
        return $this->get(route('environmental-conditions.deviations.show', $this->reading))->assertOk()->viewData('page')['props'];
    }

    /** @param list<int> $lots */
    private function contain(array $lots = []): void
    {
        $this->follow('contain', [
            'owner_id' => $this->operator->id, 'due_on' => today()->addDay()->toDateString(),
            'containment' => 'Ponto suspenso.', 'impact' => 'Trabalho em avaliação.', 'lot_ids' => $lots,
            'affected_from' => now()->subHour()->toDateTimeString(),
        ])->assertRedirect();
    }

    private function correct(bool $escalate = false): void
    {
        $this->follow('investigate', [
            'cause' => 'Regulação incorrecta.', 'correction' => 'Regulação reposta.', 'corrected_at' => now()->toDateTimeString(),
            'disposition' => $escalate ? 'escalate' : 'local', 'rationale' => 'Avaliação técnica documentada.',
        ])->assertRedirect();
    }

    private function verify(EnvironmentalCondition $evidence): TestResponse
    {
        return $this->follow('verify', [
            'recovery_id' => $evidence->id, 'recovery_revision' => $evidence->revision(), 'verification' => 'Leitura conforme após intervenção.',
        ]);
    }

    /** @param array<string,mixed> $attributes */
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

    /** @param array<string,mixed> $panel
     * @return array<string,mixed> */
    private function fromPanel(array $panel): array
    {
        return Arr::only($panel, ['source_type', 'source_id', 'source_revision']);
    }

    public function test_an_instrument_can_be_suspended_from_a_deviation_and_requires_an_explicit_service_decision(): void
    {
        $this->contain();
        $this->correct();
        $this->travel(2)->minutes();
        $proof = $this->measure(450);
        $panel = $this->detail()['equipment'];
        $this->assertSame($this->instrument->id, $panel['suggested'][0]['id']);
        $this->intervene('request', $this->fromPanel($panel))->assertRedirect();
        $this->assertTrue($this->detail()['equipment']['blocked']);
        $this->verify($proof)->assertJsonValidationErrors('operation');
        $this->assertSame('held', $this->instrument->fresh()->equipmentControl->state);
        $url = route('vap-inventory.items.show', $this->instrument);
        $this->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('equipment.environmental.count', 2)->where('equipment.environmental.open', 1)
            ->where('equipment.links.0.url', route('environmental-conditions.deviations.show', $this->reading)));
        $this->release();
        $this->assertFalse($this->detail()['equipment']['blocked']);
        $this->assertSame('verification', $this->detail()['deviation']['state']);
        $this->assertStringContainsString('novamente autorizado', $this->detail()['recoveryIssue']);
        $this->verify($proof)->assertJsonValidationErrors('recovery_id');
        $this->travel(1)->minute();
        $latest = $this->measure(400);
        $this->verify($proof)->assertJsonValidationErrors('recovery_id');
        $this->verify($latest)->assertRedirect();
        $this->assertFalse($this->detail()['equipment']['can_request']);
        $this->intervene('request', $this->fromPanel($panel))->assertJsonValidationErrors('source_id');
        $this->actingAs($this->member(['view_iequipments']))->get($url)->assertInertia(fn (Assert $p) => $p
            ->where('equipment.environmental', null)->has('equipment.links', 0));
    }

    public function test_a_prefilled_case_binds_the_reading_and_holds_the_lot_until_both_reviews_are_complete(): void
    {
        $lot = $this->lot();
        $other = $this->lot();
        $draft = fn () => $this->get(route('vap_non_conformities.create', ['environmental_condition' => $this->reading->id]))
            ->assertOk()->viewData('page')['props']['prefill'];
        $stale = $draft();
        $this->contain([$lot->id]);
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->assertSame('released', $other->fresh()->qualityControlDecision());
        $this->assertSame(1, $this->gate($lot)['pending_environmental']);
        $this->assertSame($lot->id, $this->detail()['lots'][0]['lot_id']);
        $this->assertSame(route('environmental-conditions.deviations.show', $this->reading), $this->gate($lot)['environmental'][0]['url']);
        $this->get(route('vap_samples.internal_qc', ['stage' => 'held']))->assertInertia(fn (Assert $p) => $p
            ->where('counts.held', 1)->where('selected.gate.pending_environmental', 1)->where('selected.gate.can_review', false));
        $this->deleteJson(route('vap_samples.samples.destroy', $lot))->assertJsonValidationErrors('sample');
        $this->postJson(route('vap_non_conformities.store'), $this->payload() + ['source' => Arr::only($stale['source'], ['kind', 'id', 'revision'])])
            ->assertJsonValidationErrors('source');
        $prefill = $draft();
        $this->assertStringContainsString('CO₂ de 510 ppm', $prefill['description']);
        $this->assertSame($this->reading->recorded_at->toIso8601String(), $prefill['reported_at']);
        $this->assertStringContainsString('Ponto suspenso.', $prefill['comments']);
        $this->assertStringContainsString('Trabalho em avaliação.', $prefill['comments']);
        $this->assertStringContainsString($this->instrument->name, $prefill['equipment_id']);
        $source = Arr::only($prefill['source'], ['kind', 'id', 'revision']);
        $case = $this->openCase(['source' => $source]);
        $this->assertSame($case->id, $draft()['source']['existing']['id']);
        $this->postJson(route('vap_non_conformities.store'), $this->payload() + ['source' => $source])->assertJsonValidationErrors('source');
        $this->assertSame(1, VAPNonConformity::where('lab_id', $this->lab->id)->count());
        $this->assertSame($case->id, $this->detail()['linkedCase']['id']);
        $this->assertTrue($this->dossier()['environmental']['blocked']);
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $checks = ['checks' => [$this->assessment($action)]];
        $this->transition('verify', $checks)->assertJsonValidationErrors('transition');
        $this->correct(true);
        $this->travel(1)->minute();
        $this->verify($this->measure(455))->assertRedirect();
        $this->assertFalse($this->dossier()['environmental']['blocked']);
        $this->assertSame(1, $this->gate($lot)['pending_environmental']);
        $workspace = route('vap_samples.internal_qc', ['stage' => 'deviations']);
        $this->get($workspace)->assertInertia(fn (Assert $p) => $p->where('counts.deviations', 1)
            ->where('samples.data.0.pending_environmental', 1)->where('samples.data.0.id', $lot->id));
        $this->transition('verify', $checks)->assertRedirect();
        $this->get($workspace)->assertInertia(fn (Assert $p) => $p->where('counts.deviations', 0));
        $this->assertSame(0, $this->gate($lot)['pending_environmental']);
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->assertFalse($this->detail()['can']['reopen']);
        $this->follow('reopen')->assertJsonValidationErrors('operation');
        $this->transition('reopen')->assertRedirect();
        $this->assertTrue($this->detail()['can']['reopen']);
        $this->assertSame(1, $this->gate($lot)['pending_environmental']);
        $this->follow('reopen')->assertRedirect();
    }

    public function test_existing_case_link_is_versioned_scoped_and_a_deviation_cannot_be_linked_twice(): void
    {
        $case = $this->openCase();
        $this->getJson(route('environmental-conditions.deviations.choices', ['kind' => 'case', 'q' => $case->nc_number]))
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $case->id);
        $fields = ['non_conformity_id' => $case->id, 'case_revision' => $case->workflow_revision];
        $this->follow('link', ['case_revision' => 9876] + $fields)->assertJsonValidationErrors('non_conformity_id');
        $this->follow('link', $fields)->assertRedirect();
        $this->follow('link', $fields)->assertJsonValidationErrors('source');
        $this->assertSame($this->reading->id, $this->dossier()['environmental']['readings'][0]['id']);
        $this->actingAs($this->member(['view_occurrences']));
        $this->assertSame(['blocked' => true, 'readings' => []], $this->dossier()['environmental']);
    }

    public function test_impacts_are_scoped_reversible_audited_and_redacted_for_unrelated_staff(): void
    {
        $lot = $this->lot(['client_submitted_info' => ['request_origin' => 'internal', 'lot' => 'Q-55X',
            'qc_release' => ['decision' => 'released']]]);
        $client = $this->lot(['client_submitted_info' => ['request_origin' => 'client']]);
        $cancelled = $this->lot(['status' => 'CANCELADO']);
        $foreign = $this->lot(['lab_id' => VAPLab::factory()->create()->id]);
        $url = route('environmental-conditions.deviations.choices', ['kind' => 'lot']);
        $this->getJson($url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $lot->id);
        $this->getJson($url.'&q=q-55x')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.label', $lot->code.' · '.$lot->name.' · Lote Q-55X')->assertJsonMissingPath('0.client_submitted_info');
        $this->getJson($url.'&q=Q-404')->assertOk()->assertJsonCount(0);
        foreach ([$foreign, $client, $cancelled] as $entry) {
            $this->follow('impact', ['lot_ids' => [$lot->id, $entry->id]])->assertJsonValidationErrors('lot_ids');
        }
        $this->assertNull($this->reading->fresh()->deviation);
        $this->assertNull($lot->fresh()->qc_recheck_required_at);
        $this->follow('impact', ['lot_ids' => [$lot->id], 'reason' => 'Observação reservada de CQ.'])->assertRedirect();
        $this->follow('impact', ['lot_ids' => [$lot->id]])->assertJsonValidationErrors('lot_ids');
        $linked = $this->detail()['lots'][0];
        $this->assertSame('Q-55X', $linked['lot']);
        $this->assertSame('review_due', $linked['decision']);
        $id = $linked['id'];
        $this->actingAs($this->member(['view_temperatures', 'edit_temperatures']));
        $this->getJson($url)->assertForbidden();
        $this->follow('exclude', ['impact_id' => $id])->assertForbidden();
        $restricted = $this->detail();
        $this->assertSame([], $restricted['lots']);
        $this->assertArrayNotHasKey('equipment_snapshot', $restricted['reading']);
        $this->assertStringNotContainsString('Observação reservada', json_encode($restricted, JSON_THROW_ON_ERROR));
        $this->actingAs($this->member(['view_samples']));
        $this->assertSame(1, $this->gate($lot)['pending_environmental']);
        $this->assertArrayNotHasKey('environmental', $this->gate($lot));
        $this->get(route('environmental-conditions.deviations.show', $this->reading))->assertForbidden();
        $this->actingAs($this->operator);
        $this->follow('exclude', ['impact_id' => $id, 'reason' => 'O lote já tinha saído.'])->assertRedirect();
        $this->assertSame('Impacto excluído', $this->gate($lot)['environmental'][0]['label']);
        $this->assertSame(0, $this->gate($lot)['pending_environmental']);
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->assertCount(2, $this->detail()['deviation']['events']);
        $this->deleteJson(route('vap_samples.samples.destroy', $lot))->assertRedirect();
        $archived = $this->detail()['lots'][0];
        $this->assertTrue($archived['archived']);
        $this->assertNull($archived['url']);
        $this->assertSame('Q-55X', $archived['lot']);
        $this->assertSame('O lote já tinha saído.', $archived['exclusion']);
    }

    public function test_the_controlled_deviation_pdf_includes_only_evidence_the_reader_may_see(): void
    {
        $lot = $this->lot(['name' => 'Referência reservada CQ']);
        $this->contain([$lot->id]);
        $case = $this->openCase();
        $this->follow('link', ['non_conformity_id' => $case->id, 'case_revision' => $case->workflow_revision])->assertRedirect();
        $this->correct(true);
        $this->travel(20)->minutes();
        $confirmed = $this->measure(440);
        $this->verify($confirmed)->assertRedirect();
        $url = route('environmental-conditions.deviations.pdf', $this->reading);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('AMB-'.$this->reading->id.'-'.today()->toDateString().'.pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $report = fn () => $this->view('PDFs.environmental-deviation', [...$this->detail(),
            'settings' => app(GeneralSettings::class), 'laboratory' => $this->lab->name, 'issued_by' => 'Equipa',
        ]);
        $report()->assertSee('AMB-'.$this->reading->id)->assertSee('510,00')->assertSee('10,00 ppm acima')
            ->assertSee('440,00')->assertSee('Ponto suspenso.')->assertSee('Regulação reposta.')->assertSee('Leitura conforme após intervenção.')
            ->assertSee($case->nc_number)->assertSee($this->instrument->name)->assertSee($lot->name);
        $this->actingAs($this->member(['view_temperatures']));
        $this->get($url)->assertOk();
        $report()->assertSee('Recuperação confirmada')->assertDontSee($case->nc_number)
            ->assertDontSee($this->instrument->name)->assertDontSee($lot->name);
        $this->get(route('environmental-conditions.deviations.pdf', $confirmed))->assertNotFound();
        $foreign = EnvironmentalDeviation::factory()->create()->condition;
        $this->get(route('environmental-conditions.deviations.pdf', $foreign))->assertNotFound();
        $this->actingAs($this->member(['view_samples']));
        $this->get($url)->assertForbidden();
    }

    public function test_a_suspended_instrument_cannot_support_recovery_even_when_the_hold_was_raised_elsewhere(): void
    {
        $this->contain();
        $this->correct();
        $this->travel(3)->minutes();
        $proof = $this->measure(440);
        $this->assertNull($this->detail()['recoveryIssue']);
        $this->intervene('hold')->assertRedirect();
        $this->assertFalse($this->detail()['equipment']['blocked']);
        $this->assertStringContainsString('indisponível', $this->detail()['recoveryIssue']);
        $this->verify($proof)->assertJsonValidationErrors('recovery_id');
        $this->travel(15)->minutes();
        $this->release();
        $item = $this->instrument->fresh();
        $this->postJson(route('environmental-conditions.store'), [
            'area' => 'Sala de ensaios', 'location' => 'Zona A', 'co2_ppm' => 420, 'co2_max_ppm' => 500,
            'equipment_id' => $item->id, 'equipment_revision' => EquipmentStatus::revision($item, $item->equipmentControl),
            'recorded_at' => now()->subMinutes(5)->toDateTimeString(), 'context_lab_id' => $this->lab->id,
        ])->assertJsonValidationErrors('recorded_at');
        $this->verify($proof)->assertJsonValidationErrors('recovery_id');
        $this->verify($this->measure(418))->assertRedirect();
    }

    public function test_the_qc_deviation_queue_and_record_include_affected_lots_even_before_a_first_release(): void
    {
        $lot = $this->lot(['client_submitted_info' => ['request_origin' => 'internal', 'lot' => 'LT-34']]);
        $this->lot();
        $this->contain([$lot->id]);
        $queue = route('vap_samples.internal_qc', ['stage' => 'deviations']);
        $page = $this->get($queue)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('counts.deviations', 1)->has('samples.data', 1)
            ->where('samples.data.0.pending_environmental', 1)->where('samples.data.0.pending_deviations', 0)
            ->where('samples.data.0.decision', 'pending')->where('selected.id', $lot->id)
            ->where('selected.gate.environmental.0.reference', 'AMB-'.$this->reading->id));
        $this->get(route('vap_samples.internal_qc.record', $lot))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $record = $page->viewData('page')['props']['selected'];
        $record['analyses'] = collect($record['analyses']);
        $this->view('PDFs.internal-quality-control', [
            'record' => $record, 'laboratory' => $this->lab->name, 'issuedAt' => now(),
        ])->assertSee('Desvio ambiental em avaliação')->assertSee('AMB-'.$this->reading->id);
        $this->actingAs($this->member(['view_samples']));
        $this->get($queue)->assertInertia(fn (Assert $p) => $p->where('counts.deviations', 1)
            ->where('selected.gate.pending_environmental', 1)->missing('selected.gate.environmental'));
        $this->actingAs($this->operator);
        $this->follow('exclude', ['impact_id' => $this->detail()['lots'][0]['id']])->assertRedirect();
        $this->get($queue)->assertInertia(fn (Assert $p) => $p->where('counts.deviations', 0)->where('selected', null));
    }
}
