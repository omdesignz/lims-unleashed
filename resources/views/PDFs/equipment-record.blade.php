@php
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentNumber = $record['reference'];
    $documentTitle = 'Ficha de equipamento';
    $documentRevision = (string) count($record['events']);
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Equipamento · Confirme a aptidão actual na ficha antes de utilizar.';
    $verification = route('vap-inventory.items.show', $item);
    $controlRows = [['N.º', $documentNumber], ['Registos', $documentRevision], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value),false).'</p>' : '';
    $keep = fn (string $content): string => mb_strlen($content) < 950 && substr_count($content,'<br') < 10
        ? '<div class="doc-keep">'.$content.'</div>' : $content;
    $identity = ControlledDocument::keyValueGrid([
        ['label'=>'Laboratório','value'=>$laboratory],
        ['label'=>'Instrumento','value'=>$item->name],
        ['label'=>'Código','value'=>$item->internal_code ?: $item->code],
        ['label'=>'Número de série','value'=>$item->serial_number],
        ['label'=>'Marca e modelo','value'=>trim($item->brand.' '.$item->model)],
        ['label'=>'Local','value'=>$item->location],
        ['label'=>'Responsável','value'=>$record['owner'] ?: 'Por atribuir'],
        ['label'=>'Estado','value'=>$record['status']['label']],
        ['label'=>'Aptidão','value'=>$record['status']['ready'] ? 'Disponível para uso' : 'Uso bloqueado'],
        ['label'=>'Autorização','value'=>$record['critical'] ? 'Independente' : 'Responsável habilitado'],
    ]);
    $plan = ControlledDocument::keyValueGrid([
        ['label'=>'Verificação conforme','value'=>$date($record['verified_on'])],
        ['label'=>'Próxima verificação','value'=>$date($record['verification_due_on'])],
        ['label'=>'Intervalo','value'=>$record['interval_days'] ? $record['interval_days'].' dias' : null],
        ['label'=>'Calibração obrigatória','value'=>$record['calibration_required'] ? 'Sim' : 'Não indicada'],
        ['label'=>'Última calibração','value'=>$date($item->last_calibration_date)],
        ['label'=>'Próxima calibração','value'=>$record['status']['key'] === 'calibrating' ? 'Em curso' : (in_array($record['calibration_disposition'],['voided','pending','rejected'],true) ? 'Pendente' : $date($item->next_calibration_date))],
        ['label'=>'Incerteza','value'=>trim($item->metrological_uncertainty_value.' '.$item->metrological_uncertainty_unit)],
        ['label'=>'Revisão metrológica','value'=>$item->metrology_review_due_at ? $date($item->metrology_review_due_at) : null],
    ]).$line($item->metrological_traceability_reference,'Rastreabilidade').$line($record['procedure'],'Procedimento e critérios')
        .$line($item->metrology_notes,'Observações').$line($record['status']['calibration_issue'],'Pendência');
    $decision = ['approved'=>'Aprovada', 'pending'=>'Pendente', 'rejected'=>'Reprovada'];
    $resultLine = fn (array $result): string => $line(implode(' · ',array_filter([$result['code_label'] ?: 'Amostra #'.$result['sample_id'], $result['parameter_label'],$date($result['inserted_date'])])), 'Resultado #'.$result['id']);
    $impact = $record['impact_required'] ? $line('Resultados identificados no período em avaliação · '.$record['affected_count'],'Impacto por avaliar') : '';
    foreach ($record['affected'] as $result) {
        $impact .= $resultLine($result);
    }
    foreach ($record['links'] as $link) {
        $impact .= $keep($line($link['name'].' · '.($link['resolution'] ?? 'Por responder'),$link['label'].' · '.$link['reference']).$line($link['reason'])
            .($link['resolved_at'] && $link['conclusion'] !== $link['reason'] ? $line($link['conclusion'],$date($link['resolved_at'])) : ''));
    }
    $jobs = '';
    $recordedTasks = collect($record['events'])->filter(fn (array $entry): bool => isset($entry['details']['result']))->pluck('details.task_id')->filter()->flip();
    foreach ($record['tasks'] as $task) {
        $jobs .= $keep($line($task['name'].' · '.($task['is_executed']?'Executada em '.$date($task['performed_on']):'Prevista para '.$date($task['due_date'])), $task['number'])
            .$line($task['supplier'],'Prestador').($recordedTasks->has($task['id']) ? '' : $line($task['result'])));
    }
    $history = '';
    foreach ($record['events'] as $event) {
        $data = $event['details'];
        $text = $line($event['by'].' · '.$date($event['at'],true).' · '.$event['state_label'],$event['title']);
        $text .= $line(implode(' · ',array_filter([$data['number'] ?? null,$data['name'] ?? null,$data['owner'] ?? null,$data['certificate'] ?? null])));
        if (isset($data['source'])) {
            $text .= $line($data['source']['label'].' · '.$data['source']['reference'], 'Origem');
        }
        foreach ($data['changes'] ?? [] as $change) {
            $text .= $line(($change['before'] ?? 'Sem valor').' → '.($change['after'] ?? 'Sem valor'), $change['label']);
        }
        if (isset($data['due_date']) || isset($data['scheduled_on'])) {
            $text .= $line($date($data['due_date'] ?? $data['scheduled_on']),'Data prevista');
        }
        if (isset($data['performed_on'])) {
            $text .= $line(implode(' · ',array_filter([$date($data['performed_on']), $decision[$data['decision'] ?? ''] ?? null,
                isset($data['valid_until']) ? 'Válida até '.$date($data['valid_until']) : null])), 'Execução');
        }
        if (($data['as_found_failed'] ?? false) && $data['decision'] !== 'rejected') {
            $text .= $line('Fora da tolerância antes do ajuste.', 'Condição inicial');
        }
        foreach (['result'=>'Resultado','reason'=>'Fundamento','procedure'=>'Procedimento','reference'=>'Referência','criteria'=>'Critério','notes'=>'Observações','impact_assessment'=>'Avaliação do impacto'] as $key=>$label) {
            $text .= $line($data[$key] ?? null,$label);
        }
        if (isset($data['verified_on'])) {
            $text .= $line($date($data['verified_on']).' · '.($data['passed'] ? 'Conforme' : 'Não conforme'),'Verificação');
        }
        if (isset($data['verification_due_on'])) {
            $text .= $line($date($data['verification_due_on']), 'Próxima verificação');
        }
        foreach ($data['reviewed'] ?? [] as $result) {
            $text .= $resultLine($result);
        }
        foreach ($data['checks'] ?? [] as $check) {
            $observed = $check['kind'] === 'measurement' ? $check['measured'].' '.$check['unit'].' · Referência '.$check['target'].' ± '.$check['tolerance'].' '.$check['unit'].' · Desvio '.$check['difference'] : $check['observation'];
            $text .= $line($observed.' · '.($check['passed'] ? 'Conforme' : 'Não conforme'),$check['label']);
        }
        if (isset($data['impact'])) {
            $impactRecord = $data['impact'];
            $text .= $line(($impactRecord['from'] ? $date($impactRecord['from']) : 'Primeiro registo').' a '.$date($impactRecord['through']).' · Resultados '.$impactRecord['count'].' · Lotes de CQ '.$impactRecord['lot_count'],'Período avaliado');
        }
        $text .= $line(collect($event['files'])->pluck('name')->implode(', '),'Anexos');
        $history .= $keep($text.'<div style="height:1.6mm"></div>');
    }
    $history .= $line($issued_by.' · '.$date(now(),true).' · A ficha inclui os registos acessíveis a quem a emitiu.', 'Emissão');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação e aptidão', $identity],
        ['Plano e controlo metrológico', $plan],
        ['Impacto e seguimento', $impact],
        ['Manutenção e calibração', $jobs],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
