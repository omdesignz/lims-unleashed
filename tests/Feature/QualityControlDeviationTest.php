<?php

namespace Tests\Feature;

use App\Models\ControlChart;
use App\Models\ControlChartPoint;
use App\Models\VAPSampleEntry;
use App\Services\ControlChartSignals;
use App\Services\InternalQualityControlReview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\ExercisesCorrectiveActions;
use Tests\TestCase;

class QualityControlDeviationTest extends TestCase
{
    use DatabaseTransactions, ExercisesCorrectiveActions;

    /** @return array{kind:string,id:int,revision:string} */
    private function source(string $kind, int $id): array
    {
        $page = $this->get(route('vap_non_conformities.create', [$kind => $id]))->assertOk()->viewData('page');

        return Arr::only(data_get($page, 'props.prefill.source'), ['kind', 'id', 'revision']);
    }

    private function lot(): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create([
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => [
                'request_origin' => 'internal', 'lot' => 'L-720', 'qc_decision' => 'hold_until_release',
                'qc_release' => ['decision' => 'released', 'notes' => 'Decisão original.'],
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function gate(VAPSampleEntry $lot): array
    {
        return app(InternalQualityControlReview::class)->inspect($lot->fresh(), $this->operator)['gate'];
    }

    public function test_a_chart_deviation_tracks_only_new_measurements_and_rechecks_evidence_on_verification(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $reading = ControlChartPoint::factory()->create([
            'control_chart_id' => $chart->id, 'value' => 12.2, 'measured_at' => today()->subDays(3),
            'corrective_action' => 'Registo original.',
        ]);
        $source = $this->source('control_point', $reading->id);
        $case = $this->openCase(['source' => $source, 'title' => 'Título do operador']);
        $this->assertSame($reading->id, $case->control_chart_point_id);
        $this->assertSame('Registo original.', $this->dossier()['qualitySource']['snapshot']['response']);
        $this->assertNull($case->containment);
        $this->assertSame(0, $case->actions()->count());
        $this->assertTrue(ControlChartSignals::evaluate($chart->fresh())[0]['needs_action']);
        $this->assertStringContainsString($chart->name, $this->dossier()['qualitySource']['snapshot']['label']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $this->investigate();
        $new = ['control_chart_id' => $chart->id, 'value' => 10, 'measured_at' => now()];
        ControlChartPoint::factory()->create($new);
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $before = $this->dossier()['qualitySource'];
        $this->assertSame(0, $before['follow_up']['count']);
        $this->travel(1)->days();
        ControlChartPoint::factory()->create([...$new, 'measured_at' => now(), 'excluded' => true]);
        ControlChartPoint::factory()->create([...$new, 'measured_at' => today()->subDays(2)]);
        $first = ControlChartPoint::factory()->create([...$new, 'measured_at' => today()]);
        $second = ControlChartPoint::factory()->create([...$new, 'measured_at' => now(), 'value' => 12.1]);
        $after = $this->dossier()['qualitySource'];
        $this->assertSame(2, $after['follow_up']['count']);
        $this->assertSame(1, $after['follow_up']['attention']);
        $this->assertSame([$second->id, $first->id], array_column($after['follow_up']['readings'], 'id'));
        $checks = [$this->assessment($action)];
        $this->transition('verify', ['checks' => $checks, 'source_revision' => $before['revision']])->assertJsonValidationErrors('source_revision');
        $this->assertNull($action->fresh()->checked_at);
        $this->transition('verify', ['checks' => $checks, 'source_revision' => $after['revision']])->assertRedirect();
        $this->assertFalse(ControlChartSignals::evaluate($chart->fresh())[0]['needs_action']);
        $this->assertSame('Registo original.', $reading->fresh()->corrective_action);
        $this->assertSame(12.2, $reading->fresh()->value);
        $history = $this->dossier()['nonConformity']['workflow_history'];
        $this->assertArrayNotHasKey('source_at_review', last($history));
        $this->assertSame(2, data_get(last($case->fresh()->workflow_history), 'source_at_review.follow_up.count'));
        $this->transition('close')->assertRedirect();
        $this->transition('reopen')->assertRedirect();
        $this->assertTrue(ControlChartSignals::evaluate($chart->fresh())[0]['needs_action']);
    }

    public function test_opening_a_lot_deviation_protects_the_previous_decision_and_blocks_premature_archive_and_reopening_collisions(): void
    {
        $lot = $this->lot();
        $source = $this->source('internal_qc', $lot->id);
        $case = $this->openCase(['source' => $source]);
        $this->assertSame($lot->id, $case->qc_sample_entry_id);
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $gate = $this->gate($lot);
        $this->assertSame('Decisão original.', $gate['current_decision']['notes']);
        $this->assertSame(1, $gate['pending_deviations']);
        $this->assertSame($case->nc_number, $gate['deviations'][0]['number']);
        $this->assertEmpty(array_intersect(['released', 'trend_recorded', 'review_completed'], $gate['allowed_decisions']));
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertConflict();
        $page = $this->get(route('vap_non_conformities.create', ['internal_qc' => $lot->id]))->assertOk()->viewData('page');
        $this->assertSame($case->id, data_get($page, 'props.prefill.source.existing.id'));
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)], 'source_revision' => $this->dossier()['qualitySource']['revision']])->assertRedirect();
        $verified = $this->gate($lot);
        $this->assertTrue($verified['deviations'][0]['verified']);
        $this->assertSame(0, $verified['pending_deviations']);
        $this->transition('close')->assertRedirect();
        $this->assertSame($verified['revision'], $this->gate($lot)['revision']);
        $this->deleteJson(route('vap_non_conformities.destroy', $case))->assertRedirect();
        $this->assertTrue($this->gate($lot)['deviations'][0]['archived']);
        $this->assertSame($verified['revision'], $this->gate($lot)['revision']);
        $this->patchJson(route('vap_non_conformities.restore', $case))->assertRedirect();
        $this->openCase(['source' => $this->source('internal_qc', $lot->id)]);
        $this->record = $case;
        $this->transition('reopen')->assertJsonValidationErrors('source');
        $this->assertSame('closed', $case->fresh()->status);
    }

