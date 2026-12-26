<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\PortalPasswordResetNotification;
use App\Settings\GeneralSettings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    public static function accounts(): array
    {
        return ['staff' => [false], 'customer site' => [true]];
    }

    #[DataProvider('accounts')]
    public function test_recovery_from_the_delivered_link_returns_to_the_right_login(bool $portal): void
    {
        Notification::fake();
        $email = 'qa+'.Str::uuid().'@example.test';
        $staff = User::factory()->create(['is_active' => true, 'email' => $email]);
        $site = Warehouse::query()->create([
            'name' => 'Filial de formação', 'customer_id' => Customer::create(['name' => 'Entidade de formação'])->id,
            'email' => $email, 'email_verified_at' => now(), 'password' => Hash::make(Str::random(24)),
        ]);
        $account = $portal ? $site : $staff;
        $other = $portal ? $staff : $site;
        $prefix = $portal ? 'portal.' : '';
        $component = $portal ? 'PortalAuth/' : 'Auth/';
        $notification = $portal ? PortalPasswordResetNotification::class : ResetPassword::class;
        $request = route($prefix.'password.request');

        $this->from($request)->post(route($prefix.'password.email'), ['email' => $email])
            ->assertRedirect($request)->assertSessionHasNoErrors()->assertSessionHas('status');
        Notification::assertSentToTimes($account, $notification, 1);
        Notification::assertNotSentTo($other, $notification);
        $this->get($request)->assertInertia(fn (Assert $page) => $page
            ->component($component.'ForgotPassword')->where('status', __('passwords.sent')));

        $url = Notification::sent($account, $notification)->sole()->toMail($account)->actionUrl;
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component($component.'ResetPassword')->where('token', $token)->where('email', $email));
        $this->assertSame('users', config('fortify.passwords'));
        $this->assertSame('web', config('fortify.guard'));

        $password = 'Lab-'.Str::random(22).'1!';
        $payload = compact('email', 'token', 'password') + ['password_confirmation' => $password];
        $this->from($url)->post(route($prefix.'password.update'), array_replace($payload, ['password_confirmation' => '']))
            ->assertSessionHasErrors('password');
        $this->assertSame($account->password, $account->fresh()->password);
        $this->post(route($prefix.'password.update'), $payload)->assertSessionHasNoErrors()
            ->assertRedirect(route($prefix.'login'))->assertSessionHas('status');
        $this->get(route($prefix.'login'))->assertInertia(fn (Assert $page) => $page
            ->component($component.'Login')->where('status', __('passwords.reset')));
        $this->assertTrue(Hash::check($password, $account->fresh()->password));
        $this->assertSame($other->password, $other->fresh()->password);
        $this->assertGuest('web');
        $this->assertGuest('portal');
        $this->post(route($prefix.'password.update'), $payload)->assertSessionHasErrors('email');
    }

    #[DataProvider('accounts')]
    public function test_malformed_email_is_rejected_without_sending_a_link(bool $portal): void
    {
        Notification::fake();
        $this->postJson(route($portal ? 'portal.password.email' : 'password.email'), ['email' => 'sem endereco'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        Notification::assertNothingSent();
    }

    public function test_account_messages_are_portuguese_and_carry_the_configured_name(): void
    {
        config(['app.name' => 'Nome técnico']);
        app(GeneralSettings::class)->fill(['app_name' => 'Laboratório Aurora', 'app_mail_signature_name' => null]);
        $staff = User::factory()->create(['is_active' => true]);

        $reset = (new ResetPassword('codigo'))->toMail($staff);
        $verify = (new VerifyEmail)->toMail($staff);

        $this->assertSame('Redefinir a palavra-passe', $reset->subject);
        $this->assertSame('Confirme o seu endereço de correio electrónico', $verify->subject);
        foreach ([$reset, $verify] as $message) {
            $html = html_entity_decode((string) $message->render());
            $this->assertStringContainsString('Laboratório Aurora', $html);
            $this->assertStringNotContainsString('Nome técnico', $html);
            $this->assertStringContainsString('Olá!', $html);
        }
    }
}
