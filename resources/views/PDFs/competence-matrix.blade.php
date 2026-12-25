@php
    use App\Support\ControlledDocument;

    $documentTitle = 'Matriz de Competências';
    $issueDate = now()->format('d/m/Y');
    $documentNumber = 'MC-'.now()->format('Ymd');
    $controlRows = [['N.º', $documentNumber], ['Competências', (string) $capabilities->count()], ['Emissão', $issueDate]];
    $footerNotice = 'Autorizações registadas em '.$issueDate;
    $names = $people->pluck('name', 'id');
    $day = fn (?string $date, string $prefix = ' até '): string => $date ? $prefix.\Illuminate\Support\Carbon::parse($date)->format('d/m/Y') : '';
    $validity = fn (array $row): string => match ($row['monitoring_status']) {
        'scheduled' => $day($row['authorized_from'], ' a partir de '),
        'suspended' => ' · Suspensa',
        'expired' => ' · Caducou'.$day($row['authorized_until'], ' a '),
        'training' => ' · Formação'.$day($row['due_on']),
        default => $day($row['authorized_until']),
    };
    $list = fn ($holders, array $states): string => $holders->filter(fn (array $row): bool => in_array($row['monitoring_status'], $states, true))
        ->sortBy(fn (array $row): string => $names[$row['user_id']] ?? '')->map(fn (array $row): string => e(($names[$row['user_id']] ?? '').$validity($row)))->implode('<br>') ?: '—';
    $rows = $capabilities->map(fn (array $capability): string => '<tr><td><strong>'.e($capability['name']).'</strong></td><td>'.e($capability['departments']->implode(', ') ?: 'Todo o laboratório').'</td><td class="doc-num">'.$capability['able'].'</td><td>'
        .$list($capability['holders'], ['active', 'expiring_soon', 'expiring_critical']).'</td><td>'.$list($capability['holders'], ['scheduled', 'training']).'</td><td>'.$list($capability['holders'], ['expired', 'suspended']).'</td></tr>')->implode('');
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if ($rows === '')
        <p class="doc-text">Sem competências registadas.</p>
    @else
        <table class="doc-results doc-plain"><thead><tr><th style="width:20%;">Competência</th><th style="width:13%;">Área</th><th class="doc-num" style="width:10%;">Autorizados</th><th>Com autorização válida</th><th style="width:18%;">Formação ou início previsto</th><th style="width:18%;">Caducada ou suspensa</th></tr></thead><tbody>{!! $rows !!}</tbody></table>
    @endif
    {!! ControlledDocument::endMark('documento') !!}
@endsection
