@php
    use App\Support\CalibrationCertificateDocument as Document;
    use App\Support\CalibrationEngine;
    use App\Support\ControlledDocument;

    $data = $document->payload();
    $number = Document::number(...);
    $date = Document::date(...);
    $instrument = $data['instrument'];
    $job = $data['job'];
    $procedure = $data['procedure'];
    $unit = $instrument['unit'];
    $environment = $job['environment'] ?? [];

    $documentTitle = 'Certificado de Calibração';
    $documentNumber = $certificate->number;
    $documentRevision = (string) $certificate->version;
    $issueDate = $date($data['issued_at']);
    $controlRows = [['N.º', $documentNumber], ['Calibrado em', $date($job['calibrated_at'])], ['Emissão', $issueDate]];
    $footerNotice = 'Só pode ser reproduzido na íntegra, salvo autorização escrita do laboratório.';
    $verification = route('calibration.verify', $certificate->verification_code);

    $between = function (string $quantity, string $symbol) use ($environment, $number): ?string {
        $values = array_values(array_filter([
            CalibrationEngine::number($environment[$quantity.'_start'] ?? null), CalibrationEngine::number($environment[$quantity.'_end'] ?? null),
        ], fn (?float $value): bool => $value !== null));
        if ($values === []) {
            return null;
        }

        return min($values) === max($values) ? $number($values[0], null).' '.$symbol : $number(min($values), null).' a '.$number(max($values), null).' '.$symbol;
    };
    $range = $instrument['range_max'] === null ? null : trim(($instrument['range_min'] === null ? 'Até ' : $number($instrument['range_min'], null).' a ').$number($instrument['range_max'], null).' '.$unit);

    $customer = ControlledDocument::keyValueGrid([
        ['label' => 'Cliente', 'value' => $data['customer']['name'] ?? $data['laboratory']['name'], 'wide' => true],
        ['label' => 'Morada', 'value' => $data['customer']['address'] ?? ($data['customer'] === null ? $data['laboratory']['address'] : null), 'wide' => true],
        ['label' => 'Referência do cliente', 'value' => $job['customer_reference'], 'wide' => true],
    ]);
    $item = ControlledDocument::keyValueGrid([
        ['label' => 'Instrumento', 'value' => $instrument['name'], 'wide' => true],
        ['label' => 'Marca', 'value' => $instrument['manufacturer']],
        ['label' => 'Modelo', 'value' => $instrument['model']],
        ['label' => 'N.º de série', 'value' => $instrument['serial_number'] ?: ControlledDocument::NOT_RECORDED],
        ['label' => 'Código do cliente', 'value' => $instrument['customer_tag']],
        ['label' => 'Identificação do laboratório', 'value' => $instrument['code']],
        ['label' => 'Gama', 'value' => $range],
        ['label' => 'Resolução', 'value' => $instrument['resolution'] === null ? null : $number($instrument['resolution'], null).' '.$unit],
        ['label' => 'Classe', 'value' => $instrument['accuracy_class']],
        ['label' => 'Estado à recepção', 'value' => $job['condition_notes'], 'wide' => true],
    ]);
    $work = ControlledDocument::keyValueGrid([
        ['label' => 'Recebido em', 'value' => $date($job['received_at'])],
        ['label' => 'Calibrado em', 'value' => $date($job['calibrated_at'])],
        ['label' => 'Ordem', 'value' => $job['number']],
        ['label' => 'Local', 'value' => $job['site'] === 'customer' ? $job['site_address'] : 'Instalações do laboratório'],
        ['label' => 'Procedimento', 'value' => $procedure['code'].', revisão '.$procedure['revision'].' · '.$procedure['title'], 'wide' => true],
        ['label' => 'Documento de referência', 'value' => $procedure['method_reference'], 'wide' => true],
        ['label' => 'Temperatura', 'value' => $between('temperature', '°C')],
        ['label' => 'Humidade relativa', 'value' => $between('humidity', '%')],
        ['label' => 'Pressão atmosférica', 'value' => CalibrationEngine::number($environment['pressure'] ?? null) === null ? null : $number(CalibrationEngine::number($environment['pressure']), null).' hPa'],
        ['label' => 'Desvios ao procedimento', 'value' => $job['deviation_notes'], 'wide' => true],
    ]);

    $standards = '<table class="doc-results doc-plain"><thead><tr><th style="width:30%;">Padrão</th><th style="width:17%;">N.º de série</th><th style="width:21%;">Certificado</th><th>Calibrado por</th><th style="width:13%;">Válido até</th></tr></thead><tbody>'
        .collect($data['standards'])->map(fn (array $standard): string => '<tr>'
            .'<td>'.e($standard['code'].' · '.$standard['name']).'</td>'
            .'<td>'.e($standard['serial_number'] ?: ControlledDocument::NOT_RECORDED).'</td>'
            .'<td>'.e($standard['certificate']['number']).'</td>'
            .'<td>'.e($standard['certificate']['issuer'].($standard['certificate']['accreditation'] ? ' ('.$standard['certificate']['accreditation'].')' : '')).'</td>'
            .'<td>'.e($date($standard['certificate']['due_at'])).'</td></tr>')->implode('').'</tbody></table>';

    $nodes = collect($data['standards'])->flatMap(fn (array $ref): array => $ref['chain'] ?? [])->keyBy('id');
    $chain = $nodes->isEmpty() ? '' : '<table class="doc-results doc-plain"><thead><tr><th>Padrão · Certificado</th><th>Método e emissor</th><th>Calibrado em</th><th>k</th><th style="width:29%;">Referência de origem</th></tr></thead><tbody>'
        .$nodes->map(function (array $node) use ($nodes, $date, $number): string {
            $references = collect($node['parent_ids'])->map(fn (int $id): string => $nodes[$id]['code'].' · '.$nodes[$id]['number'])->join(', ');
            return '<tr><td>'.e($node['code'].' · '.$node['number']).'</td>'
                .'<td>'.e(implode(' · ', array_filter([$node['method'], $node['issuer']]))).'</td>'
                .'<td>'.e($date($node['calibrated_at'])).'</td><td>'.e($number($node['coverage_factor'], null)).'</td>'
                .'<td>'.e($references ?: ($node['reference'] ?: 'Registo anterior sem origem documentada')).'</td></tr>';
        })->implode('').'</tbody></table>';

    foreach ($data['standards'] as $standard) {
        if ($baseline = $standard['drift_source'] ?? null) {
            $chain .= '<p class="doc-text">'.e($standard['code'].' · Deriva estimada por comparação com '.$baseline['number'].' ('.$date($baseline['calibrated_at']).', '.$baseline['issuer'].').').'</p>';
        }
    }

    [$first, $second, $errorName] = $document->columns();
    $judged = $data['conformity'] !== null;
    $upDown = ($procedure['directions'] ?? 'up') === 'up_down';
    $results = function (string $run) use ($document, $first, $second, $errorName, $judged, $upDown, $unit): string {
        $rows = $document->rows($run);
        $withTolerance = collect($rows)->contains(fn (array $row): bool => $row['tolerance'] !== null);
        $html = '<table class="doc-results doc-plain"><thead><tr>'.($upDown ? '<th>Sentido</th>' : '')
            .'<th class="doc-num">'.e($first).'<br>'.e($unit).'</th><th class="doc-num">'.e($second).'<br>'.e($unit).'</th><th class="doc-num">'.e($errorName).'<br>'.e($unit).'</th>'
            .'<th class="doc-num">Incerteza U<br>'.e($unit).'</th><th class="doc-num">Factor k</th>'
            .($withTolerance ? '<th class="doc-num">Tolerância<br>'.e($unit).'</th>' : '').($judged ? '<th>Avaliação</th>' : '').'</tr></thead><tbody>';
        foreach ($rows as $row) {
            $bad = in_array($row['conformity'], ['fail', 'conditional_fail'], true);
            $html .= '<tr>'.($upDown ? '<td>'.$row['direction'].'</td>' : '')
                .'<td class="doc-num">'.$row['first'].'</td><td class="doc-num">'.$row['second'].'</td><td class="doc-num doc-result-value">'.$row['error'].'</td>'
                .'<td class="doc-num">'.$row['uncertainty'].($row['cmc'] ? ' *' : '').'</td><td class="doc-num">'.($row['cmc'] ? ControlledDocument::NOT_RECORDED : $row['factor']).'</td>'
                .($withTolerance ? '<td class="doc-num">'.($row['tolerance'] ?? ControlledDocument::NOT_RECORDED).'</td>' : '')
                .($judged ? '<td'.($bad ? ' class="doc-nonconforming"' : '').'>'.e(Document::CONFORMITY[$row['conformity']] ?? ControlledDocument::NOT_RECORDED).'</td>' : '').'</tr>';
        }
        $svg = $document->svg($run);

        return $html.'</tbody></table>'
            .(collect($rows)->contains('cmc', true) ? '<p class="doc-notes">* Incerteza igual à melhor capacidade de medição do laboratório, por ser superior à calculada.</p>' : '')
            .($svg === '' ? '' : '<div class="doc-keep"><div style="text-align:center; margin-top:3mm;"><img src="data:image/svg+xml;base64,'.base64_encode($svg).'" alt="" style="width:170mm; height:56mm;"></div><p class="doc-notes">'.e($errorName).' em cada ponto com a sua incerteza expandida.'.($withTolerance ? ' As linhas tracejadas indicam a tolerância.' : '').'</p></div>');
    };
    $checks = function (string $run) use ($data, $number, $unit): array {
        $found = $data['results'][$run]['checks'] ?? [];
        $rows = [];
        if (isset($found['repeatability'])) {
            $rows[] = ['label' => 'Repetibilidade', 'value' => 's = '.$number($found['repeatability']['deviation'], CalibrationEngine::decimals($found['repeatability']['deviation'])).' '.$unit
                .' em '.$found['repeatability']['count'].' leituras'.($found['repeatability']['load'] === null ? '' : ' com '.$number($found['repeatability']['load'], null).' '.$unit), 'wide' => true];
        }
        if (isset($found['eccentricity'])) {
            $rows[] = ['label' => 'Excentricidade', 'value' => 'Maior diferença para o centro: '.$number($found['eccentricity']['largest'], null).' '.$unit.', com '.$number($found['eccentricity']['load'], null).' '.$unit, 'wide' => true];
        }

        return $rows;
    };
    $final = $job['adjusted'] ? 'as_left' : 'as_found';
    $uncertainty = '<p class="doc-text">'.e('A incerteza expandida U é a incerteza-padrão combinada multiplicada pelo factor de expansão k indicado em cada ponto, o que corresponde a uma probabilidade de expansão de aproximadamente 95 %. Foi avaliada segundo o JCGM 100 (GUM) e o EA-4/02.').'</p>';
    $conformity = $judged
        ? '<p class="doc-text"><strong>'.e('Resultado: '.mb_strtolower(Document::CONFORMITY[$data['conformity']]).'.').'</strong> '.e(Document::RULES[$procedure['decision_rule']] ?? '').'</p>'
        : '';

    $statements = array_values(array_filter([
        'Os resultados referem-se apenas ao instrumento identificado, no estado e nas condições em que foi calibrado.',
        $data['laboratory']['accreditation'],
        ($data['laboratory']['outside_accreditation'] ?? false) ? 'Esta calibração não está abrangida pela acreditação do laboratório.' : null,
        $data['next_calibration_at'] ? 'Próxima calibração a '.$date($data['next_calibration_at']).', segundo o intervalo acordado com o cliente.' : null,
    ]));
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if($certificate->status === 'voided')
        {!! ControlledDocument::notice('Certificado anulado.', 'Anulado a '.$certificate->voided_at?->format('d/m/Y').'. Motivo: '.$certificate->void_reason) !!}
    @elseif($certificate->status === 'replaced')
        {!! ControlledDocument::notice('Certificado substituído.', 'Existe uma versão mais recente deste certificado. Esta cópia serve apenas de registo.') !!}
    @endif
    @if($data['replaces'])
        {!! ControlledDocument::notice('Substitui o certificado '.$data['replaces']['number'].', de '.$date($data['replaces']['issued_at']).'.', 'Motivo: '.$data['replaces']['reason']) !!}
    @endif
    {!! ControlledDocument::sections([
        ['Cliente', $customer],
        ['Instrumento', $item],
        ['Calibração', $work],
        ['Padrões utilizados', $standards],
        ['Cadeia de rastreabilidade', $chain],
        ...($job['adjusted'] ? [
            ['Resultados antes do ajuste', $results('as_found').ControlledDocument::keyValueGrid($checks('as_found'))],
            ['Ajuste', '<p class="doc-text">'.nl2br(e($job['adjustment_notes']), false).'</p>'],
            ['Resultados depois do ajuste', $results('as_left').ControlledDocument::keyValueGrid($checks('as_left'))],
        ] : [['Resultados', $results('as_found').ControlledDocument::keyValueGrid($checks('as_found'))]]),
        ['Incerteza de medição', $uncertainty, true],
        ['Conformidade', $conformity, true],
        ['Observações', filled($job['remarks']) ? '<p class="doc-text">'.nl2br(e($job['remarks']), false).'</p>' : ''],
        ['Validade', ControlledDocument::statements($statements), true],
        ['Autorização', ControlledDocument::authorisation([
            ['name' => $data['measured_by'], 'role' => 'Executou a calibração', 'date' => $date($job['calibrated_at'])],
            ['name' => $data['authorised_by'], 'role' => 'Autorizou a emissão', 'date' => $issueDate],
        ]), true],
    ]) !!}
    {!! ControlledDocument::endMark('certificado') !!}
@endsection
