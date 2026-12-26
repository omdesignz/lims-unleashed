<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Vite;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LandingAndSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private function verifiedAdmin(): User
    {
        $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        return $admin;
    }

    public function test_older_addresses_lead_to_the_current_pages(): void
    {
        $this->get('/welcome')->assertRedirect('/');
        $this->get('/equipment-connection-test')->assertRedirect(route('login'));
        $this->actingAs($this->verifiedAdmin())->get('/equipment-connection-test')->assertRedirect('/integration-hub');
    }

    public function test_guest_can_open_public_landing_page(): void
    {
        Vite::useHotFile(storage_path('framework/testing/no-vite-server'));
        $response = $this->get(route('landing'));

        $response->assertSuccessful()
            ->assertSee('/build/assets/app-', false)
            ->assertDontSee('loadNext(', false)
            ->assertDontSee('LaboratoryWorkbench-', false);
        $response->assertInertia(fn (Assert $page) => $page
            ->component('Public/Landing')
            ->has('settings.app_name')
            ->has('settings.portal_enabled')
            ->missing('branding')
            ->missing('settings.lab_director')
            ->missing('settings.validation_number')
            ->missing('settings.notification_default_message')
            ->missing('metrics'));
    }

    public function test_only_the_routes_are_reused_between_visits_and_session_data_stays_current(): void
    {
        $first = $this->get(route('landing'))->assertOk()->viewData('page');
        $this->assertSame('ziggy', $first['onceProps']['ziggy']['prop']);
        $this->assertSame(['ziggy'], array_keys($first['onceProps']));
        $this->assertArrayHasKey('dashboard', $first['props']['ziggy']['routes']);
        $this->assertArrayHasKey('portal.home', $first['props']['ziggy']['routes']);
        $this->assertArrayNotHasKey('location', $first['props']['ziggy']);
        $this->assertNull($first['props']['auth']['user']);
        $headers = ['X-Inertia' => 'true', 'X-Inertia-Version' => $first['version'], 'X-Inertia-Except-Once-Props' => 'ziggy'];

        $this->get(route('portal.login'), $headers)->assertOk()->assertJsonMissingPath('props.ziggy')
            ->assertJsonPath('props.laboratory', null)->assertJsonPath('props.auth.user', null)
            ->assertJsonPath('onceProps.ziggy.prop', 'ziggy');

        $user = $this->verifiedAdmin();
        $user->update(['theme' => 'dark']);
        $this->actingAs($user)->get(route('generalsettings.index'), $headers)->assertOk()
            ->assertJsonMissingPath('props.ziggy')->assertJsonPath('props.auth.user.id', $user->id)
            ->assertJsonPath('props.auth.user.theme', 'dark')->assertJsonPath('props.auth.user.unread_notification_count', 0)
            ->assertJsonStructure(['props' => ['auth' => ['user' => ['roles', 'permissions']], 'laboratory', 'settings']]);
        $this->get(route('generalsettings.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('ziggy.routes')->missing('errorBags')->missing('popstate'));
        $this->get(route('portal.login', ['guia' => 1]), $headers)->assertOk()
            ->assertJsonPath('props.auth.user', null)->assertJsonPath('props.laboratory', null)
            ->assertJsonPath('props.fromGuide', false)->assertJsonMissingPath('props.ziggy');
    }

    public function test_activity_statistics_require_explicit_publication_even_when_already_cached(): void
    {
        config(['app.public_activity' => true]);
        $this->get(route('landing'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('metrics.samples')
            ->has('metrics.certificates')
            ->has('metrics.inventory_items')
            ->has('metrics.customer_requests'));

        config(['app.public_activity' => false]);
        $this->get(route('landing'))->assertOk()->assertInertia(fn (Assert $page) => $page->missing('metrics'));
    }

    public function test_authenticated_user_is_redirected_from_public_landing_to_dashboard(): void
    {
        $response = $this->actingAs($this->verifiedAdmin())->get(route('landing'));

        $response->assertRedirect(route('dashboard'));
    }

    public function test_admin_can_update_general_settings_and_signing_configuration(): void
    {
        $user = $this->verifiedAdmin();
        /** @var GeneralSettings $settings */
        $settings = app(GeneralSettings::class);
        $original = [
            'app_name' => $settings->app_name,
            'app_version' => $settings->app_version,
            'app_slogan' => $settings->app_slogan,
            'app_contact' => $settings->app_contact,
            'app_email' => $settings->app_email,
            'app_primary_color' => $settings->app_primary_color,
            'app_secondary_color' => $settings->app_secondary_color,
            'app_accent_color' => $settings->app_accent_color,
            'app_theme_preset' => $settings->app_theme_preset,
            'app_operation_mode' => $settings->app_operation_mode,
            'app_agt_valid_name' => $settings->app_agt_valid_name,
            'app_agt_validation_number' => $settings->app_agt_validation_number,
            'app_public_key' => $settings->app_public_key,
            'app_private_key' => $settings->app_private_key,
            'app_client_name' => $settings->app_client_name,
            'app_client_lab_name' => $settings->app_client_lab_name,
            'app_client_lab_director' => $settings->app_client_lab_director,
        ];

        $payload = [
            'settings_revision' => $settings->revision(),
            'app_name' => 'LIMS Unleashed QA',
            'app_version' => '13.0.0',
            'app_slogan' => 'ISO-ready laboratory operations',
            'app_contact' => '244900000000',
            'app_email' => 'qa@lims-unleashed.test',
            'app_primary_color' => '#0f172a',
            'app_secondary_color' => '#111827',
            'app_accent_color' => '#14b8a6',
            'app_theme_preset' => 'executive',
            'app_operation_mode' => 'hybrid',
            'app_agt_valid_name' => 'Autoridade de Teste',
            'app_agt_validation_number' => 'VAL-2026-001',
            ...$this->documentSigningKeys(),
            'app_client_name' => 'Cliente QA',
            'app_client_lab_name' => 'Laboratório QA',
            'app_client_lab_director' => 'Direção Técnica QA',
        ];

        try {
            $response = $this->actingAs($user)->post(route('generalsettings.update'), $payload);

            $response->assertRedirect();

            $settings = app(GeneralSettings::class);

            $this->assertSame($payload['app_name'], $settings->app_name);
            $this->assertSame($payload['app_primary_color'], $settings->app_primary_color);
            $this->assertSame($payload['app_secondary_color'], $settings->app_secondary_color);
            $this->assertSame($payload['app_accent_color'], $settings->app_accent_color);
            $this->assertSame($payload['app_theme_preset'], $settings->app_theme_preset);
            $this->assertSame($payload['app_operation_mode'], $settings->app_operation_mode);
            $this->assertSame($payload['app_agt_validation_number'], $settings->app_agt_validation_number);
            $this->assertSame($payload['app_public_key'], $settings->app_public_key);
            $this->assertSame($payload['app_private_key'], $settings->app_private_key);
            $this->assertSame($payload['app_client_lab_name'], $settings->app_client_lab_name);
        } finally {
            $restoredSettings = app(GeneralSettings::class);
            $restoredSettings->fill($original);
            $restoredSettings->save();
        }
    }

    public function test_admin_can_open_settings_page_after_modernization(): void
    {
        $response = $this->actingAs($this->verifiedAdmin())->get(route('generalsettings.index'));

        $response->assertSuccessful();
    }
}
