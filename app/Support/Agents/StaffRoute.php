<?php

namespace App\Support\Agents;

use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\UpdateUserActivity;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\User;
use App\Models\VAPLab;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Takes an agent through the same door as a person: the same route, with its permissions, its
 * validation and the history it keeps. What a person is refused, the agent is refused too.
 */
class StaffRoute
{
    /** The parts of a browser visit that an agent does not have. */
    private const BROWSER_ONLY = [
        EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class, ShareErrorsFromSession::class,
        VerifyCsrfToken::class, HandleInertiaRequests::class, UpdateUserActivity::class,
    ];

    /** @var array<class-string<Model>, true> */
    private array $watched = [];

    /** @var (Closure(Model): void)|null */
    private ?Closure $onCreated = null;

    public function __construct(
        private readonly Application $app,
        private readonly Router $router,
        private readonly AuthManager $auth,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * What a page shows this person.
     *
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $only  The parts wanted, when the page can leave out the others.
     * @return array<string, mixed>
     */
    public function page(User $user, VAPLab $laboratory, string $route, array $parameters = [], array $only = []): array
    {
        $headers = ['Accept' => 'text/html', Header::INERTIA => 'true'];
        $response = $this->visit($user, $laboratory, $route, $parameters, [], $headers);
        $page = json_decode((string) $response->getContent(), true);
        abort_unless(is_array($page['props'] ?? null), 409, 'Esta página não tem dados para mostrar.');

        return $only === [] ? $page['props'] : array_intersect_key($page['props'], array_flip($only));
    }

    /** The file a page offers, such as the PDF of a certificate. */
    public function file(User $user, VAPLab $laboratory, string $route, array $parameters = []): Response
    {
        return $this->visit($user, $laboratory, $route, $parameters, [], ['Accept' => '*/*']);
    }

    /**
     * Fills in a form and sends it.
     *
     * @template TRecord of Model
     *
     * @param  class-string<TRecord>  $creates
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $fields
     * @return TRecord The record that came out of it.
     */
    public function submit(User $user, VAPLab $laboratory, string $route, string $creates, array $fields, array $parameters = []): Model
    {
        $created = null;
        $this->watch($creates);
        $this->onCreated = function (Model $record) use (&$created, $creates): void {
            $created ??= $record instanceof $creates ? $record : null;
        };

        try {
            $this->visit($user, $laboratory, $route, $parameters, $fields, ['Accept' => 'application/json']);
        } finally {
            $this->onCreated = null;
        }

        return $created ?? throw new HttpException(409, 'O pedido foi aceite mas nenhum registo foi criado.');
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $fields
     * @param  array<string, string>  $headers
     */
    private function visit(User $user, VAPLab $laboratory, string $name, array $parameters, array $fields, array $headers): Response
    {
        $route = $this->router->getRoutes()->getByName($name) ?? throw new HttpException(404);
        $outer = $this->app->make('request');
        $session = $this->sessions->driver();
        $web = $this->auth->guard('web');
        [$guard, $kept, $signedIn] = [$this->auth->getDefaultDriver(), $session->all(), $web->hasUser() ? $web->user() : null];

        $request = Request::create(route($name, $parameters), $route->methods()[0], $fields, server: $outer->server->all());
        $request->headers->replace([...$headers, 'User-Agent' => (string) $outer->userAgent()]);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $user);
        $route = $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        try {
            $session->flush();
            $session->put('active_lab_id', $laboratory->id);
            $this->answering($request);
            $this->auth->shouldUse('web');
            $web->setUser($user);

            $response = (new Pipeline($this->app))->send($request)
                ->through($this->checks($route))
                ->then(fn (Request $request): Response => $this->router->prepareResponse($request, $route->run()));
            $this->refuse($response, $session->get('errors'), $session->get('error'));

            return $response;
        } finally {
            $signedIn === null ? $web->forgetUser() : $web->setUser($signedIn);
            $this->auth->shouldUse($guard);
            $this->answering($outer);
            $session->flush();
            $session->replace($kept);
        }
    }

    /** @return list<string> Everything the route checks before it runs. */
    private function checks(Route $route): array
    {
        return array_values(array_filter(
            $this->router->gatherRouteMiddleware($route),
            fn (mixed $middleware): bool => ! is_string($middleware) || ! in_array(strtok($middleware, ':'), self::BROWSER_ONLY, true),
        ));
    }

    private function answering(Request $request): void
    {
        $this->app->instance('request', $request);
        Facade::clearResolvedInstance('request');
    }

    /** Pages tell a person what is wrong by going back to the form. An agent has to be told in words. */
    private function refuse(Response $response, mixed $errors, mixed $error): void
    {
        if ($errors instanceof ViewErrorBag || $errors instanceof MessageBag) {
            $messages = $errors instanceof ViewErrorBag ? $errors->getBag('default')->messages() : $errors->messages();
            if ($messages !== []) {
                throw ValidationException::withMessages($messages);
            }
        }
        if (is_string($error) && $error !== '') {
            throw new HttpException(409, $error);
        }
        if ($response->getStatusCode() >= 400) {
            $body = json_decode((string) $response->getContent(), true);
            if (is_array($body['errors'] ?? null)) {
                throw ValidationException::withMessages($body['errors']);
            }
            throw new HttpException($response->getStatusCode(), (string) ($body['error'] ?? $body['message'] ?? ''));
        }
    }

    /** @param  class-string<Model>  $model */
    private function watch(string $model): void
    {
        if (isset($this->watched[$model])) {
            return;
        }
        $this->watched[$model] = true;
        Event::listen("eloquent.created: {$model}", function (Model $record): void {
            if ($this->onCreated !== null) {
                ($this->onCreated)($record);
            }
        });
    }
}
