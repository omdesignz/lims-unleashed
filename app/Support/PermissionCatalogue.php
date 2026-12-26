<?php

namespace App\Support;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Every permission the application checks, so that each one can be given to a role.
 */
class PermissionCatalogue
{
    /**
     * Permissions that no model's own list of abilities produces.
     *
     * @var list<string>
     */
    private const ADDITIONAL = [
        'view_iequipments',
        'add_iequipments',
        'edit_iequipments',
        'export_iequipments',
        'export_iitems',
        'export_maintenance_tasks',
        'export_proposal_templates',
        'import_proposal_templates',
        'view_settings',
        'edit_settings',
        'export_activity_log',
        'manage_activity_log',
        'export_customers',
        'export_products',
        'export_warehouses',
        'export_parameters',
        'export_profiles',
        'export_matrixes',
        'export_invoices',
        'export_quotes',
        'export_credit_notes',
        'export_receipts',
        'export_contract_guides',
        'export_import_certificates',
        'export_export_certificates',
        'export_quality_certificates',
        'validate_quality_certificates',
        'export_customer_requests',
        'export_occurrences',
        'resolve_non_conformities',
        'verify_non_conformities',
        'close_non_conformities',
        'reopen_non_conformities',
    ];

    /**
     * @return Collection<int, string>
     */
    public function names(): Collection
    {
        return collect(glob(app_path('Models/*.php')) ?: [])
            ->map(fn (string $file): string => 'App\\Models\\'.basename($file, '.php'))
            ->filter(fn (string $model): bool => class_exists($model) && defined($model.'::MENU_NAME') && filled($model::MENU_NAME))
            ->flatMap(fn (string $model): array => array_map(
                fn (string $ability): string => $ability.'_'.$model::MENU_NAME,
                defined($model.'::ABILITIES') ? $model::ABILITIES : config('gestlab.default_abilities'),
            ))
            ->merge(self::ADDITIONAL)
            ->unique()
            ->values();
    }

    /**
     * Words such as PNTs and FAQs keep their capitals.
     */
    public function label(string $name): string
    {
        $subject = 'gestlab.menu.'.Str::after($name, '_');
        $words = Lang::has($subject) ? trans($subject) : str_replace('_', ' ', Str::after($name, '_'));

        return trans('gestlab.actions.'.Str::before($name, '_')).' '.collect(explode(' ', $words))
            ->map(fn (string $word): string => preg_match('/\p{Lu}{2}/u', $word) ? $word : Str::lower($word))
            ->implode(' ');
    }

    /**
     * Adds what is missing and leaves existing permissions, and the labels people gave them, as they are.
     *
     * @param  iterable<string>|null  $names
     * @return int how many permissions were added
     */
    public function register(?iterable $names = null): int
    {
        $added = 0;

        foreach ($names ?? $this->names() as $name) {
            $permission = Permission::query()->firstOrCreate(
                ['name' => $name, 'guard_name' => 'web'],
                ['label' => $this->label($name)],
            );

            if ($permission->wasRecentlyCreated) {
                $added++;
            } elseif (blank($permission->label)) {
                $permission->update(['label' => $this->label($name)]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $added;
    }

    public function giveAllToAdministrators(): bool
    {
        $role = Role::query()->where('name', 'admin')->where('guard_name', 'web')->first();
        $role?->syncPermissions(Permission::query()->where('guard_name', 'web')->get());

        return $role !== null;
    }
}
