<?php

namespace App\Support;

use App\Models\Complaint;
use App\Models\InternalAudit;
use App\Models\InventorySupplierAssessment;
use App\Models\ManagementReview;
use App\Models\Occurrence;
use App\Models\PersonnelQualification;
use App\Models\ProficiencyTest;
use App\Models\QualityObjective;
use App\Models\QualityRisk;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Models\VAPSampleEntry;
use Carbon\CarbonImmutable;

/**
 * What ISO/IEC 17025 (8.9.2) asks the management to look at, read from the records the
 * laboratory already keeps. Only what the reader may open is shown.
 */
class ManagementReviewInputs
{
    public function __construct(private readonly EnvironmentalMonitoring $environment, private readonly QualityIndicators $indicators) {}

    /**
     * From the day after the previous concluded review, or the last twelve months, up to the review itself.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public function period(ManagementReview $review): array
    {
        $to = CarbonImmutable::parse($review->review_date ?? today())->min(today())->endOfDay();
        $previous = $this->previous($review)?->review_date;

        return [
            'from' => $previous ? CarbonImmutable::parse($previous)->addDay()->startOfDay()->min($to->startOfDay()) : $to->subYear()->addDay()->startOfDay(),
            'to' => $to,
        ];
    }

    public function previous(ManagementReview $review): ?ManagementReview
    {
        return ManagementReview::query()->where('lab_id', $review->lab_id)->whereKeyNot($review->id)
            ->where('status', 'completed')->where('review_date', '<', $review->review_date)->latest('review_date')->latest('id')->first();
    }

    /** @return list<array{key: string, label: string, value: int, detail: string, alert: bool, url: string|null}> */
    public function for(User $user, ManagementReview $review): array
    {
        ['from' => $from, 'to' => $to] = $this->period($review);
        $labId = (int) $review->lab_id;
        $range = [$from, $to];
        $dates = [$from->toDateString(), $to->toDateString()];

        return array_values(array_filter([
            $user->can('view_samples') ? $this->samples($labId, $range) : null,
            ...($user->can('view_occurrences') ? [$this->nonConformities($labId, $range, $dates), $this->complaints($labId, $range), $this->occurrences($labId, $dates)] : []),
            $user->canAny(QualityObjective::READ) ? $this->objectives($labId, $dates) : null,
            $user->canAny(InternalAudit::READ) ? $this->audits($labId, $dates) : null,
            $user->canAny(QualityRisk::READ) ? $this->risks($labId) : null,
            $user->can('view_temperatures') ? $this->readings($labId, $dates) : null,
            $user->can('view_analysis') ? $this->proficiency($labId, $dates) : null,
            $user->can('view_isuppliers') ? $this->suppliers($labId, $dates) : null,
            $user->can('view_users') ? $this->competence($labId) : null,
        ]));
    }

