<?php

namespace App\Support;

class ReportStudioCssEscaper
{
    public const COLOR = '/\A(?:#[0-9a-f]{3,8}|(?:rgba?|hsla?)\([0-9\s,.%+\-]+\)|[a-z][a-z0-9-]{2,32})\z/i';

    private const AXIS = '(?:left|right|top|bottom|center|(?:100(?:\.0{1,2})?|[1-9]?\d(?:\.\d{1,2})?)%)';

    public const POSITION = '/\A'.self::AXIS.'(?:\s+'.self::AXIS.')?\z/i';

    public static function position(string $value): string
    {
        $value = trim($value);

        return preg_match(self::POSITION, $value) === 1 ? $value : 'center center';
    }

    public static function imageFit(string $value, string $fallback): string
    {
        $value = trim($value);

        return in_array($value, ['cover', 'contain', 'auto'], true) ? $value : $fallback;
    }

    public static function color(string $value, string $fallback): string
    {
        $value = trim($value);

        return preg_match(self::COLOR, $value) === 1 ? $value : $fallback;
    }

    public static function quotedString(string $value): string
    {
        return str_replace(
            ['\\', '"', "\r", "\n", "\f"],
            ['\\\\', '\"', '\A ', '\A ', '\A '],
            $value
        );
    }
}
