<?php

namespace Tests\Feature;

use App\Models\Formula;
use App\Models\Parameter;
use App\Models\ParameterProfile;
use App\Models\Permission;
use App\Models\Profile;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccessAndFormulaMaintenanceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($admin);
    }

    public function test_an_unused_role_is_deleted_and_one_in_use_is_kept(): void
    {
        $free = Role::query()->create(['name' => 'livre-'.Str::random(6), 'guard_name' => 'web']);
        $held = Role::query()->create(['name' => 'ocupada-'.Str::random(6), 'label' => 'Ocupada', 'guard_name' => 'web']);
        User::factory()->create()->assignRole($held);

        $this->post(route('roles.destroy'), ['recordIds' => [$free->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($free);

        $this->post(route('roles.destroy'), ['recordIds' => [$held->id]])
            ->assertSessionHasErrors(['recordIds' => 'A função “Ocupada” está atribuída a contas. Retire-a dessas contas antes de a eliminar.']);
        $this->assertModelExists($held);
    }

    public function test_the_administrator_role_can_neither_be_deleted_nor_renamed(): void
    {
        $role = Role::findByName('admin', 'web');

        $this->post(route('roles.destroy'), ['recordIds' => [$role->id]])->assertSessionHasErrors('recordIds');
        $this->put(route('roles.update', $role->id), ['name' => 'chefe', 'guard_name' => 'web', 'permissions' => []])->assertSessionHasErrors('name');

        $this->assertSame('admin', $role->fresh()->name);
    }

    public function test_a_refused_role_keeps_the_others_in_the_same_selection(): void
    {
        $free = Role::query()->create(['name' => 'livre-'.Str::random(6), 'guard_name' => 'web']);

        $this->post(route('roles.destroy'), ['recordIds' => [$free->id, Role::findByName('admin', 'web')->id]])->assertSessionHasErrors('recordIds');

        $this->assertModelExists($free);
    }

    public function test_only_a_permission_nobody_depends_on_is_deleted(): void
    {
        $free = Permission::query()->create(['name' => 'livre_'.Str::random(6), 'guard_name' => 'web']);
        $granted = Permission::query()->create(['name' => 'dada_'.Str::random(6), 'guard_name' => 'web']);
        Role::query()->create(['name' => 'tecnica-'.Str::random(6), 'guard_name' => 'web'])->givePermissionTo($granted);
        $system = Permission::findOrCreate('view_samples', 'web');

        $this->post(route('permissions.destroy'), ['recordIds' => [$free->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertModelMissing($free);

        foreach ([$granted, $system] as $needed) {
            $this->post(route('permissions.destroy'), ['recordIds' => [$needed->id]])->assertSessionHasErrors('recordIds');
            $this->assertModelExists($needed);
        }
    }

    public function test_a_formula_is_archived_only_when_no_parameter_or_profile_uses_it(): void
    {
        $formula = Formula::query()->create(['name' => 'Cinzas '.Str::random(6), 'code' => Str::random(8), 'expression' => 'a / b']);
        $parameter = Parameter::query()->create(['name' => 'Cinzas', 'code' => Str::random(8), 'formula_id' => $formula->id]);
        $archive = fn () => $this->get(route('formulas.destroy', ['recordIds' => [$formula->id]]));

        $archive()->assertSessionHasErrors('recordIds');
        $this->assertNotSoftDeleted($formula);

        $parameter->update(['formula_id' => null]);
        $profile = Profile::query()->create(['name' => 'Farinhas '.Str::random(6), 'code' => Str::random(8)]);
        $profile->parameters()->attach($parameter->id, ['formula_id' => $formula->id]);
        $archive()->assertSessionHasErrors('recordIds');
        $this->assertNotSoftDeleted($formula);

        ParameterProfile::query()->where('formula_id', $formula->id)->update(['formula_id' => null]);
        $archive()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($formula);
        $this->assertNotContains($formula->id, collect($this->getJson(route('formulas.getFormula', ['q' => $formula->name]))->json())->pluck('id'));

        $this->get(route('formulas.restore', ['recordIds' => [$formula->id]]))->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($formula);
    }

    public function test_a_malformed_formula_is_refused_with_messages(): void
    {
        $this->post(route('formulas.store'), ['name' => ['x'], 'code' => ['x'], 'expression' => ['x'], 'formula_expression' => ['x'], 'variables' => 'x'])
            ->assertSessionHasErrors(['name', 'code', 'expression', 'variables']);
    }

    public function test_a_variable_needs_a_number_and_a_current_formula(): void
    {
        $formula = Formula::query()->create(['name' => 'Humidade '.Str::random(6), 'expression' => 'a']);
        $formula->delete();

        $this->post(route('variables.store'), ['name' => 'factor', 'value' => 'muito', 'formula_id' => $formula->id])
            ->assertSessionHasErrors(['value', 'formula_id']);
    }
}
