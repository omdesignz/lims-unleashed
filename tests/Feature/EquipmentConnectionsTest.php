<?php

namespace Tests\Feature;

use App\Models\AuditCheck;
use App\Models\CollectionProduct;
use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\InternalAudit;
use App\Models\InventoryItem;
use App\Models\ItemCategory;
use App\Models\LabCode;
use App\Models\Result;
use App\Models\Sample;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlReview;
use App\Support\EquipmentStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

final class EquipmentConnectionsTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions {
        ExercisesCorrectiveActions::setUp as protected setupQuality;
    }

    private InventoryItem $instrument;

    protected function setUp(): void
    {
        $this->setupQuality();
        foreach (['view_iequipments', 'edit_iequipments', 'manage_audits', 'view_results'] as $name) {
            $this->operator->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->instrument = InventoryItem::query()->create([
            'lab_id' => $this->lab->id, 'name' => 'Balança analítica', 'code' => 'BA-12',
            'category_id' => ItemCategory::query()->firstOrCreate(['name' => 'Instrumentos', 'inventory_type' => 'equipment'])->id,
        ]);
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

    public function test_audit_and_case_follow_up_wait_for_the_same_instrument_and_do_not_close_automatically(): void
    {
        $this->openCase()->forceFill(['plan_started_at' => null])->save();
        $audit = InternalAudit::factory()->create(['lab_id' => $this->lab->id, 'lead_auditor_id' => $this->operator->id, 'status' => InternalAudit::RUNNING, 'started_at' => now()]);
        $check = AuditCheck::factory()->create(['lab_id' => $this->lab->id, 'audit_id' => $audit->id, 'verdict' => 'observation',
            'evidence' => 'Verificar o equipamento.', 'answered_by_id' => $this->operator->id, 'answered_at' => now()])->refresh();
        $finding = fn () => $this->get($check->findingUrl())->assertOk()->viewData('page')['props']['findingEquipment'][$check->id];
        $link = $this->fromPanel($finding());
        $this->intervene('request', ['source_revision' => str_repeat('0', 64)] + $link)->assertJsonValidationErrors('source_id');
        $this->intervene('request', $link + ['reason' => 'Nota reservada da auditoria.'])->assertRedirect();
        $this->intervene('request', $link)->assertJsonValidationErrors('source_id');
        $this->intervene('request', $this->fromPanel($this->dossier()['equipment']))->assertRedirect();
        $history = $this->get(route('vap-inventory.items.show', $this->instrument))->assertOk()->viewData('page')['props']['equipment']['events'];
        $this->assertSame($this->record->nc_number, $history[0]['details']['source']['reference']);
        $this->assertSame($check->findingUrl(), $history[1]['details']['source']['url']);
        $this->assertTrue($finding()['blocked']);
        $this->assertTrue($this->dossier()['equipment']['blocked']);
        $this->assertSame('held', $this->instrument->fresh()->equipmentControl->state);
        $follow = fn () => $this->postJson(route('internal-audits.checks.follow-up', [$audit, $check]), [
            'context_lab_id' => $this->lab->id, 'operation' => 'complete', 'revision' => $check->fresh()->revision(), 'note' => 'Evidência revista.',
        ]);
        $this->transition('resolve')->assertRedirect();
        $follow()->assertJsonValidationErrors('operation');
        $this->transition('verify')->assertJsonValidationErrors('transition');
        $this->release();
        $this->assertFalse($finding()['blocked']);
        $this->assertSame('Uso autorizado', $finding()['links'][0]['resolution']);
        $this->assertFalse($this->dossier()['equipment']['blocked']);
        $this->assertNull($check->fresh()->followed_up_at);
        $this->assertNull($this->record->fresh()->verified_at);
        $this->transition('verify')->assertRedirect();
        $follow()->assertRedirect();
        $this->actingAs($this->member(['view_iequipments']));
        $page = $this->get(route('vap-inventory.items.show', $this->instrument))->assertOk()->viewData('page')['props']['equipment'];
        $this->assertSame([], $page['links']);
        $this->assertEmpty(collect($page['events'])->pluck('details.source')->filter());
        $this->assertEmpty(collect($page['events'])->pluck('details.link_id')->filter());
        $this->assertStringNotContainsString('Nota reservada', json_encode($page, JSON_THROW_ON_ERROR));
    }

    public function test_nonconformity_from_an_instrument_binds_the_exact_record_and_detects_a_stale_draft(): void
    {
        $this->intervene('hold')->assertRedirect();
        $draft = fn () => $this->get(route('vap_non_conformities.create', ['inventory_item' => $this->instrument->id]))
            ->assertOk()->viewData('page')['props']['prefill'];
        $old = $draft();
        $this->assertSame('equipment', $old['source']['kind']);
        $this->intervene('hold', ['reason' => 'Novo desvio.'])->assertRedirect();
        $this->postJson(route('vap_non_conformities.store'), $this->payload() + ['source' => Arr::only($old['source'], ['kind', 'id', 'revision'])])
            ->assertJsonValidationErrors('revision');
        $case = $this->openCase(['source' => Arr::only($draft()['source'], ['kind', 'id', 'revision']), 'equipment_id' => 'Referência local']);
        $this->assertSame($this->instrument->id, $this->dossier()['equipment']['links'][0]['item']['id']);
        $this->assertTrue($this->dossier()['equipment']['blocked']);
        $this->assertDatabaseHas('equipment_links', ['source_type' => 'non_conformity', 'source_id' => $case->id, 'resolved_at' => null]);
        $this->release();
        $this->assertFalse($this->dossier()['equipment']['blocked']);
    }

    /** @return array{VAPSampleEntry,Result} */
    private function lot(?int $lab = null, int $age = 2): array
    {
        $product = CollectionProduct::query()->create();
        $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);
        $sample = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $result = Result::query()->create(['sample_id' => $sample->id, 'code_id' => $code->id, 'approved_value' => '4.0']);
        $result->forceFill(['inserted_date' => today()->subDays($age), 'extra_data' => ['equipment' => ['equipment_id' => $this->instrument->id, 'recorded_at' => now()->toIso8601String()]]])->save();
        $entry = VAPSampleEntry::factory()->create([
            'lab_id' => $lab ?? $this->lab->id, 'collection_product_id' => $product->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => ['request_origin' => 'internal', 'lot' => 'Q-55', 'qc_decision' => 'hold_until_release',
                'qc_release' => ['decision' => 'released', 'notes' => 'Decisão original.']],
        ]);

        return [$entry, $result];
    }

    /** @return array<string,mixed> */
    private function gate(VAPSampleEntry $entry): array
    {
        return app(InternalQualityControlReview::class)->inspect($entry->fresh(), $this->operator)['gate'];
    }

    public function test_fault_traces_the_result_through_its_sample_only_and_preserves_the_original_lot_decision(): void
    {
        [$lot,$result] = $this->lot();
        [$foreign] = $this->lot(VAPLab::factory()->create()->id);
        [$earlier] = $this->lot(age: 90);
        $this->assertNull($earlier->fresh()->qc_recheck_required_at);
        $old = $result->fresh()->getRawOriginal();
        $this->intervene('hold', ['affected_from' => today()->subWeek()->toDateString()])->assertRedirect();
        $this->assertSame([$result->id], last($this->instrument->fresh()->equipmentControl->events)['details']['impact']['result_ids']);
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $this->assertNull($foreign->fresh()->qc_recheck_required_at);
        $this->assertNull($earlier->fresh()->qc_recheck_required_at);
        $gate = $this->gate($lot);
        $this->assertSame(1, $gate['pending_equipment']);
        $this->assertSame('Equipamento em avaliação', $gate['label']);
        $this->assertNotContains('released', $gate['allowed_decisions']);
        $this->assertNotContains('trend_recorded', $gate['allowed_decisions']);
        $this->assertFalse($gate['equipment']['links'][0]['can_withdraw']);
        $this->intervene('withdraw', $this->fromPanel($gate['equipment']) + ['link_id' => $gate['equipment']['links'][0]['id']])->assertJsonValidationErrors('link_id');
        $this->get(route('vap-inventory.items.show', $this->instrument))->assertOk()->assertInertia(fn ($page) => $page
            ->where('equipment.affected_count', 1)->where('equipment.affected.0.id', $result->id)->has('equipment.links', 1));
        $this->release();
        $this->assertSame(0, $this->gate($lot)['pending_equipment']);
        $this->assertTrue($this->gate($lot)['evidence_changed']);
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $this->assertSame('Decisão original.', data_get($lot->fresh()->client_submitted_info, 'qc_release.notes'));
        $this->assertSame($old, $result->fresh()->getRawOriginal());
        $itemUrl = route('vap-inventory.items.show', $this->instrument);
        $this->get($itemUrl)->assertInertia(fn ($page) => $page->where('equipment.affected_count', 0)
            ->where('equipment.events.0.details.reviewed.0.id', $result->id)->missing('equipment.events.0.details.reviewed_ids'));
        $this->actingAs($this->member(['view_iequipments']))->get($itemUrl)->assertInertia(fn ($page) => $page
            ->where('equipment.events.0.details.reviewed', [])->missing('equipment.events.0.details.reviewed_ids')
            ->missing('equipment.events.2.details.impact.result_ids'));
    }

    public function test_a_control_chart_point_can_call_for_a_check_and_withdrawal_never_restores_service(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $reading = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 12.2]);
        $panel = fn () => $this->get(route('control-charts.show', $chart))->assertOk()->viewData('page')['props']['pointEquipment'][$reading->id];
        $this->intervene('request', $this->fromPanel($panel()))->assertRedirect();
        $this->assertTrue($panel()['blocked']);
        $this->intervene('withdraw', $this->fromPanel($panel()) + ['link_id' => $panel()['links'][0]['id']])->assertRedirect();
        $this->assertFalse($panel()['blocked']);
        $this->assertSame('held', $this->instrument->fresh()->equipmentControl->state);
        $this->assertTrue($this->instrument->fresh()->equipmentControl->impact_required);
    }

    public function test_linking_observations_does_not_invalidate_a_decision_or_expose_other_labs(): void
    {
        [$lot] = $this->lot();
        [$other] = $this->lot(VAPLab::factory()->create()->id);
        $this->assertSame($this->instrument->id, $this->gate($lot)['equipment']['suggested'][0]['id']);
        $reference = $this->fromPanel($this->gate($lot)['equipment']);
        $this->intervene('request', ['source_id' => $other->id] + $reference)->assertNotFound();
        $this->assertNull($this->instrument->fresh()->equipmentControl);
        $this->intervene('link', $reference)->assertRedirect();
        $this->assertTrue($this->instrument->fresh()->is_metrologically_ready);
        $this->assertNull($lot->fresh()->qc_recheck_required_at);
        $this->assertSame(0, $this->gate($lot)['pending_equipment']);
        $this->assertSame('Evidência associada', $this->gate($lot)['equipment']['links'][0]['resolution']);
        $this->actingAs($this->member(['view_iequipments', 'view_samples']));
        $this->intervene('request', $reference)->assertForbidden();
        $this->getJson(route('vap-inventory.equipment.choices', ['q' => 'BA-12']))->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $this->instrument->id);
    }

    public function test_a_lot_links_to_the_exact_chart_request_without_exposing_chart_notes_to_other_reviewers(): void
    {
        [$lot] = $this->lot();
        [$unrelated] = $this->lot();
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'sample_entry_id' => $lot->id, 'value' => 12.2]);
        $panel = $this->get(route('control-charts.show', $chart))->assertOk()->viewData('page')['props']['pointEquipment'][$point->id];
        $this->intervene('request', $this->fromPanel($panel) + ['affected_from' => today()->toDateString(), 'reason' => 'Nota privada sobre o ponto.'])->assertRedirect();
        $gate = $this->gate($lot);
        $this->assertSame(1, $gate['pending_equipment']);
        $this->assertTrue($gate['equipment']['blocked']);
        $this->assertSame(route('control-charts.show', ['chart' => $chart->id, 'point' => $point->id]), $gate['equipment']['links'][0]['chart_url']);
        $this->assertFalse($gate['equipment']['links'][0]['can_withdraw']);
        $this->assertFalse($this->gate($unrelated)['equipment']['blocked']);
        $viewer = $this->member(['view_iequipments', 'view_samples']);
        $restricted = app(InternalQualityControlReview::class)->inspect($lot->fresh(), $viewer)['gate']['equipment'];
        $this->assertTrue($restricted['blocked']);
        $this->assertSame([], $restricted['links']);
        $this->assertStringNotContainsString('Nota privada', json_encode($restricted, JSON_THROW_ON_ERROR));
        $this->release();
        $this->assertSame('Uso autorizado', $this->gate($lot)['equipment']['links'][0]['resolution']);
        $this->assertTrue($this->gate($lot)['evidence_changed']);
    }
}
