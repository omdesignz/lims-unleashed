@php
    use App\Models\MethodValidation;
    use App\Models\MethodValidationStudy;
    use App\Support\ControlledDocument;
    use App\Support\MethodValidationCalculation;

    use Illuminate\Support\Carbon;

    $card = $dossier['validation'];
    $entries = $dossier['studies']->keyBy('id');
    $date = fn (?string $value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $join = fn (array $values): string => implode(' · ', array_filter($values, fn ($item) => filled($item)));
    $state = [
        'archived' => 'Arquivado · Fora de uso', 'draft' => 'Em planeamento', 'running' => 'Em execução', 'failed' => 'Não cumpre',
        'returned' => 'Devolvido', 'submitted' => 'Para decisão', 'approved' => 'Aprovado para uso', 'review' => 'Rever aprovação',
    ][$card['stage']];
    $exact = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) $value);
    $plain = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) (abs($value) >= 1e5 ? round($value) : (float) sprintf('%.5G', $value)));
    $unit = $validation->unit ? ' '.$validation->unit : '';
    $approved = $validation->status === MethodValidation::APPROVED;
    $noun = $validation->kind === 'validation' ? 'Validação' : 'Verificação';

    $documentTitle = 'Relatório de '.$noun.' de Método';
    $documentNumber = $validation->reference();
    $issueDate = now()->format('d/m/Y');
    $documentRevision = (string) $validation->plan_version;
    $controlRows = [['N.º', $documentNumber], ['Estado', $state], ['Emissão', $issueDate]];
    $footerNotice = $documentNumber.' · '.$state.' · Consulte o registo para confirmar a versão actual.';
    $verification = route('method-validations.show', $validation);
    $plan = $card['plan'];
    $decision = $card['approval'];
    $submission = $card['submission'];

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $validation->lab?->name],
        ['label' => 'Plano', 'value' => $validation->status === MethodValidation::DRAFT ? 'Em preparação' : ($validation->plan_version ? 'Versão '.$validation->plan_version : 'Registo anterior')],
        ['label' => 'Estudo', 'value' => $validation->title, 'wide' => true],
        ['label' => 'Método', 'value' => $validation->method],
        ['label' => 'Parâmetro', 'value' => $validation->parameter ? trim(($validation->parameter->code ? $validation->parameter->code.' · ' : '').$validation->parameter->name) : null],
        ['label' => 'Matriz', 'value' => $validation->matrix],
        ['label' => 'Intervalo de trabalho', 'value' => $validation->range_min === null && $validation->range_max === null ? $validation->unit : trim(($validation->range_min === null ? 'até ' : $exact($validation->range_min).' a ').($validation->range_max === null ? '…' : $exact($validation->range_max))).$unit],
        ['label' => 'Responsável', 'value' => $validation->responsible?->name],
        ['label' => 'Prazo do estudo', 'value' => $validation->plan_due_at?->format('d/m/Y')],
        ['label' => 'Plano confirmado por', 'value' => $card['status'] !== 'draft' && isset($plan['by']) ? $plan['by'].' · '.$date($plan['at'], true) : null],
        ['label' => 'Revisão prevista', 'value' => $validation->review_due_at?->format('d/m/Y')],
    ]);

    $limits = function (MethodValidationStudy $study) use ($exact, $validation): string {
        $suffix = match ($study->characteristic) {
            'repeatability', 'intermediate_precision', 'trueness' => ' %',
            'detection_limit' => $validation->unit ? ' '.$validation->unit : '',
            default => '',
        };

        return match (true) {
            $study->limit_min !== null && $study->limit_max !== null => $exact($study->limit_min).' a '.$exact($study->limit_max).$suffix,
            $study->limit_min !== null => '≥ '.$exact($study->limit_min).$suffix,
            $study->limit_max !== null => '≤ '.$exact($study->limit_max).$suffix,
            default => '—',
        };
    };
    $found = function (MethodValidationStudy $study, array $result) use ($plain, $exact, $unit): string {
        $unit = e($unit);
        $f = $result['figures'];
        if ($result['value'] === null) {
            return $study->judged ? 'Parecer registado' : 'Por concluir';
        }

        $value = MethodValidationCalculation::displayValue($study->characteristic, $result['value'], $study->limit_min, $study->limit_max);

        return match ($study->characteristic) {
            'repeatability' => 'RSD<sub>r</sub> = '.$value.' %<br>s<sub>r</sub> = '.$plain($f['deviation']).$unit.' · r = '.$plain($f['limit']).$unit.' · n = '.$f['count'],
            'intermediate_precision' => 'RSD<sub>I</sub> = '.$value.' %<br>s<sub>I</sub> = '.$plain($f['deviation']).$unit.' · s<sub>r</sub> = '.$plain($f['repeatability']).$unit.' · '.$f['groups'].' séries, n = '.$f['count'],
            'trueness' => 'Recuperação = '.$value.' %<br>Média '.$plain($f['mean']).$unit.' · referência '.$exact($study->reference_value).$unit.' · desvio '.$plain($f['relative_bias']).' % · n = '.$f['count'],
            'linearity' => 'r² = '.$value.'<br>y = '.$plain($f['slope']).' x '.($f['intercept'] < 0 ? '− ' : '+ ').$plain(abs($f['intercept'])).' · '.$f['levels'].' níveis · maior resíduo '.$plain($f['worst']).' %',
            'detection_limit' => 'LQ = '.$value.$unit.'<br>LD = '.$plain($f['detection']).$unit.' · s<sub>0</sub> = '.$plain($f['deviation']).$unit.' · n = '.$f['count'],
        };
    };
    $rows = '';
    $evidence = '';
    $readings = '';
    foreach ($validation->studies as $study) {
        $row = $entries[$study->id];
        $name = $names[$study->id];
        $result = $row['result'];
        $recorded = $row['confirmed'] && $card['status'] !== 'draft';
        $verdict = match (true) {
            $card['status'] === 'draft' => $row['criterion_issue'] ? 'Incompleto' : 'Planeado',
            ! $recorded => $study->performed_at ? 'Reconfirmar' : 'Por realizar',
            $row['materialChanged'] || $row['controlsChanged'] => 'Rever fonte',
            $result['meets'] === false => 'Não cumpre',
            $row['problems'] || $result['meets'] === null => 'Incompleto',
            default => 'Cumpre',
        };
        $person = $study->performed_at ? $join([$date($row['performed_at']), $row['performed_by']]) : null;
        $criterion = $study->qualitative() ? ($study->criterion ? 'Parecer' : '—') : $limits($study);
        $rows .= '<tr><td><strong>'.e($name).'</strong>'
            .($study->title ? '<br>'.e(MethodValidationCalculation::CHARACTERISTICS[$study->characteristic]) : '')
            .($person ? '<br><span class="doc-flag">'.e($person).'</span>' : '').'</td>'
            .'<td>'.e($criterion).($study->minimum_count ? '<br>Mín. '.$study->minimum_count : '').'</td>'
            .'<td>'.($recorded ? ($row['restricted'] ? 'Consulta reservada' : $found($study, $result)) : '—').'</td><td><strong>'.e($verdict).'</strong></td></tr>';

        $detail = $line($study->criterion, 'Critério e condições');
        if ($row['performed_at'] && ! $recorded) {
            $detail .= $line('Observações anteriores, por reconfirmar nesta versão.');
        }
        if ($row['restricted']) {
            $detail .= $line('As fontes e as leituras associadas requerem autorização de consulta.');
        }
        if ($material = $row['material']) {
            $certificate = $material['certificate'];
            $detail .= $line($join([$material['name'], 'Lote '.$material['lot'], 'Consumo #'.$material['id'],
                $exact($material['quantity']).' '.$material['unit'], $date($material['date'])]), 'Material');
            $detail .= $line($join([$certificate['number'].' v'.$certificate['version'], $certificate['producer'],
                $material['expiry'] ? 'Validade no uso '.$date($material['expiry']) : null]), 'Certificado');
            if ($property = $material['property']) {
                $detail .= $line($join([$property['name'], $exact($property['value']).' '.$property['unit'],
                    $material['factor'] ? 'U = '.$exact($property['uncertainty']).' '.$property['unit'].' · k = '.$exact($material['factor']) : null]), 'Propriedade');
            }
        }
        if (! $row['restricted'] && $study->reference_value !== null) {
            $detail .= $line($exact($study->reference_value).$unit.' · u = '.$exact($study->reference_uncertainty).$unit, 'Referência');
        }
        foreach ($row['controls'] as $control) {
            $values = collect($control['results'])->map(fn ($reading) => '#'.$reading['id'].' = '.$reading['value'].' '.$reading['unit'])->implode(' · ');
            $detail .= $line($join([$control['code'] ?: '#'.$control['id'], $control['name'], $date($control['date']),
                $control['decision'] === 'released' ? 'Libertado' : 'Tendência', $control['changed'] ? 'Rever decisão' : null,
                $values]), $row['from_controls'] ? 'CQ interno · Importação' : 'CQ interno · Evidência');
        }
        $detail .= $line($row['notes'], 'Observações').$line($study->change_reason, 'Motivo da alteração');
        if ($detail) {
            $evidence .= '<p class="doc-text"><strong>'.e($name).'</strong></p>'.$detail;
        }
        foreach ($row['readings'] ?? [] as $group => $series) {
            foreach (array_chunk($series, 24) as $page => $part) {
                $readings .= '<tr><td style="width:29%;">'.e($name).' · '.($group + 1).($page ? ' (cont.)' : '').'</td><td>'
                    .e(implode(' · ', array_map($exact, $part))).'</td></tr>';
            }
        }
    }
    $studies = $rows === '' ? $line('Sem características estudadas.')
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:26%;">Característica</th><th style="width:16%;">Critério</th><th>Resultado</th><th style="width:15%;">Avaliação</th></tr></thead><tbody>'.$rows.'</tbody></table>';
    $issues = '';
    if ($card['stage'] === 'review') {
        $issues .= $line('Rever a aprovação antes de novo uso do método.');
    }
    if ($card['late']) {
        $issues .= $line($approved ? 'O prazo de revisão terminou.' : 'O prazo do estudo terminou.');
    }
    foreach ($card['issues'] as $issue) {
        $issues .= $line($issue);
    }
    if (in_array($card['status'], ['draft', 'returned'], true)) {
        $issues .= $line($validation->workflow_note, 'Motivo da revisão');
    }
    $uncertainty = '';
    if ($validation->uncertainty_max !== null) {
        $uncertainty .= $line($exact($validation->uncertainty_max).($validation->uncertainty_expression === 'relative' ? ' %' : $unit), 'U máxima do plano');
    }
    if ($budget = $card['budget']) {
        $uncertainty .= $line($join([$budget['reference'], $budget['title'], 'Aprovado a '.$date($budget['approved'], true)]), 'Orçamento associado');
        $uncertainty .= $line($join([
            isset($budget['absolute']) ? 'U = '.$exact($budget['absolute']).' '.$budget['unit'] : null,
            isset($budget['relative']) ? 'U relativa = '.$exact($budget['relative']).' %' : null,
            isset($budget['coverage_factor']) ? 'k = '.$plain($budget['coverage_factor']) : null,
            $budget['due'] ? 'Rever até '.$date($budget['due']) : null,
        ]));
    } elseif ($card['has_budget']) {
        $uncertainty .= $line('A consulta do orçamento associado requer autorização.');
    }
    $conclusion = $line($validation->conclusion);
    if (isset($submission['by'])) {
        $conclusion .= $line($submission['by'].' · '.$date($submission['at'], true), 'Submetido por');
    }
    $approval = $approved ? $line($join([$decision['by'] ?? $validation->approvedBy?->name, $date($card['approved_at'], true)]), 'Aprovado por')
        .($card['approved_by_submitter'] ? $line('A mesma pessoa submeteu e aprovou o estudo.') : '')
        .$line($decision['note'] ?? null, 'Fundamentação') : '';
    $earlier = '';
    foreach ($dossier['priorApprovals'] as $prior) {
        $earlier .= $line($join([$date($prior['at'], true), $prior['by'], $prior['budget']['reference'] ?? null]), $prior['version'] ? 'Plano v'.$prior['version'] : 'Registo anterior')
            .$line($prior['submitted_by'], 'Submetido por')
            .($prior['approved_by_submitter'] ? $line('A mesma pessoa submeteu e aprovou o estudo.') : '')
            .$line($prior['conclusion'], 'Conclusão').$line($prior['note'], 'Fundamentação').$line($prior['reason'], 'Motivo da reabertura');
    }
    $history = '';
    foreach ($dossier['history'] as $event) {
        $history .= '<tr><td style="width:23%;">'.$date($event['at'], true).'</td><td>'.e($event['description']).'</td><td style="width:28%;">'.e($event['by'] ?? 'Sistema').'</td></tr>';
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Arquivo', $card['archived_at'] ? $line('Estudo arquivado a '.$date($card['archived_at']).'. As decisões são históricas e já não autorizam o uso do método.') : ''],
        ['Pontos a rever', $issues],
        ['Uso previsto e requisitos', $line($validation->requirements)],
        ['Características estudadas', $studies, $validation->studies->count() <= 5],
        ['Critérios e evidências', $evidence],
        ['Incerteza de medição', $uncertainty, true],
        [$card['status'] === 'returned' ? 'Conclusão devolvida' : 'Conclusão', $conclusion, mb_strlen($conclusion) <= 1500],
        [match ($card['stage']) { 'review' => 'Aprovação sujeita a revisão', 'archived' => 'Aprovação anterior', default => 'Aprovação' }, $approval, mb_strlen($approval) <= 1500],
        ['Leituras por série', $readings === '' ? '' : '<table class="doc-results doc-plain"><tbody>'.$readings.'</tbody></table>', substr_count($readings, '<tr>') <= 6],
        ['Aprovações anteriores · Fora de vigor', $earlier, mb_strlen($earlier) <= 1500],
        ['Histórico recente', $history === '' ? '' : '<table class="doc-results doc-plain"><tbody>'.$history.'</tbody></table>', count($dossier['history']) <= 10],
    ]) !!}
    {!! ControlledDocument::endMark('relatório') !!}
@endsection
