<?php

namespace Tests\Feature;

use App\Models\ISOActivityLog;
use App\Models\Permission;
use App\Models\User;
use App\Models\VAPLab;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StaffRegistrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_registration_and_verification_leave_access_with_the_laboratory_administrator(): void
    {
        Notification::fake();
        $lab = VAPLab::factory()->create();
        $form = $this->registration();
        $this->get(route('register'))->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Register')->where('commitment', 'Comprometo-me a cumprir as regras de confidencialidade, imparcialidade e segurança do laboratório.'));
        $this->post(route('register.store'), $form + [
            'is_active' => false, 'lab_id' => $lab->id, 'roles' => ['admin'], 'email_verified_at' => now()->toISOString(),
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('dashboard');
        $newcomer = User::whereEmail($form['email'])->sole();
        $this->assertAuthenticatedAs($newcomer);
        $this->assertTrue($newcomer->is_active);
        $this->assertTrue($newcomer->password_changed_by_user);
        $this->assertNotNull($newcomer->password_changed_at);
        $this->assertFalse($newcomer->hasVerifiedEmail());
        $this->assertEmpty($newcomer->roles);
        $this->assertDatabaseMissing('lab_user', ['user_id' => $newcomer->id]);
        $registration = ISOActivityLog::withoutGlobalScopes()->where('log_name', 'staff_account')
            ->where('subject_id', $newcomer->id)->where('event', 'registered')->sole();
        $this->assertSame($newcomer->id, $registration->causer_id);
        $this->assertEquals([
            'target_user_id' => $newcomer->id,
            'commitment' => 'Comprometo-me a cumprir as regras de confidencialidade, imparcialidade e segurança do laboratório.',
        ], $registration->properties->all());

        $this->get(route('dashboard'))->assertRedirectToRoute('verification.notice');
        $link = Notification::sent($newcomer, VerifyEmail::class)->sole()->toMail($newcomer)->actionUrl;
        $this->get($link)->assertRedirectToRoute('dashboard');
        $this->assertTrue($newcomer->refresh()->hasVerifiedEmail());
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->component('LaboratoryWorkbench')->where('lab', null)->where('metrics', null)->where('guide', null));
        $this->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->where('paths', [])->where('guide', null));
        $this->get(route('users.security'))->assertInertia(fn (Assert $page) => $page
            ->component('Profile/Show')->where('auth.user.email', $form['email']));
        $this->get(route('analytics.board'))->assertForbidden();
        foreach (['notifications.index', 'notification-preferences.edit', 'users.help'] as $name) {
            $this->get(route($name))->assertOk();
        }

        $administrator = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $administrator->givePermissionTo(Permission::findOrCreate('add_users', 'web'));
        DB::table('lab_user')->insert(['user_id' => $administrator->id, 'lab_id' => $lab->id]);
        $this->actingAs($administrator)->withSession(['active_lab_id' => $lab->id])
            ->post(route('users.membership.store'), ['email' => $newcomer->email])->assertSessionHasNoErrors()->assertRedirect();
        $this->flushSession();
        $this->actingAs($newcomer)->get(route('users.guide'))->assertInertia(fn (Assert $page) => $page
            ->component('User/Guide')->has('paths', 1)->where('paths.start', ['laboratory', 'account', 'alerts', 'today'])
            ->where('guide.revision', 0));
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('lab.id', $lab->id)->where('guide.read', 0)->where('metrics', null));
        $this->get(route('analytics.board'))->assertInertia(fn (Assert $page) => $page
            ->component('Analytics/Board')->where('charts', [])->where('datasets', []));
        $this->assertEmpty($newcomer->getAllPermissions());
    }

    public function test_commitment_password_confirmation_and_a_unique_email_are_required_before_creation(): void
    {
        Notification::fake();
        $form = $this->registration();
        $this->postJson(route('register.store'), array_diff_key($form, ['terms' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('terms');
        $this->postJson(route('register.store'), ['terms' => false, 'password_confirmation' => 'different'] + $form)
            ->assertUnprocessable()->assertJsonValidationErrors(['password', 'terms']);
        $this->assertDatabaseMissing('users', ['email' => $form['email']]);
        $existing = User::factory()->create(['email' => $form['email']]);
        $this->postJson(route('register.store'), ['email' => strtoupper($existing->email)] + $form)
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest();
        Notification::assertNothingSent();
    }

    public function test_an_account_cannot_be_created_when_the_commitment_was_not_recorded(): void
    {
        Notification::fake();
        $form = $this->registration();
        ISOActivityLog::creating(static fn (ISOActivityLog $log): ?bool => $log->event === 'registered' ? false : null);
        $this->postJson(route('register.store'), $form)->assertServerError();
        $this->assertDatabaseMissing('users', ['email' => $form['email']]);
        $this->assertGuest();
        Notification::assertNothingSent();
    }

    /** @return array{name:string,email:string,password:string,password_confirmation:string,terms:bool} */
    private function registration(): array
    {
        $password = Str::random(24);

        return ['name' => 'Ana Mário', 'email' => 'nova+'.Str::uuid().'@example.test',
            'password' => $password, 'password_confirmation' => $password, 'terms' => true];
    }
}
