<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SimpleXMLElement;
use Tests\CiTestPlan;
use Tests\Feature\PortalDocumentsDemoTest;

class ContinuousIntegrationTest extends TestCase
{
    public function test_shards_are_deterministic_and_cover_all_data_sets_once(): void
    {
        $suite = new SimpleXMLElement(<<<'XML'
        <testSuite xmlns="https://xml.phpunit.de/testSuite">
          <tests>
            <testClass name="Tests\Feature\ExampleConcurrencyTest">
              <testMethod name="test_write" id="Tests\Feature\ExampleConcurrencyTest::test_write#0"/>
              <testMethod name="test_write" id="Tests\Feature\ExampleConcurrencyTest::test_write#ação (1/2)"/>
            </testClass>
            <testClass name="Tests\Unit\NewTest">
              <testMethod name="test_new" id="Tests\Unit\NewTest::test_new"/>
            </testClass>
          </tests>
        </testSuite>
        XML);
        $groups = CiTestPlan::distribute($suite, 2);
        $this->assertSame($groups, CiTestPlan::distribute($suite, 2));
        $this->assertCount(2, $groups);
        $this->assertEqualsCanonicalizing([
            'Tests\Feature\ExampleConcurrencyTest::test_write with data set #0',
            'Tests\Feature\ExampleConcurrencyTest::test_write with data set "ação (1/2)"',
            'Tests\Unit\NewTest::test_new',
        ], array_merge(...$groups));

        $this->expectException(RuntimeException::class);
        CiTestPlan::distribute($suite, 4);
    }

    public function test_expensive_renderer_tests_use_separate_runners_without_changing_the_test_set(): void
    {
        $suite = new SimpleXMLElement(<<<'XML'
        <testSuite xmlns="https://xml.phpunit.de/testSuite">
          <tests>
            <testClass name="Example">
              <testMethod name="test_real_public_pdf_renderer_returns_a_pdf_without_persisting_it" id="Example::test_real_public_pdf_renderer_returns_a_pdf_without_persisting_it"/>
              <testMethod name="test_legacy_proposal_pdf_endpoint_uses_report_studio_renderer" id="Example::test_legacy_proposal_pdf_endpoint_uses_report_studio_renderer"/>
              <testMethod name="test_first" id="Example::test_first"/>
              <testMethod name="test_second" id="Example::test_second"/>
            </testClass>
          </tests>
        </testSuite>
        XML);
        $plan = CiTestPlan::distribute($suite, 2, 2);
        $this->assertCount(4, $plan);
        $this->assertEqualsCanonicalizing(array_merge(...CiTestPlan::distribute($suite, 4)), array_merge(...$plan));
        foreach (array_chunk($plan, 2) as $runner) {
            $this->assertCount(1, preg_grep('/pdf/', array_merge(...$runner)));
        }
    }

    public function test_the_portal_document_provider_keeps_all_six_downloads_on_distinct_jobs(): void
    {
        $class = PortalDocumentsDemoTest::class;
        $downloads = $class::portalDownloads();
        $this->assertEqualsCanonicalizing(
            ['invoice', 'quote', 'credit_note', 'receipt', 'contract_guide', 'quality_certificate'],
            array_column($downloads, 0)
        );
        $method = 'test_isolated_demo_supports_real_portal_login_list_and_pdf_download_without_signing_or_notifications';
        $this->assertTrue(method_exists($class, $method));
        $suite = new SimpleXMLElement('<testSuite><tests><testClass/></tests></testSuite>');
        $group = $suite->tests->testClass;
        $group->addAttribute('name', $class);
        foreach (array_keys($downloads) as $index => $name) {
            foreach ([$method => '#'.$name, "test_other_$index" => ''] as $test => $suffix) {
                $node = $group->addChild('testMethod');
                $node->addAttribute('name', $test);
                $node->addAttribute('id', $class.'::'.$test.$suffix);
            }
        }
        foreach (array_chunk(CiTestPlan::distribute($suite, 6, 2), 2) as $runner) {
            $this->assertCount(1, preg_grep('/pdf_download/', array_merge(...$runner)));
        }
    }

    public function test_reordered_discovery_yields_one_plan_but_a_changed_assignment_fails(): void
    {
        $a = '<testMethod name="a" id="Example::a"/>';
        $b = '<testMethod name="b" id="Example::b"/>';
        $suite = fn (string $rows): SimpleXMLElement => new SimpleXMLElement(
            '<testSuite><tests><testClass name="Example">'.$rows.'</testClass></tests></testSuite>'
        );
        $plan = CiTestPlan::distribute($suite($a.$b), 2);
        $digest = CiTestPlan::fingerprint($plan);
        $this->assertSame($digest, CiTestPlan::fingerprint(CiTestPlan::distribute($suite($b.$a), 2), $digest));

        $this->expectException(RuntimeException::class);
        CiTestPlan::fingerprint(CiTestPlan::distribute($suite($a.$b), 1), $digest);
    }

