<?php

namespace App\Support;

use App\Models\QualityCertificate;
use Brick\Math\BigDecimal;
use Throwable;

class ReportDecisionRule
{
    public const SIMPLE = 'simple_acceptance';

    public const GUARD_BAND = 'guard_band_expanded_uncertainty';

    public const UNSUPPORTED = 'unsupported';

    public const RESULTS_ONLY = 'results_only';

    public static function resolve(mixed $rule): string
    {
        if ($rule === null || $rule === '') {
            return self::SIMPLE;
        }

        return match (is_string($rule) ? mb_strtolower(trim($rule)) : null) {
            self::RESULTS_ONLY => self::RESULTS_ONLY,
            self::SIMPLE, 'aceitação simples', TestReportContent::SIMPLE_ACCEPTANCE_RULE => self::SIMPLE,
            self::GUARD_BAND, 'banda de guarda igual à incerteza expandida' => self::GUARD_BAND,
            default => self::UNSUPPORTED,
        };
    }

    public static function label(string $rule): string
    {
        return match ($rule) {
            self::RESULTS_ONLY => 'Resultados sem declaração de conformidade',
            self::SIMPLE => TestReportContent::SIMPLE_ACCEPTANCE_RULE,
            self::GUARD_BAND => 'banda de guarda igual à incerteza expandida: aceitação apenas quando o intervalo resultado ± U está dentro dos limites especificados',
            default => 'Regra registada sem avaliação automática; requer apreciação técnica.',
        };
    }

    /** @param array<string, mixed> $result */
    public static function assess(array $result, string $rule): ?bool
    {
        if ($rule === self::RESULTS_ONLY) {
            return null;
        }
        $minimum = self::number($result['minimum'] ?? null);
        $maximum = self::number($result['maximum'] ?? null);
        if ((filled($result['minimum'] ?? null) && $minimum === null) || (filled($result['maximum'] ?? null) && $maximum === null)) {
            return null;
        }
        if (($minimum === null && $maximum === null) || $rule === self::UNSUPPORTED) {
            return null;
        }
        if ($minimum !== null && $maximum !== null && $minimum->isGreaterThan($maximum)) {
            return null;
        }

        $uncertainty = BigDecimal::zero();
        if ($rule === self::GUARD_BAND) {
            $uncertainty = self::number($result['uncertainty'] ?? null);
            $factor = self::number($result['coverage_factor'] ?? null);
            if ($uncertainty === null || $uncertainty->isNegative() || $factor === null || ! $factor->isPositive()) {
                return null;
            }
        }
        $raw = trim((string) ($result['value'] ?? ''));
        if (preg_match('/^<\s*(.+)$/u', $raw, $matches) === 1) {
            $bound = self::number($matches[1]);

            return $bound !== null && $minimum === null && $maximum !== null
                && $bound->plus($uncertainty)->isLessThanOrEqualTo($maximum) ? true : null;
        }
        $value = self::number($raw);
        if ($value === null) {
            return null;
        }

        return ($minimum === null || $value->minus($uncertainty)->isGreaterThanOrEqualTo($minimum))
            && ($maximum === null || $value->plus($uncertainty)->isLessThanOrEqualTo($maximum));
    }

    public static function releaseIssue(QualityCertificate $certificate): ?string
    {
        $rule = self::resolve(data_get($certificate->collection?->sampleEntry?->client_submitted_info, 'decision_rule'));
        foreach ($certificate->results as $result) {
            if (blank($result->min_ref_value) && blank($result->max_ref_value)) {
                continue;
            }
            if ($rule === self::UNSUPPORTED) {
                return 'A regra de decisão registada não é suportada. A direcção técnica deve confirmar a regra antes da emissão.';
            }
            if ($rule === self::GUARD_BAND && self::assess([
                'value' => $result->approved_value, 'minimum' => $result->min_ref_value, 'maximum' => $result->max_ref_value,
                'uncertainty' => $result->uncertainty_value ?? data_get($result->calculation_metadata, 'uncertainty'), 'coverage_factor' => $result->uncertainty_coverage_factor,
            ], $rule) === null) {
                return 'A banda de guarda exige um resultado numérico, incerteza expandida válida e factor de expansão registado em cada parâmetro apreciado.';
            }
        }

        return null;
    }

    private static function number(mixed $value): ?BigDecimal
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = str_replace([' ', "\u{00A0}", '−'], ['', '', '-'], trim((string) $value));
        if (str_contains($text, ',') && ! str_contains($text, '.')) {
            $text = str_replace(',', '.', $text);
        }
        if (strlen($text) > 100 || ! is_numeric($text) || ! is_finite((float) $text)) {
            return null;
        }
        if (preg_match('/[eE]([+-]?\d+)$/', $text, $matches) && abs((float) $matches[1]) > 1000) {
            return null;
        }
        try {
            return BigDecimal::of($text);
        } catch (Throwable) {
            return null;
        }
    }
}
