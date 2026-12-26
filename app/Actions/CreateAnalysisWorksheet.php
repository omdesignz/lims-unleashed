<?php

namespace App\Actions;

use App\Models\Worksheet;
use App\Services\AnalysisWorksheetScope;
use App\Services\LaboratoryWorkflowMutationAccess;
use App\Services\LaboratoryWorksheetAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateAnalysisWorksheet
{
    public function __construct(
        private readonly LaboratoryWorkflowMutationAccess $access,
        private readonly LaboratoryWorksheetAccess $worksheets,
        private readonly AnalysisWorksheetScope $scope,
    ) {}

    public function execute(int $labId, int $userId, int $analysisId): Worksheet
    {
        return DB::transaction(function () use ($labId, $userId, $analysisId): Worksheet {
            $operator = $this->access->operator($userId, $labId, 'add_worksheets');
            abort_unless($operator->can('view_worksheets'), 403);
            $analysis = $this->worksheets->lockAnalysis($labId, $analysisId);
            $existing = Worksheet::withTrashed()->where('analysis_id', $analysisId)->lockForUpdate()->first();

            if ($existing) {
                abort_unless($this->worksheets->records($labId)->withTrashed()->whereKey($existing->id)->exists(), 404);
                if ($existing->trashed()) {
                    throw ValidationException::withMessages(['worksheet' => 'A folha desta análise está arquivada. Restaure-a antes de continuar.']);
                }

                return $existing;
            }

            $analysis->load(['type', 'department', 'product', ...AnalysisWorksheetScope::RELATIONS]);
            $expectedParameters = $this->scope->parameters($analysis);
            $existingResults = $this->scope->results($analysis, $expectedParameters);
            $scopeControl = $this->scope->control($analysis, $expectedParameters, $existingResults);

            $parameterRows = $expectedParameters
                ->map(function ($parameter, int $index) use ($existingResults) {
                    $result = $existingResults->get($parameter['id']);
                    $currentValue = $result?->approved_value ?? $result?->verified_value ?? $result?->inserted_value;
                    $workflowStatus = $result?->approved_date
                        ? 'Aprovado'
                        : ($result?->verified_date
                            ? 'Verificado'
                            : ($result?->inserted_date ? 'Inserido' : 'Pendente'));

                    return [
                        $index + 1,
                        $parameter['code'],
                        $parameter['name'],
                        $parameter['unit_code'],
                        match ($parameter['requires_calculation']) {
                            true => 'Calculado',
                            false => 'Manual',
                            default => 'Não registado',
                        },
                        $parameter['min_ref_value'],
                        $parameter['max_ref_value'],
                        $currentValue ?? '',
                        $workflowStatus,
                        $result?->verification_notes ?? $result?->approval_notes ?? $result?->insertion_notes ?? '',
                    ];
                })
                ->all();

            $worksheet = Worksheet::query()->create([
                'name' => 'Folha de trabalho - '.($analysis->code?->code ?? ('Análise #'.$analysis->id)),
                'worksheets' => [
                    'analysis_id' => $analysis->id,
                    'collection_product_id' => $analysis->code?->collection_id,
                    'sample_id' => $analysis->sample_id,
                    'profile_id' => $analysis->profile_id,
                    'generated_from' => 'analysis_scope',
                    'scope_control' => $scopeControl,
                    'sheets' => [
                        [
                            'id' => 'scope-control',
                            'name' => 'Controlo do âmbito',
                            'data' => array_merge([
                                ['Código da amostra', $analysis->code?->code],
                                ['Departamento', $analysis->department?->name],
                                ['Perfil', $analysis->profile?->name],
                                ['Produto', $analysis->product?->name],
                                ['Condicionamento na recepção', $scopeControl['conditioning_label']],
                                ['Estado do âmbito', $scopeControl['status_label']],
                                ['Parâmetros previstos', $scopeControl['expected_count']],
                                ['Resultados concluídos', $scopeControl['completed_count']],
                                ['Parâmetros em falta', $scopeControl['missing_count']],
                                [''],
                                ['#', 'Código', 'Parâmetro', 'Unidade', 'Tipo', 'Referência mínima', 'Referência máxima', 'Valor actual', 'Estado do fluxo', 'Notas'],
                            ], $parameterRows),
                        ],
                    ],
                ],
                'user_id' => $operator->id,
                'lab_id' => $labId,
                'analysis_id' => $analysis->id,
            ]);

            abort_unless($worksheet->exists, 409, 'A criação da folha de trabalho foi cancelada.');
            activity()->causedBy($operator)->performedOn($worksheet)
                ->withProperties(['lab_id' => $labId, 'analysis_id' => $analysisId])
                ->log('criou a folha de trabalho analítica');

            return $worksheet;
        }, 3);
    }
}
