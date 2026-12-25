<?php

namespace App\Support;

use Endroid\QrCode\Bacon\MatrixFactory;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Mpdf\Mpdf;

final class PortalSampleLabelPdf
{
    public const PER_SHEET = 24;

    /** Label dimensions in millimetres. */
    public const FORMATS = [
        'A4' => ['name' => 'Folha A4', 'width' => 62, 'height' => 32],
        '60x40' => ['name' => 'Rolo', 'width' => 60, 'height' => 40],
        '50x30' => ['name' => 'Rolo', 'width' => 50, 'height' => 30],
    ];

    /**
     * @param  array{reference:string,lab:string,total:int,rows:list<array{position:int,name:string,lot:?string,quantity:?string,code:string}>}  $sheet
     */
    public function render(array $sheet, string $format, int $start): string
    {
        ['width' => $width, 'height' => $height] = self::FORMATS[$format];
        $sizes = array_fill(0, count($sheet['rows']), [$width, $height]);
        $paper = LabelSheet::paper($sizes, $format === 'A4'
            ? ['page_size' => 'A4', 'margin' => 9, 'spacing' => 3, 'columns' => 3, 'rows' => 8, 'start_at' => $start]
            : ['page_size' => 'Label']);
        $pdf = new Mpdf([
            'mode' => 'utf-8', 'format' => [$paper['width'], $paper['height']],
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0,
            'margin_header' => 0, 'margin_footer' => 0,
        ]);
        $pdf->SetTitle('Etiquetas de amostras');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetLineWidth(0.15);
        $pdf->SetDrawColor(132, 140, 152);
        $pdf->SetFillColor(0, 0, 0);
        $page = -1;
        foreach (LabelSheet::place($sizes, $paper) as $index => $position) {
            if ($page !== $position['page']) {
                $pdf->AddPage();
                $page = $position['page'];
            }
            $left = $position['left'];
            $top = $position['top'];
            if ($format === 'A4') {
                $pdf->Rect($left, $top, $width, $height);
            }
            $row = $sheet['rows'][$index];
            $size = min(27, $height - 11);
            $textX = $left + $size + 1.5;
            $textWidth = $width - $size - 3.5;
            $this->drawCode($pdf, $row['code'], $left + 1, $top + ($height - $size) / 2, $size);
            $this->line($pdf, $sheet['reference'], $left + 2, $top + 3.8, $width - 25, 7.5, bold: true);
            $this->line($pdf, $row['position'].' / '.$sheet['total'], $left + $width - 23, $top + 3.8, 21, 8, bold: true, right: true);
            $pdf->Line($left + 2, $top + 5, $left + $width - 2, $top + 5);

            $middle = $top + $height / 2;
            [$name, $continuation] = $this->wrapName($pdf, $row['name'], $textWidth);
            if ($continuation !== '') {
                $this->line($pdf, $name, $textX, $middle - 6.5, $textWidth, 8.5, bold: true);
                $this->line($pdf, $continuation, $textX, $middle - 3, $textWidth, 8.5, bold: true, keepSuffix: true);
                $middle += 1.5;
            } else {
                $this->line($pdf, $name, $textX, $middle - 5, $textWidth, 9.5, bold: true);
            }
            $this->line($pdf, 'Lote '.(filled($row['lot']) ? $row['lot'] : '—'), $textX, $middle - 0.7, $textWidth, 8, bold: true, keepSuffix: true);
            $this->line($pdf, $row['quantity'] ?? '', $textX, $middle + 3.2, $textWidth, 8);
            $this->line($pdf, $sheet['lab'], $textX, $middle + 7.1, $textWidth, 7);
            $pdf->Line($left + 2, $top + $height - 4.8, $left + $width - 2, $top + $height - 4.8);
            $this->line($pdf, $row['code'], $left + 2, $top + $height - 1.6, $width - 4, 7.4, code: true);
        }

        return $pdf->Output('', 'S');
    }

    /** Draw vector modules with a four-module clear border at every print size. */
    private function drawCode(Mpdf $pdf, string $content, float $x, float $y, float $size): void
    {
        $matrix = (new MatrixFactory)->create(new QrCode(data: $content, errorCorrectionLevel: ErrorCorrectionLevel::Medium));
        $count = $matrix->getBlockCount();
        $unit = $size / ($count + 8);
        for ($row = 0; $row < $count; $row++) {
            for ($column = 0; $column < $count; $column++) {
                if (! $matrix->getBlockValue($row, $column)) {
                    continue;
                }
                $first = $column;
                while ($column + 1 < $count && $matrix->getBlockValue($row, $column + 1)) {
                    $column++;
                }
                $pdf->Rect($x + ($first + 4) * $unit, $y + ($row + 4) * $unit, ($column - $first + 1) * $unit, $unit, 'F');
            }
        }
    }

    /** @return array{string,string} */
    private function wrapName(Mpdf $pdf, string $text, float $width): array
    {
        $text = str($text)->squish()->toString();
        $pdf->SetFont('dejavusans', 'B', 7.5);
        if ($pdf->GetStringWidth($text) <= $width) {
            return [$text, ''];
        }

        $pdf->SetFont('dejavusans', 'B', 8.5);
        $first = mb_substr($text, 0, 40);
        while (mb_strlen($first) > 1 && $pdf->GetStringWidth($first) > $width) {
            $first = mb_substr($first, 0, -1);
        }
        $break = mb_substr($text, mb_strlen($first), 1) === ' ' ? mb_strlen($first) : (mb_strrpos($first, ' ') ?: mb_strlen($first));

        return [mb_substr($text, 0, $break), ltrim(mb_substr($text, $break))];
    }

    private function line(Mpdf $pdf, string $text, float $x, float $baseline, float $width, float $size, bool $bold = false, bool $right = false, bool $code = false, bool $keepSuffix = false): void
    {
        $text = str($text)->squish()->toString();
        $font = $code ? 'dejavusansmono' : 'dejavusans';
        $pdf->SetFont($font, $bold ? 'B' : '', $size);
        $length = $pdf->GetStringWidth($text);
        if ($length > $width) {
            $pdf->SetFont($font, $bold ? 'B' : '', max($code ? 0 : 6.5, $size * $width / $length));
            if (! $code && $pdf->GetStringWidth($text) > $width) {
                $suffix = $keepSuffix ? mb_substr($text, -6) : '';
                $text = mb_substr($text, 0, min(45, mb_strlen($text) - mb_strlen($suffix)));
                while (mb_strlen($text) > 1 && $pdf->GetStringWidth($text.'…'.$suffix) > $width) {
                    $text = mb_substr($text, 0, -1);
                }
                $text .= '…'.$suffix;
            }
        }
        $pdf->WriteText($right ? $x + $width - $pdf->GetStringWidth($text) : $x, $baseline, $text);
    }
}
