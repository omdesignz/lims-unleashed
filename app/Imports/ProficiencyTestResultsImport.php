<?php

namespace App\Imports;

use App\Models\ProficiencyTest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Exception;

final class ProficiencyTestResultsImport extends StringValueBinder implements Import, WithCustomValueBinder, WithHeadingRow
{
    /** @return array{participants: list<array>, parameters: list<array>, participant_results: list<array>} */
    public function read(ProficiencyTest $test, UploadedFile $file): array
    {
        try {
            $sheets = Excel::toCollection($this, $file);
        } catch (Exception|NoTypeDetectedException) {
            throw ValidationException::withMessages(['file' => 'Não foi possível ler o ficheiro. Utilize a folha modelo da ronda.']);
        }
        if ($sheets->count() !== 1) {
            throw ValidationException::withMessages(['file' => 'Envie um único separador com os resultados da ronda.']);
        }

        $participants = $parameters = $groups = $cells = $seen = [];
        foreach ($test->participants ?? [] as $row) {
            $participants[ProficiencyTest::rowKey($row['code'] ?? null, $row['name'] ?? null)] = $row;
        }
        foreach ($test->parameters ?? [] as $row) {
            $parameters[ProficiencyTest::rowKey($row['code'] ?? null, $row['name'] ?? null)] = $row;
        }
        foreach ($test->participant_results ?? [] as $group) {
            $person = ProficiencyTest::rowKey($group['code'] ?? null, $group['name'] ?? null);
            $groups[$person] = $group;
            foreach ($group['results'] ?? [] as $cell) {
                $key = ProficiencyTest::rowKey($cell['parameter_code'] ?? null, $cell['parameter'] ?? null);
                $cells[$person][$key] = $cell;
            }
        }
        if (count($participants) !== $test->participantCount() || count($parameters) !== $test->parameterCount()
            || count($groups) !== count($test->participant_results ?? []) || array_sum(array_map('count', $cells)) !== $test->resultCount()) {
            throw ValidationException::withMessages(['file' => 'A ronda contém identificadores repetidos. Resolva-os antes de importar.']);
        }

        $declarations = [];
        $reported = false;
        foreach ($sheets->first() as $index => $fields) {
            $row = $fields->filter(fn ($value) => filled($value))->map(fn ($value) => trim((string) $value))->all();
            if ($row === []) {
                continue;
            }
            $line = $index + 2;
            $person = ProficiencyTest::rowKey($row['participant_code'] ?? null, $row['participant_name'] ?? null);
            $key = ProficiencyTest::rowKey($row['parameter_code'] ?? null, $row['parameter_name'] ?? null);
            if ($person === '' || $key === '') {
                throw ValidationException::withMessages(['file' => "Linha {$line} sem identificação do participante ou do parâmetro."]);
            }
            if (isset($seen[$person][$key])) {
                throw ValidationException::withMessages(['file' => "A linha {$line} repete um resultado da linha {$seen[$person][$key]}."]);
            }
            $seen[$person][$key] = $line;
            foreach (['assigned_value', 'assigned_uncertainty', 'standard_deviation', 'uncertainty', 'z_score'] as $field) {
                if (isset($row[$field])) {
                    $row[$field] = str_replace(',', '.', $row[$field]);
                    if (! is_numeric($row[$field]) || ! is_finite((float) $row[$field])) {
                        throw ValidationException::withMessages(['file' => "Valor numérico inválido na linha {$line} ({$field})."]);
                    }
                }
            }

            foreach (['participant_name', 'participant_contact', 'participant_status', 'parameter_name', 'standard_deviation', 'assigned_uncertainty'] as $field) {
                if (! isset($row[$field])) {
                    continue;
                }
                $id = str_starts_with($field, 'participant_') ? $person : $key;
                $value = in_array($field, ['standard_deviation', 'assigned_uncertainty'], true) ? (float) $row[$field] : mb_strtolower($row[$field]);
                if (isset($declarations[$field][$id]) && $declarations[$field][$id] !== $value) {
                    throw ValidationException::withMessages(['file' => "Linha {$line} com dados contraditórios para o mesmo código ({$field})."]);
                }
                $declarations[$field][$id] = $value;
            }
            if (! isset($row['value']) && ! isset($row['z_score']) && ! isset($row['notes']) && strtolower($row['outcome'] ?? 'pending') === 'pending') {
                continue;
            }

            $reported = true;
            $participants[$person] = $participant = [
                'code' => $row['participant_code'] ?? $participants[$person]['code'] ?? '',
                'name' => $row['participant_name'] ?? $participants[$person]['name'] ?? '',
                'contact' => $row['participant_contact'] ?? $participants[$person]['contact'] ?? '',
                'status' => strtolower($row['participant_status'] ?? $participants[$person]['status'] ?? 'pending'),
                ...array_intersect_key($participants[$person] ?? [], ['own' => true]),
            ];
            $parameters[$key] = $parameter = [
                'code' => $row['parameter_code'] ?? $parameters[$key]['code'] ?? '',
                'name' => $row['parameter_name'] ?? $parameters[$key]['name'] ?? '',
                'unit' => $parameters[$key]['unit'] ?? $row['unit'] ?? '',
                'assigned_value' => $parameters[$key]['assigned_value'] ?? $row['assigned_value'] ?? null,
                'standard_deviation' => $row['standard_deviation'] ?? $parameters[$key]['standard_deviation'] ?? null,
                ...array_filter(['assigned_uncertainty' => $row['assigned_uncertainty'] ?? $parameters[$key]['assigned_uncertainty'] ?? null, 'plan_id' => $parameters[$key]['plan_id'] ?? null], filled(...)),
            ];
            $previous = $cells[$person][$key] ?? [];
            $defaults = $previous + $parameter;
            $score = $row['z_score'] ?? $previous['z_score'] ?? null;
            $outcome = $previous['outcome'] ?? 'pending';
            if (isset($row['z_score'])) {
                $outcome = ProficiencyTest::scoreOutcome((float) $score, $test->scoring_method ?? 'z');
            }
            $groups[$person] = ['code' => $participant['code'], 'name' => $participant['name']];
            $cells[$person][$key] = [
                'parameter_code' => $parameter['code'], 'parameter' => $parameter['name'],
                'unit' => $row['unit'] ?? $defaults['unit'],
                'assigned_value' => $row['assigned_value'] ?? $defaults['assigned_value'],
                'value' => $row['value'] ?? $previous['value'] ?? '',
                'z_score' => $score, 'outcome' => strtolower($row['outcome'] ?? $outcome),
                'notes' => $row['notes'] ?? $previous['notes'] ?? '',
                ...array_filter(['uncertainty' => $row['uncertainty'] ?? $previous['uncertainty'] ?? null], filled(...)),
            ];
        }
        if (! $reported) {
            throw ValidationException::withMessages(['file' => 'A folha não contém resultados preenchidos para importar.']);
        }

        foreach ($groups as $person => $group) {
            $groups[$person]['results'] = array_values($cells[$person] ?? []);
        }

        return ['participants' => array_values($participants), 'parameters' => array_values($parameters), 'participant_results' => array_values($groups)];
    }
}
