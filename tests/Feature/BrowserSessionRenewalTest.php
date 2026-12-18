<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BrowserSessionRenewalTest extends TestCase
{
    use DatabaseTransactions;

    public function test_renewal_needs_an_active_account_on_the_correct_guard(): void
    {
        $this->postJson(route('session.renew'))->assertUnauthorized();
        $this->postJson(route('portal.session.renew'))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => false]))->postJson(route('session.renew'))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_active' => true]))->postJson(route('portal.session.renew'))->assertUnauthorized();
    }

    public function test_renewal_uses_the_server_lifetime_and_keeps_the_current_session(): void
    {
        config(['session.lifetime' => 9]);
        $staff = User::factory()->create(['is_active' => true]);
        $this->actingAs($staff)->withSession(['draft' => 'unsaved']);
        $this->get(route('security'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('auth.session_lifetime', 540));
        $this->postJson(route('session.renew'), ['account_id' => $staff->id, 'lab_id' => null])
            ->assertNoContent()->assertSessionHas('draft', 'unsaved')->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertAuthenticatedAs($staff);
        $this->getJson(route('session.renew'))->assertStatus(405);
    }

    public function test_an_old_tab_cannot_confirm_a_different_account_or_laboratory(): void
    {
        $staff = User::factory()->create(['is_active' => true]);
        $old = VAPLab::factory()->create();
        $active = VAPLab::factory()->create();
        foreach ([$old, $active] as $lab) {
            DB::table('lab_user')->insert(['user_id' => $staff->id, 'lab_id' => $lab->id]);
        }
        $this->actingAs($staff)->withSession(['active_lab_id' => $active->id]);
        $this->postJson(route('session.renew'))->assertUnprocessable()->assertJsonValidationErrors(['account_id', 'lab_id']);
        $this->postJson(route('session.renew'), ['account_id' => $staff->id + 1, 'lab_id' => $active->id])->assertConflict();
        $this->postJson(route('session.renew'), ['account_id' => $staff->id, 'lab_id' => $old->id])->assertConflict();
        $this->postJson(route('session.renew'), ['account_id' => $staff->id, 'lab_id' => $active->id])
            ->assertNoContent()->assertSessionHas('active_lab_id', $active->id);
    }
}
