<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Settings\GeneralSettings;
use App\Support\DocumentSignature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GeneralSettingsSecurityTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('readers')]
    public function test_settings_responses_never_include_the_private_key(bool $admin): void
    {
        $user = $this->user($admin);
        $settings = app(GeneralSettings::class);
        $settings->app_private_key = 'FICTIONAL-PRIVATE-KEY-DO-NOT-EXPOSE';
        $settings->save();
        $this->actingAs($user);
        $version = app(HandleInertiaRequests::class)->version(request());
        foreach ([[], ['X-Inertia' => 'true', 'X-Inertia-Version' => $version]] as $headers) {
            $response = $this->get(route('generalsettings.index'), $headers)->assertSuccessful();
            $response->assertDontSee('FICTIONAL-PRIVATE-KEY-DO-NOT-EXPOSE', false);
            if ($headers === []) {
                $response->assertInertia(fn (Assert $page) => $page->component('SystemSettings/Index')
                    ->missing('settings.app_private_key')
                    ->where('securitySummary.private_key_configured', true)->where('securitySummary.public_key_sha256', null)
                    ->where('canEdit', $admin));
            } else {
                $response->assertJsonPath('component', 'SystemSettings/Index')
                    ->assertJsonMissingPath('props.settings.app_private_key')
                    ->assertJsonPath('props.securitySummary.private_key_configured', true)
                    ->assertJsonPath('props.canEdit', $admin);
            }
        }
    }

    /** @return array<string,array{bool}> */
    public static function readers(): array
    {
        return ['administrator' => [true], 'read-only viewer' => [false]];
    }

    public function test_ordinary_and_blank_secret_saves_preserve_the_existing_key(): void
    {
        $this->actingAs($this->user(true));
        $settings = app(GeneralSettings::class);
        $settings->app_private_key = 'FICTIONAL-RETAINED-KEY';
        $settings->save();
        foreach ([[], ['app_private_key' => null], ['app_private_key' => ''], ['app_private_key' => '   ']] as $secret) {
            $this->post(route('generalsettings.update'), ['settings_revision' => (new GeneralSettings)->revision(), 'app_slogan' => 'Configuration security check', ...$secret])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('FICTIONAL-RETAINED-KEY', app(GeneralSettings::class)->app_private_key);
        }
        $keys = $this->documentSigningKeys();
        $this->post(route('generalsettings.update'), ['settings_revision' => (new GeneralSettings)->revision(), ...$keys])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($keys['app_private_key'], app(GeneralSettings::class)->app_private_key);
        $this->get(route('generalsettings.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('securitySummary.signature_ready', true)
            ->where('securitySummary.public_key_sha256', hash('sha256', base64_decode(preg_replace('/-----[^-]+-----/', '', $keys['app_public_key']), true)))
            ->missing('settings.app_private_key'));
        $signed = base64_decode(app(DocumentSignature::class)->sign('Documento'), true);
        $this->assertSame(1, openssl_verify('Documento', $signed, $keys['app_public_key'], OPENSSL_ALGO_SHA1));
        $this->assertSame(0, openssl_verify('Alterado', $signed, $keys['app_public_key'], OPENSSL_ALGO_SHA1));
    }

    public function test_invalid_save_neither_changes_settings_nor_flashes_submitted_private_key(): void
    {
        $this->actingAs($this->user(true));
        $settings = app(GeneralSettings::class);
        $before = $settings->toArray();
        $this->post(route('generalsettings.update'), [
            'app_private_key' => 'FICTIONAL-REJECTED-SECRET', 'app_primary_color' => 'invalid',
        ])->assertSessionHasErrors('app_primary_color')->assertSessionMissing('_old_input.app_private_key');
        $this->assertSame('invalid', session('_old_input.app_primary_color'));
        $this->assertSame($before, app(GeneralSettings::class)->toArray());
        $this->assertStringNotContainsString('FICTIONAL-REJECTED-SECRET', json_encode(session()->all()));
    }

    public function test_view_permission_does_not_allow_writes(): void
    {
        $this->actingAs($this->user(false));
        $before = app(GeneralSettings::class)->toArray();
        $this->post(route('generalsettings.update'), ['app_name' => 'Unauthorized change'])->assertForbidden();
        $this->assertSame($before, app(GeneralSettings::class)->toArray());
    }

    public function test_invalid_and_mismatched_signing_keys_leave_every_setting_unchanged(): void
    {
        $this->actingAs($this->user(true));
        $keys = $this->documentSigningKeys();
        $other = $this->documentSigningKeys();
        $settings = app(GeneralSettings::class);
        $settings->fill($keys)->save();
        $before = $settings->toArray();
        foreach ([
            ['app_private_key' => 'FICTIONAL-SECRET'],
            ['app_public_key' => 'malformed'],
            ['app_public_key' => $keys['app_public_key'].PHP_EOL.$other['app_private_key']],
            ['app_public_key' => '-----BEGIN PUBLIC KEY-----'.PHP_EOL.'unreadable'],
            ['app_public_key' => null],
            ['app_private_key' => $other['app_private_key']],
            ['app_public_key' => $other['app_public_key']],
        ] as $replacement) {
            $this->post(route('generalsettings.update'), [
                'settings_revision' => $settings->revision(), 'app_name' => 'Invalid draft', ...$replacement,
            ])->assertSessionHasErrors('app_private_key')->assertSessionMissing('_old_input.app_private_key')->assertSessionMissing('_old_input.app_public_key');
            $this->assertSame($before, (new GeneralSettings)->toArray());
        }
    }

    public function test_issuance_rejects_missing_or_invalid_signing_material_outside_development(): void
    {
        $settings = app(GeneralSettings::class);
        $keys = $this->documentSigningKeys();
        $invalid = $this->documentSigningKeys();
        $signer = app(DocumentSignature::class);
        $settings->fill(['app_private_key' => null, 'app_public_key' => null]);
        $this->assertStringStartsWith('DEV-', $signer->sign('Draft'));
        $this->app['env'] = 'production';
        foreach ([[null, null], [$keys['app_private_key'], null], ['invalid', 'invalid'], [$invalid['app_private_key'], $keys['app_public_key']]] as [$private, $public]) {
            $settings->fill(['app_private_key' => $private, 'app_public_key' => $public]);
            $this->assertFalse($signer->ready($private, $public));
            try {
                $signer->sign('Documento');
                $this->fail('A production signature requires matching keys.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('signature', $exception->errors());
            }
        }
        $settings->fill($keys);
        $this->assertTrue($signer->ready($settings->app_private_key, $settings->app_public_key));
        $this->assertNotEmpty($signer->sign('Documento'));
    }

    private function user(bool $admin): User
    {
        $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        if ($admin) {
            $user->assignRole(Role::findOrCreate('admin', 'web'));
        } else {
            $user->givePermissionTo(Permission::findOrCreate('view_settings', 'web'));
        }

        return $user;
    }
}
