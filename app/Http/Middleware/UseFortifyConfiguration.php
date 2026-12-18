<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class UseFortifyConfiguration
{
    /**
     * Keep both steps of the sign-in flow in the area that issued the challenge.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $portal = $request->routeIs('portal.*');
        $challenge = $request->routeIs('two-factor.login*', 'portal.two-factor.login*');
        if ($challenge && (! $request->session()->has('login.id') || $request->session()->get('fortify.portal_login_attempt') !== $portal)) {
            return redirect()->route($portal ? 'portal.login' : 'login');
        }

        if (! $portal) {
            return $next($request);
        }

        $staff = config('fortify');
        config()->set([
            'fortify.guard' => 'portal',
            'fortify.home' => 'portal/home',
            'fortify.passwords' => 'warehouses',
            'fortify.redirects.password-reset' => route('portal.login'),
        ]);

        try {
            $response = $next($request);
            if (($challenge || $request->routeIs('portal.login.store')) && $response->isRedirect(route('two-factor.login'))) {
                return redirect()->route('portal.two-factor.login');
            }
            if ($challenge && $response->isRedirect(route('login'))) {
                return redirect()->route('portal.login');
            }

            return $response;
        } finally {
            config()->set('fortify', $staff);
        }
    }
}
