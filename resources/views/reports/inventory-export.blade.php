@php
    use App\Support\ControlledDocument;

    $documentTitle = (string) $title;
    $documentNumber = 'INV-'.now()->format('Ymd-Hi');
    $issueDate = (string) $generated_at;
    $controlRows = [
        ['Laboratório', (string) ($lab_name ?: ControlledDocument::NOT_RECORDED)],
        ['Registos', (string) count($rows)],
        ['Emitido por', (string) $generated_by],
        ['Emissão', $issueDate],
    ];
    $displayValue = static function (mixed $value, string $column): string {
        if ($value === null || $value === '') {
            return ControlledDocument::NOT_RECORDED;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }
        if (in_array($column, ['Data', 'Validade', '1.ª validade', 'Próxima calibração'], true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
            return \Illuminate\Support\Carbon::parse($value)->format('d/m/Y');
        }
        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 4, ',', ' '), '0'), ',');
        }

        return (string) $value;
    };
    $footerNotice = 'Quantidades na unidade de medida de cada item.';
@endphp

@extends('PDFs.partials.controlled-layout')

@section('content')
    @if (filled($search ?? null))
        <p>Pesquisa aplicada · {{ $search }}</p>
    @endif
    <table class="doc-results doc-plain" style="margin-top:3mm;">
        <thead>
            <tr>
                @foreach($columns as $column)
                    <th>{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $index => $value)
                        <td>{{ $displayValue($value, $columns[$index]) }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($columns) }}">Sem registos para os filtros seleccionados.</td></tr>
            @endforelse
        </tbody>
    </table>

    {!! ControlledDocument::endMark('relatório') !!}
@endsection
