<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /** @return array{app_private_key:string, app_public_key:string} */
    protected function documentSigningKeys(): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $this->assertTrue(openssl_pkey_export($key, $pem));

        return ['app_private_key' => trim($pem), 'app_public_key' => trim(openssl_pkey_get_details($key)['key'])];
    }
}
