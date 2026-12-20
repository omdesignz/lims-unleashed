<?php

namespace Tests\Unit;

use App\Support\CalibrationEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CalibrationEngineTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function cases(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Frontend/calibration-cases.json'), true, flags: JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('cases')]
    public function test_it_solves_the_cases_shared_with_the_screen(array $case): void
    {
        $result = CalibrationEngine::evaluate($case['procedure'], $case['instrument'], $case['run'], $case['standards']);

        $this->assertSame($case['expected']['conformity'], $result['conformity']);
        $this->assertCount(count($case['expected']['points']), $result['points']);
        foreach ($case['expected']['points'] as $index => $expected) {
            foreach ($expected as $key => $value) {
                $actual = $result['points'][$index][$key];
                is_float($value) || is_int($value)
                    ? $this->assertEqualsWithDelta($value, $actual, max(1e-12, abs($value) * 1e-7), "{$case['name']}, ponto {$index}: {$key}")
                    : $this->assertSame($value, $actual, "{$case['name']}, ponto {$index}: {$key}");
            }
        }
    }

    public function test_the_coverage_factor_takes_the_next_lower_degrees_of_freedom(): void
    {
        $this->assertSame(2.0, CalibrationEngine::coverageFactor(null));
        $this->assertSame(13.97, CalibrationEngine::coverageFactor(0.4));
        $this->assertSame(4.53, CalibrationEngine::coverageFactor(2.9));
        $this->assertSame(2.13, CalibrationEngine::coverageFactor(24.9));
        $this->assertSame(2.025, CalibrationEngine::coverageFactor(500.0));
        $this->assertSame(2.0, CalibrationEngine::coverageFactor(5000.0));
    }

    public function test_an_uncertainty_keeps_two_significant_figures(): void
    {
        $this->assertSame(2, CalibrationEngine::decimals(0.10));
        $this->assertSame(2, CalibrationEngine::decimals(0.0996));
        $this->assertSame(5, CalibrationEngine::decimals(0.00016));
        $this->assertSame(0, CalibrationEngine::decimals(59.0));
        $this->assertSame(-1, CalibrationEngine::decimals(590.0));
    }

    public function test_decision_rules_follow_the_agreed_guard_band(): void
    {
        $this->assertSame('pass', CalibrationEngine::conformity('simple', 0.9, 0.3, 1.0));
        $this->assertSame('fail', CalibrationEngine::conformity('guard', 0.9, 0.3, 1.0));
        $this->assertSame('conditional_pass', CalibrationEngine::conformity('guard_conditional', -0.9, 0.3, 1.0));
        $this->assertSame('conditional_fail', CalibrationEngine::conformity('guard_conditional', 1.1, 0.3, 1.0));
        $this->assertSame('fail', CalibrationEngine::conformity('guard_conditional', 1.4, 0.3, 1.0));
        $this->assertNull(CalibrationEngine::conformity('none', 1.4, 0.3, 1.0));
        $this->assertNull(CalibrationEngine::conformity('guard', 1.4, 0.3, null));
    }
}
