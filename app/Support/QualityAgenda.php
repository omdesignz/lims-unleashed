<?php

namespace App\Support;

use App\Models\CalibrationStandard;
use App\Models\ControlChart;
use App\Models\InternalAudit;
use App\Models\ManagementReview;
use App\Models\MethodValidation;
use App\Models\Occurrence;
use App\Models\ProficiencyTest;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Models\VAPNonConformity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** What the quality tools are waiting for, in one list, and how much each of them holds. Only what the reader may open. */
final class QualityAgenda
{
    /** How far ahead a date starts to matter. */
    private const DAYS = 45;

    public function __construct(private readonly QualityIndicators $indicators) {}

    /** @return list<array{tool: string, reference: ?string, title: string, note: string, due: ?string, url: string}> */
    public function items(User $user, int $labId): array
    {
        $limit = today()->addDays(self::DAYS)->toDateString();

        return collect()
            ->concat($user->canAny(InternalAudit::READ) ? $this->audits($labId, $limit) : [])
            ->concat($user->canAny(QualityRisk::READ) ? $this->risks($labId, $limit) : [])
            ->concat($user->canAny(QualityObjective::READ) ? $this->objectives($labId) : [])
            ->concat($user->canAny(MethodValidation::READ) ? $this->validations($labId, $limit) : [])
            ->concat($user->canAny(UncertaintyBudget::READ) ? $this->budgets($labId, $limit) : [])
            ->concat($user->can('view_proficiency_tests') ? $this->rounds($labId, $limit) : [])
            ->concat($user->can('view_occurrences') ? $this->nonConformities($labId, $limit) : [])
            ->values()->all();
    }

