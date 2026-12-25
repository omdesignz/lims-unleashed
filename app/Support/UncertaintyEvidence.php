<?php

namespace App\Support;

use App\Models\InventoryItem;
use App\Models\MethodValidation;
use App\Models\UncertaintyBudget;
use App\Models\User;
use App\Services\MethodValidationContributions;
use App\Services\UncertaintyControls;

/**
 * What the laboratory already measured about a parameter: the precision and bias of its
 * control charts, the study that approved the method, its bias in proficiency rounds and the uncertainty of its equipment. Each
 * is offered as a source ready to add to a budget, and the first two also give an uncertainty
 * of their own (Nordtest TR 537) to set against the one the budget reaches.
 */
class UncertaintyEvidence
{
    public function __construct(private readonly ProficiencyPerformance $proficiency, private readonly UncertaintyControls $controls) {}

    /**
     * @return array{sources: list<array<string, mixed>>, comparisons: list<array<string, mixed>>}
     */
    public function for(UncertaintyBudget $budget, User $reader): array
    {
        if ($budget->parameter === null) {
            return ['sources' => [], 'comparisons' => []];
        }

        $charts = $this->controls->suggestions($budget, $reader);
        $bias = $this->proficiency->bias($budget->lab_id, $budget->parameter->name);

        $sources = [];
        $comparisons = [];
        foreach ($charts as ['chart' => $chart, 'performance' => $performance, 'problem' => $problem, 'signature' => $revision, 'readable' => $readable]) {
            $link = [
                'chart_id' => $chart->id, 'chart_revision' => $revision,
                'issue' => $problem ?: ($readable ? null : 'É preciso acesso à carta para confirmar os pontos.'),
                'url' => $readable ? route('control-charts.show', $chart) : null,
            ];
            $precision = $performance['precision'];
            $range = $precision['kind'] === 'repeatability';
            $sources[] = [
                'key' => 'chart-'.$chart->id, 'kind' => 'control_chart', 'reference' => $chart->name, ...$link,
                'chart_component' => 'precision', 'title' => $range ? 'Repetibilidade' : 'Precisão intermédia', 'source_type' => 'method', 'value' => $precision['standard_deviation'], 'unit' => $chart->unit,
                'relative' => $precision['relative'], 'distribution' => 'standard', 'degrees_of_freedom' => $precision['count'] - 1,
                'evidence' => 'Carta de controlo '.$chart->name.', '.$precision['count'].' pontos',
            ];
            if ($found = $performance['bias']) {
                $sources[] = [
                    'key' => 'chart-bias-'.$chart->id, 'kind' => 'control_chart', 'reference' => $chart->name, ...$link,
                    'chart_component' => 'bias', 'title' => 'Viés contra o material de referência', 'source_type' => 'reference_material', 'value' => $found['standard_uncertainty'], 'unit' => $chart->unit,
                    'relative' => $found['reference'] == 0.0 ? null : $found['standard_uncertainty'] / abs($found['reference']) * 100, 'distribution' => 'standard', 'degrees_of_freedom' => null,
                    'evidence' => 'Carta de controlo '.$chart->name.', viés '.UncertaintyBudgetCalculation::figure(abs($found['difference'])),
                ];
            }
            if ($uncertainty = $performance['uncertainty']) {
                $comparisons[] = ['key' => 'chart-'.$chart->id, 'label' => 'Carta '.$chart->name, 'issue' => $problem, 'detail' => 'Precisão e viés do controlo interno', 'absolute' => $uncertainty['expanded'], 'unit' => $chart->unit, 'relative' => $uncertainty['relative']];
            }
            if (! $problem && $bias !== null && ! $range && $precision['relative'] !== null) {
                $comparisons[] = [
                    'key' => 'proficiency-'.$chart->id, 'label' => 'Precisão de '.$chart->name.' com ensaios de proficiência', 'detail' => $bias['rounds'].' '.($bias['rounds'] === 1 ? 'resultado' : 'resultados').' com valor atribuído',
                    'absolute' => null, 'unit' => null, 'relative' => 2 * sqrt($precision['relative'] ** 2 + $bias['rms'] ** 2 + $bias['reference'] ** 2),
                ];
            }
        }
        if ($bias !== null) {
            $sources[] = [
                'key' => 'proficiency', 'kind' => 'proficiency', 'reference' => 'Ensaios de proficiência', 'url' => route('proficiency_tests.index'),
                'title' => 'Viés em ensaios de proficiência', 'source_type' => 'method', 'value' => null, 'unit' => null, 'relative' => sqrt($bias['rms'] ** 2 + $bias['reference'] ** 2),
                'distribution' => 'standard', 'degrees_of_freedom' => null, 'evidence' => 'Média quadrática do viés em '.$bias['rounds'].' '.($bias['rounds'] === 1 ? 'ronda' : 'rondas'),
            ];
        }

        return ['sources' => [...$sources, ...($reader->canAny(MethodValidation::READ) ? MethodValidationContributions::offers($budget, $reader) : [])], 'comparisons' => $comparisons];
    }

    /** @return list<array<string, mixed>> Equipment of the laboratory, with the uncertainty of its calibration. */
    public static function equipment(int $labId): array
    {
        return InventoryItem::query()->where('lab_id', $labId)->orderBy('name')
            ->get(['id', 'name', 'code', 'metrological_uncertainty_value', 'metrological_uncertainty_unit', 'metrological_traceability_reference'])
            ->map(fn (InventoryItem $item): array => [
                'id' => $item->id, 'name' => $item->name, 'code' => $item->code,
                'uncertainty' => $item->metrological_uncertainty_value === null ? null : (float) $item->metrological_uncertainty_value,
                'unit' => $item->metrological_uncertainty_unit, 'certificate' => $item->metrological_traceability_reference,
            ])->all();
    }
}
