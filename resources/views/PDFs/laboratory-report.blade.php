@php
    use App\Support\ControlledDocument;
    use App\Support\Reports\ReportChartImage;
    use App\Support\Reports\ReportDocument;
    use App\Support\Reports\ReportValue;

    $documentTitle = $report['title'];
    $issueDate = now()->format('d/m/Y');
    $documentNumber = $number;
    $controlRows = [['Período', $report['period']['label']], ['Anterior', $report['compared']['label']], ['Emissão', $issueDate]];
    $footerNotice = $laboratory.' · '.$report['period']['label'];
    $numeric = fn (string $format): bool => ! in_array($format, ['text', 'date', 'trend'], true);

    $identification = ControlledDocument::keyValueGrid([
        ['label' => 'Laboratório', 'value' => $laboratory], ['label' => 'Cliente', 'value' => $report['customer']['name'] ?? null],
        ['label' => 'Assunto', 'value' => $report['question'], 'wide' => true], ['label' => 'Pedido por', 'value' => $reader],
    ]);
    $figures = '<table class="doc-results doc-plain"><thead><tr><th style="width:34%;">Indicador</th><th class="doc-num" style="width:18%;">Período</th><th style="width:26%;">Comparação</th><th>Nota</th></tr></thead><tbody>'
        .collect($report['figures'])->map(fn (array $one): string => '<tr><td>'.e($one['label']).'</td><td class="doc-num doc-result-value">'.e(ReportValue::text($one['value'], $one['format'])).'</td><td>'.e(ReportValue::change($one) ?: '—').'</td><td>'.e($one['detail'] ?: '—').'</td></tr>')->implode('').'</tbody></table>';
    $findings = $report['findings'] === [] ? '' : '<ul class="doc-statements">'.collect($report['findings'])->map(fn (array $one): string => '<li>'.e($one['text']).'</li>')->implode('').'</ul>';
    $charts = collect($report['charts'])->map(fn (array $chart): array => [$chart['title'], '<div style="text-align:center;"><img src="'.ReportChartImage::uri($chart).'" alt="" style="width:176mm;"></div>', true])->all();
    $table = function (array $table) use ($numeric): string {
        $columns = array_values(array_filter($table['columns'], fn (array $column): bool => $column['format'] !== 'trend'));
        $shown = array_slice($table['rows'], 0, ReportDocument::ROWS);
        $head = collect($columns)->map(fn (array $column): string => '<th'.($numeric($column['format']) ? ' class="doc-num"' : '').'>'.e($column['label']).'</th>')->implode('');
        $body = collect($shown)->map(fn (array $row): string => '<tr>'.collect($columns)->map(fn (array $column): string => '<td'.($numeric($column['format']) ? ' class="doc-num"' : '').'>'.e(ReportValue::text($row[$column['key']] ?? null, $column['format'])).'</td>')->implode('').'</tr>')->implode('');
        $left = $table['total'] - count($shown);
        $notes = array_filter([$table['note'], $left > 0 ? 'Mostra '.count($shown).' de '.$table['total'].' linhas. O ficheiro Excel traz mais.' : null]);

        return '<table class="doc-results doc-plain"><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>'.($notes ? '<p class="doc-notes">'.e(implode(' ', $notes)).'</p>' : '');
    };
    $tables = collect($report['tables'])->filter(fn (array $one): bool => $one['rows'] !== [])->map(fn (array $one): array => [$one['title'], $table($one), count($one['rows']) <= 18])->all();
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    {!! ControlledDocument::sections([['Identificação', $identification, true], ['Resumo', $figures, true], ['O que se destaca', $findings, true], ...$charts, ...$tables]) !!}
    {!! ControlledDocument::endMark('relatório') !!}
@endsection
