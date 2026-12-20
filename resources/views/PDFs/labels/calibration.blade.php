{{-- Calibration labels, placed in millimetres. mPDF only places boxes that sit directly under <body>. --}}
@php
    $pad = 1.5;
    $text = $label['text'];
    $at = fn (array $item, float $x, float $y, float $width, float $height): string => sprintf('position:absolute; left:%.2Fmm; top:%.2Fmm; width:%.2Fmm; height:%.2Fmm;', $item['left'] + $x, $item['top'] + $y, $width, $height);
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { margin: 0; font-family: "DejaVu Sans", sans-serif; color: #000000; }
        table { border-collapse: collapse; }
        td { padding: 0; vertical-align: top; line-height: 1.15; }
    </style>
</head>
<body>
@foreach($pages as $items)
    @foreach($items as $item)
        @php
            $head = $text * 0.3528 * 1.7;
            $body = $label['height'] - $head - 2 * $pad - 0.5;
            $width = $label['width'] - $label['code'] - 3 * $pad;
        @endphp
        <div style="{{ $at($item, 0, 0, $label['width'] - ($cut ? 0.2 : 0), $label['height'] - ($cut ? 0.2 : 0)) }} {{ $cut ? 'border:0.1mm solid #9ca3af;' : '' }}"></div>
        <div style="{{ $at($item, $pad, $pad, $label['width'] - 2 * $pad, $head) }} overflow:hidden; border-bottom:0.2mm solid #000000;"><table style="width:{{ $label['width'] - 2 * $pad }}mm;"><tr><td style="font-size:{{ $text * 0.95 }}pt; font-weight:bold;">{{ $item['warning'] ?? 'CALIBRADO' }}</td><td style="font-size:{{ $text * 0.85 }}pt; text-align:right;">{{ mb_strimwidth($item['laboratory'], 0, 26, '…') }}</td></tr></table></div>
        <div style="{{ $at($item, $pad, $pad + $head + 0.8, $width, $body) }} overflow:hidden;">
            <table style="width:{{ $width }}mm; font-size:{{ $text }}pt;">
                <tr><td colspan="2" style="font-weight:bold; font-size:{{ $text * 1.1 }}pt;">{{ mb_strimwidth($item['identification'], 0, 26, '…') }}</td></tr>
                @if($item['serial'])<tr><td>N.º</td><td>{{ mb_strimwidth($item['serial'], 0, 16, '…') }}</td></tr>@endif
                <tr><td style="width:30%;">Cert.</td><td>{{ $item['certificate'] }}</td></tr>
                <tr><td>Data</td><td>{{ $item['calibrated'] }}</td></tr>
                @if($item['next'])<tr><td style="font-weight:bold;">Próx.</td><td style="font-weight:bold;">{{ $item['next'] }}</td></tr>@endif
            </table>
        </div>
        <div style="{{ $at($item, $label['width'] - $label['code'] - $pad, $label['height'] - $label['code'] - $pad, $label['code'], $label['code']) }}"><img src="{{ $item['code'] }}" alt="" style="width:{{ $label['code'] }}mm; height:{{ $label['code'] }}mm;"></div>
    @endforeach
    @if(! $loop->last)<pagebreak />@endif
@endforeach
</body>
</html>
