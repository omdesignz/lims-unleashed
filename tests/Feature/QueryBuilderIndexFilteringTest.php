<?php

namespace Tests\Feature;

use App\Models\ProposalTemplate;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pins how query-string filters and sorts reach an index built with spatie/laravel-query-builder,
 * so a package upgrade cannot silently change which records a listing returns.
 */
class QueryBuilderIndexFilteringTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function listedNames(User $user, array $query): array
    {
        $names = [];

        $this->actingAs($user)
            ->get(route('proposaltemplates.index', $query + ['per_page' => 100]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$names): void {
                $names = collect($page->toArray()['props']['record']['data'])->pluck('name')->all();
            });

        return $names;
    }

    private function seedTemplates(User $owner): void
    {
        ProposalTemplate::query()->delete();
        ProposalTemplate::query()->forceDelete();

        foreach (['Aberta QA', 'Em análise QA', 'Encerrada QA'] as $name) {
            ProposalTemplate::create(['name' => $name, 'content' => 'Texto', 'user_id' => $owner->id]);
        }

        ProposalTemplate::create(['name' => 'Arquivada QA', 'content' => 'Texto', 'user_id' => $owner->id])->delete();
    }

    public function test_partial_filter_returns_only_matching_records(): void
    {
        $admin = $this->verifiedAdmin();
        $this->seedTemplates($admin);

        $this->assertSame(['Encerrada QA'], $this->listedNames($admin, ['filter' => ['name' => 'Encerr']]));
    }

    public function test_custom_global_filter_searches_every_configured_column(): void
    {
        $admin = $this->verifiedAdmin();
        $this->seedTemplates($admin);

        $this->assertEqualsCanonicalizing(['Aberta QA'], $this->listedNames($admin, ['filter' => ['globalFilter' => 'aberta']]));
        $this->assertCount(3, $this->listedNames($admin, ['filter' => ['globalFilter' => 'QA']]));

        ProposalTemplate::query()->where('name', 'Aberta QA')->update(['name' => 'Aberta, Luanda']);
        $this->assertSame(['Aberta, Luanda'], $this->listedNames($admin, ['filter' => ['globalFilter' => 'aberta, lu']]));
    }

    public function test_sorts_follow_the_requested_direction(): void
    {
        $admin = $this->verifiedAdmin();
        $this->seedTemplates($admin);

        $this->assertSame(['Aberta QA', 'Em análise QA', 'Encerrada QA'], $this->listedNames($admin, ['sort' => 'name']));
        $this->assertSame(['Encerrada QA', 'Em análise QA', 'Aberta QA'], $this->listedNames($admin, ['sort' => '-name']));
    }

    public function test_trashed_filter_includes_or_isolates_archived_records(): void
    {
        $admin = $this->verifiedAdmin();
        $this->seedTemplates($admin);

        $this->assertNotContains('Arquivada QA', $this->listedNames($admin, []));
        $this->assertContains('Arquivada QA', $this->listedNames($admin, ['filter' => ['trashed' => 'with']]));
        $this->assertSame(['Arquivada QA'], $this->listedNames($admin, ['filter' => ['trashed' => 'only']]));
    }

    public function test_a_filter_or_sort_that_is_not_allowed_is_refused(): void
    {
        $admin = $this->verifiedAdmin();
        $this->seedTemplates($admin);

        $this->actingAs($admin)
            ->get(route('proposaltemplates.index', ['filter' => ['secret_column' => 'x']]))
            ->assertStatus(400);

        $this->actingAs($admin)
            ->get(route('proposaltemplates.index', ['sort' => 'secret_column']))
            ->assertStatus(400);
    }
}
