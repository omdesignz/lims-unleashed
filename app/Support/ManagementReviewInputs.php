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
use App\Services\AuditFindings;
use App\Services\ObjectiveRegister;
use App\Services\ProficiencyCoverage;
use App\Services\RiskRegister;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What ISO/IEC 17025 (8.9.2) asks the management to look at, read from the records the
 * laboratory already keeps. Only what the reader may open is shown.
 */
class ManagementReviewInputs
{
    public function __construct(private readonly EnvironmentalMonitoring $environment, private readonly ObjectiveRegister $objectiveRegister, private readonly AuditFindings $findings, private readonly RiskRegister $riskRegister, private readonly ComplaintQuery $complaints) {}

    /**
     * From the day after the previous concluded review, or the last twelve months, up to the review itself.
     *
     * @return array{from: CarbonImmutable, to: CarbonImmutable}
     */
    public function period(ManagementReview $review, ?ManagementReview $last = null): array
    {
        $to = CarbonImmutable::parse($review->period_to ?? $review->review_date ?? today())->min(today())->endOfDay();
        $last ??= $this->previous($review);
        $previous = data_get($last?->minutes, 'period.to') ?? $last?->period_to ?? $last?->review_date;

        return [
            'from' => $review->period_from
                ? CarbonImmutable::parse($review->period_from)->startOfDay()->min($to->startOfDay())
                : ($previous ? CarbonImmutable::parse($previous)->addDay()->startOfDay()->min($to->startOfDay()) : $to->subYear()->addDay()->startOfDay()),
            'to' => $to,
        ];
    }

    public function previous(ManagementReview $review): ?ManagementReview
    {
        return ManagementReview::query()->where('lab_id', $review->lab_id)->whereKeyNot($review->id)
            ->where('status', 'completed')->where('review_date', '<', $review->review_date)->latest('review_date')->latest('id')->first();
    }

