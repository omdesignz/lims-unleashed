<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Counted by access, so that one busy agent does not hold up the others, and by address against guessing.
        RateLimiter::for('agents', fn (Request $request): array => [
            Limit::perMinute(120)->by('agent|'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute(600)->by('agents|'.$request->ip()),
        ]);

        RateLimiter::for('integration-ingest', function (Request $request) {
            $connector = $request->route('connector');
            $connectorKey = is_object($connector) ? $connector->getRouteKey() : $connector;

            return Limit::perMinute(120)->by($connectorKey.'|'.$request->ip());
        });
    }
}
