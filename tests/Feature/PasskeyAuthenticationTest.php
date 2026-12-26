<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Customer;
use App\Models\Passkey;
use App\Models\Role;
use App\Models\User;
use App\Models\VAPLab;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Support\Config;
use Tests\TestCase;

class PasskeyAuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $lab = VAPLab::factory()->create();
        DB::table('lab_user')->insert(['lab_id' => $lab->id, 'user_id' => $admin->id]);
        $this->withSession(['active_lab_id' => $lab->id]);

        return $admin;
    }

    public function test_login_page_exposes_passkey_login_routes(): void
    {
        $response = $this->get(route('login'));

        $response->assertSuccessful();
        $response->assertSee(route('passkeys.authentication_options'), false);
        $response->assertSee(route('passkeys.login'), false);
    }

    public function test_portal_login_page_exposes_portal_passkey_login_routes(): void
    {
        $response = $this->get(route('portal.login'));

        $response->assertSuccessful();
        $response->assertInertia(fn (Assert $page) => $page->component('PortalAuth/Login'));
        $this->assertTrue(app('router')->getRoutes()->hasNamedRoute('portal.passkeys.authentication_options'));
        $this->assertTrue(app('router')->getRoutes()->hasNamedRoute('portal.passkeys.login'));
    }

    public function test_authenticated_user_can_fetch_passkey_registration_options(): void
    {
        $response = $this->withoutMiddleware(VerifyCsrfToken::class)
            ->actingAs($this->verifiedAdmin())
            ->postJson(route('security.passkeys.registration-options'));

        $response->assertSuccessful();
        $response->assertJsonStructure([
            'rp',
            'user',
            'challenge',
            'pubKeyCredParams',
        ]);
    }

    public function test_authenticated_portal_customer_can_fetch_passkey_registration_options(): void
    {
        $customer = Customer::query()->create(['name' => 'Passkey portal customer '.fake()->uuid()]);
        $warehouse = Warehouse::query()->create([
            'name' => 'Passkey portal site',
            'customer_id' => $customer->id,
            'email' => 'passkey-portal-'.fake()->uuid().'@lims-unleashed.test',
        ]);

        $response = $this->withoutMiddleware(VerifyCsrfToken::class)
            ->actingAs($warehouse, 'portal')
            ->postJson(route('portal.security.passkeys.registration-options'));

        $response->assertSuccessful();
        $response->assertJsonStructure([
            'rp',
            'user',
            'challenge',
            'pubKeyCredParams',
        ]);
    }

    public function test_a_recognised_passkey_signs_its_owner_in(): void
    {
        $user = $this->verifiedAdmin();
        $warehouse = Warehouse::query()->create([
            'name' => 'Passkey portal site', 'customer_id' => Customer::query()->create(['name' => 'Passkey customer '.fake()->uuid()])->id,
            'email' => 'passkey-portal-'.fake()->uuid().'@lims-unleashed.test',
        ]);

        $this->recognise($user);
        $this->withSession(['passkey-authentication-options' => '{}'])
            ->post(route('passkeys.login'), ['start_authentication_response' => '{}'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'web');

        $this->recognise($warehouse);
        $this->withSession(['passkey-authentication-options' => '{}'])
            ->post(route('portal.passkeys.login'), ['start_authentication_response' => '{}'])->assertRedirect(route('portal.home'));
        $this->assertAuthenticatedAs($warehouse, 'portal');
    }

    public function test_a_staff_passkey_does_not_open_the_portal(): void
    {
        $this->recognise($this->verifiedAdmin());

        $this->withSession(['passkey-authentication-options' => '{}'])
            ->post(route('portal.passkeys.login'), ['start_authentication_response' => '{}'])->assertRedirect(route('portal.login'));
        $this->assertGuest('portal');
    }

    public function test_an_account_removes_only_its_own_passkey(): void
    {
        $user = $this->verifiedAdmin();
        $ids = collect([$user->id, User::factory()->create()->id])->map(fn (int $owner): int => DB::table('passkeys')->insertGetId([
            'name' => 'Chave de teste', 'credential_id' => (string) fake()->uuid(), 'data' => '{}',
            'authenticatable_id' => $owner, 'authenticatable_type' => User::class, 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->actingAs($user)->deleteJson(route('security.passkeys.destroy', $ids[1]))->assertNotFound();
        $this->deleteJson(route('security.passkeys.destroy', $ids[0]))->assertOk();
        $this->assertSame([$ids[1]], DB::table('passkeys')->whereIn('id', $ids)->pluck('id')->all());
    }

    #[DataProvider('signInPages')]
    public function test_a_refused_passkey_is_explained_on_the_sign_in_page(string $page, string $login): void
    {
        $this->from(route($page))->followingRedirects()
            ->post(route($login), ['start_authentication_response' => '{}'])
            ->assertOk()
            ->assertInertia(fn (Assert $inertia) => $inertia
                ->where('passkeyError', 'Não foi possível entrar com esta chave de acesso. Pode entrar com a sua palavra-passe.'));
        $this->get(route($page))->assertInertia(fn (Assert $inertia) => $inertia->where('passkeyError', null));
    }

    /** @return array<string, array{string, string}> */
    public static function signInPages(): array
    {
        return ['staff' => ['login', 'passkeys.login'], 'portal' => ['portal.login', 'portal.passkeys.login']];
    }

    #[DataProvider('signInPages')]
    public function test_a_key_is_registered_opens_its_account_and_is_removed(string $page, string $login): void
    {
        $portal = $page === 'portal.login';
        $prefix = $portal ? 'portal.' : '';
        $guard = $portal ? 'portal' : 'web';
        $account = $portal ? Warehouse::query()->create([
            'name' => 'Passkey portal site', 'customer_id' => Customer::query()->create(['name' => 'Passkey customer '.fake()->uuid()])->id,
            'email' => 'passkey-portal-'.fake()->uuid().'@lims-unleashed.test',
        ]) : $this->verifiedAdmin();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $credential = random_bytes(16);

        $this->actingAs($account, $guard);
        $options = $this->postJson(route($prefix.'security.passkeys.registration-options'))->assertOk()->json();
        $this->postJson(route($prefix.'security.passkeys.store'), ['name' => 'Portátil', 'passkey' => $this->newKeyAnswer($options, $key, $credential)])->assertOk();
        $passkey = $account->passkeys()->sole();
        $this->assertSame('Portátil', $passkey->name);

        auth($guard)->logout();
        $challenge = $this->getJson(route($prefix.'passkeys.authentication_options'))->assertOk()->json();
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->post(route($login), ['start_authentication_response' => $this->signInAnswer($challenge, $other, $credential, $options['user']['id'])]);
        $this->assertGuest($guard);

        $challenge = $this->getJson(route($prefix.'passkeys.authentication_options'))->assertOk()->json();
        $this->post(route($login), ['start_authentication_response' => $this->signInAnswer($challenge, $key, $credential, $options['user']['id'])])
            ->assertRedirect($portal ? route('portal.home') : '/dashboard');
        $this->assertAuthenticatedAs($account, $guard);
        $this->assertNotNull($passkey->refresh()->last_used_at);

        $this->deleteJson(route($prefix.'security.passkeys.destroy', $passkey->id))->assertOk();
        $this->assertSame(0, $account->passkeys()->count());
    }

    #[DataProvider('signInPages')]
    public function test_an_unusable_key_is_refused_with_an_explanation(string $page, string $login): void
    {
        $prefix = $page === 'portal.login' ? 'portal.' : '';
        $account = $prefix ? Warehouse::query()->create([
            'name' => 'Passkey portal site', 'customer_id' => Customer::query()->create(['name' => 'Passkey customer '.fake()->uuid()])->id,
            'email' => 'passkey-portal-'.fake()->uuid().'@lims-unleashed.test',
        ]) : $this->verifiedAdmin();
        $this->actingAs($account, $prefix ? 'portal' : 'web');
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

        foreach (['isto não é uma chave', '{}', null] as $answer) {
            $options = $this->postJson(route($prefix.'security.passkeys.registration-options'))->assertOk()->json();
            $answer ??= $this->newKeyAnswer(['challenge' => 'b3V0cm8'] + $options, $key, random_bytes(16));
            $this->postJson(route($prefix.'security.passkeys.store'), ['name' => 'Portátil', 'passkey' => $answer])
                ->assertUnprocessable()->assertJsonPath('message', 'Não foi possível registar esta chave de acesso. Tente novamente.');
        }
        $this->assertSame(0, $account->passkeys()->count());
    }

    #[DataProvider('signInPages')]
    public function test_a_garbled_key_answer_is_refused_at_sign_in(string $page, string $login): void
    {
        $prefix = $page === 'portal.login' ? 'portal.' : '';
        foreach (['{}', '[]', '{"id":"a","rawId":"a","type":"public-key","response":{}}'] as $answer) {
            $this->getJson(route($prefix.'passkeys.authentication_options'))->assertOk();
            $this->from(route($page))->post(route($login), ['start_authentication_response' => $answer])
                ->assertRedirect(route($page))->assertSessionHas('authenticatePasskey::message');
        }
        $this->assertGuest($prefix ? 'portal' : 'web');
    }

    /** What a browser sends after creating a key. @param array<string, mixed> $options */
    private function newKeyAnswer(array $options, OpenSSLAsymmetricKey $key, string $credential): string
    {
        ['x' => $x, 'y' => $y] = openssl_pkey_get_details($key)['ec'];
        $publicKey = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20".str_pad($x, 32, "\0", STR_PAD_LEFT)."\x22\x58\x20".str_pad($y, 32, "\0", STR_PAD_LEFT);
        $data = $this->authenticatorData(0x45, 0).str_repeat("\0", 16).pack('n', strlen($credential)).$credential.$publicKey;
        $attestation = "\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58".chr(strlen($data)).$data;

        return $this->browserAnswer($credential, ['clientDataJSON' => $this->clientData('webauthn.create', $options['challenge']), 'attestationObject' => $attestation]);
    }

    /** What a browser sends when signing in. @param array<string, mixed> $options */
    private function signInAnswer(array $options, OpenSSLAsymmetricKey $key, string $credential, string $handle): string
    {
        $data = $this->authenticatorData(0x05, 1);
        $client = $this->clientData('webauthn.get', $options['challenge']);
        openssl_sign($data.hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        return $this->browserAnswer($credential, ['clientDataJSON' => $client, 'authenticatorData' => $data, 'signature' => $signature, 'userHandle' => (string) base64_decode(strtr($handle, '-_', '+/'))]);
    }

    private function authenticatorData(int $flags, int $counter): string
    {
        return hash('sha256', Config::getRelyingPartyId(), true).chr($flags).pack('N', $counter);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => 'https://'.Config::getRelyingPartyId()], JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, string> $response */
    private function browserAnswer(string $credential, array $response): string
    {
        $encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        return json_encode(['id' => $encode($credential), 'rawId' => $encode($credential), 'type' => 'public-key',
            'response' => array_map($encode, $response)]);
    }

    /**
     * Stand in for the browser's signature check, which needs a real key.
     */
    private function recognise(User|Warehouse $owner): void
    {
        $finder = new class extends FindPasskeyToAuthenticateAction
        {
            public static ?Passkey $passkey = null;

            public function execute(string $publicKeyCredentialJson, string $passkeyOptionsJson): ?Passkey
            {
                return self::$passkey;
            }
        };
        $finder::$passkey = (new Passkey)->forceFill(['id' => 1, 'authenticatable_type' => $owner::class, 'authenticatable_id' => $owner->id]);
        config(['passkeys.actions.find_passkey' => $finder::class]);
        $this->app->instance(FindPasskeyToAuthenticateAction::class, $finder);
    }
}
