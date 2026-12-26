<?php

namespace App\Http\Controllers\ClientPortal;

use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use Spatie\LaravelPasskeys\Actions\FindPasskeyToAuthenticateAction;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyAuthenticationOptionsAction;
use Spatie\LaravelPasskeys\Support\Config;

class PortalPasskeyController
{
    public function authenticationOptions(GeneratePasskeyAuthenticationOptionsAction $generateOptions): JsonResponse
    {
        return response()->json(json_decode($generateOptions->execute(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function login(Request $request): RedirectResponse
    {
        $request->validate([
            'start_authentication_response' => ['required', 'string'],
        ]);

        $findPasskey = Config::getAction('find_passkey', FindPasskeyToAuthenticateAction::class);
        $options = Session::pull('passkey-authentication-options');
        $passkey = filled($options)
            ? $findPasskey->execute($request->string('start_authentication_response')->toString(), $options)
            : null;
        $warehouse = $passkey?->authenticatable_type === Warehouse::class ? $passkey->authenticatable : null;

        if (! $warehouse) {
            return redirect()->route('portal.login')
                ->with('authenticatePasskey::message', __('passkeys::passkeys.invalid'));
        }

        auth()->guard('portal')->login($warehouse, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->route('portal.home');
    }
}
