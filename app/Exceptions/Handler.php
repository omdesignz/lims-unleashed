<?php

namespace App\Exceptions;

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Tighten\Ziggy\Ziggy;

class Handler extends ExceptionHandler
{
    /**
     * A list of the inputs that are never flashed to the session on validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
        'app_private_key',
        'app_public_key',
    ];

    /**
     * What the user reads when the database refuses a value, by SQLSTATE.
     *
     * @var array<string, string>
     */
    private const REFUSED_BY_DATABASE = [
        '22001' => 'Um dos textos é demasiado longo. Encurte-o e volte a guardar.',
        '22003' => 'Um dos números é demasiado grande. Corrija-o e volte a guardar.',
        '22007' => 'Uma das datas não é válida. Corrija-a e volte a guardar.',
        '22008' => 'Uma das datas não é válida. Corrija-a e volte a guardar.',
        '22P02' => 'Um dos valores não tem o formato esperado. Corrija-o e volte a guardar.',
        '23503' => 'Este registo está ligado a outros e não pode ser alterado desta forma.',
        '23505' => 'Já existe um registo com estes dados.',
    ];

    /** @param Request $request */
    public function render($request, Throwable $e): Response
    {
        if ($e instanceof QueryException && ($refused = $this->refusedByDatabase($request, $e))) {
            return $refused;
        }

        $response = parent::render($request, $e);
        $status = $response->getStatusCode();
        $headers = array_intersect_key($response->headers->all(), array_flip(['allow', 'retry-after', 'www-authenticate']));

        if ($this->shouldReturnJsonResponse($request)) {
            if ($status >= 500) {
                return response()->json(['message' => 'Ocorreu um erro interno ao processar o pedido.'], $status, $headers);
            }
            if ($response instanceof JsonResponse) {
                return $response;
            }
            if ($e instanceof ValidationException) {
                return response()->json([
                    'message' => 'Os dados enviados não são válidos.',
                    'errors' => $e->errors(),
                ], $e->status);
            }

            return response()->json(['message' => $e->getMessage() ?: 'Não foi possível concluir o pedido.'],
                $e instanceof AuthenticationException ? 401 : $status, $headers);
        }

        if (in_array($status, [400, 401, 402, 403, 404, 405, 410, 429, 500, 503], true)) {
            $this->shareInertiaPropsWhenMiddlewareDidNotRun($request);
            $page = inertia()->render('Error', [
                'status' => $status,
                'copy' => __('errors.'.$status),
            ])->toResponse($request);
            $page->headers->add($headers);

            return $page->setStatusCode($status);
        }

        if ($status === 419) {
            return back()->with([
                'toast' => [
                    'title' => 'Sessão expirada',
                    'message' => 'A sua sessão expirou. Tente novamente.',
                ],
            ]);
        }

        return $response;
    }

    /**
     * A value the database refuses is the user's to correct, not a system failure:
     * it is still reported, but the user returns to the form with the reason.
     * Reading a page has no form to return to, so only an unusable identifier or date
     * in the address is answered there, as a record that does not exist.
     */
    protected function refusedByDatabase(Request $request, QueryException $exception): ?Response
    {
        $state = (string) $exception->getCode();
        $message = self::REFUSED_BY_DATABASE[$state] ?? null;
        $changes = ! $request->isMethodSafe() || str_ends_with((string) $request->route()?->getName(), '.destroy');

        if ($message === null || (! $changes && ! in_array($state, ['22P02', '22007', '22008'], true))) {
            return null;
        }

        if (! $changes) {
            return $this->render($request, new NotFoundHttpException(previous: $exception));
        }

        if ($this->shouldReturnJsonResponse($request) || ! $request->hasSession()) {
            return response()->json(['message' => $message], 422);
        }

        return back()->withInput($request->except($this->dontFlash))->withErrors(['record' => $message])->with([
            'toast' => ['title' => 'Não foi possível guardar', 'message' => $message, 'type' => 'warning'],
        ]);
    }

    /**
     * Exceptions raised before the Inertia middleware (route-model binding, CSRF,
     * session) would otherwise render the error page without routes, user and
     * settings, and the page cannot draw. Without a session only the routes are
     * shared, because the other shared props read the session.
     */
    protected function shareInertiaPropsWhenMiddlewareDidNotRun(Request $request): void
    {
        if (array_key_exists('ziggy', Inertia::getShared())) {
            return;
        }

        $middleware = app(HandleInertiaRequests::class);
        Inertia::version(fn (): ?string => $middleware->version($request));
        if (! $request->hasSession()) {
            Inertia::shareOnce('ziggy', fn (): array => (new Ziggy)->toArray());

            return;
        }

        try {
            Inertia::share($middleware->share($request));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function unauthenticated($request, AuthenticationException $exception)
    {
        if ($this->shouldReturnJsonResponse($request)) {
            return response()->json([
                'message' => 'A autenticação é necessária para concluir este pedido.',
            ], 401);
        }

        if ($request->is('portal') || $request->is('portal/*')) {
            return redirect()->guest('/portal/login');
        }

        return redirect()->guest(route('login'));
    }

    protected function shouldReturnJsonResponse(Request $request): bool
    {
        if ($request->headers->has('X-Inertia')) {
            return false;
        }

        if ($request->is('api/*')) {
            return true;
        }

        $routeName = (string) optional($request->route())->getName();
        $path = trim($request->path(), '/');
        $accept = (string) $request->headers->get('accept');
        $wantsJson = str_contains($accept, 'application/json') || str_contains($accept, 'text/json');

        $acceptsDocument = $accept === '' || str_contains($accept, 'text/html') || str_contains($accept, '*/*');
        if (! $wantsJson && $acceptsDocument && preg_match('#(pdf|excel|xlsx|csv|export|download|print|modal)#i', $routeName.' '.$path)) {
            return false;
        }

        return str_contains($routeName, '.get')
            || str_starts_with($routeName, 'passkeys.')
            || str_starts_with($routeName, 'security.passkeys.')
            || preg_match('#(^|/)(get[A-Z][^/]*|authentication-options)(/|$)#', $path) === 1
            || ($wantsJson && ! str_contains($accept, 'text/html'));
    }
}
