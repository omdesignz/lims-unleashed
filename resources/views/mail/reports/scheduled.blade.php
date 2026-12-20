@php
    use App\Support\Reports\ReportValue;

    // Names come from people: in an e-mail they stay words, never links or table cells.
    $plain = fn (string $text): string => str_replace(['[', ']', '|', '<', '>'], ['(', ')', '/', '', ''], $text);
@endphp
<x-mail::message>
# {{ $report['title'] }}

{{ $plain($laboratory) }}, {{ $report['period']['label'] }}{{ $report['customer'] ? ', '.$plain($report['customer']['name']) : '' }}.

<x-mail::table>
| Indicador | Período | Comparação |
| :-- | --: | :-- |
@foreach ($report['figures'] as $figure)
| {{ $figure['label'] }} | {{ ReportValue::text($figure['value'], $figure['format']) }} | {{ ReportValue::change($figure) ?: '—' }} |
@endforeach
</x-mail::table>

@foreach ($report['findings'] as $finding)
- {{ $plain($finding['text']) }}
@endforeach

<x-mail::button :url="$url">
Abrir o relatório
</x-mail::button>

O relatório completo segue em anexo. Para deixar de o receber, abra Relatórios na aplicação.

{{ app(\App\Support\WhiteLabelMessageDefaults::class)->salutationWithSignature() }}
</x-mail::message>
