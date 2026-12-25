<!DOCTYPE html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: dejavusans, sans-serif; font-size: 7.2pt; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: middle; padding: 0.3mm; line-height: 1.21; }
        .title { font-size: 9pt; font-weight: bold; border-bottom: 0.25mm solid #000; padding-bottom: 0.7mm; }
        .qr { width: 22mm; text-align: center; font-size: 6.5pt; }
        .lot { font-size: 8.3pt; font-weight: bold; }
        .date { font-size: 8.5pt; font-weight: bold; }
        .state { border: 0.25mm solid #000; font-size: 7.4pt; text-align: center; font-weight: bold; padding: 0.5mm; }
        .blocked { background: #000; color: #fff; }
    </style>
</head>
<body>
@foreach($batches as $batch)
    @php
        $meta = $batch->label_source;
        $number = Str::squish($batch->batch_number);
        $reference = Str::squish($meta['reference'] ?? '');
        if ($meta['material'] && mb_strlen($reference) > 24) {
            $reference = mb_substr($reference, 0, 10).'…'.mb_substr($reference, -12);
        }
        $storage = Str::squish($meta['storage'] ?? '');
        $expiry = $batch->effective_expiry ? implode('/', array_reverse(explode('-', $batch->effective_expiry))) : 'Sem data';
    @endphp
    <table>
        <tr><td class="title" colspan="2">{{ Str::limit(Str::squish($batch->inventory->item->name), 34, '…') }}</td></tr>
        <tr>
            <td>
                <span class="lot">{{ mb_strlen($number) > 24 ? mb_substr($number, 0, 15).'…'.mb_substr($number, -8) : $number }}</span><br>
                {{ $meta['material'] ? ($meta['kind'] === 'certified' ? 'MRC · Recepção' : 'MR · Recepção') : ($meta['prepared'] ? 'Preparação' : 'Recepção') }} {{ $meta['date'] ?? '—' }}<br>
                @if($meta['operator']){{ Str::limit(Str::squish($meta['operator']), 30, '…') }}<br>@endif
                @if($reference !== ''){{ $meta['material'] ? 'Cert.' : 'Ref.' }} {{ $meta['material'] ? $reference : Str::limit($reference, 24, '…') }}<br>@endif
                @if($meta['review'])
                    <b>{{ $meta['review'] }}</b><br>
                @elseif($storage !== '')
                    <span style="font-size: 6.7pt">{{ mb_strwidth($storage) <= 35 ? $storage : 'Conservação · ver ficha QR' }}</span><br>
                @endif
                Abertura {{ $batch->opened_on?->format('d/m/Y') ?? '____ / ____ / ____' }}<br>
                <span class="date">Validade {{ $expiry }}</span>
            </td>
            <td class="qr"><img src="{{ $batch->qr_code }}" style="width: 20mm; height: 20mm" alt="QR"><br>Lote #{{ $batch->id }}</td>
        </tr>
        <tr><td class="state {{ $batch->blocked ? 'blocked' : '' }}" colspan="2">{{ $batch->blocked ? 'NÃO UTILIZAR' : 'Confirmar estado antes de usar' }}</td></tr>
    </table>
    @if(!$loop->last)<pagebreak />@endif
@endforeach
</body>
</html>
