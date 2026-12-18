<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class LaboratoryGuideTest extends TestCase
{
    use DatabaseTransactions;

    private User $member;

    private int $labId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = User::factory()->create(['is_active' => true]);
        $this->labId = VAPLab::factory()->create()->id;
        DB::table('lab_user')->insert(['user_id' => $this->member->id, 'lab_id' => $this->labId]);
        $this->actingAs($this->member)->withSession(['active_lab_id' => $this->labId]);
    }

    public function test_first_visit_is_read_only_and_exposes_only_authorized_paths(): void
    {
        $this->get(route('users.guide'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('User/Guide')->where('paths.start', ['laboratory', 'account', 'alerts', 'today'])
            ->has('paths', 1)->where('guide.revision', 0)->where('guide.step', 'laboratory')
            ->where('guide.dismissed', false)->where('coverage', null)->where('setup', null));
        $membershipId = DB::table('lab_user')->where('lab_id', $this->labId)->where('user_id', $this->member->id)->value('id');
        $this->assertDatabaseMissing('laboratory_guide_progress', ['membership_id' => $membershipId]);
    }

    public function test_receiving_and_stock_guides_require_the_access_used_by_their_destination(): void
    {
        foreach (['add_samples', 'view_inventory'] as $name) {
            $this->member->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->missing('paths.samples')->missing('paths.inventory'));

        foreach (['view_samples', 'view_iequipments'] as $name) {
            $this->member->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('paths.samples', ['intake', 'queue'])->where('paths.inventory', ['stock']));
        $this->patch(route('users.guide.update'), [
            'operation' => 'select', 'path' => 'samples', 'step' => 'intake', 'lab_id' => $this->labId, 'revision' => 0,
        ])->assertSessionHasNoErrors();
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.step', 'intake')->where('setup.qualified', false)->has('setup', 1));
        $this->get(route('vap_samples.index'))->assertInertia(fn (Assert $page) => $page->where('intakeDepartments', []));
        $this->get(route('vap-inventory.items.index'))->assertOk();
    }

    public function test_setup_steps_scope_live_checks_to_the_active_lab_and_authorised_destination(): void
    {
        $people = Permission::findOrCreate('view_users', 'web');
        $this->member->givePermissionTo($people);
        $this->member->givePermissionTo(Permission::findOrCreate('view_credit_notes', 'web'));
        $other = VAPLab::factory()->create();
        $second = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        DB::table('lab_user')->insert(['lab_id' => $other->id, 'user_id' => $second->id]);
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('paths.admin', ['team'])->where('paths.commercial', ['credits'])->where('setup', null));
        $change = ['operation' => 'select', 'path' => 'admin', 'revision' => 0, 'lab_id' => $this->labId];
        $this->patchJson(route('users.guide.update'), [...$change, 'step' => 'signing'])->assertUnprocessable();
        $this->patch(route('users.guide.update'), [...$change, 'step' => 'team'])->assertSessionHasNoErrors();
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.step', 'team')->where('setup.active', 1)->where('setup.verified', 1)->has('setup', 2));
        $this->member->revokePermissionTo($people);
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->missing('paths.admin')->where('guide.path', 'start')->where('setup', null));
    }

    public function test_configuration_guide_returns_indicators_without_keys_or_identifying_values(): void
    {
        $this->member->givePermissionTo(Permission::findOrCreate('view_settings', 'web'));
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('paths.admin', ['identity', 'signing', 'recovery'])->where('setup', null));
        foreach (['identity', 'signing', 'recovery'] as $revision => $step) {
            $this->patch(route('users.guide.update'), [
                'operation' => 'select', 'path' => 'admin', 'step' => $step, 'lab_id' => $this->labId, 'revision' => $revision,
            ])->assertSessionHasNoErrors();
            $setup = $this->get(route('users.guide'))->assertOk()->inertiaProps('setup');
            if ($step === 'recovery') {
                $this->assertNull($setup);
            } else {
                $this->assertSame($step === 'identity' ? ['laboratory', 'address', 'director', 'email'] : ['verified'], array_keys($setup));
                foreach ($setup as $flag) {
                    $this->assertIsBool($flag);
                }
            }
        }
    }

    public function test_workbench_counts_unread_topics_across_tracks_and_recalculates_after_access_changes(): void
    {
        $permission = Permission::findOrCreate('view_samples', 'web');
        $this->member->givePermissionTo($permission);
        foreach (['laboratory', 'account', 'alerts', 'today'] as $revision => $step) {
            $this->patch(route('users.guide.update'), [
                'lab_id' => $this->labId, 'revision' => $revision, 'operation' => 'review', 'path' => 'start', 'step' => $step,
            ])->assertRedirectToRoute('users.guide')->assertSessionHasNoErrors();
        }
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.total', 5)->where('guide.read', 4)->where('guide.step', null)->where('guide.dismissed', false)
            ->missing('guide.seen')->missing('paths'));
        $this->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 4, 'operation' => 'review', 'path' => 'samples', 'step' => 'queue',
        ])->assertRedirectToRoute('users.guide')->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.total', 5)->where('guide.read', 5));

        $this->member->revokePermissionTo($permission);
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.total', 4)->where('guide.read', 4)->where('guide.path', 'start')
            ->missing('paths.samples')->missing('guide.seen.samples'));
        $this->member->givePermissionTo($permission);
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.total', 5)->where('guide.read', 5)->where('guide.seen.samples', ['queue']));
    }

    public function test_account_orientation_distinguishes_two_factor_setup_from_confirmation(): void
    {
        $this->member->forceFill(['two_factor_secret' => encrypt('setup'), 'two_factor_confirmed_at' => null])->save();
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('auth.user.two_factor_secret', true)->where('confirmsTwoFactorAuthentication', false));
        $this->member->forceFill(['two_factor_confirmed_at' => now()])->save();
        foreach (['users.guide', 'users.profile'] as $route) {
            $this->get(route($route))->assertInertia(fn (Assert $page) => $page
                ->where('confirmsTwoFactorAuthentication', true));
        }
    }

    public function test_progress_leaves_membership_evidence_unchanged_and_expires_with_membership(): void
    {
        $membership = DB::table('lab_user')->where('lab_id', $this->labId)->where('user_id', $this->member->id);
        $before = (array) $membership->first();
        $this->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 0, 'operation' => 'review', 'path' => 'start', 'step' => 'laboratory',
        ])->assertRedirectToRoute('users.guide');
        $this->assertSame($before, (array) $membership->first());
        $this->assertDatabaseHas('laboratory_guide_progress', ['membership_id' => $before['id']]);
        $membership->delete();
        $this->assertDatabaseMissing('laboratory_guide_progress', ['membership_id' => $before['id']]);
        DB::table('lab_user')->insert(['lab_id' => $this->labId, 'user_id' => $this->member->id]);
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.revision', 0)->where('guide.step', 'laboratory'));
    }

    public function test_guide_return_link_is_local_to_the_page_opened_from_the_guide(): void
    {
        $this->get(route('dashboard', ['guia' => 1]))->assertInertia(fn (Assert $page) => $page
            ->where('fromGuide', true)->where('guide.revision', 0));
        $this->get(route('users.guide', ['guia' => 1]))->assertInertia(fn (Assert $page) => $page->where('fromGuide', false));
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page->where('fromGuide', false));
    }

    public function test_reading_steps_neither_grants_qualifications_nor_creates_evidence(): void
    {
        $this->member->assignRole(Role::findOrCreate('admin', 'web'));
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page->has('paths', 6)->where('guide.total', 30)
            ->where('paths.admin', ['identity', 'team', 'signing', 'recovery', 'templates'])
            ->where('coverage.active_staff', 1)->where('coverage.staff_without_valid_qualification', 1));
        $this->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 0, 'operation' => 'review', 'path' => 'quality', 'step' => 'competence',
        ])->assertRedirectToRoute('users.guide');
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.step', 'equipment')->where('guide.seen.quality', ['competence'])
            ->where('coverage.staff_without_valid_qualification', 1)->where('coverage.equipment_records', 0)
            ->where('coverage.controlled_documents', 0)->where('coverage.responsibility_assignments', 0)
            ->where('coverage.uncertainty_sources', 0));
    }

    public function test_review_resume_revisit_finish_and_restart_affect_only_the_selected_path(): void
    {
        $this->member->assignRole(Role::findOrCreate('admin', 'web'));
        $revision = 0;
        foreach ([
            ['review', 'samples', 'queue', 'intake'],
            ['select', 'start', 'alerts', 'alerts'],
            ['review', 'start', 'alerts', 'laboratory'],
            ['review', 'start', 'alerts', 'laboratory'],
            ['review', 'start', 'laboratory', 'account'],
            ['review', 'start', 'account', 'today'],
            ['review', 'start', 'today', null],
            ['select', 'start', null, null],
            ['restart', 'start', null, 'laboratory'],
        ] as [$operation, $path, $step, $next]) {
            $this->patch(route('users.guide.update'), compact('operation', 'path', 'step', 'revision') + ['lab_id' => $this->labId])
                ->assertRedirectToRoute('users.guide')->assertSessionHasNoErrors();
            $revision++;
            $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
                ->where('guide.step', $next)->where('guide.path', $path)
                ->where('guide.revision', $revision)->where('guide.seen.samples', ['queue']));
        }
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page->where('guide.seen.start', []));
    }

    public function test_pause_hides_only_the_current_members_prompt_and_resume_keeps_progress(): void
    {
        $otherLab = VAPLab::factory()->create();
        $otherUser = User::factory()->create(['is_active' => true]);
        DB::table('lab_user')->insert([
            ['user_id' => $otherUser->id, 'lab_id' => $this->labId],
            ['user_id' => $this->member->id, 'lab_id' => $otherLab->id],
        ]);
        $this->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 0, 'operation' => 'review', 'path' => 'start', 'step' => 'laboratory',
        ])->assertRedirectToRoute('users.guide');
        $this->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 1, 'operation' => 'pause',
        ])->assertRedirectToRoute('dashboard');
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.dismissed', true)->where('guide.step', 'account'));
        $this->withSession(['active_lab_id' => $otherLab->id])->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('guide.revision', 0)->where('guide.dismissed', false));
        $this->actingAs($otherUser)->withSession(['active_lab_id' => $this->labId])->get(route('users.guide'))
            ->assertInertia(fn (Assert $page) => $page->where('guide.revision', 0)->where('guide.seen', []));
        $this->actingAs($this->member)->patch(route('users.guide.update'), [
            'lab_id' => $this->labId, 'revision' => 2, 'operation' => 'select', 'path' => 'start',
        ])->assertRedirectToRoute('users.guide');
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.dismissed', false)->where('guide.step', 'account')->where('guide.seen.start', ['laboratory']));
    }

    public function test_stale_tab_changed_lab_and_unavailable_steps_leave_progress_intact(): void
    {
        $change = ['lab_id' => $this->labId, 'operation' => 'review', 'path' => 'start', 'step' => 'alerts', 'revision' => 0];
        $this->patch(route('users.guide.update'), $change)->assertRedirectToRoute('users.guide');
        foreach ([
            ['revision' => 0], ['lab_id' => VAPLab::factory()->create()->id], ['path' => 'quality', 'step' => 'competence'],
            ['path' => 'start', 'step' => 'orders'], ['step' => null], ['operation' => 'erase'],
        ] as $override) {
            $this->patch(route('users.guide.update'), $override + ['revision' => 1] + $change)
                ->assertSessionHasErrors(array_key_first($override));
        }
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('guide.revision', 1)->where('guide.seen.start', ['alerts']));
    }

    public function test_impersonation_and_missing_membership_cannot_save_progress(): void
    {
        $change = ['lab_id' => $this->labId, 'revision' => 0, 'operation' => 'pause'];
        $this->withSession(['impersonate' => $this->member->id])->get(route('users.guide'))
            ->assertInertia(fn (Assert $page) => $page->where('guide', null));
        $this->patch(route('users.guide.update'), $change)->assertForbidden();
        $this->flushSession();
        $this->actingAs(User::factory()->create(['is_active' => true]))->get(route('users.guide'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('guide', null)->where('coverage', null));
        $this->patch(route('users.guide.update'), $change)->assertForbidden();
    }
}
