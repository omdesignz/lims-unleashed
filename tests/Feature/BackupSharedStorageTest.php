<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Backup\Tasks\Backup\FileSelection;
use Tests\TestCase;

class BackupSharedStorageTest extends TestCase
{
    #[DataProvider('storageLayouts')]
    public function test_backup_includes_uploads_once_without_following_unrelated_links(bool $shared): void
    {
        $originalBase = base_path();
        $originalStorage = storage_path();
        $directory = sys_get_temp_dir().'/lims-backup-layout-'.bin2hex(random_bytes(12));
        $release = $directory.'/release';
        $storage = $shared ? $directory.'/shared/storage' : $release.'/storage';
        $filesystem = new Filesystem;
        $filesystem->makeDirectory($storage.'/app/private', 0700, true);
        $filesystem->makeDirectory($release.'/vendor', 0700, true, true);
        $filesystem->makeDirectory($directory.'/unrelated', 0700, true);
        file_put_contents($storage.'/app/private/evidence.txt', 'retained laboratory evidence');
        file_put_contents($release.'/vendor/excluded.txt', 'reinstallable dependency');
        file_put_contents($directory.'/unrelated/private.txt', 'not application storage');
        symlink($directory.'/unrelated', $release.'/unrelated-link');
        if ($shared) {
            symlink($storage, $release.'/storage');
        }

        try {
            $this->app->setBasePath($release);
            $this->app->useStoragePath($release.'/storage');
            $configuration = require $originalBase.'/config/backup.php';
            $source = $configuration['backup']['source']['files'];
            $selection = FileSelection::create($source['include'])
                ->excludeFilesFrom($source['exclude'])
                ->shouldFollowLinks($source['follow_links'])
                ->shouldIgnoreUnreadableDirs($source['ignore_unreadable_directories']);
            $files = array_values(array_filter(iterator_to_array($selection->selectedFiles()), 'is_file'));
            $resolved = array_map('realpath', $files);
            $upload = realpath($storage.'/app/private/evidence.txt');
            $this->assertContains($upload, $resolved);
            $this->assertSame(1, count(array_filter($resolved, fn (string $path): bool => $path === $upload)));
            $this->assertNotContains(realpath($release.'/vendor/excluded.txt'), $resolved);
            $this->assertNotContains(realpath($directory.'/unrelated/private.txt'), $resolved);
        } finally {
            $this->app->setBasePath($originalBase);
            $this->app->useStoragePath($originalStorage);
            unlink($release.'/unrelated-link');
            if ($shared) {
                unlink($release.'/storage');
            }
            $filesystem->deleteDirectory($directory);
        }
    }

    /** @return array<string, array{bool}> */
    public static function storageLayouts(): array
    {
        return ['standard' => [false], 'forge shared storage' => [true]];
    }
}
