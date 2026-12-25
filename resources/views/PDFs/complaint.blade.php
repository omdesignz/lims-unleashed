@php
    use App\Models\Complaint;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $row = $complaint;
    $submission = collect($events)->firstWhere('operation', 'received');
    $documentNumber = $row['reference'];
    $documentTitle = 'Tratamento de reclamação';
    $documentRevision = $row['workflow_revision'];
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Uso interno · '.Str::limit($row['title'], 58);
    $stage = $dependencies['outdated'] ? 'Rever encerramento' : $row['stage'];
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$stage.' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Situação', $stage], ['Emissão', $issueDate]];
    $date = fn (?string $value, bool $time = false): ?string => $value
        ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : null;
    $text = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $summary = ControlledDocument::keyValueGrid([
        ['label' => 'Assunto', 'value' => $row['title'], 'wide' => true],
        ['label' => 'Origem', 'value' => $row['from_portal'] ? 'Portal do cliente' : 'Registo interno'],
        ['label' => 'Recebida', 'value' => $date($row['received_at'], true)],
        ['label' => 'Pedido no portal', 'value' => $submission['ticket_reference'] ?? null],
        ['label' => 'Pedido de origem', 'value' => $submission['origin_reference'] ?? null],
        ['label' => 'Cliente', 'value' => $row['customer'] ?? $row['reported_by_name']],
        ['label' => 'Local', 'value' => $row['warehouse']],
        ['label' => 'Tipo', 'value' => Complaint::CATEGORIES[$row['category']] ?? null],
        ['label' => 'Referência', 'value' => $row['subject_reference']],
        ['label' => 'Severidade', 'value' => ['critical' => 'Crítica', 'high' => 'Alta', 'medium' => 'Média', 'low' => 'Baixa'][$row['severity']] ?? null],
        ['label' => 'Responsável', 'value' => $row['owner'] ?? 'Por atribuir'],
        ['label' => 'Confirmada', 'value' => $date($row['acknowledged_at'], true)],
        ['label' => 'Responder até', 'value' => $date($row['response_due_on'])],
    ]).$text($row['description'], 'Relato').$text($row['expected_outcome'], 'Solução pretendida');
    $analysis = $text($row['investigation'], 'Verificações').$text(Complaint::OUTCOMES[$row['outcome']] ?? null, 'Conclusão')
        .$text($row['root_cause'], 'Causa ou fundamento').$text($row['corrective_action'], 'Medidas e justificação');
    $result = ControlledDocument::keyValueGrid([
        ['label' => 'Proposta por', 'value' => $row['proposer']],
        ['label' => 'Proposta em', 'value' => $date($row['proposed_at'], true)],
        ['label' => 'Revisão', 'value' => $row['reviewer']],
        ['label' => 'Respondida', 'value' => $date($row['resolved_at'], true)],
        ['label' => 'Seguimento', 'value' => $date($row['follow_up_on'])],
        ['label' => 'Último contacto', 'value' => $date($row['last_follow_up_at'], true)],
        ['label' => 'Cliente', 'value' => ['accepted' => 'Aceitou a resposta', 'disputed' => 'Pediu nova análise'][$row['feedback']] ?? null],
        ['label' => 'Encerrada', 'value' => $date($row['closed_at'], true)],
    ]).$text($row['response'], $row['resolved_at'] ? 'Resposta comunicada' : 'Proposta ainda não comunicada')
        .$text(['accepted' => 'Aceite no portal', 'confirmed_offline' => 'Confirmada fora do portal', 'no_reply' => 'Sem resposta após o seguimento'][$row['closure_basis']] ?? null, 'Resultado')
        .$text($row['follow_up_notes'], 'Seguimento');
    $sources = $dependencies['outdated'] ? $text('O trabalho associado mudou. O encerramento requer nova análise.') : '';
    foreach ($links as $source) {
        $sources .= $text(($source['title'] ?? 'Registo indisponível').' · '.($source['state'] ?? 'Por verificar'), $source['reference'] ?? 'Origem');
        foreach ($source['actions'] as $action) {
            $sources .= $text($action['title'].' · '.$action['state'], $action['reference']);
        }
    }
    foreach ($reviewDecisions as $decision) {
        $sources .= $text($decision['decision'].' · '.$decision['label'].($decision['outdated'] ? ' · Verificar de novo' : ''), $decision['review'].' · '.$decision['reference']);
    }
    $history = '';
    $labels = [
        'received' => 'Recepção', 'acknowledge' => 'Confirmação', 'assign' => 'Atribuição e prazos', 'note' => 'Nota interna',
        'ask' => 'Pedido de informação', 'message' => 'Mensagem', 'resume' => 'Investigação retomada', 'draft' => 'Investigação',
        'propose' => 'Proposta de resposta', 'return' => 'Devolução', 'approve' => 'Resposta revista e comunicada',
        'comment' => 'Mensagem do cliente', 'accept' => 'Resposta aceite', 'dispute' => 'Pedido de nova análise',
        'follow_up' => 'Contacto de seguimento', 'close' => 'Encerramento', 'reopen' => 'Reabertura',
        'link' => 'Ligação', 'unlink' => 'Retirada de ligação', 'import' => 'Pedido incorporado no registo',
    ];
    foreach (array_reverse($events) as $event) {
        $entry = $text($event['by'].(($event['shared'] ?? false) ? ' · Portal' : ' · Interno'), $date($event['at'], true).' · '.($labels[$event['operation']] ?? 'Actualização'));
        if (!empty($event['channel'])) {
            $entry .= $text(['phone' => 'Telefone', 'email' => 'E-mail', 'letter' => 'Carta', 'meeting' => 'Reunião'][$event['channel']] ?? null, 'Comunicação');
        }
        if (!empty($event['independent'])) {
            $entry .= $text('O revisor confirmou a sua independência em relação ao trabalho reclamado.');
        }
        $entry .= $text($event['owner'] ?? null, 'Responsável').$text($event['reviewer'] ?? null, 'Revisão');
        $entry .= $text($event['source_reference'] ?? null).$text($event['reason'] ?? null, !empty($event['shared']) ? 'Justificação interna' : null);
        if ($event['operation'] !== 'approve' || $event['at'] !== $row['resolved_at']) {
            $entry .= $text($event['body'] ?? null);
        }
        foreach ($event['files'] ?? [] as $file) {
            $entry .= $text($file['name'], !empty($event['share_files']) ? 'Documento partilhado' : 'Evidência interna');
        }
        $history .= mb_strlen($entry) < 850 && substr_count($entry, '<br') < 10 ? '<div class="doc-keep">'.$entry.'</div>' : $entry;
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 2.2mm 0; overflow-wrap: anywhere; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Recepção e âmbito', $summary],
        ['Investigação interna', $analysis],
        ['Resposta e seguimento', $result],
        ['Não conformidades, acções e decisões da gestão', $sources],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
