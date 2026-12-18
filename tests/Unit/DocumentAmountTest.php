<?php

namespace Tests\Unit;

use App\Support\DocumentAmount;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DocumentAmountTest extends TestCase
{
    public function test_amounts_round_once_at_half_a_cent_and_never_use_float_intermediates(): void
    {
        $this->assertSame('0.00', DocumentAmount::decimal(DocumentAmount::scaled('0')));
        $this->assertSame('12345.10', DocumentAmount::decimal(DocumentAmount::scaled('12345.1')));
        $this->assertSame('99999999.99', DocumentAmount::decimal(DocumentAmount::scaled('99999999.99')));
        $this->assertSame(1, DocumentAmount::multiply(1, 50, 100));
        $this->assertSame(0, DocumentAmount::multiply(1, 49, 100));
        $this->assertSame(9999999998, DocumentAmount::multiply(9999999999, 9999999998, 9999999999));
    }

    /** @return array<string, array{string, array<int, string|int>}> */
    public static function invalid(): array
    {
        return [
            'excessive precision' => ['scaled', ['0.005']],
            'negative string' => ['scaled', ['-1.00']],
            'exponent' => ['scaled', ['1e3']],
            'outside database precision' => ['scaled', ['100000000.00']],
            'negative output' => ['decimal', [-1]],
            'unrepresentable sum' => ['decimal', [10000000000]],
            'zero divisor' => ['multiply', [1, 2, 0]],
            'negative multiplier' => ['multiply', [1, -1, 2]],
            'unrepresentable product' => ['multiply', [9999999999, 9999999999, 100]],
        ];
    }

    /** @param array<int, string|int> $arguments */
    #[DataProvider('invalid')]
    public function test_document_amounts_that_cannot_be_stored_are_rejected(string $operation, array $arguments): void
    {
        $this->expectException(ValidationException::class);
        DocumentAmount::$operation(...$arguments);
    }
}
