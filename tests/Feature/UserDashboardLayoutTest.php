<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class UserDashboardLayoutTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedUser(): User
    {
        return User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
    }

    public function test_a_person_saves_the_order_of_a_dashboard(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => ['queue', 'flow', 'stock']])
            ->assertOk()
            ->assertExactJson(['dashboard' => 'today', 'order' => ['queue', 'flow', 'stock']]);

        $this->assertSame(['today' => ['queue', 'flow', 'stock']], $user->refresh()->dashboard_layouts);
    }

    public function test_saving_one_dashboard_keeps_the_others(): void
    {
        $user = $this->verifiedUser();
        $user->update(['dashboard_layouts' => ['maintenance' => ['cost', 'tasks']]]);

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => ['stock', 'queue']])
            ->assertOk();

        $this->assertSame(['maintenance' => ['cost', 'tasks'], 'today' => ['stock', 'queue']], $user->refresh()->dashboard_layouts);
    }

    public function test_a_layout_only_lists_blocks_the_dashboard_has(): void
    {
        $user = $this->verifiedUser();

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => ['queue', 'cost']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order.1');

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => ['queue', 'queue']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order.0');

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->actingAs($user)
            ->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => 'queue'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertNull($user->refresh()->dashboard_layouts);
    }

    public function test_an_unknown_dashboard_is_not_found(): void
    {
        $this->actingAs($this->verifiedUser())
            ->putJson('/user/dashboard-layouts/settings', ['order' => ['queue']])
            ->assertNotFound();
    }

    public function test_resetting_forgets_only_that_dashboard(): void
    {
        $user = $this->verifiedUser();
        $user->update(['dashboard_layouts' => ['today' => ['queue', 'flow'], 'maintenance' => ['cost']]]);

        $this->actingAs($user)
            ->deleteJson(route('user.dashboard-layouts.destroy', 'today'))
            ->assertOk()
            ->assertExactJson(['dashboard' => 'today', 'order' => null]);

        $this->assertSame(['maintenance' => ['cost']], $user->refresh()->dashboard_layouts);

        $this->actingAs($user)->deleteJson(route('user.dashboard-layouts.destroy', 'maintenance'))->assertOk();

        $this->assertNull($user->refresh()->dashboard_layouts);
    }

    public function test_guests_cannot_save_a_layout(): void
    {
        $this->putJson(route('user.dashboard-layouts.update', 'today'), ['order' => ['queue']])->assertUnauthorized();
    }

    public function test_the_saved_layouts_reach_every_page(): void
    {
        $user = $this->verifiedUser();
        $user->update(['dashboard_layouts' => ['today' => ['queue', 'flow', 'stock']]]);

        $response = $this->actingAs($user)->get(route('users.profile'));

        $response->assertOk();
        $this->assertSame(['queue', 'flow', 'stock'], data_get($response->viewData('page'), 'props.auth.user.dashboard_layouts.today'));
    }
}
