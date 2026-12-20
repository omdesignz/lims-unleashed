@php
    use App\Support\ControlledDocument;

    $documentTitle = 'Matriz de Responsabilidades';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'MR-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Actividades', (string) $entries->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Responsabilidades em vigor em '.$issueDate;

    $people = fn (?array $ids, ?string $roles): string => e(implode(', ', array_filter([...array_map(fn (int $id): ?string => $names[$id] ?? null, $ids ?? []), $roles]))) ?: '—';
    $person = fn (?int $id): string => $id !== null && isset($names[$id]) ? e($names[$id]) : '—';

    $rows = $entries->groupBy('process_area')->sortKeys()->map(fn ($group, $area): string => '<tr class="doc-results-group"><td colspan="8">'.e((string) $area).'</td></tr>'
        .$group->sort(fn ($a, $b): int => version_compare($a->clause ?? '99', $b->clause ?? '99') ?: strcoll($a->activity, $b->activity))->map(fn ($entry): string => '<tr>'
            .'<td>'.e($entry->clause ?: '—').'</td>'
            .'<td><strong>'.e($entry->activity).'</strong></td>'
            .'<td>'.$person($entry->responsible_user_id).'</td>'
            .'<td>'.$person($entry->accountable_user_id).'</td>'
            .'<td>'.$person($entry->deputy_user_id).'</td>'
            .'<td>'.$people($entry->consulted_user_ids, $entry->consulted_roles).'</td>'
            .'<td>'.$people($entry->informed_user_ids, $entry->informed_roles).'</td>'
            .'<td>'.nl2br(e((string) ($entry->evidence_requirement ?: '—')), false).'</td></tr>')->implode(''))->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if ($rows === '')
        <p class="doc-text">Sem responsabilidades em vigor.</p>
    @else
        <table class="doc-results doc-plain"><thead><tr><th style="width:6%;">Cláusula</th><th style="width:23%;">Actividade</th><th style="width:12%;">Responsável</th><th style="width:12%;">Aprovador</th><th style="width:12%;">Substituto</th><th style="width:11%;">Consultados</th><th style="width:11%;">Informados</th><th>Evidência</th></tr></thead><tbody>{!! $rows !!}</tbody></table>
        <p class="doc-notes">Responsável: executa a actividade. Aprovador: responde pelo resultado. Substituto: assume na ausência do responsável.</p>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
