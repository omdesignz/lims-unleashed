<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A link the menu shows to someone must open for them: the menu and the page ask for the same permission.
 */
class MenuAccessTest extends TestCase
{
    use DatabaseTransactions;

    public function test_every_menu_link_opens_for_whoever_is_shown_it(): void
    {
        $lab = VAPLab::factory()->create();
        $refused = [];
        $checked = 0;

        foreach ($this->links() as [$title, $route, $parameters, $condition]) {
            foreach ($this->sufficientPermissions($condition) as $permissions) {
                $reader = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
                DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $reader->id]);
                $reader->givePermissionTo(array_map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'), $permissions));
                app(PermissionRegistrar::class)->forgetCachedPermissions();

                $status = $this->actingAs($reader)->withSession(['active_lab_id' => $lab->id])->get(route($route, $parameters))->getStatusCode();
                $checked++;
                if ($status !== 200) {
                    $refused[] = "{$title} ({$route}) with [".implode(', ', $permissions)."] answered {$status}";
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $refused, implode(PHP_EOL, $refused));
    }

    /** @return list<array{string, string, array<string, string>, string}> */
    private function links(): array
    {
        $layout = file_get_contents(resource_path('js/Shared/Layouts/Layout.vue'));
        preg_match_all("/\{ title: '([^']+)', href: route\('([^']+)'(?:, \{ (\w+): '(\w+)' \})?\), show: (.+?)(?:, count: [^}]+)? \},$/m", $layout, $links, PREG_SET_ORDER);

        return array_map(fn (array $link): array => [$link[1], $link[2], $link[3] === '' ? [] : [$link[3] => $link[4]], $link[5]], $links);
    }

    /**
     * Each smallest set of permissions that satisfies the condition the menu writes in JavaScript.
     *
     * @return list<list<string>>
     */
    private function sufficientPermissions(string $condition): array
    {
        if ($condition === "hasRole('admin')") {
            return [];
        }
        if ($condition === 'canUseExportHub.value') {
            preg_match('/const exportHubPermissions = \\[(.+?)\\]\\nconst canUseExportHub = .+?\\|\\| \\[(.+?)\\]/s', file_get_contents(resource_path('js/Shared/Layouts/Layout.vue')), $lists);
            preg_match_all("/'([a-z_]+)'/", $lists[1].$lists[2], $names);

            return array_map(fn (string $name): array => [$name], $names[1]);
        }

        return collect(explode(' || ', $condition))->flatMap(function (string $alternative): array {
            $sets = [[]];
            foreach (explode(' && ', $alternative) as $term) {
                $term = str_replace('canReadCatalogue.value', "hasPermission(['view_iitems', 'view_iequipments'])", $term);
                $term = $term === 'Boolean(activeLab.value)' ? 'true' : $term;
                preg_match_all("/'([a-z_]+)'/", $term, $names);
                $this->assertTrue($term === 'true' || Str::startsWith($term, 'hasPermission('), "Unknown menu condition: {$term}");
                $sets = $term === 'true' ? $sets : collect($sets)->crossJoin($names[1])->map(fn (array $pair): array => [...$pair[0], $pair[1]])->all();
            }

            return $sets;
        })->values()->all();
    }
}
