{{--
    Sheets of labels, drawn with absolute positions in millimetres so Chrome and
    mPDF print the same thing. mPDF only places boxes that sit directly under
    <body>, so the page wrapper belongs to Chrome alone.
--}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        @page { size: {{ $paper['width'] }}mm {{ $paper['height'] }}mm; margin: 0; }
        html, body { margin: 0; padding: 0; background: #ffffff; font-family: "DejaVu Sans", "Noto Sans", Arial, sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .page { position: relative; width: {{ $paper['width'] }}mm; height: {{ $paper['height'] }}mm; overflow: hidden; break-after: page; }
        .page:last-child { break-after: auto; }
        .box { position: absolute; overflow: hidden; }
        .box img { display: block; width: 100%; height: 100%; }
        .text table { width: 100%; height: 100%; border-collapse: collapse; }
        .text td { padding: 0; vertical-align: middle; line-height: 1.18; overflow-wrap: anywhere; }
    </style>
</head>
<body>
@foreach($pages as $labels)
    @if($chrome)<section class="page">@endif
    @foreach($labels as $item)
        @php
            $label = $item['label'];
            $border = (int) $label->border_width * 25.4 / 96;
            $at = fn (array $box): string => sprintf('left: %.2Fmm; top: %.2Fmm; width: %.2Fmm; height: %.2Fmm;', $item['left'] + $box['left'], $item['top'] + $box['top'], $box['width'], $box['height']);
        @endphp
        <div class="box" style="{{ $at(['left' => 0, 'top' => 0, 'width' => $label->width - $border * 2, 'height' => $label->height - $border * 2]) }} background: {{ $label->background_color }}; border: {{ (int) $label->border_width }}px solid {{ $label->border_color }};"></div>
        @foreach($item['images'] as $part => $image)
            <div class="box" style="{{ $at($item['parts'][$part]) }}"><img src="{{ $image }}" alt="" style="width: {{ $item['parts'][$part]['width'] }}mm; height: {{ $item['parts'][$part]['height'] }}mm;{{ $part === 'barcode' ? '' : ' object-fit: contain;' }}"></div>
        @endforeach
        @if($item['unreadable'])
            <div class="box" style="{{ $at($item['parts']['barcode']) }} color: {{ $label->text_color }}; font-size: 8px; text-align: center;">{{ $item['unreadable'] }}</div>
        @endif
        <div class="box text" style="{{ $at($item['text']) }} color: {{ $label->text_color }}; font-size: {{ (int) $label->font_size }}px;"><table style="width: {{ $item['text']['width'] }}mm; height: {{ $item['text']['height'] }}mm;"><tr><td style="width: {{ $item['text']['width'] }}mm; height: {{ $item['text']['height'] }}mm; text-align: {{ $label->text_alignment }}; color: {{ $label->text_color }}; font-size: {{ (int) $label->font_size }}px;">{!! nl2br(e($item['content'])) !!}</td></tr></table></div>
        @if($cutouts)
            @foreach([[0, 0], [$label->width, 0], [0, $label->height], [$label->width, $label->height]] as [$x, $y])
                <div class="box" style="{{ $at(['left' => $x - 1.5, 'top' => $y - 0.1, 'width' => 3, 'height' => 0.2]) }} background: #64748b;"></div>
                <div class="box" style="{{ $at(['left' => $x - 0.1, 'top' => $y - 1.5, 'width' => 0.2, 'height' => 3]) }} background: #64748b;"></div>
            @endforeach
        @endif
    @endforeach
    @if($chrome)</section>@elseif(! $loop->last)<pagebreak />@endif
@endforeach
</body>
</html>