    /** @param array{CarbonImmutable, CarbonImmutable} $range */
    private function samples(int $labId, array $range): array
    {
        $received = fn (array $range): int => VAPSampleEntry::query()->where('lab_id', $labId)->whereBetween('received_at', $range)->count();
        $count = $received($range);
        $days = (int) $range[0]->diffInDays($range[1]) + 1;
        $before = $received([$range[0]->subDays($days), $range[0]->subSecond()]);
        $change = $before > 0 ? (int) round(($count - $before) / $before * 100) : null;

        return $this->input('samples', 'Amostras recebidas', $count, $change === null
            ? 'Sem período anterior para comparar'
            : ($change === 0 ? 'O mesmo volume do período anterior' : abs($change).'% '.($change > 0 ? 'acima' : 'abaixo').' do período anterior'),
            false, route('vap_samples.reports'));
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}  $range
     * @param  array{string, string}  $dates
     */
    private function nonConformities(int $labId, array $range, array $dates): array
    {
        $counts = VAPNonConformity::query()->where('lab_id', $labId)->whereBetween('reported_at', $range)->toBase()
            ->selectRaw("count(*) as total, count(case when status in ('opened', 'in_progress') then 1 end) as open,
                count(case when status in ('opened', 'in_progress') and due_date < ? then 1 end) as overdue", [now()])->first();

        return $this->input('non_conformities', 'Não conformidades', $counts->total, $this->outstanding($counts->total, $counts->open, $counts->overdue), $counts->overdue > 0,
            route('vap_non_conformities.index', ['start_date' => $dates[0], 'end_date' => $dates[1]]));
    }

    /** @param array{CarbonImmutable, CarbonImmutable} $range */
    private function complaints(int $labId, array $range): array
    {
        $counts = Complaint::query()->where('lab_id', $labId)->whereBetween('received_at', $range)->toBase()
            ->selectRaw("count(*) as total, count(case when status in ('open', 'in_review') then 1 end) as open")->first();

        return $this->input('complaints', 'Reclamações', $counts->total, match (true) {
            (int) $counts->total === 0 => 'Nenhuma no período',
            $counts->open > 0 => "{$counts->open} por responder",
            default => 'Todas com resposta',
        }, $counts->open > 0, route('complaints.index'));
    }

    /** @param array{string, string} $dates */
    private function occurrences(int $labId, array $dates): array
    {
        $counts = Occurrence::query()->where('lab_id', $labId)->whereBetween('date_reported', $dates)->toBase()
            ->selectRaw('count(*) as total, count(case when date_resolved is null and date_closed is null then 1 end) as open,
                count(case when date_resolved is null and date_closed is null and implementation_date < ? then 1 end) as overdue', [today()])->first();

        return $this->input('occurrences', 'Ocorrências', $counts->total, $this->outstanding($counts->total, $counts->open, $counts->overdue), $counts->overdue > 0,
            route('occurrences.index', ['date' => ['start' => $dates[0], 'end' => $dates[1]]]));
    }

    /** @param array{string, string} $dates */
    private function readings(int $labId, array $dates): array
    {
        $readings = $this->environment->query($labId, ['from' => $dates[0], 'to' => $dates[1]]);
        $total = (clone $readings)->count();
        $outside = (clone $readings)->where('status', 'critical')->count();

        return $this->input('environment', 'Leituras fora dos limites', $outside, $total === 0 ? 'Sem leituras no período' : "em {$total} leituras ambientais", $outside > 0,
            route('environmental-conditions.index', ['status' => 'critical', 'from' => $dates[0], 'to' => $dates[1]]));
    }

    /** @param array{string, string} $dates */
    private function proficiency(int $labId, array $dates): array
    {
        $counts = ProficiencyTest::query()->where('lab_id', $labId)->whereRaw('cast('.ProficiencyTest::DEADLINE_SQL.' as date) between ? and ?', $dates)->toBase()
            ->selectRaw("count(*) as total, count(case when outcome in ('questionable', 'unsatisfactory') then 1 end) as failed")->first();

        return $this->input('proficiency', 'Ensaios de proficiência', $counts->total, match (true) {
            (int) $counts->total === 0 => 'Nenhum no período',
            $counts->failed > 0 => "{$counts->failed} com resultado a rever",
            default => 'Nenhum resultado a rever',
        }, $counts->failed > 0, route('proficiency_tests.index'));
    }

    /** @param array{string, string} $dates */
    private function suppliers(int $labId, array $dates): array
    {
        $assessments = fn () => InventorySupplierAssessment::query()->where('lab_id', $labId);
        $risk = $assessments()->where('is_active', true)->whereIn('risk_level', ['high', 'critical'])->distinct()->count('inventory_item_supplier_id');

        return $this->input('suppliers', 'Avaliações de fornecedores', $assessments()->whereBetween('assessment_date', $dates)->count(),
            $risk > 0 ? ($risk === 1 ? '1 fornecedor de risco elevado' : "{$risk} fornecedores de risco elevado") : 'Nenhum fornecedor de risco elevado', $risk > 0, route('supplier-assessments.index'));
    }

    private function competence(int $labId): array
    {
        $qualifications = fn () => PersonnelQualification::query()->where('lab_id', $labId)->where('is_active', true);
        $total = $qualifications()->count();
        $expired = $qualifications()->whereDate('authorized_until', '<', today())->count();

        return $this->input('competence', 'Competências autorizadas', $total, match (true) {
            $total === 0 => 'Nenhuma registada',
            $expired > 0 => "{$expired} fora de validade",
            default => 'Todas dentro da validade',
        }, $expired > 0, route('users.index'));
    }

    /** @param array{string, string} $dates */
    private function audits(int $labId, array $dates): array
    {
        $audits = InternalAudit::query()->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED)->whereBetween('planned_until', $dates)->withCount(['checks as findings_count' => fn ($query) => $query->where('verdict', 'nonconform')])->get();
        $open = $audits->whereIn('status', InternalAudit::OPEN)->count();
        $findings = (int) $audits->sum('findings_count');

        return $this->input('audits', 'Auditorias', $audits->count(), match (true) {
            $audits->isEmpty() => 'Nenhuma prevista no período',
            $open > 0 => "{$open} por encerrar",
            $findings > 0 => $findings === 1 ? '1 não conforme encontrado' : "{$findings} não conformes encontrados",
            default => 'Todas encerradas, sem não conformes',
        }, $audits->isEmpty() || $open > 0, route('internal-audits.index'));
    }

    private function risks(int $labId): array
    {
        $risks = QualityRisk::query()->where('lab_id', $labId)->where('status', 'open')->get();
        $serious = $risks->where('kind', 'risk')->filter(fn (QualityRisk $risk): bool => in_array(QualityRisk::level($risk->likelihood, $risk->impact), ['high', 'critical'], true))->count();

        return $this->input('risks', 'Riscos e oportunidades', $risks->count(), match (true) {
            $risks->isEmpty() => 'Nenhum registado',
            $serious > 0 => $serious === 1 ? '1 risco alto ou crítico' : "{$serious} riscos altos ou críticos",
            default => 'Nenhum risco alto',
        }, $serious > 0, route('risks.index'));
    }

    /** @param array{string, string} $dates */
    private function objectives(int $labId, array $dates): array
    {
        $measured = QualityObjective::query()->where('lab_id', $labId)->where('starts_on', '<=', $dates[1])->with('measurements')->get()
            ->map(fn (QualityObjective $objective): ?bool => collect($objective->track($this->indicators, 60))->last(fn (array $period): bool => $period['closed'] && $period['met'] !== null && $period['end'] >= $dates[0] && $period['end'] <= $dates[1])['met'] ?? null);
        $missed = $measured->filter(fn (?bool $met): bool => $met === false)->count();

        return $this->input('objectives', 'Objectivos da qualidade', $measured->count(), match (true) {
            $measured->isEmpty() => 'Nenhum definido',
            $measured->filter(fn (?bool $met): bool => $met !== null)->isEmpty() => 'Sem valores no período',
            $missed > 0 => $missed === 1 ? '1 por cumprir' : "{$missed} por cumprir",
            default => 'Todos cumpridos',
        }, $missed > 0, route('quality-objectives.index'));
    }

    private function outstanding(int|string $total, int|string $open, int|string $overdue): string
    {
        if ((int) $total === 0) {
            return 'Nenhuma no período';
        }

        if ((int) $open === 0) {
            return 'Todas tratadas';
        }

        return "{$open} em aberto".((int) $overdue > 0 ? ", {$overdue} fora do prazo" : '');
    }

    /** @return array{key: string, label: string, value: int, detail: string, alert: bool, url: string|null} */
    private function input(string $key, string $label, int|string $value, string $detail, bool $alert, ?string $url): array
    {
        return ['key' => $key, 'label' => $label, 'value' => (int) $value, 'detail' => $detail, 'alert' => $alert, 'url' => $url];
    }
}
