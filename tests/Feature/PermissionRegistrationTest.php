<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Support\NotificationTemplateCatalog;
use App\Support\PermissionCatalogue;
use Illuminate\Support\Facades\File;
use Tests\IsolatedPostgresTestCase;

class PermissionRegistrationTest extends IsolatedPostgresTestCase
{
    public function test_the_command_registers_what_is_missing_and_keeps_what_people_set(): void
    {
        Permission::query()->whereIn('name', ['view_customers', 'export_customers', 'approve_results'])->delete();
        Permission::create(['name' => 'view_customers', 'guard_name' => 'web', 'label' => 'Consultar a carteira']);
        Permission::create(['name' => 'export_customers', 'guard_name' => 'web']);
        $administrator = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'], ['label' => 'Administração']);

        $this->artisan('auth:permission-from-models')->assertSuccessful();

        $this->assertSame('Consultar a carteira', Permission::findByName('view_customers')->label);
        $this->assertSame('Exportar clientes', Permission::findByName('export_customers')->label);
        $this->assertSame('Validar resultados', Permission::findByName('approve_results')->label);
        $this->assertSame(Permission::query()->where('guard_name', 'web')->count(), $administrator->refresh()->permissions()->count());

        $registered = Permission::query()->count();
        $this->artisan('auth:permission-from-models')->assertSuccessful();
        $this->assertSame($registered, Permission::query()->count());
    }

    public function test_every_permission_the_application_checks_can_be_given_to_a_role(): void
    {
        $this->artisan('auth:permission-from-models')->assertSuccessful();
        $registered = Permission::query()->pluck('name');

        $checked = collect([app_path(), base_path('routes'), resource_path('js')])
            ->flatMap(fn (string $folder): array => File::allFiles($folder))
            ->filter(fn ($file): bool => in_array($file->getExtension(), ['php', 'vue', 'js', 'mjs'], true))
            ->flatMap(function ($file): array {
                preg_match_all('/(?:hasPermission\(|->can\(|->cannot\(|[\'"]can:)\s*[\'"]?([a-z-]+_[a-z_]+)[\'"]/', $file->getContents(), $matches);

                return $matches[1];
            })
            ->merge(collect(app(NotificationTemplateCatalog::class)->definitions())->pluck('audience_permission')->filter())
            ->unique();

        $this->assertGreaterThan(200, $checked->count());
        $this->assertSame([], $checked->diff($registered)->values()->all());
    }

    public function test_every_permission_has_a_translated_label(): void
    {
        $catalogue = app(PermissionCatalogue::class);

        foreach ($catalogue->names() as $name) {
            $this->assertStringNotContainsString('gestlab.', $catalogue->label($name));
            $this->assertStringNotContainsString('_', $catalogue->label($name));
        }
    }

    public function test_removing_one_group_of_permissions_leaves_similar_names_alone(): void
    {
        app(PermissionCatalogue::class)->register(['view_certificates', 'view_import_certificates']);

        $this->artisan('auth:permission', ['name' => 'certificates', '--remove' => true])->assertSuccessful();

        $this->assertDatabaseMissing('permissions', ['name' => 'view_certificates']);
        $this->assertDatabaseHas('permissions', ['name' => 'view_import_certificates']);
    }
}
