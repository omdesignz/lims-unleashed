<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccountMaintenanceTest extends TestCase
{
    use DatabaseTransactions;

    private const PASSWORD = 'Actual-Senha-2026!';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        $this->user = User::factory()->create(['is_active' => true, 'password' => Hash::make(self::PASSWORD), 'email_verified_at' => now()]);
        $this->actingAs($this->user);
    }

    public function test_the_profile_keeps_a_new_name_address_and_photograph(): void
    {
        Notification::fake();

        $this->put(route('user-profile-information.update'), ['name' => 'Ana Bento', 'email' => $this->user->email])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Ana Bento', $this->user->refresh()->name);
        $this->assertNotNull($this->user->email_verified_at);

        $this->put(route('user-profile-information.update'), [
            'name' => 'Ana Bento', 'email' => 'ana.'.$this->user->id.'@example.test', 'photo' => UploadedFile::fake()->image('ana.webp', 40, 40),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('ana.'.$this->user->id.'@example.test', $this->user->refresh()->email);
        $this->assertNull($this->user->email_verified_at, 'A new address must be confirmed.');
        Notification::assertSentTo($this->user, VerifyEmail::class);
        $this->assertCount(1, $this->user->getMedia('avatar'));
    }

    public function test_a_document_is_refused_as_a_photograph(): void
    {
        $this->put(route('user-profile-information.update'), [
            'name' => $this->user->name, 'email' => $this->user->email, 'photo' => UploadedFile::fake()->create('cv.pdf', 4, 'application/pdf'),
        ])->assertSessionHasErrors('photo', null, 'updateProfileInformation');

        $this->assertCount(0, $this->user->getMedia('avatar'));
    }

    public function test_the_password_changes_only_with_the_current_one(): void
    {
        $next = ['password' => 'Outra-Senha-2027!', 'password_confirmation' => 'Outra-Senha-2027!'];

        $this->put(route('user-password.update'), ['current_password' => 'errada', ...$next])->assertSessionHasErrors('current_password', null, 'updatePassword');
        $this->put(route('user-password.update'), ['current_password' => self::PASSWORD, ...$next])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('Outra-Senha-2027!', $this->user->refresh()->password));
    }

    public function test_two_factor_is_enabled_confirmed_renewed_and_disabled(): void
    {
        $this->post(route('password.confirm.store'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
        $this->post(route('password.confirm.store'), ['password' => self::PASSWORD])->assertRedirect()->assertSessionHasNoErrors();

        $this->post(route('two-factor.enable'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertStringContainsString('<svg', $this->getJson(route('two-factor.qr-code'))->assertOk()->json('svg'));
        $this->post(route('two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors();
        $this->assertNull($this->user->refresh()->two_factor_confirmed_at);

        $code = app(Google2FA::class)->getCurrentOtp($this->getJson(route('two-factor.secret-key'))->assertOk()->json('secretKey'));
        $this->post(route('two-factor.confirm'), ['code' => $code])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($this->user->refresh()->two_factor_confirmed_at);

        $before = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
        $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertOk();
        $after = $this->getJson(route('two-factor.recovery-codes'))->assertOk()->json();
        $this->assertCount(8, $after);
        $this->assertEmpty(array_intersect($before, $after));

        $this->delete(route('two-factor.disable'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->user->refresh()->two_factor_secret);
    }

    public function test_access_tokens_are_issued_limited_and_revoked(): void
    {
        $this->post(route('api-tokens.store'), ['name' => 'Balança', 'permissions' => ['read', 'create']])->assertRedirect()->assertSessionHas('plainTextToken');
        $token = $this->user->tokens()->sole();

        $this->put(route('api-tokens.update', $token->id), ['permissions' => ['read']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['read'], $token->refresh()->abilities);

        $this->actingAs(User::factory()->create(['is_active' => true]))->delete(route('api-tokens.destroy', $token->id));
        $this->assertModelExists($token);
        $this->actingAs($this->user)->delete(route('api-tokens.destroy', $token->id))->assertRedirect();
        $this->assertModelMissing($token);
    }

    public function test_other_sessions_end_only_with_the_password(): void
    {
        $this->delete(route('other-browser-sessions.destroy'), ['password' => 'errada'])->assertSessionHasErrors('password');
        $this->delete(route('other-browser-sessions.destroy'), ['password' => self::PASSWORD])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_the_theme_signature_and_header_image_are_kept(): void
    {
        $this->patchJson(route('user.theme.update'), ['theme' => 'dark'])->assertOk()->assertJson(['theme' => 'dark']);
        $this->patchJson(route('user.theme.update'), ['theme' => 'azul'])->assertUnprocessable();
        $this->assertSame('dark', $this->user->refresh()->theme);
        $this->actingAs($this->user, 'sanctum')->patchJson('/api/user/theme', ['theme' => 'light'])->assertOk()->assertJson(['theme' => 'light']);
        $this->assertSame('light', $this->user->refresh()->theme);
        $this->actingAs($this->user, 'web');

        $this->post(route('users.setsignature'), ['signature' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(1, $this->user->refresh()->getMedia('signature'));
        $this->delete(route('users.unsetsignature'))->assertRedirect();
        $this->assertCount(0, $this->user->refresh()->getMedia('signature'));

        $this->post(route('users.setDashboardHeader'), ['photo' => UploadedFile::fake()->image('faixa.webp', 1300, 420)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(1, $this->user->refresh()->getMedia('dashboard_header_image'));
    }
}
