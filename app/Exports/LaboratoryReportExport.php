<?php

namespace App\Exports;

use App\Support\Reports\ReportValue;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** A report as a workbook: the summary first, then one sheet for each table, with numbers kept as numbers. */
class LaboratoryReportExport implements Export, WithMultipleSheets
{
    private const UNITS = ['percent' => '%', 'days' => 'dias', 'currency' => 'AOA'];

    /** @param  array<string, mixed>  $report */
    public function __construct(private readonly array $report, private readonly string $laboratory) {}

    public function sheets(): array
    {
        $summary = [
            [$this->report['title']], ['Laboratório', $this->cell($this->laboratory, 'text')], ['Período', $this->report['period']['label']], ['Comparado com', $this->report['compared']['label']],
            ...(isset($this->report['customer']) ? [['Cliente', $this->cell($this->report['customer']['name'], 'text')]] : []), [],
            ['Indicador', 'Período', 'Período anterior', 'Unidade', 'Nota'],
            ...array_map(fn (array $one): array => [$one['label'], $one['value'], $one['before'], self::UNITS[$one['format']] ?? '', $one['detail']], $this->report['figures']),
            ...($this->report['findings'] === [] ? [] : [[], ['O que se destaca'], ...array_map(fn (array $one): array => [$this->cell($one['text'], 'text')], $this->report['findings'])]),
        ];
        $tables = array_filter($this->report['tables'], fn (array $table): bool => $table['rows'] !== []);

        return [new LaboratoryReportSheet('Resumo', $summary, count($this->report['customer'] ?? []) ? 7 : 6), ...array_map(fn (array $table): LaboratoryReportSheet => new LaboratoryReportSheet($table['title'], [
            array_map(fn (array $column): string => $column['label'].(isset(self::UNITS[$column['format']]) ? ' ('.self::UNITS[$column['format']].')' : ''), $table['columns']),
            ...array_map(fn (array $row): array => array_map(fn (array $column): mixed => $this->cell($row[$column['key']] ?? null, $column['format']), $table['columns']), $table['rows']),
            ...($table['total'] > count($table['rows']) ? [[], ['Mostra '.count($table['rows']).' de '.$table['total'].' linhas.']] : []),
        ], 1), array_values($tables))];
    }

    private function cell(mixed $value, string $format): string|int|float|null
    {
        return match (true) {
            $value === null || $value === '' => null,
            $format === 'date' => CarbonImmutable::parse($value)->format('d/m/Y'),
            $format === 'trend' => ReportValue::text($value, 'trend'),
            // A name that starts like a formula must stay a name.
            $format === 'text' => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'".$value : (string) $value,
            default => (float) $value,
        };
    }
}

class LaboratoryReportSheet implements FromArray, WithStrictNullComparison, WithStyles, WithTitle
{
    /** @param  list<list<mixed>>  $rows */
    public function __construct(private readonly string $title, private readonly array $rows, private readonly int $headingRow) {}

    public function title(): string
    {
        return mb_substr(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $this->title), 0, 31);
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function styles(Worksheet $sheet): array
    {
        $last = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        for ($column = 1; $column <= $last; $column++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth($column === 1 ? 38 : 22);
        }
        $sheet->freezePane('A'.($this->headingRow + 1));

        return [1 => ['font' => ['bold' => true]], $this->headingRow => ['font' => ['bold' => true]]];
    }
}
