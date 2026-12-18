<?php

namespace App\Http\Controllers;

use App\Jobs\CreateBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Backup\BackupDestination\Backup;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\BackupDestination\BackupDestinationFactory;
use Spatie\Backup\Config\Config;
use Spatie\Backup\Config\MonitoredBackupsConfig;
use Spatie\Backup\Helpers\Format;
use Spatie\Backup\Tasks\Cleanup\CleanupJob;
use Spatie\Backup\Tasks\Cleanup\CleanupStrategy;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatus;
use Spatie\Backup\Tasks\Monitor\BackupDestinationStatusFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SystemBackupController extends Controller
{
    public function backups(Request $request): Response
    {
        $disk = $this->selectedDisk($request);

        return Inertia::render('Backups/Index', [
            'canManage' => $request->user()->can('edit_settings'),
            'monitor' => [
                'disk' => $disk,
                'disks' => config('backup.backup.destination.disks'),
                'name' => config('backup.backup.name'),
                'statuses' => $this->statuses(),
                'files' => $disk === null ? [] : $this->files($disk),
                'checkedAt' => now()->toIso8601String(),
            ],
        ]);
    }

    /** @return list<array{name:string,disk:string,reachable:bool,healthy:bool,amount:int,newest:string,usedStorage:string}> */
    public function statuses(): array
    {
        return Cache::remember('backup-statuses', now()->addSeconds(4), function (): array {
            $config = MonitoredBackupsConfig::fromArray(config('backup.monitor_backups'));

            return BackupDestinationStatusFactory::createForMonitorConfig($config)
                ->map(function (BackupDestinationStatus $status): array {
                    $destination = $status->backupDestination();

                    return [
                        'name' => $destination->backupName(),
                        'disk' => $destination->diskName(),
                        'reachable' => $destination->isReachable(),
                        'healthy' => $status->isHealthy(),
                        'amount' => $destination->backups()->count(),
                        'newest' => $destination->newestBackup()?->date()->diffForHumans() ?? 'Sem cópias de segurança',
                        'usedStorage' => Format::humanReadableSize($destination->usedStorage()),
                    ];
                })->values()->all();
        });
    }

    public function index(Request $request): array
    {
        $disk = $this->selectedDisk($request);
        abort_if($disk === null, 422, 'Não está configurado nenhum disco de cópias de segurança.');

        return $this->files($disk);
    }

    private function selectedDisk(Request $request): ?string
    {
        $disks = config('backup.backup.destination.disks');
        $input = $request->validate(['disk' => ['nullable', 'string', Rule::in($disks)]]);

        return $input['disk'] ?? $disks[0] ?? null;
    }

    /** @return list<array{path:string,date:string,size:string}> */
    private function files(string $disk): array
    {
        return Cache::remember("backups-{$disk}", now()->addSeconds(4), function () use ($disk): array {
            return BackupDestination::create($disk, config('backup.backup.name'))->backups()
                ->map(fn (Backup $backup): array => [
                    'path' => $backup->path(),
                    'date' => $backup->date()->copy()->timezone('Africa/Luanda')->format('Y-m-d H:i:s'),
                    'size' => Format::humanReadableSize($backup->sizeInBytes()),
                ])->values()->all();
        });
    }

    public function create(Request $request): RedirectResponse
    {
        $validated = $request->validate(['option' => ['nullable', 'string', 'in:only-db,only-files']]);
        abort_unless(config('backup.backup.destination.disks'), 422, 'Configure primeiro um destino.');
        CreateBackup::dispatch($validated['option'] ?? '');

        return back()->with('toast', [
            'title' => 'Cópias de segurança',
            'message' => config('queue.default') === 'sync' ? 'Cópia concluída.' : 'Pedido de cópia enviado para a fila de execução.',
        ]);
    }

    private function archive(Request $request): Backup
    {
        $input = $request->validate([
            'disk' => ['required', 'string', Rule::in(config('backup.backup.destination.disks'))],
            'path' => ['required', 'string', 'ends_with:.zip'],
        ]);
        $backup = BackupDestination::create($input['disk'], config('backup.backup.name'))->backups()
            ->first(fn (Backup $archive): bool => $archive->path() === $input['path']);
        abort_unless($backup, $request->isMethod('GET') ? 422 : 404, 'Cópia de segurança não encontrada.');

        return $backup;
    }

    public function download(Request $request): StreamedResponse
    {
        $backup = $this->archive($request);

        return response()->streamDownload(function () use ($backup): void {
            $stream = $backup->stream();
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, basename($backup->path()), [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $backup->sizeInBytes(),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function delete(Request $request): RedirectResponse
    {
        $backup = $this->archive($request);
        $backup->delete();
        abort_if($backup->exists(), 503, 'Não foi possível eliminar a cópia de segurança.');
        Cache::forget('backups-'.$request->input('disk'));
        Cache::forget('backup-statuses');

        return back()->with('toast', [
            'title' => 'Cópias de segurança', 'message' => 'Cópia eliminada.',
        ]);
    }

    public function clean(CleanupStrategy $strategy): RedirectResponse
    {
        $destinations = BackupDestinationFactory::createFromArray(Config::fromArray(config('backup')));
        (new CleanupJob($destinations, $strategy))->run();

        return back()->with('toast', [
            'title' => 'Cópias de segurança', 'message' => 'Política de retenção aplicada.',
        ]);
    }
}
