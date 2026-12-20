<?php

namespace App\Support\Reports;

use App\Models\Complaint;
use App\Models\User;
use App\Models\VAPNonConformity;
use App\Support\QualityIndicators;
use Illuminate\Support\Collection;

final class QualityReport extends LaboratoryReport
{
    private const SEVERITIES = ['critical' => 'Crítica', 'high' => 'Alta', 'medium' => 'Média', 'low' => 'Baixa'];

    private const STATES = ['opened' => 'Aberta', 'in_progress' => 'Em tratamento', 'resolved' => 'Resolvida', 'closed' => 'Encerrada'];

    private const CATEGORIES = ['quality' => 'Qualidade', 'safety' => 'Segurança', 'environmental' => 'Ambiental', 'regulatory' => 'Regulamentar', 'other' => 'Outra'];

    /** Whose records each indicator is counted from. */
    private const READERS = [
        'samples_on_time' => 'view_samples', 'non_conformities_on_time' => 'view_occurrences', 'complaints' => 'view_occurrences',
        'proficiency_satisfactory' => 'view_proficiency_tests', 'environment_inside' => 'view_temperatures', 'audits_done' => 'view_occurrences', 'calibrations_on_time' => 'view_calibrations',
    ];

    public function __construct(private readonly QualityIndicators $indicators) {}

    public function key(): string
    {
        return 'quality';
    }

    public function title(): string
    {
        return 'Desempenho da qualidade';
    }

    public function question(): string
    {
        return 'Como evoluíram os indicadores, as não conformidades e as reclamações.';
    }

    public function group(): string
    {
        return 'Qualidade';
    }

    public function allows(User $reader): bool
    {
        return $reader->can('view_occurrences');
    }

    public function write(ReportSheet $sheet, ReportScope $scope): void
    {
        $period = $scope->period;
        $before = $period->before();
        $records = VAPNonConformity::query()->where('lab_id', $scope->labId)->where(fn ($query) => $query->whereBetween('reported_at', [$before->from, $period->to])
            ->orWhereBetween('resolved_at', [$before->from, $period->to])->orWhereIn('status', ['opened', 'in_progress']))->get();
        $opened = fn (ReportPeriod $in): Collection => $records->filter(fn (VAPNonConformity $one): bool => $in->holds($one->reported_at));
        $resolved = fn (ReportPeriod $in): Collection => $records->filter(fn (VAPNonConformity $one): bool => $in->holds($one->resolved_at));
        $days = fn (Collection $own): ?float => $this->median($own->filter(fn (VAPNonConformity $one): bool => $one->reported_at !== null && $one->resolved_at->gte($one->reported_at))->map(fn (VAPNonConformity $one): float => $one->reported_at->diffInHours($one->resolved_at) / 24));
        $late = $records->filter(fn (VAPNonConformity $one): bool => in_array($one->status, ['opened', 'in_progress'], true) && $one->due_date?->isBefore(today()))->sortBy('due_date');
        $complaints = fn (ReportPeriod $in): int => Complaint::query()->where('lab_id', $scope->labId)->whereBetween('received_at', $in->moments())->count();
        [$now, $then] = [$opened($period), $opened($before)];

        $sheet->figure('Não conformidades abertas', $now->count(), 'count', $then->count(), 'less');
        $sheet->figure('Resolvidas', $resolved($period)->count(), 'count', $resolved($before)->count(), 'more');
        $sheet->figure('Tempo até resolver', $days($resolved($period)), 'days', $days($resolved($before)), 'less', 'Mediana');
        $sheet->figure('Fora do prazo hoje', $late->count(), 'count', null, 'less', '', $late->isNotEmpty());
        $sheet->figure('Reclamações', $complaints($period), 'count', $complaints($before), 'less');

        if ($late->isNotEmpty()) {
            $sheet->finding($this->counted($late->count(), 'não conformidade passou', 'não conformidades passaram').' o prazo sem estar '.($late->count() === 1 ? 'resolvida' : 'resolvidas').'. A mais antiga é de '.$late->first()->due_date->format('d/m/Y').'.', 'bad');
        }
        $critical = $now->where('severity', 'critical')->count();
        if ($critical > 0) {
            $sheet->finding($this->counted($critical, 'não conformidade crítica', 'não conformidades críticas').' no período.', 'bad');
        }

        $sheet->chart('Não conformidades abertas e resolvidas', 'column', array_values($period->steps()), [
            ['name' => 'Abertas', 'data' => $this->perStep($period, $records, 'reported_at')],
            ['name' => 'Resolvidas', 'data' => $this->perStep($period, $records, 'resolved_at')],
        ]);
        $sheet->table('Indicadores', ['name' => ['Indicador'], 'now' => ['Período'], 'detail' => ['Contagem'], 'before' => ['Período anterior']], $this->indicators($scope));
        $sheet->table('Por categoria e gravidade', ['name' => ['Categoria'], ...array_map(fn (string $label): array => [$label, 'count'], self::SEVERITIES), 'total' => ['Total', 'count']],
            $now->groupBy('category')->map(fn (Collection $own, string $category): array => [
                'name' => self::CATEGORIES[$category] ?? ($category ?: 'Sem categoria'), ...collect(self::SEVERITIES)->map(fn (string $label, string $severity): int => $own->where('severity', $severity)->count())->all(), 'total' => $own->count(),
            ])->sortByDesc('total'));
        $sheet->table('Fora do prazo', ['number' => ['Número'], 'title' => ['Título'], 'severity' => ['Gravidade'], 'state' => ['Estado'], 'owner' => ['Responsável'], 'due' => ['Prazo', 'date']], $late->map(fn (VAPNonConformity $one): array => [
            'number' => $one->nc_number, 'title' => $one->title, 'severity' => self::SEVERITIES[$one->severity] ?? $one->severity, 'state' => self::STATES[$one->status] ?? $one->status,
            'owner' => $one->assigned_to, 'due' => $one->due_date, 'url' => route('vap_non_conformities.show', $one->id),
        ]));
    }

    /** @return list<array<string, string>> */
    private function indicators(ReportScope $scope): array
    {
        $before = $scope->period->before();

        return collect(QualityIndicators::CATALOGUE)->filter(fn (array $one, string $key): bool => $scope->reader->can(self::READERS[$key]))->map(function (array $one, string $key) use ($scope, $before): array {
            $now = $this->indicators->value($key, $scope->labId, $scope->period->from, $scope->period->to);
            $then = $this->indicators->value($key, $scope->labId, $before->from, $before->to);
            $format = $one[1] === '%' ? 'percent' : 'count';

            return ['name' => $one[0], 'now' => ReportValue::text($now['value'], $format), 'detail' => $now['detail'], 'before' => ReportValue::text($then['value'], $format)];
        })->values()->all();
    }
}
