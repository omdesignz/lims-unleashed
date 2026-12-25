@php
    use App\Models\QualityRisk;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $opportunity = $risk['kind'] === 'opportunity';
    $documentNumber = $risk['reference'];
    $documentTitle = $opportunity ? 'Ficha de oportunidade' : 'Ficha de risco';
    $documentRevision = $risk['workflow_revision'];
    $issueDate = now()->format('d/m/Y');
    $footerNotice = Str::limit($risk['title'], 60);
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$risk['label'].' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Situação', $risk['label']], ['Emissão', $issueDate]];
    $date = fn (?string $value, bool $time = false): string => $value
        ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $text = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $score = fn (array $row): string => $row['likelihood']
        ? ($row['likelihood'] * $row['impact']).' / 25 ('.$row['likelihood'].' × '.$row['impact'].')' : 'Por avaliar';
    $target = $risk['target'] ? ($opportunity ? '≥ ' : '≤ ').$risk['target'].' / 25 ('.$risk['target_likelihood'].' × '.$risk['target_impact'].')' : null;
    $summary = ControlledDocument::keyValueGrid([
        ['label' => 'Assunto', 'value' => $risk['title'], 'wide' => true],
        ['label' => 'Área', 'value' => QualityRisk::AREAS[$risk['area']]],
        ['label' => 'Responsável', 'value' => $risk['owner'] ?? 'Por atribuir'],
        ['label' => 'Avaliação inicial', 'value' => $ratings ? $score($ratings[0]) : 'Por avaliar'],
        ['label' => 'Avaliação actual', 'value' => $score($risk)],
        ['label' => $opportunity ? 'Benefício pretendido' : 'Risco residual', 'value' => $target],
        ['label' => 'Estratégia', 'value' => QualityRisk::TREATMENTS[$risk['kind']][$risk['treatment']] ?? null],
    ]);
    $summary .= $text($risk['cause'], $opportunity ? 'Condição favorável' : 'Causa ou condição')
        .$text($risk['effect'], $opportunity ? 'Benefício esperado' : 'Consequência')
        .$text($risk['controls'], 'Controlos existentes');
    $outcome = $risk['outdated'] ? 'A origem mudou. Rever a conclusão.' : (QualityRisk::OUTCOMES[$risk['outcome']] ?? $risk['label']);
    $plan = $text($risk['plan'] ?: 'Por definir', $risk['treatment'] === 'accept' || $risk['treatment'] === 'decline' ? 'Fundamento' : 'Plano')
        .$text($risk['criterion'], 'Critério de eficácia')
        .ControlledDocument::keyValueGrid([
            ['label' => 'Prazo de execução', 'value' => $risk['due_at'] ? $date($risk['due_at']) : null],
            ['label' => 'Execução', 'value' => $risk['plan_done_at'] ? $date($risk['plan_done_at'], true) : null],
            ['label' => 'Verificador previsto', 'value' => $risk['reviewer'] ?? 'Gestor de riscos'],
            ['label' => 'Verificar até', 'value' => $risk['verify_on'] ? $date($risk['verify_on']) : null],
            ['label' => 'Resultado', 'value' => $outcome],
            ['label' => 'Verificação', 'value' => $risk['verified_at'] ? $date($risk['verified_at'], true) : null],
            ['label' => 'Próxima avaliação', 'value' => $risk['next_review_at'] ? $date($risk['next_review_at']) : null],
            ['label' => 'Encerramento', 'value' => $risk['closed_at'] ? $date($risk['closed_at'], true) : null],
        ]);
    $measures = '';
    foreach ($risk['measures'] as $index => $item) {
        $state = $item['completed_at'] ? 'Concluída por '.($item['completed_by'] ?? 'Pessoa removida').' em '.$date($item['completed_at'], true)
            : ($item['late'] ? 'Em atraso' : 'Por executar');
        $measures .= $text($item['description'], ($index + 1).' · '.($item['owner'] ?? 'Por atribuir').' · Até '.$date($item['due_on']).' · '.$state);
    }
    $sources = '';
    foreach ($risk['connections'] as $row) {
        if ($row['restricted'] ?? false) {
            $sources .= $text('Registo com acesso reservado'.($row['await_resolution'] ? ' · Verificação condicionada' : ''));

            continue;
        }
        $sources .= $text(implode(' · ', array_filter([$row['title'] ?? null, $row['state'] ?? 'Origem indisponível',
            $row['await_resolution'] ? (! empty($row['ready']) ? 'Condição cumprida' : 'Aguarda conclusão') : 'Referência',
        ])), $row['label'].' · '.($row['reference'] ?? '—'));
    }
    foreach ($decisions as $row) {
        $sources .= $text($row['decision'], $row['review'].' · '.$row['reference'].' · '.$row['label'].' · '.($row['owner'] ?? 'Por atribuir'));
    }
    $assessments = '';
    foreach ($ratings as $rating) {
        $assessments .= $text($rating['note'] ?: 'Avaliação', $date($rating['at'], true).' · '.($rating['by'] ?: 'Pessoa removida').' · '.$score($rating));
    }
    $history = '';
    foreach (array_reverse($risk['events']) as $event) {
        $detail = array_filter([
            ! empty($event['source']) ? $event['source'].($event['await_resolution'] ? ' · Conclusão obrigatória' : ' · Apenas referência') : null,
            isset($event['description']) ? $event['description'].' · '.($event['assignee'] ?? 'Por atribuir').' · Até '.$date($event['due_on']) : null,
            $event['note'] ?? null,
            in_array($event['operation'], ['updated', 'implement'], true) ? ($event['plan'] ?? null) : null,
            $event['operation'] === 'updated' ? ($event['criterion'] ?? null) : null,
            isset($event['score']) ? 'Avaliação '.$event['score'].' / 25'.(isset($event['target']) ? ' · Meta '.$event['target'] : '') : null,
            ($event['outcome'] ?? null) === 'ineffective' ? 'Executar até '.$date($event['due_at']).' · Verificar até '.$date($event['verify_on']) : null,
            ($event['closed'] ?? false) ? 'Encerrado' : (! empty($event['next_review_at']) ? 'Próxima avaliação em '.$date($event['next_review_at']) : null),
            $event['files'] ? 'Documentos · '.implode(', ', array_column($event['files'], 'name')) : null,
        ], fn (?string $value): bool => filled($value));
        $heading = $event['revision'].' · '.$date($event['at'], true).' · '.$event['by'].' · '.$event['label'];
        $entry = $detail ? $text(implode("\n", $detail), $heading) : $text($heading);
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
        ['Identificação', $summary],
        [$opportunity ? 'Aproveitamento e seguimento' : 'Tratamento e seguimento', $plan],
        ['Medidas', $measures],
        ['Registos associados e decisões da gestão', $sources],
        ['Avaliações · probabilidade × '.($opportunity ? 'benefício' : 'impacto'), $assessments],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
