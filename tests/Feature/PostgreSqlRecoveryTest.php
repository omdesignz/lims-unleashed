<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\IsolatedPostgresTestCase;

class PostgreSqlRecoveryTest extends IsolatedPostgresTestCase
{
    public function test_initialized_database_can_be_dumped_and_restored_without_losing_identity_or_migration_history(): void
    {
        $this->assertMatchesRegularExpression('/^document_test_[a-f0-9]{16}$/', $this->schema);
        $this->assertSame('lims_unleashed_test', DB::connection()->getDatabaseName());
        $this->artisan('app:initialize-laboratory', [
            'email' => 'recovery@example.test', 'name' => 'Recovery Owner', 'lab' => 'Recovery Laboratory',
        ])->assertSuccessful();
        $owner = User::where('email', 'recovery@example.test')->firstOrFail();
        $identity = $owner->getAttributes();
        $memberships = DB::table('lab_user')->get()->toArray();
        $migrations = DB::table('migrations')->orderBy('id')->get()->toArray();
        $connection = config('database.connections.pgsql');
        $environment = [
            'PGHOST' => (string) $connection['host'], 'PGPORT' => (string) $connection['port'],
            'PGUSER' => $connection['username'], 'PGPASSWORD' => $connection['password'] ?? '',
            'PGDATABASE' => $connection['database'],
        ];
        $directory = sys_get_temp_dir().'/lims-recovery-'.Str::uuid();
        mkdir($directory, 0700);
        $archive = $directory.'/database.dump';

        try {
            $dump = new Process(['pg_dump', '--format=custom', '--no-owner', '--no-privileges', '--schema='.$this->schema, '--file='.$archive], env: $environment, timeout: 120);
            $dump->run();
            $this->assertTrue($dump->isSuccessful(), $dump->getErrorOutput());
            $this->assertGreaterThan(0, filesize($archive));

            $this->dropSchema();
            $restore = new Process(['pg_restore', '--exit-on-error', '--no-owner', '--no-privileges', '--dbname='.$connection['database'], $archive], env: $environment, timeout: 120);
            $restore->run();
            $this->assertTrue($restore->isSuccessful(), $restore->getErrorOutput());
            DB::purge('pgsql');

            $restored = User::findOrFail($identity['id']);
            $this->assertSame($identity, $restored->getAttributes());
            $this->assertTrue($restored->hasRole('admin'));
            $this->assertEquals($memberships, DB::table('lab_user')->get()->toArray());
            $this->assertEquals($migrations, DB::table('migrations')->orderBy('id')->get()->toArray());
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]), Artisan::output());
            $this->assertEquals($migrations, DB::table('migrations')->orderBy('id')->get()->toArray());
            $next = User::factory()->create(['is_active' => true]);
            $this->assertGreaterThan($restored->id, $next->id);
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }
            rmdir($directory);
        }
    }
}
