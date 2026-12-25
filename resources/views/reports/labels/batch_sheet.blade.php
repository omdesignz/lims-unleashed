<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 6.5pt; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 0; vertical-align: middle; line-height: 1.22; }
        .title { font-size: 7.6pt; font-weight: bold; border-bottom: 0.22mm solid #000; padding-bottom: 0.5mm; }
        .qr { width: 16mm; text-align: right; }
        .number { font-size: 7.6pt; font-weight: bold; }
        .state { font-size: 6pt; font-weight: bold; }
    </style>
</head>
<body>
@foreach($batches as $batch)
    @php
        $name = Str::squish($batch->inventory->item->name);
        $number = Str::squish($batch->batch_number);
        $expiry = $batch->effective_expiry ? implode('/', array_reverse(explode('-', $batch->effective_expiry))) : 'Sem data';
    @endphp
    <table>
        <tr><td class="title" colspan="2">{{ Str::limit($name, 24, '…') }}</td></tr>
        <tr>
            <td>
                <span class="number">{{ mb_strlen($number) > 16 ? mb_substr($number, 0, 9).'…'.mb_substr($number, -6) : $number }}</span><br>
                Lote #{{ $batch->id }}<br>
                Val. {{ $expiry }}<br>
                <span class="state">{{ $batch->blocked ? 'NÃO UTILIZAR' : 'Verificar antes de usar' }}</span>
            </td>
            <td class="qr"><img src="{{ $batch->qr_code }}" style="width: 16mm; height: 16mm" alt="QR"></td>
        </tr>
    </table>
    @if(!$loop->last)<pagebreak />@endif
@endforeach
</body>
</html>
