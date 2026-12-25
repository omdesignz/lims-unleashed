@php
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentNumber = 'MR-'.$lot['id'];
    $current = $material['versions']->first();
    $documentRevision = (string) count($history);
    $documentTitle = 'Ficha de material de referência';
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Uso interno · Consulte o lote antes de utilizar o material.';
    $verification = route('vap-inventory.lots.show', $lot['id']);
    $controlRows = [['Ficha', $documentNumber], ['Recepção', '#'.$lot['root']], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $join = fn (array $values): string => implode(' · ', array_filter($values, fn ($item) => filled($item)));
    $qty = fn ($value): string => str_replace('.', ',', str_contains((string) $value, '.') ? rtrim(rtrim((string) $value, '0'), '.') : (string) $value).' '.$lot['item']['unit'];
    $number = fn ($value): string => str_replace('.', ',', (string) $value);
    $states = ['held' => 'Quarentena', 'withdrawn' => 'Retirado', 'released' => 'Libertado'];
    $state = fn ($part): string => match (true) {
        $part['release_state'] === 'withdrawn' => 'Retirado',
        (float) $part['qty_remaining'] <= 0 => 'Sem saldo',
        $part['archived'] => 'Arquivado',
        $part['effective_expiry'] && $part['effective_expiry'] < $today => 'Vencido',
        $part['release_state'] === 'held' => 'Quarentena',
        (bool) $part['issue_block'] => 'Indisponível',
        default => 'Libertado',
    };
    $identity = ControlledDocument::keyValueGrid([
        ['label'=>'Laboratório','value'=>$laboratory],
        ['label'=>'Material','value'=>$lot['item']['name']],
        ['label'=>'Lote','value'=>$lot['batch_number']],
        ['label'=>'Armazém','value'=>$lot['warehouse']['name']],
        ['label'=>'Recepção','value'=>$date($lot['received_date'])],
        ['label'=>'Recebido','value'=>$qty($lot['qty_received'])],
        ['label'=>'Estado','value'=>$state($lot)],
        ['label'=>'Saldo físico','value'=>$qty($lot['qty_remaining'])],
        ['label'=>'Abertura','value'=>$date($lot['opened_on'])],
        ['label'=>'Validade efectiva','value'=>$date($lot['effective_expiry'])],
        ['label'=>'Pedido','value'=>$order['reference'] ?? null],
        ['label'=>'Fornecedor','value'=>$supplier['name'] ?? null],
    ]);
    if (!$current || $current['decision'] !== 'approved' || $state($lot) !== 'Libertado') {
        $identity .= $line($current['label'] ?? 'Sem documento registado', 'Não utilizar');
    }
    $versions = '';
    foreach ($material['versions'] as $index => $version) {
        $versions .= '<div class="doc-keep">'
            .$line($join([$version['number'], $version['label'], $index ? 'Versão anterior' : 'Versão actual']), $version['reference'])
            .$line($join([$version['producer'], $version['producer_lot'], $version['matrix']]), $version['kind'] === 'certified' ? 'Material certificado' : 'Material de referência')
            .$line($date($version['issued_on']).' a '.$date($version['expires_on']), 'Vigência do documento').'</div>';
        foreach ($version['properties'] as $property) {
            $versions .= $line($join([$number($property['value']).' '.$property['unit'],
                filled($property['uncertainty'] ?? null) ? 'Incerteza '.$number($property['uncertainty']).' '.$property['unit'] : 'Incerteza não declarada',
                $property['coverage'] ?? null]), $property['name']);
        }
        $versions .= $line($version['intended_use'], 'Uso previsto').$line($version['storage'], 'Conservação')
            .$line($version['traceability'], 'Rastreabilidade declarada');
        foreach ($version['references'] as $ref) {
            $versions .= $line($join([$ref['code'], $ref['chain']->join(' → ') ?: $ref['number'],
                $date($ref['used_on']), $ref['blocked'] ? 'Suspenso' : null]), 'Padrão associado');
        }
        $versions .= $line($join([$version['evidence_reference'], $version['files']->pluck('name')->join(', ')]), 'Evidência')
            .$line($join([$version['author'], $date($version['submitted'], true)]), 'Submissão');
        if ($version['reviewed']) {
            $versions .= $line($join([$version['reviewer'], $date($version['reviewed'], true), $version['review_note']]),
                $version['decision'] === 'returned' ? 'Devolução' : 'Verificação');
            foreach ($version['checks'] ?? [] as $check) {
                $versions .= $line('• '.$check);
            }
        }
        if ($withdrawal = $version['withdrawal']) {
            $versions .= $line($join([$withdrawal['by'], $date($withdrawal['at'], true), $withdrawal['reason']]), 'Retirada');
        }
        $versions .= $line($version['uses'].' · '.$qty($version['consumed']), 'Consumos activos desta versão');
    }
    $balances = '';
    foreach ($family as $part) {
        $balances .= $line($join([$part['warehouse']['name'], $qty($part['qty_remaining']), $state($part), 'Validade '.$date($part['effective_expiry'])]), '#'.$part['id']);
    }
    foreach ($transit as $transfer) {
        $balances .= $line($join([$transfer['destination'], $qty($transfer['quantity'])]), 'Em trânsito #'.$transfer['id']);
    }
    $links = '';
    foreach ($provenance['outputs'] ?? [] as $output) {
        $links .= $line($join([$output['code'], $output['name'], $date($output['used_on'])]), 'Preparação');
    }
    foreach ($provenance['controls'] ?? [] as $control) {
        $links .= $line($join([$control['code'] ?: '#'.$control['id'], $control['name'], $control['review'] ? 'Revisão pendente' : null]), 'CQ interno');
    }
    foreach ($material['incidents'] as $issue) {
        $links .= $line($join([$issue['number'], $issue['status']]), $issue['reference']);
    }
    foreach ($cases as $case) {
        $links .= $line($join([$case['title'], $case['status'] === 'closed' ? 'Encerrada' : 'Em acompanhamento']), $case['nc_number']);
    }
    $recent = '';
    if ($usage['count'] > $usage['rows']->count()) {
        $recent = $line('Últimos '.$usage['rows']->count().' de '.$usage['count'].' consumos activos. Consulte o histórico completo na ficha do lote.');
    }
    foreach ($usage['rows'] as $entry) {
        $recent .= $line($join([$date($entry['date']), $qty($entry['quantity']), $entry['operator'] ?? null,
            isset($entry['certificate']) ? $entry['certificate']['number'].' v'.$entry['certificate']['version'] : null,
            'Validade na utilização '.$date($entry['expiry_at_use'] ?? null), $entry['equipment']['name'] ?? null]), '#'.$entry['id']);
    }
    $log = '';
    foreach ($history as $event) {
        $log .= $line($join([$event['actor'], $event['reason'], $event['inspection'] ?? null, $states[$event['state']] ?? null]), $date($event['at'], true));
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1mm 0; line-height: 1.35; }
    .doc-keep { margin-bottom: 2mm; page-break-inside: avoid; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação e disponibilidade', $identity],
        ['Documento e verificação', $versions ?: $line('Aguarda documento do produtor.')],
        ['Saldo por parcela da recepção', $balances],
        ['Consumos activos da recepção', $recent ?: $line('Sem consumos activos.')],
        ['Utilizações e investigações associadas', $links],
        ['Histórico da parcela seleccionada', $log],
    ]) !!}
    <div class="doc-keep">
        {!! $line($issuedBy.' · '.$date(now(), true).' · Inclui apenas os registos acessíveis a quem emitiu a ficha.', 'Emissão') !!}
        {!! ControlledDocument::endMark('documento') !!}
    </div>
@endsection
