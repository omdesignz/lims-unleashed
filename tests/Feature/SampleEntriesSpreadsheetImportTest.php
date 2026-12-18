<?php

namespace Tests\Feature;

use App\Imports\VAPSampleEntriesImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Pins how a sample-entry spreadsheet is read, so a Laravel Excel or PhpSpreadsheet upgrade cannot
 * silently change the values that reach the sample-entry payloads.
 */
class SampleEntriesSpreadsheetImportTest extends TestCase
{
    /**
     * @param  list<list<array{0: mixed, 1?: string}>>  $rows  cell value, optionally with an explicit data type
     */
    private function workbook(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $cells) {
            foreach ($cells as $columnIndex => $cell) {
                $coordinate = [$columnIndex + 1, $rowIndex + 1];

                if (isset($cell[1])) {
                    $sheet->setCellValueExplicit($coordinate, $cell[0], $cell[1]);
                } else {
                    $sheet->setCellValue($coordinate, $cell[0]);
                }
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'sample-import').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'amostras.xlsx', null, null, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function import(UploadedFile $file): array
    {
        $import = new VAPSampleEntriesImport;
        Excel::import($import, $file);

        return $import->rows()->all();
    }

    public function test_headings_become_slugged_keys_and_each_row_keeps_its_cell_types(): void
    {
        $rows = $this->import($this->workbook([
            [['Código'], ['Matriz'], ['Quantidade'], ['Temperatura (°C)']],
            [['0042', DataType::TYPE_STRING], ['Água'], [3], [4.5]],
            [['A-17'], ['Solo'], [12], [-18.25]],
        ]));

        $this->assertSame([
            ['codigo' => '0042', 'matriz' => 'Água', 'quantidade' => 3, 'temperatura_c' => 4.5],
            ['codigo' => 'A-17', 'matriz' => 'Solo', 'quantidade' => 12, 'temperatura_c' => -18.25],
        ], $rows);
    }

    public function test_blank_rows_are_dropped_and_missing_cells_read_as_null(): void
    {
        $rows = $this->import($this->workbook([
            [['Código'], ['Matriz'], ['Observações']],
            [['S-1'], ['Água'], ['']],
            [[''], [''], ['']],
            [['S-2'], [''], ['Refrigerada']],
        ]));

        $this->assertSame([
            ['codigo' => 'S-1', 'matriz' => 'Água', 'observacoes' => null],
            ['codigo' => 'S-2', 'matriz' => null, 'observacoes' => 'Refrigerada'],
        ], $rows);
    }

    public function test_a_spreadsheet_with_only_headings_yields_no_rows(): void
    {
        $this->assertSame([], $this->import($this->workbook([
            [['Código'], ['Matriz']],
        ])));
    }
}
