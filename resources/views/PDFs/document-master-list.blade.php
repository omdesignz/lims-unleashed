@php
    use App\Support\ControlledDocument;

    $documentTitle = 'Lista Mestra de Documentos';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'LM-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Documentos', (string) $lines->flatten(1)->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Revisões em vigor em '.$issueDate;

    $rows = $lines->map(fn ($group, $type): string => '<tr class="doc-results-group"><td colspan="7">'.e((string) $type).'</td></tr>'
        .$group->map(fn (array $line): string => '<tr>'
            .'<td>'.e($line['file']->catalogue_document_number ?: '—').'</td>'
            .'<td><strong>'.e(pathinfo($line['file']->catalogue_name, PATHINFO_FILENAME)).'</strong></td>'
            .'<td>'.e((string) $line['version']->revision_code).'</td>'
            .'<td>'.e($line['version']->effective_at->format('d/m/Y')).'</td>'
            .'<td>'.e($line['version']->approver?->name ?? '—').'</td>'
            .'<td>'.e($line['file']->catalogue_owner ?? '—').'</td>'
            .'<td>'.e(($line['version']->issue['requires_periodic_review'] ?? $line['file']->requires_periodic_review) ? (($line['version']->review_due_at ?? $line['file']->review_due_at)?->format('d/m/Y') ?? '—') : 'Não aplicável').'</td></tr>')->implode(''))->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if ($rows === '')
        <p class="doc-text">Sem documentos em vigor.</p>
    @else
        <table class="doc-results doc-plain"><thead><tr><th style="width:13%;">Número</th><th>Título</th><th style="width:8%;">Revisão</th><th style="width:11%;">Em vigor desde</th><th style="width:15%;">Aprovado por</th><th style="width:15%;">Responsável</th><th style="width:12%;">Próxima revisão</th></tr></thead><tbody>{!! $rows !!}</tbody></table>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
