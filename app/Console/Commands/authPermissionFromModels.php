<?php

namespace App\Console\Commands;

use App\Support\PermissionCatalogue;
use Illuminate\Console\Command;

class authPermissionFromModels extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'auth:permission-from-models';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Criar permissões de autorização para os modelos predefinidos';

    /**
     * Execute the console command.
     */
    public function handle(PermissionCatalogue $catalogue): int
    {
        $added = $catalogue->register();

        $this->info(trans('gestlab.console.auth_permission_from_models.permissions_successfully_created'));
        $this->line(trans('gestlab.console.auth_permission_from_models.permissions_added', ['count' => $added]));

        if ($catalogue->giveAllToAdministrators()) {
            $this->info(trans('gestlab.console.auth_permission_from_models.admin_permissions_successfully_updated'));
        }

        return self::SUCCESS;
    }
}
