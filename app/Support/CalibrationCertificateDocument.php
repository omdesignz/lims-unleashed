<?php

namespace App\Support;

use App\Models\CalibrationCertificate;
use App\Settings\GeneralSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use PDF;

/**
 * The calibration certificate (ISO/IEC 17025:2017, 7.8.2 and 7.8.4), drawn only from what was
 * frozen when it was issued.
 */
final class CalibrationCertificateDocument
{
    public const CONFORMITY = [
        'pass' => 'Conforme', 'conditional_pass' => 'Conforme, sob condição', 'conditional_fail' => 'Não conforme, sob condição', 'fail' => 'Não conforme',
    ];

    public const RULES = [
        'simple' => 'Aceitação simples: o ponto é conforme quando o erro não ultrapassa a tolerância. A incerteza não é descontada, pelo que um erro junto ao limite pode ter até 50 % de probabilidade de estar fora dela.',
        'guard' => 'Aceitação com banda de guarda igual à incerteza expandida: o ponto é conforme quando o erro somado à incerteza não ultrapassa a tolerância. Nos pontos conformes, a probabilidade de o erro estar fora da tolerância não passa de cerca de 2,5 %.',
        'guard_conditional' => 'Decisão não binária com banda de guarda igual à incerteza expandida: conforme ou não conforme quando o intervalo do erro mais a incerteza fica todo de um lado da tolerância; sob condição quando a tolerância cai dentro desse intervalo.',
    ];

