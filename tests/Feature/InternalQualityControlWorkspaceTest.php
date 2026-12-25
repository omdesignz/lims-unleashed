<?php

namespace Tests\Feature;

use App\Models\CollectionProduct;
use App\Models\CounterAnalysis;
use App\Models\Customer;
use App\Models\LabCode;
use App\Models\Result;
use App\Models\Sample;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\VAPSampleEntry;
use App\Services\InternalQualityControlEvidence;
use App\Services\InternalQualityControlReview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestView;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InternalQualityControlWorkspaceTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private VAPLab $lab;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->user = User::factory()->create(['is_active' => true]);
        $this->lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['user_id' => $this->user->id, 'lab_id' => $this->lab->id]);
        $this->grant('view_samples');
        $this->actingAs($this->user)->withSession(['active_lab_id' => $this->lab->id]);
    }

    private function grant(string $permission): void
    {
        $this->user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    /** @param array<string,mixed> $info
     * @param array<string,mixed> $attributes */
    private function lot(array $info = [], array $attributes = []): VAPSampleEntry
    {
        return VAPSampleEntry::factory()->create($attributes + [
            'lab_id' => $this->lab->id, 'sample_type' => 'RAW_MATERIAL',
            'client_submitted_info' => $info + [
                'request_origin' => 'internal', 'analysis_discipline' => 'chemistry', 'qc_decision' => 'hold_until_release',
            ],
        ]);
    }

    public function test_new_optional_budget_columns_preserve_released_control_evidence_until_an_approval_is_used(): void
    {
        $evidence = app(InternalQualityControlEvidence::class);
        $before = ['id' => 46, 'approved_value' => '10', 'uncertainty_value' => '0.5', 'uncertainty_coverage_factor' => '2.00'];
        $legacy = (new Result)->newFromBuilder([...$before, 'uncertainty_budget_id' => null, 'uncertainty_snapshot' => null]);
        $this->assertSame($before, $evidence->resultAttributes($legacy));
        $this->assertSame($evidence->fingerprint($before), $evidence->fingerprint($evidence->resultAttributes($legacy)));
        $legacy->forceFill(['uncertainty_budget_id' => 17, 'uncertainty_snapshot' => ['reference' => 'OI-0017', 'version' => 1]]);
        $first = $evidence->fingerprint($evidence->resultAttributes($legacy));
        $this->assertNotSame($evidence->fingerprint($before), $first);
        $legacy->uncertainty_snapshot = ['reference' => 'OI-0017', 'version' => 2];
        $this->assertNotSame($first, $evidence->fingerprint($evidence->resultAttributes($legacy)));
    }

    public function test_queue_and_reports_share_the_same_lab_and_pending_scope(): void
    {
        $this->lot(['request_origin' => 'client']);
        $this->lot([], ['sample_type' => 'AGUA']);
        $foreign = $this->lot([], ['lab_id' => VAPLab::factory()->create()->id]);
        $blank = $this->lot(['qc_release' => ['decision' => '']]);
        $this->lot(['qc_release' => ['decision' => 'released']]);
        $hold = $this->lot(['qc_release' => ['decision' => 'quarantined', 'notes' => 'Em curso.']]);
        $this->lot(['qc_release' => ['decision' => 'investigation_required']]);
        $this->lot(['qc_release' => ['decision' => 'rejected']]);
        $this->lot([], ['status' => 'CANCELADO']);
        $this->lot([], ['retention_status' => 'discarded']);

        $this->get(route('vap_samples.internal_qc'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('VAPSamples/InternalQualityControl')
                ->where('counts.total', 7)->where('counts.open', 3)->where('counts.pending', 1)
                ->where('counts.held', 2)->where('counts.closed', 4)
                ->has('samples.data', 3)->where('selected.id', $hold->id)
                ->where('selected.gate.current_decision.notes', 'Em curso.')
                ->missing('samples.data.0.client_submitted_info')->missing('samples.data.0.gate')
                ->where('permissions.decide', false)->where('permissions.add', false)->where('permissions.charts', false));
        $this->get(route('vap_samples.internal_qc', ['stage' => 'closed']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('samples.data', 4));
        $this->get(route('vap_samples.internal_qc', ['sample' => $foreign->id]))->assertNotFound();
        $this->get(route('vap_samples.reports', ['qc_release' => 'pending']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('samples.data', 1)->where('samples.data.0.id', $blank->id));
        $this->get(route('vap_samples.reports'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('internalQualityControl.total', 7)
                ->where('internalQualityControl.waiting_release', 1)->where('internalQualityControl.pending_release_decision', 1)
                ->where('internalQualityControl.by_release_decision.released', 1)
                ->where('internalQualityControl.by_discipline.chemistry', 7));
    }

    public function test_filters_match_literal_lot_supplier_and_product_and_only_load_one_review(): void
    {
        $expected = $this->lot(['lot' => 'L_12%', 'supplier_name' => 'Fornecedor do Sul', 'product_name' => 'Óleo de girassol', 'batch' => 'BT-352']);
        $this->lot(['lot' => 'Lx12A']);
        foreach (['L_12%', 'do sul', 'girassol', 'BT-352', $expected->code] as $term) {
            $this->get(route('vap_samples.internal_qc', ['search' => $term, 'discipline' => 'chemistry']))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('counts.total', 1)
                    ->where('selected.id', $expected->id)->where('selected.gate.status', 'pending_results')
                    ->where('selected.gate.can_release', false)->has('selected.gate.revision'));
        }
        $this->get(route('vap_samples.internal_qc', ['discipline' => 'microbiology']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('counts.total', 0)->where('selected', null));
        foreach (range(1, 10) as $index) {
            $this->lot(['lot' => 'L-'.$index]);
        }
        $this->get(route('vap_samples.internal_qc', ['page' => 999]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('samples.current_page', 2)->has('samples.data', 2));
    }

    public function test_decisions_are_authorized_versioned_and_never_accepted_for_inactive_or_client_samples(): void
    {
        $entry = $this->lot(['lot' => 'LOT-A']);
        $url = route('vap_samples.samples.internal-quality-control-decision', $entry);
        $payload = ['decision' => 'quarantined', 'notes' => 'Aguardar a confirmação do fornecedor.'];
        $this->patchJson($url, $payload)->assertForbidden();
        $this->grant('edit_samples');
        $this->patchJson($url, $payload)->assertJsonValidationErrors('revision');
        $review = $this->get(route('vap_samples.internal_qc', ['sample' => $entry->id]))->assertOk();
        $revision = data_get($review->viewData('page'), 'props.selected.gate.revision');
        $this->patchJson($url, ['decision' => 'quarantined', 'revision' => $revision, 'notes' => '   '])->assertJsonValidationErrors('notes');
        $this->patchJson($url, ['decision' => 'review_completed', 'revision' => $revision, 'notes' => 'Incompleta.', 'reference' => 'REV-01'])->assertJsonValidationErrors('decision');
        $entry->update(['client_submitted_info' => ['lot' => 'LOT-B'] + $entry->client_submitted_info]);
        $this->patchJson($url, $payload + ['revision' => $revision])->assertJsonValidationErrors('revision');
        $new = app(InternalQualityControlReview::class)->inspect($entry->fresh())['gate']['revision'];
        $this->patch($url, $payload + ['revision' => $new])->assertSessionHasNoErrors();
        $this->patchJson($url, $payload + ['revision' => $new])->assertJsonValidationErrors('revision');
        $this->assertCount(1, $entry->fresh()->client_submitted_info['qc_release_history']);
        $changed = $entry->fresh();
        $changed->update(['client_submitted_info' => ['lot' => 'LOT-C', 'conditioning_status' => 'restricted'] + $changed->client_submitted_info]);
        $this->get(route('vap_samples.internal_qc', ['sample' => $entry->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.gate.evidence_changed', true)
                ->where('selected.gate.changes', ['Identificação do lote ou fornecedor', 'Recepção e acondicionamento'])
                ->missing('selected.snapshot')->missing('selected.gate.current_decision.snapshot'));

        foreach ([$this->lot([], ['retention_status' => 'discarded']), $this->lot([], ['status' => 'CANCELADO']), $this->lot(['request_origin' => 'client'])] as $blocked) {
            $gate = app(InternalQualityControlReview::class)->inspect($blocked->fresh())['gate'];
            $this->patchJson(route('vap_samples.samples.internal-quality-control-decision', $blocked),
                $payload + ['revision' => $gate['revision'] ?? $new])->assertJsonValidationErrors('decision');
            $this->assertArrayNotHasKey('qc_release', $blocked->fresh()->client_submitted_info);
        }
        $this->withSession(['impersonate' => 1])->patchJson($url, $payload + ['revision' => $new])->assertForbidden();
    }

    public function test_repeat_plans_only_open_for_an_authorized_lab_operator_and_internal_lot(): void
    {
        $lot = $this->lot(['supplier_name' => 'Plan supplier', 'lot' => 'Do not copy']);
        $repeat = route('vap_samples.index', ['repeat_qc' => $lot->id]);
        $this->get($repeat)->assertForbidden();
        $this->grant('add_samples');
        $this->get($repeat)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('entryWorkflowDefaults.internal_qc.plan.supplier_name', 'Plan supplier')
            ->where('entryWorkflowDefaults.internal_qc.scope_changed', true)->missing('entryWorkflowDefaults.internal_qc.plan.lot'));
        $this->get(route('vap_samples.index', ['intake' => 'internal_qc']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('entryWorkflowDefaults.internal_qc.source', null));
        foreach ([$this->lot(['request_origin' => 'client']), $this->lot([], ['lab_id' => VAPLab::factory()->create()->id])] as $hidden) {
            $this->get(route('vap_samples.index', ['repeat_qc' => $hidden->id]))->assertNotFound();
        }
        $this->withSession(['impersonate' => 1])->get($repeat)->assertForbidden();
    }

    public function test_internal_record_is_lab_scoped_private_and_available_without_readings(): void
    {
        $lot = $this->lot(['supplier_name' => 'Comercial & Filhos <Lda>']);
        $url = route('vap_samples.internal_qc.record', $lot);
        $scan = route('vap_samples.internal_qc.open', $lot);
        $this->get($scan)->assertRedirect(route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $lot->id]));
        $record = $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $record->getContent());
        $this->assertStringContainsString('no-store', $record->headers->get('Cache-Control'));
        foreach ([$this->lot(['request_origin' => 'client']), $this->lot([], ['lab_id' => VAPLab::factory()->create()->id])] as $hidden) {
            $this->get(route('vap_samples.internal_qc.record', $hidden))->assertNotFound();
            $this->get(route('vap_samples.internal_qc.open', $hidden))->assertNotFound();
        }
        $this->user->revokePermissionTo('view_samples');
        $this->get($url)->assertForbidden();
        $this->get($scan)->assertForbidden();
    }

    public function test_an_unconfirmed_owner_does_not_expose_linked_codes_progress_or_results(): void
    {
        $foreign = Customer::query()->create(['name' => 'Outro cliente']);
        $product = CollectionProduct::query()->create(['customer_id' => $foreign->id]);
        $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);
        $sample = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        Result::query()->create(['sample_id' => $sample->id, 'code_id' => $code->id, 'approved_value' => '42']);
        $entry = $this->lot([], ['collection_product_id' => $product->id]);
        $this->get(route('vap_samples.internal_qc'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('selected.id', $entry->id)->where('selected.gate.status', 'requires_review')
            ->where('selected.lab_code', null)->where('selected.gate.can_release', false)
            ->missing('selected.gate.readings')->has('selected.analyses', 0)->where('samples.data.0.progress.total', 0));
        $this->get(route('vap_samples.internal_qc', ['search' => $code->code]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('counts.total', 0));
    }

    /** @return array<string,array{string}> */
    public static function evidenceChanges(): array
    {
        return [
            'approved value changes' => ['value'],
            'a repeat is requested' => ['counter'],
            'code is archived' => ['code'],
            'sample is archived' => ['sample'],
            'product ownership changes' => ['owner'],
        ];
    }

    #[DataProvider('evidenceChanges')]
    public function test_rechecks_follow_the_issued_sample_even_when_a_legacy_result_points_elsewhere(string $change): void
    {
        $product = CollectionProduct::query()->create();
        $unrelated = CollectionProduct::query()->create();
        $code = LabCode::query()->create(['collection_id' => $product->id, 'cl_month' => now()->format('y/m')]);
        $sample = Sample::query()->create(['cl_id' => $code->id, 'sample_month' => now()->format('y/m')]);
        $result = Result::query()->create(['sample_id' => $sample->id, 'code_id' => $code->id, 'collection_id' => $unrelated->id]);
        $release = ['qc_release' => ['decision' => 'released']];
        $lot = $this->lot($release, ['collection_product_id' => $product->id]);
        $other = $this->lot($release, ['collection_product_id' => $unrelated->id, 'lab_id' => VAPLab::factory()->create()->id]);
        match ($change) {
            'value' => $result->forceFill(['approved_value' => '0'])->save(),
            'counter' => CounterAnalysis::query()->create(['result_id' => $result->id, 'sample_id' => $sample->id, 'cl_id' => $code->id]),
            'code' => $code->delete(),
            'sample' => $sample->delete(),
            'owner' => $product->update(['customer_id' => Customer::query()->create(['name' => 'Outro titular'])->id]),
        };
        $this->assertSame('review_due', $lot->fresh()->qualityControlDecision());
        $this->assertSame('released', $other->fresh()->qualityControlDecision());
    }

    public function test_changing_a_released_lot_brings_it_back_for_review_and_does_not_replace_the_release(): void
    {
        $decision = ['decision' => 'released', 'notes' => 'Lote autorizado.', 'decided_at' => today()->toIso8601String()];
        $lot = $this->lot(['qc_release' => $decision, 'qc_release_history' => [$decision]]);
        $this->assertNull($lot->qc_recheck_required_at);
        $lot->update(['obs' => 'Nota operacional.']);
        $this->assertNull($lot->fresh()->qc_recheck_required_at);
        $lot->update(['client_submitted_info' => ['lot' => 'AC-338'] + $lot->client_submitted_info]);
        $this->assertNotNull($lot->fresh()->qc_recheck_required_at);
        $this->assertSame([$decision], $lot->fresh()->client_submitted_info['qc_release_history']);
        $this->get(route('vap_samples.internal_qc'))->assertInertia(fn (Assert $page) => $page
            ->where('counts.open', 1)->where('counts.held', 1)->where('counts.closed', 0)
            ->where('selected.decision', 'review_due')->where('selected.gate.current_decision.decision', 'released'));
        $this->get(route('vap_samples.reports', ['qc_release' => 'released']))->assertInertia(fn (Assert $page) => $page
            ->where('internalQualityControl.total', 0));
    }

    public function test_the_printed_record_leads_with_the_current_status_when_an_earlier_release_has_changed(): void
    {
        $decision = [
            'decision' => 'released', 'evidence' => str_repeat('a', 64), 'notes' => 'Lote autorizado.',
            'lot' => 'AG-441', 'reference' => 'BO-232', 'gate_totals_at_decision' => ['approved' => 3, 'results' => 3],
        ];
        $lot = $this->lot(['qc_release' => $decision, 'qc_release_history' => [$decision]]);
        $this->assertNull($lot->qc_recheck_required_at);
        $show = route('vap_samples.internal_qc', ['stage' => 'all', 'sample' => $lot->id]);
        $record = data_get($this->get($show)->assertOk()->viewData('page'), 'props.selected');
        $this->assertSame('review_due', $record['decision']);
        $this->assertSame('released', $record['gate']['current_decision']['decision']);
        $record['analyses'] = collect($record['analyses']);
        $render = fn (array $record): TestView => $this->view('PDFs.internal-quality-control', [
            'record' => $record, 'laboratory' => $this->lab->name, 'issuedAt' => now(),
        ]);

        $render($record)->assertSeeInOrder([
            'Reavaliação pendente.', 'Evidência alterada.', 'Identificação do lote', 'Estado actual',
            'Reavaliação pendente', 'Decisão anterior', 'Liberada para uso',
            'Histórico de decisões e revisões', 'Lote AG-441 · Referência BO-232 · 3 de 3 resultados aprovados', 'Lote autorizado.',
        ]);
        $record['gate']['reviewed'] = true;
        $render($record)->assertSeeInOrder(['Aguarda nova decisão.', 'Revisão técnica concluída.', 'Decisão anterior', 'Liberada para uso']);
        $record['gate']['can_change'] = false;
        $record['gate']['label'] = 'Amostra cancelada';
        $render($record)->assertSeeInOrder(['Amostra cancelada.', 'Estado actual', 'Amostra cancelada', 'Decisão anterior', 'Liberada para uso']);
    }
}
