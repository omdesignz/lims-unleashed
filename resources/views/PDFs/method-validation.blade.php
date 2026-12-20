@php
    use App\Models\MethodValidation;
    use App\Models\MethodValidationStudy;
    use App\Support\ControlledDocument;
    use App\Support\MethodValidationCalculation;

    // What was written is printed as it was written; what was worked out is rounded.
    $exact = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) $value);
    $plain = fn (?float $value): string => $value === null ? '—' : str_replace('.', ',', (string) (abs($value) >= 1e5 ? round($value) : (float) sprintf('%.5G', $value)));
    $unit = $validation->unit ? ' '.$validation->unit : '';
    $approved = $validation->status === MethodValidation::APPROVED;
    $noun = $validation->kind === 'validation' ? 'Validação' : 'Verificação';

    $documentTitle = 'Relatório de '.$noun.' de Método';
    $documentNumber = $validation->reference();
    $issueDate = now()->format('d/m/Y');
    $controlRows = [['N.º', $documentNumber], ['Estado', $approved ? 'Aprovado para uso' : 'Em estudo'], ['Emissão', $issueDate]];
    $footerNotice = $validation->title;
    $verification = $documentNumber.' · '.$validation->title.' · '.$issueDate;

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Estudo', 'value' => $validation->title, 'wide' => true],
        ['label' => 'Método', 'value' => $validation->method],
        ['label' => 'Parâmetro', 'value' => $validation->parameter ? trim(($validation->parameter->code ? $validation->parameter->code.' · ' : '').$validation->parameter->name) : null],
        ['label' => 'Matriz', 'value' => $validation->matrix],
        ['label' => 'Intervalo de trabalho', 'value' => $validation->range_min === null && $validation->range_max === null ? null : trim(($validation->range_min === null ? 'até ' : $exact($validation->range_min).' a ').($validation->range_max === null ? '…' : $exact($validation->range_max))).$unit],
        ['label' => 'Responsável', 'value' => $validation->responsible?->name],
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
        $f = $result['figures'];
        if ($result['value'] === null) {
            return in_array($study->characteristic, MethodValidationCalculation::JUDGED, true) ? nl2br(e((string) ($study->notes ?: '—')), false) : 'Por concluir';
        }

        return match ($study->characteristic) {
            'repeatability' => 'RSD<sub>r</sub> = '.$plain($result['value']).' %<br>s<sub>r</sub> = '.$plain($f['deviation']).$unit.'; r = '.$plain($f['limit']).$unit.'; n = '.$f['count'],
            'intermediate_precision' => 'RSD<sub>I</sub> = '.$plain($result['value']).' %<br>s<sub>I</sub> = '.$plain($f['deviation']).$unit.'; s<sub>r</sub> = '.$plain($f['repeatability']).$unit.'; '.$f['groups'].' séries, n = '.$f['count'],
            'trueness' => 'Recuperação = '.$plain($result['value']).' %<br>Média '.$plain($f['mean']).$unit.'; referência '.$exact($study->reference_value).$unit.'; desvio '.$plain($f['relative_bias']).' %; n = '.$f['count'],
            'linearity' => 'r² = '.number_format($result['value'], 5, ',', ' ').'<br>y = '.$plain($f['slope']).' x '.($f['intercept'] < 0 ? '− ' : '+ ').$plain(abs($f['intercept'])).'; '.$f['levels'].' níveis; maior resíduo '.$plain($f['worst']).' %',
            'detection_limit' => 'LQ = '.$plain($result['value']).$unit.'<br>LD = '.$plain($f['detection']).$unit.'; s<sub>0</sub> = '.$plain($f['deviation']).$unit.'; n = '.$f['count'],
        };
    };
    $rows = $validation->studies->map(function (MethodValidationStudy $study) use ($names, $limits, $found): string {
        $result = $study->result();

        return '<tr><td><strong>'.e($names[$study->id]).'</strong>'.($study->performed_at ? '<br><span class="doc-flag">'.$study->performed_at->format('d/m/Y').($study->performedBy ? ', '.e($study->performedBy->name) : '').'</span>' : '').'</td>'
            .'<td>'.e($limits($study)).'</td><td>'.$found($study, $result).'</td><td><strong>'.($result['meets'] === null ? '—' : ($result['meets'] ? 'Cumpre' : 'Não cumpre')).'</strong></td></tr>';
    })->implode('');
    $studies = $rows === '' ? '<p class="doc-text">Sem características estudadas.</p>'
        : '<table class="doc-results doc-plain"><thead><tr><th style="width:27%;">Característica</th><th style="width:16%;">Critério</th><th>Resultado</th><th style="width:14%;">Conclusão</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<p class="doc-notes">s: desvio-padrão; RSD: desvio-padrão relativo; r: limite de repetibilidade (2,8 s); LD e LQ: 3 e 10 desvios-padrão de brancos ou de amostras perto do limite.</p>';

    $readings = $validation->studies->filter(fn (MethodValidationStudy $study): bool => filled($study->readings))->map(fn (MethodValidationStudy $study): string => '<tr><td style="width:27%;"><strong>'.e($names[$study->id]).'</strong></td><td>'
        .collect($study->readings)->map(fn (array $row): string => e(implode('; ', array_map($exact, array_map(floatval(...), $row)))))->implode('<br>').'</td></tr>')->implode('');

    $text = fn (?string $value): string => filled($value) ? '<p class="doc-text">'.nl2br(e($value), false).'</p>' : '';
    $approval = ! $approved ? '' : ControlledDocument::keyValueGrid([
        ['label' => 'Aprovado por', 'value' => $validation->approvedBy?->name],
        ['label' => 'Aprovado em', 'value' => $validation->approved_at?->format('d/m/Y H:i')],
    ]);
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identification],
        ['Requisitos do uso', $text($validation->requirements)],
        ['Características estudadas', $studies],
        ['Conclusão', $text($approved ? $validation->conclusion : null)],
        ['Aprovação', $approval],
        ['Leituras', $readings === '' ? '' : '<table class="doc-results doc-plain"><tbody>'.$readings.'</tbody></table>'],
    ]) !!}
    {!! ControlledDocument::endMark('relatório') !!}
@endsection
