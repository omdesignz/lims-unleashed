@php
    use App\Support\ControlledDocument;
    use Illuminate\Support\Carbon;

    $documentTitle = 'Satisfação dos clientes';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'SAT-'.now()->format('Ymd-His');
    $controlRows = [['N.º', $documentNumber], ['Respostas', (string) $report['total']], ['Emissão', $issueDate]];
    $footerNotice = 'Avaliações do portal · Dados agregados';
    $date = fn (string $value): string => Carbon::parse($value)->format('d/m/Y');
    $number = fn (int|float|null $value): string => $value === null ? '—' : number_format($value, 2, ',', ' ');
    $percent = fn (int|float|null $value): string => $value === null ? '—' : number_format($value, 1, ',', ' ').'%';
    $range = fn (array $row): string => $date($row['from']).' a '.$date($row['to']);
    $types = ['service' => 'Serviço geral', 'sample_entry' => 'Entrada de amostra', 'proposal' => 'Proposta', 'customer_request' => 'Pedido concluído'];
    $table = function (array $headings, iterable $lines): string {
        $html = '<table class="doc-results doc-plain"><thead><tr>';
        foreach ($headings as $heading) {
            $html .= '<th>'.e($heading).'</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($lines as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) {
                $html .= '<td>'.e((string) $cell).'</td>';
            }
            $html .= '</tr>';
        }

        return $html.'</tbody></table>';
    };
    $scores = fn (string $name, array $row): array => [
        $name, $row['total'], $number($row['average']), $row['satisfied'], $percent($row['satisfaction']), $row['low'], $percent($row['low_rate']),
    ];
    $columns = ['Período', 'Respostas', 'Média', 'Satisfeitos', 'Satisfação', 'Baixas', '% baixas'];
    $work = $report['low_follow_up'];
    $summary = $table($columns, [$scores($range($report), $report), $scores($range($report['previous']), $report['previous'])]);
    $summary .= '<p class="doc-text">Convites respondidos até ao fim do período · '.$report['answered'].' de '.$report['issued'].' · '.$percent($report['response_rate']).'</p>';
    $summary .= '<p class="doc-text">Pedidos de resposta · '.$report['requested'].' &nbsp; &nbsp; Avaliações com reclamação · '.$report['complaints'].'</p>';
    if ($report['low']) {
        $summary .= '<p class="doc-text"><strong>Seguimento das pontuações baixas na emissão</strong> · '.$work['pending'].' por acompanhar, '
            .$work['overdue'].' em atraso e '.$work['closed'].($work['closed'] === 1 ? ' encerrada' : ' encerradas').'.</p>';
    }
    $trend = $criteria = $sources = '';
    if ($report['total']) {
        $trend = $table($columns, collect($report['trend'])->map(fn ($row) => $scores($row['bucket'], $row)));
        $criteria = $table(['Critério', 'Serviço', 'Respostas', 'Média', 'Anterior', 'Baixas', '% baixas'],
            $report['criteria']->map(fn ($row) => [
                $row['name'], $types[$row['type']] ?? 'Serviço', $row['total'], $number($row['average']),
                $number($row['previous']), $row['low'], $percent($row['low_rate']),
            ]));
        if ($report['subjects']->count() > 1) {
            $sources = $table(['Serviço', ...array_slice($columns, 1)],
                $report['subjects']->map(fn ($row) => $scores($types[$row['type']] ?? 'Serviço', $row)));
        }
    }
@endphp

@extends('PDFs.partials.controlled-layout')

@push('document-styles')
    .doc-section-title { page-break-after: avoid; }
    .doc-text { margin: 0 0 1.5mm 0; }
    .doc-results { margin-bottom: 2mm; }
@endpush

@section('content')
    <p class="doc-text"><strong>{{ $laboratory }}</strong> · {{ $types[$type] ?? 'Todos os serviços' }} · {{ $range($report) }}</p>
    @if (!$report['total'])
        <p class="doc-text">Sem avaliações de clientes neste período.</p>
    @endif
    {!! ControlledDocument::sections([
        ['Resultados e comparação com o período anterior', $summary],
        ['Evolução das respostas', $trend],
        ['Resultados por critério', $criteria],
        ['Serviços avaliados', $sources],
    ]) !!}
    <p class="doc-notes">Cada resposta do portal conta uma vez, pela data de envio. A satisfação requer média de pelo menos 4 numa escala de 1 a 5 e nenhuma nota de 1 ou 2. Uma única nota de 1 ou 2 classifica a avaliação como baixa. A média anterior compara o mesmo critério no serviço indicado. A taxa de resposta considera os convites emitidos no período, excluindo os revogados. O traço indica ausência de dados.</p>
    {!! ControlledDocument::endMark('documento') !!}
@endsection