    public function __construct(private readonly CalibrationCertificate $certificate) {}

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->certificate->payload;
    }

    /** What the two measured columns are called, which depends on how the instrument was calibrated. @return array{0: string, 1: string, 2: string} */
    public function columns(): array
    {
        return match ($this->payload()['procedure']['model']) {
            CalibrationEngine::MEASURE, CalibrationEngine::SUBSTITUTION => ['Valor nominal', 'Valor medido', 'Desvio'],
            default => ['Valor de referência', 'Indicação', 'Erro'],
        };
    }

    /** @return list<array<string, mixed>> the rows of a results table, already written as text */
    public function rows(string $run): array
    {
        $measured = in_array($this->payload()['procedure']['model'], [CalibrationEngine::MEASURE, CalibrationEngine::SUBSTITUTION], true);

        return array_map(function (array $point) use ($measured): array {
            $decimals = $point['decimals'] ?? 3;

            return [
                'direction' => $point['direction'] === 'down' ? 'Descida' : 'Subida',
                'first' => self::number($measured ? $point['nominal'] : $point['reference'], $measured ? null : $decimals),
                'second' => self::number($measured ? $point['reference'] : $point['mean'], $decimals),
                'error' => self::number($point['reported_error'] ?? null, $decimals),
                'uncertainty' => self::number($point['uncertainty'], $decimals),
                'factor' => self::number($point['coverage_factor'], 2),
                'tolerance' => $point['tolerance'] === null ? null : '± '.self::number($point['tolerance'], null),
                'conformity' => $point['conformity'],
                'cmc' => (bool) $point['cmc_applied'],
            ];
        }, $this->payload()['results'][$run]['points'] ?? []);
    }

    /** Errors with their uncertainty against the tolerance. */
    public function svg(string $run, int $width = 760, int $height = 250): string
    {
        $points = array_values(array_filter($this->payload()['results'][$run]['points'] ?? [], fn (array $point): bool => ($point['reported_error'] ?? null) !== null));
        if (count($points) < 2) {
            return '';
        }
        [$left, $right, $top, $bottom] = [64, 16, 12, 30];
        [$plotWidth, $plotHeight] = [$width - $left - $right, $height - $top - $bottom];
        $extent = 0.0;
        foreach ($points as $point) {
            $extent = max($extent, abs($point['reported_error']) + $point['uncertainty'], $point['tolerance'] ?? 0.0);
        }
        // Two or three round steps to each side of zero, with room above the longest bar.
        $half = ($extent ?: 1.0) / 2;
        $power = 10 ** floor(log10($half));
        $step = current(array_filter([1, 2, 2.5, 5, 10], fn (float $factor): bool => $factor * $power >= $half * 0.999)) * $power;
        $sides = (int) ceil(($extent ?: 1.0) * 1.02 / $step);
        $extent = $sides * $step;
        $decimals = strlen(rtrim(explode('.', number_format($step, 10, '.', ''))[1], '0'));
        $y = fn (float $value): float => round($top + $plotHeight / 2 - $value / $extent * $plotHeight / 2, 2);
        $x = fn (int $index): float => round($left + ($index + 0.5) * $plotWidth / count($points), 2);

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 '.$width.' '.$height.'" font-family="DejaVu Sans, Arial, sans-serif">'
            .'<rect x="0" y="0" width="'.$width.'" height="'.$height.'" fill="#ffffff"/>';
        foreach (range(-$sides, $sides) as $tick) {
            $value = $tick * $step;
            $svg .= '<line x1="'.$left.'" y1="'.$y($value).'" x2="'.($width - $right).'" y2="'.$y($value).'" stroke="'.($tick === 0 ? '#111827' : '#e5e7eb').'" stroke-width="1"/>'
                .'<text x="'.($left - 6).'" y="'.($y($value) + 3).'" font-size="9" text-anchor="end" fill="#4b5563">'.e(self::number($value, $decimals)).'</text>';
        }
        $half = $plotWidth / count($points) / 2;
        foreach ($points as $index => $point) {
            foreach ([1, -1] as $side) {
                if ($point['tolerance'] !== null) {
                    $svg .= '<line x1="'.round($x($index) - $half, 2).'" y1="'.$y($side * $point['tolerance']).'" x2="'.round($x($index) + $half, 2).'" y2="'.$y($side * $point['tolerance']).'" stroke="#b42332" stroke-width="1" stroke-dasharray="4,3"/>';
                }
            }
            [$low, $high] = [$y($point['reported_error'] - $point['uncertainty']), $y($point['reported_error'] + $point['uncertainty'])];
            $colour = in_array($point['conformity'], ['fail', 'conditional_fail'], true) ? '#b42332' : '#1d4ed8';
            $svg .= '<line x1="'.$x($index).'" y1="'.$low.'" x2="'.$x($index).'" y2="'.$high.'" stroke="'.$colour.'" stroke-width="1.2"/>'
                .'<line x1="'.($x($index) - 4).'" y1="'.$low.'" x2="'.($x($index) + 4).'" y2="'.$low.'" stroke="'.$colour.'" stroke-width="1.2"/>'
                .'<line x1="'.($x($index) - 4).'" y1="'.$high.'" x2="'.($x($index) + 4).'" y2="'.$high.'" stroke="'.$colour.'" stroke-width="1.2"/>'
                .'<circle cx="'.$x($index).'" cy="'.$y($point['reported_error']).'" r="3.2" fill="'.$colour.'"/>';
            if (count($points) <= 14 || $index % (int) ceil(count($points) / 14) === 0) {
                $svg .= '<text x="'.$x($index).'" y="'.($top + $plotHeight + 14).'" font-size="9" text-anchor="middle" fill="#4b5563">'.e(self::number($point['nominal'] ?? $point['reference'], null)).($point['direction'] === 'down' ? ' ↓' : '').'</text>';
            }
        }

        return $svg.'</svg>';
    }

    public function download(): Response
    {
        $pdf = PDF::loadView('PDFs.calibration-certificate', [
            'certificate' => $this->certificate, 'document' => $this, 'settings' => app(GeneralSettings::class),
        ]);

        return PdfResponse::download($pdf, 'certificado-de-calibracao-'.$this->certificate->number.'.pdf');
    }

    /** Portuguese notation. Without a number of decimals, as many as the figure has. */
    public static function number(int|float|null $value, ?int $decimals): string
    {
        if ($value === null) {
            return ControlledDocument::NOT_RECORDED;
        }
        if ($decimals === null) {
            $text = rtrim(rtrim(number_format((float) $value, 10, ',', ' '), '0'), ',');
        } else {
            $text = number_format(round((float) $value, $decimals), max(0, $decimals), ',', ' ');
        }

        return $text === '-0' || preg_match('/^-0,0*$/', $text) ? ltrim($text, '-') : $text;
    }

    public static function date(?string $date): ?string
    {
        return $date === null ? null : CarbonImmutable::parse($date)->format('d/m/Y');
    }
}
