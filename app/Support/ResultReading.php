<?php

namespace App\Support;

/** Read the same decimal value for specification checks and uncertainty, preserving the original text. */
final class ResultReading
{
    public static function number(mixed $value): ?float
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $text = str_replace(['−', ','], ['-', '.'], trim((string) $value));
        if (strlen($text) > 100 || ! preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,2})?$/D', $text)) {
            return null;
        }

        return (float) $text;
    }

    public static function withinLimits(mixed $value, mixed $minimum, mixed $maximum): ?bool
    {
        $number = self::number($value);
        $lower = self::number($minimum);
        $upper = self::number($maximum);

        return $number === null ? null : (($lower === null || $number >= $lower) && ($upper === null || $number <= $upper));
    }
}
