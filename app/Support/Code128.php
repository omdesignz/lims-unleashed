<?php

namespace App\Support;

/**
 * Code 128 (set B) as a PNG image: the same symbols the Label Studio draws on
 * screen in `resources/js/Support/label-codes.mjs`.
 */
final class Code128
{
    private const START_B = 104;

    private const STOP = 106;

    /** Blank modules on each side, without which a reader finds no start. */
    private const QUIET = 10;

    /** Bar and space widths of each symbol, 0 to 106. */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * The symbols of a text with its checksum, or null when it holds a
     * character the set cannot encode (outside ASCII 32 to 126).
     *
     * @return list<int>|null
     */
    public static function symbols(string $text): ?array
    {
        if (preg_match('/^[\x20-\x7E]+$/D', $text) !== 1) {
            return null;
        }

        $data = array_map(fn (string $character): int => ord($character) - 32, str_split($text));
        $checksum = self::START_B;
        foreach ($data as $index => $symbol) {
            $checksum += $symbol * ($index + 1);
        }

        return [self::START_B, ...$data, $checksum % 103, self::STOP];
    }

    /** The barcode as a data URI, or null when the text cannot be encoded. */
    public static function png(string $text): ?string
    {
        $symbols = self::symbols($text);
        if ($symbols === null) {
            return null;
        }

        $widths = array_map('intval', str_split(implode('', array_map(fn (int $symbol): string => self::PATTERNS[$symbol], $symbols))));
        $module = 6;
        $height = 60;
        $image = imagecreate((array_sum($widths) + self::QUIET * 2) * $module, $height);
        imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 0, 0, 0);
        $left = self::QUIET * $module;
        foreach ($widths as $index => $width) {
            if ($index % 2 === 0) {
                imagefilledrectangle($image, $left, 0, $left + $width * $module - 1, $height, $ink);
            }
            $left += $width * $module;
        }

        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
