<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(StatefulGuard::class, function () {
            return Auth::guard($this->requestIsPortal() ? 'portal' : config('fortify.guard', null));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        Fortify::authenticateUsing(function (Request $request): User|Warehouse|null {
            if ($this->requestIsPortal()) {
                $username = filter_var($request->email, FILTER_VALIDATE_EMAIL) ? 'email' : 'nif';
                $user = Warehouse::where($username, $request->email)->first();
            } else {
                $user = User::where('email', $request->email)->first();
            }

            return $user && Hash::check($request->password, $user->password) ? $user : null;
        });

        Event::listen(TwoFactorAuthenticationChallenged::class, function (TwoFactorAuthenticationChallenged $event): void {
            request()->session()->put('fortify.portal_login_attempt', $event->user instanceof Warehouse);
        });

        $area = fn (): string => $this->requestIsPortal() ? 'PortalAuth/' : 'Auth/';
        Fortify::loginView(fn (Request $request): Response => Inertia::render($area().'Login', [
            'status' => $request->session()->get('status'),
            'passkeyError' => $request->session()->has('authenticatePasskey::message')
                ? 'Não foi possível entrar com esta chave de acesso. Pode entrar com a sua palavra-passe.'
                : null,
        ]));
        Fortify::registerView(fn (): Response => Inertia::render('Auth/Register', [
            'commitment' => CreateNewUser::COMMITMENT,
        ]));
        Fortify::requestPasswordResetLinkView(fn (Request $request): Response => Inertia::render($area().'ForgotPassword', [
            'status' => $request->session()->get('status'),
        ]));
        Fortify::resetPasswordView(fn (Request $request): Response => Inertia::render($area().'ResetPassword', [
            'token' => $request->route('token'),
            'email' => is_string($request->query('email')) ? $request->query('email') : '',
        ]));
        Fortify::confirmPasswordView(fn (): Response => Inertia::render($area().'ConfirmPassword'));
        Fortify::verifyEmailView(fn (Request $request): Response => Inertia::render($area().'VerifyEmail', [
            'status' => $request->session()->get('status'),
        ]));
        Fortify::twoFactorChallengeView(fn (): Response => Inertia::render($area().'TwoFactorChallenge'));

        RateLimiter::for('login', function (Request $request) {
            $email = (string) $request->email;

            return Limit::perMinute(5)->by($email.$request->ip());
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by(config('fortify.guard').':'.$request->session()->get('login.id'));
        });

        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
    }

    private function requestIsPortal(): bool
    {
        return request()->is('portal') || request()->is('portal/*');
    }
}
