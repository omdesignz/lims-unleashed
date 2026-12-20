<?php

namespace App\Exports;

use App\Models\EnvironmentalCondition;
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
    public function __construct(private readonly int $labId, private readonly array $filters = []) {}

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
        ];
    }

    /**
     * @param  EnvironmentalCondition  $reading
     * @return list<mixed>
     */
    public function map($reading): array
    {
        return [
            $reading->recorded_at->format('d/m/Y H:i'), $reading->area, $reading->location,
            $reading->temperature_c, $reading->humidity_percent, $reading->pressure_kpa, $reading->co2_ppm,
            $reading->temperature_min_c, $reading->temperature_max_c, $reading->humidity_min_percent, $reading->humidity_max_percent,
            self::STATUSES[$reading->status] ?? $reading->status, $reading->recordedBy?->name, $reading->notes,
            $reading->deleted_at?->format('d/m/Y H:i'),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }
}
