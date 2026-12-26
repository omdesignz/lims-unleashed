<?php

namespace Tests\Feature;

use App\Jobs\CheckProficiencyTestDeadlines;
use App\Jobs\CheckSupplierAssessmentDeadlines;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ConsoleScheduleTest extends TestCase
{
    public function test_production_operations_commands_are_registered_in_schedule(): void
    {
        $events = app(Schedule::class)->events();
        $commands = collect($events)
            ->map(fn ($event) => trim((string) ($event->description ?? $event->command)))
            ->filter()
            ->values();

        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, 'horizon:snapshot')));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, 'backup:clean')));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, 'backup:run')));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, 'backup:monitor')));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, 'cleanup:old-zips')));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, CheckSupplierAssessmentDeadlines::class)));
        $this->assertTrue($commands->contains(fn (?string $command) => str_contains((string) $command, CheckProficiencyTestDeadlines::class)));
    }

    public function test_a_queue_worker_starts_well_within_its_memory_limit(): void
    {
        // Looking for settings classes loads every class it passes, so it must not walk the whole application.
        $this->assertSame([app_path('Settings')], config('settings.auto_discover_settings'));

        $started = Process::path(base_path())->run([PHP_BINARY, '-d', 'memory_limit=1G', '-r', 'require "vendor/autoload.php";
            (require "bootstrap/app.php")->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
            echo (int) (memory_get_usage(true) / 1048576);'])->throw();

        $this->assertLessThan(config('horizon.defaults.supervisor-1.memory') - 16, (int) $started->output());
        $this->assertLessThan(config('horizon.memory_limit') - 16, (int) $started->output());
        // PHP usually stops at 128 MB: a worker has to retire before that, not die in the middle of a job.
        $this->assertLessThan(128, config('horizon.defaults.supervisor-1.memory'));
    }

    public function test_old_zip_files_are_removed_and_recent_ones_kept(): void
    {
        $root = sys_get_temp_dir().'/zip-cleanup-'.uniqid();
        File::ensureDirectoryExists($root.'/app/public');
        $original = storage_path();
        $this->app->useStoragePath($root);

        try {
            File::put($old = storage_path('app/public/old.zip'), 'x');
            File::put($recent = storage_path('app/public/recent.zip'), 'x');
            File::put($other = storage_path('app/public/old.pdf'), 'x');
            touch($old, now()->subDays(9)->timestamp);
            touch($other, now()->subDays(9)->timestamp);

            $this->artisan('zip:cleanup')->assertSuccessful();

            $this->assertFileDoesNotExist($old);
            $this->assertFileExists($recent);
            $this->assertFileExists($other);
        } finally {
            $this->app->useStoragePath($original);
            File::deleteDirectory($root);
        }
    }
}
