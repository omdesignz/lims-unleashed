@php
    use App\Models\QualityObjective;
    use App\Support\ControlledDocument;
    use App\Support\QualityIndicators;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $documentNumber = $row['reference'];
    $documentTitle = 'Objectivo da qualidade';
    $documentRevision = $row['workflow_revision'];
    $issueDate = now()->format('d/m/Y');
    $footerNotice = Str::limit($row['title'], 60);
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$row['label'].' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Situação', $row['label']], ['Emissão', $issueDate]];
    $date = fn (?string $value, bool $time = false): string => $value
        ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $text = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $number = fn ($value): string => $value === null ? '—' : rtrim(rtrim(number_format($value, 4, ',', ' '), '0'), ',').($row['unit'] ? ' '.$row['unit'] : '');
    $frequency = ['monthly' => 'Mensal', 'quarterly' => 'Trimestral', 'half_yearly' => 'Semestral', 'yearly' => 'Anual'];
    $summary = ControlledDocument::keyValueGrid([
        ['label' => 'Ciclo anterior', 'value' => $row['previous_cycle']['reference'] ?? null],
        ['label' => 'Ciclo seguinte', 'value' => $row['next_cycle']['reference'] ?? null],
        ['label' => 'Objectivo', 'value' => $row['title'], 'wide' => true],
        ['label' => 'Meta', 'value' => QualityObjective::DIRECTIONS[$row['direction']].' '.$number($row['target'])],
        ['label' => 'Referência inicial', 'value' => $number($row['baseline'])],
        ['label' => 'Responsável', 'value' => $row['owner'] ?? 'Por atribuir'],
        ['label' => 'Frequência', 'value' => $frequency[$row['frequency']]],
        ['label' => 'Início', 'value' => $date($row['starts_on'])],
        ['label' => 'Fim', 'value' => $date($row['ends_on'])],
        ['label' => 'Medição', 'value' => QualityIndicators::CATALOGUE[$row['source']][0] ?? 'Registo manual', 'wide' => true],
    ]);
    $summary .= $text(QualityIndicators::CATALOGUE[$row['source']][3] ?? $row['definition'], 'Critério de medição').$text($row['plan'], 'Plano');
    $attainment = $row['measured'] ? "{$row['met']} de {$row['measured']} medições cumpriram a meta" : 'Sem medições concluídas';
    $periods = $text($attainment." · {$row['missing']} por medir · {$row['pending']} desvios em aberto".($row['absent'] ? " · {$row['absent']} com falta justificada" : ''));
    $lines = $follow = '';
    foreach ($row['track'] as $period) {
        $when = $date($period['from']).' a '.$date($period['end']);
        $label = ! $period['closed'] ? 'A decorrer' : ($period['met'] === null ? $period['label'] : ($period['met'] ? 'Cumpre' : 'Não cumpre'));
        $lines .= '<tr><td>'.e($when).'</td><td>'.e($number($period['value'])).($period['detail'] ? '<br>'.e($period['detail']) : '').'</td>'
            .'<td>'.e($label).'</td><td>'.e($period['follow_up'] || $period['pending'] ? $period['label'] : '—').'</td></tr>';
        $plan = $period['follow_up'];
        if (! $period['pending'] && ! $plan && ! $period['note'] && ! $period['absence_reason'] && ! $period['drift']) {
            continue;
        }
        $follow .= $text($period['label'], $when).$text($period['note'], 'Nota').$text($period['absence_reason'], 'Justificação');
        if ($period['drift']) {
            $follow .= $text('O valor no encerramento foi preservado. Valor actual de '.$number($period['live']['value']).'.', 'Dados alterados');
        }
        if ($plan) {
            $follow .= $text($plan['analysis'], 'Análise').$text($plan['action_plan'], 'Resposta · '.($plan['owner'] ?? 'Por atribuir').' · Até '.$date($plan['due_on']))
                .$text($plan['criterion'], 'Critério de eficácia · '.($plan['reviewer'] ?? 'Por atribuir').' · Até '.$date($plan['verify_on']))
                .$text($plan['implementation'], 'Execução · '.$plan['implemented_by'].' · '.$date($plan['implemented_at'], true))
                .$text($plan['verification'], 'Verificação · '.$plan['verified_by'].' · '.$date($plan['verified_at'], true))
                .$text($plan['confirmation_start'] ? $date($plan['confirmation_start']) : null, 'Período de confirmação a partir de');
        }
        foreach ($period['sources'] as $source) {
            $follow .= $text(isset($source['url']) ? $source['reference'].' · '.$source['title'].' · '.$source['state'] : 'Registo indisponível ou reservado', ($source['restricted'] ?? false) ? 'Ligação' : (($source['ready'] ?? false) ? 'Concluído' : 'Pendente'));
        }
    }
    if ($lines) {
        $periods .= '<table class="doc-results doc-plain"><thead><tr><th style="width:32%">Período</th><th style="width:20%">Resultado</th>'
            .'<th style="width:19%">Meta</th><th style="width:29%">Seguimento</th></tr></thead><tbody>'.$lines.'</tbody></table>';
    }
    $sources = $history = '';
    foreach ($risks as $risk) {
        $sources .= $text($risk['title'].' · '.$risk['label'], $risk['reference']);
    }
    foreach ($decisions as $decision) {
        $sources .= $text($decision['decision'].' · '.$decision['label'], $decision['review'].' · '.$decision['reference']);
    }
    foreach (array_reverse($row['events']) as $event) {
        $details = array_filter([
            isset($event['period_start']) ? 'Período de '.$date($event['period_start']) : null,
            ($event['corrected'] ?? false) ? $number($event['previous']).' → '.$number($event['value']) : null,
            $event['operation'] === 'reassign' ? $event['reviewer'].' · Até '.$date($event['verify_on']) : null,
            $event['operation'] === 'measure' && isset($event['value']) ? $number($event['value']) : null,
            $event['source_reference'] ?? null, $event['reason'] ?? null, $event['note'] ?? null,
            $event['action_plan'] ?? null, $event['files'] ? 'Documentos · '.implode(', ', array_column($event['files'], 'name')) : null,
        ], fn (?string $value): bool => filled($value));
        $heading = $event['revision'].' · '.$date($event['at'], true).' · '.$event['by'].' · '.$event['label'];
        $entry = $details ? $text(implode("\n", $details), $heading) : $text($heading);
        $history .= mb_strlen($entry) < 950 && substr_count($entry, '<br') < 10 ? '<div class="doc-keep">'.$entry.'</div>' : $entry;
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 2.2mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Meta e medição', $summary],
        ['Resultados por período', $periods],
        ['Análise e seguimento', $follow],
        ['Riscos, oportunidades e decisões da gestão', $sources],
        ['Conclusão', $text($row['conclusion'])],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
