<?php

namespace App\Support;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

/** Commercial quantities, prices and percentages have two fixed decimal places. */
final class DocumentAmount
{
    public static function scaled(string $value): int
    {
        if (! preg_match('/^\d{1,8}(\.\d{1,2})?\z/', $value)) {
            throw ValidationException::withMessages(['items' => 'O valor decimal excede a precisão suportada.']);
        }
        [$integer, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return (int) $integer * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function decimal(int $value): string
    {
        if ($value < 0 || $value > 9999999999) {
            throw ValidationException::withMessages(['items' => 'O total excede a precisão suportada.']);
        }

        return intdiv($value, 100).'.'.str_pad((string) ($value % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function multiply(int $value, int $factor, int $divisor): int
    {
        if ($value < 0 || $factor < 0 || $divisor <= 0) {
            throw ValidationException::withMessages(['items' => 'Indique valores válidos para o cálculo.']);
        }
        $result = BigInteger::of($value)->multipliedBy($factor)->dividedBy($divisor, RoundingMode::HalfUp);
        if ($result->isGreaterThan(9999999999)) {
            throw ValidationException::withMessages(['items' => 'O total excede a precisão suportada.']);
        }

        return $result->toInt();
    }
}
