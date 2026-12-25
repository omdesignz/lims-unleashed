@php
    use App\Models\CalibrationStandard;
    use App\Models\CalibrationStandardCertificate;
    use App\Models\CalibrationTraceIssue;
    use App\Support\CalibrationCertificateDocument;
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentNumber = 'PAD-'.$certificate['id'];
    $documentRevision = (string) (count($certificate['events'] ?? []) + collect($certificate['issues'])->sum(fn ($issue) => count($issue['events'])));
    $documentTitle = 'Rastreabilidade metrológica';
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Uso interno · Confirme o estado actual antes de usar este padrão.';
    $verification = route('calibration.standards.show', ['standard' => $standard['id'], 'certificate' => $certificate['id']]);
    $controlRows = [['Ficha', $documentNumber], ['Padrão', $standard['code']], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = false): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $number = fn ($value): string => $value != 0 && abs($value) < 1e-10
        ? str_replace('.', ',', sprintf('%.6g', $value)) : CalibrationCertificateDocument::number($value, null);
    $join = fn (array $values): string => implode(' · ', array_filter($values, fn ($item) => filled($item)));
    $current = ($standard['certificate']['id'] ?? null) === $certificate['id'];
    $state = match (true) {
        $certificate['decision'] === 'withdrawn' => 'Certificado retirado',
        $certificate['blocked'] => 'Cadeia suspensa. Consultar a investigação.',
        ! $current => 'Versão histórica. Consulte o certificado actual.',
        default => $standard['problem'] ?? 'Disponível na data de emissão desta ficha',
    };
    $identity = ControlledDocument::keyValueGrid([
        ['label'=>'Laboratório','value'=>$laboratory],
        ['label'=>'Padrão','value'=>$standard['code'].' · '.$standard['name']],
        ['label'=>'N.º de série','value'=>$standard['serial_number'] ?: '—'],
        ['label'=>'Tipo','value'=>CalibrationStandard::KINDS[$standard['kind']]],
        ['label'=>'Certificado','value'=>$certificate['number']],
        ['label'=>'Decisão','value'=>CalibrationStandardCertificate::DECISIONS[$certificate['decision']]],
        ['label'=>'Calibrado em','value'=>$date($certificate['calibrated_at'])],
        ['label'=>'Válido até','value'=>$date($certificate['due_at'])],
    ]).$line($state, 'Utilização').$line($standard['item'], 'Equipamento');
    $nodes = collect($certificate['chain'])->keyBy('id');
    $chain = '';
    foreach ($nodes as $node) {
        $parents = collect($node['parent_ids'])->map(fn ($id) => $nodes[$id]['code'].' · '.$nodes[$id]['number'])->join(', ');
        $title = $node['code'].' · '.$node['number'];
        $origin = $parents ?: ($node['reference'] ?: 'Registo anterior sem origem documentada');
        $chain .= '<div class="doc-keep">'
            .$line($join([$node['issuer'], $node['accreditation'], in_array($node['id'], $certificate['blocked_nodes'], true) ? 'Suspenso ou retirado' : null]), $title)
            .$line($join([CalibrationStandardCertificate::ORIGINS[$node['origin']] ?? 'Registo anterior',
                $date($node['calibrated_at']).' a '.$date($node['due_at']), 'k = '.$number($node['coverage_factor']), $node['method']]))
            .$line($origin, $parents ? 'Comparado com' : 'Referência').'</div>';
    }
    $points = '<table class="doc-results doc-plain"><thead><tr><th>Nominal · '.e($standard['unit']).'</th>'
        .'<th class="doc-num">Valor certificado</th><th class="doc-num">Correcção</th><th class="doc-num">Incerteza U</th><th class="doc-num">Deriva</th></tr></thead><tbody>';
    foreach ($certificate['values'] as $point) {
        $delta = (float) sprintf('%.8g', $point['value'] - $point['nominal']);
        $points .= '<tr><td>'.e($number($point['nominal']).($point['mark'] ?? '')).'</td><td class="doc-num">'.e($number($point['value'])).'</td>'
            .'<td class="doc-num">'.e(($delta > 0 ? '+' : '').$number($delta)).'</td><td class="doc-num">'.e($number($point['uncertainty'])).'</td>'
            .'<td class="doc-num">'.($point['derived'] || $certificate['drift'] !== null ? e($number($point['drift'])) : '—').'</td></tr>';
    }
    $points .= '</tbody></table>'.$line($join(['Factor de expansão k = '.$number($certificate['coverage_factor']),
        $certificate['drift_source'] ? 'Deriva estimada com '.$certificate['drift_source']['number'] : null]));
    $history = $line($certificate['evidence_reference'], 'Cópia controlada').$line($certificate['notes'], 'Observações');
    foreach ($certificate['events'] ?? [] as $event) {
        $history .= $line($join([$date($event['at'], true), $event['by']]), $event['title'])
            .$line($event['note']).$line(collect($event['files'])->pluck('name')->join(', '), 'Anexos');
    }
    $uses = '';
    foreach ($usage['children'] as $child) {
        $uses .= $line($join([$child['code'], $child['number'], CalibrationStandardCertificate::DECISIONS[$child['decision']],
            $child['blocked'] && $child['decision'] !== 'withdrawn' ? 'Cadeia suspensa' : null,
        ]), 'Padrão dependente');
    }
    $states = ['issued'=>'Emitido', 'voided'=>'Anulado', 'replaced'=>'Substituído'];
    foreach ($jobs as $job) {
        $versions = collect($usage['issued'])->where('job_id', $job['id'])->unique('id')
            ->map(fn ($row) => $join([data_get($row, 'number'), $states[data_get($row, 'status')] ?? null, data_get($row, 'purpose')]))->join(', ');
        $uses .= $line($join([$job['instrument'], $versions, ($job['certificate']['held'] ?? false) ? 'Rastreabilidade suspensa' : null]), $job['number']);
    }
    foreach (['equipment'=>'Equipamento', 'materials'=>'Material de referência', 'reagents'=>'Preparação de reagente', 'lots'=>'Lote de CQ'] as $group => $title) {
        foreach ($usage[$group] ?? [] as $entry) {
            $uses .= $line($join([$entry['code'], $entry['name'], $date($entry['used_on']), $entry['purpose'] ?? $entry['number'] ?? null]), $title);
        }
    }
    $work = '';
    foreach ($certificate['issues'] as $issue) {
        $work .= $line($join([$issue['state_label'], $issue['owner'], $issue['due_on'] ? 'Prazo '.$date($issue['due_on']) : null]), $issue['reference']);
        $counts = [];
        foreach (['jobs'=>'Ordens', 'issued'=>'Certificados emitidos', 'equipment'=>'Equipamentos', 'results'=>'Resultados', 'materials'=>'Materiais de referência', 'reagents'=>'Preparações', 'lots'=>'Lotes de CQ'] as $key => $label) {
            if (isset($issue['counts'][$key])) {
                $counts[] = $label.' '.$issue['counts'][$key];
            }
        }
        $work .= $line($join($counts), 'Impacto na abertura');
        foreach (array_merge($issue['equipment'], $issue['materials'] ?? [], $issue['reagents'] ?? [], $issue['lots']) as $row) {
            $work .= $line($join([$row['code'], $row['name'], $row['status'] ?? null]));
        }
        if ($issue['case']) {
            $work .= $line($issue['case']['number'].' · '.($issue['case']['verified'] ? 'Eficácia verificada' : 'Em acompanhamento'), 'Não conformidade');
        }
        foreach ($issue['events'] as $event) {
            $work .= $line($join([$date($event['at'], true), $event['by'], $event['operation'] === 'assess' ? CalibrationTraceIssue::DISPOSITIONS[$event['disposition']] : null]), $event['title'])
                .$line($event['note']);
        }
    }
    $note = $line($issued_by.' · '.$date(now(), true).' · Inclui apenas os registos acessíveis a quem emitiu a ficha.', 'Emissão');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
    .doc-keep { margin-bottom: 2mm; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identity],
        ['Cadeia de calibração', $chain],
        ['Valores certificados', $points],
        ['Revisão e documentos', $history],
        ['Utilizações deste certificado', $uses ?: $line('Sem utilizações registadas visíveis.')],
        ['Investigações e seguimento', $work],
    ]) !!}
    {!! $note !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
