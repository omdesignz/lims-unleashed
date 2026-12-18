<?php

namespace Tests\Feature;

use App\Models\NotificationPreference;
use App\Models\Role;
use App\Models\User;
use App\Support\NotificationChannelResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NotificationPreferenceTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_user_can_open_and_update_notification_preferences(): void
    {
        $user = $this->verifiedAdmin();

        $this->actingAs($user)
            ->get(route('notification-preferences.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Profile/NotificationPreferences')
                ->has('preferences', 8));

        $this->actingAs($user)
            ->put(route('notification-preferences.update'), [
                'preferences' => [[
                    'category' => 'laboratory',
                    'database_enabled' => true,
                    'broadcast_enabled' => false,
                    'mail_enabled' => false,
                    'quiet_hours_start' => '20:00',
                    'quiet_hours_end' => '06:00',
                    'timezone' => 'Africa/Luanda',
                ]],
            ])
            ->assertRedirect()
            ->assertSessionHas('toast.variant', 'success');

        $this->assertDatabaseHas('notification_preferences', [
            'user_id' => $user->id,
            'category' => 'laboratory',
            'broadcast_enabled' => false,
            'mail_enabled' => false,
        ]);
    }

    public function test_a_partial_quiet_period_or_repeated_area_rejects_the_whole_update(): void
    {
        $user = $this->verifiedAdmin();
        $preference = [
            'category' => 'quality',
            'database_enabled' => true,
            'broadcast_enabled' => true,
            'mail_enabled' => false,
            'timezone' => 'Africa/Luanda',
        ];

        $this->actingAs($user)->put(route('notification-preferences.update'), [
            'preferences' => [
                $preference,
                $preference + ['quiet_hours_end' => '07:00'],
                ['category' => 'trade', 'quiet_hours_start' => '23:00'] + $preference,
                ['category' => 'inventory', 'quiet_hours_start' => '25:00', 'quiet_hours_end' => '06:00'] + $preference,
            ],
        ])->assertSessionHasErrors([
            'preferences.0.category', 'preferences.1.category', 'preferences.1.quiet_hours_start',
            'preferences.2.quiet_hours_end', 'preferences.3.quiet_hours_start',
        ]);

        $this->assertDatabaseMissing('notification_preferences', ['user_id' => $user->id]);
    }

    public function test_clearing_quiet_hours_preserves_other_users_and_unspecified_categories(): void
    {
        $user = $this->verifiedAdmin();
        $other = $this->verifiedAdmin();
        $preference = [
            'category' => 'laboratory',
            'database_enabled' => true,
            'broadcast_enabled' => true,
            'mail_enabled' => false,
            'timezone' => 'Africa/Luanda',
            'quiet_hours_start' => '22:00',
            'quiet_hours_end' => '05:00',
        ];

        $this->actingAs($user)->put(route('notification-preferences.update'), [
            'preferences' => [$preference, ['category' => 'quality'] + $preference],
        ])->assertSessionHasNoErrors();

        $this->put(route('notification-preferences.update'), [
            'preferences' => [[
                'user_id' => $other->id,
                'quiet_hours_start' => null,
                'quiet_hours_end' => null,
                'mail_enabled' => true,
            ] + $preference],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('notification_preferences', ['user_id' => $other->id]);
        $this->assertSame(2, $user->notificationPreferences()->count());
        $this->get(route('notification-preferences.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('preferences.0.mail_enabled', true)
            ->where('preferences.0.quiet_hours_start', null)
            ->where('preferences.0.quiet_hours_end', null)
            ->where('preferences.2.quiet_hours_start', '22:00')
            ->where('preferences.2.quiet_hours_end', '05:00'));
    }

    public function test_channel_resolver_honors_opt_outs_and_quiet_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-15 22:30:00', 'Africa/Luanda'));
        $user = $this->verifiedAdmin();
        NotificationPreference::query()->updateOrCreate([
            'user_id' => $user->id,
            'category' => 'inventory',
        ], [
            'database_enabled' => true,
            'broadcast_enabled' => true,
            'mail_enabled' => true,
            'quiet_hours_start' => '20:00',
            'quiet_hours_end' => '06:00',
            'timezone' => 'Africa/Luanda',
        ]);

        $channels = app(NotificationChannelResolver::class)->resolve(
            $user,
            'inventory',
            'normal',
            ['database', 'broadcast', 'mail']
        );

        $this->assertSame(['database'], $channels);
    }

    public function test_urgent_alerts_bypass_quiet_hours(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-15 22:30:00', 'Africa/Luanda'));
        $user = $this->verifiedAdmin();
        NotificationPreference::query()->updateOrCreate([
            'user_id' => $user->id,
            'category' => 'quality',
        ], [
            'database_enabled' => false,
            'broadcast_enabled' => false,
            'mail_enabled' => false,
            'quiet_hours_start' => '20:00',
            'quiet_hours_end' => '06:00',
            'timezone' => 'Africa/Luanda',
        ]);

        $channels = app(NotificationChannelResolver::class)->resolve(
            $user,
            'quality',
            'urgent',
            ['database', 'broadcast', 'mail']
        );

        $this->assertSame(['database', 'broadcast', 'mail'], $channels);
    }

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        return $admin;
    }
}
