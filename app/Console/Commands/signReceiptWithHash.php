<?php

namespace App\Console\Commands;

use App\Models\Receipt;
use App\Services\IssuedFinancialDocumentIntegrity;
use App\Support\DocumentSignature;
use Illuminate\Console\Command;

class signReceiptWithHash extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sign-receipt-with-hash {receipt}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Assinar o recibo com um resumo criptográfico e guardá-lo na base de dados';

    public function handle(IssuedFinancialDocumentIntegrity $integrity, DocumentSignature $signer): int
    {
        $integrity->sign(Receipt::class, (int) $this->argument('receipt'), $signer);

        return self::SUCCESS;
    }
}
