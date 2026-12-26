<?php

namespace Tests\Feature;

use App\Jobs\CreateBackup;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class SystemBackupWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        config(['backup.backup.name' => 'release-test', 'backup.backup.destination.disks' => ['backup-test']]);
        config(['backup.monitor_backups.0.name' => 'release-test', 'backup.monitor_backups.0.disks' => ['backup-test']]);
        Storage::fake('backup-test');
        Notification::fake();
    }

    public function test_ordinary_users_cannot_read_or_mutate_backups(): void
    {
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->get(route('systembackups.backups'))->assertForbidden();
        $this->getJson(route('systembackups.index'))->assertForbidden();
        $this->getJson(route('systembackups.statuses'))->assertForbidden();
        $this->getJson(route('systembackups.download'))->assertForbidden();
        $this->postJson(route('systembackups.create'))->assertForbidden();
        $this->postJson(route('systembackups.clean'))->assertForbidden();
        $this->deleteJson(route('systembackups.destroy'))->assertForbidden();
    }

    public function test_monitor_opens_only_configured_disks_and_distinguishes_an_empty_archive_from_a_verified_copy(): void
    {
        $this->administrator();
        Storage::fake('secondary');
        config(['backup.backup.destination.disks' => ['backup-test', 'secondary'], 'backup.monitor_backups.0.disks' => ['backup-test', 'secondary']]);
        Storage::disk('secondary')->put('release-test/backup.zip', 'fixture archive');
        $this->get(route('systembackups.backups'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Backups/Index')->where('canManage', true)
            ->where('monitor.disk', 'backup-test')->where('monitor.files', [])
            ->where('monitor.statuses.0.amount', 0)->where('monitor.statuses.0.healthy', false)
            ->where('monitor.statuses.1.amount', 1)->where('monitor.statuses.1.healthy', true)
            ->has('monitor.checkedAt'));
        $this->get(route('systembackups.backups', ['disk' => 'secondary']))->assertInertia(fn (Assert $page) => $page
            ->where('monitor.disk', 'secondary')->where('monitor.files.0.path', 'release-test/backup.zip'));
        $this->getJson(route('systembackups.backups', ['disk' => 'unknown']))->assertUnprocessable()->assertJsonValidationErrors('disk');
    }

    public function test_read_only_monitor_does_not_offer_mutations_and_no_destination_is_explicit(): void
    {
        config(['backup.backup.destination.disks' => [], 'backup.monitor_backups' => []]);
        $viewer = User::factory()->create(['is_active' => true]);
        $viewer->givePermissionTo(Permission::findOrCreate('view_settings', 'web'));
        $this->actingAs($viewer)->get(route('systembackups.backups'))->assertInertia(fn (Assert $page) => $page
            ->where('canManage', false)->where('monitor.disks', [])->where('monitor.disk', null)
            ->where('monitor.files', [])->where('monitor.statuses', []));
        $this->postJson(route('systembackups.create'))->assertForbidden();
        $this->deleteJson(route('systembackups.destroy'))->assertForbidden();
        $this->administrator();
        Queue::fake();
        $this->postJson(route('systembackups.create'))->assertUnprocessable();
        Queue::assertNothingPushed();
    }

    #[DataProvider('backupOptions')]
    public function test_creation_uses_the_connections_consumed_default_queue(?string $option): void
    {
        $this->administrator();
        config(['queue.default' => 'redis']);
        Queue::fake();
        $this->post(route('systembackups.create'), ['option' => $option])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('toast.message', 'Pedido de cópia enviado para a fila de execução.');
        Queue::assertPushed(CreateBackup::class, fn (CreateBackup $job): bool => $job->queue === null && $job->option === ($option ?? '')
            && $job->connection === 'redis-long');
        // The worker that takes it lets it finish, and no other worker starts it again meanwhile.
        $worker = config('horizon.defaults.supervisor-long');
        $this->assertSame('redis-long', $worker['connection']);
        $this->assertContains(config('queue.connections.redis-long.queue'), $worker['queue']);
        $this->assertGreaterThanOrEqual((new CreateBackup)->timeout, $worker['timeout']);
        $this->assertGreaterThan($worker['timeout'], config('queue.connections.redis-long.retry_after'));
    }

    /** @return array<string, array{?string}> */
    public static function backupOptions(): array
    {
        return ['complete' => [null], 'database' => ['only-db'], 'files' => ['only-files']];
    }

    public function test_invalid_backup_options_do_not_dispatch_jobs(): void
    {
        $this->administrator();
        Queue::fake();
        $this->postJson(route('systembackups.create'), ['option' => '../arbitrary'])->assertUnprocessable()->assertJsonValidationErrors('option');
        Queue::assertNothingPushed();
    }

    public function test_files_only_job_publishes_an_archive_and_refreshes_both_lists_when_the_job_finishes(): void
    {
        $this->administrator();
        $source = Storage::fake('backup-source');
        $source->put('records/evidence.txt', 'Sample archive contents');
        config([
            'backup.backup.temporary_directory' => $source->path('temporary'),
            'backup.backup.source.files.include' => [$source->path('records')],
            'backup.backup.source.files.relative_path' => $source->path('records'),
            'backup.backup.source.databases' => [],
            'backup.backup.password' => null,
            'queue.default' => 'sync',
        ]);
        $this->getJson(route('systembackups.index'))->assertExactJson([]);
        $this->getJson(route('systembackups.statuses'))->assertJsonPath('0.amount', 0);
        $this->post(route('systembackups.create'), ['option' => 'only-files'])
            ->assertRedirect()->assertSessionHas('toast.message', 'Cópia concluída.');
        $this->getJson(route('systembackups.statuses'))->assertJsonPath('0.amount', 1);
        $path = $this->getJson(route('systembackups.index'))->assertJsonCount(1)->json('0.path');
        $this->assertStringStartsWith('release-test/only-files-', $path);
        $archive = new ZipArchive;
        $this->assertTrue($archive->open(Storage::disk('backup-test')->path($path)));
        $this->assertSame('Sample archive contents', $archive->getFromName('evidence.txt'));
        $archive->close();
    }

    public function test_download_and_delete_validate_disk_and_handle_missing_backups(): void
    {
        $this->administrator();
        foreach (['missing' => [], 'unknown' => ['disk' => 'public']] as $disk) {
            $input = $disk + ['path' => 'release-test/missing.zip'];
            $this->getJson(route('systembackups.download', $input))->assertUnprocessable()->assertJsonValidationErrors('disk');
            $this->deleteJson(route('systembackups.destroy'), $input)->assertUnprocessable()->assertJsonValidationErrors('disk');
        }
        $input = ['disk' => 'backup-test', 'path' => 'release-test/missing.zip'];
        $this->getJson(route('systembackups.download', $input))->assertUnprocessable();
        $this->deleteJson(route('systembackups.destroy'), $input)->assertNotFound();
    }

    public function test_list_download_and_delete_use_only_the_configured_backup_destination(): void
    {
        $this->administrator();
        $disk = Storage::disk('backup-test');
        $disk->put('release-test/backup.zip', 'fixture backup contents');
        $disk->put('other-installation/private.zip', 'private contents');
        $this->getJson(route('systembackups.index'))->assertOk()->assertJsonCount(1)->assertJsonPath('0.path', 'release-test/backup.zip');
        $this->get(route('systembackups.download', ['disk' => 'backup-test', 'path' => 'release-test/backup.zip']))
            ->assertOk()->assertHeader('Content-Type', 'application/zip')->assertStreamedContent('fixture backup contents');
        $this->deleteJson(route('systembackups.destroy'), ['disk' => 'backup-test', 'path' => 'other-installation/private.zip'])->assertNotFound();
        Cache::put('backup-statuses', ['stale'], 60);
        $this->delete(route('systembackups.destroy'), ['disk' => 'backup-test', 'path' => 'release-test/backup.zip'])->assertRedirect();
        $disk->assertMissing('release-test/backup.zip');
        $disk->assertExists('other-installation/private.zip');
        $this->assertFalse(Cache::has('backup-statuses'));
        $this->getJson(route('systembackups.index'))->assertOk()->assertExactJson([]);
    }

    public function test_cleanup_uses_installed_package_configuration_and_refreshes_cached_results(): void
    {
        $this->administrator();
        Storage::disk('backup-test')->put('release-test/retained.zip', 'newest backup');
        Cache::put('backups-backup-test', ['stale'], 60);
        Cache::put('backup-statuses', ['stale'], 60);
        $this->post(route('systembackups.clean'))->assertRedirect()->assertSessionHasNoErrors();
        Storage::disk('backup-test')->assertExists('release-test/retained.zip');
        $this->assertFalse(Cache::has('backups-backup-test'));
        $this->assertFalse(Cache::has('backup-statuses'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($user);

        return $user;
    }
}