    /** @return array<string, int> */
    public function counts(int $labId): array
    {
        return [
            'audits' => InternalAudit::query()->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED)->where('planned_from', '<=', today()->endOfYear()->toDateString())->where('planned_until', '>=', today()->startOfYear()->toDateString())->count(),
            'risks' => QualityRisk::query()->where('lab_id', $labId)->where('status', 'open')->count(),
            'impartiality' => QualityRisk::query()->where('lab_id', $labId)->where('status', 'open')->where('area', 'impartiality')->count(),
            'objectives' => QualityObjective::query()->where('lab_id', $labId)->where('status', 'active')->count(),
            'validations' => MethodValidation::query()->where('lab_id', $labId)->where('status', MethodValidation::APPROVED)->count(),
            'budgets' => UncertaintyBudget::query()->where('lab_id', $labId)->where('status', UncertaintyBudget::APPROVED)->count(),
            'charts' => ControlChart::query()->where('lab_id', $labId)->where('status', 'active')->count(),
            'rounds' => ProficiencyTest::query()->where('lab_id', $labId)->where('status', '!=', 'closed')->count(),
            'standards' => CalibrationStandard::query()->where('lab_id', $labId)->where('status', 'active')->count(),
            'occurrences' => Occurrence::query()->where('lab_id', $labId)->whereNull('date_resolved')->whereNull('date_closed')->count(),
            'reviews' => ManagementReview::query()->where('lab_id', $labId)->count(),
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    private function audits(int $labId, string $limit): Collection
    {
        return InternalAudit::query()->where('lab_id', $labId)->whereIn('status', InternalAudit::OPEN)->where('planned_from', '<=', $limit)->with('leadAuditor:id,name')->orderBy('planned_until')->limit(30)->get()
            ->map(function (InternalAudit $audit): array {
                $waiting = $audit->status === InternalAudit::PLANNED;

                return $this->item('audits', $audit->reference(), $audit->title, ($waiting ? 'Auditoria por iniciar' : 'Auditoria a decorrer').', '.($audit->leadAuditor?->name ?? $audit->external_auditor ?? 'sem auditor'),
                    ($waiting && ! $audit->isLate() ? $audit->planned_from : $audit->planned_until)->toDateString(), route('internal-audits.show', $audit));
            });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function risks(int $labId, string $limit): Collection
    {
        return QualityRisk::query()->where('lab_id', $labId)->where('status', 'open')->with('owner:id,name')->orderByRaw('likelihood * impact desc')->get()
            ->map(function (QualityRisk $risk) use ($limit): ?array {
                $treatment = $risk->plan_done_at === null ? $risk->due_at?->toDateString() : null;
                $due = collect([$treatment, $risk->next_review_at?->toDateString()])->filter()->sort()->first();
                $unplanned = in_array('no_plan', $risk->issues(), true);
                if (! $unplanned && ($due === null || $due > $limit)) {
                    return null;
                }

                return $this->item('risks', $risk->reference(), $risk->title, $unplanned ? 'Risco alto sem tratamento definido' : ($due === $treatment ? 'Concluir o tratamento' : 'Avaliar de novo').', '.($risk->owner?->name ?? 'sem responsável'), $unplanned ? null : $due, route('risks.show', $risk));
            })->filter()->take(30)->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function objectives(int $labId): Collection
    {
        return QualityObjective::query()->where('lab_id', $labId)->where('status', 'active')->with('measurements')->orderBy('id')->limit(50)->get()->map(function (QualityObjective $objective): ?array {
            $ended = collect($objective->track($this->indicators, 3))->where('closed', true);
            $missing = $objective->source === QualityObjective::MANUAL ? $ended->whereNull('value') : collect();
            $last = $ended->last();

            return match (true) {
                $missing->isNotEmpty() => $this->item('objectives', null, $objective->title, 'Falta registar o valor do período', $missing->first()['end'], route('quality-objectives.show', $objective)),
                $last !== null && $last['met'] === false && blank($last['note']) => $this->item('objectives', null, $objective->title, 'Último período fora do pretendido e sem explicação', $last['end'], route('quality-objectives.show', $objective)),
                default => null,
            };
        })->filter()->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function validations(int $labId, string $limit): Collection
    {
        return MethodValidation::query()->where('lab_id', $labId)->where('status', MethodValidation::APPROVED)->where('review_due_at', '<=', $limit)->orderBy('review_due_at')->limit(30)->get()
            ->map(fn (MethodValidation $validation): array => $this->item('validations', $validation->reference(), $validation->title, 'Rever o estudo do método', $validation->review_due_at->toDateString(), route('method-validations.show', $validation)));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function budgets(int $labId, string $limit): Collection
    {
        return UncertaintyBudget::query()->where('lab_id', $labId)->where('review_due_at', '<=', $limit)->orderBy('review_due_at')->limit(30)->get()
            ->map(fn (UncertaintyBudget $budget): array => $this->item('budgets', $budget->reference(), $budget->title, 'Rever o orçamento de incerteza', $budget->review_due_at->toDateString(), route('uncertainty-budgets.show', $budget)));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function rounds(int $labId, string $limit): Collection
    {
        return ProficiencyTest::query()->where('lab_id', $labId)->where('status', '!=', 'closed')->orderByRaw(ProficiencyTest::DEADLINE_SQL)->limit(100)->get()
            ->filter(fn (ProficiencyTest $round): bool => in_array($round->deadlineState(), ['overdue', 'due_soon'], true) && $round->deadlineDate()->toDateString() <= $limit)->take(30)
            ->map(fn (ProficiencyTest $round): array => $this->item('rounds', $round->round_reference, $round->name ?: 'Ronda de proficiência', 'Entregar os resultados da ronda', $round->deadlineDate()->toDateString(), route('proficiency_tests.show', $round)))->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function nonConformities(int $labId, string $limit): Collection
    {
        return VAPNonConformity::query()->where('lab_id', $labId)->whereIn('status', ['opened', 'in_progress'])
            ->where(fn (Builder $query) => $query->where('due_date', '<=', $limit.' 23:59:59')->orWhere(fn (Builder $query) => $query->whereNull('due_date')->whereIn('severity', ['high', 'critical'])))
            ->orderByRaw('due_date nulls first')->limit(30)->get(['id', 'nc_number', 'title', 'due_date', 'occurrence_area'])
            ->map(fn (VAPNonConformity $record): array => $this->item('non_conformities', $record->nc_number, $record->title, $record->due_date === null ? 'Não conformidade grave sem prazo' : ($record->occurrence_area === 'procurement_receipt' ? 'Desvio na recepção por resolver' : 'Não conformidade por resolver'),
                $record->due_date?->toDateString(), route('vap_non_conformities.show', $record)));
    }

    /** @return array{tool: string, reference: ?string, title: string, note: string, due: ?string, url: string} */
    private function item(string $tool, ?string $reference, string $title, string $note, ?string $due, string $url): array
    {
        return ['tool' => $tool, 'reference' => $reference, 'title' => $title, 'note' => $note, 'due' => $due, 'url' => $url];
    }
}
