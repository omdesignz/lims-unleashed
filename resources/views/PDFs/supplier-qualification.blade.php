@php
    use App\Models\InventorySupplierAssessment;
    use App\Services\SupplierConnections;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $snapshot = $assessment->evidence_snapshot;
    $documentNumber = $assessment->reference();
    $documentRevision = (string) max(1, count($assessment->history ?? []));
    $documentTitle = 'Qualificação de fornecedor';
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Uso interno · Consulte a ficha antes de contratar.';
    $verification = SupplierConnections::url($assessment->inventory_item_supplier_id, $assessment->id);
    $controlRows = [['Ficha', $documentNumber], ['Revisão', $documentRevision], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $current = ($card['current']['id'] ?? null) === $assessment->id;
    $effective = match (true) {
        $assessment->supplier?->trashed() => 'Fornecedor arquivado',
        ! $current => 'Este registo não autoriza novas contratações.',
        default => $card['reason'] ?: ($card['warning'] ?: 'Decisão em vigor'),
    };
    $identity = ControlledDocument::keyValueGrid([
        ['label'=>'Laboratório','value'=>$laboratory],
        ['label'=>'Fornecedor','value'=>$snapshot['name'] ?? $assessment->supplier?->name ?? '—'],
        ['label'=>'Avaliação','value'=>$date($assessment->assessment_date)],
        ['label'=>'Próxima revisão','value'=>$date($assessment->next_review_at)],
        ['label'=>'Etapa','value'=>InventorySupplierAssessment::PHASES[$assessment->phase]],
        ['label'=>$current || $assessment->is_active ? 'Decisão' : 'Proposta','value'=>InventorySupplierAssessment::DECISIONS[$assessment->status] ?? $assessment->status],
        ['label'=>'Risco','value'=>InventorySupplierAssessment::RISKS[$assessment->risk_level] ?? $assessment->risk_level],
        ['label'=>'Responsável','value'=>$assessment->owner?->name ?: '—'],
    ]).$line($effective, 'Utilização à data de emissão')
      .$line(collect($assessment->supply_scopes)->map(fn ($key) => InventorySupplierAssessment::SCOPES[$key])->join(', '), 'Âmbito')
      .$line($assessment->scope_notes, 'Condições').$line($assessment->department?->name, 'Departamento')
      .$line($assessment->previous_id ? 'AF-'.$assessment->previous_id : null, 'Avaliação anterior');
    $scores = collect(InventorySupplierAssessment::SCORES)->map(fn ($label, $key) => $label.' '.($assessment->{$key} ?: '—').'/5')->join(' · ');
    $evidence = $line($scores, 'Pontuação '.$assessment->total_score.'/100')
        .$line($assessment->evidence_reference, 'Referência').$line($assessment->strengths, 'Pontos fortes')
        .$line($assessment->gaps, 'Lacunas').$line($assessment->notes, 'Observações');
    if ($m = $snapshot['metrics'] ?? null) {
        $count = fn (string $key, string $single, string $plural): string => $m[$key].' '.($m[$key] === 1 ? $single : $plural);
        $evidence .= $line('Últimos 12 meses em '.$date($snapshot['on']).' · '.$count('deliveries', 'linha recebida', 'linhas recebidas').' · '
            .(isset($m['on_time_rate']) ? $m['on_time_rate'].'% no prazo' : 'Pontualidade sem dados').' · '.$count('deviations', 'desvio na recepção', 'desvios na recepção').' · '
            .$count('services', 'intervenção', 'intervenções').' · '.$count('failed_calibrations', 'calibração rejeitada', 'calibrações rejeitadas').' · '
            .$count('cases', 'não conformidade', 'não conformidades'), 'Desempenho')
            .$line($count('overdue_lines', 'linha em atraso', 'linhas em atraso').' · '.$count('unresolved', 'não conformidade por verificar', 'não conformidades por verificar').' · '
            .$count('critical', 'crítica', 'críticas'), 'Pendentes na avaliação');
    }
    foreach ($snapshot['files'] ?? [] as $file) {
        $evidence .= $line($file['name'].' · '.substr($file['sha256'], 0, 16), 'Documento');
    }
    $follow = $line($assessment->assessedBy?->name, 'Avaliado por')
        .$line($assessment->reviewed_at ? $assessment->reviewer?->name.' · '.$date($assessment->reviewed_at, true) : null, 'Decisão registada por')
        .$line($assessment->review_note, 'Parecer').$line($assessment->hold_reason, 'Suspensão')
        .$line($assessment->corrective_actions, 'Acções correctivas').$line($assessment->follow_up_actions, 'Medidas acordadas')
        .$line($assessment->action_state ? InventorySupplierAssessment::ACTIONS[$assessment->action_state].' · Prazo '.$date($assessment->follow_up_due_at) : null, 'Seguimento');
    $history = '';
    foreach ($assessment->history ?? [] as $event) {
        $history .= $line($event['title'].' · '.$event['by'], $date($event['at'], true))
            .$line($event['note']).$line(collect($event['files'])->pluck('name')->join(' · '), 'Anexos');
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Fornecedor e âmbito', $identity],
        ['Avaliação e evidências', $evidence],
        ['Decisão e medidas', $follow],
        ['Histórico', $history],
    ]) !!}
    {!! $line($issued_by.' · '.$date(now(), true), 'Emissão') !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
