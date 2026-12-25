@php
    use App\Models\CompetencePlan;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentNumber = $record['reference'];
    $documentTitle = 'Ficha de formação e competência';
    $documentRevision = (string) $record['events']->count();
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Registo individual · Consulte a situação actual antes de atribuir a actividade.';
    $verification = $record['url'];
    $controlRows = [['N.º', $documentNumber], ['Ciclo', $record['cycle'] ?: 'Por planear'], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $keep = fn (string $content): string => mb_strlen($content) < 950 && substr_count($content, '<br') < 10
        ? '<div class="doc-keep">'.$content.'</div>' : $content;
    $scope = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $laboratory],
        ['label' => 'Pessoa em formação', 'value' => $record['name']],
        ['label' => 'Actividade', 'value' => $record['capability']],
        ['label' => 'Âmbito', 'value' => $record['department'] ?: 'Todo o laboratório'],
        ['label' => 'Coordenação', 'value' => $record['coordinator']],
        ['label' => 'Situação', 'value' => $record['stage'].($record['active'] ? '' : ' · Conta inactiva')],
        ['label' => 'Registada em', 'value' => $date($record['created_on'])],
        ['label' => 'Prazo', 'value' => $date($record['due_on']).($record['priority'] === 'high' ? ' · Prioridade alta' : '')],
    ]).$line($record['need'], 'Necessidade');
    $plan = $line('Sem sessão agendada.');
    if ($record['scheduled_on']) {
        $plan = ControlledDocument::keyValueGrid([
            ['label' => 'Formação por', 'value' => $record['trainer']],
            ['label' => 'Sessão prevista', 'value' => $date($record['scheduled_on'])],
            ['label' => 'Realizada em', 'value' => $date($record['trained_on'])],
            ['label' => 'Referência', 'value' => $record['training_reference']],
            ['label' => 'Avaliação por', 'value' => $record['assessor']],
            ['label' => 'Método', 'value' => CompetencePlan::METHODS[$record['method']]],
            ['label' => 'Avaliação favorável', 'value' => $date($record['assessed_on'])],
            ['label' => 'Classificação', 'value' => ($record['score'] === null ? '—' : $record['score'].'%').($record['minimum_score'] ? ' · Mínimo de '.$record['minimum_score'].'%' : '')],
        ]).$line($record['programme'], 'Conteúdo e actividades').$line($record['criteria'], 'Critérios de aceitação');
    }
    $decision = $record['qualification_id'] ? ControlledDocument::keyValueGrid([
        ['label' => 'Decisão inicial por', 'value' => $record['authorized_by']],
        ['label' => 'Estado actual', 'value' => $record['stage']],
        ['label' => 'Início', 'value' => $date($record['authorized_from'])],
        ['label' => 'Termo previsto', 'value' => $date($record['authorized_until'])],
    ]) : $line('Sem autorização concedida neste plano.');
    if ($record['changed']) {
        $decision .= $line('Há revisões alteradas ou retiradas. Confirme o impacto das alterações.', 'Atenção');
    }
    $reading = '';
    foreach ($record['documents'] as $row) {
        $edition = $row['current'] ?? $row['assigned'];
        $name = $edition ? implode(' · ', array_filter([$edition['code'], $edition['name']])) : 'Acesso restrito';
        $current = $row['changed'] ? ' · Em vigor '.($row['current']['revision'] ?? 'indisponível') : '';
        $receipt = $row['read_at'] ? 'Leitura confirmada em '.$date($row['read_at'], true)
            : ($row['sent'] ? 'Enviada · Confirmar até '.$date($row['due_on']) : 'Leitura por confirmar');
        $reading .= $keep($line('Plano '.$row['revision'].$current.' · '.$receipt, $name));
    }
    $sources = '';
    foreach ($record['sources'] as $row) {
        $source = $row['source'];
        $state = $row['withdrawal'] ? 'Pedido retirado · '.$row['withdrawal']
            : ($row['fulfilled_at'] ? 'Autorização registada em '.$date($row['fulfilled_at']) : 'Seguimento pendente');
        $sources .= $keep($line($source['name'].' · '.$state, $source['reference']).($row['reason'] === $record['need'] ? '' : $line($row['reason'])));
    }
    $history = '';
    foreach ($record['events'] as $event) {
        $entry = $line($event['by'].' · '.$date($event['at'], true).($event['cycle'] ? ' · Ciclo '.$event['cycle'] : ''), $event['title']);
        $entry .= $line($event['source']['reference'] ?? null, 'Origem');
        if (isset($event['scheduled_on'])) {
            $entry .= $line($event['trainer'].' · '.$date($event['scheduled_on']).' · '.$event['programme'], 'Formação');
            $entry .= $line(CompetencePlan::METHODS[$event['method']].($event['minimum_score'] ? ' · Mínimo de '.$event['minimum_score'].'%' : '').' · '.$event['criteria'], 'Critérios');
        }
        if (isset($event['assessor'])) {
            $entry .= $line($event['assessor'].' · Até '.$date($event['due_on']), 'Avaliação');
        }
        if (isset($event['trained_on'])) {
            $entry .= $line($event['training_reference'].' · '.$date($event['trained_on']), 'Referência');
        }
        if (isset($event['outcome'])) {
            $entry .= $line(($event['outcome'] === 'passed' ? 'Cumpre os critérios' : 'Precisa de reforço').(isset($event['score']) ? ' · '.$event['score'].'%' : ''), $date($event['assessed_on']));
        }
        if ($event['operation'] === 'distribute') {
            $entry .= $line($date($event['due_on']), 'Confirmar leitura até');
        }
        $entry .= $event['operation'] === 'identify' ? '' : $line($event['reason'] ?? null);
        $entry .= $line($event['evidence'] ?? null, 'Evidência').$line($event['next_steps'] ?? null, 'Reforço');
        $entry .= $line($event['editions']->map(fn (array $file): string => $file['name'].($file['read_at'] ? ' · Leitura confirmada em '.$date($file['read_at'], true) : ''))->implode(', '), 'Revisões').$line($event['files']->pluck('name')->implode(', '), 'Anexos');
        $history .= $keep($entry.'<div style="height:1.6mm"></div>');
    }
    $history .= $line($issued_by.' · '.$date(now(), true).' · As ligações dependem do acesso de quem emitiu a ficha.', 'Emissão');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Pessoa e âmbito da competência', $scope],
        ['Formação e avaliação', $plan],
        ['Autorização da actividade', $decision],
        ['Documentos e leitura da edição em vigor', $reading ?: $line('Sem leituras obrigatórias.')],
        ['Registos da qualidade', $sources ?: $line('Sem ligações visíveis.')],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
