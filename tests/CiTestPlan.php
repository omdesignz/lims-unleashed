<?php

namespace Tests;

use RuntimeException;
use SimpleXMLElement;

final class CiTestPlan
{
    /**
     * Use PHPUnit's own discovery, including each named or numeric data set.
     * Relative durations affect placement only. New tests always enter the plan.
     *
     * @return list<list<string>>
     */
    public static function distribute(SimpleXMLElement $suite, int $jobCount, int $workersPerJob = 1): array
    {
        $costs = [];
        foreach ($suite->tests->testClass as $class) {
            $className = (string) $class['name'];
            $weight = match (true) {
                str_ends_with($className, 'FinancialWorkflowConcurrencyTest'),
                str_ends_with($className, 'PostgreSqlRecoveryTest') => 33,
                is_subclass_of($className, IsolatedPostgresTestCase::class) => 18,
                str_ends_with($className, 'ApplicationLifecycleTest') => 11,
                str_ends_with($className, 'ConcurrencyTest'),
                str_ends_with($className, 'LaboratoryJourneyEndToEndTest') => 5,
                str_ends_with($className, 'BillingDocumentArchiveTest'),
                str_ends_with($className, 'BillingSourceLaboratoryOwnershipTest') => 4,
                str_ends_with($className, 'LaboratoryResultMutationTest'),
                str_ends_with($className, 'LaboratoryMembershipTest') => 2,
                default => 1,
            };

            foreach ($class->testMethod as $case) {
                $method = $className.'::'.$case['name'];
                $id = (string) $case['id'];
                if ($id !== $method) {
                    if (! str_starts_with($id, $method.'#')) {
                        throw new RuntimeException("Unknown PHPUnit test identifier: {$id}");
                    }
                    $set = substr($id, strlen($method) + 1);
                    $method .= ' with data set '.(ctype_digit($set) ? '#'.$set : '"'.$set.'"');
                }
                if (isset($costs[$method])) {
                    throw new RuntimeException("Duplicate PHPUnit test: {$method}");
                }
                $costs[$method] = match ((string) $case['name']) {
                    'test_owned_archived_invoice_references_remain_available_in_retained_documents' => 94,
                    'test_isolated_demo_supports_real_portal_login_list_and_pdf_download_without_signing_or_notifications',
                    'test_real_public_pdf_renderer_returns_a_pdf_without_persisting_it',
                    'test_two_laboratory_journey_from_private_proposal_to_controlled_certificate',
                    'test_verified_admin_can_open_broad_backoffice_index_and_create_pages',
                    'test_legacy_proposal_pdf_endpoint_uses_report_studio_renderer',
                    'test_sending_a_vap_proposal_notifies_customer_and_internal_owner',
                    'test_portal_customer_document_downloads_are_guarded_and_scoped_to_their_warehouse' => 54,
                    default => $weight,
                };
            }
        }

        $workers = $jobCount * $workersPerJob;
        if ($jobCount < 1 || $workersPerJob < 1 || $workers > count($costs)) {
            throw new RuntimeException('Expected at least one discovered test per worker.');
        }

        // Break cost ties by the test identifier, independently of the runner's file order.
        ksort($costs, SORT_STRING);
        arsort($costs, SORT_NUMERIC);
        $jobs = array_fill(0, $workers, []);
        $loads = array_fill(0, $workers, 0);
        foreach ($costs as $test => $weight) {
            $slot = array_search(min($loads), $loads, true);
            $jobs[$slot][] = $test;
            $loads[$slot] += $weight;
        }

        // Spread the largest cases across runners before using another core on a runner.
        $rounds = array_chunk($jobs, $jobCount);
        $plan = [];
        for ($job = 0; $job < $jobCount; $job++) {
            array_push($plan, ...array_column($rounds, $job));
        }

        return $plan;
    }

    /**
     * Every matrix job must independently reproduce the build's complete plan.
     *
     * @param  list<list<string>>  $plan
     */
    public static function fingerprint(array $plan, ?string $expected = null): string
    {
        $signature = hash('sha256', serialize($plan));
        if ($expected !== null && ! hash_equals($expected, $signature)) {
            throw new RuntimeException('PHPUnit discovery or worker assignments differ from the build.');
        }

        return $signature;
    }

    /**
     * PHPUnit selects tests only by one --filter pattern, and a pattern past
     * PCRE's compiled size limit (about 33 KB of names) silently matches
     * nothing. Pack a worker's tests into the fewest patterns within budget,
     * in plan order, and prove each one compiles.
     *
     * @param  list<string>  $tests
     * @return list<string>
     */
    public static function filters(array $tests, int $maxBytes = 16384): array
    {
        $pattern = static fn (array $names): string => '~^(?:'.implode('|', $names).')$~D';
        $filters = [];
        $names = [];
        foreach ($tests as $test) {
            $name = preg_quote($test, '~');
            if ($names !== [] && strlen($pattern([...$names, $name])) > $maxBytes) {
                $filters[] = $pattern($names);
                $names = [];
            }
            $names[] = $name;
        }
        if ($names !== []) {
            $filters[] = $pattern($names);
        }

        foreach ($filters as $filter) {
            if (($reason = self::compileError($filter)) !== null) {
                throw new RuntimeException('A PHPUnit filter does not compile ('.strlen($filter).' bytes): '.$reason);
            }
        }

        return $filters;
    }

    /** PCRE reports a pattern it refuses as a PHP warning; return its text, or null when the pattern compiles. */
    public static function compileError(string $pattern): ?string
    {
        $warning = null;
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });
        try {
            $compiled = preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }

        return $compiled ? null : ($warning ?? preg_last_error_msg());
    }

    /** @param list<string> $expected */
    public static function verify(array $expected, SimpleXMLElement ...$reports): int
    {
        $actual = [];
        foreach ($reports as $report) {
            foreach ($report->xpath('//testcase') as $case) {
                $name = $case['class'].'::'.$case['name'];
                if (isset($case->skipped) || isset($case->failure) || isset($case->error)) {
                    throw new RuntimeException("Unsuccessful test: {$name}");
                }
                $actual[] = $name;
            }
        }
        sort($actual);
        sort($expected);
        if ($actual !== $expected || $actual === []) {
            $missing = array_diff($expected, $actual);
            $extra = array_diff($actual, $expected);
            throw new RuntimeException('Test coverage mismatch or duplicate. Missing: '.implode(', ', $missing).'. Unexpected: '.implode(', ', $extra));
        }

        return count($actual);
    }
}
