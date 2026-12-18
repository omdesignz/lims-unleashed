<?php

namespace App\Support;

use App\Settings\GeneralSettings;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class DocumentSignature
{
    public function sign(string $payload): string
    {
        $settings = app(GeneralSettings::class);
        $private = $settings->app_private_key;
        $public = $settings->app_public_key;
        if (blank($private) && blank($public) && app()->environment(['testing', 'local'])) {
            return 'DEV-'.base64_encode(hash_hmac('sha256', $payload, (string) config('app.key'), true));
        }

        return $this->verifiedSignature($payload, $private, $public) ?? throw ValidationException::withMessages([
            'signature' => 'Não foi possível verificar a assinatura. Peça à administração que reveja as chaves de assinatura antes de emitir o documento.',
        ]);
    }

    public function ready(#[SensitiveParameter] ?string $private, #[SensitiveParameter] ?string $public): bool
    {
        return $this->verifiedSignature('lims:document-signature-check', $private, $public) !== null;
    }

    private function verifiedSignature(string $payload, #[SensitiveParameter] ?string $private, #[SensitiveParameter] ?string $public): ?string
    {
        if (! preg_match('/\A-----BEGIN (?:RSA )?PRIVATE KEY-----/', trim((string) $private))
            || ! preg_match('/\A-----BEGIN PUBLIC KEY-----[a-zA-Z0-9+\/=\s]+-----END PUBLIC KEY-----\z/', trim((string) $public))) {
            return null;
        }

        $signingKey = openssl_pkey_get_private($private);
        $verificationKey = openssl_pkey_get_public($public);
        if (! $signingKey || ! $verificationKey || (openssl_pkey_get_details($verificationKey)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            return null;
        }

        /** Keep the existing document chain's signing algorithm and verify against the separately configured public key. */
        if (! openssl_sign($payload, $signature, $signingKey, OPENSSL_ALGO_SHA1)
            || openssl_verify($payload, $signature, $verificationKey, OPENSSL_ALGO_SHA1) !== 1) {
            return null;
        }

        return base64_encode($signature);
    }
}
