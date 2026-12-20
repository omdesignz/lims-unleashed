<?php

namespace App\Support\Reports;

use App\Settings\GeneralSettings;
use Illuminate\Support\Str;
use PDF;

/** A report as a controlled document of the laboratory. */
final class ReportDocument
{
    /** A page of paper is not a spreadsheet: longer tables say how much was left out. */
    public const ROWS = 60;

    private const CODES = [
        'activity' => 'ACT', 'conformity' => 'CNF', 'certificates' => 'BOL', 'customer' => 'CLI', 'quality' => 'QLD', 'control' => 'CTR',
        'equipment' => 'EQP', 'calibration' => 'CAL', 'stock' => 'EXI', 'commercial' => 'COM',
    ];

    /** @param  array<string, mixed>  $report  As `ReportCatalogue::run()` gives it. */
    public function __construct(private readonly array $report, private readonly string $laboratory, private readonly string $reader) {}

    public function pdf(): object
    {
        $wide = collect($this->report['tables'])->contains(fn (array $table): bool => count($table['columns']) > 8);

        return PDF::loadView('PDFs.laboratory-report', [
            'report' => $this->report, 'laboratory' => $this->laboratory, 'reader' => $this->reader, 'number' => $this->number(), 'landscape' => $wide, 'settings' => app(GeneralSettings::class),
        ], [], $wide ? ['format' => 'A4-L'] : []);
    }

    /** "REL-CLI12-20261001-20261031": the same report of the same days always has the same number. */
    private function number(): string
    {
        $days = str_replace('-', '', $this->report['period']['from'].'|'.$this->report['period']['to']);

        return 'REL-'.self::CODES[$this->report['key']].($this->report['customer']['id'] ?? '').'-'.str_replace('|', '-', $days);
    }

    public function filename(string $extension): string
    {
        return Str::slug(implode(' ', array_filter([$this->report['title'], $this->report['customer']['name'] ?? null, $this->report['period']['from'], $this->report['period']['to']]))).".{$extension}";
    }
}
