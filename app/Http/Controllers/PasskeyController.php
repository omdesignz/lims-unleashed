<?php

namespace App\Http\Controllers;

use App\Models\Passkey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\LaravelPasskeys\Actions\GeneratePasskeyRegisterOptionsAction;
use Spatie\LaravelPasskeys\Actions\StorePasskeyAction;
use Spatie\LaravelPasskeys\Models\Concerns\HasPasskeys as HasPasskeysContract;
use Throwable;

class PasskeyController extends Controller
{
    public function registrationOptions(Request $request, GeneratePasskeyRegisterOptionsAction $generatePasskeyRegisterOptionsAction): JsonResponse
    {
        $authenticatable = $this->authenticatable($request);

        abort_unless($authenticatable instanceof HasPasskeysContract, 403);

        $options = $generatePasskeyRegisterOptionsAction->execute($authenticatable);

        $request->session()->put('passkeys.registration_options', $options);

        return response()->json(json_decode($options, true, 512, JSON_THROW_ON_ERROR));
    }

    public function store(Request $request, StorePasskeyAction $storePasskeyAction): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'passkey' => ['required', 'string'],
        ]);

        $passkeyOptionsJson = $request->session()->pull('passkeys.registration_options');

        if (! is_string($passkeyOptionsJson) || $passkeyOptionsJson === '') {
            return response()->json([
                'message' => 'A sessão de registo da passkey expirou. Inicie novamente.',
            ], 422);
        }

        $authenticatable = $this->authenticatable($request);

        abort_unless($authenticatable instanceof HasPasskeysContract, 403);

        try {
            $storePasskeyAction->execute(
                $authenticatable,
                $validated['passkey'],
                $passkeyOptionsJson,
                $request->getHost(),
                ['name' => $validated['name']]
            );
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Não foi possível registar esta chave de acesso. Tente novamente.',
            ], 422);
        }

        return response()->json([
            'message' => 'Chave de acesso registada com êxito.',
        ]);
    }

    /** Laravel's own passkey package binds the name "passkey" to its model, so the route uses another one. */
    public function destroy(Request $request, Passkey $accountPasskey): JsonResponse
    {
        $authenticatable = $this->authenticatable($request);

        abort_unless($authenticatable instanceof HasPasskeysContract, 403);
        abort_unless($accountPasskey->authenticatable_type === $authenticatable::class, 404);
        abort_unless((int) $accountPasskey->authenticatable_id === (int) $authenticatable->getKey(), 404);

        $accountPasskey->delete();

        return response()->json([
            'message' => 'Chave de acesso removida com êxito.',
        ]);
    }

    private function authenticatable(Request $request)
    {
        if ($request->routeIs('portal.*')) {
            return $request->user('portal');
        }

        return $request->user();
    }
}
