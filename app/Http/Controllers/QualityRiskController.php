<?php

namespace App\Http\Controllers;

use App\Http\Requests\QualityRiskRequest;
use App\Models\AuditCheck;
use App\Models\QualityRisk;
use App\Models\QualityRiskRating;
use App\Services\LaboratoryWorkflowOwnership;
use App\Services\SampleLaboratoryAccess;
use App\Settings\GeneralSettings;
use App\Support\PdfResponse;
use App\Support\QualityRecords;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PDF;

final class QualityRiskController extends Controller
{
    public function __construct(
        private readonly SampleLaboratoryAccess $access,
        private readonly LaboratoryWorkflowOwnership $ownership,
        private readonly QualityRecords $records,
    ) {}

    public function index(Request $request): Response
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);
        $labId = $this->access->activeLabId();
        $canManage = $this->canManage($request);
        $found = $request->validate(['audit_check' => ['nullable', 'integer', 'min:1']])['audit_check'] ?? null;

        return Inertia::render('QMS/Risks', [
            'canManage' => $canManage, 'labId' => $labId,
            'risks' => $this->all($labId)->map($this->card(...)),
            ...$this->words(),
            ...($canManage ? ['people' => $this->people($labId), 'draft' => $found ? $this->fromAudit($labId, (int) $found) : null] : []),
        ]);
    }

    public function show(Request $request, int $risk): Response
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);
        $risk = QualityRisk::query()->where('lab_id', $this->access->activeLabId())->with(['owner:id,name', 'ratings.ratedBy:id,name', 'auditCheck'])->findOrFail($risk);
        $canManage = $this->canManage($request);

        return Inertia::render('QMS/Risk', [
            'canManage' => $canManage,
            'risk' => [
                ...$this->card($risk), ...$risk->only(['lab_id', 'cause', 'effect', 'controls', 'plan', 'review_interval_months']), 'revision' => $risk->revision(),
                'closed_at' => $risk->closed_at?->toIso8601String(), 'audit' => $risk->auditCheck ? ['id' => $risk->auditCheck->audit_id, 'reference' => $risk->auditCheck->reference()] : null,
            ],
            'ratings' => $risk->ratings->map(fn (QualityRiskRating $rating): array => [
                ...$rating->only(['id', 'likelihood', 'impact', 'note']), 'level' => QualityRisk::level($rating->likelihood, $rating->impact),
                'by' => $rating->ratedBy?->name, 'at' => $rating->rated_at->toIso8601String(),
            ]),
            'history' => $risk->recentHistory(),
            ...$this->words(),
            ...($canManage ? ['people' => $this->people($risk->lab_id)] : []),
        ]);
    }

    public function store(QualityRiskRequest $request): RedirectResponse
    {
        $risk = DB::transaction(function () use ($request): QualityRisk {
            $values = $request->values();
            $values['next_review_at'] ??= isset($values['review_interval_months']) ? today()->addMonths((int) $values['review_interval_months'])->toDateString() : null;
            $risk = $this->records->create($request, QualityRisk::class, [...$values, 'created_by_id' => $request->user()->id], $values['kind'] === 'opportunity' ? 'Registou a oportunidade' : 'Registou o risco');
            $this->keepRating($request, $risk, 'Primeira avaliação');

            return $risk;
        });

        return to_route('risks.show', $risk)->with('success', $risk->kind === 'opportunity' ? 'Oportunidade registada.' : 'Risco registado.');
    }

    public function update(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        $this->records->change($request, QualityRisk::class, $risk, 'updated', 'Alterou o registo', function (QualityRisk $risk) use ($request): void {
            $this->ensureOpen($risk);
            $values = $request->values();
            // A new plan has still to be carried out.
            if ($risk->plan_done_at !== null && ($values['plan'] ?? null) !== $risk->plan) {
                $values['plan_done_at'] = null;
            }
            $risk->fill($values);
        });

        return back()->with('success', 'Registo guardado.');
    }

    /** Looks at it again: the rating changes, the one before stays, and the next date is set. */
    public function rate(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        DB::transaction(function () use ($request, $risk): void {
            $values = $request->values();
            $closing = (bool) ($values['close'] ?? false);
            $risk = $this->records->change($request, QualityRisk::class, $risk, $closing ? 'closed' : 'rated', $closing ? 'Avaliou e encerrou' : 'Avaliou de novo', function (QualityRisk $risk) use ($values, $closing): void {
                $this->ensureOpen($risk);
                $risk->fill([
                    ...Arr::only($values, ['likelihood', 'impact']),
                    'next_review_at' => $closing ? null : $values['next_review_at'] ?? ($risk->review_interval_months ? today()->addMonths($risk->review_interval_months) : null),
                    ...(($values['plan_done'] ?? false) && $risk->plan_done_at === null ? ['plan_done_at' => now()] : []),
                    ...($closing ? ['status' => 'closed', 'closed_at' => now()] : []),
                ]);
                // Rating it the same is still having looked at it.
                $risk->updated_at = now();
            });
            $this->keepRating($request, $risk, $values['note']);
        });

        return back()->with('success', 'Avaliação guardada.');
    }

    public function reopen(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        $this->records->change($request, QualityRisk::class, $risk, 'reopened', 'Reabriu o registo', fn (QualityRisk $risk) => $risk->fill(['status' => 'open', 'closed_at' => null]));

        return back()->with('success', 'Registo reaberto.');
    }

    public function destroy(QualityRiskRequest $request, int $risk): RedirectResponse
    {
        $this->records->archive($request, QualityRisk::class, $risk, 'Arquivou o registo');

        return to_route('risks.index')->with('success', 'Registo arquivado.');
    }

    public function exportPdf(Request $request): HttpResponse
    {
        abort_unless($request->user()->canAny(QualityRisk::READ), 403);

        return PdfResponse::download(PDF::loadView('PDFs.risk-register', [
            'risks' => $this->all($this->access->activeLabId())->where('status', 'open'), 'settings' => app(GeneralSettings::class),
        ], [], ['format' => 'A4-L']), 'riscos-e-oportunidades-'.now()->format('Ymd-His').'.pdf');
    }

    private function keepRating(QualityRiskRequest $request, QualityRisk $risk, string $note): void
    {
        $risk->ratings()->create([...$risk->only(['likelihood', 'impact']), 'note' => $note, 'rated_by_id' => $request->user()->id, 'rated_at' => now()]);
    }

    private function ensureOpen(QualityRisk $risk): void
    {
        if ($risk->status !== 'open') {
            throw ValidationException::withMessages(['revision' => 'O registo está encerrado. Reabra-o para o alterar.']);
        }
    }

    /** @return Collection<int, QualityRisk> The most serious first. */
    private function all(int $labId): Collection
    {
        return QualityRisk::query()->where('lab_id', $labId)->with(['owner:id,name', 'ratings'])->orderBy('status', 'desc')->orderByRaw('likelihood * impact desc')->orderBy('id')->get();
    }

    /** @return array<string, mixed> */
    private function card(QualityRisk $risk): array
    {
        $before = $risk->ratings->count() > 1 ? $risk->ratings[$risk->ratings->count() - 2] : null;

        return [
            ...$risk->only(['id', 'kind', 'area', 'title', 'likelihood', 'impact', 'target_likelihood', 'target_impact', 'treatment', 'status', 'owner_id']),
            'reference' => $risk->reference(), 'score' => $risk->likelihood * $risk->impact, 'level' => QualityRisk::level($risk->likelihood, $risk->impact),
            'before' => $before ? $before->likelihood * $before->impact : null, 'owner' => $risk->owner?->name, 'has_plan' => filled($risk->plan),
            'due_at' => $risk->due_at?->toDateString(), 'plan_done_at' => $risk->plan_done_at?->toIso8601String(), 'next_review_at' => $risk->next_review_at?->toDateString(),
            'issues' => $risk->issues(),
        ];
    }

    /** @return array<string, mixed> An improvement or an observation an audit found, ready to be rated. */
    private function fromAudit(int $labId, int $id): array
    {
        $check = AuditCheck::query()->where('lab_id', $labId)->findOrFail($id);

        return [
            'audit_check_id' => $check->id, 'kind' => $check->verdict === 'opportunity' ? 'opportunity' : 'risk', 'title' => Str::limit((string) $check->evidence, 190, '…'),
            'cause' => trim("Auditoria {$check->reference()}. {$check->evidence}"),
        ];
    }

    /** @return array<string, mixed> */
    private function words(): array
    {
        return ['areas' => QualityRisk::AREAS, 'kinds' => QualityRisk::KINDS, 'treatments' => QualityRisk::TREATMENTS];
    }

    private function people(int $labId): Collection
    {
        return $this->ownership->eligibleUsers($labId)->orderBy('name')->get(['id', 'name']);
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can(QualityRisk::MANAGE) && ! $request->session()->has('impersonate');
    }
}
