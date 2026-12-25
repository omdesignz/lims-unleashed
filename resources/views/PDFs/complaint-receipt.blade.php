@php
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentNumber = $progress['reference'];
    $documentTitle = 'Comprovativo de reclamação';
    $documentRevision = count($messages) + 1;
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Exemplar do cliente · '.$ticket['reference'];
    [$stage, $next] = match (true) {
        $progress['status'] === 'closed' => ['Encerrada', 'Se o problema persistir, pode pedir nova análise na mesma conversa.'],
        $progress['feedback'] === 'accepted' => ['Resposta aceite', 'O laboratório recebeu a sua confirmação e vai concluir o seguimento.'],
        $progress['status'] === 'resolved' => ['Respondida', 'Confirme se o assunto ficou resolvido ou peça nova análise no portal.'],
        $progress['awaiting_customer'] => ['Aguarda informação', 'Responda ao pedido de informação do laboratório no portal.'],
        $progress['feedback'] === 'disputed' => ['Em nova análise', 'A equipa voltou a investigar o assunto. Pode juntar informação na conversa.'],
        $progress['status'] === 'in_review' => ['Em investigação', 'A equipa está a analisar a reclamação. Pode juntar informação na conversa.'],
        default => ['Recebida', 'O laboratório vai confirmar a recepção e indicar o prazo de resposta na conversa.'],
    };
    $verification = $documentNumber.' · '.$ticket['reference'].' · '.$stage.' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Situação', $stage], ['Emissão', $issueDate]];
    $date = fn (DateTimeInterface|string|null $value, bool $time = false): ?string => $value
        ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : null;
    $text = fn (?string $value, string $label): string => filled($value)
        ? '<p class="doc-text"><strong>'.e($label).'</strong> · '.nl2br(e($value), false).'</p>' : '';
    $attachments = fn (array $files): string => $files ? $text(implode(', ', array_column($files, 'name')), 'Anexos no portal') : '';
    $summary = ControlledDocument::keyValueGrid([
        ['label' => 'Assunto', 'value' => $ticket['title'], 'wide' => true],
        ['label' => 'Laboratório', 'value' => $ticket['laboratory']],
        ['label' => 'Local do cliente', 'value' => $ticket['site']],
        ['label' => 'Pedido', 'value' => $ticket['reference']],
        ['label' => 'Submetida', 'value' => $date($ticket['submitted_at'], true)],
        ['label' => 'Tipo', 'value' => $progress['category']],
        ['label' => 'Referência', 'value' => $progress['subject_reference']],
        ['label' => 'Pedido de origem', 'value' => $progress['subject']['reference'] ?? null],
    ]).$text($ticket['description'], 'Relato').$text($progress['expected_outcome'], 'Solução pretendida').$attachments($progress['files']);
    $status = ControlledDocument::keyValueGrid([
        ['label' => 'Confirmada', 'value' => $date($progress['acknowledged_at'], true)],
        ['label' => 'Resposta prevista', 'value' => $date($progress['response_due_on'])],
        ['label' => 'Respondida', 'value' => $date($progress['resolved_at'], true)],
        ['label' => $progress['feedback'] === 'accepted' ? 'Resposta aceite' : 'Nova análise pedida', 'value' => $date($progress['feedback_at'], true)],
        ['label' => 'Seguimento previsto', 'value' => $progress['status'] === 'resolved' && !$progress['feedback'] ? $date($progress['follow_up_on']) : null],
        ['label' => 'Encerrada', 'value' => $date($progress['closed_at'], true)],
    ]).$text($next, $stage);
    $history = '';
    foreach ($messages as $message) {
        $label = match ($message['kind']) {
            'approve' => 'Resposta do laboratório', 'ask' => 'Pedido de informação', 'follow_up' => 'Seguimento do laboratório',
            'dispute' => 'Nova análise pedida pelo cliente', 'accept' => 'Confirmação do cliente',
            default => $message['from_lab'] ? 'Laboratório' : 'Cliente',
        };
        $line = $text($message['body'], $date($message['created_at'], true).' · '.$label).$attachments($message['files']);
        $history .= mb_strlen($line) < 850 && substr_count($line, '<br') < 10 ? '<div class="doc-keep">'.$line.'</div>' : $line;
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 2.2mm 0; overflow-wrap: anywhere; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Reclamação apresentada', $summary],
        ['Situação em '.now()->format('d/m/Y H:i'), $status],
        ['Conversa no portal', $history],
    ]) !!}
    {!! ControlledDocument::endMark('comprovativo') !!}
@endsection
