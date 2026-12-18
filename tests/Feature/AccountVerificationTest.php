<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\PortalVerifyEmailNotification;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AccountVerificationTest extends TestCase
{
    use DatabaseTransactions;

    public static function accounts(): array
    {
        return [
            'internal' => ['web', '', 'Auth/', 'dashboard'],
            'customer' => ['portal', 'portal.', 'PortalAuth/', 'portal.home'],
        ];
    }

    private function account(string $guard, string $password): User|Warehouse
    {
        $attributes = ['email' => 'qa+'.Str::uuid().'@example.test', 'email_verified_at' => null, 'password' => Hash::make($password)];

        if ($guard === 'web') {
            return User::factory()->create($attributes + ['is_active' => true]);
        }

        $site = new Warehouse([
            'name' => 'Filial de formação', 'customer_id' => Customer::create(['name' => 'Entidade de formação'])->id,
        ]);
        $site->forceFill($attributes)->save();

        return $site;
    }

    #[DataProvider('accounts')]
    public function test_verification_resend_and_delivered_link_complete_in_the_correct_area(string $guard, string $prefix, string $component, string $home): void
    {
        Notification::fake();
        $account = $this->account($guard, Str::random(24));
        $notice = route($prefix.'verification.notice');
        $send = route($prefix.'verification.send');

        $this->actingAs($account, $guard)->get($notice)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component.'VerifyEmail')->where('status', null));
        $this->from($notice)->post($send)->assertRedirect($notice)
            ->assertSessionHas('status', Fortify::VERIFICATION_LINK_SENT);
        $this->get($notice)->assertInertia(fn (Assert $page) => $page->component($component.'VerifyEmail')
            ->where('status', Fortify::VERIFICATION_LINK_SENT));

        $notification = $guard === 'web' ? VerifyEmail::class : PortalVerifyEmailNotification::class;
        $link = Notification::sent($account, $notification)->sole()->toMail($account)->actionUrl;
        $this->assertStringStartsWith($notice.'/', $link);
        $this->get($link)->assertRedirect(route($home, ['verified' => 1]));
        $this->assertTrue($account->refresh()->hasVerifiedEmail());
        $this->get($notice)->assertRedirect(route($home));
        $this->postJson($send)->assertNoContent();
        Notification::assertCount(1);
    }

    #[DataProvider('accounts')]
    public function test_two_factor_challenge_and_feedback_stay_in_the_same_area(string $guard, string $prefix, string $component, string $home): void
    {
        Notification::fake();
        $password = Str::random(24);
        $account = $this->account($guard, $password);
        $account->markEmailAsVerified();
        app(EnableTwoFactorAuthentication::class)($account);
        $account->forceFill(['two_factor_confirmed_at' => now()])->save();
        $recovery = $account->recoveryCodes()[0];
        $challenge = route($prefix.'two-factor.login');

        $this->post(route($prefix.'login.store'), ['email' => $account->email, 'password' => $password])
            ->assertRedirect($challenge);
        $this->assertGuest($guard);
        $other = $guard === 'web' ? 'portal.' : '';
        $this->get(route($other.'two-factor.login'))->assertRedirect(route($other.'login'));
        $this->get($challenge)->assertInertia(fn (Assert $page) => $page->component($component.'TwoFactorChallenge'));
        $this->from($challenge)->post(route($prefix.'two-factor.login.store'), ['recovery_code' => 'invalid'])
            ->assertRedirect($challenge)->assertSessionHasErrors(['recovery_code' => 'O código de recuperação é inválido ou já foi utilizado.']);
        $this->assertGuest($guard);
        $this->from($challenge)->post(route($prefix.'two-factor.login.store'), ['recovery_code' => $recovery])
            ->assertSessionHasNoErrors()->assertRedirect(route($home));
        $this->assertAuthenticatedAs($account, $guard);
        $this->assertNotContains($recovery, $account->refresh()->recoveryCodes());
        app(DisableTwoFactorAuthentication::class)($account);
        $this->assertNull($account->refresh()->two_factor_confirmed_at);
        $this->assertNull($account->two_factor_secret);
        $this->assertNull($account->two_factor_recovery_codes);
    }

    #[DataProvider('accounts')]
    public function test_expired_challenge_returns_to_the_correct_login(string $guard, string $prefix, string $component, string $home): void
    {
        $this->get(route($prefix.'two-factor.login'))->assertRedirect(route($prefix.'login'));
        $this->assertGuest($guard);
    }
}
