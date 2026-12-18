<?php

namespace Tests\Unit;

use App\Support\ReportDecisionRule as Rule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReportDecisionRuleTest extends TestCase
{
    #[DataProvider('cases')]
    public function test_decision_uses_the_declared_rule(array $result, string $rule, ?bool $expected): void
    {
        $this->assertSame($expected, Rule::assess($result, $rule));
    }

    public static function cases(): array
    {
        $base = ['minimum' => null, 'maximum' => '10', 'value' => '9.8', 'uncertainty' => '0.5', 'coverage_factor' => '2'];

        return [
            'simple acceptance' => [$base, Rule::SIMPLE, true],
            'guard band refuses uncertain boundary' => [$base, Rule::GUARD_BAND, false],
            'inside interval' => [['value' => '9.4'] + $base, Rule::GUARD_BAND, true],
            'exact decimal boundary' => [['value' => '0.1', 'maximum' => '0.3', 'uncertainty' => '0.2'] + $base, Rule::GUARD_BAND, true],
            'lower boundary' => [['minimum' => '9.5'] + $base, Rule::GUARD_BAND, false],
            'Portuguese decimals' => [['value' => '9,4', 'uncertainty' => '0,5'] + $base, Rule::GUARD_BAND, true],
            'unknown rule' => [$base, Rule::UNSUPPORTED, null],
            'no uncertainty' => [['uncertainty' => null] + $base, Rule::GUARD_BAND, null],
            'negative uncertainty' => [['uncertainty' => '-0.1'] + $base, Rule::GUARD_BAND, null],
            'no factor' => [['coverage_factor' => null] + $base, Rule::GUARD_BAND, null],
            'qualitative' => [['value' => 'Ausente'] + $base, Rule::SIMPLE, null],
            'bound without proof' => [['value' => '< 10'] + $base, Rule::GUARD_BAND, null],
            'bound with proof' => [['value' => '< 9'] + $base, Rule::GUARD_BAND, true],
            'inverted limits' => [['minimum' => '11'] + $base, Rule::SIMPLE, null],
            'unreadable lower limit is not silently ignored' => [['minimum' => 'invalid'] + $base, Rule::SIMPLE, null],
            'malformed number' => [['value' => 'NaN'] + $base, Rule::SIMPLE, null],
            'unbounded exponent' => [['value' => '1e-999999'] + $base, Rule::SIMPLE, null],
        ];
    }

    public function test_only_supported_rules_resolve_to_automatic_assessment(): void
    {
        $this->assertSame(Rule::SIMPLE, Rule::resolve(null));
        $this->assertSame(Rule::GUARD_BAND, Rule::resolve('banda de guarda igual à incerteza expandida'));
        $this->assertSame(Rule::UNSUPPORTED, Rule::resolve('Regra contratual diferente'));
        $this->assertSame(Rule::UNSUPPORTED, Rule::resolve(['arbitrary' => true]));
    }
}
