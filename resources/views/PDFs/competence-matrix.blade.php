@php
    use App\Support\ControlledDocument;

    $documentTitle = 'Matriz de Competências';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'MC-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Competências', (string) $capabilities->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Autorizações registadas em '.$issueDate;
    $names = $people->pluck('name', 'id');
    $day = fn (?string $date): string => $date ? ' até '.\Illuminate\Support\Carbon::parse($date)->format('d/m/Y') : '';
    $list = fn ($holders, array $states): string => $holders->filter(fn (array $row): bool => in_array($row['monitoring_status'], $states, true))
        ->sortBy(fn (array $row): string => $names[$row['user_id']] ?? '')->map(fn (array $row): string => e(($names[$row['user_id']] ?? '').$day($row['authorized_until'])))->implode('<br>') ?: '—';
    $rows = $capabilities->map(fn (array $capability): string => '<tr><td><strong>'.e($capability['name']).'</strong></td><td>'.e($capability['departments']->implode(', ') ?: '—').'</td><td class="doc-num">'.$capability['able'].'</td><td>'
        .$list($capability['holders'], ['active', 'expiring_soon', 'expiring_critical']).'</td><td>'.$list($capability['holders'], ['expired']).'</td></tr>')->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if ($rows === '')
        <p class="doc-text">Sem competências registadas.</p>
    @else
        <table class="doc-results doc-plain"><thead><tr><th style="width:26%;">Competência</th><th style="width:17%;">Área</th><th class="doc-num" style="width:10%;">Autorizados</th><th>Com autorização válida</th><th style="width:22%;">Autorização caducada</th></tr></thead><tbody>{!! $rows !!}</tbody></table>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
