@php
    use App\Models\EnvironmentalDeviation;
    use App\Support\ControlledDocument;
    use App\Support\EnvironmentalLimits;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $documentNumber = 'AMB-'.$reading['id'];
    $documentTitle = 'Desvio ambiental';
    $documentRevision = (string) count($deviation['events']);
    $issueDate = now()->format('d/m/Y');
    $footerNotice = 'Uso interno · Consulte o registo para confirmar o estado actual.';
    $verification = route('environmental-conditions.deviations.show', $reading['id']);
    $controlRows = [['N.º', $documentNumber], ['Registos', $documentRevision], ['Emissão', $issueDate]];
    $date = fn ($value, bool $time = true): string => $value ? Carbon::parse($value)->timezone(config('app.timezone'))->format($time ? 'd/m/Y H:i' : 'd/m/Y') : '—';
    $line = fn (?string $value, ?string $label = null): string => filled($value)
        ? '<p class="doc-text">'.($label ? '<strong>'.e($label).'</strong> · ' : '').nl2br(e($value), false).'</p>' : '';
    $keep = fn (string $content): string => mb_strlen($content) < 950 && substr_count($content, '<br') < 10
        ? '<div class="doc-keep">'.$content.'</div>' : $content;
    $value = fn ($number): string => $number === null ? '—' : number_format((float) $number, 2, ',', ' ');
    $identity = ControlledDocument::keyValueGrid([
        ['label'=>'Laboratório','value'=>$laboratory],
        ['label'=>'Estado','value'=>EnvironmentalDeviation::STATES[$deviation['state']]],
        ['label'=>'Área','value'=>$reading['area']],
        ['label'=>'Ponto','value'=>$reading['location'] ?: 'Toda a área'],
        ['label'=>'Responsável','value'=>$deviation['owner'] ?: 'Por atribuir'],
        ['label'=>'Prazo','value'=>$date($deviation['due_on'] ?? null, false)],
    ]);
    $measurements = function (array $row) use ($line, $date, $value): string {
        $instrument = $row['equipment_snapshot'] ?? null;
        $reference = '#'.$row['id'].' · '.$date($row['recorded_at']).' · '.($row['recorded_by'] ?: '—');
        $html = $line($reference, $row['plan_id'] ? 'Plano '.$row['plan_id'].' · v'.$row['plan_version'] : 'Leitura pontual');
        $html .= '<table class="doc-results doc-plain"><thead><tr><th>Grandeza</th><th class="doc-num">Mínimo</th><th class="doc-num">Medição</th><th class="doc-num">Máximo</th><th>Avaliação</th></tr></thead><tbody>';
        foreach (EnvironmentalLimits::CHANNELS as $field => [$lower, $upper, $label, $unit]) {
            if (! isset($row[$field]) && ! isset($row[$upper]) && ! isset($row[$lower])) {
                continue;
            }
            $result = match (true) {
                ! isset($row[$field]) || (! isset($row[$lower]) && ! isset($row[$upper])) => 'Por avaliar',
                isset($row[$lower]) && $row[$field] < $row[$lower] => $value($row[$lower] - $row[$field]).' '.$unit.' abaixo',
                isset($row[$upper]) && $row[$field] > $row[$upper] => $value($row[$field] - $row[$upper]).' '.$unit.' acima',
                default => 'Dentro dos limites',
            };
            $html .= '<tr><td>'.e(Str::ucfirst($label).' ('.$unit.')').'</td><td class="doc-num">'.$value($row[$lower]).'</td>'
                .'<td class="doc-num"><strong>'.$value($row[$field]).'</strong></td><td class="doc-num">'.$value($row[$upper]).'</td><td>'.e($result).'</td></tr>';
        }
        $html .= '</tbody></table>';
        if ($instrument) {
            $html .= $line(implode(' · ', array_filter([$instrument['code'] ?? null, $instrument['name'] ?? null,
                isset($instrument['control']['verified_on']) ? 'Verificado em '.$date($instrument['control']['verified_on'], false) : null,
                isset($instrument['next_calibration_date']) ? 'Calibração prevista para '.$date($instrument['next_calibration_date'], false) : null,
            ])), 'Instrumento');
        }

        return '<div class="doc-keep">'.$html.'</div>'.$line($row['notes'], 'Observações');
    };
    $origin = $measurements($reading);
    if ($reading['follow_up_id']) {
        $origin .= $line('AMB-'.$reading['follow_up_id'], 'Desvio de origem');
    }
    $work = '';
    if (isset($deviation['affected_from'])) {
        $work = $line($date($deviation['affected_from']), 'Impacto possível desde').$line($deviation['containment'], 'Medidas imediatas')
            .$line($deviation['impact'], 'Avaliação do impacto');
    }
    $decisions = ['review_due'=>'Reavaliação pendente', 'released'=>'Libertado', 'investigation_required'=>'Em investigação',
        'quarantined'=>'Em quarentena', 'rejected'=>'Rejeitado', 'trend_recorded'=>'Tendência registada'];
    $quality = '';
    foreach ($lots as $lot) {
        $quality .= $keep($line(implode(' · ', array_filter([$lot['name'], filled($lot['lot']) ? 'Lote '.$lot['lot'] : null,
            $decisions[$lot['decision']] ?? 'Por decidir', $lot['archived'] ? 'Arquivado' : null])), $lot['code'])
            .$line($lot['reason'] === ($deviation['impact'] ?? null) ? null : $lot['reason'])
            .$line($lot['exclusion'], 'Impacto excluído em '.$date($lot['excluded_at'])));
    }
    $equipmentChecks = '';
    foreach ($equipment['links'] ?? [] as $link) {
        $item = $link['item'];
        $equipmentChecks .= $keep($line($item['name'].' · '.($link['resolution'] ?? 'Verificação pendente'), $item['code'])
            .$line($link['reason']).$line($link['conclusion'] !== $link['reason'] ? $link['conclusion'] : null, $date($link['resolved_at'])));
    }
    $cause = '';
    if (isset($deviation['cause'])) {
        $cause = $line($deviation['cause'], 'Causa').$line($deviation['correction'], 'Correcção em '.$date($deviation['corrected_at']))
            .$line($deviation['rationale'], $deviation['disposition'] === 'escalate' ? 'Não conformidade' : 'Tratamento local');
    }
    if ($linkedCase) {
        $cause .= $line($linkedCase['title'].' · '.($linkedCase['verified'] ? 'Eficácia confirmada' : 'Eficácia por confirmar'), $linkedCase['number']);
    }
    $confirmed = $deviation['state'] === 'verified';
    $proof = $recovery ? $measurements($recovery) : '';
    if ($confirmed) {
        $proof .= $line($deviation['verification'], 'Recuperação confirmada em '.$date($deviation['verified_at']));
    } elseif (isset($deviation['corrected_at'])) {
        $proof .= $line($recoveryIssue ?? 'Aguarda confirmação do responsável.', 'Por verificar');
    }
    $history = '';
    $status = ['within_limits'=>'Dentro dos limites', 'critical'=>'Fora dos limites', 'pending'=>'Por avaliar'];
    foreach ($deviation['repeat_readings'] as $attempt) {
        if ($attempt['id'] !== ($recovery['id'] ?? null)) {
            $history .= $line($date($attempt['recorded_at']).' · '.$status[$attempt['status']], 'Seguimento #'.$attempt['id']);
        }
    }
    foreach ($deviation['events'] as $entry) {
        $details = $entry['details'];
        $event = $line($date($entry['at']).' · '.$entry['by'], $entry['title']);
        if (isset($details['recovery_id'])) {
            $event .= $line('#'.$details['recovery_id'], 'Leitura de confirmação');
        }
        if (isset($details['owner'])) {
            $event .= $line($details['owner'].' · Até '.$date($details['due_on'], false), 'Responsável');
        }
        if (($details['reason'] ?? null) !== ($deviation['verification'] ?? null)) {
            $event .= $line($details['reason'] ?? null);
        }
        if (isset($details['cause']) && ($details['correction'] !== ($deviation['correction'] ?? null) || $details['cause'] !== ($deviation['cause'] ?? null))) {
            $event .= $line($details['cause'], 'Causa').$line($details['correction'], 'Correcção').$line($details['rationale'], 'Fundamento');
        }
        $history .= $keep($event.$line(collect($entry['files'])->pluck('name')->implode(', '), 'Anexos'));
    }
    $history .= $line($issued_by.' · '.$date(now()).' · Inclui apenas os registos acessíveis a quem emitiu a ficha.', 'Emissão');
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.4mm 0; }
@endpush

@section('content')
    {!! ControlledDocument::sections([
        ['Identificação', $identity],
        ['Leitura de origem', $origin],
        ['Contenção e impacto', $work],
        ['Lotes de controlo de qualidade', $quality],
        ['Verificações de equipamento', $equipmentChecks],
        ['Investigação e decisão', $cause],
        ['Verificação da recuperação', $proof],
        ['Histórico e evidências', $history],
    ]) !!}
    {!! ControlledDocument::endMark('documento') !!}
@endsection
