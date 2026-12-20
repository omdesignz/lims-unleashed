<?php

namespace App\Support;

use App\Models\CalibrationCertificate;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Mpdf\Mpdf;

/**
 * The label left on a calibrated instrument: what it is, when it was calibrated, by whom, and a
 * code that opens the public check of its certificate. The next date only appears when the
 * interval was agreed with the customer (ISO/IEC 17025:2017, 7.8.4.3).
 */
final class CalibrationLabels
{
    /** Width and height in millimetres, the size of the code and of the text in points. */
    public const SIZES = [
        'small' => ['name' => 'Pequena', 'width' => 38.0, 'height' => 19.0, 'code' => 13.0, 'text' => 4.6],
        'medium' => ['name' => 'Média', 'width' => 50.0, 'height' => 25.0, 'code' => 17.0, 'text' => 5.8],
        'large' => ['name' => 'Grande', 'width' => 70.0, 'height' => 36.0, 'code' => 24.0, 'text' => 8.0],
    ];

    /** @param Collection<int, CalibrationCertificate> $certificates */
    public function download(Collection $certificates, string $size, string $paper): Response
    {
        return response($this->render($certificates, $size, $paper), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="etiquetas-de-calibracao.pdf"',
        ]);
    }

    /** @param Collection<int, CalibrationCertificate> $certificates */
    public function render(Collection $certificates, string $size, string $paper): string
    {
        $label = self::SIZES[$size];
        $sheet = $paper === 'a4' ? ['width' => 210.0, 'height' => 297.0, 'margin' => 8.0, 'gap' => 2.0] : ['width' => $label['width'], 'height' => $label['height'], 'margin' => 0.0, 'gap' => 0.0];
        $columns = max(1, (int) floor(($sheet['width'] - 2 * $sheet['margin'] + $sheet['gap']) / ($label['width'] + $sheet['gap'])));
        $rows = max(1, (int) floor(($sheet['height'] - 2 * $sheet['margin'] + $sheet['gap']) / ($label['height'] + $sheet['gap'])));

        $pages = $certificates->values()->map(fn (CalibrationCertificate $certificate): array => self::content($certificate))->chunk($columns * $rows)
            ->map(fn (Collection $page): array => $page->values()->map(fn (array $content, int $index): array => [
                ...$content,
                'left' => $sheet['margin'] + ($index % $columns) * ($label['width'] + $sheet['gap']),
                'top' => $sheet['margin'] + intdiv($index, $columns) * ($label['height'] + $sheet['gap']),
            ])->all())->values()->all();

        $mpdf = new Mpdf([
            'mode' => 'utf-8', 'format' => [$sheet['width'], $sheet['height']],
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0, 'margin_header' => 0, 'margin_footer' => 0,
        ]);
        $mpdf->WriteHTML(view('PDFs.labels.calibration', ['pages' => $pages, 'label' => $label, 'cut' => $paper === 'a4'])->render());

        return $mpdf->Output('', 'S');
    }

    /** @return array<string, mixed> */
    public static function content(CalibrationCertificate $certificate): array
    {
        $data = $certificate->payload;
        $instrument = $data['instrument'];

        return [
            'laboratory' => $data['laboratory']['name'],
            'identification' => $instrument['customer_tag'] ?: ($instrument['serial_number'] ? 'N.º '.$instrument['serial_number'] : $instrument['code']),
            // The customer's own code can be given to another instrument; the serial number cannot.
            'serial' => $instrument['customer_tag'] ? $instrument['serial_number'] : null,
            'certificate' => $certificate->number,
            'calibrated' => CalibrationCertificateDocument::date($data['job']['calibrated_at']),
            'next' => CalibrationCertificateDocument::date($data['next_calibration_at']),
            // An instrument out of tolerance must not look fit for use at a glance.
            'warning' => in_array($data['conformity'], ['fail', 'conditional_fail'], true) ? 'NÃO CONFORME' : null,
            'code' => ControlledDocument::squareCodeUri(route('calibration.verify', $certificate->verification_code)),
        ];
    }
}
