@php
    use App\Models\UncertaintyBudget;
    use App\Models\UncertaintySource;
    use App\Support\ControlledDocument;
    use App\Support\UncertaintyBudgetCalculation;

    $figure = fn (?float $value): string => UncertaintyBudgetCalculation::figure($value);
    $plain = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) round($value, 10));
    $unit = $budget->unit ? ' '.$budget->unit : '';
    $approved = $budget->status === UncertaintyBudget::APPROVED;

    $documentTitle = 'Orçamento de Incerteza';
    $documentNumber = $budget->reference();
    $issueDate = now()->format('d/m/Y');
    $controlRows = [['N.º', $documentNumber], ['Estado', $approved ? 'Aprovado' : 'Em preparação'], ['Emissão', $issueDate]];
    $footerNotice = $budget->title;
    $verification = $documentNumber.' · '.$budget->title.' · '.$issueDate;

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Grandeza medida', 'value' => $budget->title, 'wide' => true],
        ['label' => 'Parâmetro', 'value' => $budget->parameter ? trim(($budget->parameter->code ? $budget->parameter->code.' · ' : '').$budget->parameter->name) : null],
        ['label' => 'Método', 'value' => $budget->method],
        ['label' => 'Matriz', 'value' => $budget->matrix],
        ['label' => 'Nível do cálculo', 'value' => $budget->level === null ? null : $plain($budget->level).$unit],
        ['label' => 'Intervalo de aplicação', 'value' => $budget->range_min === null && $budget->range_max === null ? null : trim(($budget->range_min === null ? 'até ' : $plain($budget->range_min).' a ').($budget->range_max === null ? '…' : $plain($budget->range_max))).$unit],
        ['label' => 'Revisão prevista', 'value' => $budget->review_due_at?->format('d/m/Y')],
    ]);

    $components = collect($result['components'])->keyBy('id');
    $basis = $result['basis'] === 'relative' ? '%' : ($budget->unit ?: '—');
    $rows = $budget->sources->where('is_active', true)->sortByDesc(fn (UncertaintySource $source): float => $components[$source->id]['share'] ?? -1.0)->map(function (UncertaintySource $source) use ($components, $plain, $figure, $budget): string {
        $component = $components[$source->id];

        return '<tr><td><strong>'.e($source->title).'</strong><br><span class="doc-flag">'.e(UncertaintySource::TYPES[$source->source_type] ?? $source->source_type)
            .($source->evidence ? ' · '.e($source->evidence) : '').($source->inventoryItem ? ' · '.e($source->inventoryItem->name) : '').'</span></td>'
            .'<td class="doc-num">'.$plain($source->value).($source->value === null ? '' : ($source->is_relative ? ' %' : '')).'</td>'
            .'<td>'.e(UncertaintyBudgetCalculation::DISTRIBUTIONS[$source->distribution] ?? '—').($source->distribution === 'normal' ? ' (k = '.$plain($source->coverage_factor ?? 2.0).')' : '').'</td>'
            .'<td class="doc-num">'.$plain($source->sensitivity ?? 1.0).'</td>'
            .'<td class="doc-num">'.($source->degrees_of_freedom === null ? '∞' : $plain($source->degrees_of_freedom)).'</td>'
            .'<td class="doc-num">'.($component['contribution'] === null ? '—' : $figure($component['contribution'])).'</td>'
            .'<td class="doc-num">'.($component['share'] === null ? '—' : number_format($component['share'] * 100, 1, ',', ' ').' %').'</td></tr>';
    })->implode('');
    $budgetHtml = $rows === '' ? '<p class="doc-text">Sem fontes activas.</p>'
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:34%;">Fonte</th><th class="doc-num">Valor</th><th style="width:19%;">Distribuição</th><th class="doc-num">c</th><th class="doc-num">ν</th><th class="doc-num">|c|·u ('.e($basis).')</th><th class="doc-num">Peso</th></tr></thead><tbody>'.$rows.'</tbody></table>';

    $reported = $result['reported'] === null ? null : '± '.$figure($result['reported']).($budget->expression === 'relative' ? ' %' : $unit);
    $resultHtml = ControlledDocument::keyValueGrid([
        ['label' => 'Incerteza-padrão combinada', 'value' => $result['combined'] === null ? null : $figure($result['combined']).' '.$basis],
        ['label' => 'Graus de liberdade efectivos', 'value' => $result['combined'] === null ? null : ($result['degrees_of_freedom'] === null ? '∞' : number_format($result['degrees_of_freedom'], 0, ',', ' '))],
        ['label' => 'Factor de expansão (k)', 'value' => $result['coverage_factor'] === null ? null : number_format($result['coverage_factor'], 2, ',', ' ')],
        ['label' => 'Incerteza expandida', 'value' => $reported],
        ['label' => 'Máximo admitido', 'value' => $budget->target_uncertainty === null ? null : $plain($budget->target_uncertainty).($budget->expression === 'relative' ? ' %' : $unit)],
        ['label' => 'Cumpre o máximo admitido', 'value' => $result['meets_target'] === null ? null : ($result['meets_target'] ? 'Sim' : 'Não')],
    ]).'<p class="doc-notes">Contribuições combinadas em quadratura; factor de expansão para uma probabilidade de cerca de 95 %, a partir dos graus de liberdade efectivos (JCGM 100).</p>';

    $approval = ! $approved ? '' : ControlledDocument::keyValueGrid([
        ['label' => 'Aprovado por', 'value' => $budget->approvedBy?->name],
        ['label' => 'Aprovado em', 'value' => $budget->approved_at?->format('d/m/Y H:i')],
    ]);
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Fontes de incerteza', $budgetHtml],
        ['Resultado', $resultHtml],
        ['Aprovação', $approval],
        ['Notas', filled($budget->notes) ? '<p class="doc-text">'.nl2br(e($budget->notes), false).'</p>' : ''],
    ]) !!}
    {!! ControlledDocument::endMark('orçamento') !!}
@endsection
