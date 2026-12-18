<?php

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

abstract class IsolatedPostgresTestCase extends TestCase
{
    protected ?string $schema = null;

    /** @var array<string, mixed> */
    private array $originalConnection = [];

    /** Publish a complete backend PID before the parent can observe the marker. */
    public static function signalLockBoundary(string $path, int $pid): void
    {
        $pending = dirname($path).'/pending-'.$pid;
        $value = (string) $pid;
        if ($pid < 1 || file_put_contents($pending, $value) !== strlen($value) || ! rename($pending, $path)) {
            throw new \RuntimeException('Could not signal the database lock boundary.');
        }
    }

    /** @param list<string> $markers */
    protected function assertWorkersBlocked(array $markers, float $deadline, string $message): void
    {
        $this->assertNotEmpty($markers);
        $ids = [];
        foreach ($markers as $marker) {
            $value = (string) file_get_contents($marker);
            $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/D', $value);
            $ids[] = (int) $value;
        }
        $this->assertCount(count($markers), array_unique($ids));
        do {
            DB::select('select pg_stat_clear_snapshot()');
            $waiting = DB::table('pg_stat_activity')->whereIn('pid', $ids)
                ->where('wait_event_type', 'Lock')->pluck('pid')->all();
            if (count($waiting) === count($ids)) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        $this->assertEqualsCanonicalizing($ids, $waiting, $message);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $connection = DB::connection();
        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('lims_unleashed_test', $connection->getDatabaseName());
        $this->assertSame(0, $connection->transactionLevel());
        $this->originalConnection = config('database.connections.pgsql');
        $this->schema = 'document_test_'.bin2hex(random_bytes(8));
        DB::statement('CREATE SCHEMA "'.$this->schema.'"');
        try {
            config(['database.connections.pgsql.search_path' => $this->schema, 'queue.default' => 'database',
                'cache.default' => 'array', 'mail.default' => 'array']);
            DB::purge('pgsql');
            DB::transaction(function (): void {
                $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]), Artisan::output());
            });
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (Throwable $exception) {
            $this->removeSchema();
            throw $exception;
        }
    }

    protected function tearDown(): void
    {
        try {
            $this->removeSchema();
        } finally {
            parent::tearDown();
        }
    }

    protected function dropSchema(): void
    {
        // Large cascading drops share PostgreSQL's lock pool. Only serialize disposal.
        DB::transaction(function (): void {
            DB::select("select pg_advisory_xact_lock(hashtext('lims_dispose_test_schema'))");
            DB::statement('DROP SCHEMA "'.$this->schema.'" CASCADE');
        });
    }

    protected function removeSchema(): void
    {
        if ($this->schema === null) {
            return;
        }
        while (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->dropSchema();
        config(['database.connections.pgsql' => $this->originalConnection]);
        DB::purge('pgsql');
        $this->schema = null;
    }
}
