<?php

namespace Tests\Feature;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FlashMessageToastTest extends TestCase
{
    private const PAGE = '/teste-avisos';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            foreach ([self::PAGE, '/portal'.self::PAGE] as $page) {
                Route::get($page, fn (): Response => Inertia::render('Error', ['status' => 404, 'copy' => []]));
                Route::post($page, fn (Request $request): RedirectResponse => redirect($page)
                    ->with($request->input('flash'))->withErrors($request->input('errors', [])));
            }
            Route::get(self::PAGE.'/dados', fn (): array => ['ok' => true]);
        });
    }

    /**
     * @param  array<string, mixed>  $flash
     * @param  array<string, string>  $toast
     */
    #[DataProvider('messages')]
    public function test_a_message_from_a_controller_reaches_the_next_page_once(array $flash, array $toast): void
    {
        foreach ([self::PAGE, '/portal'.self::PAGE] as $page) {
            $this->post($page, ['flash' => $flash])->assertRedirect($page)
                ->assertSessionHasAll($flash);

            $this->get($page)->assertInertia(fn (Assert $inertia): Assert => $inertia->hasFlash('toast', $toast));
            $this->get($page)->assertInertia(fn (Assert $inertia): Assert => $inertia->missingFlash('toast'));
        }
    }

    /** @return array<string, array{array<string, mixed>, array<string, string>}> */
    public static function messages(): array
    {
        $explicit = ['type' => 'info', 'title' => 'Importação concluída', 'message' => '12 tarefas criadas.'];

        return [
            'success' => [['success' => 'Auditoria guardada.'], ['type' => 'success', 'message' => 'Auditoria guardada.']],
            'error' => [['error' => 'O pedido já foi recebido.'], ['type' => 'error', 'message' => 'O pedido já foi recebido.']],
            'warning' => [['warning' => 'A avaliação está vencida.'], ['type' => 'warning', 'message' => 'A avaliação está vencida.']],
            'success with a warning' => [
                ['success' => 'Pedido de compra criado.', 'warning' => 'O fornecedor não tem avaliação formal.'],
                ['type' => 'warning', 'title' => 'Pedido de compra criado.', 'message' => 'O fornecedor não tem avaliação formal.'],
            ],
            'explicit toast' => [['toast' => $explicit], $explicit],
            'explicit toast before a plain message' => [['toast' => $explicit, 'success' => 'Guardado.', 'error' => 'Falhou.'], $explicit],
        ];
    }

    public function test_an_error_already_shown_on_its_field_is_not_repeated(): void
    {
        $blocked = 'O fornecedor está bloqueado.';

        $this->post(self::PAGE, ['flash' => ['error' => $blocked], 'errors' => ['supplier_id' => $blocked]])->assertSessionHas('error', $blocked);
        $this->get(self::PAGE)->assertInertia(fn (Assert $page): Assert => $page
            ->where('errors.supplier_id', $blocked)->missingFlash('toast'));

        $this->post(self::PAGE, ['flash' => ['error' => 'Nada foi guardado.'], 'errors' => ['supplier_id' => $blocked]]);
        $this->get(self::PAGE)->assertInertia(fn (Assert $page): Assert => $page
            ->where('errors.supplier_id', $blocked)->hasFlash('toast.message', 'Nada foi guardado.'));
    }

    public function test_a_partial_reload_brings_a_new_message_and_never_an_old_one(): void
    {
        $partial = fn (): array => $this->get(self::PAGE, [
            'X-Inertia' => 'true', 'X-Inertia-Version' => Inertia::getVersion(),
            'X-Inertia-Partial-Component' => 'Error', 'X-Inertia-Partial-Data' => 'status',
        ])->assertOk()->json();

        $this->post(self::PAGE, ['flash' => ['success' => 'Questão guardada.']]);
        $this->assertSame('Questão guardada.', $partial()['flash']['toast']['message'] ?? null);

        $page = $partial();
        $this->assertArrayNotHasKey('flash', $page);
        $this->assertArrayNotHasKey('toast', $page['props']);
    }

    /** A request for data that overlaps the page must not save the message for a second showing. */
    public function test_a_background_request_for_data_does_not_keep_the_message(): void
    {
        $this->post(self::PAGE, ['flash' => ['success' => 'Questão guardada.']]);
        $this->getJson(self::PAGE.'/dados')->assertOk()->assertSessionMissing('inertia.flash_data');
        $this->get(self::PAGE)->assertInertia(fn (Assert $page): Assert => $page->missingFlash('toast'));
    }
}
