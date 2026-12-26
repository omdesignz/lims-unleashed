<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LaboratoryMaintenanceTest extends TestCase
{
    use DatabaseTransactions;

    public function test_an_administrator_opens_changes_closes_and_reopens_a_laboratory(): void
    {
        $administrator = User::factory()->create(['is_active' => true]);
        $administrator->assignRole(Role::findOrCreate('admin', 'web'));
        $code = 'LAB-'.Str::upper(Str::random(8));
        $this->actingAs($administrator);

        $this->post(route('vap-labs.labs.store'), ['name' => 'Microbiologia', 'code' => $code, 'email' => "{$code}@example.test"])
            ->assertRedirect(route('vap-labs.labs.index'))->assertSessionHasNoErrors();
        $lab = VAPLab::query()->where('code', $code)->sole();
        $this->post(route('vap-labs.labs.store'), ['name' => 'Outro', 'code' => $code])->assertSessionHasErrors('code');

        $this->put(route('vap-labs.labs.update', $lab), ['name' => 'Microbiologia alimentar', 'code' => $code, 'room_no' => 'B12'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('vap-labs.labs.index', ['search' => Str::lower($code)]))
            ->assertInertia(fn (Assert $page) => $page->where('labs.data.0.name', 'Microbiologia alimentar')->where('canManage', true));

        $this->delete(route('vap-labs.labs.destroy', $lab))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($lab);
        $this->get(route('vap-labs.labs.index', ['search' => $code]))->assertInertia(fn (Assert $page) => $page->where('labs.total', 0));
        $this->get(route('vap-labs.labs.index', ['search' => $code, 'status' => 'deleted']))
            ->assertInertia(fn (Assert $page) => $page->where('labs.data.0.id', $lab->id)->where('filters.status', 'deleted'));
        $this->post(route('vap-labs.labs.restore', $lab))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSoftDeleted($lab);
    }

    public function test_staff_without_administration_can_neither_change_nor_close_a_laboratory(): void
    {
        $lab = VAPLab::factory()->create();
        $elsewhere = VAPLab::factory()->create();
        $staff = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $staff->id]);
        $this->actingAs($staff);

        $this->get(route('vap-labs.labs.index'))->assertForbidden();
        $this->get(route('vap-labs.labs.show', $lab))->assertForbidden();

        $staff->givePermissionTo(Permission::findOrCreate('edit_settings', 'web'));
        $this->get(route('vap-labs.labs.show', $lab))
            ->assertInertia(fn (Assert $page) => $page->where('approvalFlows.can_manage', true)->where('canManage', false)->where('stats.staff_count', 1));
        $this->get(route('vap-labs.labs.show', $elsewhere))->assertForbidden();

        $staff->givePermissionTo(Permission::findOrCreate('view_departments', 'web'));
        $this->get(route('vap-labs.labs.index'))->assertInertia(fn (Assert $page) => $page->where('canManage', false));
        $this->get(route('vap-labs.labs.index', ['status' => 'deleted']))->assertInertia(fn (Assert $page) => $page->where('filters.status', 'active'));
        $this->get(route('vap-labs.labs.create'))->assertForbidden();
        $this->get(route('vap-labs.labs.edit', $lab))->assertForbidden();
        $this->post(route('vap-labs.labs.store'), ['name' => 'Intruso', 'code' => 'LAB-X'])->assertForbidden();
        $this->put(route('vap-labs.labs.update', $lab), ['name' => 'Intruso', 'code' => $lab->code])->assertForbidden();
        $this->delete(route('vap-labs.labs.destroy', $lab))->assertForbidden();
        $lab->delete();
        $this->post(route('vap-labs.labs.restore', $lab))->assertForbidden();
        $this->assertSoftDeleted($lab);
    }
}
