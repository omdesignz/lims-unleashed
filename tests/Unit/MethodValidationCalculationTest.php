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
}
