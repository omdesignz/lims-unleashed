<?php

namespace Tests\Feature;

use App\Models\User;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SocialSignInTest extends TestCase
{
    use DatabaseTransactions;

    private string $email;

    protected function setUp(): void
    {
        parent::setUp();

        $this->email = 'qa+'.Str::uuid().'@example.test';
    }

    public static function services(): array
    {
        return [
            'Google' => ['google', 'google_id', 'accounts.google.com'],
            'GitHub' => ['github', 'github_id', 'github.com'],
            'Microsoft' => ['microsoft', 'microsoft_id', 'login.microsoftonline.com'],
        ];
    }

    #[DataProvider('services')]
    public function test_the_button_leads_to_the_service_and_back_into_the_existing_account(string $service, string $column, string $host): void
    {
        $account = $this->account(['email' => Str::ucfirst($this->email)]);
        $away = $this->leave($service);
        $this->assertSame($host, parse_url($away, PHP_URL_HOST));
        parse_str((string) parse_url($away, PHP_URL_QUERY), $query);
        $this->assertSame(url("/auth/callback/{$service}"), $query['redirect_uri']);

        $this->comeBack($service, $query['state'])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($account);
        $this->assertSame('4711', $account->refresh()->{$column});
        $this->assertSame(1, DB::table('activity_log')->where('event', 'identity_linked')->where('subject_id', $account->id)->count());
    }

    #[DataProvider('services')]
    public function test_a_linked_account_keeps_working_after_its_address_changes(string $service, string $column, string $host): void
    {
        $account = $this->account(['email' => 'novo+'.Str::uuid().'@example.test', $column => '4711']);

        $this->visit($service)->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($account);
    }

    public function test_the_second_factor_is_still_required(): void
    {
        $this->account(['two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'), 'two_factor_recovery_codes' => encrypt('[]'), 'two_factor_confirmed_at' => now()]);

        $this->visit('google')->assertRedirect(route('two-factor.login'));
        $this->assertGuest();
        $this->get(route('two-factor.login'))->assertOk();
    }

    public function test_unknown_deactivated_unverified_and_already_linked_accounts_are_refused(): void
    {
        $this->visit('google')->assertRedirect(route('login'))->assertSessionHasErrors(['social' => 'Não existe uma conta com este endereço. Crie primeiro a conta ou peça acesso à administração do laboratório.']);
        $this->assertDatabaseMissing('users', ['email' => $this->email]);

        $account = $this->account();
        foreach ([['is_active' => false], ['email_verified_at' => null], ['google_id' => 'outra']] as $state) {
            $account->refresh()->forceFill(['is_active' => true, 'email_verified_at' => now(), 'google_id' => null, ...$state])->save();
            $this->visit('google')->assertRedirect(route('login'))->assertSessionHasErrors('social');
            $this->assertGuest();
            $this->assertSame($state['google_id'] ?? null, $account->refresh()->google_id);
        }

        $account->forceFill(['is_active' => false, 'google_id' => '4711'])->save();
        $this->visit('google')->assertRedirect(route('login'))->assertSessionHasErrors('social');
        $this->assertGuest();
    }

    public function test_an_address_the_service_has_not_confirmed_never_opens_an_account(): void
    {
        $account = $this->account();

        $this->visit('google', ['email_verified' => false])->assertRedirect(route('login'))->assertSessionHasErrors('social');
        $this->assertGuest();
        $this->assertNull($account->refresh()->google_id);
    }

    public function test_cancelling_forging_and_unconfigured_services_are_handled(): void
    {
        $this->account();
        $this->leave('google');
        $this->get('/auth/callback/google?error=access_denied')->assertRedirect(route('login'))->assertSessionHasErrors(['social' => 'O início de sessão foi cancelado.']);
        $this->comeBack('google', 'forjado')->assertRedirect(route('login'))->assertSessionHasErrors('social');
        $this->assertGuest();

        config(['services.github.client_id' => null]);
        $this->get('/auth/redirect/github')->assertNotFound();
        $this->get('/auth/callback/github')->assertNotFound();
        $this->get('/auth/redirect/facebook')->assertNotFound();
    }

    /** The refusals the two services give to credentials they do not know, and GitHub's to a spent code. */
    public function test_a_service_that_refuses_the_laboratory_is_explained(): void
    {
        $this->account();
        foreach ([
            ['google', 400, ['error' => 'invalid_request', 'error_description' => 'You can\'t sign in to this app']],
            ['github', 404, ['error' => 'Not Found']],
            ['github', 200, ['error' => 'bad_verification_code', 'error_description' => 'The code passed is incorrect or expired.']],
        ] as [$service, $status, $body]) {
            parse_str((string) parse_url($this->leave($service), PHP_URL_QUERY), $query);
            config(["services.{$service}.guzzle" => ['handler' => HandlerStack::create(new MockHandler([
                new Response($status, ['Content-Type' => 'application/json'], json_encode($body)), new Response(401, [], '{"message":"Bad credentials"}'),
            ]))]]);
            Socialite::forgetDrivers();

            $this->get("/auth/callback/{$service}?code=abc&state={$query['state']}")->assertRedirect(route('login'))
                ->assertSessionHasErrors(['social' => 'Não foi possível concluir o início de sessão. Tente novamente ou entre com a sua palavra-passe.']);
            $this->assertGuest();
        }
    }

    /** @param array<string, mixed> $state */
    private function account(array $state = []): User
    {
        return User::factory()->create(['email' => $this->email, 'is_active' => true, 'email_verified_at' => now(), ...$state]);
    }

    /** @param array<string, mixed> $profile */
    private function visit(string $service, array $profile = []): TestResponse
    {
        parse_str((string) parse_url($this->leave($service), PHP_URL_QUERY), $query);

        return $this->comeBack($service, $query['state'], $profile);
    }

    private function leave(string $service): string
    {
        config(["services.{$service}.client_id" => 'cliente', "services.{$service}.client_secret" => 'segredo', "services.{$service}.redirect" => url("/auth/callback/{$service}")]);

        return (string) $this->get(route('auth.redirect', $service))->assertRedirect()->headers->get('Location');
    }

    /** @param array<string, mixed> $profile */
    private function comeBack(string $service, string $state, array $profile = []): TestResponse
    {
        $answers = match ($service) {
            'google' => [['sub' => '4711', 'name' => 'Ana', 'email' => $this->email, 'email_verified' => true, ...$profile]],
            'github' => [['id' => 4711, 'node_id' => 'n', 'login' => 'ana', 'name' => 'Ana', 'avatar_url' => ''], [['email' => $this->email, 'primary' => true, 'verified' => true]]],
            'microsoft' => [['id' => '4711', 'displayName' => 'Ana', 'userPrincipalName' => $this->email, 'mail' => 'outra@example.test']],
        };
        $replies = array_map(fn (array $body): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode($body)), [['access_token' => 'ficha', 'expires_in' => 3600], ...$answers]);
        config(["services.{$service}.guzzle" => ['handler' => HandlerStack::create(new MockHandler($replies))]]);
        Socialite::forgetDrivers();

        return $this->get("/auth/callback/{$service}?code=abc&state={$state}");
    }
}
