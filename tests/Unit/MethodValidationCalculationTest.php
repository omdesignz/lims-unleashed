<?php

namespace Tests\Unit;

use App\Support\MethodValidationCalculation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MethodValidationCalculationTest extends TestCase
{
    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function test_a_study_is_worked_out(array $case): void
    {
        $result = MethodValidationCalculation::evaluate($case['study']);

        $this->assertSame([$case['meets'], $case['issue']], [$result['meets'], $result['issue']]);
        $this->assertEqualsWithDelta($case['value'], $result['value'], 1e-9);
        $this->assertEqualsCanonicalizing(array_keys($case['figures']), array_keys($result['figures']));
        foreach ($case['figures'] as $name => $expected) {
            $this->assertEqualsWithDelta($expected, $result['figures'][$name], 1e-9, $name);
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> The same cases the page solves while the person types. */
    public static function cases(): iterable
    {
        foreach (json_decode(file_get_contents(dirname(__DIR__).'/Frontend/method-validation-cases.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case];
        }
    }

    public function test_reported_values_preserve_which_side_of_a_limit_the_reading_falls_on(): void
    {
        $this->assertSame('0,9999994', MethodValidationCalculation::displayValue('linearity', 0.9999994, 1, null));
        $this->assertSame('97,99999', MethodValidationCalculation::displayValue('trueness', 97.99999, 98, 102));
        $this->assertSame('2,500001', MethodValidationCalculation::displayValue('repeatability', 2.500001, null, 2.5));
        $this->assertSame('0,98765', MethodValidationCalculation::displayValue('linearity', 0.987654322, 0.9, null));
        $this->assertSame('1,00000', MethodValidationCalculation::displayValue('linearity', 1, 1, null));
    }
}
