@php
    use App\Models\UncertaintyBudget;
    use App\Models\UncertaintySource;
    use App\Support\ControlledDocument;
    use App\Support\UncertaintyBudgetCalculation;

    $figure = fn (?float $value): string => UncertaintyBudgetCalculation::figure($value);
    $plain = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) $value);
    $scope = (object) $scope;
    $unit = $scope->unit ? ' '.$scope->unit : '';
    $state = match (true) {
        $superseded => 'Substituído',
        $approved => $released ? 'Aprovado' : 'Suspenso',
        $budget->status === UncertaintyBudget::SUBMITTED => 'Em revisão',
        $budget->status === UncertaintyBudget::RETURNED => 'Devolvido',
        default => 'Em preparação',
    };

    $documentTitle = 'Orçamento de Incerteza';
    $documentNumber = $budget->reference();
    $issueDate = now()->format('d/m/Y');
    $controlRows = [['N.º', $documentNumber.' · v'.$documentRevision], ['Estado', $state], ['Emissão', $issueDate]];
    $footerNotice = $scope->title;
    $verification = $documentNumber.' · v'.$documentRevision.' · '.$state.' · '.$scope->title.' · '.$issueDate.' · '.$budget->revision();

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Grandeza medida', 'value' => $scope->title, 'wide' => true],
        ['label' => 'Parâmetro', 'value' => $parameter ? trim(($parameter['code'] ? $parameter['code'].' · ' : '').$parameter['name']) : null],
        ['label' => 'Método', 'value' => $scope->method],
        ['label' => 'Matriz', 'value' => $scope->matrix],
        ['label' => 'Nível do cálculo', 'value' => $scope->level === null ? null : $plain($scope->level).$unit],
        ['label' => 'Intervalo de aplicação', 'value' => $scope->range_min === null && $scope->range_max === null ? null : trim(($scope->range_min === null ? 'até ' : $plain($scope->range_min).' a ').($scope->range_max === null ? '…' : $plain($scope->range_max))).$unit],
        ['label' => 'Unidade', 'value' => $scope->unit],
        ['label' => 'Revisão prevista', 'value' => $approved && $due ? \Carbon\Carbon::parse($due)->format('d/m/Y') : $budget->review_due_at?->format('d/m/Y')],
    ]);

    $basis = $result['basis'] === 'relative' ? '%' : ($scope->unit ?: '—');
    $active = collect($sources)->where('is_active', true)->sortByDesc('component.share');
    $rows = $active->map(function (array $row) use ($plain, $figure): string {
        $source = (object) $row;
        $component = $source->component;
        $coefficientUnit = isset($source->output_unit, $source->input_unit) && ! UncertaintyBudgetCalculation::sameUnit($source->input_unit, $source->output_unit)
            ? ' '.e($source->output_unit.'/'.$source->input_unit) : '';
        $evidence = implode(' · ', array_filter([
            UncertaintySource::TYPES[$source->source_type] ?? $source->source_type, $source->evidence, $source->equipment,
            $source->replicates ? count($source->replicates).' leituras · '.($source->readings_per_result ?? '?').' por resultado' : null,
            $component['issue'] === 'unit_changed' ? 'Unidade por confirmar' : null,
            $source->method_version ? 'v'.$source->method_version : null,
        ]));

        return '<tr><td><strong>'.e($source->title).'</strong><br><span class="doc-flag">'.e($evidence).'</span></td>'
            .'<td class="doc-num">'.$plain($source->value).($source->value === null ? '' : ($source->is_relative ? ' %' : ' '.e($source->input_unit ?? ''))).'</td>'
            .'<td>'.e(UncertaintyBudgetCalculation::DISTRIBUTIONS[$source->distribution] ?? '—').($source->distribution === 'normal' ? ' (k = '.$plain($source->coverage_factor).')' : '').'</td>'
            .'<td class="doc-num">'.$plain($source->sensitivity ?? 1.0).$coefficientUnit.'</td>'
            .'<td class="doc-num">'.($source->degrees_of_freedom === null ? '∞' : $plain($source->degrees_of_freedom)).'</td>'
            .'<td class="doc-num">'.($component['contribution'] === null ? '—' : $figure($component['contribution'])).'</td>'
            .'<td class="doc-num">'.($component['share'] === null ? '—' : number_format($component['share'] * 100, 1, ',', ' ').' %').'</td></tr>';
    })->implode('');
    $readings = $active->filter(fn (array $row): bool => filled($row['replicates']) || filled($row['estimation_method']))
        ->map(fn (array $row): string => '<p class="doc-text"><strong>'.e($row['title']).'</strong> · '
            .e(implode(' · ', array_filter([$row['estimation_method'], implode(' · ', array_map($plain, $row['replicates'] ?? []))]))).'</p>')->implode('');
    $budgetHtml = $rows === '' ? '<p class="doc-text">Sem fontes activas.</p>'
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:34%;">Fonte</th><th class="doc-num">Valor</th><th style="width:19%;">Distribuição</th><th class="doc-num">c</th><th class="doc-num">ν</th><th class="doc-num">|c|·u ('.e($basis).')</th><th class="doc-num">Peso</th></tr></thead><tbody>'.$rows.'</tbody></table>';

    $reported = $result['reported'] === null ? null : '± '.$figure($result['reported']).($scope->expression === 'relative' ? ' %' : $unit);
    $resultHtml = ControlledDocument::keyValueGrid([
        ['label' => 'Incerteza-padrão combinada', 'value' => $result['combined'] === null ? null : $figure($result['combined']).' '.$basis],
        ['label' => 'Graus de liberdade efectivos', 'value' => $result['combined'] === null ? null : ($result['degrees_of_freedom'] === null ? '∞' : $plain(round($result['degrees_of_freedom'], 2)))],
        ['label' => 'Factor de expansão (k)', 'value' => $result['coverage_factor'] === null ? null : $plain($result['coverage_factor'])],
        ['label' => $result['missing'] ? 'Estimativa parcial' : 'Incerteza expandida', 'value' => $reported],
        ['label' => 'Máximo admitido', 'value' => $scope->target_uncertainty === null ? null : $plain($scope->target_uncertainty).($scope->expression === 'relative' ? ' %' : $unit)],
        ['label' => 'Cumpre o máximo admitido', 'value' => $result['missing'] || $result['meets_target'] === null ? null : ($result['meets_target'] ? 'Sim' : 'Não')],
        ['label' => 'Origem de k', 'value' => $scope->fixed_factor ? $scope->factor_reason : null, 'wide' => true],
    ]).'<p class="doc-notes">Contribuições independentes combinadas em quadratura. U = k × u combinada. '
        .($scope->fixed_factor ? 'Factor de expansão documentado.' : 'Factor de expansão calculado a partir dos graus de liberdade efectivos para 95,45 % de abrangência.').'</p>';

    $proposal = $approved ? ($decision['submission'] ?? null)
        : (in_array($budget->status, [UncertaintyBudget::SUBMITTED, UncertaintyBudget::RETURNED], true) ? $budget->submission : null);
    $submission = $proposal ? ControlledDocument::keyValueGrid([
        ['label' => 'Submetido por', 'value' => $proposal['by']],
        ['label' => 'Submetido em', 'value' => \Carbon\Carbon::parse($proposal['at'])->format('d/m/Y H:i')],
        ['label' => 'Conclusão', 'value' => $proposal['conclusion'], 'wide' => true],
        ['label' => 'Origem das estimativas', 'value' => $proposal['basis'], 'wide' => true],
        ['label' => 'Condições de utilização', 'value' => $proposal['exception_reason'], 'wide' => true],
        ['label' => 'Independência das fontes', 'value' => $proposal['independent_sources'] ? 'Confirmada' : null],
    ]) : '';
    $usage = $decision['result'] ?? $budget->approved_result;
    $previous = $decision['scope'] ?? (array) $scope;
    $approval = $usage ? ControlledDocument::keyValueGrid([
        ['label' => 'Versão', 'value' => ($decision['version'] ?? $budget->approval_version) ?: 'Anterior'],
        ['label' => 'Situação', 'value' => $superseded ? 'Substituída' : ($released ? 'Em vigor' : 'Suspensa')],
        ['label' => 'Aprovado por', 'value' => $decision['by'] ?? $budget->approvedBy?->name],
        ['label' => 'Aprovado em', 'value' => $decision ? \Carbon\Carbon::parse($decision['at'])->format('d/m/Y H:i') : $budget->approved_at?->format('d/m/Y H:i')],
        ['label' => 'Âmbito aprovado', 'value' => ! $approved ? implode(' · ', array_filter([$previous['title'], $previous['method'], $previous['matrix']])) : null, 'wide' => true],
        ['label' => 'Valor aprovado', 'value' => '± '.$figure($usage[$usage['expression']] ?? null).' '.($usage['expression'] === 'relative' ? '%' : ($usage['unit'] ?? '')).' (k = '.$plain($usage['coverage_factor'] ?? null).')'],
        ['label' => 'Rever até', 'value' => $due ? \Carbon\Carbon::parse($due)->format('d/m/Y') : null],
        ['label' => 'Fundamentação', 'value' => $decision['note'] ?? null, 'wide' => true],
        ['label' => 'Condições de utilização', 'value' => ! $approved ? ($decision['submission']['exception_reason'] ?? null) : null, 'wide' => true],
        ['label' => 'Revisão', 'value' => ($decision['approved_by_submitter'] ?? false) ? 'Submissão e aprovação pelo único responsável autorizado com acesso às evidências.' : null, 'wide' => true],
        ['label' => 'Motivo da suspensão', 'value' => $superseded ? null : ($budget->withdrawal['reason'] ?? null), 'wide' => true],
    ]) : '';
    $warnings = array_unique(array_filter([
        ! $approved ? 'O cálculo apresentado ainda não está aprovado para novos resultados.' : null,
        $usage ? $releaseIssue : null,
        ! $approved && $budget->status === UncertaintyBudget::RETURNED && $budget->feedback ? 'Devolvido por '.$budget->feedback['by'].' · '.$budget->feedback['reason'] : null,
        ...$problems,
    ]));
    $alert = implode('', array_map(fn (string $note): string => '<p class="doc-text">'.e($note).'</p>', $warnings));
    $history = collect($versions)->map(fn (array $version): string => '<p class="doc-text"><strong>v'.(int) $version['version'].'</strong> · '
        .e($version['scope']['title']).' · ± '.$figure($version['result'][$version['scope']['expression']] ?? null).' '
        .e($version['scope']['expression'] === 'relative' ? '%' : ($version['scope']['unit'] ?? '')).' (k = '.$plain($version['result']['coverage_factor']).') · '
        .e($version['by']).' · '.\Carbon\Carbon::parse($version['at'])->format('d/m/Y').'</p>')->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Pontos a rever', $alert],
        ['Fontes de incerteza', $budgetHtml],
        ['Resultado', $resultHtml],
        ['Submissão', $submission],
        [$approved ? 'Aprovação' : 'Última versão aprovada', $approval],
        ['Versões anteriores', $history],
        ['Registos de estimação', $readings],
        ['Notas', filled($notes) ? '<p class="doc-text">'.nl2br(e($notes), false).'</p>' : ''],
    ]) !!}
    {!! ControlledDocument::endMark('orçamento') !!}
@endsection
