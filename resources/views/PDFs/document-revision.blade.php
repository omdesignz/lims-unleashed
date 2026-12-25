@php
    use App\Services\DocumentQualityLinks;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $documentNumber = data_get($edition->issue, 'document_number', $file->document_number) ?: 'DOC-'.Str::upper(substr($file->id, -8));
    $documentTitle = 'Ficha de controlo documental';
    $documentRevision = $edition->revision_code;
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Registo de controlo · Consulte a revisão em vigor na biblioteca.';
    $verification = route('file-manager.show', [$file, 'version' => $edition->id]);
    $controlRows = [['N.º', Str::limit($documentNumber, 34)], ['Revisão', $documentRevision], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $keep = fn (string $content): string => mb_strlen($content) < 950 && substr_count($content, '<br') < 10
        ? '<div class="doc-keep">'.$content.'</div>' : $content;
    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $laboratory, 'wide' => true],
        ['label' => 'Documento', 'value' => $edition->issue['name'] ?? $file->name, 'wide' => true],
        ['label' => 'Situação', 'value' => $state],
        ['label' => 'Responsável', 'value' => data_get($edition->issue, 'owner', $file->owner?->name)],
        ['label' => 'Preparada por', 'value' => $edition->creator?->name],
        ['label' => 'Data de criação', 'value' => $date($edition->created_at, true)],
        ['label' => 'Aprovação', 'value' => $edition->approver?->name ?? $edition->designatedApprover?->name],
        ['label' => 'Aprovada a', 'value' => $date($edition->approved_at, true)],
        ['label' => 'Entrada em vigor', 'value' => $date($edition->effective_at)],
        ['label' => 'Revisão periódica prevista', 'value' => $date($edition->review_due_at)],
    ]);
    $identification .= $line($edition->change_reason, 'Motivo da edição');
    $statuses = ['pending' => 'Pendente', 'in_progress' => 'Em curso', 'completed' => 'Favorável', 'rejected' => 'Devolvida', 'cancelled' => 'Cancelada'];
    $assessment = $decisions = $circulation = $sources = '';
    foreach ($opinions as $task) {
        $summary = 'Ronda '.($task['round'] ?: 1).' · '.($task['assignee'] ?: 'Pessoa removida').' · '.$statuses[$task['status']];
        $detail = $line($date($task['completed_at'] ?? $task['created_at'], true).($task['due_date'] ? ' · Prazo '.$date($task['due_date']) : ''), $summary);
        foreach ($task['comments'] as $comment) {
            $detail .= $line($comment['comment'], ($comment['by'] ?: 'Pessoa removida').' · '.$date($comment['at'], true));
        }
        $assessment .= $keep($detail);
    }
    foreach ($reviews as $event) {
        $heading = $event->causer?->name.' · '.$date($event->created_at, true);
        $decisions .= $keep($line(rtrim($event->description, '.').' · '.$event->getProperty('change_reason'), $heading));
    }
    if (! $decisions && $edition->approved_at) {
        $decisions = $line($edition->approval_reason ?: 'Aprovação registada.', $edition->approver?->name);
    }
    foreach ($deliveries as $delivery) {
        $status = $delivery['confirmed_at'] ? 'Confirmada a '.$date($delivery['confirmed_at'], true)
            : ($delivery['late'] ? 'Em atraso' : ($delivery['active'] ? 'Pendente' : 'Sem confirmação'));
        $detail = $line('Entregue por '.($delivery['sender'] ?: 'pessoa removida').' a '.$date($delivery['at'], true).' · Prazo '.$date($delivery['due_on']), $delivery['name'].' · '.$status);
        $detail .= $line($delivery['instructions'], 'Instruções');
        if ($delivery['reminded_at']) {
            $detail .= $line($date($delivery['reminded_at'], true), 'Último lembrete');
        }
        if ($delivery['withdrawn_at']) {
            $detail .= $line($delivery['withdrawal_reason'], 'Retirada por '.$delivery['revoker'].' a '.$date($delivery['withdrawn_at'], true));
        }
        $circulation .= $keep($detail);
    }
    foreach ($receipts as $receipt) {
        if (! $deliveries->where('user_id', $receipt->user_id)->whereNotNull('confirmed_at')->count()) {
            $circulation .= $line('Leitura confirmada a '.$date($receipt->created_at, true), $receipt->user?->name);
        }
    }
    foreach ($connections as $entry) {
        $source = $entry['source'];
        $outcome = ['issued' => 'Documento emitido', 'revised' => 'Alteração em vigor', 'unchanged' => 'Mantida sem alterações', 'withdrawn' => 'Ligação retirada'][$entry['outcome']] ?? ($entry['pending'] ? 'Revisão pedida' : 'Referência');
        $detail = $line($source['name'], DocumentQualityLinks::TYPES[$source['type']].' · '.$source['reference'].' · '.$outcome);
        $detail .= $line($entry['reason'], $entry['revision'].' · '.$entry['by'].' · '.$date($entry['at']));
        if ($entry['pending']) {
            $detail .= $line($date($entry['due_on']), 'Prazo de resposta');
        }
        $detail .= $line($entry['resolution'], implode(' · ', array_filter([$entry['response'], $entry['resolved_by'], $date($entry['resolved_at'])])));
        $sources .= $keep($detail);
    }
    $proof = $line(! $intact ? 'Ficheiro indisponível ou diferente do registo.' : ($edition->checksum ? 'Conteúdo conferido na emissão desta ficha.' : 'Sem soma de controlo de origem.'), 'Integridade');
    $proof .= $edition->checksum ? $line(implode(' ', str_split($edition->checksum, 16)), 'SHA-256') : '';
    $proof .= $line($issued_by.' · '.$date(now(), true).' · Apenas as ligações acessíveis a quem emitiu a ficha.', 'Emissão');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação da revisão', $identification],
        ['Pareceres e devoluções', $assessment],
        ['Decisões e revisão periódica', $decisions],
        ['Distribuição e leitura', $circulation],
        ['Ligações à qualidade', $sources],
        ['Verificação do registo', $keep($proof)],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
