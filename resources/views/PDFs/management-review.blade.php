@php
    use App\Models\ManagementReviewDecision;
    use App\Services\ManagementReviewBriefing;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $done = $review->status === 'completed';
    $documentNumber = $review->reference ?: 'RG-'.$review->id;
    $documentTitle = $done ? 'Acta de revisão pela gestão' : 'Revisão pela gestão';
    $documentRevision = max(0, $review->issue - ($done ? 1 : 0));
    $state = $done ? ($packet['frozen'] ? 'Aprovada' : 'Registada') : ($review->pendingApproval() ? 'Para aprovação' : 'Preparação');
    $issueDate = now()->format('d/m/Y');
    $footerNotice = Str::limit((string) $review->scope, 56);
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$state.' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Estado', $state], ['Emissão', $issueDate]];
    $date = fn (?string $value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $text = fn (?string $value): string => filled($value) ? '<p class="doc-text">'.nl2br(e($value), false).'</p>' : '';
    $heading = fn (string $title): string => '<p class="doc-text" style="page-break-after:avoid;"><strong>'.e($title).'</strong></p>';
    $brief = fn (string $html): bool => mb_strlen(strip_tags($html)) < 1100 && substr_count($html, '<br') < 10 && substr_count($html, '<p') < 8;
    $participants = $packet['participants'] ?? $participants;
    $meeting = ControlledDocument::keyValueGrid([
        ['label' => 'Âmbito', 'value' => $review->scope, 'wide' => true],
        ['label' => 'Reunião', 'value' => $date($review->review_date)],
        ['label' => 'Período', 'value' => $date($packet['period']['from']).' a '.$date($packet['period']['to'])],
        ['label' => 'Revisão anterior', 'value' => isset($packet['previous']) ? ($packet['previous']['reference'] ?: 'RG-'.$packet['previous']['id']).' · '.$date($packet['previous']['review_date']) : null, 'wide' => true],
        ['label' => 'Condução', 'value' => $packet['leader'] ?? $review->conductedBy?->name],
        ['label' => 'Aprovação', 'value' => $packet['approver'] ?? $review->approvedBy?->name],
        ['label' => 'Preparada por', 'value' => $packet['prepared_by'] ?? null],
        ['label' => 'Aprovada em', 'value' => $review->approved_at?->format('d/m/Y H:i')],
    ]).($participants ? $text('Participantes · '.implode(', ', $participants)) : '');

    $asAt = $packet['frozen'] ? 'Dados reunidos em '.$date($packet['captured_at'], true).'.' : ($done ? 'Aprovação registada sem cópia das entradas. Consulta actual.' : 'Valores provisórios.');
    $legend = ($archived ? 'Cópia da versão aprovada, sem o seguimento posterior. ' : '').$asAt.' As pendências incluem ciclos anteriores.';
    if ($packet['restricted'] ?? false) {
        $legend .= ' Algumas entradas foram omitidas devido às permissões de consulta.';
    }
    $rows = '';
    $findings = '';
    foreach ($packet['topics'] as $topic) {
        $assessment = $topic['assessment'];
        $label = $topic['changed'] ? 'Rever alteração' : ($assessment ? ManagementReviewBriefing::ASSESSMENTS[$assessment['assessment']] : 'Sem análise');
        $detail = $topic['period_detail'] ?? $topic['detail'];
        $references = collect($topic['records'] ?? [])->pluck('reference')->filter()->map(fn (string $ref): string => Str::limit($ref, 40))->implode(', ');
        $rows .= '<tr><td>'.e($topic['label']).'</td><td>'.e((string) $topic['value']).'</td><td>'.e($detail)
            .(isset($topic['work']) ? '<br>'.e($topic['work']) : '')
            .($references !== '' ? '<br><span class="review-meta">Em destaque · '.e($references).'</span>' : '').'</td><td>'.e($label).'</td></tr>';
        if ($assessment) {
            $entry = '<p class="doc-text review-note"><strong>'.e($topic['label'].' · '.$label).'</strong>'
                .'<span class="review-meta"> · '.e($assessment['by'].' · '.$date($assessment['at'], true)).'</span>'
                .(filled($assessment['note']) ? '<br>'.nl2br(e($assessment['note']), false) : '').'</p>';
            $findings .= $brief($entry) ? '<div class="doc-keep">'.$entry.'</div>' : $entry;
        }
    }
    $inputs = $text($legend).'<table class="doc-results doc-plain"><thead><tr><th style="width:24%;">Entrada</th><th style="width:10%;">Valor</th><th style="width:47%;">Actividade e pendências</th><th style="width:19%;">Análise</th></tr></thead><tbody>'.$rows.'</tbody></table>';
    $plans = '';
    foreach ($packet['commitments'] ?? $commitments as $item) {
        $plans .= $heading($item['reference'].' · '.ManagementReviewDecision::CATEGORIES[$item['category']])
            .($item['source'] ?? null ? $text('Origem · '.$item['source']['reference'].' · '.$item['source']['state'].(! empty($item['await_resolution']) ? ' · Requer fecho na origem' : '')) : '')
            .$text($item['decision']).$text('Critério de eficácia · '.$item['criterion'])
            .$text(($item['owner'] ?? 'Por atribuir').' · Executar até '.$date($item['due_on']).' · Verificar até '.$date($item['verify_on']));
    }

    $followUp = '';
    foreach ($commitments as $item) {
        if ($item['state'] === 'proposed') {
            continue;
        }
        $followUp .= $heading($item['reference'].' · '.$item['label'].($item['late'] ? ' · Em atraso' : ''));
        if ($item['source']) {
            $followUp .= $text('Origem · '.$item['source']['reference'].' · '.$item['source']['state'].' · '.$item['source']['title']);
        }
        if ($item['outdated']) {
            $followUp .= $text('A origem mudou após a verificação. A decisão voltou ao seguimento.');
        }
        foreach (array_reverse($item['events']) as $event) {
            if (in_array($event['operation'], ['propose', 'edit'], true)) {
                continue;
            }
            $followUp .= $text($date($event['at'], true).' · '.$event['by'].' · '.$event['label']
                .($event['operation'] === 'reassign' ? "\n".$event['owner'].' · Executar até '.$date($event['due_on']).' · Verificar até '.$date($event['verify_on']) : '')
                .($event['note'] ? "\n".$event['note'] : '')
                .($event['files'] ? "\nDocumentos · ".implode(', ', array_column($event['files'], 'name')) : ''));
        }
    }
    $revisions = collect($history)->whereIn('event', ['return', 'reopen'])->map(fn (array $event): string =>
        $text($date($event['at'], true).' · '.$event['by'].' · '.$event['description']."\n".$event['reason']))->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .review-meta { color: #475569; font-size: 7.3pt; }
    .review-note { margin: 0 0 2.4mm 0; }
    .doc-section-title { page-break-after: avoid; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $meeting],
        ['Ordem de trabalhos', $text($review->agenda)],
        ['Entradas da revisão', $inputs],
        ['Análise da direcção', $findings, $brief($findings)],
        ['Conclusão', $text($review->summary)],
        ['Deliberações', $text($review->decisions)],
        ['Riscos e oportunidades', $text($review->risks_and_opportunities)],
        ['Melhorias e recursos', $text($review->improvements)],
        ['Decisões com seguimento', $plans, $brief($plans)],
        ['Revisões da acta', $revisions, $brief($revisions)],
        ['Seguimento em '.$issueDate, $followUp, $brief($followUp)],
    ]) !!}
    <div class="doc-end">*** {{ $done ? 'Fim da acta' : 'Fim do documento' }} ***</div>
@endsection
