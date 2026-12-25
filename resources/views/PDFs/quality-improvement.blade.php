@php
    use App\Models\QualityImprovement;
    use App\Models\QualityObjective;
    use App\Models\QualityRisk;
    use App\Services\ImprovementSources;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $documentNumber = $item['reference'];
    $documentTitle = 'Melhoria contínua';
    $documentRevision = $item['workflow_revision'];
    $issueDate = now()->format('d/m/Y');
    $footerNotice = Str::limit($item['title'], 60);
    $verification = $documentNumber.' · Rev. '.$documentRevision.' · '.$item['label'].' · '.$issueDate;
    $controlRows = [['N.º', $documentNumber], ['Situação', $item['label']], ['Emissão', $issueDate]];
    $date = fn (?string $value, bool $time = false): string => $value
        ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $text = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $keep = fn (string $entry): string => mb_strlen($entry) < 950 && substr_count($entry, '<br') < 10
        ? '<div class="doc-keep">'.$entry.'</div>' : $entry;
    $number = fn (?float $value, ?string $unit): string => $value === null ? '—' : trim(rtrim(rtrim(number_format($value, 4, ',', ' '), '0'), ',').' '.$unit);
    $summary = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $laboratory, 'wide' => true],
        ['label' => 'Proposta', 'value' => $item['title'], 'wide' => true],
        ['label' => 'Área', 'value' => QualityRisk::AREAS[$item['area']]],
        ['label' => 'Prioridade', 'value' => QualityImprovement::PRIORITIES[$item['priority']]],
        ['label' => 'Proposta por', 'value' => $item['proposer']],
        ['label' => 'Registada a', 'value' => $date($item['created_at'])],
        ['label' => 'Responsável', 'value' => $item['owner']],
        ['label' => 'Decidir até', 'value' => in_array($item['stage'], ['proposed', 'rework'], true) ? $date($item['decide_by']) : null],
    ]);
    $summary .= $text($item['opportunity'], 'Observação').$text($item['benefit'], 'Benefício esperado');
    $sources = $plan = $actions = $history = '';
    foreach ($item['links'] as $link) {
        $condition = $link['required'] ? ($link['ready'] ? 'Condição cumprida' : 'Aguarda conclusão') : 'Referência';
        if ($link['baseline_cycle'] || $link['confirmation_cycle']) {
            $condition = implode(' · ', array_filter([
                $link['baseline_cycle'] ? 'Valor inicial do ciclo '.$link['baseline_cycle'] : null,
                $link['confirmation_cycle'] ? 'Verificação do ciclo '.$link['confirmation_cycle'] : null,
            ]));
        }
        $sources .= $keep($text(implode(' · ', array_filter([$link['title'] ?? null, $link['detail'] ?? null, $link['state'], $condition])),
            ImprovementSources::TYPES[$link['type']].' · '.$link['reference']));
    }
    if ($item['cycle']) {
        $plan = ControlledDocument::keyValueGrid([
            ['label' => 'Indicador', 'value' => $item['indicator'], 'wide' => true],
            ['label' => 'Valor inicial', 'value' => $number($item['baseline'], $item['unit'])],
            ['label' => 'Meta', 'value' => QualityObjective::DIRECTIONS[$item['direction']].' '.$number($item['target'], $item['unit'])],
            ['label' => 'Acções concluídas', 'value' => $item['done'].' de '.$item['total']],
            ['label' => 'Execução', 'value' => $date($item['implemented_at'])],
            ['label' => 'Quem verifica', 'value' => $item['reviewer']],
            ['label' => 'Data prevista', 'value' => $date($item['verify_on'])],
            ['label' => $item['outdated'] ? 'Resultado anterior' : 'Resultado', 'value' => $number($item['result'], $item['unit'])],
            ['label' => 'Verificado a', 'value' => $date($item['verified_at'])],
            ['label' => 'Referência inicial', 'value' => $item['baseline_period']['reference'] ?? null],
            ['label' => 'Confirmação', 'value' => $item['confirmation']['reference'] ?? null],
        ]).$text($item['method'], 'Método de verificação');
        if ($item['outdated'] || $item['baseline_changed']) {
            $plan .= $text('Os dados de origem mudaram. A conclusão anterior não comprova a eficácia actual.', 'Revisão necessária');
            if ($item['confirmation']) {
                $plan .= $text($item['confirmation']['state'], 'Medição actual');
            }
        }
        foreach ($item['actions'] as $action) {
            $state = $action['completed_at'] ? 'Concluída por '.$action['completed_by'].' a '.$date($action['completed_at'], true)
                : (($action['cycle'] === $item['cycle'] && $item['stage'] === 'implementing') ? 'Por executar' : 'Interrompida');
            $heading = 'Ciclo '.$action['cycle'].' · '.$action['owner'].' · Até '.$date($action['due_on']);
            $actions .= $keep($text($action['description'], $heading).$text($state).$text($action['implementation'], 'Execução'));
        }
    }
    foreach (array_reverse($item['events']) as $event) {
        $details = array_filter([
            $event['reference'] ?? null, $event['description'] ?? null,
            isset($event['previous_owner']) ? $event['previous_owner'].' · '.$date($event['previous_due_on']).' → '.$event['owner'].' · '.$date($event['due_on']) : null,
            isset($event['reviewer']) ? $event['owner'].' · Verificação por '.$event['reviewer'].' a partir de '.$date($event['verify_on']) : null,
            isset($event['indicator']) ? $event['indicator'].' · '.$number($event['baseline'], $event['unit']).' → '.QualityObjective::DIRECTIONS[$event['direction']].' '.$number($event['target'], $event['unit']) : null,
            $event['metric'] ?? null, $event['reading_detail'] ?? null,
            isset($event['decide_by']) ? 'Responsável · '.$event['owner'].' · Decidir até '.$date($event['decide_by']) : null,
            isset($event['method']) && $event['cycle'] !== $item['cycle'] ? 'Método · '.$event['method'] : null,
            ...array_map(fn (array $condition): string => $condition['reference'].' · '.($condition['ready'] ? 'Condição cumprida' : 'Condição pendente').' · '.$condition['state'], $event['conditions'] ?? []),
            isset($event['result']) ? ($event['outcome'] === 'effective' ? 'Eficácia confirmada' : 'Devolvida para revisão').' · '.$number($event['result'], $event['unit']) : null,
            $event['confirmation'] ?? null,
            $event['operation'] === 'complete' ? null : ($event['note'] ?? null),
            isset($event['next_steps']) ? 'Passos seguintes · '.$event['next_steps'] : null,
            $event['files'] ? 'Documentos · '.implode(', ', array_column($event['files'], 'name')) : null,
        ], fn (?string $value): bool => filled($value));
        $heading = $event['revision'].' · '.$date($event['at'], true).' · '.$event['by'].' · '.$event['title'].($event['cycle'] ? ' · Ciclo '.$event['cycle'] : '');
        $history .= $keep($details ? $text(implode("\n", $details), $heading) : $text($heading));
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 2.2mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Oportunidade', $summary],
        ['Origens e condições', $sources],
        ['Medição e eficácia · Ciclo '.$item['cycle'], $plan],
        ['Acções e execução', $actions],
        ['Histórico de decisões e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
