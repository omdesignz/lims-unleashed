<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\Response;
use Inertia\ResponseFactory;

class ModalServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Request::macro('wantsModal', function () {
            return (bool) $this->header('X-Modal');
        });

        ResponseFactory::macro('modal', function (string $component, array $props, string $baseUrl) {
            if (request()->wantsModal()) {
                return inertia()->render($component, $props);
            }

            $request = Request::create($baseUrl);
            $route = Route::getRoutes()->match($request);

            $request->setRouteResolver(fn () => $route);

            $modalPayload = [
                'component' => $component,
                'props' => $props,
                'baseUrl' => $baseUrl,
            ];

            app(SubstituteBindings::class)->handle($request, fn () => null);

            $response = $route->run();

            if ($response instanceof Response) {
                return $response->with('_modal', $modalPayload);
            }

            return $response;
        });
    }
}
