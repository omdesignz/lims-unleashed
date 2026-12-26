<?php

namespace App\Http\Controllers\Social;

use App\Http\Controllers\Controller;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse;

class AuthRedirectController extends Controller
{
    public function __invoke(string $service): RedirectResponse
    {
        abort_unless(filled(config("services.{$service}.client_id")), 404);

        return Socialite::driver($service)->redirect();
    }
}
