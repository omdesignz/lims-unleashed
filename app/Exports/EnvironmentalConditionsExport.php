<?php

namespace App\Exports;

use App\Models\EnvironmentalCondition;
use App\Models\EnvironmentalDeviation;
use App\Support\EnvironmentalMonitoring;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EnvironmentalConditionsExport extends StringValueBinder implements FromCollection, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithMapping, WithStyles, WithTitle
{
    private const STATUSES = [
        'critical' => 'Fora dos limites',
        'pending' => 'Sem avaliação completa',
        'within_limits' => 'Dentro dos limites',
    ];

    /** @param array<string, mixed> $filters */
    public function __construct(private readonly int $labId, private readonly array $filters = [], private readonly bool $equipment = false, private readonly bool $cases = false) {}

    public function title(): string
    {
        return 'Condições ambientais';
    }

    public function collection(): Collection
    {
        return app(EnvironmentalMonitoring::class)->exportRows($this->labId, $this->filters);
    }

    /** @return list<string> */
    public function headings(): array
    {
        return [
            'Data e hora', 'Área', 'Localização', 'Temperatura (°C)', 'Humidade (%)', 'Pressão (kPa)', 'CO₂ (ppm)',
            'Temp. mínima (°C)', 'Temp. máxima (°C)', 'Hum. mínima (%)', 'Hum. máxima (%)',
            'Avaliação', 'Registado por', 'Observações', 'Arquivada em',
            'Pressão mínima (kPa)', 'Pressão máxima (kPa)', 'CO₂ mínimo (ppm)', 'CO₂ máximo (ppm)',
            'Plano', 'Versão', 'Leitura', 'Seguimento', 'Responsável', 'Prazo', 'Impacto desde',
            'Contenção', 'Impacto', 'Causa', 'Correcção', 'Corrigido em', 'Decisão', 'Fundamento',
            'Leitura de confirmação', 'Verificado em', 'Verificação', 'Desvio de origem',
            ...($this->equipment ? ['Equipamento', 'Código', 'Estado metrológico'] : []),
            ...($this->cases ? ['Não conformidade'] : []),
        ];
    }

    /**
     * @param  EnvironmentalCondition  $reading
     * @return list<mixed>
     */
    public function map($reading): array
    {
        $deviation = $reading->deviation?->lab_id === $this->labId ? $reading->deviation : null;
        $instrument = $reading->equipment_snapshot;
        $case = $deviation?->nonConformity;

        return [
            $reading->recorded_at->format('d/m/Y H:i'), $reading->area, $reading->location,
            $reading->temperature_c, $reading->humidity_percent, $reading->pressure_kpa, $reading->co2_ppm,
            $reading->temperature_min_c, $reading->temperature_max_c, $reading->humidity_min_percent, $reading->humidity_max_percent,
            self::STATUSES[$reading->status] ?? $reading->status, $reading->recordedBy?->name, $reading->notes,
            $reading->deleted_at?->format('d/m/Y H:i'),
            $reading->pressure_min_kpa, $reading->pressure_max_kpa, $reading->co2_min_ppm, $reading->co2_max_ppm,
            $reading->plan_id, $reading->plan_version, $reading->id,
            $reading->status === 'critical' && ! $reading->trashed() ? EnvironmentalDeviation::STATES[$deviation?->state ?? 'open'] : null,
            $deviation?->owner?->name, $deviation?->due_on?->format('d/m/Y'), $deviation?->affected_from?->format('d/m/Y H:i'),
            $deviation?->containment, $deviation?->impact, $deviation?->cause, $deviation?->correction, $deviation?->corrected_at?->format('d/m/Y H:i'),
            ['local' => 'Tratamento local', 'escalate' => 'Não conformidade'][$deviation?->disposition] ?? null, $deviation?->rationale,
            $deviation?->recovery_id, $deviation?->verified_at?->format('d/m/Y H:i'), $deviation?->verification, $reading->follow_up_id ? 'AMB-'.$reading->follow_up_id : null,
            ...($this->equipment ? [$instrument['name'] ?? null, $instrument['code'] ?? null, $instrument['metrology_status'] ?? null] : []),
            ...($this->cases ? [($case && (int) $case->lab_id === $this->labId) ? $case->nc_number : null] : []),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }
}
