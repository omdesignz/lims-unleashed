<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Tasks\Backup\BackupJobFactory;

class CreateBackup implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly string $option = '')
    {
        // Zipping every stored file outlasts the ordinary workers' time limit.
        if (config('queue.default') === 'redis') {
            $this->onConnection('redis-long');
        }
    }

    public function handle(): void
    {
        $job = BackupJobFactory::createFromConfig(Config::fromArray(config('backup')));

        if ($this->option === 'only-db') {
            $job->dontBackupFilesystem();
        } elseif ($this->option === 'only-files') {
            $job->dontBackupDatabases();
        }

        if ($this->option !== '') {
            $job->setFilename($this->option.'-'.now()->format('Y-m-d-H-i-s').'.zip');
        }

        $job->run();
    }
}
