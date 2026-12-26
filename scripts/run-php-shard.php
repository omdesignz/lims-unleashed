<?php

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tests\CiTestPlan;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
chdir($root);
$planning = ($argv[1] ?? '') === '--plan';
[$index, $jobs, $workers] = array_map('intval', array_slice($argv, 1) + [0 => -1, 1 => 0, 2 => 0]);
if ($argc !== 4 || (! $planning && ! ctype_digit($argv[1])) || $index >= $jobs || $jobs > 256
    || ! ctype_digit($argv[2]) || ! ctype_digit($argv[3]) || $workers < 1 || $workers > 8) {
    throw new InvalidArgumentException('Usage: php scripts/run-php-shard.php <--plan|zero-based job> <job count> <workers per job>');
}

$environment = [];
foreach (simplexml_load_file('phpunit.xml')->php->env as $entry) {
    $environment[(string) $entry['name']] = (string) $entry['value'];
}
if ($environment['APP_ENV'] !== 'testing' || $environment['DB_HOST'] !== '127.0.0.1'
    || $environment['DB_DATABASE'] !== 'lims_unleashed_test' || $environment['DB_USERNAME'] !== 'lims_unleashed_test'
    || $environment['DB_CONNECTION'] !== 'pgsql' || $environment['DATABASE_URL'] !== ''
    || is_file('bootstrap/cache/config.php') || getenv('APP_CONFIG_CACHE')) {
    throw new RuntimeException('The CI runner requires the uncached local PostgreSQL test configuration.');
}

$run = 'ci_'.bin2hex(random_bytes(10));
$scratch = sys_get_temp_dir().'/'.$run;
$files = new Filesystem;
$files->makeDirectory($scratch, 0700);
$reports = getenv('CI_REPORT_DIR') ?: $scratch;
$files->ensureDirectoryExists($reports);
$schemas = [];
$processes = [];
// The JIT is off, as in PHP's defaults: CI's setup action turns it on, and PHP then crashed at random points.
$php = [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable'];

try {
    $discover = new Process([...$php, 'vendor/bin/phpunit', '--list-tests-xml', $scratch.'/suite.xml'], $root, $environment);
    $discover->mustRun();
    $suite = simplexml_load_file($scratch.'/suite.xml');
    $plan = CiTestPlan::distribute($suite, $jobs, $workers);
    $expected = getenv('CI_PHP_PLAN');
    if (! $planning && getenv('GITHUB_ACTIONS') === 'true' && ! $expected) {
        throw new RuntimeException('Missing CI test plan.');
    }
    $signature = CiTestPlan::fingerprint($plan, $planning || $expected === false ? null : $expected);
    if ($planning) {
        echo 'shards='.json_encode(range(1, $jobs), JSON_THROW_ON_ERROR)."\nworkers=$workers\nplan=$signature\n";

        return;
    }

    $slots = array_slice($plan, $index * $workers, $workers, true);
    printf("Discovery %s · %d tests across %d workers\n", $signature, array_sum(array_map('count', $plan)), count($plan));
    $database = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=lims_unleashed_test', $environment['DB_USERNAME'], $environment['DB_PASSWORD']);

    foreach ($slots as $slot => $tests) {
        $schema = $run.'_'.$slot;
        $database->exec('CREATE SCHEMA "'.$schema.'"');
        $schemas[] = $schema;
        $storage = $scratch.'/'.$slot;
        foreach (['app/public', 'framework/cache/data', 'framework/testing', 'framework/views', 'framework/sessions', 'logs'] as $path) {
            $files->ensureDirectoryExists($storage.'/'.$path);
        }
        $environments[$slot] = [
            ...$environment,
            'DB_SCHEMA' => $schema,
            'LARAVEL_STORAGE_PATH' => $storage,
            'VIEW_COMPILED_PATH' => $storage.'/framework/views',
        ];
        $migration = new Process([...$php, 'artisan', 'migrate', '--force', '--no-interaction'], $root, $environments[$slot]);
        $migration->start();
        $processes[$slot] = $migration;
    }
    foreach ($processes as $migration) {
        if ($migration->wait() !== 0) {
            throw new RuntimeException($migration->getErrorOutput().$migration->getOutput());
        }
    }

    // A worker runs its filters one after another; workers run side by side.
    $filters = array_map(CiTestPlan::filters(...), $slots);
    $phpunit = static fn (int $slot, int $part): Process => new Process([
        ...$php, 'vendor/bin/phpunit', '--do-not-record-test-run-history', '--filter', $filters[$slot][$part],
        '--fail-on-skipped', '--fail-on-risky', '--fail-on-incomplete', '--fail-on-empty-test-suite', '--fail-on-warning',
        '--log-junit', $reports."/$slot-$part.xml",
    ], $root, $environments[$slot], timeout: null);
    $parts = [];
    foreach ($slots as $slot => $tests) {
        $parts[$slot] = 0;
        $processes[$slot] = $phpunit($slot, 0);
        $processes[$slot]->start();
    }
    $failed = false;
    while ($running = array_filter($parts, static fn (?int $part): bool => $part !== null)) {
        foreach ($running as $slot => $part) {
            if ($processes[$slot]->isRunning()) {
                continue;
            }
            $exit = $processes[$slot]->getExitCode();
            printf("Worker %d · part %d of %d · exit %d\n%s%s", $slot, $part + 1, count($filters[$slot]), $exit, $processes[$slot]->getOutput(), $processes[$slot]->getErrorOutput());
            $failed = $failed || $exit !== 0;
            $parts[$slot] = isset($filters[$slot][$part + 1]) ? $part + 1 : null;
            if ($parts[$slot] !== null) {
                $processes[$slot] = $phpunit($slot, $parts[$slot]);
                $processes[$slot]->start();
            }
        }
        usleep(200_000);
    }
    if ($failed) {
        throw new RuntimeException('PHP checks failed.');
    }
    foreach ($slots as $slot => $tests) {
        $partReports = array_map(static fn (int $part): SimpleXMLElement => simplexml_load_file($reports."/$slot-$part.xml"), array_keys($filters[$slot]));
        $count = CiTestPlan::verify($tests, ...$partReports);
        echo "Worker $slot verified all $count cases.\n";
    }
} finally {
    foreach ($processes as $process) {
        if ($process->isRunning()) {
            $process->stop();
        }
    }
    foreach ($schemas as $schema) {
        $database->beginTransaction();
        $database->exec("select pg_advisory_xact_lock(hashtext('lims_dispose_test_schema'))");
        $database->exec('DROP SCHEMA "'.$schema.'" CASCADE');
        $database->commit();
    }
    $files->deleteDirectory($scratch);
}
