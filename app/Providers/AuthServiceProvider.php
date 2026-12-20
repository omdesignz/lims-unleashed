<?php

namespace App\Providers;

use App\Models\User;
use App\Services\InventoryCatalogueAccess;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The model to policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        // 'App\Models\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        //

        Gate::before(function ($user, $ability) {
            return $user->hasRole('admin') ? true : null;
        });

        // Whoever reads some of the inventory: its stock, its materials or its equipment.
        Gate::define('readSomeInventory', fn (User $user): bool => $user->can('view_inventory')
            || app(InventoryCatalogueAccess::class)->any($user, 'view'));

        // Asking for stock is open to the bench as well as to purchasing.
        Gate::define('requestStock', fn (User $user): bool => $user->can('view_iorders') || $user->can('readSomeInventory'));
    }
}