    /**
     * @param  array{from:CarbonImmutable, to:CarbonImmutable}|null  $period
     * @return list<array{key: string, label: string, value: int, detail: string, alert: bool, url: string|null, period_detail?:string}>
     */
    public function for(User $user, ManagementReview $review, ?Collection $pending = null, ?array $period = null): array
    {
        ['from' => $from, 'to' => $to] = $period ?? $this->period($review);
        $labId = (int) $review->lab_id;
        $range = [$from, $to];
        $dates = [$from->toDateString(), $to->toDateString()];

        return array_values(array_filter([
            $user->can('view_ratings') ? $this->satisfaction($labId, $from, $to) : null,
            $user->can('view_samples') ? $this->samples($labId, $range) : null,
            ...($user->can('view_occurrences') ? [$this->nonConformities($labId, $range, $dates), $this->complaints($labId, $range), $this->occurrences($labId, $dates)] : []),
            $user->canAny(QualityObjective::READ) ? $this->objectives($user, $labId, $dates) : null,
            $user->canAny(InternalAudit::READ) ? $this->audits($user, $labId, $dates, $pending) : null,
            $user->canAny(QualityRisk::READ) ? $this->risks($user, $labId, $dates) : null,
            $user->can('view_temperatures') ? $this->readings($labId, $dates) : null,
            ($user->hasRole('admin') || $user->can('view_proficiency_tests')) ? $this->proficiency($labId, $dates) : null,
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
                count(case when status in ('opened', 'in_progress') and due_date < ? then 1 end) as overdue,
                count(case when status = 'resolved' then 1 end) as awaiting", [now()])->first();

        $detail = $counts->awaiting > 0
            ? "{$counts->open} em aberto · {$counts->awaiting} por verificar ou encerrar"
            : $this->outstanding($counts->total, $counts->open, $counts->overdue);

        return $this->input('non_conformities', 'Não conformidades', $counts->total, $detail, $counts->overdue > 0 || $counts->awaiting > 0,
            route('vap_non_conformities.index', ['start_date' => $dates[0], 'end_date' => $dates[1]]))
            + ['period_detail' => 'Registadas no período · '.($counts->total - $counts->open - $counts->awaiting).' com processo encerrado'];
    }

    /** @param array{CarbonImmutable, CarbonImmutable} $range */
    private function complaints(int $labId, array $range): array
    {
        $start = $range[0]->toDateString();
        $end = $range[1]->toDateString();
        $summary = $this->complaints->period($labId, $start, $end);
        $detail = ["{$summary['portal']} pelo portal", "{$summary['accepted']} com resposta aceite", "{$summary['reopened']} reabertas"];
        if ($summary['measured']) {
            $detail[] = "{$summary['missed']} de {$summary['measured']} respostas fora do prazo";
        }
        if ($summary['silent']) {
            $detail[] = "{$summary['silent']} encerradas sem retorno";
        }
        foreach (array_slice($summary['categories'], 0, 2) as $group) {
            $detail[] = Complaint::CATEGORIES[$group['type']].' ('.$group['total'].')';
        }

        return $this->input('complaints', 'Reclamações', $summary['total'], match (true) {
            $summary['total'] === 0 => 'Nenhuma no período',
            $summary['open'] > 0 => "{$summary['open']} por responder",
            default => 'Todas com resposta',
        }, $summary['open'] + $summary['follow_up'] > 0, route('complaints.index', ['start_date' => $start, 'end_date' => $end]))
            + ['period_detail' => $summary['total'] ? implode(' · ', $detail) : 'Nenhuma no período', 'indicators' => $summary];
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
        $unresolved = (clone $readings)->unresolved()->count();
        $pending = (clone $readings)->whereNotIn('status', ['within_limits', 'critical'])->count();

        return $this->input('environment', 'Leituras fora dos limites', $outside, $total === 0 ? 'Sem leituras no período' : "em {$total} leituras ambientais · {$unresolved} por tratar · {$pending} por avaliar", $outside > 0 || $pending > 0,
            route('environmental-conditions.index', ['status' => $outside ? 'critical' : ($pending ? 'pending' : null), 'from' => $dates[0], 'to' => $dates[1]]));
    }

    /** @param array{string, string} $dates */
    private function proficiency(int $labId, array $dates): array
    {
        $counts = ProficiencyTest::query()->where('lab_id', $labId)->whereRaw('cast('.ProficiencyTest::DEADLINE_SQL.' as date) between ? and ?', $dates)->toBase()
            ->selectRaw("count(*) as total, count(case when outcome in ('questionable', 'unsatisfactory') then 1 end) as failed")->first();

        $gaps = app(ProficiencyCoverage::class)->entries($labId)->whereIn('state', ['missing', 'overdue'])->count();
        $results = match (true) {
            (int) $counts->total === 0 => 'Nenhum no período',
            $counts->failed > 0 => "{$counts->failed} com resultado a rever",
            default => 'Nenhum resultado a rever',
        };

        return $this->input('proficiency', 'Ensaios de proficiência', $counts->total,
            $results.($gaps === 0 ? '' : ($gaps === 1 ? ' · 1 parâmetro do plano por cobrir' : " · {$gaps} parâmetros do plano por cobrir")),
            $counts->failed > 0 || $gaps > 0, $gaps > 0 ? route('proficiency_tests.index', ['view' => 'plan']) : route('proficiency_tests.index'));
    }

    /** @param array{string, string} $dates */
    private function suppliers(int $labId, array $dates): array
    {
        $assessments = fn () => InventorySupplierAssessment::query()->where('lab_id', $labId);
        $risk = InventorySupplierAssessment::current($labId)->whereIn('risk_level', ['high', 'critical'])->count();

        return $this->input('suppliers', 'Avaliações de fornecedores', $assessments()->whereIn('phase', ['legacy', 'decided'])->whereBetween('assessment_date', $dates)->count(),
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
    private function audits(User $user, int $labId, array $dates, ?Collection $pending): array
    {
        $audits = InternalAudit::query()->where('lab_id', $labId)->where('status', '!=', InternalAudit::CANCELLED)->whereBetween('planned_until', $dates)->withCount(['checks as findings_count' => fn ($query) => $query->where('verdict', 'nonconform')])->get();
        $open = $audits->whereIn('status', InternalAudit::OPEN)->count();
        $findings = (int) $audits->sum('findings_count');

        $detail = match (true) {
            $audits->isEmpty() => 'Nenhuma prevista no período',
            $open > 0 => "{$open} por encerrar",
            $findings > 0 => $findings === 1 ? '1 não conformidade' : "{$findings} não conformidades",
            default => 'Todas encerradas, sem não conformidades',
        };

        $periodDetail = $detail;
        $pending ??= $this->findings->pending($labId, $user);
        if ($pending->isNotEmpty()) {
            $late = $pending->where('follow_up.late', true)->count();
            $failed = $pending->where('follow_up.stage', 'rework')->count();
            $detail .= ' · Hoje, '.$pending->count().($pending->count() === 1 ? ' constatação pendente' : ' constatações pendentes').' em todos os ciclos';
            $detail .= $late ? " · {$late} em atraso" : '';
            $detail .= $failed ? " · {$failed} com acções ineficazes" : '';
        }

        return $this->input('audits', 'Auditorias', $audits->count(), $detail,
            $audits->isEmpty() || $open > 0 || $pending->isNotEmpty(), route('internal-audits.index', $pending->isNotEmpty() ? ['queue' => 'all'] : []))
            + ['period_detail' => $periodDetail];
    }

    /** @param array{string,string} $dates */
    private function risks(User $reader, int $labId, array $dates): array
    {
        $all = $this->riskRegister->rows($reader, $labId);
        $risks = $all->where('status', 'open');
        $serious = $this->riskRegister->filter($risks, 'high')->count();
        $waiting = $this->riskRegister->filter($risks, 'verify')->count();
        $failed = $risks->where('stage', 'rework')->count();
        $late = $risks->where('late', true)->count();
        $unrated = $risks->where('stage', 'assess')->count();
        $opportunities = $risks->where('kind', 'opportunity')->count();
        $effective = $all->filter(function (array $row) use ($dates): bool {
            $day = substr((string) $row['verified_at'], 0, 10);

            return $row['outcome'] === 'effective' && $day >= $dates[0] && $day <= $dates[1];
        })->count();
        $focus = $risks->sortBy(fn (array $row): int => match (true) {
            $row['outdated'], $row['stage'] === 'rework' => 0,
            $row['late'] => 1,
            in_array($row['stage'], ['verify', 'disposition'], true) => 2,
            $row['kind'] === 'risk' && $row['score'] >= 10 => 3,
            $row['stage'] === 'assess' => 4,
            default => 5,
        })->take(5);

        return $this->input('risks', 'Riscos e oportunidades', $risks->count(), match (true) {
            $risks->isEmpty() => 'Nenhum em aberto',
            $serious > 0 => $serious === 1 ? '1 risco alto ou crítico' : "{$serious} riscos altos ou críticos",
            default => 'Nenhum risco alto',
        }, $serious + $waiting + $failed + $late + $unrated > 0, route('risks.index')) + [
            'current' => true, 'late' => $late, 'failed' => $failed, 'pending' => $waiting, 'verified' => $effective,
            'work' => $opportunities.($opportunities === 1 ? ' oportunidade' : ' oportunidades')." · {$unrated} por avaliar · {$late} em atraso · {$waiting} por verificar · {$failed} sem eficácia · {$effective} com eficácia confirmada no período",
            'records' => $focus->map(RiskRegister::asSource(...))->values()->all(),
            'register_version' => hash('sha256', $all->map(fn (array $row): array => [$row['id'], $row['revision'], $row['stage'], $row['source_revision']])->toJson(JSON_THROW_ON_ERROR)),
            'shortcuts' => [
                ['label' => 'Em atraso', 'url' => route('risks.index', ['queue' => 'late'])],
                ['label' => 'Por verificar', 'url' => route('risks.index', ['queue' => 'verify'])],
                ['label' => 'Oportunidades', 'url' => route('risks.index', ['kind' => 'opportunity'])],
            ],
        ];
    }

    /** @param array{string, string} $dates */
    private function objectives(User $reader, int $labId, array $dates): array
    {
        $rows = $this->objectiveRegister->during($reader, $labId, ...$dates);
        $measured = $rows->sum('measured');
        $met = $rows->sum('met');
        $missed = $rows->sum('missed');
        $absent = $rows->sum('absent');
        $missing = $rows->sum('missing');
        $pending = $rows->sum('pending');
        $verify = $rows->sum('verify');
        $reopen = $rows->where('reopen', true)->count();
        $late = $rows->where('late', true)->count();
        $focus = $rows->sortBy(fn (array $row): int => match (true) {
            $row['reopen'] => 0, $row['late'] => 1, (bool) $row['verify'] => 2, (bool) $row['pending'] => 3,
            (bool) $row['missing'] => 4, ($row['last']['met'] ?? null) === false => 5, default => 6,
        })->take(5);

        return $this->input('objectives', 'Objectivos da qualidade', $rows->count(), match (true) {
            $rows->isEmpty() => 'Nenhum definido',
            ! $measured => 'Sem valores no período',
            default => "{$met} de {$measured} medições cumpriram a meta no período",
        }, $missed + $missing + $pending + $reopen + $absent > 0, route('quality-objectives.index')) + [
            'measured' => $measured, 'met' => $met, 'missed' => $missed, 'missing' => $missing, 'absent' => $absent,
            'pending' => $pending, 'verify' => $verify, 'late' => $late, 'reopen' => $reopen,
            'work' => "Situação actual · {$missing} por medir · {$pending} desvios em aberto · {$verify} por verificar · {$late} objectivos em atraso".($absent ? " · {$absent} com falta justificada no período" : '').($reopen ? " · {$reopen} a reabrir" : ''),
            'records' => $focus->map(ObjectiveRegister::asSource(...))->values()->all(),
            'register_version' => hash('sha256', $rows->pluck('progress_revision')->toJson(JSON_THROW_ON_ERROR)),
            'shortcuts' => [
                ['label' => 'Desvios', 'url' => route('quality-objectives.index', ['queue' => 'shortfalls'])],
                ['label' => 'Por medir', 'url' => route('quality-objectives.index', ['queue' => 'missing'])],
                ['label' => 'Verificar eficácia', 'url' => route('quality-objectives.index', ['queue' => 'verify'])],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function satisfaction(int $lab, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $summary = app(SatisfactionMetrics::class)->period($lab, $from, $to);
        $value = $summary['satisfaction'];
        $previous = $summary['previous']['satisfaction'];
        $detail = $value === null ? 'Sem respostas no período' : number_format($value, 1, ',', '').'% de satisfação · '.$summary['satisfied'].' de '.$summary['total'].' respostas';
        $list = [$detail];
        if ($previous !== null && $value !== null) {
            $list[] = 'Período anterior '.number_format($previous, 1, ',', '').'%';
        }
        $list[] = $summary['low'].' com pontuação baixa';
        $list[] = $summary['complaints'].' com reclamação';
        if ($summary['issued']) {
            $list[] = $summary['answered'].' de '.$summary['issued'].' convites respondidos';
        }

        return $this->input('satisfaction', 'Satisfação dos clientes', $summary['total'], $detail,
            $summary['low'] > 0, route('ratings.index', ['tab' => 'trends', 'start_date' => $summary['from'], 'end_date' => $summary['to']]))
            + ['period_detail' => implode(' · ', $list), 'indicators' => $summary];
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