    #[DataProvider('invalidDiscovery')]
    public function test_ambiguous_discovery_cannot_change_the_expected_count(string $methods): void
    {
        $this->expectException(RuntimeException::class);
        CiTestPlan::distribute(new SimpleXMLElement(
            '<testSuite><tests><testClass name="Example">'.$methods.'</testClass></tests></testSuite>'
        ), 1);
    }

    /** @return array<string, array{string}> */
    public static function invalidDiscovery(): array
    {
        return [
            'empty' => [''],
            'duplicate' => [str_repeat('<testMethod name="a" id="Example::a"/>', 2)],
            'ambiguous' => ['<testMethod name="a" id="Another::a"/>'],
        ];
    }

    public function test_junit_order_does_not_change_the_result(): void
    {
        $verified = CiTestPlan::verify(['Example::b', 'Example::a'], new SimpleXMLElement(
            '<testsuites><testsuite><testcase class="Example" name="a"/><testcase class="Example" name="b"/></testsuite></testsuites>'
        ));
        $this->assertSame(2, $verified);
    }

    public function test_a_worker_too_large_for_one_filter_runs_every_test_across_compiling_filters(): void
    {
        // 700 names of this length pass 90 KB as one pattern, past PCRE's limit.
        $tests = array_map(static fn (int $i): string => sprintf('Tests\Feature\Example%03dTest::test_a_laboratory_case with data set "ação (%d/2)"', $i, $i), range(1, 700));
        $whole = '~^(?:'.implode('|', array_map(static fn (string $test): string => preg_quote($test, '~'), $tests)).')$~D';
        $this->assertStringContainsString('too large', (string) CiTestPlan::compileError($whole), 'The fixture must reproduce a pattern PCRE refuses.');

        $filters = CiTestPlan::filters($tests);

        $this->assertGreaterThan(1, count($filters));
        $owners = [];
        foreach ($tests as $test) {
            $matching = array_keys(array_filter($filters, static fn (string $filter): bool => preg_match($filter, $test) === 1));
            $this->assertCount(1, $matching, "Exactly one filter must select {$test}");
            $owners[] = $matching[0];
        }
        $ordered = $owners;
        sort($ordered);
        $this->assertSame($ordered, $owners, 'Filters keep the plan order.');
        foreach ($filters as $filter) {
            $this->assertLessThanOrEqual(16384, strlen($filter));
            $this->assertSame(0, preg_match($filter, 'Tests\Feature\Example001Test::test_a_laboratory_case'), 'A filter matches whole names only.');
        }
    }

    public function test_a_ci_sized_worker_keeps_a_single_filter(): void
    {
        $tests = array_map(static fn (int $i): string => "Tests\\Feature\\Example{$i}Test::test_case", range(1, 69));

        $this->assertCount(1, CiTestPlan::filters($tests));
    }

    public function test_a_name_that_cannot_compile_on_its_own_is_refused_instead_of_running_nothing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('regular expression is too large');

        CiTestPlan::filters([str_repeat('Tests\Feature\ExampleTest::test_', 2000)], 1024);
    }

    public function test_reports_from_several_parts_are_reconciled_together(): void
    {
        $report = static fn (string $name): SimpleXMLElement => new SimpleXMLElement('<testsuite><testcase class="Example" name="'.$name.'"/></testsuite>');

        $this->assertSame(2, CiTestPlan::verify(['Example::a', 'Example::b'], $report('b'), $report('a')));
        $this->expectException(RuntimeException::class);
        CiTestPlan::verify(['Example::a', 'Example::b'], $report('a'));
    }

    #[DataProvider('invalidReports')]
    public function test_false_green_reports_are_rejected(string $cases): void
    {
        $this->expectException(RuntimeException::class);
        CiTestPlan::verify(['Example::a'], new SimpleXMLElement('<testsuite>'.$cases.'</testsuite>'));
    }

    /** @return array<string, array{string}> */
    public static function invalidReports(): array
    {
        $case = '<testcase class="Example" name="a"/>';

        return [
            'missing' => [''],
            'duplicate' => [$case.$case],
            'unexpected' => ['<testcase class="Example" name="b"/>'],
            'skipped' => ['<testcase class="Example" name="a"><skipped/></testcase>'],
            'failure' => ['<testcase class="Example" name="a"><failure/></testcase>'],
            'error' => ['<testcase class="Example" name="a"><error/></testcase>'],
        ];
    }
}
