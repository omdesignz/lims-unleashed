@php
    use App\Services\InternalQualityControlReview;
    use App\Support\ControlledDocument;
    use Carbon\CarbonImmutable;

    $gate = $record['gate'];
    $totals = $gate['totals'];
    $current = $gate['current_decision'];
    $decisions = [...InternalQualityControlReview::DECISIONS, 'review_completed' => 'Revisão técnica concluída'];
    $date = static fn (?string $value): ?string => filled($value) ? CarbonImmutable::parse($value)->format('d/m/Y H:i') : null;
    $total = static fn (array $counts): int => max($counts['expected'] ?? 0, ($counts['results'] ?? 0) + ($counts['missing'] ?? 0));
    $documentTitle = 'Controlo interno de qualidade';
    $documentNumber = 'CQ-'.str_pad((string) $record['id'], 5, '0', STR_PAD_LEFT);
    $documentRevision = (string) count($gate['history']);
    $issueDate = $issuedAt->format('d/m/Y');
    $controlRows = [
        ['N.º', $documentNumber],
        ['Amostra', $record['code']],
        ['Emissão', $issuedAt->format('d/m/Y H:i')],
    ];
    $footerNotice = 'Uso interno · Situação do lote à data de emissão · Não substitui o certificado de análise';
    $verification = route('vap_samples.internal_qc.open', $record['id']);
    $identity = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $laboratory],
        ['label' => 'Departamento', 'value' => $record['department']],
        ['label' => 'Amostra', 'value' => $record['name'], 'wide' => true],
        ['label' => 'Código de entrada', 'value' => $record['code']],
        ['label' => 'Referência', 'value' => $record['lab_code']],
        ['label' => 'Produto', 'value' => $record['product_name']],
        ['label' => 'Matriz', 'value' => $record['matrix']],
        ['label' => 'Lote', 'value' => $record['lot'] ?? 'Não indicado'],
        ['label' => 'Série', 'value' => $record['batch'] ?? null],
        ['label' => 'Fornecedor', 'value' => $record['supplier_name'] ?? null],
        ['label' => 'Recepção', 'value' => $date($record['received_at'])],
    ]);

    $recheck = $record['decision'] === 'review_due';
    $inactive = ! $gate['can_change'];
    $pending = ($gate['pending_reagents'] ?? 0) > 0 || ($gate['pending_traceability'] ?? 0) > 0 || ($gate['pending_deviations'] ?? 0) > 0 || ($gate['pending_environmental'] ?? 0) > 0 || ($gate['pending_proficiency'] ?? 0) > 0 || ($gate['pending_equipment'] ?? 0) > 0;
    $state = match (true) {
        $inactive || $pending => $gate['label'],
        $recheck && $gate['reviewed'] => 'Aguarda nova decisão',
        $recheck => 'Reavaliação pendente',
        default => $decisions[$record['decision']] ?? 'Por decidir',
    };
    $notice = match (true) {
        $inactive => 'Este registo conserva o histórico da amostra e não autoriza a utilização do lote.',
        $pending => $gate['message'],
        $recheck && $gate['reviewed'] => 'Revisão técnica concluída. A utilização do lote exige uma nova decisão de libertação.',
        $recheck => 'Evidência alterada. A libertação anterior não confirma a situação actual do lote. É necessária uma nova decisão.',
        $gate['reviewed'] => 'A decisão mantém-se até novo registo.',
        $gate['evidence_changed'] => 'Reveja as alterações antes de adoptar uma nova decisão.',
        default => null,
    };
    $noticeTitle = $inactive || $pending || $recheck ? $state : ($gate['reviewed'] ? 'Revisão técnica concluída' : 'Evidência alterada');
    $historical = $inactive || $pending || $recheck;
    $decision = ControlledDocument::keyValueGrid([
        ['label' => 'Estado actual', 'value' => $state, 'wide' => true],
        ['label' => 'Alteração detectada', 'value' => $date($gate['recheck_required_at']), 'wide' => true],
        ['label' => 'Decisão anterior', 'value' => $historical ? ($decisions[$current['decision'] ?? ''] ?? null) : null, 'wide' => true],
        ['label' => 'Responsável', 'value' => $current['decided_by_name'] ?? null],
        ['label' => 'Registada em', 'value' => $date($current['decided_at'] ?? null)],
        ['label' => 'Fundamento', 'value' => $current['notes'] ?? null, 'wide' => true],
        ['label' => 'Avaliação actual', 'value' => $gate['label'].'. '.$gate['message'], 'wide' => true],
        ['label' => 'Alterações desde o registo anterior', 'value' => implode("\n", $gate['changes'] ?? []), 'wide' => true],
        ['label' => 'Acondicionamento', 'value' => match ($gate['conditioning_status']) {
            'restricted' => 'Com restrições', 'rejected' => 'Rejeitado', 'accepted' => 'Aceite', default => null,
        }],
        ['label' => 'Reagentes e materiais de referência', 'value' => collect($gate['reagents']['uses'] ?? [])->map(fn (array $row): string => implode(' · ', array_filter([
            CarbonImmutable::parse($row['date'])->format('d/m/Y'), $row['name'], $row['number'].' #'.$row['batch'],
            isset($row['certificate']) ? 'Cert. '.$row['certificate']['number'].' v'.$row['certificate']['version'].($row['certificate']['withdrawn'] ? ' (retirado)' : '') : null,
            str_replace('.', ',', $row['quantity']).' '.$row['unit'], $row['operator'], $row['purpose'],
            $row['expiry'] ? 'Validade no registo '.CarbonImmutable::parse($row['expiry'])->format('d/m/Y') : null,
            $row['reversed'] ? 'Revertido' : ($row['pending'] ? 'Em avaliação' : null),
        ])))->join("\n"), 'wide' => true],
        ['label' => 'Rastreabilidade metrológica', 'value' => collect($gate['traceability'] ?? [])->map(fn (array $row): string => implode(' · ', array_filter([$row['issue'], $row['code'], $row['number'], $row['used_on'] ? CarbonImmutable::parse($row['used_on'])->format('d/m/Y') : null, $row['operator'], $row['purpose'], $row['label']])))->join("\n"), 'wide' => true],
        ['label' => 'Desvios ambientais', 'value' => collect($gate['environmental'] ?? [])->map(fn (array $row): string => implode(' · ', array_filter([$row['reference'], $row['area'], $row['location'], $row['label']])))->join("\n"), 'wide' => true],
        ['label' => 'Ensaios de proficiência', 'value' => collect($gate['proficiency'] ?? [])->map(fn (array $row): string => implode(' · ', array_filter([$row['reference'], $row['name'], $row['label']])))->join("\n"), 'wide' => true],
        ['label' => 'Não conformidades', 'value' => collect($gate['deviations'] ?? [])->map(fn (array $case): string => $case['number'].' · '.($case['verified'] ? 'Eficácia confirmada' : 'Por verificar'))->join("\n"), 'wide' => true],
        ['label' => 'Contra-análises pendentes', 'value' => (string) $totals['counter_analysis_requested']],
    ]);

    $scope = ControlledDocument::keyValueGrid([
        ['label' => 'Análises concluídas', 'value' => $totals['completed'].' / '.$totals['analyses']],
        ['label' => 'Resultados inseridos', 'value' => $totals['inserted'].' / '.$total($totals)],
        ['label' => 'Verificados', 'value' => $totals['verified'].' / '.$total($totals)],
        ['label' => 'Aprovados', 'value' => $totals['approved'].' / '.$total($totals)],
        ...collect($gate['missing'])->groupBy('profile')->map(fn ($items, string $profile): array => [
            'label' => $profile, 'value' => 'Sem registo · '.$items->pluck('parameter')->join(', '), 'wide' => true,
        ])->values()->all(),
        ...$record['analyses']->map(fn (array $analysis): array => [
            'label' => $analysis['profile'] ?: 'Análise '.$analysis['id'],
            'value' => ($analysis['completed'] ? 'Concluída' : 'Por concluir').' · '.$analysis['results_summary']['approved'].' de '.$analysis['results_summary']['total'].' resultados aprovados',
            'wide' => true,
        ])->values()->all(),
    ]);
    $readings = ControlledDocument::keyValueGrid(collect($gate['readings'] ?? [])->map(fn (array $item): array => [
        'label' => $item['parameter'],
        'flag' => ($item['changed'] ?? false) ? 'Resultado alterado' : null,
        'value' => trim($item['value'].' '.$item['unit'])
            .(filled($item['uncertainty']) ? ' · Incerteza '.$item['uncertainty'].(filled($item['factor']) ? ' (k = '.$item['factor'].')' : '') : '')
            .(filled($item['minimum']) ? ' · Mín. '.$item['minimum'] : '')
            .(filled($item['maximum']) ? ' · Máx. '.$item['maximum'] : '')
            .' · '.$item['profile'],
        'wide' => true,
    ])->all());

    $history = ControlledDocument::keyValueGrid(collect($gate['history'])->reverse()->map(fn (array $event): array => [
        'label' => $date($event['decided_at'] ?? null) ?: 'Data não disponível',
        'value' => implode("\n", array_filter([
            ($decisions[$event['decision'] ?? ''] ?? $event['label'] ?? 'Decisão').' · '.($event['decided_by_name'] ?? 'Sem autor indicado'),
            implode(' · ', array_filter([
                isset($event['lot']) ? 'Lote '.$event['lot'] : null,
                isset($event['reference']) ? 'Referência '.$event['reference'] : null,
                isset($event['gate_totals_at_decision']['approved']) ? $event['gate_totals_at_decision']['approved'].' de '.$total($event['gate_totals_at_decision']).' resultados aprovados' : null,
            ])),
            $event['notes'] ?? null,
        ], fn ($line) => filled($line))),
        'wide' => true,
    ])->values()->all());
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if($notice)
        {!! ControlledDocument::notice($noticeTitle.'.', $notice) !!}
    @endif
    {!! ControlledDocument::sections([
        ['Identificação do lote', $identity],
        ['Situação do lote', $decision],
        ['Âmbito analítico', $scope],
        ['Resultados aprovados', $readings],
        ['Histórico de decisões e revisões', $history],
    ]) !!}
    {!! ControlledDocument::endMark('registo') !!}
@endsection
