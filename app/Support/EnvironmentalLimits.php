<?php

namespace App\Support;

use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

final class EnvironmentalLimits
{
    /** @var array<string,array{string,string,string,string,string}> */
    public const CHANNELS = [
        'temperature_c' => ['temperature_min_c', 'temperature_max_c', 'temperatura', '°C', '-9999.99,9999.99'],
        'humidity_percent' => ['humidity_min_percent', 'humidity_max_percent', 'humidade', '%', '0,100'],
        'pressure_kpa' => ['pressure_min_kpa', 'pressure_max_kpa', 'pressão', 'kPa', '0,999999.99'],
        'co2_ppm' => ['co2_min_ppm', 'co2_max_ppm', 'CO₂', 'ppm', '0,999999.99'],
    ];

    public const FIELDS = [
        'temperature_min_c', 'temperature_max_c', 'humidity_min_percent', 'humidity_max_percent',
        'pressure_min_kpa', 'pressure_max_kpa', 'co2_min_ppm', 'co2_max_ppm',
    ];

    /** @param array<string,mixed> $input
     * @return array<string,array<mixed>> */
    public static function rules(array $input, bool $measurements = false): array
    {
        $rules = [];
        foreach (self::CHANNELS as $field => [$lower, $upper, , , $range]) {
            $number = ['nullable', 'numeric', 'decimal:0,2', 'between:'.$range];
            $rules[$lower] = $number;
            $rules[$upper] = [...$number, Rule::when(filled($input[$lower] ?? null), 'gte:'.$lower)];
            if ($measurements) {
                $rules[$field] = [...$number, 'required_with:'.$lower.','.$upper];
            }
        }
        if ($measurements) {
            $rules['temperature_c'][] = 'required_without_all:humidity_percent,pressure_kpa,co2_ppm';
        }

        return $rules;
    }

    /** @param array<string,mixed> $input
     * @return array<string,string> */
    public static function limits(array $input): array
    {
        return collect(Arr::only($input, self::FIELDS))->filter(fn ($value): bool => filled($value))
            ->map(fn ($value): string => number_format((float) $value, 2, '.', ''))->all();
    }

    /**
     * Keep all current channels. Only bring back an old channel if it was
     * removed from the plan and is still needed to evaluate recovery.
     *
     * @param  array<string,mixed>  $plan
     * @param  array<string,mixed>  $original
     * @return array<string,string>
     */
    public static function confirmation(array $plan, array $original): array
    {
        $limits = self::limits($plan);
        foreach (self::CHANNELS as [$minimum, $maximum]) {
            if (! isset($limits[$minimum]) && ! isset($limits[$maximum])) {
                $limits += self::limits(Arr::only($original, [$minimum, $maximum]));
            }
        }

        return $limits;
    }

    /** @param array<string,mixed> $reading
     * @param array<string,mixed> $limits */
    public static function assess(array $reading, array $limits, bool $onlyConfigured = false): string
    {
        $assessed = false;
        $missing = false;
        foreach (self::CHANNELS as $field => [$lower, $upper]) {
            $value = $reading[$field] ?? null;
            $minimum = $limits[$lower] ?? null;
            $maximum = $limits[$upper] ?? null;
            if ($minimum === null && $maximum === null && ($value === null || $onlyConfigured)) {
                continue;
            }
            if ($value === null || ($minimum === null && $maximum === null)) {
                $missing = true;

                continue;
            }
            if (($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)) {
                return 'critical';
            }
            $assessed = true;
        }

        return $assessed && ! $missing ? 'within_limits' : 'pending';
    }
}
