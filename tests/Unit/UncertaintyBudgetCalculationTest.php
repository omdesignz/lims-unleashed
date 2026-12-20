<?php

namespace Tests\Unit;

use App\Support\UncertaintyBudgetCalculation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UncertaintyBudgetCalculationTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function cases(): array
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../Frontend/uncertainty-budget-cases.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_combine(array_column($cases, 'name'), array_map(fn (array $case): array => [$case], $cases));
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function test_a_budget_reaches_the_expected_uncertainty(array $case): void
    {
        $result = UncertaintyBudgetCalculation::evaluate($case['budget'], $case['sources']);

        foreach ($case['expected'] as $key => $value) {
            $this->same($value, $result[$key], $key);
        }
        foreach ($case['shares'] as $index => $share) {
            $this->same($share, $result['components'][$index]['share'], 'share '.$index);
        }
    }

    public function test_figures_are_written_with_two_significant_digits(): void
    {
        $this->assertSame('0,12', UncertaintyBudgetCalculation::figure(0.12345));
        $this->assertSame('0,10', UncertaintyBudgetCalculation::figure(0.0996));
        $this->assertSame('1 200', UncertaintyBudgetCalculation::figure(1234.0));
    }

    private function same(mixed $expected, mixed $actual, string $label): void
    {
        is_float($expected) || is_int($expected)
            ? $this->assertEqualsWithDelta($expected, $actual, max(1e-12, abs($expected) * 1e-9), $label)
            : $this->assertSame($expected, $actual, $label);
    }
}
