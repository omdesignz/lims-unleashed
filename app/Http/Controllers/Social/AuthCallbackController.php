<?php

namespace App\Http\Controllers\Social;

use App\Actions\Social\FindStaffAccount;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Throwable;

class AuthCallbackController extends Controller
{
    public function __invoke(Request $request, FindStaffAccount $accounts, string $service): RedirectResponse
    {
        abort_unless(filled(config("services.{$service}.client_id")), 404);

        if ($request->filled('error')) {
            return $this->refused('O início de sessão foi cancelado.');
        }

        try {
            $account = $accounts->execute($service, Socialite::driver($service)->user());
        } catch (ValidationException $exception) {
            return $this->refused($exception->getMessage());
        } catch (Throwable $exception) {
            if (! $exception instanceof InvalidStateException) {
                report($exception);
            }

            return $this->refused('Não foi possível concluir o início de sessão. Tente novamente ou entre com a sua palavra-passe.');
        }

        // The laboratory's own second factor still applies, as it does after a password.
        if ($account->hasEnabledTwoFactorAuthentication()) {
            $request->session()->put(['login.id' => $account->getKey(), 'login.remember' => false]);
            TwoFactorAuthenticationChallenged::dispatch($account);

            return to_route('two-factor.login');
        }

        Auth::guard('web')->login($account);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    private function refused(string $message): RedirectResponse
    {
        return to_route('login')->withErrors(['social' => $message]);
    }
}
