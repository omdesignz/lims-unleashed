<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

class NIFIdentificationService
{
    private const URL = 'https://invoice.minfin.gov.ao/commonServer/common/taxpayer/get/';

    /**
     * The taxpayer behind a tax number, or null when the tax authority knows none.
     *
     * @return array<string, mixed>|null
     *
     * @throws ConnectionException|RequestException when the tax authority does not answer
     */
    public function getCustomerData(string $taxNumber): ?array
    {
        $answer = Http::acceptJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->get(self::URL.rawurlencode($taxNumber))
            ->throw()
            ->json();

        $taxpayer = data_get($answer, 'success') ? data_get($answer, 'data') : null;

        return is_array($taxpayer) && $taxpayer !== [] ? $taxpayer : null;
    }
}
