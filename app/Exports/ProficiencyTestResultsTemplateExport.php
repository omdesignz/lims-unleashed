<?php

namespace App\Exports;

use App\Models\ProficiencyTest;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProficiencyTestResultsTemplateExport extends StringValueBinder implements FromCollection, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles
{
    public function __construct(private readonly ProficiencyTest $test) {}

    /** @return Collection<int, array<string, mixed>> */
    public function collection(): Collection
    {
        $participants = collect($this->test->participants ?: [[
            'code' => 'LAB',
            'name' => 'Laboratório interno',
            'contact' => null,
        ]]);

        $parameters = collect($this->test->parameters ?: [[
            'code' => 'PARAM',
            'name' => 'Parâmetro',
            'unit' => null,
            'assigned_value' => null,
            'standard_deviation' => null,
        ]]);

        $existingResults = collect($this->test->participant_results ?? [])
            ->keyBy(fn (array $row) => ProficiencyTest::rowKey($row['code'] ?? null, $row['name'] ?? null));

        return $participants
            ->flatMap(function (array $participant) use ($parameters, $existingResults) {
                $participantKey = ProficiencyTest::rowKey($participant['code'] ?? null, $participant['name'] ?? null);
                $participantResults = collect($existingResults->get($participantKey)['results'] ?? [])
                    ->keyBy(fn (array $row) => ProficiencyTest::rowKey($row['parameter_code'] ?? null, $row['parameter'] ?? null));

                return $parameters->map(function (array $parameter) use ($participant, $participantResults) {
                    $parameterKey = ProficiencyTest::rowKey($parameter['code'] ?? null, $parameter['name'] ?? null);
                    $existingResult = $participantResults->get($parameterKey, []);
                    $defaults = $existingResult + $parameter;

                    return [
                        'participant_code' => $participant['code'] ?? '',
                        'participant_name' => $participant['name'] ?? '',
                        'participant_contact' => $participant['contact'] ?? '',
                        'participant_status' => $participant['status'] ?? 'pending',
                        'parameter_code' => $parameter['code'] ?? '',
                        'parameter_name' => $parameter['name'] ?? '',
                        'unit' => $defaults['unit'] ?? '',
                        'assigned_value' => $defaults['assigned_value'] ?? '',
                        'standard_deviation' => $parameter['standard_deviation'] ?? '',
                        'value' => $existingResult['value'] ?? '',
                        'z_score' => $existingResult['z_score'] ?? '',
                        'outcome' => $existingResult['outcome'] ?? 'pending',
                        'notes' => $existingResult['notes'] ?? '',
                        'uncertainty' => $existingResult['uncertainty'] ?? '',
                        'assigned_uncertainty' => $parameter['assigned_uncertainty'] ?? '',
                    ];
                });
            })
            ->values();
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'participant_code',
            'participant_name',
            'participant_contact',
            'participant_status',
            'parameter_code',
            'parameter_name',
            'unit',
            'assigned_value',
            'standard_deviation',
            'value',
            'z_score',
            'outcome',
            'notes',
            'uncertainty',
            'assigned_uncertainty',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'color' => ['argb' => 'FF0757B5'],
                ],
            ],
        ];
    }
}