    public function test_links_are_bound_to_actual_lab_evidence_and_respect_view_permissions(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 12.5]);
        $foreign = ControlChartPoint::factory()->create();
        $this->get(route('vap_non_conformities.create', ['control_point' => $foreign->id]))->assertNotFound();
        $lot = $this->lot();
        $source = $this->source('control_point', $point->id);
        $point->update(['notes' => 'Dados revistos.']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertJsonValidationErrors('source');
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'qc_sample_entry_id' => $lot->id])->assertJsonValidationErrors('qc_sample_entry_id');
        $source = $this->source('control_point', $point->id);
        $this->openCase(['source' => $source]);
        $this->actingAs($this->member(['view_occurrences', 'add_occurrences']));
        $this->get(route('vap_non_conformities.create', ['internal_qc' => $lot->id]))->assertForbidden();
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $source])->assertForbidden();
        $page = $this->dossier();
        $this->assertNull($page['qualitySource']['snapshot']);
        $this->assertNull($page['qualitySource']['url']);
        $this->assertArrayNotHasKey('control_chart_point_id', $page['nonConformity']);
        $this->assertArrayNotHasKey('qc_source_snapshot', $page['nonConformity']);
    }

    public function test_task_queue_keeps_lab_and_qc_filters_and_moves_from_implementation_to_effectiveness_and_rework(): void
    {
        $lot = $this->lot();
        $case = $this->openCase(['source' => $this->source('internal_qc', $lot->id)]);
        $this->investigate();
        $this->work('plan', $this->planFields())->assertRedirect();
        $action = $case->actions()->sole();
        $this->openCase();
        $this->implement();
        $this->travel(2)->days();
        $queue = function (string $tasks = 'all', ?string $scope = 'qc'): array {
            return data_get($this->get(route('vap_non_conformities.index', compact('scope', 'tasks')))->assertOk()->viewData('page'), 'props');
        };
        $this->assertSame(2, $queue('mine', null)['actionQueue']['items']['total']);
        $this->record = $case;
        $page = $queue('overdue');
        $this->assertSame(1, $page['stats']['qc']);
        $this->assertSame(1, $page['actionQueue']['counts']['overdue']);
        $this->assertSame($action->id, $page['actionQueue']['items']['data'][0]['id']);
        $this->assertTrue($page['board']['in_progress']['records'][0]['linked_to_qc']);
        $this->work('implement', ['action_id' => $action->id, 'evidence' => 'Versão 5.'])->assertRedirect();
        $this->assertSame(0, $queue()['actionQueue']['counts']['overdue']);
        $this->transition('resolve')->assertRedirect();
        $this->assertSame(1, $queue('review')['actionQueue']['items']['total']);
        $this->transition('verify', ['checks' => [$this->assessment($action, false)], 'source_revision' => $this->dossier()['qualitySource']['revision']])->assertRedirect();
        $this->assertSame(1, $queue('rework')['actionQueue']['items']['total']);
        $this->assertSame(1, $this->gate($lot)['pending_deviations']);
        $this->actingAs($this->member(['view_occurrences']));
        $this->assertSame(0, $queue('mine')['actionQueue']['items']['total']);
    }

    public function test_a_verified_plan_export_keeps_attribution_and_only_discloses_source_details_to_its_readers(): void
    {
        $lot = $this->lot();
        $case = $this->openCase(['source' => $this->source('internal_qc', $lot->id)]);
        $this->investigate();
        $action = $this->implement(['effectiveness_criterion' => '=5+3']);
        $this->transition('resolve')->assertRedirect();
        $this->transition('verify', ['checks' => [$this->assessment($action)], 'source_revision' => $this->dossier()['qualitySource']['revision']])->assertRedirect();
        $url = route('vap_non_conformities.export.details.excel', $case);
        $response = $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $workbook = IOFactory::load($response->baseResponse->getFile()->getPathname());
        try {
            $details = collect($workbook->getSheetByName('Dossier')->toArray())->pluck(1, 0);
            $actions = $workbook->getSheetByName('Histórico CAPA');
            $this->assertSame('Suspensão da emissão.', $details['Contenção imediata']);
            $this->assertStringContainsString('L-720', $details['Origem no CQ interno']);
            $this->assertSame('Decisão original.', $details['Notas da decisão à abertura']);
            $this->assertSame(DataType::TYPE_STRING, $actions->getCell('M2')->getDataType());
            $this->assertSame('=5+3', $actions->getCell('M2')->getValue());
            $this->assertSame('Registo actualizado, versão 5.', $actions->getCell('Q2')->getValue());
            foreach (['L2', 'O2', 'R2'] as $cell) {
                $this->assertSame($this->operator->name, $actions->getCell($cell)->getValue());
            }
            $this->assertStringContainsString('Lote na verificação', $workbook->getSheetByName('Histórico do fluxo')->getCell('G6')->getValue());
        } finally {
            $workbook->disconnectWorksheets();
        }
        $this->actingAs($this->member(['view_occurrences']));
        $this->assertNull(last($this->dossier()['nonConformity']['workflow_history'])['review_context']);
        $workbook = IOFactory::load($this->get($url)->assertOk()->baseResponse->getFile()->getPathname());
        try {
            $this->assertStringNotContainsString('L-720', json_encode($workbook->getSheetByName('Dossier')->toArray()));
            $this->assertStringNotContainsString('Decisão original.', json_encode($workbook->getSheetByName('Dossier')->toArray()));
            $this->assertStringNotContainsString('Lote na verificação', $workbook->getSheetByName('Histórico do fluxo')->getCell('G6')->getValue());
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    public function test_a_reporter_can_reuse_an_open_dossier_only_by_confirming_the_exact_qc_source(): void
    {
        $lot = $this->lot();
        $case = $this->openCase(['batch_number' => 'L-720', 'title' => 'Rever guias']);
        $case->forceFill(['plan_started_at' => null])->save();
        $source = $this->source('internal_qc', $lot->id);
        $url = route('vap_non_conformities.create', ['internal_qc' => $lot->id]);
        $this->assertSame([$case->id], array_column(data_get($this->get($url)->viewData('page'), 'props.linkable'), 'id'));
        $this->assertSame([], data_get($this->get($url.'&candidate=outro')->viewData('page'), 'props.linkable'));
        $this->work('link', ['source' => $source])->assertJsonValidationErrors('evidence');
        $this->work('link', ['evidence' => 'Registo associado'])->assertJsonValidationErrors('source');
        $this->assertFalse($case->fresh()->linkedToQualityControl());
        $this->assertNull($lot->fresh()->qc_recheck_required_at);
        $input = ['source' => $source, 'evidence' => 'A guia e o lote coincidem.'];
        $this->actingAs($this->member(['view_samples', 'add_occurrences', 'view_occurrences']));
        $this->assertNull(data_get($this->get($url)->viewData('page'), 'props.linkable'));
        $this->work('link', $input)->assertForbidden();
        $this->actingAs($this->operator);
        $this->work('link', $input)->assertRedirect();
        $this->assertSame(1, $this->gate($lot)['pending_deviations']);
        $this->assertSame('Rever guias', $case->fresh()->title);
        $this->assertTrue($case->fresh()->tracksActions());
        $this->assertSame('link', $case->fresh()->workflow_history[0]['action']);
        $another = $this->lot();
        $this->work('link', [...$input, 'source' => $this->source('internal_qc', $another->id)])->assertJsonValidationErrors('source');
        $this->assertSame($lot->id, $case->fresh()->qc_sample_entry_id);
        $this->assertSame(0, $this->gate($another)['pending_deviations']);
        $this->assertNull($another->fresh()->qc_recheck_required_at);
    }

    public function test_a_lot_counts_chart_and_direct_deviations_once_and_prevents_archiving_the_sources(): void
    {
        $lot = $this->lot();
        $this->lot();
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 11.2, 'sample_entry_id' => $lot->id]);
        $direct = $this->openCase(['source' => $this->source('internal_qc', $lot->id)]);
        $fromPoint = $this->openCase(['source' => $this->source('control_point', $point->id)]);
        $this->assertSame($lot->id, $fromPoint->qc_sample_entry_id);
        $this->assertSame(2, $this->gate($lot)['pending_deviations']);
        $this->assertTrue(ControlChartSignals::evaluate($chart->fresh())[0]['needs_action']);
        $this->assertSame($lot->code, $this->dossier()['qualitySource']['lot_code']);
        $queue = route('vap_samples.internal_qc', ['stage' => 'deviations']);
        $page = data_get($this->get($queue)->assertOk()->viewData('page'), 'props');
        $this->assertSame(1, $page['counts']['deviations']);
        $this->assertSame(1, $page['samples']['total']);
        $this->assertSame(2, $page['samples']['data'][0]['pending_deviations']);
        $this->deleteJson(route('vap_samples.samples.destroy', $lot))->assertJsonValidationErrors('sample');
        $this->deleteJson(route('control-charts.destroy', $chart), ['revision' => ControlChartSignals::limitsRevision($chart->fresh())])->assertJsonValidationErrors('revision');
        $this->assertFalse($chart->fresh()->trashed());
        $this->assertFalse($lot->fresh()->trashed());
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->actingAs($this->member(['view_occurrences', 'verify_non_conformities', 'view_samples']));
        $this->assertFalse($this->dossier()['qualitySource']['can_review']);
        $this->transition('verify', ['checks' => [$this->assessment($action)], 'source_revision' => $this->dossier()['qualitySource']['revision']])->assertForbidden();
        $this->actingAs($this->operator);
        $this->transition('verify', ['checks' => [$this->assessment($action)], 'source_revision' => $this->dossier()['qualitySource']['revision']])->assertRedirect();
        $this->assertFalse(ControlChartSignals::evaluate($chart->fresh())[0]['needs_action']);
        $this->assertSame(1, $this->gate($lot)['pending_deviations']);
        $this->assertSame($direct->id, collect($this->gate($lot)['deviations'])->firstWhere('verified', false)['id']);
        $this->assertNotContains('released', $this->gate($lot)['allowed_decisions']);
    }

    public function test_retiring_the_most_recent_action_does_not_hide_follow_up_of_the_remaining_action(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id]);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 12]);
        $this->openCase(['source' => $this->source('control_point', $point->id)]);
        $this->investigate();
        $this->implement();
        $this->travel(1)->days();
        $new = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'measured_at' => now(), 'value' => 10]);
        $this->travel(1)->days();
        $other = $this->implement();
        $this->assertSame(0, $this->dossier()['qualitySource']['follow_up']['count']);
        $this->work('withdraw', ['action_id' => $other->id, 'evidence' => 'Registo em duplicado.'])->assertRedirect();
        $this->assertSame($new->id, $this->dossier()['qualitySource']['follow_up']['readings'][0]['id']);
    }

    public function test_a_change_of_limits_or_method_is_visible_and_history_retains_the_readings_actually_reviewed(): void
    {
        $chart = ControlChart::factory()->create(['lab_id' => $this->lab->id, 'method' => 'Versão 1', 'unit' => 'mg/L']);
        $point = ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 12.5, 'measured_at' => today()->subDay()]);
        $draft = $this->source('control_point', $point->id);
        $chart->update(['method' => 'Versão 2']);
        $this->postJson(route('vap_non_conformities.store'), [...$this->payload(), 'source' => $draft])->assertJsonValidationErrors('source');
        $this->openCase(['source' => $this->source('control_point', $point->id)]);
        $this->investigate();
        $action = $this->implement();
        $this->transition('resolve')->assertRedirect();
        $this->travel(1)->days();
        ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 10.1, 'measured_at' => now()]);
        $before = $this->dossier()['qualitySource'];
        $this->assertSame([], $before['changes']);
        $chart->update(['centre_line' => 10.1, 'method' => 'Versão 3']);
        $changed = $this->dossier()['qualitySource'];
        $this->assertContains('Método · Versão 2 → Versão 3', $changed['changes']);
        $this->assertStringContainsString('limites mudaram', $changed['changes'][0]);
        $checks = [$this->assessment($action)];
        $this->transition('verify', ['checks' => $checks, 'source_revision' => $before['revision']])->assertJsonValidationErrors('source_revision');
        $this->transition('verify', ['checks' => $checks, 'source_revision' => $changed['revision']])->assertRedirect();

        $chart->update(['method' => 'Versão 4']);
        ControlChartPoint::factory()->create(['control_chart_id' => $chart->id, 'value' => 11.3, 'measured_at' => now()]);
        $page = $this->dossier();
        $this->assertSame(2, $page['qualitySource']['follow_up']['count']);
        $atReview = last($page['nonConformity']['workflow_history'])['review_context'];
        $this->assertStringContainsString('Versão 2 → Versão 3', $atReview);
        $this->assertStringContainsString('10,1 mg/L', $atReview);
        $this->assertStringNotContainsString('Versão 4', $atReview);
        $this->assertStringNotContainsString('11,3 mg/L', $atReview);
        $this->actingAs($this->member(['view_occurrences', 'view_samples']));
        $page = $this->dossier();
        $this->assertArrayNotHasKey('changes', $page['qualitySource']);
        $this->assertNull(last($page['nonConformity']['workflow_history'])['review_context']);
    }
}
