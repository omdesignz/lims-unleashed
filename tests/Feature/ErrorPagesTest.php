<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Exceptions\RegisterErrorViewPaths;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    /**
     * @return array<string, array{int}>
     */
    public static function renderedStatuses(): array
    {
        return ['bad request' => [400], 'sign in' => [401], 'subscription' => [402], 'forbidden' => [403], 'not found' => [404], 'method not allowed' => [405], 'retired page' => [410], 'throttled' => [429], 'server error' => [500], 'unavailable' => [503]];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bladeViews(): array
    {
        return collect(['400', '401', '402', '403', '404', '405', '410', '419', '429', '500', '503'])->mapWithKeys(fn (string $code): array => [$code => [$code]])->all();
    }

    #[DataProvider('renderedStatuses')]
    public function test_http_errors_render_the_product_error_page_with_the_original_status(int $status): void
    {
        Route::get('/_errors/'.$status, fn () => abort($status, 'Diagnostic details for the server only'));

        $this->get('/_errors/'.$status)
            ->assertStatus($status)
            ->assertDontSee('Diagnostic details for the server only')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Error')->where('status', $status)
                ->where('copy', __('errors.'.$status))->missing('message')->missing('exception'));
    }

    public function test_recovery_keeps_protocol_headers_and_does_not_send_internal_details_to_json_clients(): void
    {
        Route::get('/_errors/limit', fn () => abort(429, 'Slow down', ['Retry-After' => '120']));
        Route::get('/_errors/unavailable', fn () => abort(503, 'Internal details', ['Retry-After' => '60']));
        $this->get('/_errors/limit')->assertTooManyRequests()->assertHeader('Retry-After', '120');
        $this->post('/_errors/limit')->assertMethodNotAllowed()->assertHeader('Allow', 'GET, HEAD');
        $this->getJson('/_errors/unavailable')->assertServiceUnavailable()->assertHeader('Retry-After', '60')
            ->assertExactJson(['message' => 'Ocorreu um erro interno ao processar o pedido.']);
    }

    public function test_unknown_addresses_render_the_product_error_page(): void
    {
        foreach (['/this-address-does-not-exist', '/portal/unknown-page'] as $path) {
            $response = $this->get($path)
                ->assertNotFound()
                ->assertInertia(fn (AssertableInertia $page) => $page->component('Error')->where('status', 404)
                    ->has('ziggy.routes')->missing('message'));
            $this->assertArrayHasKey('portal.home', $response->viewData('page')['props']['ziggy']['routes']);
            $this->assertSame((string) app(HandleInertiaRequests::class)->version(request()), $response->viewData('page')['version']);
        }
    }

    public function test_api_errors_stay_machine_readable(): void
    {
        $this->getJson('/api/this-address-does-not-exist')
            ->assertNotFound()
            ->assertHeader('content-type', 'application/json');
    }

    #[DataProvider('bladeViews')]
    public function test_fallback_error_views_use_the_brand_layout_instead_of_framework_defaults(string $code): void
    {
        (new RegisterErrorViewPaths)();

        $html = view('errors::'.$code)->render();

        $this->assertStringContainsString('data-error-page="vap"', $html);
        $this->assertStringContainsString('Erro '.$code, $html);
        $this->assertStringContainsString(__('errors.'.$code.'.title'), $html);
        $this->assertStringContainsString(__('errors.'.$code.'.description'), $html);
        $this->assertStringContainsString('name="viewport"', $html);
        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringContainsString('/brand/svg/VAP_Small_Black.svg', $html);
        $this->assertStringContainsString('font-family: "TASA Orbiter"', $html);
        $this->assertStringContainsString('font-family: "Geist Mono"', $html);
        $this->assertStringNotContainsString('font-weight: 100', $html);
        $this->assertDoesNotMatchRegularExpression('/Not Found|Service Unavailable|Page Expired|Too Many Requests|Server Error|Forbidden|Unauthorized/', $html);
    }
}
