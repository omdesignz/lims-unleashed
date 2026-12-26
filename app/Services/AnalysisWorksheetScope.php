<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\Result;
use App\Models\Worksheet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class AnalysisWorksheetScope
{
    /** Relations every calculation below reads. */
    public const RELATIONS = ['profile', 'code', 'sample.collection.collection.sampleEntry', 'sample.results'];

    /**
     * Results keep moving after a worksheet is created, so its progress is read from them and not from the copy it was created with.
     *
     * @param  Collection<int, Worksheet>  $worksheets
     * @return array<int, array<string, mixed>>
     */
    public function progress(Collection $worksheets): array
    {
        $analyses = Analysis::query()->with(self::RELATIONS)
            ->whereKey($worksheets->pluck('analysis_id')->filter()->unique()->values()->all())->get()->keyBy('id');

        return $worksheets->filter(fn (Worksheet $worksheet): bool => $analyses->has($worksheet->analysis_id))
            ->mapWithKeys(function (Worksheet $worksheet) use ($analyses): array {
                $analysis = $analyses[$worksheet->analysis_id];
                try {
                    $parameters = $this->parameters($analysis);
                } catch (ValidationException) {
                    return [];
                }

                return [$worksheet->id => $this->control($analysis, $parameters, $this->results($analysis, $parameters))];
            })->all();
    }

    /**
     * @param  Collection<int, array{id: int}>  $parameters
     * @return Collection<int, Result>
     */
    public function results(Analysis $analysis, Collection $parameters): Collection
    {
        return collect($analysis->sample?->results)
            ->filter(fn (Result $result): bool => (int) $result->profile_id === (int) $analysis->profile_id
                && (int) $result->code_id === (int) $analysis->cl_id
                && (int) $result->collection_id === (int) $analysis->code?->collection_id
                && $result->resultable_type === $analysis->getMorphClass() && (int) $result->resultable_id === (int) $analysis->id)
            ->whereIn('parameter_id', $parameters->pluck('id'))
            ->sortByDesc(fn (Result $result) => $result->approved_date ?? $result->verified_date ?? $result->inserted_date)
            ->unique('parameter_id')
            ->keyBy('parameter_id');
    }

    /**
     * @return Collection<int, array{id: int, code: ?string, name: string, unit_code: ?string, requires_calculation: ?bool, min_ref_value: mixed, max_ref_value: mixed}>
     */
    public function parameters(Analysis $analysis): Collection
    {
        $snapshot = data_get($analysis->sample?->collection?->collection?->sampleEntry?->client_submitted_info, 'required_parameters');
        $validation = Validator::make(['parameters' => $snapshot], [
            'parameters' => ['required', 'array', 'list', 'min:1'],
            'parameters.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'parameters.*.code' => ['nullable', 'string'],
            'parameters.*.name' => ['required', 'string'],
            'parameters.*.profile_ids' => ['required', 'array', 'list', 'min:1'],
            'parameters.*.profile_ids.*' => ['required', 'integer', 'min:1'],
            'parameters.*.requires_calculation' => ['sometimes', 'boolean'],
            'parameters.*.profile_definitions' => ['sometimes', 'array', 'list'],
            'parameters.*.profile_definitions.*.profile_id' => ['required', 'integer', 'min:1'],
            'parameters.*.profile_definitions.*.unit_code' => ['nullable', 'string'],
            'parameters.*.profile_definitions.*.min_ref_value' => ['nullable', 'string'],
            'parameters.*.profile_definitions.*.max_ref_value' => ['nullable', 'string'],
        ]);

        if ($validation->fails()) {
            throw ValidationException::withMessages(['worksheet' => 'O âmbito emitido da amostra está ausente ou inválido. Não é possível preparar a folha de trabalho.']);
        }

        $parameters = collect($snapshot)
            ->filter(fn (array $parameter): bool => in_array((int) $analysis->profile_id,
                array_map('intval', $parameter['profile_ids']), true))
            ->map(function (array $parameter) use ($analysis): array {
                $definition = collect($parameter['profile_definitions'] ?? [])
                    ->first(fn (array $definition): bool => (int) $definition['profile_id'] === (int) $analysis->profile_id);

                return [
                    'id' => (int) $parameter['id'],
                    'code' => $parameter['code'] ?? null,
                    'name' => $parameter['name'],
                    'unit_code' => $definition['unit_code'] ?? null,
                    'requires_calculation' => array_key_exists('requires_calculation', $parameter) ? (bool) $parameter['requires_calculation'] : null,
                    'min_ref_value' => $definition['min_ref_value'] ?? null,
                    'max_ref_value' => $definition['max_ref_value'] ?? null,
                ];
            })->sortBy('name')->values();

        if ($parameters->isEmpty()) {
            throw ValidationException::withMessages(['worksheet' => 'O perfil desta análise não consta do âmbito emitido da amostra.']);
        }

        return $parameters;
    }

    /**
     * @param  Collection<int, array{id: int, code: ?string, name: string}>  $expectedParameters
     * @param  Collection<int, Result>  $existingResults
     * @return array<string, mixed>
     */
    public function control(Analysis $analysis, Collection $expectedParameters, Collection $existingResults): array
    {
        $conditioning = data_get($analysis->sample?->collection?->collection?->extra_data, 'submitted_payload.conditioning_status');
        $missingParameters = $expectedParameters
            ->reject(fn (array $parameter): bool => $existingResults->has($parameter['id']))
            ->map(fn ($parameter) => [
                'id' => $parameter['id'],
                'code' => $parameter['code'],
                'name' => $parameter['name'],
            ])
            ->values()
            ->all();

        $completedCount = $existingResults
            ->filter(fn ($result) => filled($result->approved_value) || filled($result->verified_value) || filled($result->inserted_value))
            ->count();

        $expectedCount = $expectedParameters->count();
        $missingCount = count($missingParameters);
        $status = $missingCount === 0
            ? 'complete'
            : ($completedCount > 0 ? 'partial' : 'pending');

        return [
            'status' => $status,
            'status_label' => match ($status) {
                'complete' => 'Completo',
                'partial' => 'Parcial',
                default => 'Pendente',
            },
            'expected_count' => $expectedCount,
            'completed_count' => $completedCount,
            'missing_count' => $missingCount,
            'missing_parameters' => $missingParameters,
            'conditioning_status' => $conditioning,
            'conditioning_label' => match ($conditioning) {
                'accepted' => 'Aceite',
                'restricted' => 'Aceite com restrições',
                'rejected' => 'Rejeitado',
                default => 'Não avaliado',
            },
        ];
    }
}
